<?php
/**
 * P12 坐骑 + 经脉 · 服务端 API（2026-11-02）
 *
 * 权威口径见 docs/P12 实施报告：映射表与缺口默认值清单。
 * 一切进阶掷骰、打穴顺序、真气结算、日限均以服务端 blob + p12_state 表为准，
 * 客户端只展示、不自算。写回走 trade_put_blob（不升 version，沿 petdeep 模式），
 * 客户端以服务端返回为准同步本地状态后再存档，避免 30 秒自动上传覆盖服务端结算。
 *
 * 段↔档对应表（显式常量，见 p12_segment）：
 *   境界档下标 realm（0~17，对应 config.js realmRanks 18 档）→ 段 = floor(realm/2)+1，
 *   即档 0~1 为段 1、2~3 为段 2、4~5 为段 3、6~7 为段 4、8~9 为段 5、
 *   10~11 为段 6、12~13 为段 7、14~15 为段 8、16~17 为段 9。
 * 硬门槛（目标段，即突破后要进入的段）：≥4 需前 4 经全通；≥7 需任脉全通；
 * ≥9 需督脉全通（单调叠加）。被挡时不扣资源、不挂层（见 breakrisk_attempt 内 P12 门）。
 */

declare(strict_types=1);

/* ---------- 常量（与客户端 src/js/p12.js 保持逐值一致） ---------- */

const P12_SADDLE_NAMES = ['灰鬃小驹', '青鬃踏云驹', '玄霜铁背狼', '赤鳞火蜥', '碧眼雪枭', '雷角蛮犀', '幽泉墨蛟', '金翼大鹏', '紫霄龙马', '混沌荒兽'];
const P12_MERIDIAN_NAMES = ['物攻经', '法攻经', '物防经', '法防经', '生命经', '命中经', '闪避经', '暴击经', '抗暴经', '速度经', '吸血经', '回气经', '任脉', '督脉'];
const P12_MERIDIAN_THEMES = ['物攻', '法攻', '物防', '法防', '生命', '命中', '闪避', '暴击', '抗暴', '速度', '吸血', '回气', '真气效率', '神识'];
/* 打穴真气：公式 200×1.3^(n-1) 逐项取整（n=穴序 1~9），单经合计 6403（稿约 6200 为约数）。 */
const P12_QI_COSTS = [200, 260, 338, 439, 571, 743, 966, 1255, 1631];
const P12_DAN_EXP = [500, 2000, 8000, 30000];
const P12_SHOP_EXP = [50, 200, 800, 3000];
const P12_SHOP_ADV = [100, 300, 900, 2500];
const P12_SHOP_ROOT = 800;
const P12_EGG_TRAITS = ['奔袭', '负重', '灵犀'];
const P12_FEED_DAILY = 20;
const P12_QI_DAILY = 6000;
const P12_ROOT_DAILY = 1;
const P12_ACCRUE_MAX_MIN = 480; /* 单次结算上限 8 小时（与离线收益上限一致） */
const P12_QI_PER_MIN = 10;      /* 100 真气 / 10 分钟 */
const P12_EXP_PER_MIN = 10;     /* 600 坐骑经验 / 小时 */

/* ---------- 基础工具 ---------- */

/** 坐骑升级所需经验：500 + 50×当前级（稿原文）。 */
function p12_exp_need(int $lv): int
{
    return 500 + 50 * $lv;
}

/** 境界档下标 → 段（显式常量映射）。 */
function p12_segment(int $realm): int
{
    if ($realm < 0) $realm = 0;
    if ($realm > 17) $realm = 17;
    return (int)floor($realm / 2) + 1;
}

/** 进阶到目标阶所需的坐骑等级（P12 默认值，见报告 D4）：目标阶 t 需等级 ≥ (t-1)×8+1。 */
function p12_tier_level_req(int $targetTier): int
{
    return ($targetTier - 1) * 8 + 1;
}

/** 进阶丹档位（P12 默认值，见报告 D4）：目标 2~3 初级、4~5 中级、6~7 高级、8~10 顶级。 */
function p12_adv_pill_tier(int $targetTier): int
{
    if ($targetTier <= 3) return 1;
    if ($targetTier <= 5) return 2;
    if ($targetTier <= 7) return 3;
    return 4;
}

/** p12 默认结构（旧档读档容错：缺省即此）。 */
function p12_default(): array
{
    return [
        'saddle' => ['obtained' => false, 'tier' => 1, 'level' => 1, 'exp' => 0, 'bless' => 0, 'active' => true, 'eggs' => 0, 'trait' => ''],
        'meridian' => ['qi' => 0, 'opened' => []],
        'items' => ['exp' => [0, 0, 0, 0], 'adv' => [0, 0, 0, 0], 'root' => 0],
    ];
}

/** 归一化 blob 内的 p12（钳制范围、去重排序 opened、补齐丹药数组）。 */
function p12_normalize(array $p): array
{
    $d = p12_default();
    $s = is_array($p['saddle'] ?? null) ? $p['saddle'] : [];
    $m = is_array($p['meridian'] ?? null) ? $p['meridian'] : [];
    $it = is_array($p['items'] ?? null) ? $p['items'] : [];
    $out = $d;
    $out['saddle']['obtained'] = !empty($s['obtained']);
    $out['saddle']['tier'] = max(1, min(10, (int)($s['tier'] ?? 1)));
    $out['saddle']['level'] = max(1, min(80, (int)($s['level'] ?? 1)));
    $out['saddle']['exp'] = max(0, (int)($s['exp'] ?? 0));
    $out['saddle']['bless'] = max(0, min(100, (int)($s['bless'] ?? 0)));
    $out['saddle']['active'] = !isset($s['active']) || !empty($s['active']);
    $out['saddle']['eggs'] = max(0, (int)($s['eggs'] ?? 0));
    $out['saddle']['trait'] = is_string($s['trait'] ?? null) ? (string)$s['trait'] : '';
    $out['meridian']['qi'] = max(0, (int)($m['qi'] ?? 0));
    $opened = [];
    if (is_array($m['opened'] ?? null)) {
        foreach ($m['opened'] as $v) {
            $v = (int)$v;
            if ($v >= 0 && $v < 126) $opened[$v] = true;
        }
    }
    $out['meridian']['opened'] = array_keys($opened);
    sort($out['meridian']['opened']);
    foreach (['exp', 'adv'] as $k) {
        $arr = is_array($it[$k] ?? null) ? $it[$k] : [];
        $o = [0, 0, 0, 0];
        for ($i = 0; $i < 4; $i++) $o[$i] = max(0, (int)($arr[$i] ?? 0));
        $out['items'][$k] = $o;
    }
    $out['items']['root'] = max(0, (int)($it['root'] ?? 0));
    return $out;
}

/** 每经已通穴数（14 项）。 */
function p12_meridian_counts(array $opened): array
{
    $c = array_fill(0, 14, 0);
    foreach ($opened as $v) {
        $c[(int)floor(((int)$v) / 9)]++;
    }
    return $c;
}

/**
 * p12 面板加成（千分比整数，避免浮点漂移；与客户端 p12Bonus / anticheat 逐值一致）。
 * 返回 [atk, hp, def, pow, speed, hit, dodge, crit, atkFlat, hpFlat, qiMultMilli]，
 * 其中 hit/dodge/crit 为速率千分点（每穴 +5，即 +0.5%）。
 * 映射（见报告 D5）：物攻→攻%、法攻→灵力%、物防/法防/抗暴→防%（法防/抗暴无独立字段，以防%代行）、
 * 生命/吸血→血%（吸血战斗机制另立批次，以血%代行）、命中/闪避/暴击→速率点、速度→速%、
 * 回气→真气获取 +0.5%/穴、任脉→真气获取 +1%/穴、督脉→灵力% +1%/穴。
 */
function p12_bonus_milli(array $p): array
{
    $s = $p['saddle'];
    $counts = p12_meridian_counts($p['meridian']['opened']);
    $active = !empty($s['obtained']) && !empty($s['active']);
    $atk = $active ? ((int)$s['tier'] * 25) : 0;
    $hp = $active ? ((int)$s['tier'] * 30) : 0;
    $def = $active ? ((int)$s['tier'] * 20) : 0;
    $atk += $counts[0] * 5;
    $pow = $counts[1] * 5 + $counts[13] * 10;
    $def += ($counts[2] + $counts[3] + $counts[8]) * 5;
    $hp += ($counts[4] + $counts[10]) * 5;
    $speed = $counts[9] * 5;
    $qiMult = 1000 + $counts[12] * 10 + $counts[11] * 5;
    return [
        'atk' => $atk, 'hp' => $hp, 'def' => $def, 'pow' => $pow, 'speed' => $speed,
        'hit' => $counts[5] * 5, 'dodge' => $counts[6] * 5, 'crit' => $counts[7] * 5,
        'atkFlat' => $active ? (int)round(((int)$s['level']) * 0.25) : 0,
        'hpFlat' => $active ? ((int)$s['level'] * 2) : 0,
        'qiMultMilli' => $qiMult,
    ];
}

/**
 * 硬门槛校验：目标境界档下标 → 被挡原因（null = 通过）。
 * 目标段 ≥4 需前 4 经全通；≥7 需任脉全通；≥9 需督脉全通。
 */
function p12_gate_for(int $targetRealm, array $opened): ?string
{
    $seg = p12_segment($targetRealm);
    $counts = p12_meridian_counts($opened);
    if ($seg >= 9 && $counts[13] < 9) return '突破第 9 段需督脉全通（9/9 穴）';
    if ($seg >= 7 && $counts[12] < 9) return '突破第 7 段需任脉全通（9/9 穴）';
    if ($seg >= 4) {
        for ($i = 0; $i < 4; $i++) {
            if ($counts[$i] < 9) return '突破第 4 段需前 4 经全通（' . P12_MERIDIAN_NAMES[$i] . ' 未全通）';
        }
    }
    return null;
}

/* ---------- 存储 ---------- */

function p12_state_get($pdo, int $uid, int $now): array
{
    try {
        $st = $pdo->prepare('SELECT * FROM p12_state WHERE user_id = ? LIMIT 1');
        $st->execute([$uid]);
        $r = $st->fetch();
        if ($r) return $r;
    } catch (Throwable $e) {
        /* 表缺失（老库未建 schema_p12.sql）时退化为内存行：日限与结算仍走 blob 口径。 */
        return ['user_id' => $uid, 'last_accrual_at' => $now, 'qi_day' => '', 'qi_today' => 0, 'feed_day' => '', 'feed_today' => 0, 'root_day' => '', 'root_today' => 0, '_volatile' => true];
    }
    try {
        $st = $pdo->prepare('INSERT INTO p12_state (user_id, last_accrual_at, qi_day, qi_today, feed_day, feed_today, root_day, root_today, updated_at) VALUES (?, ?, ?, 0, ?, 0, ?, 0, ?)');
        $st->execute([$uid, $now, '', '', '', $now]);
    } catch (Throwable $e) {
        /* 并发建行冲突：重读一次 */
        try {
            $st = $pdo->prepare('SELECT * FROM p12_state WHERE user_id = ? LIMIT 1');
            $st->execute([$uid]);
            $r = $st->fetch();
            if ($r) return $r;
        } catch (Throwable $e2) {
        }
    }
    return ['user_id' => $uid, 'last_accrual_at' => $now, 'qi_day' => '', 'qi_today' => 0, 'feed_day' => '', 'feed_today' => 0, 'root_day' => '', 'root_today' => 0, 'updated_at' => $now];
}

function p12_state_save($pdo, array $row, int $now): void
{
    if (!empty($row['_volatile'])) return;
    try {
        $st = $pdo->prepare('UPDATE p12_state SET last_accrual_at = ?, qi_day = ?, qi_today = ?, feed_day = ?, feed_today = ?, root_day = ?, root_today = ?, updated_at = ? WHERE user_id = ?');
        $st->execute([(int)$row['last_accrual_at'], (string)$row['qi_day'], (int)$row['qi_today'], (string)$row['feed_day'], (int)$row['feed_today'], (string)$row['root_day'], (int)$row['root_today'], $now, (int)$row['user_id']]);
    } catch (Throwable $e) {
        /* 表缺失时静默：主流程不因此失败 */
    }
}

function p12_log($pdo, int $uid, string $action, array $detail): void
{
    try {
        $st = $pdo->prepare('INSERT INTO p12_log (user_id, action, detail, created_at) VALUES (?, ?, ?, ?)');
        $st->execute([$uid, $action, json_encode($detail, JSON_UNESCAPED_UNICODE), time()]);
    } catch (Throwable $e) {
        /* 日志表缺失不影响主流程 */
    }
}

function p12_blob_put($pdo, int $uid, array $blob): void
{
    if (function_exists('trade_put_blob')) {
        trade_put_blob($pdo, $uid, $blob);
    } else {
        $st = $pdo->prepare('UPDATE saves SET `blob` = ?, updated_at = ? WHERE user_id = ?');
        $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
    }
}

/**
 * 真气 / 坐骑经验时间结算（服务端时间戳，客户端时间不可信）。
 * 规则：距上次结算分钟数（单次上限 480 分钟）；挂机中（blob.idling）才发放；
 * 时间戳无论是否发放都推进到 now（非挂机时段不补发）；真气每日上限 6000。
 * 返回 ['qi'=>int,'exp'=>int,'minutes'=>int]。
 */
function p12_accrue($pdo, array &$blob, array &$row, int $now): array
{
    $last = (int)($row['last_accrual_at'] ?? 0);
    if ($last <= 0) {
        $row['last_accrual_at'] = $now;
        return ['qi' => 0, 'exp' => 0, 'minutes' => 0];
    }
    $minutes = (int)floor(($now - $last) / 60);
    if ($minutes > P12_ACCRUE_MAX_MIN) $minutes = P12_ACCRUE_MAX_MIN;
    $row['last_accrual_at'] = $now;
    if ($minutes <= 0) return ['qi' => 0, 'exp' => 0, 'minutes' => 0];
    if (empty($blob['idling'])) return ['qi' => 0, 'exp' => 0, 'minutes' => $minutes];
    $p = p12_normalize($blob['p12'] ?? []);
    $bonus = p12_bonus_milli($p);
    /* 真气：分钟×10×(任脉/回气倍率)，受每日上限截断 */
    $day = date('Y-m-d', $now);
    if ((string)($row['qi_day'] ?? '') !== $day) {
        $row['qi_day'] = $day;
        $row['qi_today'] = 0;
    }
    $qiRaw = (int)floor($minutes * P12_QI_PER_MIN * $bonus['qiMultMilli'] / 1000);
    $qiGain = max(0, min($qiRaw, P12_QI_DAILY - (int)$row['qi_today']));
    $row['qi_today'] = (int)$row['qi_today'] + $qiGain;
    $p['meridian']['qi'] += $qiGain;
    /* 坐骑经验：分钟×10，无日限（等级与阶数封顶本身就是上限），逐级升级 */
    $expGain = 0;
    if (!empty($p['saddle']['obtained'])) {
        $expGain = $minutes * P12_EXP_PER_MIN;
        $p['saddle']['exp'] += $expGain;
        while ($p['saddle']['level'] < 80 && $p['saddle']['exp'] >= p12_exp_need($p['saddle']['level'])) {
            $p['saddle']['exp'] -= p12_exp_need($p['saddle']['level']);
            $p['saddle']['level']++;
        }
    }
    $blob['p12'] = $p;
    return ['qi' => $qiGain, 'exp' => $expGain, 'minutes' => $minutes];
}

/** 统一视图（客户端只展示这些数，不自算）。 */
function p12_view(array $blob, array $row, int $now): array
{
    $p = p12_normalize($blob['p12'] ?? []);
    $s = $p['saddle'];
    $counts = p12_meridian_counts($p['meridian']['opened']);
    $bonus = p12_bonus_milli($p);
    $day = date('Y-m-d', $now);
    $qiToday = ((string)($row['qi_day'] ?? '') === $day) ? (int)$row['qi_today'] : 0;
    $feedToday = ((string)($row['feed_day'] ?? '') === $day) ? (int)$row['feed_today'] : 0;
    $rootToday = ((string)($row['root_day'] ?? '') === $day) ? (int)$row['root_today'] : 0;
    $realm = (int)($blob['player']['realm'] ?? 0);
    $nextTier = min(10, $s['tier'] + 1);
    $adv = null;
    if ($s['obtained'] && $s['tier'] < 10) {
        $pillTier = p12_adv_pill_tier($nextTier);
        $adv = [
            'from' => $s['tier'], 'to' => $nextTier,
            'levelReq' => p12_tier_level_req($nextTier),
            'pillTier' => $pillTier,
            'pillCount' => 5 * $s['tier'],
            'pillHave' => $p['items']['adv'][$pillTier - 1],
            'stoneCost' => 2000 * $s['tier'],
            'successPct' => 80 - 5 * $s['tier'],
            'guaranteed' => $s['bless'] >= 100,
        ];
    }
    $nextHole = null;
    for ($mi = 0; $mi < 14; $mi++) {
        if ($counts[$mi] < 9) {
            $nextHole = ['meridian' => $mi, 'hole' => $counts[$mi], 'idx' => $mi * 9 + $counts[$mi], 'qiCost' => P12_QI_COSTS[$counts[$mi]], 'rootNeed' => $counts[$mi] === 8 ? 1 : 0];
            break;
        }
    }
    return [
        'ok' => true,
        'saddle' => [
            'obtained' => $s['obtained'], 'tier' => $s['tier'], 'level' => $s['level'],
            'exp' => $s['exp'], 'expNeed' => $s['level'] >= 80 ? 0 : p12_exp_need($s['level']),
            'bless' => $s['bless'], 'active' => $s['active'], 'eggs' => $s['eggs'], 'trait' => $s['trait'],
            'name' => P12_SADDLE_NAMES[$s['tier'] - 1],
            'bonus' => $bonus,
        ],
        'meridian' => [
            'qi' => $p['meridian']['qi'], 'opened' => $p['meridian']['opened'],
            'counts' => $counts, 'total' => count($p['meridian']['opened']),
            'names' => P12_MERIDIAN_NAMES, 'themes' => P12_MERIDIAN_THEMES,
            'qiCosts' => P12_QI_COSTS, 'nextHole' => $nextHole,
        ],
        'items' => $p['items'],
        'limits' => [
            'qiToday' => $qiToday, 'qiLimit' => P12_QI_DAILY,
            'feedToday' => $feedToday, 'feedLimit' => P12_FEED_DAILY,
            'rootToday' => $rootToday, 'rootLimit' => P12_ROOT_DAILY,
        ],
        'realm' => $realm, 'segment' => p12_segment($realm),
        'gateNext' => p12_gate_for($realm + 1, $p['meridian']['opened']),
        'advance' => $adv,
        'stones' => (int)($blob['stones'] ?? 0),
    ];
}

/* ---------- 入口（统一模板：锁存档行 → 结算 → 校验 → 写回 → 提交） ---------- */

function p12_run(int $uid, callable $fn): array
{
    $pdo = db();
    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法操作'];
        }
        $now = time();
        $row = p12_state_get($pdo, $uid, $now);
        $gain = p12_accrue($pdo, $blob, $row, $now);
        $r = $fn($pdo, $blob, $row, $now, $uid);
        if (!($r['ok'] ?? false)) {
            /* 校验失败：结算本身仍可落盘（时间戳推进 + 真气/经验入账），但本次操作不执行。
               注意：若操作因资源不足被拒，结算入账不影响该判断的公平性（结算数额与操作无关）。 */
            p12_blob_put($pdo, $uid, $blob);
            p12_state_save($pdo, $row, $now);
            db_commit();
            return $r;
        }
        p12_blob_put($pdo, $uid, $blob);
        p12_state_save($pdo, $row, $now);
        db_commit();
        $view = p12_view($blob, $row, $now);
        $view['gain'] = $gain;
        if (isset($r['result'])) $view['result'] = $r['result'];
        if (isset($r['dup'])) $view['dup'] = true;
        return $view;
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p12: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

function p12_status(int $uid): array
{
    return p12_run($uid, function ($pdo, &$blob, &$row, $now, $uid) {
        return ['ok' => true];
    });
}

function p12_saddle_grant(int $uid): array
{
    return p12_run($uid, function ($pdo, &$blob, &$row, $now, $uid) {
        $p = p12_normalize($blob['p12'] ?? []);
        if (!empty($p['saddle']['obtained'])) return ['ok' => true, 'result' => ['already' => true]];
        $p['saddle']['obtained'] = true;
        $p['saddle']['tier'] = 1;
        $p['saddle']['level'] = 1;
        $p['saddle']['exp'] = 0;
        $p['saddle']['bless'] = 0;
        $p['saddle']['active'] = true;
        /* P12 默认启动量（见报告 D7）：经验丹初级×5、进阶丹初级×5、根骨突破丹×1 */
        $p['items']['exp'][0] += 5;
        $p['items']['adv'][0] += 5;
        $p['items']['root'] += 1;
        $blob['p12'] = $p;
        p12_log($pdo, $uid, 'saddle_grant', ['name' => P12_SADDLE_NAMES[0]]);
        return ['ok' => true, 'result' => ['granted' => true, 'name' => P12_SADDLE_NAMES[0]]];
    });
}

function p12_saddle_feed(int $uid, $tier, $count): array
{
    $tier = (int)$tier;
    $count = (int)$count;
    if ($tier < 1 || $tier > 4 || $count < 1 || $count > 20) {
        return ['ok' => false, 'err' => 'BAD_PARAM', 'msg' => '丹药档位或数量非法'];
    }
    return p12_run($uid, function ($pdo, &$blob, &$row, $now, $uid) use ($tier, $count) {
        $p = p12_normalize($blob['p12'] ?? []);
        if (empty($p['saddle']['obtained'])) return ['ok' => false, 'err' => 'NO_SADDLE', 'msg' => '尚未获得坐骑'];
        $day = date('Y-m-d', $now);
        if ((string)($row['feed_day'] ?? '') !== $day) {
            $row['feed_day'] = $day;
            $row['feed_today'] = 0;
        }
        if ((int)$row['feed_today'] + $count > P12_FEED_DAILY) {
            return ['ok' => false, 'err' => 'FEED_LIMIT', 'msg' => '今日喂养已达上限（20 颗）'];
        }
        if ($p['items']['exp'][$tier - 1] < $count) return ['ok' => false, 'err' => 'NO_PILLS', 'msg' => '该档经验丹不足'];
        $p['items']['exp'][$tier - 1] -= $count;
        $row['feed_today'] = (int)$row['feed_today'] + $count;
        $p['saddle']['exp'] += P12_DAN_EXP[$tier - 1] * $count;
        $lvBefore = $p['saddle']['level'];
        while ($p['saddle']['level'] < 80 && $p['saddle']['exp'] >= p12_exp_need($p['saddle']['level'])) {
            $p['saddle']['exp'] -= p12_exp_need($p['saddle']['level']);
            $p['saddle']['level']++;
        }
        $blob['p12'] = $p;
        p12_log($pdo, $uid, 'saddle_feed', ['tier' => $tier, 'count' => $count, 'level' => $lvBefore . '->' . $p['saddle']['level']]);
        return ['ok' => true, 'result' => ['level' => $p['saddle']['level'], 'exp' => $p['saddle']['exp']]];
    });
}

function p12_saddle_advance(int $uid, $clientKey): array
{
    $key = is_string($clientKey) ? trim($clientKey) : '';
    if ($key !== '' && !preg_match('/^[A-Za-z0-9:_-]{1,128}$/', $key)) $key = '';
    return p12_run($uid, function ($pdo, &$blob, &$row, $now, $uid) use ($key) {
        /* 幂等：同一 client_key 的进阶记录直接返回当前视图，不重复扣费掷骰 */
        if ($key !== '') {
            try {
                $st = $pdo->prepare("SELECT detail FROM p12_log WHERE user_id = ? AND action = 'saddle_advance' ORDER BY id DESC LIMIT 200");
                $st->execute([$uid]);
                foreach ($st->fetchAll() as $r) {
                    $d = json_decode((string)$r['detail'], true);
                    if (is_array($d) && ($d['client_key'] ?? '') === $key) {
                        return ['ok' => true, 'dup' => true, 'result' => $d['result'] ?? null];
                    }
                }
            } catch (Throwable $e) {
            }
        }
        $p = p12_normalize($blob['p12'] ?? []);
        $s = $p['saddle'];
        if (empty($s['obtained'])) return ['ok' => false, 'err' => 'NO_SADDLE', 'msg' => '尚未获得坐骑'];
        if ($s['tier'] >= 10) return ['ok' => false, 'err' => 'MAX_TIER', 'msg' => '坐骑已达 10 阶满阶'];
        $target = $s['tier'] + 1;
        if ($s['level'] < p12_tier_level_req($target)) {
            return ['ok' => false, 'err' => 'LEVEL_REQ', 'msg' => '进阶需坐骑等级 ≥ ' . p12_tier_level_req($target) . ' 级'];
        }
        $pillTier = p12_adv_pill_tier($target);
        $pillNeed = 5 * $s['tier'];
        $stoneNeed = 2000 * $s['tier'];
        if ($p['items']['adv'][$pillTier - 1] < $pillNeed) return ['ok' => false, 'err' => 'NO_PILLS', 'msg' => '进阶丹不足（需 ' . $pillNeed . ' 颗）'];
        if ((int)($blob['stones'] ?? 0) < $stoneNeed) return ['ok' => false, 'err' => 'NO_STONES', 'msg' => '灵石不足（需 ' . $stoneNeed . '）'];
        $p['items']['adv'][$pillTier - 1] -= $pillNeed;
        $blob['stones'] = (int)($blob['stones'] ?? 0) - $stoneNeed;
        $pct = 80 - 5 * $s['tier'];
        $success = $s['bless'] >= 100 || random_int(1, 100) <= $pct;
        if ($success) {
            $p['saddle']['tier'] = $target;
            $p['saddle']['bless'] = 0;
        } else {
            $p['saddle']['bless'] = min(100, $s['bless'] + 30);
        }
        $blob['p12'] = $p;
        $result = ['success' => $success, 'tier' => $p['saddle']['tier'], 'bless' => $p['saddle']['bless'], 'pct' => $pct];
        p12_log($pdo, $uid, 'saddle_advance', ['client_key' => $key, 'result' => $result]);
        return ['ok' => true, 'result' => $result];
    });
}

function p12_saddle_toggle(int $uid, $active): array
{
    $on = ($active === true || $active === 1 || $active === '1');
    return p12_run($uid, function ($pdo, &$blob, &$row, $now, $uid) use ($on) {
        $p = p12_normalize($blob['p12'] ?? []);
        if (empty($p['saddle']['obtained'])) return ['ok' => false, 'err' => 'NO_SADDLE', 'msg' => '尚未获得坐骑'];
        $p['saddle']['active'] = $on;
        $blob['p12'] = $p;
        p12_log($pdo, $uid, 'saddle_toggle', ['active' => $on]);
        return ['ok' => true, 'result' => ['active' => $on]];
    });
}

function p12_saddle_egg_open(int $uid, $choice): array
{
    $choice = (int)$choice;
    if ($choice < 0 || $choice > 2) return ['ok' => false, 'err' => 'BAD_PARAM', 'msg' => '蛋选择非法'];
    return p12_run($uid, function ($pdo, &$blob, &$row, $now, $uid) use ($choice) {
        $p = p12_normalize($blob['p12'] ?? []);
        if ($p['saddle']['eggs'] <= 0) return ['ok' => false, 'err' => 'NO_EGG', 'msg' => '暂无坐骑蛋'];
        $p['saddle']['eggs']--;
        $p['saddle']['trait'] = P12_EGG_TRAITS[$choice];
        if (empty($p['saddle']['obtained'])) {
            /* 蛋开出的第一匹：与主线送同款启动量（不重复：仅当未获得时走此分支） */
            $p['saddle']['obtained'] = true;
            $p['saddle']['tier'] = 1;
            $p['saddle']['level'] = 1;
            $p['saddle']['exp'] = 0;
            $p['saddle']['bless'] = 0;
            $p['saddle']['active'] = true;
            $p['items']['exp'][0] += 5;
            $p['items']['adv'][0] += 5;
            $p['items']['root'] += 1;
        }
        $blob['p12'] = $p;
        p12_log($pdo, $uid, 'saddle_egg_open', ['trait' => P12_EGG_TRAITS[$choice]]);
        return ['ok' => true, 'result' => ['trait' => P12_EGG_TRAITS[$choice], 'obtained' => $p['saddle']['obtained']]];
    });
}

function p12_shop_buy(int $uid, $kind, $tier, $count): array
{
    $kind = (string)$kind;
    $tier = (int)$tier;
    $count = (int)$count;
    if (!in_array($kind, ['exp', 'adv', 'root'], true) || $count < 1 || $count > 20) {
        return ['ok' => false, 'err' => 'BAD_PARAM', 'msg' => '购买参数非法'];
    }
    if ($kind !== 'root' && ($tier < 1 || $tier > 4)) {
        return ['ok' => false, 'err' => 'BAD_PARAM', 'msg' => '丹药档位非法'];
    }
    return p12_run($uid, function ($pdo, &$blob, &$row, $now, $uid) use ($kind, $tier, $count) {
        $p = p12_normalize($blob['p12'] ?? []);
        if ($kind === 'root') {
            $day = date('Y-m-d', $now);
            if ((string)($row['root_day'] ?? '') !== $day) {
                $row['root_day'] = $day;
                $row['root_today'] = 0;
            }
            if ((int)$row['root_today'] + $count > P12_ROOT_DAILY) {
                return ['ok' => false, 'err' => 'ROOT_LIMIT', 'msg' => '根骨突破丹今日限购 1 枚'];
            }
            $price = P12_SHOP_ROOT * $count;
            if ((int)($blob['stones'] ?? 0) < $price) return ['ok' => false, 'err' => 'NO_STONES', 'msg' => '灵石不足'];
            $blob['stones'] = (int)($blob['stones'] ?? 0) - $price;
            $p['items']['root'] += $count;
            $row['root_today'] = (int)$row['root_today'] + $count;
        } else {
            $price = ($kind === 'exp' ? P12_SHOP_EXP[$tier - 1] : P12_SHOP_ADV[$tier - 1]) * $count;
            if ((int)($blob['stones'] ?? 0) < $price) return ['ok' => false, 'err' => 'NO_STONES', 'msg' => '灵石不足'];
            $blob['stones'] = (int)($blob['stones'] ?? 0) - $price;
            $p['items'][$kind][$tier - 1] += $count;
        }
        $blob['p12'] = $p;
        p12_log($pdo, $uid, 'shop_buy', ['kind' => $kind, 'tier' => $tier, 'count' => $count, 'price' => $price]);
        return ['ok' => true, 'result' => ['kind' => $kind, 'tier' => $tier, 'count' => $count, 'price' => $price]];
    });
}

function p12_meridian_open(int $uid, $meridian, $hole): array
{
    $mi = (int)$meridian;
    $ho = (int)$hole;
    if ($mi < 0 || $mi > 13 || $ho < 0 || $ho > 8) {
        return ['ok' => false, 'err' => 'BAD_PARAM', 'msg' => '经脉或穴位非法'];
    }
    return p12_run($uid, function ($pdo, &$blob, &$row, $now, $uid) use ($mi, $ho) {
        $p = p12_normalize($blob['p12'] ?? []);
        $idx = $mi * 9 + $ho;
        $opened = $p['meridian']['opened'];
        if (in_array($idx, $opened, true)) return ['ok' => false, 'err' => 'ALREADY', 'msg' => '该穴已打通'];
        /* 顺序强校验：同经前穴必须全部已通 */
        for ($j = 0; $j < $ho; $j++) {
            if (!in_array($mi * 9 + $j, $opened, true)) {
                return ['ok' => false, 'err' => 'ORDER', 'msg' => '须按顺序逐穴打通（先打通第 ' . ($j + 1) . ' 穴）'];
            }
        }
        $cost = P12_QI_COSTS[$ho];
        if ($p['meridian']['qi'] < $cost) return ['ok' => false, 'err' => 'NO_QI', 'msg' => '真气不足（需 ' . $cost . '）'];
        if ($ho === 8 && $p['items']['root'] < 1) return ['ok' => false, 'err' => 'NO_ROOT', 'msg' => '大穴需根骨突破丹×1'];
        $p['meridian']['qi'] -= $cost;
        if ($ho === 8) $p['items']['root']--;
        $p['meridian']['opened'][] = $idx;
        sort($p['meridian']['opened']);
        $blob['p12'] = $p;
        p12_log($pdo, $uid, 'meridian_open', ['meridian' => $mi, 'hole' => $ho, 'qiCost' => $cost]);
        return ['ok' => true, 'result' => ['meridian' => $mi, 'hole' => $ho, 'name' => P12_MERIDIAN_NAMES[$mi]]];
    });
}
