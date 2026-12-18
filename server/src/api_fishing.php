<?php
/**
 * 凡人修真2 · 钓鱼小游戏服务端（P8，新系统）
 * 注意与 life.js 旧钓鱼的关系：旧钓鱼是纯本地即时结算（20 次/日、15~40 秒），
 * 本系统是服务端异步玩法（抛竿→服务端时间等待→提竿结算），服务端表为准；
 * 接线后以本系统日上限为准，旧本地钓鱼应由 coordinator 停用或并入（见 WIRING.md）。
 * API（路由见 WIRING.md，全部需登录，user_id 取自 token）：
 *   GET  /api/fishing/status          竿档、今日竿数、进行中的竿、图鉴
 *   POST /api/fishing/cast {bait}     抛竿（服务端预抽鱼获，客户端不可改结果）
 *   POST /api/fishing/collect         提竿结算（服务端时间到点才可结算）
 *   POST /api/fishing/upgrade         鱼竿升档（青竹→银竹→金竹，服务端扣费）
 * 规则：等待固定 180 秒；每日竿数按竿档 5/10/15；鱼获在开竿时预抽并入库，
 * 提竿只揭示不重抽；奖励（修为/材料）服务端算好写服务端存档 blob；
 * 每日钓鱼修为上限 120（超出部分截断，材料与图鉴不受影响）。
 */
declare(strict_types=1);

const FISH_WAIT_SEC = 180;
const FISH_DAILY_CULT_CAP = 120;

const FISH_RODS = [
    0 => ['name' => '青竹竿', 'daily' => 5,  'stones' => 0,    'mats' => []],
    1 => ['name' => '银竹竿', 'daily' => 10, 'stones' => 500,  'mats' => [['kind' => '淬炼材', 'n' => 3]]],
    2 => ['name' => '金竹竿', 'daily' => 15, 'stones' => 2000, 'mats' => [['kind' => '淬炼材', 'n' => 8], ['kind' => '灵药材料', 'n' => 2]]],
];

/** 饵：cost=每竿灵石；weights=[普通, 稀有, 珍稀] 权重（百分制） */
const FISH_BAITS = [
    'cao'   => ['name' => '糙饵', 'cost' => 0,  'weights' => [70, 25, 5]],
    'ling'  => ['name' => '灵饵', 'cost' => 20, 'weights' => [50, 35, 15]],
    'xiang' => ['name' => '香饵', 'cost' => 60, 'weights' => [30, 45, 25]],
];

/** 鱼谱：8 条，全部为本游戏原创通用名；奖励 cult=修为，mats=灵药材料数，
 *  珍稀鱼另得 1 条 kind=灵鱼的行囊鱼（可走旧 fishCook 烹饪，攻击 +8%·30 分钟）。 */
const FISH_CODEX = [
    'qingzhu_ji'    => ['name' => '青竹鲫', 'rarity' => 'common', 'cult' => 3,  'mats' => 0],
    'bibo_caoyu'    => ['name' => '碧波草鱼', 'rarity' => 'common', 'cult' => 3,  'mats' => 0],
    'molin_nian'    => ['name' => '墨鳞鲶', 'rarity' => 'common', 'cult' => 3,  'mats' => 0],
    'hantan_yinyu'  => ['name' => '寒潭银鱼', 'rarity' => 'uncommon', 'cult' => 8,  'mats' => 1],
    'zidian_man'    => ['name' => '紫电鳗', 'rarity' => 'uncommon', 'cult' => 8,  'mats' => 1],
    'chiwei_jinli'  => ['name' => '赤尾锦鲤', 'rarity' => 'uncommon', 'cult' => 8,  'mats' => 1],
    'longxian_jinli'=> ['name' => '龙涎金鲤', 'rarity' => 'rare', 'cult' => 20, 'mats' => 2],
    'xuanbing_xun'  => ['name' => '玄冰鲟', 'rarity' => 'rare', 'cult' => 20, 'mats' => 2],
];

class FishFlowEx extends Exception
{
    public string $fErr;
    public function __construct(string $err, string $msg)
    {
        $this->fErr = $err;
        parent::__construct($msg);
    }
}
function fish_fail(string $err, string $msg): void
{
    throw new FishFlowEx($err, $msg);
}
function fish_day(): string
{
    return date('Y-m-d');
}
function fish_log(int $uid, string $action, array $detail = []): void
{
    if (function_exists('ac_log')) {
        try { ac_log($uid, $action, $detail); } catch (Throwable $e) {}
    }
}
function fish_get_blob($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}
function fish_put_blob($pdo, int $uid, array $blob): void
{
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}
function fish_count_mat(array $blob, string $kind): int
{
    $n = 0;
    foreach (($blob['warehouse'] ?? []) as $it) {
        if (is_array($it) && (string)($it['kind'] ?? '') === $kind) $n++;
    }
    return $n;
}
function fish_take_mat(array &$blob, string $kind, int $n): bool
{
    if (fish_count_mat($blob, $kind) < $n) return false;
    $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
    $left = $n;
    $out = [];
    foreach ($wh as $it) {
        if ($left > 0 && is_array($it) && (string)($it['kind'] ?? '') === $kind) { $left--; continue; }
        $out[] = $it;
    }
    $blob['warehouse'] = $out;
    return $left === 0;
}
function fish_rod_tier($pdo, int $uid): int
{
    $st = $pdo->prepare('SELECT rod_tier FROM fishing_profile WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    return $r ? max(0, min(2, (int)$r['rod_tier'])) : 0;
}
function fish_daily($pdo, int $uid): array
{
    $st = $pdo->prepare('SELECT casts, cult FROM fishing_daily WHERE user_id = ? AND day = ? LIMIT 1');
    $st->execute([$uid, fish_day()]);
    $r = $st->fetch();
    return $r ? ['casts' => (int)$r['casts'], 'cult' => (int)$r['cult']] : ['casts' => 0, 'cult' => 0];
}
function fish_pending($pdo, int $uid): ?array
{
    $st = $pdo->prepare("SELECT * FROM fishing_casts WHERE user_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
    $st->execute([$uid]);
    $r = $st->fetch();
    return $r ?: null;
}
function fish_codex_list($pdo, int $uid): array
{
    $st = $pdo->prepare('SELECT fish_key FROM fishing_codex WHERE user_id = ?');
    $st->execute([$uid]);
    $got = [];
    foreach ($st->fetchAll() as $r) $got[] = (string)$r['fish_key'];
    $list = [];
    foreach (FISH_CODEX as $k => $f) {
        $list[] = ['key' => $k, 'name' => $f['name'], 'rarity' => $f['rarity'], 'caught' => in_array($k, $got, true)];
    }
    return $list;
}
/** 按权重预抽一条鱼：先抽稀有度，再在该档内均匀抽鱼（random_int，服务端随机） */
function fish_roll(string $bait): array
{
    $w = FISH_BAITS[$bait]['weights'];
    $tot = $w[0] + $w[1] + $w[2];
    $r = random_int(1, $tot);
    $rarity = $r <= $w[0] ? 'common' : ($r <= $w[0] + $w[1] ? 'uncommon' : 'rare');
    $pool = [];
    foreach (FISH_CODEX as $k => $f) if ($f['rarity'] === $rarity) $pool[] = $k;
    $key = $pool[random_int(0, count($pool) - 1)];
    return ['key' => $key, 'rarity' => $rarity];
}

/** 状态：竿档/今日竿数/进行中的竿/图鉴/集齐标志（集齐小加成接入 stats 见 WIRING） */
function fish_status(int $uid): array
{
    $pdo = db();
    $tier = fish_rod_tier($pdo, $uid);
    $daily = fish_daily($pdo, $uid);
    $pend = fish_pending($pdo, $uid);
    $codex = fish_codex_list($pdo, $uid);
    $caught = 0;
    foreach ($codex as $c) if ($c['caught']) $caught++;
    return [
        'ok' => true, 'rod_tier' => $tier, 'rod_name' => FISH_RODS[$tier]['name'],
        'casts_today' => $daily['casts'], 'casts_limit' => FISH_RODS[$tier]['daily'],
        'cult_today' => $daily['cult'], 'cult_cap' => FISH_DAILY_CULT_CAP,
        'pending' => $pend ? ['id' => (int)$pend['id'], 'bait' => (string)$pend['bait'], 'done_at' => (int)$pend['done_at'], 'ready' => time() >= (int)$pend['done_at']] : null,
        'codex' => $codex, 'codex_caught' => $caught, 'codex_total' => count($codex),
        'codex_complete' => $caught >= count($codex),
        'wait_sec' => FISH_WAIT_SEC, 'now' => time(),
    ];
}

/** 抛竿：校验竿档日上限 + 同时只能一竿；扣饵费；服务端预抽鱼获入库（提竿前不揭示） */
function fish_cast_once(int $uid, string $bait): array
{
    $pdo = db();
    db_begin_write();
    try {
        if (!isset(FISH_BAITS[$bait])) fish_fail('BAD_BAIT', '鱼饵不存在');
        // P10：入口先锁 saves 行，同用户并发抛竿串行化；竿档/当日竿数/进行中的竿均在锁后读
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) fish_fail('NO_SAVE', '请先同步一次存档再钓鱼');
        $tier = fish_rod_tier($pdo, $uid);
        $daily = fish_daily($pdo, $uid);
        if (fish_pending($pdo, $uid)) fish_fail('ALREADY_CAST', '已有进行中的竿，先提竿再抛竿');
        $cost = FISH_BAITS[$bait]['cost'];
        if ((int)($blob['stones'] ?? 0) < $cost) fish_fail('INSUFFICIENT_STONES', '灵石不足（需 ' . $cost . '）');
        if ($cost > 0) {
            $blob['stones'] = (int)$blob['stones'] - $cost;
            fish_put_blob($pdo, $uid, $blob);
        }
        $roll = fish_roll($bait);
        $now = time();
        $pdo->prepare('INSERT INTO fishing_casts (user_id, bait, fish_key, rarity, cast_at, done_at, status) VALUES (?,?,?,?,?,?,?)')
            ->execute([$uid, $bait, $roll['key'], $roll['rarity'], $now, $now + FISH_WAIT_SEC, 'pending']);
        $cid = (int)$pdo->lastInsertId();
        $day = fish_day();
        $limit = FISH_RODS[$tier]['daily'];
        // P10：竿数改条件递增（WHERE casts<档位上限，rowCount 定成败），不用
        // ON DUPLICATE/ON CONFLICT 的 affected-rows 判定上限；0 则走建行或达限分支，
        // 达限时整事务回滚（饵费与竿记录一并撤销）
        $u = $pdo->prepare('UPDATE fishing_daily SET casts = casts + 1 WHERE user_id = ? AND day = ? AND casts < ?');
        $u->execute([$uid, $day, $limit]);
        if ($u->rowCount() !== 1) {
            $chk = $pdo->prepare('SELECT casts FROM fishing_daily WHERE user_id = ? AND day = ? LIMIT 1');
            $chk->execute([$uid, $day]);
            $ex = $chk->fetch();
            if ($ex) {
                db_rollback();
                fish_fail('DAILY_CAP', '今日竿数已达上限（' . $limit . ' 竿）');
            }
            try {
                $pdo->prepare('INSERT INTO fishing_daily (user_id, day, casts, cult) VALUES (?,?,1,0)')
                    ->execute([$uid, $day]);
            } catch (Throwable $ie) {
                if (!db_is_unique_violation($ie)) throw $ie;
                $u = $pdo->prepare('UPDATE fishing_daily SET casts = casts + 1 WHERE user_id = ? AND day = ? AND casts < ?');
                $u->execute([$uid, $day, $limit]);
                if ($u->rowCount() !== 1) {
                    db_rollback();
                    fish_fail('DAILY_CAP', '今日竿数已达上限（' . $limit . ' 竿）');
                }
            }
        }
        fish_log($uid, 'FISH_CAST', ['cast_id' => $cid, 'bait' => $bait, 'rarity' => $roll['rarity']]);
        db_commit();
        return ['ok' => true, 'cast_id' => $cid, 'done_at' => $now + FISH_WAIT_SEC, 'wait_sec' => FISH_WAIT_SEC, 'casts_left' => $limit - $daily['casts'] - 1];
    } catch (FishFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->fErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        if (db_is_deadlock($e)) return ['ok' => false, 'err' => 'DB_DEADLOCK', 'msg' => 'deadlock retry'];
        error_log('[fanren2] fish_cast: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P10 wrapper：死锁最多重试 2 次 */
function fish_cast(int $uid, string $bait): array
{
    for ($i = 0; $i < 3; $i++) {
        $r = fish_cast_once($uid, $bait);
        if (($r['err'] ?? '') !== 'DB_DEADLOCK') return $r;
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/** 提竿：服务端时间到点才结算；奖励按预抽鱼算，日修为上限截断；幂等（已结算重提返回 COLLECTED） */
function fish_collect(int $uid): array
{
    $pdo = db();
    db_begin_write();
    try {
        $pend = fish_pending($pdo, $uid);
        if (!$pend) fish_fail('NO_CAST', '没有进行中的竿');
        $now = time();
        if ($now < (int)$pend['done_at']) fish_fail('NOT_READY', '鱼尚未上钩，剩余 ' . ((int)$pend['done_at'] - $now) . ' 秒');
        $key = (string)$pend['fish_key'];
        $def = FISH_CODEX[$key] ?? null;
        if (!$def) fish_fail('BAD_FISH', '鱼获数据异常');
        $daily = fish_daily($pdo, $uid);
        $cult = min($def['cult'], max(0, FISH_DAILY_CULT_CAP - $daily['cult']));
        $blob = fish_get_blob($pdo, $uid);
        if ($blob === null) fish_fail('NO_SAVE', '存档异常');
        $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
        for ($i = 0; $i < $def['mats']; $i++) $wh[] = ['name' => '灵药', 'kind' => '灵药材料', 'value' => 25, 'id' => 'fish-' . $now . '-' . $i];
        if ($def['rarity'] === 'rare') $wh[] = ['name' => $def['name'], 'kind' => '灵鱼', 'value' => 120, 'rare' => true, 'id' => 'fish-rare-' . $now];
        $blob['warehouse'] = $wh;
        $blob['cult'] = (int)($blob['cult'] ?? 0) + $cult;
        fish_put_blob($pdo, $uid, $blob);
        $u = $pdo->prepare("UPDATE fishing_casts SET status = 'collected' WHERE id = ? AND status = 'pending'");
        $u->execute([(int)$pend['id']]);
        if ($u->rowCount() !== 1) fish_fail('ALREADY_COLLECTED', '该竿已结算');
        $st = $pdo->prepare('SELECT status FROM fishing_casts WHERE id = ? LIMIT 1');
        $st->execute([(int)$pend['id']]);
        if ((string)$st->fetchColumn() !== 'collected') fish_fail('ALREADY_COLLECTED', '该竿已结算');
        $drv = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($drv === 'sqlite') {
            $pdo->prepare('INSERT INTO fishing_daily (user_id, day, casts, cult) VALUES (?,?,0,?) ON CONFLICT(user_id, day) DO UPDATE SET cult = cult + ?')
                ->execute([$uid, fish_day(), $cult, $cult]);
        } else {
            $pdo->prepare('INSERT INTO fishing_daily (user_id, day, casts, cult) VALUES (?,?,0,?) ON DUPLICATE KEY UPDATE cult = cult + ?')
                ->execute([$uid, fish_day(), $cult, $cult]);
        }
        $st = $pdo->prepare('INSERT OR IGNORE INTO fishing_codex (user_id, fish_key, first_at) VALUES (?,?,?)');
        if ($drv !== 'sqlite') {
            $st = $pdo->prepare('INSERT IGNORE INTO fishing_codex (user_id, fish_key, first_at) VALUES (?,?,?)');
        }
        $st->execute([$uid, $key, $now]);
        $codex = fish_codex_list($pdo, $uid);
        $caught = 0;
        foreach ($codex as $c) if ($c['caught']) $caught++;
        fish_log($uid, 'FISH_COLLECT', ['cast_id' => (int)$pend['id'], 'fish' => $key, 'cult' => $cult]);
        db_commit();
        return [
            'ok' => true, 'fish_key' => $key, 'fish_name' => $def['name'], 'rarity' => $def['rarity'],
            'cult' => $cult, 'cult_capped' => $cult < $def['cult'], 'mats' => $def['mats'],
            'codex_caught' => $caught, 'codex_total' => count($codex), 'codex_complete' => $caught >= count($codex),
        ];
    } catch (FishFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->fErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] fish_collect: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 鱼竿升档：只能逐档升，服务端扣灵石+材料，竿档记服务端表（不信任客户端 blob 字段） */
function fish_upgrade(int $uid): array
{
    $pdo = db();
    db_begin_write();
    try {
        $tier = fish_rod_tier($pdo, $uid);
        if ($tier >= 2) fish_fail('MAX_LEVEL', '已是金竹竿，无法再升');
        $next = $tier + 1;
        $def = FISH_RODS[$next];
        $blob = fish_get_blob($pdo, $uid);
        if ($blob === null) fish_fail('NO_SAVE', '存档异常');
        if ((int)($blob['stones'] ?? 0) < $def['stones']) fish_fail('INSUFFICIENT_STONES', '灵石不足（需 ' . $def['stones'] . '）');
        foreach ($def['mats'] as $m) {
            if (!fish_take_mat($blob, $m['kind'], $m['n'])) fish_fail('INSUFFICIENT_MATS', '材料不足（需 ' . $m['kind'] . '×' . $m['n'] . '）');
        }
        $blob['stones'] = (int)$blob['stones'] - $def['stones'];
        fish_put_blob($pdo, $uid, $blob);
        $drv = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($drv === 'sqlite') {
            $pdo->prepare('INSERT INTO fishing_profile (user_id, rod_tier, updated_at) VALUES (?,?,?) ON CONFLICT(user_id) DO UPDATE SET rod_tier = ?, updated_at = ?')
                ->execute([$uid, $next, time(), $next, time()]);
        } else {
            $pdo->prepare('INSERT INTO fishing_profile (user_id, rod_tier, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE rod_tier = VALUES(rod_tier), updated_at = VALUES(updated_at)')
                ->execute([$uid, $next, time()]);
        }
        fish_log($uid, 'FISH_UPGRADE', ['rod_tier' => $next]);
        db_commit();
        return ['ok' => true, 'rod_tier' => $next, 'rod_name' => $def['name'], 'daily' => $def['daily']];
    } catch (FishFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->fErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] fish_upgrade: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
