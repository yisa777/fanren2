<?php
/** 活动开关：double_exp / double_drop（sys_config，JSON 时间窗） */
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/../src/api_ops.php';
admin_require();
$pdo = db();

$msg = '';
$KEYS = [
    'double_exp'  => '双倍经验',
    'double_drop' => '双倍掉落',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $drv = db_driver();
    foreach ($KEYS as $k => $label) {
        $on = isset($_POST[$k . '_on']) ? 1 : 0;
        $s = dt_parse((string)($_POST[$k . '_starts'] ?? ''));
        $e = dt_parse((string)($_POST[$k . '_ends'] ?? ''));
        $v = json_encode(['on' => $on, 'starts_at' => $s, 'ends_at' => $e], JSON_UNESCAPED_UNICODE);
        if ($drv === 'sqlite') {
            $pdo->prepare('INSERT OR REPLACE INTO sys_config (k, v, updated_at) VALUES (?,?,?)')
                ->execute([$k, $v, time()]);
        } else {
            $pdo->prepare('INSERT INTO sys_config (k, v, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE v=VALUES(v), updated_at=VALUES(updated_at)')
                ->execute([$k, $v, time()]);
        }
        admin_log('event_config', "活动 $k=$v");
    }
    $msg = '已保存活动配置（登录/心跳会下发 events）';
}

admin_head('活动开关');
if ($msg !== '') {
    echo '<div class="card"><span class="ok">' . h($msg) . '</span></div>';
}
echo '<div class="card"><form method="post" action="events.php">'
    . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
foreach ($KEYS as $k => $label) {
    $c = ops_config_raw($k) ?: ['on' => 0, 'starts_at' => 0, 'ends_at' => 0];
    $on = ((int)($c['on'] ?? 0) === 1);
    $live = ops_event_active($k) === 1;
    echo '<h3>' . h($label) . ' <code>' . h($k) . '</code> '
        . ($live ? '<span class="ok">● 生效中</span>' : '<span class="mut">○ 未生效</span>') . '</h3>'
        . '<label><input type="checkbox" name="' . h($k) . '_on" value="1"' . ($on ? ' checked' : '') . ' style="width:auto"> 开启</label>'
        . '<div class="row"><div><label>开始时间（空=不限）</label>'
        . '<input type="datetime-local" name="' . h($k) . '_starts" value="' . h(dt_val((int)($c['starts_at'] ?? 0))) . '"></div>'
        . '<div><label>结束时间（空=不限）</label>'
        . '<input type="datetime-local" name="' . h($k) . '_ends" value="' . h(dt_val((int)($c['ends_at'] ?? 0))) . '"></div></div>';
}
echo '<button type="submit">保存</button></form>'
    . '<p class="mut">说明：开启且当前时间在时间窗内时，登录与心跳接口返回 events.{double_exp,double_drop}=1；时间留空表示该端不限。</p></div>';
admin_foot();
