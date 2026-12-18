<?php
/**
 * 凡人修真2 · 每日签到服务端（P4）
 * 路由（见 public/index.php）：
 *   POST /api/signin        签到（按服务端日期，每日一次）
 *   GET  /api/signin/status 签到状态
 * 奖励走个人邮件附件（p4_reward_mail），奖励条目全为服务端常量，全防伪造。
 */
declare(strict_types=1);

/** 7 天循环奖励：day = (streak-1)%7+1 → 附件条目 [{kind, amount}] */
const SIGNIN_REWARDS = [
    1 => [['kind' => 'stones', 'amount' => 500]],
    2 => [['kind' => 'fate',   'amount' => 5]],
    3 => [['kind' => 'pills',  'amount' => 1]],
    4 => [['kind' => 'tokens', 'amount' => 3]],
    5 => [['kind' => 'stones', 'amount' => 2000]],
    6 => [['kind' => 'fate',   'amount' => 10]],
    7 => [['kind' => 'pills',  'amount' => 2], ['kind' => 'tokens', 'amount' => 5]],
];

/**
 * 签到/成就共用：发个人奖励邮件（is_read=0，待领取）。
 * items 走 ops_attachments_validate 白名单校验；成功返回 mail id，失败 null。
 */
if (!function_exists('p4_reward_mail')) {
    function p4_reward_mail(int $uid, string $title, string $content, array $items): ?int
    {
        if (!function_exists('ops_attachments_validate')) {
            return null;
        }
        $va = ops_attachments_validate($items);
        if (!$va['ok']) {
            return null;
        }
        $pdo = db();
        $st = $pdo->prepare(
            'INSERT INTO mails (user_id, title, content, attachments, is_read, created_at) VALUES (?, ?, ?, ?, 0, ?)'
        );
        $st->execute([$uid, $title, $content, json_encode($va['items'], JSON_UNESCAPED_UNICODE), time()]);
        return (int)$pdo->lastInsertId();
    }
}

/** GET /api/signin/status → {signed_today, streak, next_day} */
function signin_status(int $uid): array
{
    $pdo = db();
    $today = date('Y-m-d');
    $st = $pdo->prepare('SELECT last_day, streak FROM sign_ins WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    $signed = (bool)($r && $r['last_day'] === $today);
    $streak = $r ? (int)$r['streak'] : 0;
    return [
        'ok'           => true,
        'signed_today' => $signed,
        'streak'       => $streak,
        // 下一签到的奖励 day（1..7）：已签 → 今日 day；未签 → 即将领取的 day
        'next_day'     => $signed ? (($streak - 1) % 7 + 1) : ($streak % 7 + 1),
    ];
}

/** POST /api/signin → {streak, day, reward, claimed:true} */
function signin_do(int $uid): array
{
    $pdo = db();
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    // MySQL 下行锁防并发重复签到；SQLite 不支持 FOR UPDATE，跳过（事务本身已够测试用）
    $lock = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') ? ' FOR UPDATE' : '';
    db_begin_write();
    try {
        $st = $pdo->prepare('SELECT last_day, streak FROM sign_ins WHERE user_id = ? LIMIT 1' . $lock);
        $st->execute([$uid]);
        $r = $st->fetch();
        if ($r && $r['last_day'] === $today) {
            db_rollback();
            return ['ok' => false, 'err' => 'SIGNED', 'msg' => '今日已签到'];
        }
        // last_day == 昨天 → streak+1；否则（新号/断签）streak=1
        $streak = 1;
        if ($r && $r['last_day'] === $yesterday) {
            $streak = (int)$r['streak'] + 1;
        }
        if ($r) {
            $st = $pdo->prepare('UPDATE sign_ins SET last_day = ?, streak = ? WHERE user_id = ?');
            $st->execute([$today, $streak, $uid]);
        } else {
            $st = $pdo->prepare('INSERT INTO sign_ins (user_id, last_day, streak) VALUES (?, ?, ?)');
            $st->execute([$uid, $today, $streak]);
        }

        $day = ($streak - 1) % 7 + 1;
        $reward = SIGNIN_REWARDS[$day];
        $mid = p4_reward_mail(
            $uid,
            '签到奖励',
            '连续签到 ' . $streak . ' 天（第 ' . $day . ' 天奖励），奖励已发往邮箱。',
            $reward
        );
        if ($mid === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'MAIL_FAIL', 'msg' => '奖励邮件发送失败'];
        }
        db_commit();
        return ['ok' => true, 'streak' => $streak, 'day' => $day, 'reward' => $reward, 'claimed' => true, 'mail_id' => $mid];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] signin_do: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
