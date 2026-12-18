<?php
/**
 * 凡人修真2 · 成就服务端（P4）
 * 路由（见 public/index.php）：
 *   POST /api/achieve/:id/claim  领取成就（服务端从该用户 saves.blob 独立核验条件）
 *   GET  /api/achieve/claimed     已领取成就 id 列表（客户端渲染用）
 * 成就阈值与奖励以本文件的 ACHIEVE_DEFS 为准（与客户端 src/js/achieve.js 对应，
 * 但奖励/条件永远以服务端核验结果为准，全防伪造）。奖励走个人邮件附件。
 */
declare(strict_types=1);

/**
 * 成就定义：id => [name, type, need, reward]。
 * type 取值：level=player.level / kills=blob.kills / realm=player.realm（境界下标）
 *           refine=gear 最大强化 lv / pet=beast.list 最大开窍重数
 *           trade=blob.trade.count / pvp=pvp_log 参与次数（服务端表）
 *           signin=sign_ins.streak（服务端表）
 */
const ACHIEVE_DEFS = [
    // 等级
    'lv_10'  => ['name' => '初露锋芒', 'type' => 'level',  'need' => 10,   'reward' => [['kind' => 'stones', 'amount' => 500]]],
    'lv_30'  => ['name' => '渐入佳境', 'type' => 'level',  'need' => 30,   'reward' => [['kind' => 'stones', 'amount' => 1500]]],
    'lv_60'  => ['name' => '名震一方', 'type' => 'level',  'need' => 60,   'reward' => [['kind' => 'stones', 'amount' => 5000]]],
    // 击杀
    'kill_100'   => ['name' => '小试牛刀', 'type' => 'kills',  'need' => 100,   'reward' => [['kind' => 'stones', 'amount' => 300]]],
    'kill_1000'  => ['name' => '杀伐果断', 'type' => 'kills',  'need' => 1000,  'reward' => [['kind' => 'stones', 'amount' => 1000]]],
    'kill_10000' => ['name' => '万人斩',   'type' => 'kills',  'need' => 10000, 'reward' => [['kind' => 'fate',   'amount' => 15]]],
    // 境界（player.realm 为 realmRanks 下标：5=炼气六层 / 9=筑基初期 / 13=金丹初期）
    'realm_5'  => ['name' => '炼气小成', 'type' => 'realm',  'need' => 5,    'reward' => [['kind' => 'stones', 'amount' => 800]]],
    'realm_9'  => ['name' => '筑基有望', 'type' => 'realm',  'need' => 9,    'reward' => [['kind' => 'pills',  'amount' => 3]]],
    'realm_13' => ['name' => '金丹可期', 'type' => 'realm',  'need' => 13,   'reward' => [['kind' => 'fate',   'amount' => 12]]],
    // 强化
    'ref_3'  => ['name' => '初淬', 'type' => 'refine', 'need' => 3, 'reward' => [['kind' => 'stones', 'amount' => 400]]],
    'ref_6'  => ['name' => '精炼', 'type' => 'refine', 'need' => 6, 'reward' => [['kind' => 'pills',  'amount' => 2]]],
    'ref_9'  => ['name' => '神兵', 'type' => 'refine', 'need' => 9, 'reward' => [['kind' => 'fate',   'amount' => 10]]],
    // 宠物开窍
    'pet_1'  => ['name' => '灵宠初醒', 'type' => 'pet',    'need' => 1, 'reward' => [['kind' => 'stones', 'amount' => 500]]],
    'pet_2'  => ['name' => '灵宠通玄', 'type' => 'pet',    'need' => 2, 'reward' => [['kind' => 'tokens', 'amount' => 5]]],
    'pet_3'  => ['name' => '灵宠化形', 'type' => 'pet',    'need' => 3, 'reward' => [['kind' => 'fate',   'amount' => 10]]],
    // 交易
    'trade_1'  => ['name' => '初涉商海', 'type' => 'trade',  'need' => 1,  'reward' => [['kind' => 'stones', 'amount' => 300]]],
    'trade_10' => ['name' => '商贾小成', 'type' => 'trade',  'need' => 10, 'reward' => [['kind' => 'fate',   'amount' => 5]]],
    'trade_50' => ['name' => '富甲一方', 'type' => 'trade',  'need' => 50, 'reward' => [['kind' => 'fate',   'amount' => 20]]],
    // 斗法（pvp_log 参与次数，服务端表，权威）
    'pvp_1'   => ['name' => '初登擂台', 'type' => 'pvp',    'need' => 1,   'reward' => [['kind' => 'stones', 'amount' => 300]]],
    'pvp_20'  => ['name' => '斗法老手', 'type' => 'pvp',    'need' => 20,  'reward' => [['kind' => 'pills',  'amount' => 3]]],
    'pvp_100' => ['name' => '斗战胜佛', 'type' => 'pvp',    'need' => 100, 'reward' => [['kind' => 'fate',   'amount' => 20]]],
    // 签到（sign_ins.streak，服务端表，权威）
    'sign_3'  => ['name' => '坚持小成', 'type' => 'signin', 'need' => 3,  'reward' => [['kind' => 'stones', 'amount' => 500]]],
    'sign_7'  => ['name' => '七日不辍', 'type' => 'signin', 'need' => 7,  'reward' => [['kind' => 'tokens', 'amount' => 5]]],
    'sign_14' => ['name' => '半月恒心', 'type' => 'signin', 'need' => 14, 'reward' => [['kind' => 'fate',   'amount' => 15]]],
];

/** 按 type 从服务端存档 blob / 服务端表独立计算当前进度（权威） */
function achieve_progress($pdo, int $uid, array $blob, string $type): int
{
    switch ($type) {
        case 'level':
            return (int)($blob['player']['level'] ?? 0);
        case 'kills':
            return (int)($blob['kills'] ?? 0);
        case 'realm':
            return (int)($blob['player']['realm'] ?? 0);
        case 'refine': {
            $mx = 0;
            foreach (($blob['gear'] ?? []) as $g) {
                if (is_array($g)) {
                    $mx = max($mx, (int)($g['lv'] ?? 0));
                }
            }
            return $mx;
        }
        case 'pet': {
            $mx = 0;
            foreach (($blob['beast']['list'] ?? []) as $p) {
                if (is_array($p)) {
                    $mx = max($mx, (int)($p['kaiqiao'] ?? 0));
                }
            }
            return $mx;
        }
        case 'trade':
            return (int)($blob['trade']['count'] ?? 0);
        case 'pvp':
            try {
                $st = $pdo->prepare('SELECT COUNT(*) FROM pvp_log WHERE attacker_id = ?');
                $st->execute([$uid]);
                return (int)$st->fetchColumn();
            } catch (Throwable $e) {
                return 0;
            }
        case 'signin':
            try {
                $st = $pdo->prepare('SELECT streak FROM sign_ins WHERE user_id = ? LIMIT 1');
                $st->execute([$uid]);
                $r = $st->fetch();
                return $r ? (int)$r['streak'] : 0;
            } catch (Throwable $e) {
                return 0;
            }
        default:
            return 0;
    }
}

/** POST /api/achieve/:id/claim */
function achieve_claim(int $uid, string $id): array
{
    if (!isset(ACHIEVE_DEFS[$id])) {
        return ['ok' => false, 'err' => 'UNKNOWN_ACHIEVE', 'msg' => '成就不存在'];
    }
    $def = ACHIEVE_DEFS[$id];
    $pdo = db();

    // 幂等：已领直接拒
    $st = $pdo->prepare('SELECT 1 FROM achieve_claims WHERE user_id = ? AND ach_id = ? LIMIT 1');
    $st->execute([$uid, $id]);
    if ($st->fetch()) {
        return ['ok' => false, 'err' => 'ALREADY_CLAIMED', 'msg' => '该成就奖励已领取'];
    }

    // 读该用户服务端存档 blob（无档/损坏 → 请先同步；条件不足 → COND_NOT_MET）
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    $st->closeCursor(); // P7：释放读快照（achieve_progress 内部查询另行收敛，此处先保主干）
    $blob = $r ? json_decode((string)$r['blob'], true) : null;
    if (!is_array($blob)) {
        return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '请先同步一次存档再领取'];
    }
    $prog = achieve_progress($pdo, $uid, $blob, $def['type']);
    if ($prog < $def['need']) {
        return ['ok' => false, 'err' => 'COND_NOT_MET', 'msg' => '条件未达成（进度 ' . $prog . '/' . $def['need'] . '）'];
    }

    if (!function_exists('p4_reward_mail')) {
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
    db_begin_write();
    try {
        $mid = p4_reward_mail(
            $uid,
            '成就奖励：' . $def['name'],
            '成就「' . $def['name'] . '」达成，奖励已发往邮箱。',
            $def['reward']
        );
        if ($mid === null) {
            throw new RuntimeException('mail fail');
        }
        $st = $pdo->prepare('INSERT INTO achieve_claims (user_id, ach_id, claimed_at) VALUES (?, ?, ?)');
        $st->execute([$uid, $id, time()]);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        // 并发重复领取（唯一键冲突）→ 视为已领取；其余异常按服务端错误
        $st = $pdo->prepare('SELECT 1 FROM achieve_claims WHERE user_id = ? AND ach_id = ? LIMIT 1');
        $st->execute([$uid, $id]);
        if ($st->fetch()) {
            return ['ok' => false, 'err' => 'ALREADY_CLAIMED', 'msg' => '该成就奖励已领取'];
        }
        error_log('[fanren2] achieve_claim: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
    return ['ok' => true, 'id' => $id, 'reward' => $def['reward'], 'mail_id' => $mid];
}

/** GET /api/achieve/claimed → {claimed:[id...]} */
function achieve_claimed(int $uid): array
{
    $pdo = db();
    try {
        $st = $pdo->prepare('SELECT ach_id FROM achieve_claims WHERE user_id = ?');
        $st->execute([$uid]);
        $ids = [];
        foreach ($st->fetchAll() as $r) {
            $ids[] = (string)$r['ach_id'];
        }
        return ['ok' => true, 'claimed' => $ids];
    } catch (Throwable $e) {
        return ['ok' => true, 'claimed' => []];
    }
}
