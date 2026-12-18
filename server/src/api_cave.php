<?php
/**
 * 凡人修真2 · 洞府经营服务端（P8，新系统）
 * API（路由见 WIRING.md，全部需登录，user_id 取自 token）：
 *   GET  /api/cave/status            本人洞府状态（未开辟时 opened=false）
 *   POST /api/cave/open              开辟洞府（一次性，2000 灵石）
 *   POST /api/cave/upgrade {line}    升级一条线（灵石+材料，服务端扣）
 *   POST /api/cave/sow {plot,seed}   药园播种（服务端时间起算）
 *   POST /api/cave/harvest {plot}    采药（服务端重算成熟与产量，日上限 12）
 *   GET  /api/cave/visit?uid=..|name=..  查看他人洞府公开信息（只读，不含灵石/仓库）
 *   POST /api/cave/message {target_id|target_name, content} 留言（对方可见）
 *   GET  /api/cave/messages           本人收到的留言（最新 50 条）
 * 约定：所有收益/扣费都在服务端事务内改服务端存档 blob + 本系统表；
 * 客户端只做展示与请求，不算奖励。日期用服务端 date('Y-m-d')。
 * 敏感词：优先复用 api_chat.php 的 chat_filter()（index.php 须先 require 它），
 * 未加载时走本文件小幅 fallback 表（生产接线后以 chat_filter 为准）。
 */
declare(strict_types=1);

const CAVE_OPEN_COST = 2000;
const CAVE_DAILY_HARVEST_CAP = 12;
const CAVE_MSG_PER_TARGET_DAY = 5;
const CAVE_MSG_PER_SENDER_DAY = 20;
const CAVE_MSG_RATE_SEC = 10;
const CAVE_MSG_MAX_LEN = 200;

/** 五条升级线：baseStone=升 1 级基准灵石，matKind=材料种类，matPer=每级材料系数。
 *  费用公式：stones = baseStone*(lv+1)，mats = matPer*(lv+1)。 */
const CAVE_LINES = [
    'lingmai'  => ['name' => '灵脉', 'max' => 5, 'baseStone' => 800, 'matKind' => '灵药材料', 'matPer' => 2],
    'jingshi'  => ['name' => '静室', 'max' => 5, 'baseStone' => 600, 'matKind' => '淬炼材',   'matPer' => 2],
    'danfang'  => ['name' => '丹房', 'max' => 5, 'baseStone' => 600, 'matKind' => '灵药材料', 'matPer' => 2],
    'qishi'    => ['name' => '器室', 'max' => 5, 'baseStone' => 700, 'matKind' => '淬炼材',   'matPer' => 2],
    'dazhen'   => ['name' => '大阵', 'max' => 5, 'baseStone' => 900, 'matKind' => '灵药材料', 'matPer' => 2],
];

/** 种子：grow=生长秒数，cost=播种灵石，mats=基础产量（灵药材料数），cult=基础修为。
 *  产量加成：灵脉每级 +10% 材料（向下取整）；修为加成：丹房每级 +5%（四舍五入）。 */
const CAVE_SEEDS = [
    'julingcao' => ['name' => '聚灵草', 'grow' => 1800,  'cost' => 20,  'mats' => 2, 'cult' => 5],
    'qingyuzhi' => ['name' => '青玉芝', 'grow' => 7200,  'cost' => 80,  'mats' => 3, 'cult' => 12],
    'zijinshen' => ['name' => '紫金参', 'grow' => 28800, 'cost' => 200, 'mats' => 5, 'cult' => 30],
];

class CaveFlowEx extends Exception
{
    public string $cErr;
    public function __construct(string $err, string $msg)
    {
        $this->cErr = $err;
        parent::__construct($msg);
    }
}
function cave_fail(string $err, string $msg): void
{
    throw new CaveFlowEx($err, $msg);
}
function cave_day(): string
{
    return date('Y-m-d');
}
function cave_log(int $uid, string $action, array $detail = []): void
{
    if (function_exists('ac_log')) {
        try { ac_log($uid, $action, $detail); } catch (Throwable $e) {}
    }
}
function cave_get_blob($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}
function cave_put_blob($pdo, int $uid, array $blob): void
{
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}
/** 仓库中按 kind 计数（与 trade 的 warehouse 结构一致） */
function cave_count_mat(array $blob, string $kind): int
{
    $n = 0;
    foreach (($blob['warehouse'] ?? []) as $it) {
        if (is_array($it) && (string)($it['kind'] ?? '') === $kind) $n++;
    }
    return $n;
}
/** 从仓库移除 n 件某 kind 材料；不足返回 false（不改 blob） */
function cave_take_mat(array &$blob, string $kind, int $n): bool
{
    if (cave_count_mat($blob, $kind) < $n) return false;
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
function cave_get_row($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT * FROM caves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    return $r ?: null;
}
function cave_lines_of(?array $row): array
{
    $lines = ['lingmai' => 0, 'jingshi' => 0, 'danfang' => 0, 'qishi' => 0, 'dazhen' => 0];
    if ($row) {
        $d = json_decode((string)($row['lines_json'] ?? ''), true);
        if (is_array($d)) foreach ($lines as $k => $v) $lines[$k] = max(0, min(CAVE_LINES[$k]['max'], (int)($d[$k] ?? 0)));
    }
    return $lines;
}
function cave_plots_unlocked(array $lines): int
{
    return 2 + (int)$lines['lingmai']; // 基础 2 块，灵脉每级 +1，上限 7
}
function cave_plots_of($pdo, int $uid): array
{
    $st = $pdo->prepare('SELECT * FROM cave_plots WHERE user_id = ? ORDER BY plot ASC');
    $st->execute([$uid]);
    return $st->fetchAll();
}
function cave_daily_harvests($pdo, int $uid): int
{
    $st = $pdo->prepare('SELECT harvests FROM cave_daily WHERE user_id = ? AND day = ? LIMIT 1');
    $st->execute([$uid, cave_day()]);
    $r = $st->fetch();
    return $r ? (int)$r['harvests'] : 0;
}
function cave_filter(string $content): string
{
    if (function_exists('chat_filter')) {
        try { return chat_filter($content); } catch (Throwable $e) {}
    }
    return str_replace(['傻逼', '脑残', '外挂', '代练', '骗子', '去死'], '***', $content);
}
function cave_ulen(string $s): int
{
    $n = preg_match_all('/./us', $s);
    return $n === false ? strlen($s) : $n;
}

/** GET 状态：未开辟返回 opened=false，不建行 */
function cave_status(int $uid): array
{
    $pdo = db();
    $row = cave_get_row($pdo, $uid);
    if (!$row) return ['ok' => true, 'opened' => false];
    $lines = cave_lines_of($row);
    $plots = [];
    foreach (cave_plots_of($pdo, $uid) as $p) {
        $plots[] = [
            'plot' => (int)$p['plot'], 'seed' => $p['seed'] ? (string)$p['seed'] : null,
            'seed_name' => $p['seed'] ? (CAVE_SEEDS[(string)$p['seed']]['name'] ?? (string)$p['seed']) : null,
            'status' => (string)$p['status'], 'done_at' => (int)$p['done_at'],
            'ready' => $p['seed'] && (string)$p['status'] === 'growing' && time() >= (int)$p['done_at'],
        ];
    }
    $totalLv = array_sum($lines);
    return [
        'ok' => true, 'opened' => true, 'lines' => $lines, 'total_lv' => $totalLv,
        'attr_bonus_pct' => round($totalLv * 0.2, 1), // 全属性加成展示值（%），接入 stats 见 WIRING
        'plots_unlocked' => cave_plots_unlocked($lines), 'plots' => $plots,
        'harvests_today' => cave_daily_harvests($pdo, $uid), 'harvest_cap' => CAVE_DAILY_HARVEST_CAP,
        'now' => time(),
    ];
}

/** 开辟洞府：一次性 2000 灵石，建 caves 行 + 7 块空地块行 */
function cave_open(int $uid): array
{
    $pdo = db();
    db_begin_write();
    try {
        if (cave_get_row($pdo, $uid)) cave_fail('ALREADY_OPENED', '洞府已开辟');
        $blob = cave_get_blob($pdo, $uid);
        if ($blob === null) cave_fail('NO_SAVE', '请先同步一次存档再开辟洞府');
        if ((int)($blob['stones'] ?? 0) < CAVE_OPEN_COST) cave_fail('INSUFFICIENT_STONES', '灵石不足（需 ' . CAVE_OPEN_COST . '）');
        $blob['stones'] = (int)$blob['stones'] - CAVE_OPEN_COST;
        cave_put_blob($pdo, $uid, $blob);
        $now = time();
        $pdo->prepare('INSERT INTO caves (user_id, lines_json, is_public, created_at, updated_at) VALUES (?,?,?,?,?)')
            ->execute([$uid, json_encode(['lingmai' => 0, 'jingshi' => 0, 'danfang' => 0, 'qishi' => 0, 'dazhen' => 0], JSON_UNESCAPED_UNICODE), 1, $now, $now]);
        for ($i = 0; $i < 7; $i++) {
            $pdo->prepare('INSERT INTO cave_plots (user_id, plot, seed, planted_at, done_at, status) VALUES (?,?,?,?,?,?)')
                ->execute([$uid, $i, null, 0, 0, 'empty']);
        }
        cave_log($uid, 'CAVE_OPEN', ['cost' => CAVE_OPEN_COST]);
        db_commit();
        return ['ok' => true, 'cost' => CAVE_OPEN_COST];
    } catch (CaveFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->cErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] cave_open: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 升级一条线：等级上限 + 灵石 + 材料三重校验，服务端扣费 */
function cave_upgrade(int $uid, string $line): array
{
    $pdo = db();
    db_begin_write();
    try {
        if (!isset(CAVE_LINES[$line])) cave_fail('BAD_LINE', '升级线不存在');
        $row = cave_get_row($pdo, $uid);
        if (!$row) cave_fail('NOT_OPENED', '请先开辟洞府');
        $lines = cave_lines_of($row);
        $lv = $lines[$line];
        $def = CAVE_LINES[$line];
        if ($lv >= $def['max']) cave_fail('MAX_LEVEL', $def['name'] . '已满级');
        $stones = $def['baseStone'] * ($lv + 1);
        $mats = $def['matPer'] * ($lv + 1);
        $blob = cave_get_blob($pdo, $uid);
        if ($blob === null) cave_fail('NO_SAVE', '存档异常');
        if ((int)($blob['stones'] ?? 0) < $stones) cave_fail('INSUFFICIENT_STONES', '灵石不足（需 ' . $stones . '）');
        if (!cave_take_mat($blob, $def['matKind'], $mats)) cave_fail('INSUFFICIENT_MATS', '材料不足（需 ' . $def['matKind'] . '×' . $mats . '）');
        $blob['stones'] = (int)$blob['stones'] - $stones;
        cave_put_blob($pdo, $uid, $blob);
        $lines[$line] = $lv + 1;
        $pdo->prepare('UPDATE caves SET lines_json = ?, updated_at = ? WHERE user_id = ?')
            ->execute([json_encode($lines, JSON_UNESCAPED_UNICODE), time(), $uid]);
        cave_log($uid, 'CAVE_UPGRADE', ['line' => $line, 'lv' => $lv + 1, 'stones' => $stones, 'mats' => $mats]);
        db_commit();
        return ['ok' => true, 'line' => $line, 'lv' => $lv + 1, 'stones' => $stones, 'mats' => $mats];
    } catch (CaveFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->cErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] cave_upgrade: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 播种：地块须已解锁且为空，扣播种灵石，服务端时间起算 */
function cave_sow(int $uid, int $plot, string $seed): array
{
    $pdo = db();
    db_begin_write();
    try {
        if (!isset(CAVE_SEEDS[$seed])) cave_fail('BAD_SEED', '种子不存在');
        $row = cave_get_row($pdo, $uid);
        if (!$row) cave_fail('NOT_OPENED', '请先开辟洞府');
        $lines = cave_lines_of($row);
        if ($plot < 0 || $plot >= cave_plots_unlocked($lines)) cave_fail('PLOT_LOCKED', '该地块尚未解锁（随灵脉等级解锁）');
        $st = $pdo->prepare('SELECT * FROM cave_plots WHERE user_id = ? AND plot = ? LIMIT 1');
        $st->execute([$uid, $plot]);
        $p = $st->fetch();
        if (!$p || (string)$p['status'] !== 'empty') cave_fail('PLOT_BUSY', '该地块已有作物');
        $def = CAVE_SEEDS[$seed];
        $blob = cave_get_blob($pdo, $uid);
        if ($blob === null) cave_fail('NO_SAVE', '存档异常');
        if ((int)($blob['stones'] ?? 0) < $def['cost']) cave_fail('INSUFFICIENT_STONES', '灵石不足（需 ' . $def['cost'] . '）');
        $blob['stones'] = (int)$blob['stones'] - $def['cost'];
        cave_put_blob($pdo, $uid, $blob);
        $now = time();
        $pdo->prepare('UPDATE cave_plots SET seed = ?, planted_at = ?, done_at = ?, status = ? WHERE user_id = ? AND plot = ?')
            ->execute([$seed, $now, $now + $def['grow'], 'growing', $uid, $plot]);
        cave_log($uid, 'CAVE_SOW', ['plot' => $plot, 'seed' => $seed]);
        db_commit();
        return ['ok' => true, 'plot' => $plot, 'seed' => $seed, 'done_at' => $now + $def['grow'], 'grow' => $def['grow']];
    } catch (CaveFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->cErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] cave_sow: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 采药：服务端重算成熟（now>=done_at）与产量，日上限 12，奖励写服务端 blob */
function cave_harvest_once(int $uid, int $plot): array
{
    $pdo = db();
    db_begin_write();
    try {
        // P10：入口先锁 saves 行，同用户并发采药串行化
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) cave_fail('NO_SAVE', '存档异常');
        $row = cave_get_row($pdo, $uid);
        if (!$row) cave_fail('NOT_OPENED', '请先开辟洞府');
        $lines = cave_lines_of($row);
        $st = $pdo->prepare('SELECT * FROM cave_plots WHERE user_id = ? AND plot = ? LIMIT 1');
        $st->execute([$uid, $plot]);
        $p = $st->fetch();
        if (!$p || (string)$p['status'] !== 'growing' || !$p['seed']) cave_fail('NOT_GROWING', '该地块没有生长中的作物');
        $now = time();
        if ($now < (int)$p['done_at']) cave_fail('NOT_READY', '作物尚未成熟，剩余 ' . ((int)$p['done_at'] - $now) . ' 秒');
        $def = CAVE_SEEDS[(string)$p['seed']];
        $mats = $def['mats'] + (int)floor($def['mats'] * (int)$lines['lingmai'] * 0.10);
        $cult = (int)round($def['cult'] * (1 + (int)$lines['danfang'] * 0.05));
        // P10：采药日次改条件递增（WHERE harvests<12，rowCount 定成败），
        // 0 则走建行或达限分支；达限时整事务回滚，不发奖励
        $day = cave_day();
        $u = $pdo->prepare('UPDATE cave_daily SET harvests = harvests + 1 WHERE user_id = ? AND day = ? AND harvests < ?');
        $u->execute([$uid, $day, CAVE_DAILY_HARVEST_CAP]);
        if ($u->rowCount() !== 1) {
            $chk = $pdo->prepare('SELECT harvests FROM cave_daily WHERE user_id = ? AND day = ? LIMIT 1');
            $chk->execute([$uid, $day]);
            if ($chk->fetch()) {
                db_rollback();
                cave_fail('DAILY_CAP', '今日采药已达上限（' . CAVE_DAILY_HARVEST_CAP . ' 次）');
            }
            try {
                $pdo->prepare('INSERT INTO cave_daily (user_id, day, harvests) VALUES (?,?,1)')
                    ->execute([$uid, $day]);
            } catch (Throwable $ie) {
                if (!db_is_unique_violation($ie)) throw $ie;
                $u = $pdo->prepare('UPDATE cave_daily SET harvests = harvests + 1 WHERE user_id = ? AND day = ? AND harvests < ?');
                $u->execute([$uid, $day, CAVE_DAILY_HARVEST_CAP]);
                if ($u->rowCount() !== 1) {
                    db_rollback();
                    cave_fail('DAILY_CAP', '今日采药已达上限（' . CAVE_DAILY_HARVEST_CAP . ' 次）');
                }
            }
        }
        $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
        for ($i = 0; $i < $mats; $i++) $wh[] = ['name' => $def['name'], 'kind' => '灵药材料', 'value' => 25, 'id' => 'cave-' . $now . '-' . $plot . '-' . $i];
        $blob['warehouse'] = $wh;
        $blob['cult'] = (int)($blob['cult'] ?? 0) + $cult;
        cave_put_blob($pdo, $uid, $blob);
        // P10：采药认领改条件 UPDATE（growing 且已成熟才翻为空地），rowCount=1 才算成功；
        // 0 则重读区分 NOT_GROWING / NOT_READY / 已被采（整事务回滚，日次与奖励一并撤销）
        $u = $pdo->prepare("UPDATE cave_plots SET seed = NULL, planted_at = 0, done_at = 0, status = 'empty' WHERE user_id = ? AND plot = ? AND status = 'growing' AND done_at <= ?");
        $u->execute([$uid, $plot, $now]);
        if ($u->rowCount() !== 1) {
            db_rollback();
            $st = $pdo->prepare('SELECT * FROM cave_plots WHERE user_id = ? AND plot = ? LIMIT 1');
            $st->execute([$uid, $plot]);
            $p2 = $st->fetch();
            if (!$p2 || (string)$p2['status'] !== 'growing' || !$p2['seed']) cave_fail('NOT_GROWING', '该地块没有生长中的作物');
            cave_fail('NOT_READY', '作物尚未成熟，剩余 ' . max(0, (int)$p2['done_at'] - $now) . ' 秒');
        }
        cave_log($uid, 'CAVE_HARVEST', ['plot' => $plot, 'seed' => (string)$p['seed'], 'mats' => $mats, 'cult' => $cult]);
        db_commit();
        return ['ok' => true, 'plot' => $plot, 'seed' => (string)$p['seed'], 'mats' => $mats, 'cult' => $cult];
    } catch (CaveFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->cErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        if (db_is_deadlock($e)) return ['ok' => false, 'err' => 'DB_DEADLOCK', 'msg' => 'deadlock retry'];
        error_log('[fanren2] cave_harvest: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P10 wrapper：死锁最多重试 2 次 */
function cave_harvest(int $uid, int $plot): array
{
    for ($i = 0; $i < 3; $i++) {
        $r = cave_harvest_once($uid, $plot);
        if (($r['err'] ?? '') !== 'DB_DEADLOCK') return $r;
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/** 拜访：只返回公开信息（等级线、地块数、总等级、留言数），绝不含灵石/仓库/存档 */
function cave_visit(int $uid, int $targetId, string $targetName): array
{
    $pdo = db();
    if ($targetId <= 0 && $targetName !== '') {
        $st = $pdo->prepare('SELECT id FROM users WHERE name = ? LIMIT 1');
        $st->execute([$targetName]);
        $r = $st->fetch();
        if ($r) $targetId = (int)$r['id'];
    }
    if ($targetId <= 0) return ['ok' => false, 'err' => 'NOT_FOUND', 'msg' => '找不到该道友'];
    $st = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
    $st->execute([$targetId]);
    $u = $st->fetch();
    if (!$u) return ['ok' => false, 'err' => 'NOT_FOUND', 'msg' => '找不到该道友'];
    $row = cave_get_row($pdo, $targetId);
    if (!$row) return ['ok' => false, 'err' => 'NOT_OPENED', 'msg' => '对方尚未开辟洞府'];
    $lines = cave_lines_of($row);
    $st = $pdo->prepare('SELECT COUNT(*) FROM cave_msgs WHERE target_id = ?');
    $st->execute([$targetId]);
    return [
        'ok' => true, 'target_id' => $targetId, 'target_name' => (string)$u['name'],
        'lines' => $lines, 'total_lv' => array_sum($lines),
        'plots_unlocked' => cave_plots_unlocked($lines),
        'attr_bonus_pct' => round(array_sum($lines) * 0.2, 1),
        'message_count' => (int)$st->fetchColumn(),
    ];
}

/** 留言：对方可见（仅对方 inbox 可读）；单人对单人每日 5 条，单人每日总计 20 条，10 秒频率 */
function cave_message_send(int $uid, int $targetId, string $targetName, string $content): array
{
    $pdo = db();
    db_begin_write();
    try {
        if ($targetId <= 0 && $targetName !== '') {
            $st = $pdo->prepare('SELECT id FROM users WHERE name = ? LIMIT 1');
            $st->execute([$targetName]);
            $r = $st->fetch();
            if ($r) $targetId = (int)$r['id'];
        }
        if ($targetId <= 0) cave_fail('NOT_FOUND', '找不到该道友');
        if ($targetId === $uid) cave_fail('CANNOT_SELF', '不能给自己的洞府留言');
        $st = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
        $st->execute([$targetId]);
        if (!$st->fetch()) cave_fail('NOT_FOUND', '找不到该道友');
        if (!cave_get_row($pdo, $targetId)) cave_fail('NOT_OPENED', '对方尚未开辟洞府');
        $content = trim($content);
        if ($content === '' || cave_ulen($content) > CAVE_MSG_MAX_LEN) cave_fail('BAD_CONTENT', '留言须为 1~200 字');
        $now = time();
        $day = cave_day();
        $st = $pdo->prepare('SELECT COUNT(*) FROM cave_msgs WHERE sender_id = ? AND target_id = ? AND day = ?');
        $st->execute([$uid, $targetId, $day]);
        if ((int)$st->fetchColumn() >= CAVE_MSG_PER_TARGET_DAY) cave_fail('DAILY_CAP', '今日给该道友的留言已达上限（' . CAVE_MSG_PER_TARGET_DAY . ' 条）');
        $st = $pdo->prepare('SELECT COUNT(*) FROM cave_msgs WHERE sender_id = ? AND day = ?');
        $st->execute([$uid, $day]);
        if ((int)$st->fetchColumn() >= CAVE_MSG_PER_SENDER_DAY) cave_fail('DAILY_CAP', '今日留言总数已达上限（' . CAVE_MSG_PER_SENDER_DAY . ' 条）');
        $st = $pdo->prepare('SELECT MAX(created_at) FROM cave_msgs WHERE sender_id = ?');
        $st->execute([$uid]);
        $last = (int)$st->fetchColumn();
        if ($last > 0 && $now - $last < CAVE_MSG_RATE_SEC) cave_fail('RATE_LIMIT', '留言太频繁，请 ' . (CAVE_MSG_RATE_SEC - ($now - $last)) . ' 秒后再试');
        $safe = cave_filter($content);
        $st = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
        $st->execute([$uid]);
        $senderName = ($r = $st->fetch()) ? (string)$r['name'] : '无名氏';
        $pdo->prepare('INSERT INTO cave_msgs (sender_id, sender_name, target_id, content, day, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $senderName, $targetId, $safe, $day, $now]);
        $mid = (int)$pdo->lastInsertId();
        cave_log($uid, 'CAVE_MSG', ['target_id' => $targetId, 'msg_id' => $mid]);
        db_commit();
        return ['ok' => true, 'msg_id' => $mid, 'content' => $safe];
    } catch (CaveFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->cErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] cave_message_send: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 本人收到的留言：仅 target_id=本人可读，最新 50 条 */
function cave_messages(int $uid): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT id, sender_id, sender_name, content, created_at FROM cave_msgs WHERE target_id = ? ORDER BY id DESC LIMIT 50');
    $st->execute([$uid]);
    $list = [];
    foreach ($st->fetchAll() as $r) {
        $list[] = ['id' => (int)$r['id'], 'sender_id' => (int)$r['sender_id'], 'sender_name' => (string)$r['sender_name'], 'content' => (string)$r['content'], 'created_at' => (int)$r['created_at']];
    }
    return ['ok' => true, 'list' => $list];
}
