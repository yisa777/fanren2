<?php
/** 聊天管理：记录查看（频道/关键词过滤，50/页）/ 删除单条 / 禁言用户 / 敏感词管理 */
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/../src/api_chat.php';
$me = admin_require();
$pdo = db();

$msg = '';
$CHAT_CN = ['world' => '世界', 'faction' => '阵营', 'guild' => '宗门'];

// ---- 操作 ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'del') {
        $mid = (int)($_POST['id'] ?? 0);
        if ($mid > 0) {
            $pdo->prepare('DELETE FROM chat_msgs WHERE id = ?')->execute([$mid]);
            admin_log('chat_del', "删除聊天记录 id=$mid");
            $msg = '已删除 id=' . $mid;
        }
    } elseif ($action === 'mute') {
        $pid = (int)($_POST['uid'] ?? 0);
        $min = (int)($_POST['minutes'] ?? 0);
        if ($pid > 0) {
            $until = $min > 0 ? time() + $min * 60 : 0;
            try {
                $pdo->prepare('UPDATE users SET muted_until = ? WHERE id = ?')->execute([$until, $pid]);
                admin_log('chat_mute', "禁言 uid=$pid minutes=$min");
                $msg = $min > 0 ? "已禁言 uid=$pid（{$min} 分钟）" : "已解禁 uid=$pid";
            } catch (Throwable $e) {
                $msg = '失败：users.muted_until 列不存在，请重导 schema.sql';
            }
        }
    } elseif ($action === 'bw_add') {
        $w = trim((string)($_POST['word'] ?? ''));
        if ($w !== '' && chat_ulen($w) <= 20) {
            $words = chat_badwords();
            if (!in_array($w, $words, true)) {
                $words[] = $w;
            }
            chat_badwords_save($words);
            admin_log('chat_bw_add', "添加敏感词：$w");
            $msg = '已添加敏感词';
        } else {
            $msg = '敏感词不能为空且不超过 20 字';
        }
    } elseif ($action === 'bw_del') {
        $w = (string)($_POST['word'] ?? '');
        $words = array_values(array_filter(chat_badwords(), fn($x) => $x !== $w));
        chat_badwords_save($words);
        admin_log('chat_bw_del', "删除敏感词：$w");
        $msg = '已删除敏感词';
    }
}

// ---- 查询 ----
$fch = (string)($_GET['channel'] ?? '');
if (!isset($CHAT_CN[$fch])) {
    $fch = '';
}
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 50;

$where = [];
$args = [];
if ($fch !== '') {
    $where[] = 'channel = ?';
    $args[] = $fch;
}
if ($q !== '') {
    $where[] = '(content LIKE ? OR name LIKE ?)';
    $args[] = '%' . $q . '%';
    $args[] = '%' . $q . '%';
}
$wsql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = 0;
$rows = [];
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM chat_msgs $wsql");
    $st->execute($args);
    $total = (int)$st->fetchColumn();
    $pages = max(1, (int)ceil($total / $per));
    $page = min($page, $pages);
    $off = ($page - 1) * $per;
    $st = $pdo->prepare("SELECT id, channel, user_id, name, content, created_at FROM chat_msgs $wsql ORDER BY id DESC LIMIT $per OFFSET $off");
    $st->execute($args);
    $rows = $st->fetchAll();
} catch (Throwable $e) {
    $msg = 'chat_msgs 表不存在，请重导 schema.sql';
}

$badwords = chat_badwords();
$csrf = csrf_token();
$qs = 'channel=' . urlencode($fch) . '&q=' . urlencode($q);

admin_head('聊天管理');
if ($msg !== '') {
    echo '<p class="ok">' . h($msg) . '</p>';
}
?>
<div class="card">
  <b>禁言用户</b>
  <form method="post" style="margin-top:8px">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="mute">
    <div class="row">
      <div><label>玩家 uid</label><input name="uid" inputmode="numeric" placeholder="uid"></div>
      <div><label>时长（分钟，0=解禁）</label><input name="minutes" inputmode="numeric" value="60"></div>
    </div>
    <div style="margin-top:8px">
      <button type="submit" name="minutes" value="10">禁言 10 分钟</button>
      <button type="submit" name="minutes" value="60">禁言 1 小时</button>
      <button type="submit" name="minutes" value="1440">禁言 1 天</button>
      <button type="submit" name="minutes" value="0" class="danger">解禁</button>
    </div>
  </form>
</div>

<div class="card">
  <b>敏感词管理（当前 <?= count($badwords) ?> 个，命中替换为 ***）</b>
  <form method="post" style="margin:8px 0">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="bw_add">
    <div class="row">
      <div><input name="word" placeholder="新敏感词（≤20字）"></div>
      <div style="flex:0"><button type="submit">添加</button></div>
    </div>
  </form>
  <div>
    <?php foreach ($badwords as $w): ?>
      <form method="post" style="display:inline-block;margin:2px">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="bw_del">
        <input type="hidden" name="word" value="<?= h($w) ?>">
        <button type="submit" title="删除"><?= h($w) ?> ✕</button>
      </form>
    <?php endforeach; ?>
  </div>
</div>

<div class="card">
  <b>聊天记录（<?= $total ?> 条）</b>
  <form method="get" style="margin:8px 0">
    <div class="row">
      <div><label>频道</label>
        <select name="channel">
          <option value="">全部频道</option>
          <?php foreach ($CHAT_CN as $k => $v): ?>
            <option value="<?= $k ?>"<?= $fch === $k ? ' selected' : '' ?>><?= h($v) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div><label>关键词（内容/昵称）</label><input name="q" value="<?= h($q) ?>" placeholder="关键词"></div>
      <div style="flex:0;align-self:end"><button type="submit">筛选</button></div>
    </div>
  </form>
  <div class="tbl"><table>
    <tr><th>id</th><th>频道</th><th>玩家</th><th>内容</th><th>时间</th><th>操作</th></tr>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= (int)$r['id'] ?></td>
        <td><?= h($CHAT_CN[$r['channel']] ?? $r['channel']) ?></td>
        <td><?= h($r['name']) ?> <span class="mut">(uid=<?= (int)$r['user_id'] ?>)</span></td>
        <td><?= h($r['content']) ?></td>
        <td><?= h(date('m-d H:i', (int)$r['created_at'])) ?></td>
        <td>
          <form method="post" style="display:inline" onsubmit="return confirm('删除这条聊天记录？')">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="del">
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <button type="submit" class="danger">删除</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <div style="margin-top:8px">
    <?php if ($page > 1): ?><a class="btn" href="?<?= $qs ?>&page=<?= $page - 1 ?>">上一页</a><?php endif; ?>
    <span class="mut">第 <?= $page ?> / <?= $pages ?? 1 ?> 页</span>
    <?php if ($page < ($pages ?? 1)): ?><a class="btn" href="?<?= $qs ?>&page=<?= $page + 1 ?>">下一页</a><?php endif; ?>
  </div>
</div>
<?php
admin_foot();
