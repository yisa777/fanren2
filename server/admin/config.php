<?php
/**
 * 凡人修真2 · 管理后台公共引导
 * - 独立 PHP session（cookie 名 FR2ADMIN，Path=/admin/），与游戏 Bearer token 体系隔离
 * - 后台不挂 /api/* 路由下，独立目录部署
 */
declare(strict_types=1);

require __DIR__ . '/../src/db.php';

session_name('FR2ADMIN');
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/admin/',
    'domain'   => '',
    'secure'   => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require __DIR__ . '/lib.php';
