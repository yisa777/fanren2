<?php
/** 管理后台总览 Dashboard */
declare(strict_types=1);
require __DIR__ . '/config.php';
admin_require();

$pdo = db();
$now = time();
$today = strtotime(date('Y-m-d', $now));
$weekAgo = $now - 7 * 86400;
$hbWindow = $now - 300;

$totalUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$newToday = 0;
try {
    $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE created_at >= ?');
    $st->execute([$today]);
    $newToday = (int)$st->fetchColumn();
} catch (Throwable $e) {
}
$online = 0;
try {
    $st = $pdo->prepare('SELECT COUNT(DISTINCT user_id) FROM ac_hb WHERE hb_at >= ?');
    $st->execute([$hbWindow]);
    $online = (int)$st->fetchColumn();
} catch (Throwable $e) {
}

// 近 7 天活跃玩家货币均值与 Top10（抽样近似，不做全表 SUM）
$drv = db_driver();
if ($drv === 'sqlite') {
    $jStones = "COALESCE(CAST(json_extract(s.`blob`,'$.stones') AS INTEGER),0)";
    $jFate   = "COALESCE(CAST(json_extract(s.`blob`,'$.fate') AS INTEGER),0)";
} else {
    $jStones = "COALESCE(CAST(JSON_EXTRACT(s.`blob`,'$.stones') AS UNSIGNED),0)";
    $jFate   = "COALESCE(CAST(JSON_EXTRACT(s.`blob`,'$.fate') AS UNSIGNED),0)";
}
$activeCount = 0;
$avgStones = 0;
$avgFate = 0;
$top10 = [];
try {
    $st = $pdo->prepare("SELECT COUNT(*) AS c, AVG(x.st) AS a_st, AVG(x.fa) AS a_fa FROM (SELECT $jStones AS st, $jFate AS fa FROM saves s WHERE s.updated_at >= ?) x");
    $st->execute([$weekAgo]);
    $r = $st->fetch();
    $activeCount = (int)($r['c'] ?? 0);
    $avgStones = round((float)($r['a_st'] ?? 0));
    $avgFate = round((float)($r['a_fa'] ?? 0), 1);

    $st = $pdo->prepare("SELECT u.id, u.name, $jStones AS st FROM saves s JOIN users u ON u.id = s.user_id WHERE s.updated_at >= ? ORDER BY st DESC LIMIT 10");
    $st->execute([$weekAgo]);
    $top10 = $st->fetchAll();
} catch (Throwable $e) {
}

// 最近后台操作
$recentLogs = [];
try {
    $recentLogs = $pdo->query(
        'SELECT l.id, l.action, l.detail, l.created_at, a.username FROM admin_log l ' .
        'LEFT JOIN admins a ON a.id = l.admin_id ORDER BY l.id DESC LIMIT 20'
    )->fetchAll();
} catch (Throwable $e) {
}

admin_head('总览');
echo '<div class="card"><h3>全服概况</h3><div class="row">'
    . '<div><div class="mut">注册总数</div><b>' . $totalUsers . '</b></div>'
    . '<div><div class="mut">今日新增</div><b>' . $newToday . '</b></div>'
    . '<div><div class="mut">心跳在线（5分钟）</div><b class="ok">' . $online . '</b></div>'
    . '<div><div class="mut">近7天活跃玩家</div><b>' . $activeCount . '</b></div>'
    . '</div></div>';

echo '<div class="card"><h3>近7天活跃玩家货币（抽样近似）</h3><div class="row">'
    . '<div><div class="mut">灵石均值</div><b>' . number_format($avgStones) . '</b></div>'
    . '<div><div class="mut">气运均值</div><b>' . $avgFate . '</b></div>'
    . '</div>';
if ($top10) {
    echo '<div class="tbl"><table><tr><th>排名</th><th>玩家</th><th>ID</th><th>灵石</th></tr>';
    $i = 1;
    foreach ($top10 as $t) {
        echo '<tr><td>' . $i++ . '</td><td>' . h($t['name']) . '</td><td>' . (int)$t['id'] . '</td><td>' . number_format((int)$t['st']) . '</td></tr>';
    }
    echo '</table></div>';
} else {
    echo '<p class="mut">暂无活跃玩家数据</p>';
}
echo '</div>';

echo '<div class="card"><h3>最近后台操作</h3>';
if ($recentLogs) {
    echo '<div class="tbl"><table><tr><th>时间</th><th>管理员</th><th>操作</th><th>详情</th></tr>';
    foreach ($recentLogs as $l) {
        echo '<tr><td>' . fmt_time((int)$l['created_at']) . '</td><td>' . h($l['username'] ?? '-') . '</td>'
            . '<td>' . h($l['action']) . '</td><td>' . h($l['detail'] ?? '') . '</td></tr>';
    }
    echo '</table></div>';
} else {
    echo '<p class="mut">暂无记录</p>';
}
echo '</div>';
admin_foot();
