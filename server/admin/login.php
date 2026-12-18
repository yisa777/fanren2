<?php
/** 管理后台登录 */
declare(strict_types=1);
require __DIR__ . '/config.php';

if (admin_current()) {
    header('Location: index.php');
    exit;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT id, pass_hash FROM admins WHERE username = ? LIMIT 1');
        $st->execute([$username]);
        $row = $st->fetch();
        if ($row && password_verify($password, (string)$row['pass_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int)$row['id'];
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            admin_log('login', '管理员登录：' . $username);
            header('Location: index.php');
            exit;
        }
        $err = '账号或密码错误';
    } catch (Throwable $e) {
        $err = '数据库异常（是否已导入 schema.sql？）';
    }
    // 登录失败也记一条（防暴力破解审计）
    admin_log('login_fail', '登录失败：' . $username);
}

admin_head('登录');
echo '<div class="card" style="max-width:380px;margin:40px auto"><h3>管理后台登录</h3>';
if ($err !== '') {
    echo '<p class="bad">' . h($err) . '</p>';
}
echo '<form method="post" action="login.php">'
    . '<label>账号</label><input name="username" required maxlength="32" autocomplete="username">'
    . '<label>密码</label><input type="password" name="password" required autocomplete="current-password">'
    . '<button type="submit">登录</button></form></div>';
admin_foot();
