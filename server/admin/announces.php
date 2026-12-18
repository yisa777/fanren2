<?php
/** 公告管理：增删改查 */
declare(strict_types=1);
require __DIR__ . '/config.php';
admin_require();
$pdo = db();

$msg = '';
$err = '';
$edit = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['op'] ?? '');
    if ($op === 'del') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM announces WHERE id = ?')->execute([$id]);
        admin_log('announce_del', "删除公告 id=$id");
        $msg = '已删除公告 #' . $id;
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        $starts = dt_parse((string)($_POST['starts_at'] ?? ''));
        $ends = dt_parse((string)($_POST['ends_at'] ?? ''));
        if ($title === '' || aulen($title) > 60) {
            $err = '标题不能为空且不超过 60 字';
        } elseif (aulen($content) > 2000) {
            $err = '正文不超过 2000 字';
        } elseif ($starts <= 0 || $ends <= 0 || $ends <= $starts) {
            $err = '起止时间非法（结束须晚于开始）';
        } else {
            if ($op === 'edit' && $id > 0) {
                $pdo->prepare('UPDATE announces SET title=?, content=?, starts_at=?, ends_at=? WHERE id=?')
                    ->execute([$title, $content, $starts, $ends, $id]);
                admin_log('announce_edit', "修改公告 id={$id}：《{$title}》");
                $msg = '已保存公告 #' . $id;
            } else {
                $pdo->prepare('INSERT INTO announces (title, content, starts_at, ends_at, created_at) VALUES (?,?,?,?,?)')
                    ->execute([$title, $content, $starts, $ends, time()]);
                $nid = (int)$pdo->lastInsertId();
                admin_log('announce_add', "新增公告 id={$nid}：《{$title}》");
                $msg = '已发布公告 #' . $nid;
            }
        }
    }
}

if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) {
    $st = $pdo->prepare('SELECT * FROM announces WHERE id = ? LIMIT 1');
    $st->execute([(int)$_GET['edit']]);
    $edit = $st->fetch() ?: null;
}

$rows = $pdo->query('SELECT * FROM announces ORDER BY id DESC LIMIT 100')->fetchAll();

admin_head('公告管理');
if ($msg !== '') {
    echo '<div class="card"><span class="ok">' . h($msg) . '</span></div>';
}
if ($err !== '') {
    echo '<div class="card"><span class="bad">' . h($err) . '</span></div>';
}

$isEdit = ($edit !== null);
echo '<div class="card"><h3>' . ($isEdit ? '修改公告 #' . (int)$edit['id'] : '发布新公告') . '</h3>'
    . '<form method="post" action="announces.php">'
    . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
    . '<input type="hidden" name="op" value="' . ($isEdit ? 'edit' : 'add') . '">'
    . ($isEdit ? '<input type="hidden" name="id" value="' . (int)$edit['id'] . '">' : '')
    . '<label>标题（≤60字）</label><input name="title" required maxlength="60" value="' . h($edit['title'] ?? '') . '">'
    . '<label>正文（≤2000字）</label><textarea name="content" required maxlength="2000">' . h($edit['content'] ?? '') . '</textarea>'
    . '<div class="row"><div><label>生效开始</label><input type="datetime-local" name="starts_at" required value="' . h(dt_val((int)($edit['starts_at'] ?? time()))) . '"></div>'
    . '<div><label>生效结束</label><input type="datetime-local" name="ends_at" required value="' . h(dt_val((int)($edit['ends_at'] ?? (time() + 7 * 86400)))) . '"></div></div>'
    . '<button type="submit">' . ($isEdit ? '保存修改' : '发布') . '</button>'
    . ($isEdit ? ' <a href="announces.php">取消</a>' : '')
    . '</form></div>';

echo '<div class="card"><h3>公告列表</h3>';
if ($rows) {
    $now = time();
    echo '<div class="tbl"><table><tr><th>ID</th><th>标题</th><th>时间窗</th><th>状态</th><th>操作</th></tr>';
    foreach ($rows as $r) {
        $live = ((int)$r['starts_at'] <= $now && $now <= (int)$r['ends_at']);
        echo '<tr><td>' . (int)$r['id'] . '</td><td>' . h($r['title']) . '</td>'
            . '<td class="mut">' . fmt_time((int)$r['starts_at']) . '<br>~' . fmt_time((int)$r['ends_at']) . '</td>'
            . '<td>' . ($live ? '<span class="ok">生效中</span>' : '<span class="mut">未生效/已过期</span>') . '</td>'
            . '<td><a href="announces.php?edit=' . (int)$r['id'] . '">修改</a> '
            . '<form method="post" action="announces.php" style="display:inline" onsubmit="return confirm(\'确定删除？\')">'
            . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
            . '<input type="hidden" name="op" value="del"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<button type="submit" class="danger">删除</button></form></td></tr>';
    }
    echo '</table></div>';
} else {
    echo '<p class="mut">暂无公告</p>';
}
echo '</div>';
admin_foot();
