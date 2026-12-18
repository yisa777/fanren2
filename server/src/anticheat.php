<?php
/**
 * 凡人修真2 · 服务端反作弊校验（3a 补丁）
 * 策略：不做全量服务端权威模拟，做服务端独立重算 + 速率检查。
 * 所有公式照抄客户端 src/js（config/state/equip/growth/pet/realm），数值与分支原样移植，
 * 容差一律取宽松方向：正常玩家（含欧皇掉落、肝帝挂机）绝不能被误杀。
 * 校验失败只拒收本次 PUT/心跳，不封号；明细记 ops_log。
 */
declare(strict_types=1);

/* ---------- 客户端常量原样移植 ---------- */
const AC_CLASSES = [
    'huanyu' => ['atk' => 20, 'hp' => 108, 'def' => 7],
    'wuling' => ['atk' => 16, 'hp' => 142, 'def' => 13],
    'fazun'  => ['atk' => 22, 'hp' => 100, 'def' => 6],
    'tianji' => ['atk' => 17, 'hp' => 126, 'def' => 10],
];
const AC_QMULT = ['白' => 1.0, '绿' => 1.15, '蓝' => 1.35, '紫' => 1.65, '橙' => 2.1];
const AC_GEM_BASE = ['atk' => 6, 'hp' => 30, 'def' => 6];
const AC_GEM_ATTR = ['ri' => 'atk', 'yue' => 'hp', 'jin' => 'def', 'huo' => 'crit',
    'luohou' => 'critDmg', 'mu' => 'hit', 'shui' => 'dodge', 'jidu' => 'speed', 'tu' => 'pow'];
const AC_GEM_LV_MULT = [1, 1, 1.5, 2, 2.5, 3]; // 下标=宝石等级1-5（下标0占位）
const AC_SET_DEFS = [
    '绿' => ['b3' => ['atk' => .05, 'def' => .05], 'b4' => ['atk' => .10, 'def' => .10, 'hp' => .05]],
    '蓝' => ['b3' => ['atk' => .08], 'b4' => ['atk' => .12]],
    '紫' => ['b3' => ['atk' => .10], 'b4' => ['atk' => .15]],
    '橙' => ['b3' => ['atk' => .12], 'b4' => ['atk' => .18]],
];
const AC_CODEX_MOBS = ['赤尾鼠','青鳞蛇','黑羽鸦','岩甲虫','噬灵狐','霜喉狼','毒刺蜂','幽影猫','炎阳鹿','寒髓蛟','骨鳞鳄','九幽冥龙','太初麒麟'];
const AC_CODEX_WBOSS = ['赤焰魔蛟','九幽骨皇','太虚风鹏','玄冥龟祖'];
const AC_MOB_MAX_EXP = 20;      // mobs 表最大 exp（太初麒麟）
const AC_FISH_ATK_MULT = 1.08;  // 灵鱼料理攻击增益（客户端上报 fish 因子，服务端只认 1/1.08）

/* ---------- P9 首档基线（无旧档时） ---------- */
/* 依据：src/js/state.js defaultState/创角代码——开局灵石 260、气运 fate=0、秘境令 tokens=2、
 * 境界 player.realm=0、装备仅 1 件绿品质 lv0 武器；余量见 ac_baseline_check 内注释。 */
const AC_BASE_STONES = 20000; // 开局 260 + 首日 dailyCap(≈9876，见 ac_max_gains)×2 倍
const AC_BASE_FATE = 100;     // 开局 0；单次来源最大 12（秘境争夺 FATE.contested 上限），100≈8 倍
const AC_BASE_TOKENS = 20;    // 开局 2 的 10 倍
const AC_BASE_REALM = 2;      // 开局 0；突破需修为 80+28×realm 与突破丹，2 已宽松
const AC_BASE_GEAR_LV = 10;   // 开局 lv0；常见掉落武器 lv1-5（野外 BOSS lv5），10 为 2 倍
const AC_BASE_GEAR_Q = ['白', '绿', '蓝', '紫']; // 开局绿；章节 1-2 掉落上限为绿（maxQualityByChapter），紫已高两档，橙首档不认

/** 升级所需经验：照抄客户端 xpNeed() = Math.round(150*1.075^(level-1))（v9 三年曲线） */
function ac_xp_need(int $level): int
{
    if ($level < 1) $level = 1;
    if ($level > 120) $level = 120;
    return (int)round(150 * pow(1.075, $level - 1));
}

/** v9 日预算基数 B(l) = η(l) × xpNeed(l)：η 按等级带递减（与客户端 xpEta 同带，服务端不做带界平滑，差异由 1.2 宽容吸收） */
function ac_xp_eta(int $level): float
{
    foreach ([[100, 0.062], [80, 0.075], [65, 0.09], [50, 0.115], [30, 0.16], [20, 0.22]] as $b) {
        if ($level >= $b[0]) {
            return $b[1];
        }
    }
    return 0.30;
}

function ac_xp_b(int $level): float
{
    return ac_xp_eta($level) * ac_xp_need($level);
}

/** 到达某级所需的累计经验（levelGain 逐级扣除，与客户端一致） */
function ac_total_exp_for_level(int $level): int
{
    $t = 0;
    for ($i = 1; $i < $level; $i++) $t += ac_xp_need($i);
    return $t;
}

/** 存档总经验 = 累计 + 当前级余量（客户端 state.exp 为余量） */
function ac_blob_total_exp(array $blob): int
{
    $p = $blob['player'] ?? [];
    return ac_total_exp_for_level((int)($p['level'] ?? 1)) + (int)($blob['exp'] ?? 0);
}

function ac_qmult($q): float
{
    return AC_QMULT[$q] ?? 1.0;
}

/** 照抄 state.js weaponBonus()（只取 atk/hp/def，crit/pow 不进面板对比） */
function ac_weapon_bonus(array $gear, string $classKey): array
{
    $B = ['atk' => 0, 'hp' => 0, 'def' => 0];
    $w = null;
    foreach ($gear as $g) {
        if (($g['slot'] ?? '') === '兵') { $w = $g; break; }
    }
    if (!$w) return $B;
    $lv = (int)($w['lv'] ?? 0);
    $base = $lv * 2;
    if ($classKey === 'huanyu') {
        $B['atk'] = $base + round($lv * 1.2);
    } elseif ($classKey === 'wuling') {
        $B['def'] = $base + round($lv * .8); $B['hp'] = $base * 4;
    } elseif ($classKey === 'fazun') {
        $B['atk'] = $base + round($lv * 1.2);
    } elseif ($classKey === 'tianji') {
        $B['hp'] = $base * 4; $B['def'] = round($base * .6);
    }
    $qm = ac_qmult($w['quality'] ?? '白');
    $B['atk'] = (int)round($B['atk'] * $qm);
    $B['hp']  = (int)round($B['hp'] * $qm);
    $B['def'] = (int)round($B['def'] * $qm);
    $sf = 1 + 0.08 * (int)($w['star'] ?? 0);
    $B['atk'] = (int)round($B['atk'] * $sf);
    $B['hp']  = (int)round($B['hp'] * $sf);
    $B['def'] = (int)round($B['def'] * $sf);
    return $B;
}

/** 照抄 equip.js gemStats()（只取 atk/hp/def） */
function ac_gem_stats(array $gear): array
{
    $r = ['atk' => 0.0, 'hp' => 0.0, 'def' => 0.0];
    foreach ($gear as $g) {
        foreach (($g['sockets'] ?? []) as $x) {
            $attr = AC_GEM_ATTR[$x['t'] ?? ''] ?? '';
            if (!isset($r[$attr])) continue;
            $lv = (int)($x['lv'] ?? 1);
            if ($lv < 1 || $lv > 5) continue;
            $r[$attr] += round(AC_GEM_BASE[$attr] * AC_GEM_LV_MULT[$lv] * 100) / 100;
        }
    }
    return $r;
}

/** P11 重铸附加：照抄 equip.js setBonus() 的附加口径（只取 atk/hp/def 乘区）。
 * affix={attr,pct}，pct 须在 2%~6% 内、attr 须为攻/血/防之一，否则忽略（非法
 * 附加进不了服务端期望值，客户端面板含它时会在 2% 容差外被判 STAT_MISMATCH）；
 * crit 附加不进 atk/hp/def 面板对比，与宝石 crit 项同理。 */
function ac_affix_bonus(array $gear): array
{
    $m = ['atk' => 0.0, 'def' => 0.0, 'hp' => 0.0];
    foreach ($gear as $g) {
        $a = $g['affix'] ?? null;
        if (!is_array($a)) continue;
        $attr = (string)($a['attr'] ?? '');
        if (!isset($m[$attr])) continue;
        $pct = (float)($a['pct'] ?? 0);
        if ($pct < 0.02 || $pct > 0.06) continue;
        $m[$attr] += $pct;
    }
    return $m;
}

/** 照抄 equip.js setBonus()/setCount()（只取 atk/def/hp 乘区） */
function ac_set_bonus(array $gear, string $classKey): array
{
    $m = ['atk' => 0.0, 'def' => 0.0, 'hp' => 0.0];
    foreach (['绿', '蓝', '紫', '橙'] as $q) {
        $d = AC_SET_DEFS[$q];
        $n = 0;
        foreach ($gear as $g) {
            if (($g['quality'] ?? '') !== $q) continue;
            if (($g['slot'] ?? '') === '兵' && ($g['prof'] ?? '') !== $classKey) continue;
            $n++;
        }
        $b = $n >= 4 ? $d['b4'] : ($n >= 3 ? $d['b3'] : null);
        if (!$b) continue;
        foreach (['atk', 'def', 'hp'] as $k) $m[$k] += $b[$k] ?? 0;
    }
    return $m;
}

/** 照抄 pet.js beastBonus()（BEAST_BONUS_COEF={atk:1.5,hp:10,def:.8}） */
function ac_beast_bonus(array $blob): array
{
    $z = ['atk' => 0, 'hp' => 0, 'def' => 0, 'on' => false];
    $b = $blob['beast'] ?? null;
    if (!is_array($b) || !isset($b['active']) || $b['active'] === null) return $z;
    $p = $b['list'][$b['active']] ?? null;
    if (!is_array($p)) return $z;
    $k = ((float)($p['q'] ?? 1)) * (1 + ((float)($p['kaiqiao'] ?? 0)) * .25 + ((float)($p['xiemai'] ?? 0)) * .4);
    $lv = (float)($p['lv'] ?? 0);
    return [
        'atk' => (int)round($lv * 1.5 * $k),
        'hp'  => (int)round($lv * 10 * $k),
        'def' => (int)round($lv * .8 * $k),
        'on'  => true,
    ];
}

/** 照抄 pet.js codexBonus()（每条目 攻击+2 气血+10） */
function ac_codex_bonus(array $blob): array
{
    $c = $blob['codex'] ?? [];
    $n = 0;
    $mobs = $c['mobs'] ?? [];
    foreach (AC_CODEX_MOBS as $nm) if (!empty($mobs[$nm])) $n++;
    if (!empty($c['elite'])) $n++;
    if (!empty($c['boss'])) $n++;
    $wb = $c['wboss'] ?? [];
    foreach (AC_CODEX_WBOSS as $nm) if (!empty($wb[$nm])) $n++;
    return ['atk' => $n * 2, 'hp' => $n * 10];
}

/**
 * P10 面板口径扩展 helpers（全部只读 blob，不查库、不改签名）：
 * - 虚弱 statMult：照抄 breakrisk.js statMult（每层 -3%，上限 3 层），按 weakUntil（秒）过期；
 *   cultMult（心魔）只影响修炼收益，不进面板公式。
 * - 洞府加成：照抄 state.js p9CaveMult（五线总等级 ×0.2%，全属性），取 blob.cave.lines。
 * - 灵兽深线：照抄 petdeep.js beastDeepBonus（仅出战灵兽），档位 mood/bond + 星级；
 *   petdeep 条目缺失时用客户端 entry() 默认值（mood 60 / bond 10 / star 0）。
 * - 钓鱼图鉴：集齐（8 条）攻击 ×1.02，仅攻击；服务端 PUT 路径以 fishing_codex 表为准
 *   （ac_validate_save 注入 _ac_fish_codex_complete），其余调用方以 blob.fish.codex 为准。
 * 宗门 buff（guild level×1%）未纳入：blob 不含宗门等级，见 P10 报告遗留项。
 */
function ac_breakrisk_stat_mult(array $blob): float
{
    $br = $blob['breakrisk'] ?? [];
    if (!is_array($br)) return 1.0;
    $weak = (int)($br['weak'] ?? 0);
    $until = (int)($br['weakUntil'] ?? 0);
    if ($until > 0 && $until <= time()) $weak = 0;
    return 1.0 - min(3, max(0, $weak)) * 0.03;
}

function ac_cave_mult(array $blob): float
{
    $lines = ($blob['cave'] ?? [])['lines'] ?? [];
    if (!is_array($lines)) return 1.0;
    $total = 0;
    foreach (['lingmai', 'jingshi', 'danfang', 'qishi', 'dazhen'] as $k) {
        $total += max(0, (int)($lines[$k] ?? 0));
    }
    return 1.0 + $total * 0.002;
}

function ac_petdeep_bonus(array $blob): array
{
    $z = ['atk' => 0, 'hp' => 0, 'def' => 0];
    $base = ac_beast_bonus($blob);
    if (!$base['on']) return $z;
    $active = $blob['beast']['active'] ?? null;
    if ($active === null) return $z;
    $beasts = ($blob['petdeep'] ?? [])['beasts'] ?? [];
    $e = null;
    if (is_array($beasts)) {
        $e = $beasts[(string)$active] ?? $beasts[$active] ?? null;
    }
    if (!is_array($e)) $e = ['mood' => 60, 'bond' => 10, 'star' => 0];
    $mood = (int)($e['mood'] ?? 60);
    $bond = (int)($e['bond'] ?? 10);
    $star = (int)($e['star'] ?? 0);
    $pct = ($mood >= 80 ? 0.02 : ($mood >= 50 ? 0.01 : 0))
        + ($bond >= 80 ? 0.03 : ($bond >= 50 ? 0.02 : ($bond >= 20 ? 0.01 : 0)))
        + min(5, max(0, $star)) * 0.04;
    return [
        'atk' => (int)round($base['atk'] * $pct),
        'hp'  => (int)round($base['hp'] * $pct),
        'def' => (int)round($base['def'] * $pct),
    ];
}

function ac_fish_codex_complete(array $blob): bool
{
    if (isset($blob['_ac_fish_codex_complete'])) {
        return (bool)$blob['_ac_fish_codex_complete'];
    }
    $codex = ($blob['fish'] ?? [])['codex'] ?? [];
    if (!is_array($codex)) return false;
    return count(array_unique(array_map('strval', $codex))) >= 8;
}

/**
 * 照抄 state.js stats() 的基础面板（atk/hp/def），不含暴击/闪避等战斗随机项。
 * 注意：客户端公式为 Math.round((...)*(1+套装乘区)*fishAtkMult)，灵鱼 1.08 增益在 round 内；
 * $fish 只取客户端上报的 panel.fish（1 或 1.08），调用方负责钳制。
 * P10：atk/hp/def 另乘虚弱 statMult 与洞府加成；深线加成计入基数（仅出战）；
 * 图鉴集齐时 atk 另 ×1.02（hp/def 不变）。
 */
/**
 * P12 坐骑 + 经脉面板加成（千分比整数；与 api_p12.php p12_bonus_milli 逐值一致，
 * 此处独立实现，不依赖 api_p12.php 是否被加载）。
 * 旧 growth.mount/meridian 已冻结：此处不再计旧加成（方案 C）。
 */
function ac_p12_bonus(array $blob): array
{
    $p12 = (isset($blob['p12']) && is_array($blob['p12'])) ? $blob['p12'] : [];
    $s = (isset($p12['saddle']) && is_array($p12['saddle'])) ? $p12['saddle'] : [];
    $m = (isset($p12['meridian']) && is_array($p12['meridian'])) ? $p12['meridian'] : [];
    $opened = (isset($m['opened']) && is_array($m['opened'])) ? $m['opened'] : [];
    $counts = array_fill(0, 14, 0);
    foreach ($opened as $v) {
        $v = (int)$v;
        if ($v >= 0 && $v < 126) $counts[(int)floor($v / 9)]++;
    }
    $active = !empty($s['obtained']) && (!isset($s['active']) || !empty($s['active']));
    $tier = max(1, min(10, (int)($s['tier'] ?? 1)));
    $level = max(1, min(80, (int)($s['level'] ?? 1)));
    $atk = $active ? $tier * 25 : 0;
    $hp = $active ? $tier * 30 : 0;
    $def = $active ? $tier * 20 : 0;
    $atk += $counts[0] * 5;
    $def += ($counts[2] + $counts[3] + $counts[8]) * 5;
    $hp += ($counts[4] + $counts[10]) * 5;
    return [
        'atk' => $atk, 'hp' => $hp, 'def' => $def,
        'atkFlat' => $active ? (int)round($level * 0.25) : 0,
        'hpFlat' => $active ? $level * 2 : 0,
    ];
}

function ac_expected_stats(array $blob, float $fish = 1.0): array
{
    $p = $blob['player'] ?? [];
    $classKey = (string)($p['classKey'] ?? 'huanyu');
    $c = AC_CLASSES[$classKey] ?? AC_CLASSES['huanyu'];
    $level = (int)($p['level'] ?? 1);
    $r = ((int)($p['realm'] ?? 0)) + 1;
    $g = $blob['growth'] ?? [];
    $ru = $g['rune'] ?? [];
    $al = $p['attrAlloc'] ?? [];
    $gear = (isset($blob['gear']) && is_array($blob['gear'])) ? $blob['gear'] : [];

    $eq = 0;
    foreach ($gear as $b) {
        if (($b['slot'] ?? '') === '兵') continue;
        $eq += (int)round(((int)($b['lv'] ?? 0)) * 2 * ac_qmult($b['quality'] ?? '白') * (1 + 0.08 * (int)($b['star'] ?? 0)));
    }
    $wb = ac_weapon_bonus($gear, $classKey);
    $gs = ac_gem_stats($gear);
    $sb = ac_set_bonus($gear, $classKey);
    $af = ac_affix_bonus($gear); // P11：重铸附加与套装乘区加法叠加
    $bz = ac_beast_bonus($blob);
    $cx = ac_codex_bonus($blob);
    $dp = ac_petdeep_bonus($blob);
    $sm = ac_breakrisk_stat_mult($blob);
    $cm = ac_cave_mult($blob);
    $codexMult = ac_fish_codex_complete($blob) ? 1.02 : 1.0;
    $p12 = ac_p12_bonus($blob); // P12：旧坐骑/经脉已冻结，新坐骑/经脉加成
    $souls = 0;
    foreach ((($blob['pet'] ?? [])['slots'] ?? []) as $s) if ($s) $souls++;
    $soulMult = $bz['on'] ? 1.5 : 1;

    $gInt = function ($arr, $k) { return (int)($arr[$k] ?? 0); };
    $atkBase = $c['atk'] + ($level - 1) * 2 + $r * 2
        + $gInt($g, 'rank') * 2 + $gInt($g, 'relic') * 2 + $gInt($g, 'spirit') * 2
        + $gInt($ru, 'atk') * 3 + $eq + $wb['atk'] + (int)round($souls * 4 * $soulMult)
        + $gInt($al, 'atk') + $bz['atk'] + $dp['atk'] + $gs['atk'] + $cx['atk'] + $p12['atkFlat'];
    $hpBase = $c['hp'] + ($level - 1) * 7 + $r * 15
        + $gInt($g, 'rank') * 12 + $gInt($g, 'wing') * 20
        + $gInt($ru, 'hp') * 22 + $eq * 2 + $wb['hp'] + (int)round($souls * 24 * $soulMult)
        + $gInt($al, 'hp') * 10 + $bz['hp'] + $dp['hp'] + $gs['hp'] + $cx['hp'] + $p12['hpFlat'];
    $defBase = $c['def'] + (int)floor(($level - 1) * .9) + $r
        + $gInt($g, 'rank') + $gInt($g, 'wing')
        + $gInt($ru, 'def') * 2 + $eq + $wb['def'] + (int)round($souls * 2 * $soulMult)
        + $gInt($al, 'def') + $bz['def'] + $dp['def'] + $gs['def'];

    return [
        'atk' => (int)round($atkBase * (1 + $sb['atk'] + $af['atk'] + $p12['atk'] / 1000) * $fish * $cm * $sm * $codexMult),
        'hp'  => (int)round($hpBase * (1 + $sb['hp'] + $af['hp'] + $p12['hp'] / 1000) * $cm * $sm),
        'def' => (int)round($defBase * (1 + $sb['def'] + $af['def'] + $p12['def'] / 1000) * $cm * $sm),
    ];
}

/**
 * 理论最大收益（宽松上界，防误杀）。
 * kills：idleStep 每 900ms 至多击杀 1 只（单 tick 单怪），+3 边界余量。
 * exp：击杀经验上限（最高 exp 怪 × 章节系数）+ 历练（60s 一次）+ 离线收益（>5min 触发，≤8h）
 *       + 手动战斗宽限（精英10/天+首领5/天，另加离散余量）。
 * stones：待收取灵石（1-4/杀）+ 离线灵石 + 每日来源（钓鱼/跑商/宗门/派遣/野外BOSS/秘境/副本/手动战，取宽松日上限）。
 * $strict=true 用于 60s 心跳：去掉离线/整日来源，只留击杀+小额手动宽限。
 */
function ac_max_gains(int $level, $elapsedSec, array $dungeonLayers = [], bool $strict = false): array
{
    $elapsed = max(0, (float)$elapsedSec);
    $level = max(1, min(120, $level));
    $chapter = min(12, intdiv($level - 1, 10) + 1);
    $xpNeed = ac_xp_need($level);

    $maxKills = (int)floor($elapsed / 0.9) + 3;

    // v9 预算制：一切经验来源按日预算 B(l) 封顶（在线挂机周帽＋各源日帽，时间账本互斥后
    // 重度日总顶约 1.91B，名义求和 2.03B）。上界取 2.03B/日 ×1.2 宽松，另加新手链一次性
    // 2450 与离散余量；击杀数本身仍由 $maxKills 单独校验，逐杀经验不再单独计顶。
    $xpB = ac_xp_b($level);
    if ($strict) {
        $maxExp = (int)ceil($elapsed * (0.173 * $xpB / 3600) * 1.2) + (int)ceil(0.07 * $xpB) + 500;
    } else {
        $maxExp = (int)ceil(($elapsed / 86400) * 2.03 * $xpB * 1.2) + (int)ceil(2450 * 1.2) + 300;
    }

    $maxStones = $maxKills * 4; // 待收取 1-4/杀
    if ($strict) {
        $maxStones += 8000 + $level * 100; // 60s 内手动点击宽限（钓鱼/跑商/领取）
    } else {
        if ($elapsed > 300) {
            // 离线灵石：round((20+level*5)*offlineH)，offlineH≤8
            $maxStones += round((20 + $level * 5) * min($elapsed / 3600, 8)) * 1.2;
        }
        $days = max(1, $elapsed / 86400); // 不足一天按一天算（宽松）
        $dailies = [10, 5, 5, 3]; // 四副本每日次数
        $dungeonDaily = 0;
        foreach ($dungeonLayers as $i => $dl) {
            $dungeonDaily += ($dailies[$i] ?? 0) * (45 + 8 * (int)$dl);
        }
        $dailyCap = 20 * (40 + 3 * $level)          // 钓鱼 20/天
            + 3 * ((40 + 8 * $level) * 0.7 + 12 * $level) // 跑商 3/天
            + 250                                    // 宗门委托
            + 48 * 60                                // 灵宠派遣
            + 6 * 80                                 // 野外 BOSS
            + 10 * 300                               // 秘境撤离（争夺）
            + 10 * 55 + 5 * 100                      // 精英/首领战
            + $dungeonDaily;
        $maxStones += ($dailyCap + 20000 + $level * 1500) * $days;
    }

    return [
        'kills'  => $maxKills,
        'exp'    => (int)ceil($maxExp),
        'stones' => (int)ceil($maxStones),
    ];
}

/**
 * 交易行 + 拍卖行收入（反作弊用）：该用户已领取（claimed_at 非空）且 claimed_at >= $since 的正向流水总和。
 * 只认服务端流水，不认客户端自报；负向（买入花钱）不放宽上界。
 * 锚点用 claimed_at 而非 created_at：客户端 claim 后才计入本地，claim 时间才是"计入时间"，
 * 与上报对齐，避免"后知后觉"领取被误杀。拍卖侧 kind 取 sale（卖家成交收入）与 refund（被超越返还）两者。
 * 两路分开 try/catch：一张表缺失不抹掉另一路的豁免。
 */
function ac_trade_income(int $uid, int $since): int
{
    $sum = 0;
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM trade_settle WHERE user_id = ? AND claimed_at IS NOT NULL AND claimed_at >= ? AND amount > 0');
        $st->execute([$uid, $since]);
        $sum += max(0, (int)$st->fetchColumn());
    } catch (Throwable $e) {
        // 表缺失时不影响主流程
    }
    try {
        $pdo = db();
        $st = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM auction_settle WHERE user_id = ? AND claimed_at IS NOT NULL AND claimed_at >= ? AND amount > 0 AND kind IN ('sale', 'refund')");
        $st->execute([$uid, $since]);
        $sum += max(0, (int)$st->fetchColumn());
    } catch (Throwable $e) {
        // 表缺失时不影响主流程
    }
    return $sum;
}

/** 风控日志（只记元信息，不记完整存档） */
function ac_log(int $uid, string $action, array $detail = []): void
{
    try {
        $pdo = db();
        $st = $pdo->prepare('INSERT INTO ops_log (user_id, action, detail, created_at) VALUES (?, ?, ?, ?)');
        $st->execute([$uid, $action, json_encode($detail, JSON_UNESCAPED_UNICODE), time()]);
    } catch (Throwable $e) {
        // ops_log 表缺失时不影响主流程
    }
}

/**
 * P9 首档基线校验：无 saves 行时调用（删档重建同样走这条，不以“曾经有号”为条件）。
 * 只查字段存在且为数值时才限；字段缺失跳过（老客户端/极简存档不误杀）。
 * 失败返回 BASELINE_EXCEEDED。
 */
function ac_baseline_check(int $uid, array $blob): ?array
{
    $fail = function (string $field, $got) use ($uid) {
        ac_log($uid, 'BASELINE_EXCEEDED', ['field' => $field, 'got' => $got]);
        return ['ok' => false, 'err' => 'BASELINE_EXCEEDED', 'msg' => '首档数值超出开局基线'];
    };
    if (isset($blob['stones']) && is_numeric($blob['stones'])) {
        $v = (int)$blob['stones'];
        if ($v < 0 || $v > AC_BASE_STONES) return $fail('stones', $v);
    }
    if (isset($blob['fate']) && is_numeric($blob['fate'])) {
        $v = (int)$blob['fate'];
        if ($v < 0 || $v > AC_BASE_FATE) return $fail('fate', $v);
    }
    if (isset($blob['tokens']) && is_numeric($blob['tokens'])) {
        $v = (int)$blob['tokens'];
        if ($v < 0 || $v > AC_BASE_TOKENS) return $fail('tokens', $v);
    }
    $p = $blob['player'] ?? [];
    if (is_array($p) && isset($p['realm']) && is_numeric($p['realm'])) {
        $v = (int)$p['realm'];
        if ($v < 0 || $v > AC_BASE_REALM) return $fail('realm', $v);
    }
    if (isset($blob['gear']) && is_array($blob['gear'])) {
        foreach ($blob['gear'] as $g) {
            if (!is_array($g)) continue;
            if (isset($g['lv']) && is_numeric($g['lv']) && (int)$g['lv'] > AC_BASE_GEAR_LV) {
                return $fail('gear.lv', $g['lv']);
            }
            if (isset($g['quality']) && !in_array($g['quality'], AC_BASE_GEAR_Q, true)) {
                return $fail('gear.quality', $g['quality']);
            }
        }
    }
    return null;
}

/** 本次 PUT 相对旧档（或开局基线）的增量：[kills, exp, stones]，均为原始差值（可为负）。 */
function ac_daily_deltas(array $blob, ?array $oldData): array
{
    if (is_array($oldData)) {
        $dk = (is_numeric($blob['kills'] ?? null) && is_numeric($oldData['kills'] ?? null))
            ? (int)$blob['kills'] - (int)$oldData['kills'] : 0;
        $de = is_numeric($oldData['exp'] ?? null)
            ? ac_blob_total_exp($blob) - ac_blob_total_exp($oldData) : 0;
        $ds = (is_numeric($blob['stones'] ?? null) && is_numeric($oldData['stones'] ?? null))
            ? (int)$blob['stones'] - (int)$oldData['stones'] : 0;
        return [$dk, $de, $ds];
    }
    // 无旧档：相对开局（kills=0、总经验=0、灵石=260）
    return [
        is_numeric($blob['kills'] ?? null) ? (int)$blob['kills'] : 0,
        ac_blob_total_exp($blob),
        (is_numeric($blob['stones'] ?? null) ? (int)$blob['stones'] - 260 : 0),
    ];
}

/**
 * P9 日累计检查（只读）：当日累计 + 本次增量 ≤ 当日上限。
 * 当日上限 = ac_max_gains(level, 86400, layers)，即现有公式在 elapsed=86400 时的值
 * （与旧“每次 PUT 至少按 1 天额度”同量级，但不再每 PUT 重置）；灵石另加当日交易行流水豁免。
 * 表缺失时 fail-open：只返回 null（不拒绝），与 gq_rate_check 的表缺失放行一致。
 */
function ac_daily_check(int $uid, array $blob, ?array $oldData, int $level): ?array
{
    try {
        $pdo = db();
        $day = date('Y-m-d'); // 服务端自然日，与 guildquest/signin 的 day 口径一致
        $st = $pdo->prepare('SELECT stones, exp, kills FROM ac_daily_gains WHERE user_id = ? AND day = ? LIMIT 1');
        $st->execute([$uid, $day]);
        $row = $st->fetch();
        $cum = $row ? [(int)$row['kills'], (int)$row['exp'], (int)$row['stones']] : [0, 0, 0];
        [$dk, $de, $ds] = ac_daily_deltas($blob, $oldData);
        $caps = ac_max_gains($level, 86400, $blob['dungeons'] ?? []);
        $limits = [$caps['kills'], $caps['exp'],
            $caps['stones'] + ac_trade_income($uid, (int)strtotime($day . ' 00:00:00'))];
        $names = ['kills', 'exp', 'stones'];
        foreach ([$dk, $de, $ds] as $i => $d) {
            if ($d > 0 && $cum[$i] + $d > $limits[$i]) {
                ac_log($uid, 'RATE_EXCEEDED', ['field' => 'daily_' . $names[$i],
                    'cum' => $cum[$i], 'delta' => $d, 'max' => $limits[$i], 'day' => $day]);
                return ['ok' => false, 'err' => 'RATE_EXCEEDED', 'msg' => '当日收益累计超出上限'];
            }
        }
        return null;
    } catch (Throwable $e) {
        return null; // 表不存在等异常时 fail-open，不阻塞存档上传
    }
}

/**
 * P9 日累计记账：仅在 save_put 写库成功后调用，正增量才累计；表缺失时静默跳过。
 * 与 ac_daily_check 成对：检查只读、记账只在成功写库后，避免被拒 PUT 污染累计。
 */
function ac_record_daily_gains(int $uid, array $blob, ?array $oldData): void
{
    try {
        [$dk, $de, $ds] = ac_daily_deltas($blob, $oldData);
        $dk = max(0, $dk); $de = max(0, $de); $ds = max(0, $ds);
        if ($dk === 0 && $de === 0 && $ds === 0) return;
        $pdo = db();
        $day = date('Y-m-d');
        $now = time();
        $st = $pdo->prepare('SELECT stones, exp, kills FROM ac_daily_gains WHERE user_id = ? AND day = ? LIMIT 1');
        $st->execute([$uid, $day]);
        $row = $st->fetch();
        if ($row) {
            $st = $pdo->prepare('UPDATE ac_daily_gains SET stones = stones + ?, exp = exp + ?, kills = kills + ?, updated_at = ? WHERE user_id = ? AND day = ?');
            $st->execute([$ds, $de, $dk, $now, $uid, $day]);
        } else {
            $st = $pdo->prepare('INSERT INTO ac_daily_gains (user_id, day, stones, exp, kills, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
            $st->execute([$uid, $day, $ds, $de, $dk, $now]);
        }
    } catch (Throwable $e) {
        // 表缺失时不影响主流程
    }
}

/**
 * 存档强校验（接入 PUT /api/save）。
 * 返回 ['ok'=>true] 或 ['ok'=>false,'err'=>LEVEL_MISMATCH|STAT_MISMATCH|RATE_EXCEEDED,'msg'=>...]。
 * 失败只拒收本次上传，不封号。
 */
function ac_validate_save(int $uid, array $blob): array
{
    $p = $blob['player'] ?? null;
    if (!is_array($p)) {
        return ['ok' => false, 'err' => 'BAD_BLOB', 'msg' => '存档缺少 player 字段'];
    }
    $level = (int)($p['level'] ?? 0);
    if ($level < 1 || $level > 120) {
        return ['ok' => false, 'err' => 'BAD_LEVEL', 'msg' => 'player.level 必须在 1~120 之间'];
    }

    // 1) 等级↔经验自洽：客户端 state.exp 为本级余量，恒小于 xpNeed(level)
    $exp = $blob['exp'] ?? 0;
    if (!is_numeric($exp) || (float)$exp < 0) {
        return ['ok' => false, 'err' => 'LEVEL_MISMATCH', 'msg' => '经验值非法'];
    }
    $exp = (int)$exp;
    if ($exp >= ac_xp_need($level)) {
        ac_log($uid, 'LEVEL_MISMATCH', ['level' => $level, 'exp' => $exp]);
        return ['ok' => false, 'err' => 'LEVEL_MISMATCH', 'msg' => '等级与经验不匹配'];
    }

    // 2) 面板自洽（blob 自带 panel 时才比对；老客户端无 panel 则跳过）
    // P10：钓鱼图鉴集齐态以 fishing_codex 表为准（表缺失时回落到 blob.fish.codex）；
    // 注入键只存在于本次校验的局部拷贝（PHP 数组按值传递），不入库。
    try {
        $pdo0 = db();
        $st0 = $pdo0->prepare('SELECT COUNT(DISTINCT fish_key) FROM fishing_codex WHERE user_id = ?');
        $st0->execute([$uid]);
        $blob['_ac_fish_codex_complete'] = ((int)$st0->fetchColumn() >= 8);
    } catch (Throwable $e) {
        // 表缺失时回落 blob 口径
    }
    if (isset($blob['panel']) && is_array($blob['panel'])) {
        $fish = (float)($blob['panel']['fish'] ?? 1);
        if ($fish !== 1.0 && $fish !== AC_FISH_ATK_MULT) $fish = 1.0; // 只认 1 / 1.08
        $ex = ac_expected_stats($blob, $fish);
        $want = ['atk' => (float)$ex['atk'], 'hp' => (float)$ex['hp'], 'def' => (float)$ex['def']];
        foreach ($want as $k => $w) {
            $got = $blob['panel'][$k] ?? null;
            if (!is_numeric($got)) {
                ac_log($uid, 'STAT_MISMATCH', ['field' => $k, 'reason' => 'missing']);
                return ['ok' => false, 'err' => 'STAT_MISMATCH', 'msg' => '面板属性缺失'];
            }
            $denom = max(1, $w);
            if (abs(((float)$got) - $w) / $denom > 0.02) { // 偏差超 2%
                ac_log($uid, 'STAT_MISMATCH', ['field' => $k, 'got' => $got, 'want' => $w]);
                return ['ok' => false, 'err' => 'STAT_MISMATCH', 'msg' => '面板属性与装备/成长数据不匹配'];
            }
        }
    }

    // 3) 速率检查（用服务端时间算流逝，防客户端改 savedAt）
    // P9：无旧档时走首档基线校验（删档重建同样走这条）；有旧档时走 elapsed 比例上限；
    // 两者之外再加日累计上限，取较严（elapsed 上限仍含 max(1, days) 宽松项，日累计负责封顶重复 PUT）。
    $pdo = db();
    $st = $pdo->prepare('SELECT `blob`, updated_at FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $old = $st->fetch();
    $oldData = null;
    if ($old && isset($old['blob'])) {
        $d = json_decode((string)$old['blob'], true);
        if (is_array($d)) $oldData = $d;
    }
    if (!$old) {
        $bErr = ac_baseline_check($uid, $blob);
        if ($bErr !== null) return $bErr;
    }
    if (is_array($oldData)) {
        $elapsed = time() - (int)($old['updated_at'] ?? 0);
        if ($elapsed < 0) $elapsed = 0;
            $bounds = ac_max_gains($level, max(3, $elapsed), $blob['dungeons'] ?? []);
            $checks = [];
            if (is_numeric($blob['kills'] ?? null) && is_numeric($oldData['kills'] ?? null)) {
                $checks['kills'] = [(int)$blob['kills'] - (int)$oldData['kills'], $bounds['kills']];
            }
            if (is_numeric($oldData['exp'] ?? null)) {
                $checks['exp'] = [ac_blob_total_exp($blob) - ac_blob_total_exp($oldData), $bounds['exp']];
            }
            if (is_numeric($blob['stones'] ?? null) && is_numeric($oldData['stones'] ?? null)) {
                // 灵石可消费，只查正向增量；交易行卖出所得记在服务端流水里，计入允许上界（不误杀）
                $checks['stones'] = [(int)$blob['stones'] - (int)$oldData['stones'],
                    $bounds['stones'] + ac_trade_income($uid, (int)($old['updated_at'] ?? 0)), true];
            }
            foreach ($checks as $k => $c) {
                [$delta, $max, $allowNeg] = [$c[0], $c[1], $c[2] ?? false];
                if ((!$allowNeg && $delta < 0) || $delta > $max) {
                    ac_log($uid, 'RATE_EXCEEDED', ['field' => $k, 'delta' => $delta, 'max' => $max, 'elapsed' => $elapsed]);
                    return ['ok' => false, 'err' => 'RATE_EXCEEDED', 'msg' => '收益增速超出理论上限'];
                }
            }
    }

    // 日累计（有旧档/无旧档都查；表缺失时 ac_daily_check 内部 fail-open 返回 null）
    $dErr = ac_daily_check($uid, $blob, $oldData, $level);
    if ($dErr !== null) return $dErr;

    return ['ok' => true];
}

/**
 * 心跳（POST /api/heartbeat，需鉴权）。
 * $in: {kills, level, exp, stones} 绝对值；服务端做差分 + 速率检查。
 * P10 先校验后写回：校验通过才更新基线；失败保留旧基线与旧 hb_at、仅记风控日志，
 * 后续合法心跳仍以旧基线比对（不再因一次失败上报抬高基线而放行后续作弊）。
 * 例外（2026-11-05）：上报击杀/经验低于基线（回滚/换设备/旧档恢复）时按上报重对齐
 * 基线并放行（HB_RESYNC），否则账号会被永久锁进回滚循环；灵石增量超上限仍判异常。
 * elapsed 取实际间隔（负值按 0），另加 3 秒抖动宽限；取消旧 45 秒下限。
 * 返回服务端时间（复用 /api/time 口径）。
 */
function ac_heartbeat(int $uid, array $in): array
{
    $now = time();
    // 交易行过期扫：心跳顺带做一次懒过期（api_trade.php 未加载时跳过）
    if (function_exists('trade_expire_sweep')) {
        try { trade_expire_sweep(); } catch (Throwable $e) { /* 忽略 */ }
    }
    $kills = (int)($in['kills'] ?? 0);
    $level = max(1, min(120, (int)($in['level'] ?? 1)));
    $totalExp = ac_total_exp_for_level($level) + max(0, (int)($in['exp'] ?? 0));
    $stones = max(0, (int)($in['stones'] ?? 0));

    $pdo = db();
    $st = $pdo->prepare('SELECT kills, total_exp, stones, hb_at FROM ac_hb WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $row = $st->fetch();

    // 写回闭包（首条基线与校验通过时调用；SQLite/MySQL 双兼容）
    $writeBack = function () use ($pdo, $uid, $kills, $totalExp, $stones, $now): void {
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $st = $pdo->prepare('INSERT OR REPLACE INTO ac_hb (user_id, kills, total_exp, stones, hb_at) VALUES (?, ?, ?, ?, ?)');
        } else {
            $st = $pdo->prepare(
                'INSERT INTO ac_hb (user_id, kills, total_exp, stones, hb_at) VALUES (?, ?, ?, ?, ?) ' .
                'ON DUPLICATE KEY UPDATE kills = VALUES(kills), total_exp = VALUES(total_exp), stones = VALUES(stones), hb_at = VALUES(hb_at)'
            );
        }
        $st->execute([$uid, $kills, $totalExp, $stones, $now]);
    };

    if (!$row) {
        $writeBack();
        return ['ok' => true, 'now' => $now, 'date' => date('Y-m-d H:i:s', $now)];
    }

    $elapsed = max(0, $now - (int)($row['hb_at'] ?? 0)) + 3; // 实际间隔 + 3 秒抖动宽限
    $b = ac_max_gains($level, $elapsed, [], true);
    $dK = $kills - (int)$row['kills'];
    $dE = $totalExp - (int)$row['total_exp'];
    $dS = $stones - (int)$row['stones'];
    // 交易行卖出所得记在服务端流水里，计入灵石允许上界（只认服务端流水，买入花钱不放宽）
    $tradeSlack = ac_trade_income($uid, (int)($row['hb_at'] ?? 0));
    if ($dK < 0 || $dE < 0) {
        // 基线陷阱自愈（2026-11-05）：上报低于基线是回滚/换设备/旧档恢复后的正常情形，
        // 旧逻辑判异常且失败不更新基线，会把账号永久锁进「心跳失败→回滚→更低」循环。
        // 改为按上报重对齐基线并放行：上报调低对作弊无收益，后续增量仍按新基线＋流逝
        // 上限校验，存档侧另有独立速率校验兜底。灵石增量超上限时仍判异常、不重对齐。
        if ($dS > $b['stones'] + $tradeSlack) {
            ac_log($uid, 'HB_RATE_EXCEEDED', ['dK' => $dK, 'dE' => $dE, 'dS' => $dS, 'elapsed' => $elapsed, 'note' => 'resync_blocked_stones']);
            return ['ok' => false, 'err' => 'RATE_EXCEEDED', 'msg' => '心跳数据异常'];
        }
        ac_log($uid, 'HB_RESYNC', ['dK' => $dK, 'dE' => $dE, 'dS' => $dS, 'elapsed' => $elapsed]);
        $writeBack();
        return ['ok' => true, 'now' => $now, 'date' => date('Y-m-d H:i:s', $now)];
    }
    if ($dK > $b['kills'] || $dE > $b['exp'] || $dS > $b['stones'] + $tradeSlack) {
        ac_log($uid, 'HB_RATE_EXCEEDED', ['dK' => $dK, 'dE' => $dE, 'dS' => $dS, 'elapsed' => $elapsed]);
        return ['ok' => false, 'err' => 'RATE_EXCEEDED', 'msg' => '心跳数据异常'];
    }
    $writeBack();
    return ['ok' => true, 'now' => $now, 'date' => date('Y-m-d H:i:s', $now)];
}
