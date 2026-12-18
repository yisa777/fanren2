<?php
/**
 * 凡人修真2 · 聊天系统服务端（P4）
 * API：POST /api/chat/{world|faction|guild} 发送 · GET /api/chat/{world|faction|guild}?after_id=N 拉取
 * 全部需鉴权；user_id 强制取自 token，不接受客户端传入。
 * 内容≤200字；5 秒频率限制；禁言走 users.muted_until。
 * 敏感词命中→替换为 *** 后入库（不拒绝）；输出转义由客户端 escHtml 负责。
 */
declare(strict_types=1);

const CHAT_CHANNELS = ['world', 'faction', 'guild'];
const CHAT_MAX_LEN = 200;
const CHAT_RATE_SEC = 5;
const CHAT_LIST_LIMIT = 50;

/** 聊天流程内部异常：携带 err 码，外层转统一错误格式 */
class ChatFlowEx extends Exception
{
    public string $cErr;
    public function __construct(string $err, string $msg)
    {
        $this->cErr = $err;
        parent::__construct($msg);
    }
}
function chat_fail(string $err, string $msg): void
{
    throw new ChatFlowEx($err, $msg);
}

/** UTF-8 字符数（无需 mbstring：preg /u 按字符匹配） */
function chat_ulen(string $s): int
{
    return preg_match_all('/./us', $s) ?: 0;
}

/** 默认敏感词表（20 个）；可在后台改，存 sys_config.chat_badwords */
function chat_default_badwords(): array
{
    return ['傻逼', '脑残', '白痴', '蠢货', '废物', '垃圾', '混蛋', '王八', '贱人', '狗娘养', '草泥马', '他妈的', '去死', '找死', '杀你全家', '外挂', '代练', '骗子', '黄赌毒', '嫖娼'];
}

/** 当前敏感词表：sys_config.chat_badwords（JSON 数组），缺失则用默认 */
function chat_badwords(): array
{
    try {
        $st = db()->prepare('SELECT v FROM sys_config WHERE k = ? LIMIT 1');
        $st->execute(['chat_badwords']);
        $row = $st->fetch();
        if ($row) {
            $d = json_decode((string)$row['v'], true);
            if (is_array($d) && $d) {
                return array_values(array_filter(array_map('strval', $d), fn($w) => $w !== ''));
            }
        }
    } catch (Throwable $e) {
    }
    return chat_default_badwords();
}

/** 写回敏感词表（管理后台用；sys_config 表缺失时静默失败） */
function chat_badwords_save(array $words): void
{
    $words = array_values(array_unique(array_filter(
        array_map('trim', array_map('strval', $words)),
        fn($w) => $w !== '' && chat_ulen($w) <= 20
    )));
    $v = json_encode($words, JSON_UNESCAPED_UNICODE);
    $pdo = db();
    $drv = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($drv === 'sqlite') {
        $pdo->prepare('INSERT OR REPLACE INTO sys_config (k, v, updated_at) VALUES (?,?,?)')
            ->execute(['chat_badwords', $v, time()]);
    } else {
        $pdo->prepare('INSERT INTO sys_config (k, v, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE v=VALUES(v), updated_at=VALUES(updated_at)')
            ->execute(['chat_badwords', $v, time()]);
    }
}

/** 敏感词替换为 ***（str_replace 字节安全，可处理 UTF-8） */
function chat_filter(string $content): string
{
    $words = chat_badwords();
    if (!$words) {
        return $content;
    }
    return str_replace($words, '***', $content);
}

/** 取用户显示名 */
function chat_user_name($pdo, int $uid): string
{
    $st = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    return $r ? (string)$r['name'] : '无名氏';
}

/** 禁言检查：users.muted_until > now → 返回剩余秒数；列缺失视为未禁言 */
function chat_muted_left($pdo, int $uid): int
{
    try {
        $st = $pdo->prepare('SELECT muted_until FROM users WHERE id = ? LIMIT 1');
        $st->execute([$uid]);
        $r = $st->fetch();
        $until = (int)($r['muted_until'] ?? 0);
        $left = $until - time();
        return $left > 0 ? $left : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

function chat_mute_txt(int $left): string
{
    if ($left < 60) {
        return $left . ' 秒';
    }
    if ($left < 3600) {
        return (string)((int)ceil($left / 60)) . ' 分钟';
    }
    return (string)((int)ceil($left / 3600)) . ' 小时';
}

/** 频道准入：world 直接过；faction 需存档 blob.faction 非空；guild 需 guild_members 有行 */
function chat_channel_check($pdo, int $uid, string $channel): void
{
    if ($channel === 'world') {
        return;
    }
    if ($channel === 'faction') {
        $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
        $st->execute([$uid]);
        $r = $st->fetch();
        $faction = '';
        if ($r) {
            $b = json_decode((string)$r['blob'], true);
            if (is_array($b)) {
                $faction = trim((string)($b['faction'] ?? ''));
            }
        }
        if ($faction === '') {
            chat_fail('NO_FACTION', '你尚未加入阵营，无法在阵营频道发言');
        }
        return;
    }
    // guild：宗门表由 P4 worker-2 负责建；表缺失/无成员行时视为无宗门
    try {
        $st = $pdo->prepare('SELECT 1 FROM guild_members WHERE user_id = ? LIMIT 1');
        $st->execute([$uid]);
        if (!$st->fetch()) {
            chat_fail('NO_GUILD', '你尚未加入宗门，无法在宗门频道发言');
        }
    } catch (Throwable $e) {
        chat_fail('NO_GUILD', '你尚未加入宗门，无法在宗门频道发言');
    }
}

/**
 * 发送 POST /api/chat/:channel {content}
 * user_id 强制取自服务端 token，不接受客户端传入。
 */
function chat_send(int $uid, string $channel, $content): array
{
    try {
        if (!in_array($channel, CHAT_CHANNELS, true)) {
            chat_fail('CHANNEL_INVALID', '未知频道');
        }
        $content = trim((string)$content);
        if ($content === '') {
            chat_fail('EMPTY', '消息内容不能为空');
        }
        if (chat_ulen($content) > CHAT_MAX_LEN) {
            chat_fail('TOO_LONG', '消息不能超过 ' . CHAT_MAX_LEN . ' 字');
        }
        $pdo = db();
        $left = chat_muted_left($pdo, $uid);
        if ($left > 0) {
            chat_fail('MUTED', '你已被禁言，' . chat_mute_txt($left) . '后解禁');
        }
        // 频率限制：该用户 5 秒内发过
        $st = $pdo->prepare('SELECT created_at FROM chat_msgs WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$uid]);
        $last = $st->fetch();
        if ($last && (time() - (int)$last['created_at']) < CHAT_RATE_SEC) {
            chat_fail('RATE_LIMIT', '发言太快了，休息 ' . CHAT_RATE_SEC . ' 秒再试');
        }
        chat_channel_check($pdo, $uid, $channel);
        $safe = chat_filter($content);
        $st = $pdo->prepare(
            'INSERT INTO chat_msgs (channel, user_id, name, content, created_at) VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([$channel, $uid, chat_user_name($pdo, $uid), $safe, time()]);
        return ['ok' => true, 'id' => (int)$pdo->lastInsertId()];
    } catch (ChatFlowEx $e) {
        return ['ok' => false, 'err' => $e->cErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] chat_send: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 拉取 GET /api/chat/:channel?after_id=N
 * 返回该频道 after_id 之后最近 50 条（按 id 升序）。
 */
function chat_list(int $uid, string $channel, $afterId): array
{
    try {
        if (!in_array($channel, CHAT_CHANNELS, true)) {
            chat_fail('CHANNEL_INVALID', '未知频道');
        }
        $afterId = max(0, (int)$afterId);
        $pdo = db();
        chat_channel_check($pdo, $uid, $channel);
        $st = $pdo->prepare(
            'SELECT id, user_id, name, content, created_at FROM chat_msgs ' .
            'WHERE channel = ? AND id > ? ORDER BY id DESC LIMIT ' . CHAT_LIST_LIMIT
        );
        $st->execute([$channel, $afterId]);
        $rows = array_reverse($st->fetchAll());
        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'id'         => (int)$r['id'],
                'user_id'    => (int)$r['user_id'],
                'name'       => (string)$r['name'],
                'content'    => (string)$r['content'],
                'created_at' => (int)$r['created_at'],
            ];
        }
        return ['ok' => true, 'list' => $list];
    } catch (ChatFlowEx $e) {
        return ['ok' => false, 'err' => $e->cErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] chat_list: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
