<?php
/**
 * 凡人修真2 · 管理后台公共函数（鉴权 / 审计 / 输出 / CSRF）
 */
declare(strict_types=1);

/** HTML 转义（防 XSS），所有输出统一走这里 */
function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 字符数（不依赖 mbstring） */
function aulen(string $s): int
{
    $n = preg_match_all('/./us', $s);
    return $n === false ? strlen($s) : $n;
}

/** 当前登录管理员，无则 null */
function admin_current(): ?array
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT id, username, role FROM admins WHERE id = ? LIMIT 1');
        $st->execute([(int)$_SESSION['admin_id']]);
        $row = $st->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** 页面鉴权：未登录跳登录页 */
function admin_require(): array
{
    $a = admin_current();
    if (!$a) {
        header('Location: login.php');
        exit;
    }
    return $a;
}

/** 记后台操作审计 */
function admin_log(string $action, string $detail = ''): void
{
    try {
        $pdo = db();
        $st = $pdo->prepare('INSERT INTO admin_log (admin_id, action, detail, created_at) VALUES (?, ?, ?, ?)');
        $st->execute([(int)($_SESSION['admin_id'] ?? 0), $action, $detail, time()]);
    } catch (Throwable $e) {
        // 审计失败不影响主流程
    }
}

/** CSRF token（每 session 一个） */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

/** 校验 POST 的 CSRF */
function csrf_check(): void
{
    $t = (string)($_POST['csrf'] ?? '');
    if ($t === '' || !hash_equals((string)($_SESSION['csrf'] ?? ''), $t)) {
        http_response_code(403);
        exit('CSRF 校验失败，请刷新重试');
    }
}

/** PDO 驱动名（sqlite / mysql） */
function db_driver(): string
{
    return (string)db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}

/** 页面头（含导航），手机可看 */
function admin_head(string $title): void
{
    $a = admin_current();
    $nav = [
        'index.php'     => '总览',
        'players.php'   => '玩家',
        'opslog.php'    => '风控日志',
        'announces.php' => '公告',
        'mails.php'     => '邮件',
        'events.php'    => '活动',
        'season.php'    => '赛季',
        'chat.php'      => '聊天',
    ];
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . h($title) . ' · 凡人修真2管理后台</title>'
        . '<style>body{font-family:-apple-system,system-ui,sans-serif;margin:0;background:#0d1f16;color:#e8f5e9;font-size:14px}'
        . 'a{color:#ffd54f}.top{background:#123524;padding:10px 12px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;position:sticky;top:0}'
        . '.top b{color:#ffd54f;margin-right:8px}.top a{text-decoration:none;padding:4px 8px;border:1px solid #2e7d32;border-radius:6px;color:#a5d6a7}'
        . '.top a.on{background:#2e7d32;color:#fff}.wrap{padding:12px;max-width:960px;margin:0 auto}'
        . '.card{background:#143826;border:1px solid #2e7d32;border-radius:8px;padding:12px;margin:10px 0}'
        . 'table{width:100%;border-collapse:collapse;font-size:13px}th,td{border-bottom:1px solid #2e7d32;padding:6px 4px;text-align:left;word-break:break-all}'
        . 'th{color:#ffd54f}.tbl{overflow-x:auto}input,select,textarea{font-size:14px;padding:6px;border-radius:6px;border:1px solid #2e7d32;background:#0d1f16;color:#e8f5e9;width:100%;box-sizing:border-box;margin:4px 0}'
        . 'textarea{min-height:80px}button,.btn{background:#2e7d32;color:#fff;border:none;border-radius:6px;padding:8px 14px;font-size:14px;cursor:pointer;margin:4px 4px 4px 0}'
        . 'button.danger{background:#b71c1c}.ok{color:#69f0ae}.bad{color:#ff8a80}.mut{color:#9e9e9e}.row{display:flex;gap:8px;flex-wrap:wrap}.row>*{flex:1;min-width:120px}'
        . 'label{color:#a5d6a7;font-size:12px}</style></head><body><div class="top"><b>凡人修真2·后台</b>';
    foreach ($nav as $f => $t) {
        $cls = (basename($_SERVER['SCRIPT_NAME'] ?? '') === $f) ? ' class="on"' : '';
        echo '<a href="' . $f . '"' . $cls . '>' . h($t) . '</a>';
    }
    if ($a) {
        echo '<span class="mut">' . h($a['username']) . '</span><a href="logout.php">退出</a>';
    }
    echo '</div><div class="wrap">';
}

function admin_foot(): void
{
    echo '</div></body></html>';
}

/** datetime-local 输入值 */
function dt_val(int $ts): string
{
    return $ts > 0 ? date('Y-m-d\TH:i', $ts) : '';
}

/** 解析 datetime-local */
function dt_parse(string $v): int
{
    $v = trim($v);
    if ($v === '') {
        return 0;
    }
    $t = strtotime(str_replace('T', ' ', $v));
    return $t === false ? 0 : $t;
}

function fmt_time(int $ts): string
{
    return $ts > 0 ? date('Y-m-d H:i', $ts) : '-';
}
