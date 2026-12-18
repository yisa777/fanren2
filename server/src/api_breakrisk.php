<?php
/**
 * 凡人修真2 · 突破风险状态服务端（P8，P10 改为服务端掷骰）
 * P10 起突破主逻辑在 breakrisk_attempt（服务端掷骰 + 资源结算 + 失败挂层同事务）；
 * 旧 breakrisk_fail 已废弃（只返 DEPRECATED）；本文件另提供状态查询、成功率惩罚重算、
 * 清心丹消除、到期自动消除。全部以服务端 time() 判定，不信任客户端时间。
 * 状态：虚弱（全属性 -3%/层，上限 3 层，2 小时）与心魔（修炼收益 -10%/层，上限 3 层，4 小时）
 * 可叠加；带状态再次突破成功率惩罚：虚弱 -3%/层、心魔 -4%/层，合计下限 -20%。
 * 限流：同一 client_key 重复上报只挂一次（幂等）；每小时失败上报超过 20 次拒收。
 * 依赖：db()（db.php）、trade_get_blob/trade_put_blob（api_trade.php，清心丹核验用，自带兜底）。
 * 错误格式 ['ok'=>false,'err'=>'CODE','msg'=>'中文']；写操作走 db_begin_write()。
 */
declare(strict_types=1);

const BREAKRISK_WEAK_SECS = 7200;
const BREAKRISK_DEMON_SECS = 14400;
const BREAKRISK_MAX_STACKS = 3;
const BREAKRISK_FAIL_HOUR_CAP = 20;
// P10：与客户端 config.js 对齐——realmRanks 共 18 档（下标 0~17）、突破丹消耗见 cultNeed、
// 气运加持费用/加成与 FATE.breakCost=20 / FATE.breakBonus=0.15 一致，改动须两边同步。
const BREAKRISK_MAX_REALM = 33;
const BREAKRISK_BREAK_COST = 20;
const BREAKRISK_BREAK_BONUS = 0.15;

class BreakRiskFlowEx extends Exception
{
    public string $bErr;
    public function __construct(string $err, string $msg)
    {
        $this->bErr = $err;
        parent::__construct($msg);
    }
}
function breakrisk_fail_throw(string $err, string $msg): void
{
    throw new BreakRiskFlowEx($err, $msg);
}
/** 纯重算：成功率惩罚（与客户端 breakrisk.js penalty 一致，服务端为准） */
function breakrisk_penalty(int $weak, int $demon): float
{
    $p = -(min(BREAKRISK_MAX_STACKS, $weak) * 0.03 + min(BREAKRISK_MAX_STACKS, $demon) * 0.04);
    return max(-0.20, $p);
}
/** 取行并按服务端时间清过期（until 已过则层数归零），无则建空行 */
function breakrisk_row($pdo, int $uid): array
{
    $now = time();
    $st = $pdo->prepare('SELECT * FROM breakrisk_state WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $row = $st->fetch();
    if (!$row) {
        $st = $pdo->prepare('INSERT INTO breakrisk_state (user_id, weak_stacks, weak_until, demon_stacks, demon_until, last_fail_key, last_fail_at, updated_at) VALUES (?, 0, NULL, 0, NULL, NULL, NULL, ?)');
        $st->execute([$uid, $now]);
        $st = $pdo->prepare('SELECT * FROM breakrisk_state WHERE user_id = ? LIMIT 1');
        $st->execute([$uid]);
        $row = $st->fetch();
    }
    $weak = ($row['weak_until'] !== null && (int)$row['weak_until'] > $now) ? (int)$row['weak_stacks'] : 0;
    $demon = ($row['demon_until'] !== null && (int)$row['demon_until'] > $now) ? (int)$row['demon_stacks'] : 0;
    if ($weak !== (int)$row['weak_stacks'] || $demon !== (int)$row['demon_stacks']) {
        $st = $pdo->prepare('UPDATE breakrisk_state SET weak_stacks = ?, demon_stacks = ?, updated_at = ? WHERE user_id = ?');
        $st->execute([$weak, $demon, $now, $uid]);
        $row['weak_stacks'] = $weak;
        $row['demon_stacks'] = $demon;
    }
    return $row;
}
function breakrisk_view(array $row): array
{
    $now = time();
    $weak = ($row['weak_until'] !== null && (int)$row['weak_until'] > $now) ? (int)$row['weak_stacks'] : 0;
    $demon = ($row['demon_until'] !== null && (int)$row['demon_until'] > $now) ? (int)$row['demon_stacks'] : 0;
    return [
        'weak' => $weak,
        'weak_until' => $row['weak_until'] !== null ? (int)$row['weak_until'] : null,
        'demon' => $demon,
        'demon_until' => $row['demon_until'] !== null ? (int)$row['demon_until'] : null,
        'penalty' => breakrisk_penalty($weak, $demon),
        'stat_mult' => 1 - min(BREAKRISK_MAX_STACKS, $weak) * 0.03,
        'cult_mult' => 1 - min(BREAKRISK_MAX_STACKS, $demon) * 0.10,
    ];
}
function breakrisk_status(int $uid): array
{
    $pdo = db();
    return ['ok' => true, 'state' => breakrisk_view(breakrisk_row($pdo, $uid))];
}
/**
 * P10 内部：挂一层失败状态（60% 虚弱 / 40% 心魔，同层刷新持续时间，上限 3 层）。
 * 调用方须已在写事务内；本函数不提交不回滚。返回挂层类型。
 */
function breakrisk_apply_fail_layer($pdo, int $uid, string $key): string
{
    $row = breakrisk_row($pdo, $uid);
    $now = time();
    $kind = (mt_rand(1, 100) <= 60) ? 'weak' : 'demon';
    $weak = (int)$row['weak_stacks'];
    $demon = (int)$row['demon_stacks'];
    if ($kind === 'weak') {
        $weak = min(BREAKRISK_MAX_STACKS, $weak + 1);
        $weakUntil = $now + BREAKRISK_WEAK_SECS;
        $demonUntil = $row['demon_until'] !== null ? (int)$row['demon_until'] : null;
    } else {
        $demon = min(BREAKRISK_MAX_STACKS, $demon + 1);
        $demonUntil = $now + BREAKRISK_DEMON_SECS;
        $weakUntil = $row['weak_until'] !== null ? (int)$row['weak_until'] : null;
    }
    $st = $pdo->prepare('UPDATE breakrisk_state SET weak_stacks = ?, weak_until = ?, demon_stacks = ?, demon_until = ?, last_fail_key = ?, last_fail_at = ?, updated_at = ? WHERE user_id = ?');
    $st->execute([$weak, $weakUntil ?? null, $demon, $demonUntil ?? null, ($key === '' ? null : $key), $now, $now, $uid]);
    $st = $pdo->prepare('INSERT INTO breakrisk_log (user_id, action, detail, created_at) VALUES (?, ?, ?, ?)');
    $st->execute([$uid, 'fail', json_encode(['kind' => $kind], JSON_UNESCAPED_UNICODE), $now]);
    return $kind;
}
/**
 * P10 已废弃：突破失败上报不再由客户端驱动，改走 breakrisk_attempt 服务端掷骰
 * （失败挂层在同一事务内完成）。本函数不再执行旧逻辑，只返回明确错误；
 * 路由仍指向它时，客户端收到 {ok:false, err:DEPRECATED}。
 */
function breakrisk_fail(int $uid, $clientKey): array
{
    return ['ok' => false, 'err' => 'DEPRECATED', 'msg' => '突破失败上报已废弃，请走服务端掷骰接口'];
}
/**
 * P10 S7 服务端掷骰：breakrisk_attempt($uid, $bonus, $clientKey)。
 * 入参仅 bonus 标志（是否气运加持）；写事务内校验修为 ≥cultNeed、突破丹 ≥1、
 * 境界未满、加持时气运 ≥ 费用；random_int 掷骰，成功率公式与客户端现行一致
 * （0.7 + realm×0.02 + bonus + successRateMod，钳制 0.05~0.95）。
 * 成功 realm++、cult −= need、pills−−；失败 cult 减半 + 同事务内挂一层虚弱/心魔
 * （breakrisk_apply_fail_layer，60/40 分布）。blob 改动同步 version+1。
 * 幂等：client_key 命中 breakrisk_log 的 attempt 记录时直接返回上次结果，不重复扣丹/升境；
 * 校验失败抛 BreakRiskFlowEx（路由须按 fail/cure 同款 catch）；成功/失败返回结果与新状态。
 * 返回 ['ok'=>true,'success'=>bool,'chance'=>float,'roll'=>float,'realm'=>int,'cult'=>int,
 *   'pills'=>int,'fate'=>int,'state'=>breakrisk_view,'version'=>int,'kind'=>?string(, 'dedup'=>true)]。
 */
function breakrisk_attempt(int $uid, $bonus, $clientKey): array
{
    $useBonus = ($bonus === true || $bonus === 1 || $bonus === '1');
    $key = is_string($clientKey) ? trim($clientKey) : '';
    if ($key !== '' && !preg_match('/^[A-Za-z0-9:_-]{1,128}$/', $key)) $key = ''; // 非法 key 视为无幂等键
    $pdo = db();
    db_begin_write();
    try {
        // 幂等：同一 client_key 的 attempt 记录直接返回上次结果
        if ($key !== '') {
            $st = $pdo->prepare("SELECT detail FROM breakrisk_log WHERE user_id = ? AND action = 'attempt' ORDER BY id DESC LIMIT 200");
            $st->execute([$uid]);
            foreach ($st->fetchAll() as $r) {
                $d = json_decode((string)$r['detail'], true);
                if (is_array($d) && ($d['client_key'] ?? null) === $key && isset($d['result']) && is_array($d['result'])) {
                    $cached = $d['result'];
                    $cached['dedup'] = true;
                    db_commit();
                    return $cached;
                }
            }
        }
        // 存档行（MySQL 下 FOR UPDATE 行锁；SQLite 靠 BEGIN IMMEDIATE 等价）
        $forUpdate = ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? '' : ' FOR UPDATE';
        $st = $pdo->prepare('SELECT `blob`, version FROM saves WHERE user_id = ? LIMIT 1' . $forUpdate);
        $st->execute([$uid]);
        $s = $st->fetch();
        if (!$s) breakrisk_fail_throw('NO_SAVE', '暂无云端存档');
        $blob = json_decode((string)$s['blob'], true);
        if (!is_array($blob)) breakrisk_fail_throw('BAD_BLOB', '存档损坏');
        $realm = (int)($blob['player']['realm'] ?? 0);
        $cult = (isset($blob['cult']) && is_numeric($blob['cult'])) ? (int)$blob['cult'] : 0;
        $pills = (isset($blob['pills']) && is_numeric($blob['pills'])) ? (int)$blob['pills'] : 0;
        $fate = (isset($blob['fate']) && is_numeric($blob['fate'])) ? (int)$blob['fate'] : 0;
        $need = $realm <= 17 ? (int)round(80 * pow(1.35, $realm)) : (int)round(13100 * pow(1.20, $realm - 17)); // v9三期：与客户端 cultNeed() 一致（分段指数）
        if ($realm >= BREAKRISK_MAX_REALM) breakrisk_fail_throw('REALM_MAX', '当前境界已至上限');
        if ($cult < $need) breakrisk_fail_throw('CULT_SHORT', '修为尚未圆满');
        if ($pills < 1) breakrisk_fail_throw('NO_PILLS', '突破丹不足');
        if ($useBonus && $fate < BREAKRISK_BREAK_COST) breakrisk_fail_throw('FATE_SHORT', '气运不足');
        // P12 经脉硬门槛（显式门）：被挡时直接抛错，不扣资源、不挂层、不掷骰。
        if (function_exists('p12_gate_for')) {
            $p12o = [];
            if (isset($blob['p12']['meridian']['opened']) && is_array($blob['p12']['meridian']['opened'])) {
                foreach ($blob['p12']['meridian']['opened'] as $v) $p12o[] = (int)$v;
            }
            $gateMsg = p12_gate_for($realm + 1, $p12o);
            if ($gateMsg !== null) breakrisk_fail_throw('P12_GATE_BLOCKED', $gateMsg);
        }
        // 成功率：服务端状态惩罚为准（breakrisk_row 顺带清过期层数）
        $stateRow = breakrisk_row($pdo, $uid);
        $mod = breakrisk_view($stateRow)['penalty'];
        $chance = max(0.05, min(0.95, 0.7 + $realm * 0.02 + ($useBonus ? BREAKRISK_BREAK_BONUS : 0.0) + $mod));
        if ($useBonus) $fate -= BREAKRISK_BREAK_COST;
        $roll = random_int(1, 1000000) / 1000000;
        $success = ($roll <= $chance);
        $kind = null;
        if ($success) {
            $realm++;
            $cult -= $need;
            $pills--;
        } else {
            $cult = max(0, $cult - (int)ceil($need * 0.25)); // v9三期：失败改为扣当次需求的 25%（原为修为减半），另有虚弱/心魔时间成本
            $kind = breakrisk_apply_fail_layer($pdo, $uid, $key);
        }
        $blob['player']['realm'] = $realm;
        $blob['cult'] = $cult;
        $blob['pills'] = $pills;
        $blob['fate'] = $fate;
        $now = time();
        $st = $pdo->prepare('UPDATE saves SET `blob` = ?, version = version + 1, updated_at = ? WHERE user_id = ?');
        $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), $now, $uid]);
        $newVersion = (int)$s['version'] + 1;
        $state = breakrisk_view(breakrisk_row($pdo, $uid));
        $result = [
            'ok' => true, 'success' => $success, 'chance' => $chance, 'roll' => $roll,
            'realm' => $realm, 'cult' => $cult, 'pills' => $pills, 'fate' => $fate,
            'state' => $state, 'version' => $newVersion, 'kind' => $kind,
        ];
        $st = $pdo->prepare('INSERT INTO breakrisk_log (user_id, action, detail, created_at) VALUES (?, ?, ?, ?)');
        $st->execute([$uid, 'attempt', json_encode(['client_key' => $key, 'result' => $result], JSON_UNESCAPED_UNICODE), $now]);
        db_commit();
        return $result;
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}
/** 清心丹消除：核验存档仓库确有清心丹并消耗 1 枚，清除指定一类状态的全部层数 */
function breakrisk_cure(int $uid, $kind): array
{
    if ($kind !== 'weak' && $kind !== 'demon') breakrisk_fail_throw('BAD_KIND', '消除类型非法');
    $pdo = db();
    db_begin_write();
    try {
        if (function_exists('trade_get_blob')) {
            $blob = trade_get_blob($pdo, $uid);
        } else {
            $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
            $st->execute([$uid]);
            $r = $st->fetch();
            $blob = $r ? json_decode((string)$r['blob'], true) : null;
        }
        if (!is_array($blob)) breakrisk_fail_throw('NO_SAVE', '暂无云端存档');
        $wh = $blob['warehouse'] ?? [];
        if (!is_array($wh)) $wh = [];
        $ci = -1;
        foreach ($wh as $i => $it) {
            if (is_array($it) && ($it['name'] ?? '') === '清心丹') { $ci = $i; break; }
        }
        if ($ci < 0) breakrisk_fail_throw('NO_CURE_ITEM', '仓库没有清心丹');
        $row = breakrisk_row($pdo, $uid);
        $now = time();
        array_splice($wh, $ci, 1);
        $blob['warehouse'] = array_values($wh);
        if (function_exists('trade_put_blob')) {
            trade_put_blob($pdo, $uid, $blob);
        } else {
            $st = $pdo->prepare('UPDATE saves SET `blob` = ?, updated_at = ? WHERE user_id = ?');
            $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), $now, $uid]);
        }
        if ($kind === 'weak') {
            $st = $pdo->prepare('UPDATE breakrisk_state SET weak_stacks = 0, weak_until = NULL, updated_at = ? WHERE user_id = ?');
        } else {
            $st = $pdo->prepare('UPDATE breakrisk_state SET demon_stacks = 0, demon_until = NULL, updated_at = ? WHERE user_id = ?');
        }
        $st->execute([$now, $uid]);
        $st = $pdo->prepare('INSERT INTO breakrisk_log (user_id, action, detail, created_at) VALUES (?, ?, ?, ?)');
        $st->execute([$uid, 'cure_' . $kind, json_encode(['kind' => $kind], JSON_UNESCAPED_UNICODE), $now]);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    $row = breakrisk_row($pdo, $uid);
    return ['ok' => true, 'state' => breakrisk_view($row)];
}
