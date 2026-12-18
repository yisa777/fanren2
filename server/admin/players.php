<?php
/** 玩家管理：搜索 / 档案 / 封禁解封 / 强制下线 / 风控记录 */
declare(strict_types=1);
require __DIR__ . '/config.php';
$me = admin_require();
$pdo = db();

$msg = '';
// ---- 操作 ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $pid = (int)($_POST['uid'] ?? 0);
    if ($pid > 0 && in_array($action, ['ban', 'unban', 'kick'], true)) {
        if ($action === 'ban') {
            $pdo->prepare('UPDATE users SET banned = 1 WHERE id = ?')->execute([$pid]);
            admin_log('ban', "封禁玩家 uid=$pid");
            $msg = '已封禁 uid=' . $pid;
        } elseif ($action === 'unban') {
            $pdo->prepare('UPDATE users SET banned = 0 WHERE id = ?')->execute([$pid]);
            admin_log('unban', "解封玩家 uid=$pid");
            $msg = '已解封 uid=' . $pid;
        } else {
            $dst = $pdo->prepare('DELETE FROM tokens WHERE user_id = ?');
            $dst->execute([$pid]);
            admin_log('kick', "强制下线 uid={$pid}，删除 token " . $dst->rowCount() . ' 个');
            $msg = '已强制下线 uid=' . $pid . '（删除其全部登录 token）';
        }
    }
}

// ---- 搜索 ----
$q = trim((string)($_GET['q'] ?? ''));
$list = [];
if ($q !== '') {
    if (ctype_digit($q)) {
        $st = $pdo->prepare('SELECT id, name, created_at, banned FROM users WHERE id = ? OR name LIKE ? LIMIT 50');
        $st->execute([(int)$q, '%' . $q . '%']);
    } else {
        $st = $pdo->prepare('SELECT id, name, created_at, banned FROM users WHERE name LIKE ? LIMIT 50');
        $st->execute(['%' . $q . '%']);
    }
    $list = $st->fetchAll();
}

// ---- 档案 ----
$view = null;
$saveInfo = null;
$opsCount = 0;
if (isset($_GET['id']) && ctype_digit((string)$_GET['id'])) {
    $pid = (int)$_GET['id'];
    $st = $pdo->prepare('SELECT id, name, created_at, updated_at, banned FROM users WHERE id = ? LIMIT 1');
    $st->execute([$pid]);
    $view = $st->fetch() ?: null;
    if ($view) {
        $st = $pdo->prepare('SELECT `blob`, version, updated_at FROM saves WHERE user_id = ? LIMIT 1');
        $st->execute([$pid]);
        $s = $st->fetch();
        if ($s) {
            $b = json_decode((string)$s['blob'], true);
            $saveInfo = [
                'level'   => (int)($b['player']['level'] ?? 0),
                'stones'  => (int)($b['stones'] ?? 0),
                'fate'    => (int)($b['fate'] ?? 0),
                'pills'   => (int)($b['pills'] ?? 0),
                'tokens'  => (int)($b['tokens'] ?? 0),
                'kills'   => (int)($b['kills'] ?? 0),
                'version' => (int)$s['version'],
                'updated' => (int)$s['updated_at'],
            ];
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM ops_log WHERE user_id = ?');
        $st->execute([$pid]);
        $opsCount = (int)$st->fetchColumn();
    }
}

admin_head('玩家管理');
if ($msg !== '') {
    echo '<div class="card"><span class="ok">' . h($msg) . '</span></div>';
}

echo '<div class="card"><h3>搜索玩家</h3><form method="get" action="players.php">'
    . '<input name="q" placeholder="用户名或ID" value="' . h($q) . '" maxlength="32">'
    . '<button type="submit">搜索</button></form>';
if ($q !== '') {
    if ($list) {
        echo '<div class="tbl"><table><tr><th>ID</th><th>用户名</th><th>注册</th><th>状态</th><th></th></tr>';
        foreach ($list as $u) {
            $st = ((int)$u['banned'] === 1) ? '<span class="bad">已封禁</span>' : '<span class="ok">正常</span>';
            echo '<tr><td>' . (int)$u['id'] . '</td><td>' . h($u['name']) . '</td><td>' . fmt_time((int)$u['created_at'])
                . '</td><td>' . $st . '</td><td><a href="players.php?id=' . (int)$u['id'] . '">档案</a></td></tr>';
        }
        echo '</table></div>';
    } else {
        echo '<p class="mut">没有找到</p>';
    }
}
echo '</div>';

if ($view) {
    $banned = ((int)$view['banned'] === 1);
    echo '<div class="card"><h3>玩家档案 #' . (int)$view['id'] . '</h3>'
        . '<p>用户名：<b>' . h($view['name']) . '</b>　状态：' . ($banned ? '<span class="bad">已封禁</span>' : '<span class="ok">正常</span>')
        . '<br><span class="mut">注册：' . fmt_time((int)$view['created_at']) . '</span></p>';
    if ($saveInfo) {
        echo '<div class="row">'
            . '<div><div class="mut">等级</div><b>' . $saveInfo['level'] . '</b></div>'
            . '<div><div class="mut">灵石</div><b>' . number_format($saveInfo['stones']) . '</b></div>'
            . '<div><div class="mut">气运</div><b>' . $saveInfo['fate'] . '</b></div>'
            . '<div><div class="mut">丹药</div><b>' . $saveInfo['pills'] . '</b></div>'
            . '<div><div class="mut">秘境令</div><b>' . $saveInfo['tokens'] . '</b></div>'
            . '<div><div class="mut">击杀</div><b>' . $saveInfo['kills'] . '</b></div>'
            . '</div><p class="mut">存档版本 v' . $saveInfo['version'] . ' · 更新 ' . fmt_time($saveInfo['updated']) . '</p>';
    } else {
        echo '<p class="mut">暂无存档</p>';
    }
    echo '<p class="mut">风控记录 ' . $opsCount . ' 条（<a href="opslog.php?uid=' . (int)$view['id'] . '">查看</a>）</p>';
    $csrf = csrf_token();
    echo '<form method="post" action="players.php?id=' . (int)$view['id'] . '" style="display:inline">'
        . '<input type="hidden" name="csrf" value="' . h($csrf) . '">'
        . '<input type="hidden" name="uid" value="' . (int)$view['id'] . '">'
        . '<input type="hidden" name="action" value="' . ($banned ? 'unban' : 'ban') . '">'
        . '<button type="submit" class="' . ($banned ? '' : 'danger') . '" onclick="return confirm(\'确定' . ($banned ? '解封' : '封禁') . '该玩家？\')">'
        . ($banned ? '解封' : '封禁') . '</button></form> ';
    echo '<form method="post" action="players.php?id=' . (int)$view['id'] . '" style="display:inline">'
        . '<input type="hidden" name="csrf" value="' . h($csrf) . '">'
        . '<input type="hidden" name="uid" value="' . (int)$view['id'] . '">'
        . '<input type="hidden" name="action" value="kick">'
        . '<button type="submit" class="danger" onclick="return confirm(\'确定强制该玩家下线？\')">强制下线</button></form>';
    echo '</div>';
}
admin_foot();
