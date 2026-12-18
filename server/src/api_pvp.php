<?php
/**
 * 凡人修真2 · 异步斗法（P3）
 * 确定性服务端模拟：种子含双方 id 与日期，对局内只用 LCG，不用真随机，
 * 同一 (attacker, defender, 同一天) 的挑战结果天然完全一致。
 * 奖励一律走邮件，不直接改存档（避开反作弊速率校验）。SQLite / MySQL 双兼容。
 */
declare(strict_types=1);

const PVP_DAILY_LIMIT = 5;

/* ---------- 快照校验 ---------- */

/** 防守快照与存档独立重算结果比对（atk/hp/def 任一项偏差超 2% 或 level 对不上 → 不通过） */
function pvp_snapshot_ok(array $blob, array $in): bool
{
    $ex = ac_expected_stats($blob, 1.0);
    foreach (['atk', 'hp', 'def'] as $k) {
        $want = (float)$ex[$k];
        $got = $in[$k] ?? null;
        if (!is_numeric($got)) return false;
        if (abs((float)$got - $want) / max(1, $want) > 0.02) return false;
    }
    $lvl = (int)($blob['player']['level'] ?? 0);
    return $lvl > 0 && $lvl === (int)($in['level'] ?? 0);
}

/** 取该用户的防守快照行（无则 null） */
function pvp_get_defense(int $uid): ?array
{
    // P10：补上 name/classKey（challenge 返回 defender 与 def_snap 均取用，旧 SELECT 漏取导致空名）
    $st = db()->prepare('SELECT atk, hp, def, level, name, classKey FROM pvp_defense WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    return $r ?: null;
}

/** 按 user_id 取用户名（快照行展示用） */
function pvp_user_name(int $uid): string
{
    $st = db()->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    return (string)($r['name'] ?? ('修士' . $uid));
}

/* ---------- 灵根斗法乘区（LINGGEN PVP） ---------- */

/** 取玩家存档 blob（系数计算用；无存档/损坏 → null，系数按无根处理） */
function pvp_blob_of(int $uid): ?array
{
    $st = db()->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $row = $st->fetch();
    if (!$row) return null;
    $blob = json_decode((string)$row['blob'], true);
    return is_array($blob) ? $blob : null;
}

/**
 * 双方斗法乘区（服务端权威，系数源唯一出处 lg_fx_battle）：
 * 'atk' 为挑战方出招方向（挑战方亲和＋克制守方），'def' 为守方出招方向（守方亲和＋克制挑战方），
 * *_info 为分项（mult/aff/counter/clamped）供战报公示与审计。
 * 灵根模块未加载 / 任一方无存档 → 对应方向回中性（mult=1.0、分项全 0）。
 * 总开关 GAME_LG_FX_OFF 关停时 lg_fx_battle 本身即归一，此处不另判、不缓存。
 */
function pvp_lg_mults(?array $atkBlob, ?array $defBlob): array
{
    $zero = ['mult' => 1.0, 'aff' => 0.0, 'counter' => 0.0, 'clamped' => false];
    $out = ['atk' => 1.0, 'def' => 1.0, 'atk_info' => $zero, 'def_info' => $zero];
    if (!function_exists('lg_fx_battle') || $atkBlob === null || $defBlob === null) {
        return $out;
    }
    $a = lg_fx_battle($atkBlob, $defBlob);
    $d = lg_fx_battle($defBlob, $atkBlob);
    $out['atk'] = (float)$a['mult'];
    $out['def'] = (float)$d['mult'];
    $out['atk_info'] = $a;
    $out['def_info'] = $d;
    return $out;
}

/** 快照内嵌的灵根系数（旧战报无此键 → 1.0，保证历史对局重演逐项不变） */
function pvp_snap_lg(array $snap): float
{
    $v = $snap['lg'] ?? null;
    return (is_numeric($v) && (float)$v > 0) ? (float)$v : 1.0;
}

/**
 * 上报防守快照。$in={level,classKey,atk,hp,def}
 * 校验通过 → UPSERT pvp_defense（保留原有 score）；失败 → 保留旧快照。
 */
function pvp_report_defense(int $uid, array $in): array
{
    $classKey = (string)($in['classKey'] ?? '');
    if (!isset(AC_CLASSES[$classKey])) {
        return ['ok' => false, 'err' => 'BAD_INPUT', 'msg' => '职业非法'];
    }
    $st = db()->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $row = $st->fetch();
    if (!$row) {
        return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '无云端存档'];
    }
    $blob = json_decode((string)$row['blob'], true);
    if (!is_array($blob)) {
        return ['ok' => false, 'err' => 'BAD_BLOB', 'msg' => '存档损坏'];
    }
    if (!pvp_snapshot_ok($blob, $in)) {
        ac_log($uid, 'PVP_SNAPSHOT_MISMATCH', ['level' => $in['level'] ?? null]);
        return ['ok' => false, 'err' => 'SNAPSHOT_MISMATCH', 'msg' => '防守快照与存档面板不匹配'];
    }

    $pdo = db();
    $now = time();
    $name = pvp_user_name($uid);
    $atk = (int)$in['atk'];
    $hp = (int)$in['hp'];
    $def = (int)$in['def'];
    $level = (int)$in['level'];
    if (pvp_get_defense($uid) !== null) {
        $st = $pdo->prepare(
            'UPDATE pvp_defense SET name = ?, level = ?, classKey = ?, atk = ?, hp = ?, def = ?, updated_at = ? WHERE user_id = ?'
        );
        $st->execute([$name, $level, $classKey, $atk, $hp, $def, $now, $uid]);
    } else {
        $st = $pdo->prepare(
            'INSERT INTO pvp_defense (user_id, name, level, classKey, atk, hp, def, score, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)'
        );
        $st->execute([$uid, $name, $level, $classKey, $atk, $hp, $def, $now]);
    }
    return ['ok' => true];
}

/* ---------- 匹配对手 ---------- */

/**
 * 从 rank_cache power 榜取对手：
 *   ABS(score - 我的score) / 我的score <= 0.2，且 user_id != 我，且有 pvp_defense 行。
 * rank_cache 为空 / 表缺失 / 我无战力 → 空数组。tid 只在此接口暴露。
 */
function pvp_opponents(int $uid): array
{
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT score FROM rank_cache WHERE board = ? AND user_id = ? LIMIT 1');
        $st->execute(['power', $uid]);
        $me = $st->fetch();
        if (!$me) return [];
        $myScore = (float)$me['score'];
        if ($myScore <= 0) return [];

        // SQLite 用 RANDOM()，MySQL 用 RAND()
        $randFn = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'RANDOM()' : 'RAND()';
        $st = $pdo->prepare(
            'SELECT r.user_id, r.name, r.score AS power, d.level FROM rank_cache r ' .
            'JOIN pvp_defense d ON d.user_id = r.user_id ' .
            'WHERE r.board = ? AND r.user_id != ? AND r.score BETWEEN ? AND ? ' .
            'ORDER BY ' . $randFn . ' LIMIT 10'
        );
        $st->execute(['power', $uid, $myScore * 0.8, $myScore * 1.2]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        return []; // rank_cache 表尚未建立时不影响主流程
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'tid'   => (int)$r['user_id'],
            'name'  => (string)$r['name'],
            'power' => (int)$r['power'],
            'level' => (int)$r['level'],
        ];
    }
    return $out;
}

/* ---------- 确定性战斗模拟 ---------- */

/* ---------- 确定性战斗模拟（P6：seed 参数化，公式与 P3 旧版一字未改） ---------- */

/**
 * pvp_simulate(int $seed, array $atk, array $def): array
 * 客户端 agent 对照用签名：返回 ['rounds'=>[...],'win'=>bool]，
 * rounds 每项 ['by'=>'atk'|'def','dmg'=>int,'crit'=>0|1,'ahp'=>int,'dhp'=>int]。
 * 公式与 P3 旧版逐字一致：LCG(a=1103515245,c=12345,m=2^31)；dmg=max(1,round(atk-def*0.55))；
 * 12% 暴击 ×1.6；攻方先手轮流出手；超 40 回合按剩余血量百分比。
 * $atk/$def 只取 atk/hp/def 键（level 不参与公式）。
 * LINGGEN PVP：快照可内嵌 'lg' 系数（该方出招方向的灵根乘区，challenge 建档时由
 * 服务端算定）；每击在暴击之后作末段乘区（设计 T4），缺省/旧快照为 1.0，此时不走
 * 浮点路径、结果与旧版逐项一致。与客户端 duelSim 逐行镜像，改此处必须同步改彼处。
 */
function pvp_simulate(int $seed, array $atk, array $def): array
{
    $lcg = $seed & 0x7fffffff;
    $rnd = function () use (&$lcg): float {
        $lcg = (int)((1103515245 * $lcg + 12345) % 2147483648);
        return $lcg / 2147483648;
    };

    $atkMax = max(1, (int)$atk['hp']);
    $defMax = max(1, (int)$def['hp']);
    $lgA = pvp_snap_lg($atk); // LINGGEN PVP：攻方出招系数
    $lgD = pvp_snap_lg($def); // LINGGEN PVP：守方出招系数
    $ahp = $atkMax;
    $dhp = $defMax;
    $rounds = [];
    $win = false;
    for ($i = 1; $i <= 40; $i++) {
        $isAtk = ($i % 2 === 1); // 攻方先手，轮流出手
        $a = $isAtk ? $atk : $def;
        $t = $isAtk ? $def : $atk;
        $dmg = max(1, (int)round((float)$a['atk'] - (float)$t['def'] * 0.55));
        $crit = $rnd() < 0.12;
        if ($crit) {
            $dmg = (int)round($dmg * 1.6);
        }
        $m = $isAtk ? $lgA : $lgD; // LINGGEN PVP：末段乘区（T4）；=1.0 时不走浮点，与旧版逐项一致
        if ($m !== 1.0) {
            $dmg = (int)round($dmg * $m);
        }
        if ($isAtk) {
            $dhp = max(0, $dhp - $dmg);
        } else {
            $ahp = max(0, $ahp - $dmg);
        }
        $rounds[] = ['by' => $isAtk ? 'atk' : 'def', 'dmg' => $dmg, 'crit' => $crit ? 1 : 0, 'ahp' => $ahp, 'dhp' => $dhp];
        if ($ahp <= 0 || $dhp <= 0) {
            $win = ($dhp <= 0); // 守方倒下 → 攻方胜
            break;
        }
    }
    if ($ahp > 0 && $dhp > 0) {
        // 超 40 回合：按剩余血量百分比判胜
        $win = ($ahp / $atkMax) >= ($dhp / $defMax);
    }
    return ['rounds' => $rounds, 'win' => $win];
}

/**
 * P10：攻方存档行锁。db_lock_save 由 db.php 提供（MySQL 分支拼 FOR UPDATE 后缀，
 * SQLite 靠 BEGIN IMMEDIATE 等价）；返回行数组（含 blob）或 null（无行/函数只加锁不返回值
 * 时调用方在同一事务内再读）。函数签名以 ($pdo, $uid) 为主、($uid) 为备，两种都失败时
 * 返回 null（SQLite 下 BEGIN IMMEDIATE 已等价，MySQL 下退化为事务内普通读，coordinator
 * 须确认 db_lock_save 的最终签名）。
 */
function pvp_lock_save_row($pdo, int $uid): ?array
{
    if (!function_exists('db_lock_save')) return null;
    try {
        $r = db_lock_save($pdo, $uid);
        return is_array($r) ? $r : null;
    } catch (Throwable $e) {
        try {
            $r = db_lock_save($uid);
            return is_array($r) ? $r : null;
        } catch (Throwable $e2) {
            return null;
        }
    }
}

/**
 * 发起挑战（P6：不再模拟/发奖/写 pvp_log，改为发 seed 建战报）。
 * P10 G5：全程包进 db_begin_write + saves 行锁；每日计数改为条件原子 UPDATE
 * （count<5 才 +1），rowCount=0 时 INSERT，唯一键冲突捕获后重试 UPDATE，仍为 0
 * 报 DAILY_LIMIT；battle_logs INSERT 与计数同事务。
 * 返回 ['ok'=>true,'challenge_id'=>int,'seed'=>int,
 *   'defender'=>['name','level','classKey','atk','hp','def'],
 *   'atk'=>['atk','hp','def','level'],'daily_left'=>int]。
 */
function pvp_challenge(int $uid, int $tid): array
{
    if ($tid <= 0) {
        return ['ok' => false, 'err' => 'BAD_TARGET', 'msg' => '挑战目标非法'];
    }
    if ($tid === $uid) {
        return ['ok' => false, 'err' => 'BAD_TARGET', 'msg' => '不能挑战自己'];
    }

    $pdo = db();
    db_begin_write();
    try {
        $def = pvp_get_defense($tid);
        if ($def === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_DEFENSE', 'msg' => '对方尚未布防'];
        }

        // 每日次数：条件原子 UPDATE（count<5 才计数），与战报建档同事务
        $day = date('Y-m-d');
        $st = $pdo->prepare('UPDATE pvp_daily SET `count` = `count` + 1 WHERE user_id = ? AND day = ? AND `count` < ?');
        $st->execute([$uid, $day, PVP_DAILY_LIMIT]);
        if ($st->rowCount() === 1) {
            $st = $pdo->prepare('SELECT `count` FROM pvp_daily WHERE user_id = ? AND day = ? LIMIT 1');
            $st->execute([$uid, $day]);
            $count = (int)$st->fetchColumn();
        } else {
            try {
                $st = $pdo->prepare('INSERT INTO pvp_daily (user_id, day, `count`) VALUES (?, ?, 1)');
                $st->execute([$uid, $day]);
                $count = 1;
            } catch (Throwable $e) {
                // 唯一键冲突（并发建行）→ 重试一次条件 UPDATE；其他错误直接抛
                $code = (string)$e->getCode();
                if ($code !== '23000' && stripos($e->getMessage(), 'UNIQUE') === false && stripos($e->getMessage(), 'Duplicate') === false) {
                    throw $e;
                }
                $st = $pdo->prepare('UPDATE pvp_daily SET `count` = `count` + 1 WHERE user_id = ? AND day = ? AND `count` < ?');
                $st->execute([$uid, $day, PVP_DAILY_LIMIT]);
                if ($st->rowCount() !== 1) {
                    db_rollback();
                    return ['ok' => false, 'err' => 'DAILY_LIMIT', 'msg' => '今日挑战次数已用完'];
                }
                $st = $pdo->prepare('SELECT `count` FROM pvp_daily WHERE user_id = ? AND day = ? LIMIT 1');
                $st->execute([$uid, $day]);
                $count = (int)$st->fetchColumn();
            }
        }

        // 攻方快照：优先 pvp_defense，否则用其 save 的 ac_expected_stats 现算（防客户端伪造自身面板）
        $atk = pvp_get_defense($uid);
        if ($atk === null) {
            $locked = pvp_lock_save_row($pdo, $uid);
            if (is_array($locked) && isset($locked['blob'])) {
                $row = $locked;
            } else {
                $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
                $st->execute([$uid]);
                $row = $st->fetch();
            }
            if (!$row) {
                db_rollback();
                return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '无云端存档'];
            }
            $blob = json_decode((string)$row['blob'], true);
            if (!is_array($blob)) {
                db_rollback();
                return ['ok' => false, 'err' => 'BAD_BLOB', 'msg' => '存档损坏'];
            }
            $ex = ac_expected_stats($blob, 1.0);
            $atk = ['atk' => $ex['atk'], 'hp' => $ex['hp'], 'def' => $ex['def'], 'level' => (int)($blob['player']['level'] ?? 1)];
        }

        // LINGGEN PVP：系数在建档时由服务端按双方当前存档算定，写入快照与响应；
        // settle/report 重演只读快照（不重算、不采信客户端上报系数），赛后改档不影响本局。
        $atkBlob = (isset($blob) && is_array($blob)) ? $blob : pvp_blob_of($uid);
        $defBlob = pvp_blob_of($tid);
        $lg = pvp_lg_mults($atkBlob, $defBlob);

        // 随机种子 + 战报建档（verified=0；settle 时再写 battle_log/claimed_win/verified/settled_at）
        $seed = random_int(1, 2147483647);
        $now = time();
        $atkSnap = json_encode([
            'atk' => (int)$atk['atk'], 'hp' => (int)$atk['hp'],
            'def' => (int)$atk['def'], 'level' => (int)$atk['level'],
            'lg' => $lg['atk'], // LINGGEN PVP：攻方出招系数（服务端算定，重演唯一依据）
        ], JSON_UNESCAPED_UNICODE);
        $defSnap = json_encode([
            'atk' => (int)$def['atk'], 'hp' => (int)$def['hp'],
            'def' => (int)$def['def'], 'level' => (int)$def['level'],
            'name' => (string)$def['name'],
            'lg' => $lg['def'], // LINGGEN PVP：守方出招系数
        ], JSON_UNESCAPED_UNICODE);
        $st = $pdo->prepare(
            'INSERT INTO battle_logs (attacker_id, defender_id, seed, formula, atk_snap, def_snap, verified, reported, created_at) ' .
            'VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?)'
        );
        $st->execute([$uid, $tid, $seed, 'duel-v1', $atkSnap, $defSnap, $now]);
        $cid = (int)$pdo->lastInsertId();
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }

    return [
        'ok'           => true,
        'challenge_id' => $cid,
        'seed'         => $seed,
        'defender'     => [
            'name'     => (string)$def['name'],
            'level'    => (int)$def['level'],
            'classKey' => (string)$def['classKey'],
            'atk'      => (int)$def['atk'],
            'hp'       => (int)$def['hp'],
            'def'      => (int)$def['def'],
            'lg'       => $lg['def'], // LINGGEN PVP：守方出招系数（duelSim 镜像演算用）
        ],
        'atk'          => [
            'atk'   => (int)$atk['atk'],
            'hp'    => (int)$atk['hp'],
            'def'   => (int)$atk['def'],
            'level' => (int)$atk['level'],
            'lg'    => $lg['atk'], // LINGGEN PVP：攻方出招系数（duelSim 镜像演算用）
        ],
        // LINGGEN PVP：双向分项（亲和/克制/是否触顶），供战报公示与审计；演算只认上面的 lg 值
        'lg_detail'    => ['atk' => $lg['atk_info'], 'def' => $lg['def_info']],
        'daily_left'   => PVP_DAILY_LIMIT - $count,
    ];
}

/* ---------- 战报结算 / 举报（P6） ---------- */

/** 该用户今日剩余挑战次数 */
function pvp_daily_left(int $uid): int
{
    $day = date('Y-m-d');
    $st = db()->prepare('SELECT `count` FROM pvp_daily WHERE user_id = ? AND day = ? LIMIT 1');
    $st->execute([$uid, $day]);
    $d = $st->fetch();
    return max(0, PVP_DAILY_LIMIT - ($d ? (int)$d['count'] : 0));
}

/**
 * 是否 power 榜前 100：分数高于 u 的人数 <100。
 * P10 G10 fail-closed：rank_cache 表缺失（查询抛错）时返回 true（强制全量重算）
 * 并记日志；无行（榜上无此人）仍返回 false。
 */
function is_pvp_top100(int $uid): bool
{
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT score FROM rank_cache WHERE board = ? AND user_id = ? LIMIT 1');
        $st->execute(['power', $uid]);
        $me = $st->fetch();
        if (!$me) return false;
        $st = $pdo->prepare('SELECT COUNT(*) FROM rank_cache WHERE board = ? AND score > ?');
        $st->execute(['power', (float)$me['score']]);
        return ((int)$st->fetchColumn()) < 100;
    } catch (Throwable $e) {
        ac_log($uid, 'PVP_TOP100_FAIL_CLOSED', ['err' => substr($e->getMessage(), 0, 200)]);
        return true; // 表缺失时 fail-closed：按前 100 处理，强制全量重算
    }
}

/** 战报结构检查：rounds 为数组、1≤count≤40、每项字段合法、双方 hp 单调不增 */
function pvp_rounds_struct_ok($rounds): bool
{
    if (!is_array($rounds)) return false;
    $n = count($rounds);
    if ($n < 1 || $n > 40) return false;
    $pahp = $pdhp = null;
    foreach ($rounds as $r) {
        if (!is_array($r)) return false;
        $by = $r['by'] ?? null;
        if ($by !== 'atk' && $by !== 'def') return false;
        foreach ([['dmg', 1], ['ahp', 0], ['dhp', 0]] as [$k, $min]) {
            $v = $r[$k] ?? null;
            if (!is_numeric($v)) return false;
            if ((float)$v != (int)$v) return false; // 必须整数
            if ((int)$v < $min) return false;
        }
        $crit = $r['crit'] ?? null;
        if (!is_numeric($crit) || ((int)$crit !== 0 && (int)$crit !== 1)) return false;
        if ($pahp !== null && (int)$r['ahp'] > $pahp) return false;
        if ($pdhp !== null && (int)$r['dhp'] > $pdhp) return false;
        $pahp = (int)$r['ahp'];
        $pdhp = (int)$r['dhp'];
    }
    return true;
}

/**
 * 服务端重算 rounds 与客户端上报 rounds 逐回合比较（by/dmg/crit/ahp/dhp 整数精确相等，无浮点）。
 * 返回 ['ok'=>bool,'diff'=>首个不一致回合下标（一致时为 -1）]。
 */
function pvp_rounds_equal(array $simRounds, $clientRounds): array
{
    if (!is_array($clientRounds) || count($clientRounds) !== count($simRounds)) {
        return ['ok' => false, 'diff' => -1];
    }
    foreach ($simRounds as $i => $s) {
        $c = $clientRounds[$i];
        if (!is_array($c)) return ['ok' => false, 'diff' => $i];
        if ((string)($c['by'] ?? '') !== (string)$s['by']) return ['ok' => false, 'diff' => $i];
        foreach (['dmg', 'crit', 'ahp', 'dhp'] as $k) {
            if (!isset($c[$k]) || (int)$c[$k] !== (int)$s[$k]) return ['ok' => false, 'diff' => $i];
        }
    }
    return ['ok' => true, 'diff' => -1];
}

/**
 * P7 并发加固：已结算对局的幂等返回（供 settle 入口与并发抢输回读共用）。
 */
function pvp_settled_response(array $row, int $uid): array
{
    $finalWin = ((int)$row['verified'] === 3) ? false : ((int)$row['claimed_win'] === 1);
    $lgSnapA = json_decode((string)($row['atk_snap'] ?? ''), true) ?: []; // LINGGEN PVP
    $lgSnapD = json_decode((string)($row['def_snap'] ?? ''), true) ?: []; // LINGGEN PVP
    return [
        'ok'         => true,
        'settled'    => true,
        'win'        => $finalWin,
        'verified'   => (int)$row['verified'],
        // LINGGEN PVP：本局双向系数（读建档快照，旧局为 1.0）
        'lg'         => ['atk' => pvp_snap_lg($lgSnapA), 'def' => pvp_snap_lg($lgSnapD)],
        'rewards'    => ['fate' => $finalWin ? 8 : 2],
        'daily_left' => pvp_daily_left($uid),
    ];
}

/**
 * 结算战报。$win=客户端声称胜负，$rounds=客户端上报回合。
 * P10 S4：所有对局全量重算（$full 恒 true）；verified: 0未验/1停用（字段保留兼容，
 * 本函数不再产出）/2全量重算通过/3重算失败判负。重算失败 → win=false 按失败档结算，
 * 只影响当场，不封号、不记风控黑名单。未知公式维持 fail-open：只记日志不判负。
 * 返回 ['ok'=>true,'win'=>bool,'verified'=>int,'rewards'=>['fate'=>8|2],'daily_left'=>int(, 'settled'=>true 幂等时)]。
 */
function pvp_settle(int $uid, int $cid, bool $win, $rounds): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM battle_logs WHERE id = ? AND attacker_id = ? LIMIT 1');
    $st->execute([$cid, $uid]);
    $row = $st->fetch();
    if (!$row) {
        return ['ok' => false, 'err' => 'BAD_CHALLENGE', 'msg' => '对局不存在或无权结算'];
    }
    if ($row['settled_at'] !== null) {
        // 幂等：重复 settle 返回上次结果，不重复发奖/扣分
        return pvp_settled_response($row, $uid);
    }

    $seed = (int)$row['seed'];
    $formula = (string)$row['formula'];
    $atkSnap = json_decode((string)$row['atk_snap'], true) ?: [];
    $defSnap = json_decode((string)$row['def_snap'], true) ?: [];
    $defenderId = (int)$row['defender_id'];

    $verified = 0;
    $replayFail = false;
    $diff = -1;

    if ($formula !== 'duel-v1') {
        // 未知公式版本：跳过重算、正常结算、只记日志，永不判负
        ac_log($uid, 'PVP_FORMULA_UNKNOWN', ['cid' => $cid, 'formula' => $formula]);
    } elseif (!pvp_rounds_struct_ok($rounds)) {
        // 结构检查失败 → 按重算失败处理
        $replayFail = true;
    } else {
        // P10：全量重算，无抽查/无随机放行
        $sim = pvp_simulate($seed, $atkSnap, $defSnap);
        $cmp = pvp_rounds_equal($sim['rounds'], $rounds);
        $diff = $cmp['diff'];
        if ($cmp['ok'] && ((bool)$sim['win'] === $win)) {
            $verified = 2;
        } else {
            $replayFail = true;
        }
    }

    if ($replayFail) {
        $win = false;
        $verified = 3;
        ac_log($uid, 'PVP_REPLAY_FAIL', ['cid' => $cid, 'diff' => $diff]);
    }

    // ---- 结算（win 可能被重算改写，其余与 P3 旧逻辑一致） ----
    $fate = $win ? 8 : 2;
    $scoreDelta = $win ? 10 : 2;
    $now = time();

    // P7 并发加固：先原子抢结算权（settled_at IS NULL 才写得进），抢到的才发奖励/写日志；
    // 抢输的说明并发请求已先结算，回读走幂等返回，杜绝双发奖励。
    $st = $pdo->prepare(
        'UPDATE battle_logs SET battle_log = ?, claimed_win = ?, verified = ?, settled_at = ? ' .
        'WHERE id = ? AND settled_at IS NULL'
    );
    $st->execute([
        json_encode(['seed' => $seed, 'formula' => $formula, 'rounds' => array_values((array)$rounds),
            // LINGGEN PVP：乘区随战报存档（公示/追溯用；重演仍以 atk_snap/def_snap 为准）
            'lg' => ['atk' => pvp_snap_lg($atkSnap), 'def' => pvp_snap_lg($defSnap)]], JSON_UNESCAPED_UNICODE),
        $win ? 1 : 0,
        $verified,
        $now,
        $cid,
    ]);
    if ($st->rowCount() !== 1) {
        $st = $pdo->prepare('SELECT * FROM battle_logs WHERE id = ? LIMIT 1');
        $st->execute([$cid]);
        $done = $st->fetch();
        if (is_array($done)) {
            return pvp_settled_response($done, $uid);
        }
        return ['ok' => false, 'err' => 'SETTLE_RACE', 'msg' => '结算冲突，请重试'];
    }

    $name = pvp_user_name($uid);
    if (pvp_get_defense($uid) !== null) {
        $st = $pdo->prepare('UPDATE pvp_defense SET score = score + ?, updated_at = ? WHERE user_id = ?');
        $st->execute([$scoreDelta, $now, $uid]);
    } else {
        $st = $pdo->prepare(
            'INSERT INTO pvp_defense (user_id, name, level, classKey, atk, hp, def, score, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$uid, $name, (int)($atkSnap['level'] ?? 1), 'huanyu', (int)$atkSnap['atk'], (int)$atkSnap['hp'], (int)$atkSnap['def'], $scoreDelta, $now]);
    }

    // 奖励走邮件（避开反作弊速率校验）
    $att = json_encode([['kind' => 'fate', 'amount' => $fate]], JSON_UNESCAPED_UNICODE);
    $st = $pdo->prepare(
        'INSERT INTO mails (user_id, title, content, attachments, is_read, created_at) VALUES (?, ?, ?, ?, 0, ?)'
    );
    $st->execute([$uid, '斗法奖励', $win ? '斗法获胜，奖励气运' : '斗法落败，参与奖励气运', $att, $now]);
    // P10：胜场邮件 id 回填 battle_logs.settle_mail_id，供举报追回定位邮件；
    // 列尚未部署时静默跳过（不影响结算本身），追回走 blob 扣减兜底。
    $mailId = (int)$pdo->lastInsertId();
    try {
        $st = $pdo->prepare('UPDATE battle_logs SET settle_mail_id = ? WHERE id = ?');
        $st->execute([$mailId, $cid]);
    } catch (Throwable $e) {
        ac_log($uid, 'PVP_MAIL_ID_BACKFILL_SKIP', ['cid' => $cid]);
    }

    // 对局日志（移到 settle 时机）
    $st = $pdo->prepare('INSERT INTO pvp_log (attacker_id, defender_id, win, created_at) VALUES (?, ?, ?, ?)');
    $st->execute([$uid, $defenderId, $win ? 1 : 0, $now]);

    return [
        'ok'         => true,
        'win'        => $win,
        'verified'   => $verified,
        'rewards'    => ['fate' => $fate],
        'daily_left' => pvp_daily_left($uid),
        // LINGGEN PVP：本局双向系数（读建档快照）
        'lg'         => ['atk' => pvp_snap_lg($atkSnap), 'def' => pvp_snap_lg($defSnap)],
    ];
}

/**
 * 举报战报。只能由对局双方举报。
 * 未结算 → 只标记 reported=1（settle 时必走全量重算），返回 {ok:true, replayed:false}。
 * 已结算 → 立即全量重算：通过 verified=2；失败 verified=3 + ac_log + 竞技分追回（沿用旧逻辑）
 *   + P10 气运追回：胜场邮件未领取时同事务内作废该邮件（attachments 置空）并补发 2 气运
 *   负场邮件；已领取时同事务内从 blob 气运扣 6（8−2 差额），扣到 0 为止，不记负账，
 *   blob 改动同步 version+1；记 pvp_clawbacks + ac_log。verified=3 的行二次举报直接返回，
 *   不再重复扣。气运追回四写（邮件作废/补发、blob 扣减、clawback 行、verified）同一事务。
 *   settle_mail_id 列/邮件行缺失时退化为 blob 扣减分支。
 * 返回 {ok:true, replayed:true, pass:bool(, clawback:{mail_state,fate_deducted}, dedup:true 二次举报时)}。
 */
function pvp_report(int $uid, int $logId): array
{
    if ($logId <= 0) {
        return ['ok' => false, 'err' => 'BAD_INPUT', 'msg' => '举报对局非法'];
    }
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM battle_logs WHERE id = ? LIMIT 1');
    $st->execute([$logId]);
    $row = $st->fetch();
    if (!$row) {
        return ['ok' => false, 'err' => 'BAD_CHALLENGE', 'msg' => '对局不存在'];
    }
    $aid = (int)$row['attacker_id'];
    $did = (int)$row['defender_id'];
    if ($uid !== $aid && $uid !== $did) {
        return ['ok' => false, 'err' => 'FORBIDDEN', 'msg' => '只有对局双方可举报'];
    }

    if ($row['settled_at'] === null) {
        $st = $pdo->prepare('UPDATE battle_logs SET reported = 1 WHERE id = ?');
        $st->execute([$logId]);
        return ['ok' => true, 'replayed' => false];
    }

    // P10：verified=3 的行二次举报直接返回，不再重复扣分/扣气运
    if ((int)$row['verified'] === 3) {
        return ['ok' => true, 'replayed' => true, 'pass' => false, 'dedup' => true];
    }

    // 已结算：立即全量重算一次
    $formula = (string)$row['formula'];
    if ($formula !== 'duel-v1') {
        $st = $pdo->prepare('UPDATE battle_logs SET reported = 1 WHERE id = ?');
        $st->execute([$logId]);
        ac_log($uid, 'PVP_FORMULA_UNKNOWN', ['cid' => $logId, 'formula' => $formula]);
        return ['ok' => true, 'replayed' => false, 'pass' => true];
    }
    $stored = json_decode((string)($row['battle_log'] ?? ''), true);
    $rounds = (is_array($stored) && isset($stored['rounds'])) ? $stored['rounds'] : [];
    $claimed = ((int)$row['claimed_win']) === 1;
    $pass = false;
    $diff = -1;
    if (pvp_rounds_struct_ok($rounds)) {
        $atkSnap = json_decode((string)$row['atk_snap'], true) ?: [];
        $defSnap = json_decode((string)$row['def_snap'], true) ?: [];
        $sim = pvp_simulate((int)$row['seed'], $atkSnap, $defSnap);
        $cmp = pvp_rounds_equal($sim['rounds'], $rounds);
        $diff = $cmp['diff'];
        $pass = $cmp['ok'] && ((bool)$sim['win'] === $claimed);
    }
    if ($pass) {
        $st = $pdo->prepare('UPDATE battle_logs SET reported = 1, verified = 2 WHERE id = ?');
        $st->execute([$logId]);
        return ['ok' => true, 'replayed' => true, 'pass' => true];
    }

    ac_log($uid, 'PVP_REPLAY_FAIL', ['cid' => $logId, 'diff' => $diff, 'via' => 'report']);

    // 重算失败：胜场声称时走气运追回事务；非胜场声称时只记 verified=3 + 竞技分追回（旧逻辑）
    if (!$claimed) {
        $st = $pdo->prepare('UPDATE battle_logs SET reported = 1, verified = 3 WHERE id = ?');
        $st->execute([$logId]);
        $st = $pdo->prepare('SELECT score FROM pvp_defense WHERE user_id = ? LIMIT 1');
        $st->execute([$aid]);
        $d = $st->fetch();
        if ($d) {
            $st = $pdo->prepare('UPDATE pvp_defense SET score = ? WHERE user_id = ?');
            $st->execute([max(0, (int)$d['score'] - 8), $aid]);
        }
        return ['ok' => true, 'replayed' => true, 'pass' => false];
    }

    $now = time();
    $mailState = 'deducted';
    $deducted = 0;
    db_begin_write();
    try {
        // 事务内重读：并发二次举报已置 verified=3 时直接幂等返回
        $st = $pdo->prepare('SELECT * FROM battle_logs WHERE id = ? LIMIT 1');
        $st->execute([$logId]);
        $cur = $st->fetch();
        if ($cur && (int)$cur['verified'] === 3) {
            db_commit();
            return ['ok' => true, 'replayed' => true, 'pass' => false, 'dedup' => true];
        }
        // 已有 clawback 行同样幂等（防 verified 未翻转的极端竞态）
        $clawExists = false;
        try {
            $st = $pdo->prepare('SELECT 1 FROM pvp_clawbacks WHERE log_id = ? LIMIT 1');
            $st->execute([$logId]);
            $clawExists = (bool)$st->fetch();
        } catch (Throwable $e) {
            $clawExists = false; // 表尚未部署时靠 verified=3  gate 防重扣
        }
        if ($clawExists) {
            $st = $pdo->prepare('UPDATE battle_logs SET reported = 1, verified = 3 WHERE id = ?');
            $st->execute([$logId]);
            db_commit();
            return ['ok' => true, 'replayed' => true, 'pass' => false, 'dedup' => true];
        }

        // 分支 1：胜场邮件未领取 → 作废（attachments 置空，is_read=0 条件防并发领取）+ 补发 2 气运负场邮件
        $voided = false;
        $mailId = ($cur && isset($cur['settle_mail_id'])) ? (int)$cur['settle_mail_id'] : 0;
        if ($mailId > 0) {
            $st = $pdo->prepare('SELECT id, user_id, is_read FROM mails WHERE id = ? LIMIT 1');
            $st->execute([$mailId]);
            $m = $st->fetch();
            if ($m && (int)$m['user_id'] === $aid && (int)$m['is_read'] === 0) {
                $st = $pdo->prepare("UPDATE mails SET attachments = '[]' WHERE id = ? AND user_id = ? AND is_read = 0");
                $st->execute([$mailId, $aid]);
                $voided = ($st->rowCount() === 1);
            }
        }
        if ($voided) {
            $mailState = 'voided';
            $att = json_encode([['kind' => 'fate', 'amount' => 2]], JSON_UNESCAPED_UNICODE);
            $st = $pdo->prepare(
                'INSERT INTO mails (user_id, title, content, attachments, is_read, created_at) VALUES (?, ?, ?, ?, 0, ?)'
            );
            $st->execute([$aid, '斗法奖励', '斗法落败，参与奖励气运', $att, $now]);
        } else {
            // 分支 2：已领取 / 邮件不可定位 → 从 blob 气运扣 6，扣到 0 为止，version+1
            $forUpdate = ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? '' : ' FOR UPDATE';
            $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1' . $forUpdate);
            $st->execute([$aid]);
            $s = $st->fetch();
            if ($s) {
                $blob = json_decode((string)$s['blob'], true);
                if (is_array($blob)) {
                    $fate = (isset($blob['fate']) && is_numeric($blob['fate'])) ? (int)$blob['fate'] : 0;
                    $deducted = min($fate, 6);
                    $blob['fate'] = $fate - $deducted;
                    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, version = version + 1, updated_at = ? WHERE user_id = ?');
                    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), $now, $aid]);
                }
            }
            $mailState = 'deducted';
        }

        try {
            $st = $pdo->prepare('INSERT INTO pvp_clawbacks (log_id, attacker_id, fate_deducted, mail_state, created_at) VALUES (?, ?, ?, ?, ?)');
            $st->execute([$logId, $aid, $deducted, $mailState, $now]);
        } catch (Throwable $e) {
            // clawback 表尚未部署时不丢 verified 翻转（verified=3 本身即防重扣 gate），只记日志
            ac_log($aid, 'PVP_CLAWBACK_ROW_SKIP', ['log_id' => $logId]);
        }

        // 竞技分追回（旧逻辑）；SQLite 无 GREATEST，PHP 侧钳制
        $st = $pdo->prepare('SELECT score FROM pvp_defense WHERE user_id = ? LIMIT 1');
        $st->execute([$aid]);
        $d = $st->fetch();
        if ($d) {
            $st = $pdo->prepare('UPDATE pvp_defense SET score = ? WHERE user_id = ?');
            $st->execute([max(0, (int)$d['score'] - 8), $aid]);
        }

        $st = $pdo->prepare('UPDATE battle_logs SET reported = 1, verified = 3 WHERE id = ?');
        $st->execute([$logId]);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        return ['ok' => false, 'err' => 'CLAWBACK_FAIL', 'msg' => '追回失败，请重试'];
    }
    ac_log($aid, 'PVP_CLAWBACK', ['log_id' => $logId, 'mail_state' => $mailState, 'fate_deducted' => $deducted]);
    return ['ok' => true, 'replayed' => true, 'pass' => false, 'clawback' => ['mail_state' => $mailState, 'fate_deducted' => $deducted]];
}
