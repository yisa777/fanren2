#!/usr/bin/env php
<?php
/**
 * 创建管理后台账号（命令行交互式）
 * 用法：php server/admin/seed_admin.php
 *   按提示输入用户名/密码（bcrypt 存储）；也支持非交互：FR2_ADMIN_USER / FR2_ADMIN_PASS 环境变量
 * 依赖：已导入 schema.sql（admins 表），数据库连接走 GAME_DB_DSN 等环境变量（见 src/db.php）
 */
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("仅允许命令行运行\n");
}

require __DIR__ . '/../src/db.php';

function prompt(string $text): string
{
    fwrite(STDERR, $text);
    $line = fgets(STDIN);
    return $line === false ? '' : trim($line);
}

function prompt_password(string $text): string
{
    $env = getenv('FR2_ADMIN_PASS');
    if ($env !== false && $env !== '') {
        return $env;
    }
    fwrite(STDERR, $text);
    // tty 下隐藏输入
    $hidden = false;
    if (function_exists('posix_isatty') && @posix_isatty(STDIN)) {
        @system('stty -echo 2>/dev/null');
        $hidden = true;
    }
    $line = fgets(STDIN);
    if ($hidden) {
        @system('stty echo 2>/dev/null');
        fwrite(STDERR, "\n");
    }
    return $line === false ? '' : trim($line);
}

$username = getenv('FR2_ADMIN_USER') ?: '';
if ($username === '') {
    $username = prompt("管理员用户名（≤32字符）: ");
}
$password = prompt_password("密码（≥6位）: ");
$password2 = getenv('FR2_ADMIN_PASS') ? $password : prompt_password("再输一次密码: ");

if ($username === '' || strlen($username) > 32) {
    fwrite(STDERR, "用户名非法\n");
    exit(1);
}
if (strlen($password) < 6) {
    fwrite(STDERR, "密码至少 6 位\n");
    exit(1);
}
if ($password !== $password2) {
    fwrite(STDERR, "两次密码不一致\n");
    exit(1);
}

try {
    $pdo = db();
} catch (Throwable $e) {
    fwrite(STDERR, '数据库连接失败：' . $e->getMessage() . "\n");
    exit(1);
}

try {
    $st = $pdo->prepare('SELECT id FROM admins WHERE username = ? LIMIT 1');
    $st->execute([$username]);
    if ($st->fetch()) {
        fwrite(STDERR, "账号已存在：$username\n");
        exit(1);
    }
    $cnt = (int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn();
    $role = ($cnt === 0) ? 'super' : 'admin';
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $st = $pdo->prepare('INSERT INTO admins (username, pass_hash, role, created_at) VALUES (?,?,?,?)');
    $st->execute([$username, $hash, $role, time()]);
    fwrite(STDERR, "创建成功：{$username}（角色 {$role}）\n");
} catch (Throwable $e) {
    fwrite(STDERR, '创建失败：' . $e->getMessage() . "（是否已导入 schema.sql？）\n");
    exit(1);
}
