<?php
/** 邮件管理：全服/个人发送 + 列表 */
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/../src/api_ops.php';
admin_require();
$pdo = db();

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $scope = (string)($_POST['scope'] ?? 'all');
    $target = trim((string)($_POST['target'] ?? ''));
    $title = trim((string)($_POST['title'] ?? ''));
    $content = trim((string)($_POST['content'] ?? ''));
    $attRaw = trim((string)($_POST['attachments'] ?? ''));
    if ($attRaw === '') {
        $attRaw = '[]';
    }

    $va = ops_attachments_validate($attRaw);
    $uid = 0;
    if ($scope === 'one') {
        if (ctype_digit($target)) {
            $st = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
            $st->execute([(int)$target]);
        } else {
            $st = $pdo->prepare('SELECT id FROM users WHERE name = ? LIMIT 1');
            $st->execute([$target]);
        }
        $u = $st->fetch();
        if (!$u) {
            $err = '找不到玩家：' . $target;
        } else {
            $uid = (int)$u['id'];
        }
    }

    if ($err === '') {
        if ($title === '' || aulen($title) > 60) {
            $err = '标题不能为空且不超过 60 字';
        } elseif (aulen($content) > 2000) {
            $err = '正文不超过 2000 字';
        } elseif (!$va['ok']) {
            $err = '附件 JSON 非法：须为数组，每项 {kind: stones|fate|pills|tokens, amount: 1~1000000}，最多 10 项';
        }
    }
    if ($err === '') {
        $attJson = json_encode($va['items'], JSON_UNESCAPED_UNICODE);
        $pdo->prepare('INSERT INTO mails (user_id, title, content, attachments, created_at) VALUES (?,?,?,?,?)')
            ->execute([$uid, $title, $content, $attJson, time()]);
        $nid = (int)$pdo->lastInsertId();
        $who = ($uid === 0) ? '全服' : ('uid=' . $uid);
        admin_log('mail_send', "发送邮件 id={$nid} 给 {$who}：《{$title}》附件=" . $attJson);
        $msg = '已发送（#' . $nid . ' → ' . h($who) . '）';
    }
}

$rows = $pdo->query(
    'SELECT m.*, u.name AS uname FROM mails m LEFT JOIN users u ON u.id = m.user_id ' .
    'ORDER BY m.id DESC LIMIT 50'
)->fetchAll();

admin_head('邮件管理');
if ($msg !== '') {
    echo '<div class="card"><span class="ok">' . $msg . '</span></div>';
}
if ($err !== '') {
    echo '<div class="card"><span class="bad">' . h($err) . '</span></div>';
}

echo '<div class="card"><h3>发送邮件</h3><form method="post" action="mails.php">'
    . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
    . '<div class="row"><div><label>范围</label><select name="scope">'
    . '<option value="all">全服邮件</option><option value="one">指定玩家</option></select></div>'
    . '<div><label>玩家（用户名或ID，仅指定玩家时填）</label><input name="target" maxlength="32"></div></div>'
    . '<label>标题（≤60字）</label><input name="title" required maxlength="60">'
    . '<label>正文（≤2000字）</label><textarea name="content" required maxlength="2000"></textarea>'
    . '<label>附件 JSON（可空，例：[{"kind":"stones","amount":500}]；kind 仅 stones/fate/pills/tokens，amount 1~1000000，最多10项）</label>'
    . '<textarea name="attachments" placeholder="[]"></textarea>'
    . '<button type="submit">发送</button></form></div>';

echo '<div class="card"><h3>最近邮件</h3>';
if ($rows) {
    echo '<div class="tbl"><table><tr><th>ID</th><th>收件</th><th>标题</th><th>附件</th><th>时间</th></tr>';
    foreach ($rows as $r) {
        $to = ((int)$r['user_id'] === 0) ? '<span class="ok">全服</span>' : h(($r['uname'] ?? '') . ' #' . (int)$r['user_id']);
        echo '<tr><td>' . (int)$r['id'] . '</td><td>' . $to . '</td><td>' . h($r['title']) . '</td>'
            . '<td class="mut">' . h($r['attachments']) . '</td><td>' . fmt_time((int)$r['created_at']) . '</td></tr>';
    }
    echo '</table></div>';
} else {
    echo '<p class="mut">暂无邮件</p>';
}
echo '</div>';
admin_foot();
