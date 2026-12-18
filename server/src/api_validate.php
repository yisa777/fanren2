<?php
/**
 * 战斗结算校验（示例接口）
 * 收客户端战报摘要 replay:{rounds, dmgDealt, duration}，做边界抽查：
 *   1. rounds_valid      回合数在 1~50 之间
 *   2. dmg_cap            总伤害 ≤ 估算战力 × 回合数 × 3.0（含暴击/连击余量）
 *   3. duration_sane      时长在 回合数×0.5秒 ~ 1800秒 之间
 * 战力估算：优先用该用户云端存档里的攻击（player.stats.atk 或 player.atk），
 * 无存档时按 10 兜底（只做粗筛，不误杀正常玩家）。
 * 返回 {ok, checks:[{name, pass}]}，ok 为全部通过。
 */
declare(strict_types=1);

const DMG_CAP_RATIO = 3.0; // 伤害上限系数

/** 从用户存档估算战力（攻击） */
function battle_estimate_power(int $uid): float
{
    $save = save_get($uid);
    if ($save['blob'] === null) {
        return 10.0;
    }
    $data = json_decode((string)$save['blob'], true);
    if (!is_array($data) || !isset($data['player']) || !is_array($data['player'])) {
        return 10.0;
    }
    $p = $data['player'];
    $atk = $p['stats']['atk'] ?? $p['atk'] ?? null;
    if (!is_numeric($atk) || (float)$atk <= 0) {
        return 10.0;
    }
    return (float)$atk;
}

/** 战斗校验 */
function api_validate_battle(int $uid, $replay): array
{
    $checks = [];
    $add = function (string $name, bool $pass) use (&$checks) {
        $checks[] = ['name' => $name, 'pass' => $pass];
    };

    if (!is_array($replay)) {
        return ['ok' => false, 'err' => 'BAD_REPLAY', 'msg' => '缺少 replay 字段', 'checks' => []];
    }
    $rounds   = $replay['rounds'] ?? null;
    $dmgDealt = $replay['dmgDealt'] ?? null;
    $duration = $replay['duration'] ?? null;

    // 1. 回合数边界
    $roundsOk = is_numeric($rounds) && (int)$rounds >= 1 && (int)$rounds <= 50;
    $add('rounds_valid', $roundsOk);

    // 2. 总伤害上限
    $power  = battle_estimate_power($uid);
    $dmgOk  = is_numeric($dmgDealt) && (float)$dmgDealt >= 0
        && (!$roundsOk || (float)$dmgDealt <= $power * (int)$rounds * DMG_CAP_RATIO);
    $add('dmg_cap', $dmgOk);

    // 3. 时长合理性
    $durOk = is_numeric($duration) && (!$roundsOk
        || ((float)$duration >= (int)$rounds * 0.5 && (float)$duration <= 1800));
    $add('duration_sane', $durOk);

    $all = $roundsOk && $dmgOk && $durOk;
    $out = ['ok' => $all, 'checks' => $checks];
    if (!$all) {
        $out['err'] = 'BATTLE_FAIL';
        $out['msg'] = '战斗数据未通过校验';
    }
    return $out;
}
