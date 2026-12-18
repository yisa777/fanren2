<?php
/**
 * 凡人修真2 · 灵兽深线服务端（P8）
 * 在现有 beast 系统（存档 blob.beast.list/active，开窍×血脉）之上加一层，不改 pet.js/state.js。
 * 全部收益与状态变化由服务端用服务端时间计算/核验：心情/羁绊衰减、放养到期判定、
 * 兽魂与升星核验、每日上限均以 time() 为准，客户端只发动作、不算奖励。
 * 依赖：db()（db.php）、trade_get_blob/trade_put_blob（api_trade.php，index.php 先 require；
 * 本文件自带直读直写兜底，缺 trade helper 时仍可用）。
 * 错误格式 ['ok'=>false,'err'=>'CODE','msg'=>'中文']；全部 SQL 预处理；写操作走 db_begin_write()。
 */
declare(strict_types=1);

const PETDEEP_MOOD_MAX = 100;
const PETDEEP_BOND_MAX = 100;
const PETDEEP_PET_CAP = 5;      // 每灵兽每日抚摸上限
const PETDEEP_FEED_CAP = 3;     // 每灵兽每日喂养上限
const PETDEEP_FEED_COST = 20;   // 喂养耗灵石
const PETDEEP_FOSTER_DAY_CAP = 2; // 每账号每日放养结算上限
const PETDEEP_FOSTER_TIERS = [
    ['secs' => 7200,  'stones' => 60,  'cult' => 5,  'mats' => 1, 'soul' => 10],
    ['secs' => 21600, 'stones' => 180, 'cult' => 15, 'mats' => 3, 'soul' => 25],
    ['secs' => 43200, 'stones' => 360, 'cult' => 30, 'mats' => 5, 'soul' => 50],
];
const PETDEEP_FOSTER_MATS = ['聚灵草', '赤铜矿', '凝气丹'];
const PETDEEP_STAR_MAX = 5;

class PetDeepFlowEx extends Exception
{
    public string $pErr;
    public function __construct(string $err, string $msg)
    {
        $this->pErr = $err;
        parent::__construct($msg);
    }
}
function petdeep_fail(string $err, string $msg): void
{
    throw new PetDeepFlowEx($err, $msg);
}
function petdeep_blob($pdo, int $uid): ?array
{
    if (function_exists('trade_get_blob')) {
        return trade_get_blob($pdo, $uid);
    }
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}
function petdeep_put_blob($pdo, int $uid, array $blob): void
{
    if (function_exists('trade_put_blob')) {
        trade_put_blob($pdo, $uid, $blob);
        return;
    }
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}
function petdeep_log($pdo, int $uid, string $action, string $detail): void
{
    try {
        $st = $pdo->prepare('INSERT INTO petdeep_log (user_id, action, detail, created_at) VALUES (?, ?, ?, ?)');
        $st->execute([$uid, $action, $detail, time()]);
    } catch (Throwable $e) { /* 日志表缺失不影响主流程 */ }
}
/** 取灵兽行（无则建默认：心情 60、羁绊 10、兽魂 0、星 0），并按服务端时间结算衰减后写回 */
function petdeep_row($pdo, int $uid, int $idx): array
{
    $now = time();
    $st = $pdo->prepare('SELECT * FROM petdeep_beasts WHERE user_id = ? AND beast_idx = ? LIMIT 1');
    $st->execute([$uid, $idx]);
    $row = $st->fetch();
    if (!$row) {
        $st = $pdo->prepare('INSERT INTO petdeep_beasts (user_id, beast_idx, mood, bond, soul, star, last_interact_at, day, pet_today, feed_today, foster_tier, foster_until, updated_at) VALUES (?, ?, 60, 10, 0, 0, ?, ?, 0, 0, NULL, NULL, ?)');
        $st->execute([$uid, $idx, $now, gmdate('Y-m-d', $now), $now]);
        $st = $pdo->prepare('SELECT * FROM petdeep_beasts WHERE user_id = ? AND beast_idx = ? LIMIT 1');
        $st->execute([$uid, $idx]);
        $row = $st->fetch();
    }
    // 衰减：心情每小时 -1，羁绊每天 -1（服务端时间锚点 last_interact_at）
    $elapsed = max(0, $now - (int)$row['last_interact_at']);
    $mood = max(0, (int)$row['mood'] - (int)floor($elapsed / 3600));
    $bond = max(0, (int)$row['bond'] - (int)floor($elapsed / 86400));
    if ($mood !== (int)$row['mood'] || $bond !== (int)$row['bond']) {
        $st = $pdo->prepare('UPDATE petdeep_beasts SET mood = ?, bond = ?, last_interact_at = ?, updated_at = ? WHERE user_id = ? AND beast_idx = ?');
        $st->execute([$mood, $bond, $now, $now, $uid, $idx]);
        $row['mood'] = $mood;
        $row['bond'] = $bond;
        $row['last_interact_at'] = $now;
    }
    $today = gmdate('Y-m-d', $now);
    if ((string)$row['day'] !== $today) {
        $st = $pdo->prepare('UPDATE petdeep_beasts SET day = ?, pet_today = 0, feed_today = 0, updated_at = ? WHERE user_id = ? AND beast_idx = ?');
        $st->execute([$today, $now, $uid, $idx]);
        $row['day'] = $today;
        $row['pet_today'] = 0;
        $row['feed_today'] = 0;
    }
    return $row;
}
function petdeep_view(array $row): array
{
    return [
        'idx' => (int)$row['beast_idx'],
        'mood' => (int)$row['mood'],
        'bond' => (int)$row['bond'],
        'soul' => (int)$row['soul'],
        'star' => (int)$row['star'],
        'foster' => ($row['foster_until'] !== null && $row['foster_tier'] !== null)
            ? ['tier' => (int)$row['foster_tier'], 'until' => (int)$row['foster_until']]
            : null,
    ];
}
/** 校验存档里确有该灵兽，返回 [blob, beast]；无存档/无灵兽直接报错 */
function petdeep_require_beast($pdo, int $uid, int $idx): array
{
    $blob = petdeep_blob($pdo, $uid);
    if ($blob === null) petdeep_fail('NO_SAVE', '暂无云端存档');
    $list = $blob['beast']['list'] ?? null;
    if (!is_array($list) || !isset($list[$idx]) || !is_array($list[$idx])) {
        petdeep_fail('NO_BEAST', '灵兽不存在');
    }
    return [$blob, $list[$idx]];
}
function petdeep_max_lv(array $beast): int
{
    return 20 + ((int)($beast['kaiqiao'] ?? 0)) * 10;
}
/** 状态查询：返回全部灵兽深线行（衰减后） */
function petdeep_status(int $uid): array
{
    $pdo = db();
    $blob = petdeep_blob($pdo, $uid);
    $list = ($blob && is_array($blob['beast']['list'] ?? null)) ? $blob['beast']['list'] : [];
    $out = [];
    foreach (array_keys($list) as $i) {
        $out[] = petdeep_view(petdeep_row($pdo, $uid, (int)$i));
    }
    return ['ok' => true, 'beasts' => $out];
}
/** 互动：抚摸（免费）/喂养（耗 20 灵石），各有每日上限；心情/羁绊服务端加 */
function petdeep_interact(int $uid, $idx, $kind): array
{
    $idx = (int)$idx;
    if ($idx < 0) petdeep_fail('BAD_BEAST', '灵兽序号非法');
    if ($kind !== 'pet' && $kind !== 'feed') petdeep_fail('BAD_KIND', '互动类型非法');
    $pdo = db();
    db_begin_write();
    try {
        [$blob, $beast] = petdeep_require_beast($pdo, $uid, $idx);
        $row = petdeep_row($pdo, $uid, $idx);
        $now = time();
        if ($kind === 'pet') {
            if ((int)$row['pet_today'] >= PETDEEP_PET_CAP) petdeep_fail('DAILY_CAP', '今日抚摸次数已满');
            $mood = min(PETDEEP_MOOD_MAX, (int)$row['mood'] + 10);
            $bond = min(PETDEEP_BOND_MAX, (int)$row['bond'] + 3);
            $st = $pdo->prepare('UPDATE petdeep_beasts SET mood = ?, bond = ?, pet_today = pet_today + 1, last_interact_at = ?, updated_at = ? WHERE user_id = ? AND beast_idx = ?');
            $st->execute([$mood, $bond, $now, $now, $uid, $idx]);
        } else {
            if ((int)$row['feed_today'] >= PETDEEP_FEED_CAP) petdeep_fail('DAILY_CAP', '今日喂养次数已满');
            if ((int)($blob['stones'] ?? 0) < PETDEEP_FEED_COST) petdeep_fail('INSUFFICIENT_STONES', '灵石不足');
            $blob['stones'] = (int)$blob['stones'] - PETDEEP_FEED_COST;
            petdeep_put_blob($pdo, $uid, $blob);
            $mood = min(PETDEEP_MOOD_MAX, (int)$row['mood'] + 15);
            $bond = min(PETDEEP_BOND_MAX, (int)$row['bond'] + 5);
            $st = $pdo->prepare('UPDATE petdeep_beasts SET mood = ?, bond = ?, feed_today = feed_today + 1, last_interact_at = ?, updated_at = ? WHERE user_id = ? AND beast_idx = ?');
            $st->execute([$mood, $bond, $now, $now, $uid, $idx]);
        }
        petdeep_log($pdo, $uid, 'interact_' . $kind, json_encode(['beast_idx' => $idx], JSON_UNESCAPED_UNICODE));
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    $row = petdeep_row($pdo, $uid, $idx);
    return ['ok' => true, 'beast' => petdeep_view($row)];
}
/** 放养派出：选 0=2h / 1=6h / 2=12h 档；同灵兽同时只能有一单 */
function petdeep_foster_start(int $uid, $idx, $tier): array
{
    $idx = (int)$idx;
    $tier = (int)$tier;
    if ($idx < 0 || !isset(PETDEEP_FOSTER_TIERS[$tier])) petdeep_fail('BAD_PARAM', '放养参数非法');
    $pdo = db();
    db_begin_write();
    try {
        petdeep_require_beast($pdo, $uid, $idx);
        $row = petdeep_row($pdo, $uid, $idx);
        if ($row['foster_until'] !== null) petdeep_fail('ALREADY_FOSTER', '该灵兽已在放养中');
        $until = time() + PETDEEP_FOSTER_TIERS[$tier]['secs'];
        $st = $pdo->prepare('UPDATE petdeep_beasts SET foster_tier = ?, foster_until = ?, updated_at = ? WHERE user_id = ? AND beast_idx = ?');
        $st->execute([$tier, $until, time(), $uid, $idx]);
        petdeep_log($pdo, $uid, 'foster_start', json_encode(['beast_idx' => $idx, 'tier' => $tier], JSON_UNESCAPED_UNICODE));
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    $row = petdeep_row($pdo, $uid, $idx);
    return ['ok' => true, 'beast' => petdeep_view($row)];
}
/** 提前召回：服务端直接清单，不结算（到期前 claim 同样拒收，见 foster_claim） */
function petdeep_foster_recall(int $uid, $idx): array
{
    $idx = (int)$idx;
    $pdo = db();
    db_begin_write();
    try {
        petdeep_require_beast($pdo, $uid, $idx);
        $row = petdeep_row($pdo, $uid, $idx);
        if ($row['foster_until'] === null) petdeep_fail('NO_FOSTER', '该灵兽不在放养中');
        $st = $pdo->prepare('UPDATE petdeep_beasts SET foster_tier = NULL, foster_until = NULL, updated_at = ? WHERE user_id = ? AND beast_idx = ?');
        $st->execute([time(), $uid, $idx]);
        petdeep_log($pdo, $uid, 'foster_recall', json_encode(['beast_idx' => $idx], JSON_UNESCAPED_UNICODE));
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    $row = petdeep_row($pdo, $uid, $idx);
    return ['ok' => true, 'beast' => petdeep_view($row)];
}
/** 放养结算：服务端时间判定到期；未到期拒收；到期按档发灵石/修为/材料，满级灵兽另得兽魂 */
function petdeep_foster_claim(int $uid, $idx): array
{
    $idx = (int)$idx;
    $pdo = db();
    db_begin_write();
    try {
        [$blob, $beast] = petdeep_require_beast($pdo, $uid, $idx);
        $row = petdeep_row($pdo, $uid, $idx);
        if ($row['foster_until'] === null || $row['foster_tier'] === null) petdeep_fail('NO_FOSTER', '该灵兽不在放养中');
        $now = time();
        if ($now < (int)$row['foster_until']) petdeep_fail('NOT_READY', '放养未到期，提前召回不结算');
        $today = gmdate('Y-m-d', $now);
        // 日上限按日志统计：created_at 当天 0 点（UTC）起的结算数
        $dayStart = (int)strtotime($today . ' UTC');
        $st = $pdo->prepare("SELECT COUNT(*) FROM petdeep_log WHERE user_id = ? AND action = 'foster_claim' AND created_at >= ?");
        $st->execute([$uid, $dayStart]);
        $claimsToday = (int)$st->fetchColumn();
        if ($claimsToday >= PETDEEP_FOSTER_DAY_CAP) petdeep_fail('DAILY_CAP', '今日放养结算已满');
        $tier = (int)$row['foster_tier'];
        $t = PETDEEP_FOSTER_TIERS[$tier];
        $q = (int)($beast['q'] ?? 1);
        $stones = $t['stones'] + $q * 10;
        $mats = [];
        for ($k = 0; $k < $t['mats']; $k++) {
            $mats[] = PETDEEP_FOSTER_MATS[($claimsToday + $k) % count(PETDEEP_FOSTER_MATS)];
        }
        $soul = 0;
        if ((int)($beast['lv'] ?? 0) >= petdeep_max_lv($beast)) {
            $soul = $t['soul'];
        }
        $blob['stones'] = (int)($blob['stones'] ?? 0) + $stones;
        $blob['cult'] = (int)($blob['cult'] ?? 0) + $t['cult'];
        if (!isset($blob['warehouse']) || !is_array($blob['warehouse'])) $blob['warehouse'] = [];
        foreach ($mats as $mn) {
            $blob['warehouse'][] = ['name' => $mn, 'kind' => '材料', 'value' => 25, 'id' => 'pd' . $now . mt_rand(1000, 9999)];
        }
        petdeep_put_blob($pdo, $uid, $blob);
        $st = $pdo->prepare('UPDATE petdeep_beasts SET soul = soul + ?, foster_tier = NULL, foster_until = NULL, updated_at = ? WHERE user_id = ? AND beast_idx = ?');
        $st->execute([$soul, $now, $uid, $idx]);
        petdeep_log($pdo, $uid, 'foster_claim', json_encode(['beast_idx' => $idx, 'tier' => $tier], JSON_UNESCAPED_UNICODE));
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    $row = petdeep_row($pdo, $uid, $idx);
    return ['ok' => true, 'beast' => petdeep_view($row),
        'reward' => ['stones' => $stones, 'cult' => $t['cult'], 'mats' => $mats, 'soul' => $soul]];
}
/** 通灵升星：满级方可升；兽魂 + 灵石服务端双重核验；上限 5 星，每星 +4% 灵兽加成 */
function petdeep_star(int $uid, $idx): array
{
    $idx = (int)$idx;
    $pdo = db();
    db_begin_write();
    try {
        [$blob, $beast] = petdeep_require_beast($pdo, $uid, $idx);
        $row = petdeep_row($pdo, $uid, $idx);
        $star = (int)$row['star'];
        if ($star >= PETDEEP_STAR_MAX) petdeep_fail('STAR_MAX', '已达通灵 5 星上限');
        if ((int)($beast['lv'] ?? 0) < petdeep_max_lv($beast)) petdeep_fail('NOT_MAX_LV', '灵兽未满级，不可升星');
        $needSoul = 100 * ($star + 1);
        $needStones = 200 * ($star + 1);
        if ((int)$row['soul'] < $needSoul) petdeep_fail('INSUFFICIENT_SOUL', '兽魂不足');
        if ((int)($blob['stones'] ?? 0) < $needStones) petdeep_fail('INSUFFICIENT_STONES', '灵石不足');
        $blob['stones'] = (int)$blob['stones'] - $needStones;
        petdeep_put_blob($pdo, $uid, $blob);
        $st = $pdo->prepare('UPDATE petdeep_beasts SET soul = soul - ?, star = star + 1, updated_at = ? WHERE user_id = ? AND beast_idx = ?');
        $st->execute([$needSoul, time(), $uid, $idx]);
        petdeep_log($pdo, $uid, 'star_up', json_encode(['beast_idx' => $idx, 'star' => $star + 1], JSON_UNESCAPED_UNICODE));
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    $row = petdeep_row($pdo, $uid, $idx);
    return ['ok' => true, 'beast' => petdeep_view($row)];
}
