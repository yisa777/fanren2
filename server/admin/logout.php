<?php
/** 管理后台退出 */
declare(strict_types=1);
require __DIR__ . '/config.php';

admin_log('logout', '管理员退出');
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();
header('Location: login.php');
exit;
