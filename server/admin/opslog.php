<?php
/** 风控日志浏览（按 action / 时间 / 玩家过滤） */
declare(strict_types=1);
require __DIR__ . '/config.php';
admin_require();
$pdo = db();

$action = trim((string)($_GET['action'] ?? ''));
$uid = isset($_GET['uid']) && ctype_digit((string)$_GET['uid']) ? (int)$_GET['uid'] : 0;
$from = dt_parse((string)($_GET['from'] ?? ''));
$to = dt_parse((string)($_GET['to'] ?? ''));

// action 下拉选项
$actions = [];
try {
    $actions = $pdo->query('SELECT DISTINCT action FROM ops_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
}

$where = [];
$args = [];
if ($action !== '') {
    $where[] = 'o.action = ?';
    $args[] = $action;
}
if ($uid > 0) {
    $where[] = 'o.user_id = ?';
    $args[] = $uid;
}
if ($from > 0) {
    $where[] = 'o.created_at >= ?';
    $args[] = $from;
}
if ($to > 0) {
    $where[] = 'o.created_at <= ?';
    $args[] = $to;
}
$sql = 'SELECT o.id, o.user_id, o.action, o.detail, o.created_at, u.name FROM ops_log o ' .
    'LEFT JOIN users u ON u.id = o.user_id';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY o.id DESC LIMIT 200';

$rows = [];
try {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll();
} catch (Throwable $e) {
}

admin_head('风控日志');
echo '<div class="card"><h3>筛选</h3><form method="get" action="opslog.php"><div class="row">'
    . '<div><label>类型</label><select name="action"><option value="">全部</option>';
foreach ($actions as $a) {
    $sel = ($a === $action) ? ' selected' : '';
    echo '<option value="' . h($a) . '"' . $sel . '>' . h($a) . '</option>';
}
echo '</select></div>'
    . '<div><label>玩家ID</label><input name="uid" value="' . ($uid > 0 ? $uid : '') . '"></div>'
    . '<div><label>开始</label><input type="datetime-local" name="from" value="' . h(dt_val($from)) . '"></div>'
    . '<div><label>结束</label><input type="datetime-local" name="to" value="' . h(dt_val($to)) . '"></div>'
    . '</div><button type="submit">查询</button></form></div>';

echo '<div class="card"><h3>记录（最多 200 条）</h3>';
if ($rows) {
    echo '<div class="tbl"><table><tr><th>时间</th><th>玩家</th><th>类型</th><th>详情</th></tr>';
    foreach ($rows as $r) {
        echo '<tr><td>' . fmt_time((int)$r['created_at']) . '</td>'
            . '<td><a href="players.php?id=' . (int)$r['user_id'] . '">' . h($r['name'] ?? ('#' . (int)$r['user_id'])) . '</a></td>'
            . '<td>' . h($r['action']) . '</td><td>' . h($r['detail'] ?? '') . '</td></tr>';
    }
    echo '</table></div>';
} else {
    echo '<p class="mut">暂无记录</p>';
}
echo '</div>';
admin_foot();
