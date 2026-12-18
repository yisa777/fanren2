<?php
/**
 * 凡人修真2 · 赛季管理后台页（P3-赛季）
 * ★ 集成说明（coordinator）：保存为 server/admin/season.php，
 *   并在 server/admin/lib.php 的 admin_head() 导航数组中加一行 'season.php' => '赛季'。
 * 结算逻辑在 server/src/api_season.php 的 season_settle()；本页只做展示与调用。
 */
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/../src/api_season.php';
admin_require();
$pdo = db();

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string)($_POST['act'] ?? '');
    try {
        if ($act === 'settle') {
            $r = season_settle();
            admin_log('season_settle', '赛季结算：' . json_encode($r, JSON_UNESCAPED_UNICODE));
            $w = $r['winners'];
            $msg = '结算完成并发放奖励：t1=' . $w['t1'] . ' 人，t2=' . $w['t2']
                . ' 人，t3=' . $w['t3'] . ' 人；新赛季 id=' . (int)$r['new_season_id'];
        } elseif ($act === 'first') {
            $r = season_create_first();
            admin_log('season_first', '开启首个赛季：' . json_encode($r, JSON_UNESCAPED_UNICODE));
            $msg = '已开启「' . h($r['name']) . '」（id=' . (int)$r['id'] . '，90 天）';
        } else {
            $err = '未知操作';
        }
    } catch (SeasonFlowEx $e) {
        $err = $e->getMessage() . '（' . $e->tErr . '）';
    } catch (Throwable $e) {
        $err = '系统错误：' . $e->getMessage();
    }
}

$cur = season_current();
$info = season_info_for_client();
$tiers = $info['tiers'];

// 历史赛季（最近 10 条）+ 奖励发放统计
$hist = [];
try {
    $hist = $pdo->query(
        'SELECT s.id, s.name, s.starts_at, s.ends_at, s.status, COUNT(r.id) AS rcnt ' .
        'FROM seasons s LEFT JOIN season_rewards r ON r.season_id = s.id ' .
        'GROUP BY s.id ORDER BY s.id DESC LIMIT 10'
    )->fetchAll();
} catch (Throwable $e) {
    $hist = [];
}

admin_head('赛季管理');
if ($msg !== '') {
    echo '<div class="card"><span class="ok">' . $msg . '</span></div>';
}
if ($err !== '') {
    echo '<div class="card"><span class="bad">' . h($err) . '</span></div>';
}

// 当前赛季
echo '<div class="card"><h3>当前赛季</h3>';
if ($cur === null) {
    echo '<p class="mut">暂无进行中的赛季。</p>'
        . '<form method="post" action="season.php" onsubmit="return confirm(\'确认开启首个赛季（90 天）？\')">'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="act" value="first">'
        . '<button type="submit">开启首个赛季</button></form>';
} else {
    echo '<p>「' . h($cur['name']) . '」　'
        . fmt_time($cur['starts_at']) . ' ～ ' . fmt_time($cur['ends_at'])
        . '　剩余 <b>' . (int)$info['days_left'] . '</b> 天</p>'
        . '<form method="post" action="season.php" onsubmit="return confirm(\'确认结算当前赛季并发放奖励、开启新赛季？此操作不可撤销。\')">'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="act" value="settle">'
        . '<button type="submit" class="danger">结算并发放奖励开启新赛季</button></form>'
        . '<p class="mut">结算流程：锁定赛季 → 刷新战力榜 Top100 → 按档发个人邮件附件（不直接改存档）→ 旧赛季关闭 → 开启新赛季（+90天）。'
        . '不校验赛季是否到期，是否结算由管理员决定；结算中重复点击会被防重入拦截。</p>';
}
echo '</div>';

// 三档奖励配置
echo '<div class="card"><h3>三档奖励配置（sys_config.season_reward_tiers）</h3>'
    . '<div class="tbl"><table><tr><th>档位</th><th>名次</th><th>气运</th><th>丹药</th><th>秘境令</th></tr>';
foreach (['t1', 't2', 't3'] as $k) {
    $t = $tiers[$k];
    echo '<tr><td>' . h($k) . '</td><td>' . h($t['name']) . '</td><td>' . (int)$t['fate']
        . '</td><td>' . (int)$t['pills'] . '</td><td>' . (int)$t['tokens'] . '</td></tr>';
}
echo '</table></div><p class="mut">如需调整，在 sys_config 表中修改 season_reward_tiers 的 JSON 后生效。</p></div>';

// 历史赛季
echo '<div class="card"><h3>赛季历史</h3><div class="tbl"><table>'
    . '<tr><th>id</th><th>名称</th><th>起止</th><th>状态</th><th>获奖人数</th></tr>';
foreach ($hist as $r) {
    echo '<tr><td>' . (int)$r['id'] . '</td><td>' . h($r['name']) . '</td><td>'
        . fmt_time((int)$r['starts_at']) . ' ～ ' . fmt_time((int)$r['ends_at']) . '</td><td>'
        . h($r['status']) . '</td><td>' . (int)$r['rcnt'] . '</td></tr>';
}
echo '</table></div></div>';

admin_foot();
