<?php
/**
 * 注册 / 登录 / token 签发与校验
 * token 是 random_bytes 生成的 opaque 字符串（64 位 hex）；
 * 数据库只存 sha256(token) 的哈希，泄露数据库也反推不出 token；
 * 有效期 30 天。
 */
declare(strict_types=1);

const TOKEN_TTL = 30 * 86400; // 30 天

/** 字符数（不依赖 mbstring，兼容 CJK） */
function ulen(string $s): int
{
    $n = preg_match_all('/./us', $s);
    return $n === false ? strlen($s) : $n;
}

/**
 * P10/G11 限流：状态存 auth_attempts 表（DDL 见报告，IF NOT EXISTS）。
 * 规则：注册同一 IP 每小时 ≤5 个（只计成功注册）；登录同一账号连续失败 5 次
 * （900 秒窗口内）→ 锁定 15 分钟（锁期内即使密码正确也拒绝，成功后清零）；
 * 同一 IP 每分钟登录尝试 ≤20 次；登录失败记 ops_log（账号+IP+时间，不记密码）。
 * 表未建（DDL 未应用）时全部 fail-open，不挡正常登录注册。
 * IP 取法：CF-Connecting-IP > X-Forwarded-For 首项 > REMOTE_ADDR；index.php
 * 路由未改，IP 在 auth 内部自取，故签名只加可选 $ip 参数（向后兼容）。
 */
function auth_client_ip(): string
{
    $ip = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($ip === '') {
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') $ip = trim(explode(',', $xff)[0]);
    }
    if ($ip === '') $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    if ($ip === '' || strlen($ip) > 64) $ip = '127.0.0.1';
    return $ip;
}

function auth_attempts_count(string $kind, ?string $ip, string $name, int $windowSec): int
{
    try {
        $pdo = db();
        // $ip=null 时不限 IP（登录失败锁按账号计，不论来源 IP）
        if ($ip === null) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM auth_attempts WHERE kind = ? AND name = ? AND created_at > ?');
            $st->execute([$kind, $name, time() - $windowSec]);
        } else {
            $st = $pdo->prepare('SELECT COUNT(*) FROM auth_attempts WHERE kind = ? AND ip = ? AND name = ? AND created_at > ?');
            $st->execute([$kind, $ip, $name, time() - $windowSec]);
        }
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0; // 表未建时 fail-open
    }
}

function auth_attempts_record(string $kind, string $ip, string $name): void
{
    try {
        $pdo = db();
        $pdo->prepare('INSERT INTO auth_attempts (kind, ip, name, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$kind, $ip, $name, time()]);
        // 顺手清 1 小时前的旧行（不影响 900 秒失败窗口与 1 小时注册窗口的边界）
        $pdo->prepare('DELETE FROM auth_attempts WHERE created_at < ?')->execute([time() - 3600]);
    } catch (Throwable $e) {
        // 表未建时忽略
    }
}

function auth_login_fails_clear(string $name): void
{
    try {
        db()->prepare("DELETE FROM auth_attempts WHERE kind = 'login_fail' AND name = ?")->execute([$name]);
    } catch (Throwable $e) {
    }
}

/** 登录失败审计：只记账号+IP+时间，绝不记密码 */
function auth_log_fail(int $uid, string $action, string $name, string $ip): void
{
    try {
        if (function_exists('ac_log')) {
            ac_log($uid, $action, ['name' => $name, 'ip' => $ip]);
            return;
        }
        db()->prepare('INSERT INTO ops_log (user_id, action, detail, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$uid, $action, json_encode(['name' => $name, 'ip' => $ip], JSON_UNESCAPED_UNICODE), time()]);
    } catch (Throwable $e) {
    }
}

/** 注册：返回 ['ok'=>true,'uid','token'] 或 ['ok'=>false,'err','msg'] */
function auth_register(string $name, string $password, ?string $ip = null): array
{
    $name = trim($name);
    if ($name === '' || ulen($name) > 20) {
        return ['ok' => false, 'err' => 'BAD_NAME', 'msg' => '用户名不能为空且不超过20个字符'];
    }
    if (ulen($password) < 6) {
        return ['ok' => false, 'err' => 'WEAK_PASSWORD', 'msg' => '密码至少6位'];
    }
    $ip = $ip ?? auth_client_ip();
    // G11：同一 IP 每小时成功注册 ≤5 个
    if (auth_attempts_count('register', $ip, '', 3600) >= 5) {
        return ['ok' => false, 'err' => 'RATE_LIMIT', 'msg' => '同一 IP 一小时内注册已达上限（5 个），请稍后再试'];
    }
    $pdo = db();
    // 用户名唯一
    $st = $pdo->prepare('SELECT id FROM users WHERE name = ? LIMIT 1');
    $st->execute([$name]);
    if ($st->fetch()) {
        $st->closeCursor();
        return ['ok' => false, 'err' => 'NAME_TAKEN', 'msg' => '用户名已被占用'];
    }
    $st->closeCursor(); // P7：释放读快照
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $now  = time();
    $st = $pdo->prepare('INSERT INTO users (name, pass_hash, created_at, updated_at) VALUES (?, ?, ?, ?)');
    $st->execute([$name, $hash, $now, $now]);
    $uid = (int)$pdo->lastInsertId();
    auth_attempts_record('register', $ip, '');
    $token = auth_issue_token($uid);
    return ['ok' => true, 'uid' => $uid, 'token' => $token];
}

/** 登录：返回同注册 */
function auth_login(string $name, string $password, ?string $ip = null): array
{
    $name = trim($name);
    $ip = $ip ?? auth_client_ip();
    // G11：同一 IP 每分钟登录尝试 ≤20 次（尝试含成功与失败，先计后验）
    if (auth_attempts_count('login_try', $ip, '', 60) >= 20) {
        return ['ok' => false, 'err' => 'RATE_LIMIT', 'msg' => '该 IP 登录尝试过于频繁，请稍后再试'];
    }
    auth_attempts_record('login_try', $ip, '');
    // G11：同一账号 900 秒内连续失败 ≥5 次 → 锁定 15 分钟，锁期内即使密码正确也拒绝
    if (auth_attempts_count('login_fail', null, $name, 900) >= 5) {
        auth_log_fail(0, 'AUTH_LOGIN_LOCKED', $name, $ip);
        return ['ok' => false, 'err' => 'ACCOUNT_LOCKED', 'msg' => '账号因连续登录失败已锁定，请 15 分钟后再试'];
    }
    $pdo = db();
    try {
        $st = $pdo->prepare('SELECT id, pass_hash, banned FROM users WHERE name = ? LIMIT 1');
        $st->execute([$name]);
        $row = $st->fetch();
    } catch (Throwable $e) {
        // 兼容尚未加 banned 字段的老库
        $st = $pdo->prepare('SELECT id, pass_hash FROM users WHERE name = ? LIMIT 1');
        $st->execute([$name]);
        $row = $st->fetch();
        if ($row) {
            $row['banned'] = 0;
        }
    }
    $st->closeCursor(); // P7：释放读快照，并发写事务不再撞 SQLITE_BUSY_SNAPSHOT
    if (!$row || !password_verify($password, (string)$row['pass_hash'])) {
        auth_attempts_record('login_fail', $ip, $name);
        auth_log_fail($row ? (int)$row['id'] : 0, 'AUTH_LOGIN_FAIL', $name, $ip);
        return ['ok' => false, 'err' => 'BAD_CREDENTIALS', 'msg' => '用户名或密码错误'];
    }
    if ((int)($row['banned'] ?? 0) === 1) {
        return ['ok' => false, 'err' => 'BANNED', 'msg' => '账号已被封禁'];
    }
    // 成功后清零失败计数
    auth_login_fails_clear($name);
    // 顺手清理该用户已过期的 token（P7：与签发新 token 同一事务，原子顶号互踢）
    db_begin_write();
    try {
        $pdo->prepare('DELETE FROM tokens WHERE user_id = ? AND expires_at < ?')
            ->execute([(int)$row['id'], time()]);
        $token = auth_issue_token((int)$row['id']);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    return ['ok' => true, 'uid' => (int)$row['id'], 'token' => $token];
}

/** 签发 token：返回明文 token（只在此刻返回一次），库里存哈希。
 * 顶号互踢：签发前作废该用户所有旧 token（新登录挤掉旧登录）。 */
function auth_issue_token(int $uid): string
{
    $token = bin2hex(random_bytes(32)); // 64 位 hex
    $pdo = db();
    // P7 并发加固：DELETE+INSERT 必须原子，否则两次并发登录会留下两个有效 token，顶号互踢失效
    db_begin_write();
    try {
        $pdo->prepare('DELETE FROM tokens WHERE user_id = ?')->execute([$uid]);
        $st = $pdo->prepare('INSERT INTO tokens (user_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, ?)');
        $st->execute([$uid, hash('sha256', $token), time() + TOKEN_TTL, time()]);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    return $token;
}

/** 校验 Bearer token：有效返回 ['id'=>uid,'name'=>..., 'banned'=>0/1]，无效返回 null */
function auth_verify(string $token): ?array
{
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
        return null;
    }
    $pdo = db();
    try {
        $st = $pdo->prepare(
            'SELECT u.id, u.name, u.banned FROM tokens t JOIN users u ON u.id = t.user_id ' .
            'WHERE t.token_hash = ? AND t.expires_at > ? LIMIT 1'
        );
        $st->execute([hash('sha256', $token), time()]);
        $row = $st->fetch();
    } catch (Throwable $e) {
        // 兼容尚未加 banned 字段的老库
        $st = $pdo->prepare(
            'SELECT u.id, u.name FROM tokens t JOIN users u ON u.id = t.user_id ' .
            'WHERE t.token_hash = ? AND t.expires_at > ? LIMIT 1'
        );
        $st->execute([hash('sha256', $token), time()]);
        $row = $st->fetch();
        if ($row) {
            $row['banned'] = 0;
        }
    }
    return $row ?: null;
}
