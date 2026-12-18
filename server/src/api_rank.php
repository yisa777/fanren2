<?php
/**
 * 凡人修真2 · 排行榜（P3）
 * 三榜：power（战力）/ level（等级）/ realm（境界）。
 * 缓存表 rank_cache，全量重算 + 10 分钟懒刷新；只暴露 name/score，不暴露 uid。
 * 战力公式照抄客户端 power()：round(atk*3 + hp*0.35 + def*4)，面板走 ac_expected_stats()。
 */
declare(strict_types=1);

if (!function_exists('ac_expected_stats')) {
    require_once __DIR__ . '/anticheat.php';
}

const RANK_BOARDS = ['power', 'level', 'realm'];
const RANK_TTL    = 600; // 懒刷新有效期（秒）
const RANK_TOP_N  = 100; // 榜单只下发 Top100

/** board 非法直接抛错（路由层捕获后转 404 BAD_BOARD） */
function rank_assert_board(string $board): void
{
    if (!in_array($board, RANK_BOARDS, true)) {
        throw new InvalidArgumentException('榜单不存在: ' . $board);
    }
}

/** 战力：照抄客户端 power() */
function rank_power_of_blob(array $blob): int
{
    $s = ac_expected_stats($blob, 1.0);
    return (int)round($s['atk'] * 3 + $s['hp'] * 0.35 + $s['def'] * 4);
}

function rank_score_of_blob(string $board, array $blob): int
{
    if ($board === 'level') {
        return (int)($blob['player']['level'] ?? 1);
    }
    if ($board === 'realm') {
        return (int)($blob['player']['realm'] ?? 0);
    }
    return rank_power_of_blob($blob);
}

/**
 * 全量重算一榜：DELETE 后批量 INSERT（事务包裹，分块防变量数上限）。
 * 返回上榜人数。
 */
function rank_refresh(string $board): int
{
    rank_assert_board($board);
    $pdo = db();
    $now = time();

    $st = $pdo->query(
        'SELECT s.user_id, u.name, s.`blob` FROM saves s JOIN users u ON u.id = s.user_id'
    );
    $rows = $st->fetchAll();
    $st->closeCursor(); // P7：释放读快照，后续 db_begin_write 才不会撞 SQLITE_BUSY_SNAPSHOT
    unset($st);

    $ins = [];
    foreach ($rows as $r) {
        $blob = json_decode((string)($r['blob'] ?? ''), true);
        if (!is_array($blob)) {
            continue; // 坏档跳过，不上榜
        }
        $ins[] = [(int)$r['user_id'], (string)$r['name'], rank_score_of_blob($board, $blob)];
    }

    db_begin_write();
    try {
        $pdo->prepare('DELETE FROM rank_cache WHERE board = ?')->execute([$board]);
        // SQLite/MySQL 双兼容写法：多行 VALUES
        foreach (array_chunk($ins, 400) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?)'));
            $st = $pdo->prepare(
                "INSERT INTO rank_cache (board, user_id, name, score, updated_at) VALUES $ph"
            );
            $args = [];
            foreach ($chunk as $c) {
                $args[] = $board;
                $args[] = $c[0];
                $args[] = $c[1];
                $args[] = $c[2];
                $args[] = $now;
            }
            $st->execute($args);
        }
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    return count($ins);
}

/**
 * 读榜：无缓存或缓存早于 10 分钟则懒刷新。
 * 返回 ['board','updated_at','list'=>Top100 [['rank','name','score']],
 *        'my_rank'=>全量排名|null,'my_score'=>int|null]
 */
function rank_get(string $board, int $uid): array
{
    rank_assert_board($board);
    $pdo = db();
    $now = time();

    $st = $pdo->prepare('SELECT MAX(updated_at) FROM rank_cache WHERE board = ?');
    $st->execute([$board]);
    $max = $st->fetchColumn();
    if ($max === false || $max === null || (int)$max < $now - RANK_TTL) {
        // P7 加固：并发下多个请求同时触发懒刷新，MySQL 里会 duplicate-key/死锁导致 500。
        // 刷新本身是事务包裹的（无脏数据），这里兜底：抢输的请求直接读现有缓存，
        // 赢家提交的必然是全量最新数据。
        try {
            rank_refresh($board);
            $fresh = $now;
        } catch (Throwable $e) {
            error_log('[fanren2] rank_refresh race, fallback to cache: ' . $e->getMessage());
            $fresh = (int)$max;
        }
    } else {
        $fresh = (int)$max;
    }

    $st = $pdo->prepare(
        'SELECT user_id, name, score FROM rank_cache WHERE board = ? ORDER BY score DESC, user_id ASC'
    );
    $st->execute([$board]);
    $all = $st->fetchAll();

    $list = [];
    $myRank = null;
    $myScore = null;
    foreach ($all as $i => $r) {
        $rank = $i + 1;
        if ($rank <= RANK_TOP_N) {
            // 只暴露 name/score，不暴露 uid
            $list[] = ['rank' => $rank, 'name' => (string)$r['name'], 'score' => (int)$r['score']];
        }
        if ((int)$r['user_id'] === $uid) {
            $myRank = $rank;
            $myScore = (int)$r['score'];
        }
    }

    return [
        'board'      => $board,
        'updated_at' => $fresh,
        'list'       => $list,
        'my_rank'    => $myRank,
        'my_score'   => $myScore,
    ];
}
