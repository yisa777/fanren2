<?php
/**
 * 凡人修真2 · P8 世界 Boss 分工制服务端
 * 全服限时 Boss：每日 12:00-12:30、20:00-20:30 两个服务端时间窗口，全服共享血量。
 * 四种行动：atk 强攻 / break 破幡 / calm 镇魂 / guard 护阵。
 * 全部收益服务端算：血量、狂暴、阵势、增伤、贡献、递减、冷却、结算均以服务端为准，
 * 客户端只展示与请求，不算奖励。并发与结算幂等一律走 db_begin_write() 事务。
 * 奖励走现有邮件系统（mails 表，附件仅 stones/fate，与 ops 附件白名单一致），
 * 客户端按现有 claimMail 流程领取；失败/超时无惩罚，只发参与奖与贡献档奖。
 */
declare(strict_types=1);

const WBOSS_HP = 120000;          // 全服共享总血量（见 WIRING.md 经济测算）
const WBOSS_WINDOW_MIN = 30;      // 每窗口 30 分钟
const WBOSS_COOLDOWN = 10;        // 每人每行动冷却 10 秒（防刷）
const WBOSS_ACTION_CAP = 200;     // 每人每场行动上限
const WBOSS_NAMES = ['赤焰魔蛟', '九幽骨皇', '太虚风鹏', '玄冥龟祖'];
/** 行动表：label 仅服务端日志/返回文案用，不含外部作品名称 */
const WBOSS_ACTIONS = ['atk', 'break', 'calm', 'guard'];

class WbossFlowEx extends Exception
{
    public string $wErr;
    public function __construct(string $err, string $msg)
    {
        $this->wErr = $err;
        parent::__construct($msg);
    }
}
function wboss_fail(string $err, string $msg): void
{
    throw new WbossFlowEx($err, $msg);
}

/** 读某用户服务端存档 blob（失败返回 null，与 trade_get_blob 同语义） */
function wboss_get_blob($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}

/**
 * P10：由存档算玩家战力基数，改调 ac_expected_stats 重算（与 PvP 同口径，fish=1.0），
 * 不在 wboss 里硬编码任何加成；面板口径扩展后本函数自动生效。函数签名不变。
 * anticheat 未加载时回落旧逻辑（服务端 panel.atk，缺失按等级回落，防旧档）。
 */
function wboss_player_power(array $blob): array
{
    $lv = (int)($blob['player']['level'] ?? 1);
    if ($lv < 1) $lv = 1;
    if (function_exists('ac_expected_stats')) {
        $ex = ac_expected_stats($blob, 1.0);
        $atk = (int)($ex['atk'] ?? 0);
        if ($atk < 1) $atk = 10 + $lv * 5;
        if ($atk > 100000) $atk = 100000;
        return [$lv, $atk];
    }
    $atk = $blob['panel']['atk'] ?? null;
    $atk = (is_numeric($atk) && (int)$atk > 0) ? (int)$atk : (10 + $lv * 5);
    if ($atk > 100000) $atk = 100000;
    return [$lv, $atk];
}

/** 第 n 次连续同行动的递减系数（客户端 wbossP8Diminish 同公式，仅展示用） */
function wboss_diminish(int $streak): float
{
    return 1.0 / (1.0 + 0.25 * max(0, $streak - 1));
}

/**
 * 计算当日窗口：返回 ['key','starts','ends']（进行中）或 ['next'=>下一窗口开始戳）。
 * 用服务端 date()（服务器时区），不用客户端时间。
 */
function wboss_window_for(int $now): array
{
    $day = date('Y-m-d', $now);
    foreach ([12, 20] as $h) {
        $s = (int)strtotime($day . ' ' . sprintf('%02d:00:00', $h));
        $e = $s + WBOSS_WINDOW_MIN * 60;
        if ($now >= $s && $now < $e) {
            return ['key' => $day . '-' . sprintf('%02d', $h), 'starts' => $s, 'ends' => $e];
        }
        if ($now < $s) {
            return ['next' => $s];
        }
    }
    $tomorrow = date('Y-m-d', $now + 86400);
    return ['next' => (int)strtotime($tomorrow . ' 12:00:00')];
}

/**
 * 取当前场次：优先返回未结算且未截止的已有场次（含测试/运维直插的场次，
 * 保证 e2e 不依赖真实窗口时刻）；否则按当前窗口建场（唯一键防并发重建）。
 * 注意：本函数不自己 begin/commit，事务归属调用方（status/act 已包 db_begin_write），
 * 否则嵌套计数会让调用方的 commit 落不了盘；并发建场撞唯一键时回查已有行。
 */
function wboss_current_event($pdo, int $now): ?array
{
    $st = $pdo->prepare("SELECT * FROM wboss_events WHERE status = 'open' AND ends_at > ? ORDER BY id DESC LIMIT 1");
    $st->execute([$now]);
    $row = $st->fetch();
    if ($row) return $row;
    $w = wboss_window_for($now);
    if (!isset($w['key'])) return null;
    $st = $pdo->prepare('SELECT * FROM wboss_events WHERE window_key = ? LIMIT 1');
    $st->execute([$w['key']]);
    $row = $st->fetch();
    if ($row) return $row;
    $name = WBOSS_NAMES[(int)($w['starts'] / 3600) % count(WBOSS_NAMES)];
    try {
        $st = $pdo->prepare(
            'INSERT INTO wboss_events (window_key, name, hp_max, hp, vuln, rage, formation, starts_at, ends_at, status, created_at) ' .
            'VALUES (?, ?, ?, ?, 0, 0, 50, ?, ?, ?, ?)'
        );
        $st->execute([$w['key'], $name, WBOSS_HP, WBOSS_HP, $w['starts'], $w['ends'], 'open', $now]);
        $id = (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        // 并发建场撞唯一键：回查已有行；回查不到才抛给调用方
        $st = $pdo->prepare('SELECT * FROM wboss_events WHERE window_key = ? LIMIT 1');
        $st->execute([$w['key']]);
        $row = $st->fetch();
        if (!$row) throw $e;
        return $row;
    }
    $st = $pdo->prepare('SELECT * FROM wboss_events WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** 贡献档：[tier, stones, fate]（击杀加成在结算时另加，不进档表） */
function wboss_tier(int $contrib): array
{
    if ($contrib >= 8000) return [3, 800, 4];
    if ($contrib >= 4000) return [2, 400, 2];
    if ($contrib >= 1000) return [1, 200, 1];
    if ($contrib > 0) return [0, 100, 0];
    return [0, 0, 0];
}

/**
 * 结算一场（幂等）：仅当 hp<=0 或已过 ends_at 才结算；状态位 CAS 保证重复调用不双发。
 * 参与奖 + 贡献档奖 +（击杀时）全员 +300 灵石，合并成一封个人邮件。
 */
function wboss_settle_event($pdo, array $ev, int $now): bool
{
    if ((int)$ev['hp'] > 0 && $now < (int)$ev['ends_at']) return false;
    db_begin_write();
    try {
        $u = $pdo->prepare("UPDATE wboss_events SET status = 'settled', settled_at = ? WHERE id = ? AND status = 'open'");
        $u->execute([$now, (int)$ev['id']]);
        if ($u->rowCount() !== 1) { db_commit(); return false; } // 已被别的请求结算
        $killed = ((int)$ev['hp'] <= 0);
        $st = $pdo->prepare('SELECT * FROM wboss_contrib WHERE event_id = ? AND total > 0 ORDER BY id ASC');
        $st->execute([(int)$ev['id']]);
        $rows = $st->fetchAll();
        foreach ($rows as $c) {
            [$tier, $stones, $fate] = wboss_tier((int)$c['total']);
            if ($killed) $stones += 300;
            $att = [];
            if ($stones > 0) $att[] = ['kind' => 'stones', 'amount' => $stones];
            if ($fate > 0) $att[] = ['kind' => 'fate', 'amount' => $fate];
            $title = $killed ? '世界首领讨伐结算·已斩杀' : '世界首领讨伐结算';
            $m = $pdo->prepare('INSERT INTO mails (user_id, title, content, attachments, created_at) VALUES (?, ?, ?, ?, ?)');
            $m->execute([(int)$c['user_id'], $title,
                '你在世界首领「' . $ev['name'] . '」讨伐中累计贡献 ' . (int)$c['total'] . '，奖励已发至邮箱，请领取。',
                json_encode($att, JSON_UNESCAPED_UNICODE), $now]);
            $mid = (int)$pdo->lastInsertId();
            $r = $pdo->prepare('INSERT INTO wboss_rewards (event_id, user_id, tier, stones, fate, mail_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $r->execute([(int)$ev['id'], (int)$c['user_id'], $tier, $stones, $fate, $mid, $now]);
        }
        if (function_exists('ac_log')) ac_log(0, 'WBOSS_SETTLE', ['event_id' => (int)$ev['id'], 'killed' => $killed ? 1 : 0]);
        db_commit();
        return true;
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] wboss_settle: ' . $e->getMessage());
        return false;
    }
}

/** 场次对外快照（不暴露内部 streak/last_at） */
function wboss_event_view(array $ev): array
{
    return [
        'id' => (int)$ev['id'], 'name' => (string)$ev['name'],
        'hp' => (int)$ev['hp'], 'hp_max' => (int)$ev['hp_max'],
        'vuln' => (int)$ev['vuln'], 'rage' => (int)$ev['rage'], 'formation' => (int)$ev['formation'],
        'starts_at' => (int)$ev['starts_at'], 'ends_at' => (int)$ev['ends_at'],
        'status' => (string)$ev['status'],
        'hp_pct' => (int)$ev['hp_max'] > 0 ? round((int)$ev['hp'] * 100 / (int)$ev['hp_max']) : 0,
    ];
}

/** 状态 GET /api/wboss/status：未开时返回下一窗口；已截止/已斩杀时懒结算 */
function wboss_status(int $uid): array
{
    $pdo = db();
    $now = time();
    // 先看有没有待结算的旧场（已截止或已斩杀），懒结算后再报最新场
    $st = $pdo->prepare("SELECT * FROM wboss_events WHERE status = 'open' AND (hp <= 0 OR ends_at <= ?) ORDER BY id ASC");
    $st->execute([$now]);
    foreach ($st->fetchAll() as $old) {
        $st2 = $pdo->prepare('SELECT * FROM wboss_events WHERE id = ? LIMIT 1');
        $st2->execute([(int)$old['id']]);
        $fresh = $st2->fetch();
        if ($fresh) wboss_settle_event($pdo, $fresh, $now);
    }
    db_begin_write();
    try {
        $ev = wboss_current_event($pdo, $now);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
    if (!$ev) {
        $w = wboss_window_for($now);
        return ['ok' => true, 'open' => false, 'next_at' => $w['next'] ?? 0, 'event' => null, 'mine' => null];
    }
    $mine = null;
    $st = $pdo->prepare('SELECT * FROM wboss_contrib WHERE event_id = ? AND user_id = ? LIMIT 1');
    $st->execute([(int)$ev['id'], $uid]);
    $c = $st->fetch();
    if ($c) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM wboss_contrib WHERE event_id = ? AND total > ?');
        $st->execute([(int)$ev['id'], (int)$c['total']]);
        $mine = ['contrib' => (int)$c['total'], 'actions' => (int)$c['actions'], 'rank' => (int)$st->fetchColumn() + 1];
    }
    return ['ok' => true, 'open' => true, 'event' => wboss_event_view($ev), 'mine' => $mine];
}

/** 贡献榜 GET /api/wboss/board：最新场前 20 + 本人排名 */
function wboss_board(int $uid): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM wboss_events ORDER BY id DESC LIMIT 1');
    $st->execute();
    $ev = $st->fetch();
    if (!$ev) return ['ok' => true, 'event' => null, 'list' => [], 'mine' => null];
    $st = $pdo->prepare(
        'SELECT c.*, u.name AS uname FROM wboss_contrib c JOIN users u ON u.id = c.user_id ' .
        'WHERE c.event_id = ? AND c.total > 0 ORDER BY c.total DESC, c.id ASC LIMIT 20'
    );
    $st->execute([(int)$ev['id']]);
    $list = [];
    $rank = 0;
    foreach ($st->fetchAll() as $r) {
        $rank++;
        $list[] = ['rank' => $rank, 'name' => (string)$r['uname'], 'contrib' => (int)$r['total'], 'actions' => (int)$r['actions']];
    }
    $mine = null;
    $st = $pdo->prepare('SELECT * FROM wboss_contrib WHERE event_id = ? AND user_id = ? LIMIT 1');
    $st->execute([(int)$ev['id'], $uid]);
    $c = $st->fetch();
    if ($c && (int)$c['total'] > 0) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM wboss_contrib WHERE event_id = ? AND total > ?');
        $st->execute([(int)$ev['id'], (int)$c['total']]);
        $mine = ['contrib' => (int)$c['total'], 'actions' => (int)$c['actions'], 'rank' => (int)$st->fetchColumn() + 1];
    }
    return ['ok' => true, 'event' => wboss_event_view($ev), 'list' => $list, 'mine' => $mine];
}

/**
 * 行动 POST /api/wboss/act {action}
 * 机制（服务端重算，见 WIRING.md）：
 *  强攻：伤害 = (atk*2+lv*5) ×(1+破幡%) ×(1-狂暴*0.3%) ×(1+阵势*0.2%)，狂暴+2、阵势-1
 *  破幡：伤害 = (atk+lv*3) ×同乘区，破幡+1（上限50）、狂暴+1、阵势-1
 *  镇魂：无伤害，贡献 80+lv*2，狂暴-6、阵势-2
 *  护阵：无伤害，贡献 60+lv*2，阵势+5（上限100）、狂暴-2
 *  连续同行动第 n 次收益 ×1/(1+0.25*(n-1))；冷却 10 秒；每场 200 次封顶。
 */
function wboss_act_once(int $uid, string $action): array
{
    if (!in_array($action, WBOSS_ACTIONS, true)) {
        return ['ok' => false, 'err' => 'BAD_ACTION', 'msg' => '行动不存在'];
    }
    $pdo = db();
    $now = time();
    db_begin_write();
    try {
        // P10：入口先锁 saves 行（MySQL FOR UPDATE，SQLite 靠写事务等价），此后
        // 同用户的冷却/200 次封顶/连击递减检查全部在锁后做；战力也在锁后由最新档重算。
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '请先同步一次存档再参战'];
        }
        [$lv, $atk] = wboss_player_power($blob);
        $ev = wboss_current_event($pdo, $now);
        if (!$ev) {
            $w = wboss_window_for($now);
            db_commit();
            return ['ok' => false, 'err' => 'NOT_OPEN', 'msg' => '世界首领未开启', 'next_at' => $w['next'] ?? 0];
        }
        if ($now >= (int)$ev['ends_at'] || (int)$ev['hp'] <= 0) {
            // 窗口已过/已斩杀：本事务内先结算，再报结束（结算幂等由状态位保证）
            $evId = (int)$ev['id'];
            db_commit();
            $st = $pdo->prepare('SELECT * FROM wboss_events WHERE id = ? LIMIT 1');
            $st->execute([$evId]);
            $fresh = $st->fetch();
            if ($fresh) wboss_settle_event($pdo, $fresh, $now);
            return ['ok' => false, 'err' => 'ENDED', 'msg' => '本场讨伐已结束，奖励已发至邮箱'];
        }
        // P10：contrib 行存在则顺次加锁（顺序 saves → contrib），不存在走 INSERT。
        $st = $pdo->prepare('SELECT * FROM wboss_contrib WHERE event_id = ? AND user_id = ? LIMIT 1' . db_for_update($pdo));
        $st->execute([(int)$ev['id'], $uid]);
        $c = $st->fetch();
        if ($c) {
            if ($now - (int)$c['last_at'] < WBOSS_COOLDOWN) {
                db_commit();
                return ['ok' => false, 'err' => 'COOLDOWN', 'msg' => '行动冷却中', 'retry_after' => WBOSS_COOLDOWN - ($now - (int)$c['last_at'])];
            }
            if ((int)$c['actions'] >= WBOSS_ACTION_CAP) {
                db_commit();
                return ['ok' => false, 'err' => 'ACTION_LIMIT', 'msg' => '本场行动次数已达上限'];
            }
        }
        $streak = ($c && $c['last_action'] === $action) ? (int)$c['streak'] + 1 : 1;
        $factor = wboss_diminish($streak);
        $vuln = (int)$ev['vuln']; $rage = (int)$ev['rage']; $form = (int)$ev['formation'];
        $mult = (1 + $vuln / 100.0) * (1 - $rage * 0.003) * (1 + $form * 0.002);
        $dmg = 0; $contrib = 0;
        if ($action === 'atk') {
            $dmg = max(1, (int)floor(($atk * 2 + $lv * 5) * $mult * $factor));
            $contrib = $dmg;
            $rage = min(100, $rage + 2); $form = max(0, $form - 1);
        } elseif ($action === 'break') {
            $dmg = max(1, (int)floor(($atk + $lv * 3) * $mult * $factor));
            $contrib = $dmg;
            $vuln = min(50, $vuln + 1); $rage = min(100, $rage + 1); $form = max(0, $form - 1);
        } elseif ($action === 'calm') {
            $contrib = max(1, (int)floor((80 + $lv * 2) * $factor));
            $rage = max(0, $rage - 6); $form = max(0, $form - 2);
        } else { // guard
            $contrib = max(1, (int)floor((60 + $lv * 2) * $factor));
            $form = min(100, $form + 5); $rage = max(0, $rage - 2);
        }
        // P10：事件行绝不锁持有到整个事务，只做语句级相对增量 UPDATE
        // （hp=MAX(0,hp-dmg)、vuln=MIN(50,vuln+delta)，rage/formation 同理钳制，
        // MAX/MIN 双库通用）。mult 取事件快照可能滞后数个行动，只影响单次伤害精度，不产生复制。
        $dRage = 0; $dForm = 0; $dVuln = 0;
        if ($action === 'atk') { $dRage = 2; $dForm = -1; }
        elseif ($action === 'break') { $dVuln = 1; $dRage = 1; $dForm = -1; }
        elseif ($action === 'calm') { $dRage = -6; $dForm = -2; }
        else { $dRage = -2; $dForm = 5; }
        $u = $pdo->prepare(
            'UPDATE wboss_events SET hp = MAX(0, hp - ?), vuln = MIN(50, vuln + ?), ' .
            'rage = MIN(100, MAX(0, rage + ?)), formation = MIN(100, MAX(0, formation + ?)) WHERE id = ?'
        );
        $u->execute([$dmg, $dVuln, $dRage, $dForm, (int)$ev['id']]);
        if ($c) {
            $u = $pdo->prepare('UPDATE wboss_contrib SET total = total + ?, actions = actions + 1, last_action = ?, streak = ?, last_at = ? WHERE id = ?');
            $u->execute([$contrib, $action, $streak, $now, (int)$c['id']]);
            $total = (int)$c['total'] + $contrib;
            $actions = (int)$c['actions'] + 1;
        } else {
            try {
                $ins = $pdo->prepare('INSERT INTO wboss_contrib (event_id, user_id, total, actions, last_action, streak, last_at, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, ?)');
                $ins->execute([(int)$ev['id'], $uid, $contrib, $action, $streak, $now, $now]);
                $total = $contrib; $actions = 1;
            } catch (Throwable $ie) {
                // 并发建行撞 UNIQUE(event_id,user_id)：重读走更新分支
                if (!db_is_unique_violation($ie)) throw $ie;
                $st = $pdo->prepare('SELECT * FROM wboss_contrib WHERE event_id = ? AND user_id = ? LIMIT 1' . db_for_update($pdo));
                $st->execute([(int)$ev['id'], $uid]);
                $c = $st->fetch();
                if (!$c) throw $ie;
                if ($now - (int)$c['last_at'] < WBOSS_COOLDOWN) {
                    db_rollback();
                    return ['ok' => false, 'err' => 'COOLDOWN', 'msg' => '行动冷却中', 'retry_after' => WBOSS_COOLDOWN - ($now - (int)$c['last_at'])];
                }
                if ((int)$c['actions'] >= WBOSS_ACTION_CAP) {
                    db_rollback();
                    return ['ok' => false, 'err' => 'ACTION_LIMIT', 'msg' => '本场行动次数已达上限'];
                }
                $u = $pdo->prepare('UPDATE wboss_contrib SET total = total + ?, actions = actions + 1, last_action = ?, streak = ?, last_at = ? WHERE id = ?');
                $u->execute([$contrib, $action, $streak, $now, (int)$c['id']]);
                $total = (int)$c['total'] + $contrib;
                $actions = (int)$c['actions'] + 1;
            }
        }
        if (function_exists('ac_log')) ac_log($uid, 'WBOSS_ACT', ['event_id' => (int)$ev['id'], 'action' => $action, 'dmg' => $dmg]);
        db_commit();
        $st = $pdo->prepare('SELECT COUNT(*) FROM wboss_contrib WHERE event_id = ? AND total > ?');
        $st->execute([(int)$ev['id'], $total]);
        $rank = (int)$st->fetchColumn() + 1;
        // 返回用提交后重读的事件行（不持锁），比快照推算更贴近真实血量
        $st = $pdo->prepare('SELECT * FROM wboss_events WHERE id = ? LIMIT 1');
        $st->execute([(int)$ev['id']]);
        $fresh = $st->fetch() ?: $ev;
        return ['ok' => true, 'action' => $action, 'dmg' => $dmg, 'contrib' => $contrib,
            'my_contrib' => $total, 'my_actions' => $actions, 'my_rank' => $rank, 'streak' => $streak,
            'event' => ['id' => (int)$ev['id'], 'hp' => (int)$fresh['hp'], 'hp_max' => (int)$fresh['hp_max'],
                'vuln' => (int)$fresh['vuln'], 'rage' => (int)$fresh['rage'], 'formation' => (int)$fresh['formation'], 'ends_at' => (int)$ev['ends_at']]];
    } catch (Throwable $e) {
        db_rollback();
        if (db_is_deadlock($e)) return ['ok' => false, 'err' => 'DB_DEADLOCK', 'msg' => 'deadlock retry'];
        error_log('[fanren2] wboss_act: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P10 wrapper：死锁最多重试 2 次（共 3 次尝试），哨兵不外泄 */
function wboss_act(int $uid, string $action): array
{
    for ($i = 0; $i < 3; $i++) {
        $r = wboss_act_once($uid, $action);
        if (($r['err'] ?? '') !== 'DB_DEADLOCK') return $r;
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}
