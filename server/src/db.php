<?php
/**
 * 数据库连接（PDO，全部用预处理防注入）
 * 生产（MySQL）：用环境变量配置，不写死密码
 *   GAME_DB_DSN  例：mysql:host=127.0.0.1;port=3306;dbname=fanren2;charset=utf8mb4
 *   GAME_DB_USER 例：fanren2
 *   GAME_DB_PASS 例：******
 * 本地测试（无 MySQL 时的 fallback 改法，不用改代码）：
 *   export GAME_DB_DSN="sqlite:/path/to/your/file"
 *   此时 GAME_DB_USER / GAME_DB_PASS 可留空；表结构见 schema.sql（MySQL 版，
 *   SQLite 测试时把 AUTO_INCREMENT 改为 AUTOINCREMENT、MEDIUMTEXT 改为 TEXT 即可）。
 */
declare(strict_types=1);

/** 返回全局唯一的 PDO 实例 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn  = getenv('GAME_DB_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=fanren2;charset=utf8mb4';
    $user = getenv('GAME_DB_USER') ?: 'fanren2';
    $pass = getenv('GAME_DB_PASS') ?: '';
    $pdo  = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    // P7 加固：SQLite 本地/测试环境下突发写并发会直接 SQLITE_BUSY 抛 500，
    // 给 5 秒忙等待而不是立即失败；MySQL 生产环境不受影响。
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec('PRAGMA busy_timeout=5000');
    }
    return $pdo;
}

/**
 * P7 并发加固：开启一个"一定会写"的事务。
 * SQLite 默认是 DEFERRED 事务："先 SELECT 后写"的并发下，升级写锁时会直接抛
 * SQLITE_BUSY_SNAPSHOT（busy_timeout 也覆盖不到），导致突发 500。
 * 用 BEGIN IMMEDIATE 让写事务一开始就拿 RESERVED 锁，写者之间排队而不是互掷炸弹。
 * MySQL/InnoDB 没有这个问题，走原生 beginTransaction，行为与原来一致。
 * 注意：必须用配套的 db_commit()/db_rollback() 收尾（PDO 跟踪不到 exec 发的 BEGIN）。
 */
function db_begin_write(): void
{
    // 嵌套计数：已在写事务里时只计数，不重复 BEGIN（PDO/MySQL 均不支持真嵌套）
    if (!empty($GLOBALS['__db_wdepth'])) { $GLOBALS['__db_wdepth']++; return; }
    $pdo = db();
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec('BEGIN IMMEDIATE');
    } else {
        $pdo->beginTransaction();
    }
    $GLOBALS['__db_wdepth'] = 1;
}

/**
 * P10 并发原子化总纲：
 *  ① 同用户竞态用 saves 行锁串行化（db_lock_save）：MySQL 分支拼 FOR UPDATE，
 *     SQLite 靠 db_begin_write() 的 BEGIN IMMEDIATE 等价（写事务一开始即持 RESERVED 锁）。
 *  ② 单行计数/认领用条件原子 UPDATE + rowCount 定成败，绝不用
 *     INSERT ... ON DUPLICATE KEY UPDATE / ON CONFLICT 的 affected-rows 判定上限
 *     （双库语义不同：MySQL 插入=1/更新=2，SQLite 恒为 1）。
 *  ③ 跨用户共享行（如 wboss_events）只做语句级相对增量 UPDATE，绝不把事件行锁
 *     持有到整个事务；多行加锁顺序固定 saves → 业务行。
 *  ④ 死锁（MySQL 1213/1205）最多重试 2 次：各入口以 _once 内核 + 外层 wrapper
 *     循环实现，内核遇死锁返回 DB_DEADLOCK 哨兵（不外泄），wrapper 耗尽后转 SERVER_ERROR。
 */

/** 当前驱动是否 MySQL（决定 FOR UPDATE 后缀） */
function db_is_mysql($pdo = null): bool
{
    if ($pdo === null) $pdo = db();
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite';
}

/** 行锁后缀：MySQL 用 FOR UPDATE，SQLite 用空（BEGIN IMMEDIATE 已等价） */
function db_for_update($pdo = null): string
{
    return db_is_mysql($pdo) ? ' FOR UPDATE' : '';
}

/** 是否死锁/锁等待超时（MySQL 1213 死锁、1205 锁等待超时） */
function db_is_deadlock(Throwable $e): bool
{
    $code = (string)$e->getCode();
    if ($code === '1213' || $code === '1205') return true;
    $msg = $e->getMessage();
    return stripos($msg, 'Deadlock') !== false || stripos($msg, 'Lock wait timeout') !== false;
}

/** 是否唯一键冲突（MySQL 1062/23000、SQLite UNIQUE constraint） */
function db_is_unique_violation(Throwable $e): bool
{
    $code = (string)$e->getCode();
    if ($code === '23000' || $code === '1062' || $code === '19') return true;
    return stripos($e->getMessage(), 'UNIQUE constraint') !== false
        || stripos($e->getMessage(), 'Duplicate entry') !== false;
}

/**
 * 锁某用户存档行并返回解码后的 blob（无行或 blob 非法返回 null，与各模块
 * 原 get_blob 同语义）。调用方须已在 db_begin_write() 内；MySQL 下 SELECT ...
 * FOR UPDATE 把同用户并发串行化，SQLite 下写事务本身已串行化。
 */
function db_lock_save($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1' . db_for_update($pdo));
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}

/** db_begin_write() 的配套提交 */
function db_commit(): void
{
    if (empty($GLOBALS['__db_wdepth'])) return;
    if (--$GLOBALS['__db_wdepth'] > 0) return; // 还有外层事务，只减计数
    $pdo = db();
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec('COMMIT');
    } else {
        $pdo->commit();
    }
}

/** db_begin_write() 的配套回滚（SQLite 下无事务时是空操作，不抛错） */
function db_rollback(): void
{
    if (empty($GLOBALS['__db_wdepth'])) return;
    $GLOBALS['__db_wdepth'] = 0; // 内层回滚直接 abort 整个事务
    $pdo = db();
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable $e) { /* 无事务时忽略 */ }
    } else {
        $pdo->rollBack();
    }
}
