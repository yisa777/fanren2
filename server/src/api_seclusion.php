<?php
/**
 * 凡人修真2 · P8 深度闭关服务端
 * 路由（见 WIRING.md，由 coordinator 接入 public/index.php）：
 *   POST /api/seclusion/start   开始闭关 {hours: 4|8|12}
 *   GET  /api/seclusion/status  当前闭关状态（服务端时间算剩余）
 *   POST /api/seclusion/settle  到期结算（未到期 → NOT_FINISHED）
 *   POST /api/seclusion/exit    强行出关（按已闭关时长比例 ×0.7 打折结算）
 * 规矩：
 * - 全部时间用服务端 time()，客户端传的时长只作档位选择，剩余/收益服务端重算。
 * - 同一时间只能有一段 active 闭关；每日最多完成 1 次（到期结算与强行出关都计次）。
 * - 结算幂等：已结算（settled/early）的会话重复结算直接返回原 granted，不再发奖励。
 * - 收益（服务端算，与客户端无关）：经验 = xpNeed(当前等级) ×0.5/小时 ×档位小时
 *   （高于离线挂机 0.25/小时，见经济测算），单次经验封顶 3×xpNeed；修为
 *   （cult）15/小时；通脉灵息 5/小时、单次封顶 40。经验结算时服务端按与客户端
 *   一致的 xpNeed 公式做升级循环（等级≤120，每级 attrLeft+5），避免存档出现
 *   exp≥xpNeed 被反作弊拒收。
 * - 与自动挂机互斥：客户端闭关开始即暂停挂机（WIRING.md 钩子）；服务端结算收益
 *   为按时长查表的固定值，不随客户端挂机数据浮动，且单次/每日双封顶，闭关期间
 *   即使客户端仍有挂机同步，也不会叠加出超封顶的闭关收益。锁定范围（客户端入口
 *   层，见 seclusion.js 的 seclusionLocked()）：不可挑战副本/精英/首领与斗法，
 *   聊天、看背包、宗门悬赏/宝库不受限。
 */
declare(strict_types=1);

/* LINGGEN B2：闭关 T1 系数层在结算处以 function_exists('lg_fx_t1') 守卫调用；
 * index.php 以普通 require 顺序加载本文件（行31）与 api_linggen.php（行32），
 * 路由执行时灵根函数必已就绪；此处切勿再 require api_linggen.php——普通
 * require 会二次加载并触发 Cannot redeclare（2026-11-05 线上 500 教训）。 */

const SEC_HOURS = [4, 8, 12];
const SEC_EARLY_FACTOR = 0.7;   // 强行出关折扣系数（先按时长比例，再 ×0.7）
const SEC_EXP_PER_HOUR = 0.5;   // （v9 已弃用：经验改按 B(l) 档位总量，见 sec_grant_for）
const SEC_EXP_CAP_MULT = 3;     // 单次经验封顶：3 × xpNeed
const SEC_CULT_PER_HOUR = 15;   // 修为/小时
const SEC_MERIDIAN_PER_HOUR = 5; // 通脉灵息/小时
const SEC_MERIDIAN_CAP = 40;    // 单次通脉灵息封顶
const SEC_MIN_EARLY_SEC = 60;   // 出关不足 60 秒：收益为 0（仍计次，防刷）

class SeclusionFlowEx extends Exception
{
    public string $sErr;
    public function __construct(string $err, string $msg)
    {
        $this->sErr = $err;
        parent::__construct($msg);
    }
}
function sec_fail(string $err, string $msg): void
{
    throw new SeclusionFlowEx($err, $msg);
}

/** xpNeed：与服务端反作弊 ac_xp_need 一致；该函数未加载时用同公式兜底 */
function sec_xp_need(int $level): int
{
    if (function_exists('ac_xp_need')) {
        return ac_xp_need($level);
    }
    if ($level < 1) {
        $level = 1;
    }
    if ($level > 120) {
        $level = 120;
    }
    return (int)round(150 * pow(1.075, $level - 1));
}

/** v9 日预算基数 B(l) = η(l) × xpNeed(l)（与反作弊 ac_xp_b 一致；未加载时同表兜底） */
function sec_xp_b(int $level): float
{
    if (function_exists('ac_xp_b')) {
        return ac_xp_b($level);
    }
    $eta = 0.30;
    foreach ([[100, 0.062], [80, 0.075], [65, 0.09], [50, 0.115], [30, 0.16], [20, 0.22]] as $b) {
        if ($level >= $b[0]) {
            $eta = $b[1];
            break;
        }
    }
    return $eta * sec_xp_need($level);
}

/** 服务端存档读写（直读 saves 表） */
function sec_get_blob($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}
function sec_put_blob($pdo, int $uid, array $blob): void
{
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, version = version + 1, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}

function sec_active_row($pdo, int $uid): ?array
{
    $st = $pdo->prepare("SELECT * FROM seclusion_sessions WHERE user_id = ? AND status = 'active' LIMIT 1");
    $st->execute([$uid]);
    $r = $st->fetch();
    return $r ?: null;
}
function sec_completed_today($pdo, int $uid, string $day): int
{
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM seclusion_sessions WHERE user_id = ? AND settled_day = ? AND status IN ('settled', 'early')");
        $st->execute([$uid, $day]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        // P10/G10 fail-closed：出错返回 99，使开局被拒（不再 fail-open 放行）
        return 99;
    }
}

/**
 * 收益表（纯函数，便于单测与 e2e 断言）：
 * $factor=1 为到期全额；强行出关 factor = (elapsed/duration) × 0.7。
 * 返回 ['exp'=>int,'cult'=>int,'meridian'=>int]（exp 为升级循环前的原始经验）。
 */
function sec_cult_need(int $realm): int
{
    // v9三期：与客户端 cultNeed() 一致（分段指数）
    return $realm <= 17 ? (int)round(80 * pow(1.35, $realm)) : (int)round(13100 * pow(1.20, $realm - 17));
}

function sec_grant_for(int $level, int $hours, float $factor): array
{
    // v9：经验按日预算 B(l) 的档位总量发放（4h=0.10B / 8h=0.24B / 12h=0.38B），档位本身即封顶
    $secTier = [4 => 0.10, 8 => 0.24, 12 => 0.38];
    $exp = (int)floor(sec_xp_b($level) * ($secTier[$hours] ?? 0.10) * $factor);
    if ($exp < 0) {
        $exp = 0;
    }
    return [
        'exp' => $exp,
        'cult' => 0, 'hours' => $hours, 'factor' => $factor, // v9三期：cult 在 sec_apply_grant 内按锁定存档的境界比例发放
        'meridian' => min(SEC_MERIDIAN_CAP, (int)floor(SEC_MERIDIAN_PER_HOUR * $hours * $factor)),
    ];
}

/** 把经验按升级循环写进存档（等级≤120，每级 attrLeft+5），并加修为/材料 */
function sec_apply_grant(array $blob, array $grant): array
{
    $level = (int)($blob['player']['level'] ?? 1);
    $exp = (int)($blob['exp'] ?? 0) + (int)$grant['exp'];
    while ($level < 120 && $exp >= sec_xp_need($level)) {
        $exp -= sec_xp_need($level);
        $level++;
        $blob['player']['attrLeft'] = (int)($blob['player']['attrLeft'] ?? 0) + 5;
    }
    $blob['player']['level'] = $level;
    $blob['exp'] = $exp;
$blob['cult'] = (int)($blob['cult'] ?? 0) + (int)$grant['cult'];
    if (!isset($blob['resources']) || !is_array($blob['resources'])) {
        $blob['resources'] = [];
    }
    $blob['resources']['meridian'] = (int)($blob['resources']['meridian'] ?? 0) + (int)$grant['meridian'];
    return $blob;
}

function sec_view(array $row, int $now): array
{
    $remaining = max(0, (int)$row['ends_at'] - $now);
    $v = [
        'id' => (int)$row['id'],
        'hours' => (int)$row['hours'],
        'started_at' => (int)$row['started_at'],
        'ends_at' => (int)$row['ends_at'],
        'status' => (string)$row['status'],
        'remaining' => $remaining,
        'finished' => $remaining === 0,
    ];
    if ($row['granted_json']) {
        $v['granted'] = json_decode((string)$row['granted_json'], true);
    }
    return $v;
}

/** POST /api/seclusion/start {hours} —— P10：入口先锁 saves 行，每日限次检查从事务外移入事务内，与 active 复查一起做 */
function seclusion_start_once(int $uid, $hours): array
{
    try {
        $pdo = db();
        $hours = (int)$hours;
        if (!in_array($hours, SEC_HOURS, true)) {
            sec_fail('BAD_HOURS', '闭关档位只能是 4 / 8 / 12 小时');
        }
        $now = time();
        db_begin_write();
        try {
            $blob = db_lock_save($pdo, $uid);
            if ($blob === null) {
                db_rollback();
                sec_fail('NO_SAVE', '请先同步一次存档再闭关');
            }
            // 事务内复查（防并发双开）+ 事务内每日限次（原事务外检查有竞态）
            if (sec_active_row($pdo, $uid)) {
                db_rollback();
                sec_fail('ALREADY_ACTIVE', '已有进行中的闭关');
            }
            if (sec_completed_today($pdo, $uid, date('Y-m-d')) >= 1) {
                db_rollback();
                sec_fail('DAILY_LIMIT', '今日已完成过一次闭关，请明日再来');
            }
            $st = $pdo->prepare(
                'INSERT INTO seclusion_sessions (user_id, hours, started_at, ends_at, status, start_level, start_kills, start_exp, settled_at, settled_day, granted_json) ' .
                'VALUES (?, ?, ?, ?, \'active\', ?, ?, ?, NULL, NULL, NULL)'
            );
            $st->execute([$uid, $hours, $now, $now + $hours * 3600,
                (int)($blob['player']['level'] ?? 1), (int)($blob['kills'] ?? 0), (int)($blob['exp'] ?? 0)]);
            $sid = (int)$pdo->lastInsertId();
            db_commit();
        } catch (SeclusionFlowEx $e) {
            db_rollback();
            throw $e;
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        if (function_exists('ac_log')) {
            ac_log($uid, 'SECLUSION_START', ['session_id' => $sid, 'hours' => $hours]);
        }
        return ['ok' => true, 'session_id' => $sid, 'hours' => $hours,
            'started_at' => $now, 'ends_at' => $now + $hours * 3600, 'remaining' => $hours * 3600];
    } catch (SeclusionFlowEx $e) {
        return ['ok' => false, 'err' => $e->sErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        if (db_is_deadlock($e)) return ['ok' => false, 'err' => 'DB_DEADLOCK', 'msg' => 'deadlock retry'];
        error_log('[fanren2] seclusion_start: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P10 wrapper：死锁最多重试 2 次 */
function seclusion_start(int $uid, $hours): array
{
    for ($i = 0; $i < 3; $i++) {
        $r = seclusion_start_once($uid, $hours);
        if (($r['err'] ?? '') !== 'DB_DEADLOCK') return $r;
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/** GET /api/seclusion/status */
function seclusion_status(int $uid): array
{
    try {
        $pdo = db();
        $now = time();
        $row = sec_active_row($pdo, $uid);
        if (!$row) {
            // 返回最近一次已结算会话（供客户端展示“上次收益”，不影响幂等）
            $st = $pdo->prepare("SELECT * FROM seclusion_sessions WHERE user_id = ? AND status IN ('settled', 'early') ORDER BY id DESC LIMIT 1");
            $st->execute([$uid]);
            $last = $st->fetch();
            return ['ok' => true, 'active' => null,
                'daily_completed' => sec_completed_today($pdo, $uid, date('Y-m-d')) >= 1,
                'last' => $last ? sec_view($last, $now) : null];
        }
        return ['ok' => true, 'active' => sec_view($row, $now),
            'daily_completed' => false, 'last' => null];
    } catch (Throwable $e) {
        error_log('[fanren2] seclusion_status: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 结算内核：$mode=full|early；已结算会话直接返回原 granted（幂等，不再发奖励） */
function seclusion_finish_once(int $uid, string $mode): array
{
    try {
        $pdo = db();
        $now = time();
        $row = sec_active_row($pdo, $uid);
        if (!$row) {
            $st = $pdo->prepare("SELECT * FROM seclusion_sessions WHERE user_id = ? AND status IN ('settled', 'early') ORDER BY id DESC LIMIT 1");
            $st->execute([$uid]);
            $last = $st->fetch();
            if ($last) {
                return ['ok' => true, 'already' => true, 'status' => (string)$last['status'],
                    'granted' => json_decode((string)$last['granted_json'], true)];
            }
            sec_fail('NO_ACTIVE', '当前没有进行中的闭关');
        }
        $hours = (int)$row['hours'];
        $duration = $hours * 3600;
        $elapsed = $now - (int)$row['started_at'];
        if ($mode === 'full') {
            if ($now < (int)$row['ends_at']) {
                sec_fail('NOT_FINISHED', '闭关尚未到期（剩余 ' . max(0, (int)$row['ends_at'] - $now) . ' 秒），可强行出关（收益打折）');
            }
            $factor = 1.0;
            $status = 'settled';
        } else {
            if ($elapsed < SEC_MIN_EARLY_SEC) {
                $factor = 0.0;
            } else {
                $factor = min(1.0, $elapsed / $duration) * SEC_EARLY_FACTOR;
            }
            $status = 'early';
        }
        $grant = sec_grant_for((int)$row['start_level'], $hours, $factor);
        db_begin_write();
        try {
            // P10：事务内先锁 saves 行并用锁后档算奖励（防并发 PUT 覆盖 grant），
            // 事务内复查仍为 active（防并发重复结算双发）
            $blob = db_lock_save($pdo, $uid);
            if ($blob === null) {
                db_rollback();
                sec_fail('NO_SAVE', '存档丢失，无法结算');
            }
            $chk = sec_active_row($pdo, $uid);
            if (!$chk || (int)$chk['id'] !== (int)$row['id']) {
                db_rollback();
                $st = $pdo->prepare("SELECT * FROM seclusion_sessions WHERE user_id = ? AND status IN ('settled', 'early') ORDER BY id DESC LIMIT 1");
                $st->execute([$uid]);
                $last = $st->fetch();
                if ($last) {
                    return ['ok' => true, 'already' => true, 'status' => (string)$last['status'],
                        'granted' => json_decode((string)$last['granted_json'], true)];
                }
                sec_fail('NO_ACTIVE', '当前没有进行中的闭关');
            }
            $secPct = [4 => 0.015, 8 => 0.03, 12 => 0.05];
            $grant['cult'] = (int)floor(sec_cult_need((int)($blob['player']['realm'] ?? 0)) * ($secPct[(int)($grant['hours'] ?? 12)] ?? 0.05) * (float)($grant['factor'] ?? 1.0));
            // LINGGEN B2 · T1：闭关修为（cult）乘灵根系数（按品阶 +0/2/4/6/8%，
            // 独立末段乘区，只作用于 cult，不动 exp/meridian 与既有比例公式）。
            // flag 关停/无生效灵根时系数 0，granted 与 B1 逐项一致；lg_t1 记入
            // granted_json 供对账与幂等回放（already 分支原样返回，不重算）。
            $grant['lg_t1'] = 0.0;
            if (function_exists('lg_fx_t1')) {
                $lgT1 = lg_fx_t1($blob);
                if ($lgT1 > 0.0 && (int)$grant['cult'] > 0) {
                    $grant['cult'] = (int)floor((int)$grant['cult'] * (1.0 + $lgT1));
                    $grant['lg_t1'] = $lgT1;
                }
            }
            $newBlob = sec_apply_grant($blob, $grant);
            sec_put_blob($pdo, $uid, $newBlob);
            // P10：结算 UPDATE 改为 WHERE id=? AND status='active' + rowCount 校验，非 1 走 already 幂等分支
            $st = $pdo->prepare("UPDATE seclusion_sessions SET status = ?, settled_at = ?, settled_day = ?, granted_json = ? WHERE id = ? AND status = 'active'");
            $st->execute([$status, $now, date('Y-m-d', $now), json_encode($grant, JSON_UNESCAPED_UNICODE), (int)$row['id']]);
            if ($st->rowCount() !== 1) {
                db_rollback();
                $st = $pdo->prepare("SELECT * FROM seclusion_sessions WHERE user_id = ? AND status IN ('settled', 'early') ORDER BY id DESC LIMIT 1");
                $st->execute([$uid]);
                $last = $st->fetch();
                if ($last) {
                    return ['ok' => true, 'already' => true, 'status' => (string)$last['status'],
                        'granted' => json_decode((string)$last['granted_json'], true)];
                }
                sec_fail('NO_ACTIVE', '当前没有进行中的闭关');
            }
            db_commit();
        } catch (SeclusionFlowEx $e) {
            db_rollback();
            throw $e;
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        if (function_exists('ac_log')) {
            ac_log($uid, 'SECLUSION_' . strtoupper($status), ['session_id' => (int)$row['id'], 'grant' => $grant]);
        }
        return ['ok' => true, 'already' => false, 'status' => $status, 'granted' => $grant,
            'level' => (int)$newBlob['player']['level'], 'exp' => (int)$newBlob['exp']];
    } catch (SeclusionFlowEx $e) {
        return ['ok' => false, 'err' => $e->sErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        if (db_is_deadlock($e)) return ['ok' => false, 'err' => 'DB_DEADLOCK', 'msg' => 'deadlock retry'];
        error_log('[fanren2] seclusion_finish: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P10 wrapper：死锁最多重试 2 次（settle/exit 仍调本名，签名不变） */
function seclusion_finish(int $uid, string $mode): array
{
    for ($i = 0; $i < 3; $i++) {
        $r = seclusion_finish_once($uid, $mode);
        if (($r['err'] ?? '') !== 'DB_DEADLOCK') return $r;
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/** POST /api/seclusion/settle */
function seclusion_settle(int $uid): array
{
    try {
        return seclusion_finish($uid, 'full');
    } catch (SeclusionFlowEx $e) {
        return ['ok' => false, 'err' => $e->sErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] seclusion_settle: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** POST /api/seclusion/exit */
function seclusion_exit(int $uid): array
{
    try {
        return seclusion_finish($uid, 'early');
    } catch (SeclusionFlowEx $e) {
        return ['ok' => false, 'err' => $e->sErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] seclusion_exit: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
