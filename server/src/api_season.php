<?php
/**
* 凡人修真2 · 赛季系统服务端（P3-赛季）
* 路由（由 coordinator 接入 public/index.php）：GET /api/season/current（需登录）
* 结算由管理后台 server/admin/season.php 调用（非游戏 API），只发邮件附件、不直接改玩家存档，
* 以避开反作弊速率校验（附件领取是客户端行为，按交易行/邮件既有豁免口径处理）。
*
* 依赖：src/api_rank.php 的 rank_refresh(string $key)（P3-排行模块）。若函数不存在，
* season_settle() 会抛 RANK_DEP_MISSING 说明依赖，不会静默跳过。
* 排行榜快照（P3-排行实际实现）：rank_cache(board, user_id, name, score, updated_at) 逐行榜；
* 兼容架构文档旧约定 rank_cache(rank_key, entries JSON)。
*/
declare(strict_types=1);

const SEASON_DURATION_SEC = 90 * 86400; // 赛季时长 90 天（3 个月，用户决策）
const SEASON_MAX_RANK = 100; // 结算覆盖名次上限
const SEASON_MAIL_MAX_AMOUNT = 1000000; // 附件单项上限（与 OPS_MAIL_MAX_AMOUNT 对齐）

/** 赛季流程异常：携带 err 码，外层转统一错误格式 */
class SeasonFlowEx extends Exception
{
public string $tErr;
public function __construct(string $err, string $msg)
{
$this->tErr = $err;
parent::__construct($msg);
}
}

/** 当前进行中的赛季；无则返回 null */
function season_current():?array
{
try {
$pdo = db();
$st = $pdo->prepare(
"SELECT id, name, starts_at, ends_at, status FROM seasons ".
"WHERE status = 'active' ORDER BY id DESC LIMIT 1"
);
$st->execute();
$r = $st->fetch();
if (!$r) {
return null;
}
return [
'id' => (int)$r['id'],
'name' => (string)$r['name'],
'starts_at' => (int)$r['starts_at'],
'ends_at' => (int)$r['ends_at'],
'status' => (string)$r['status'],
];
} catch (Throwable $e) {
return null; // 表尚未建：视为无赛季
}
}

/** 读 sys_config 原始 JSON（表缺失时返回 null） */
function season_config_raw(string $k):?array
{
try {
$pdo = db();
$st = $pdo->prepare('SELECT v FROM sys_config WHERE k =? LIMIT 1');
$st->execute([$k]);
$row = $st->fetch();
if (!$row) {
return null;
}
$d = json_decode((string)$row['v'], true);
return is_array($d)? $d: null;
} catch (Throwable $e) {
return null;
}
}

/** 三档奖励配置：sys_config.season_reward_tiers，无则用默认；非法值回退单项默认 */
function season_tiers(): array
{
$def = [
't1' => ['name' => '第1-3名', 'fate' => 200, 'pills' => 10, 'tokens' => 30],
't2' => ['name' => '第4-10名', 'fate' => 100, 'pills' => 5, 'tokens' => 15],
't3' => ['name' => '第11-100名', 'fate' => 40, 'pills' => 2, 'tokens' => 5],
];
$c = season_config_raw('season_reward_tiers');
if (!is_array($c)) {
return $def;
}
foreach (['t1', 't2', 't3'] as $k) {
if (!isset($c[$k]) ||!is_array($c[$k])) {
continue;
}
$d = $def[$k];
$name = (string)($c[$k]['name']?? '');
$d['name'] = ($name!== '')? $name: $d['name'];
foreach (['fate', 'pills', 'tokens'] as $cur) {
$v = $c[$k][$cur]?? null;
if (is_int($v) || ctype_digit((string)$v)) {
$v = (int)$v;
$d[$cur] = max(0, min(SEASON_MAIL_MAX_AMOUNT, $v));
}
}
$def[$k] = $d;
}
return $def;
}

/** 某档奖励转邮件附件数组（只含数量>0 的项） */
function season_tier_attachments(array $tier): array
{
$att = [];
foreach (['fate' => 'fate', 'pills' => 'pills', 'tokens' => 'tokens'] as $k => $kind) {
$n = (int)($tier[$k]?? 0);
if ($n > 0) {
$att[] = ['kind' => $kind, 'amount' => $n];
}
}
return $att;
}

/** 供客户端的赛季信息 */
function season_info_for_client(): array
{
$tiers = season_tiers();
$s = season_current();
if ($s === null) {
return [
'id' => null,
'name' => '',
'starts_at' => 0,
'ends_at' => 0,
'days_left' => 0,
'tiers' => $tiers,
];
}
$now = time();
$daysLeft = (int)ceil(($s['ends_at'] - $now) / 86400);
return [
'id' => $s['id'],
'name' => $s['name'],
'starts_at' => $s['starts_at'],
'ends_at' => $s['ends_at'],
'days_left' => max(0, $daysLeft),
'tiers' => $tiers,
];
}

/** 确保排行模块就绪：require api_rank.php，函数缺失则抛依赖错误 */
function season_require_rank(): void
{
$f = __DIR__. '/api_rank.php';
if (is_file($f)) {
require_once $f;
}
if (!function_exists('rank_refresh')) {
throw new SeasonFlowEx(
'RANK_DEP_MISSING',
'赛季结算依赖排行榜模块：src/api_rank.php 的 rank_refresh() 尚未交付（P3-排行）'
);
}
}

/** 取战力榜 Top100（优先排行模块的 rank_top；实际用 P3-排行逐行榜；兼容旧 JSON 快照约定） */
function season_top100(): array
{
if (function_exists('rank_top')) {
$top = rank_top('power', SEASON_MAX_RANK);
return is_array($top)? array_slice(array_values($top), 0, SEASON_MAX_RANK): [];
}
try {
$pdo = db();
// P3-排行实际 schema：rank_cache(board, user_id, name, score, updated_at) 逐行
$st = $pdo->prepare(
'SELECT user_id, name, score FROM rank_cache WHERE board = ? ' .
'ORDER BY score DESC, user_id ASC LIMIT ' . SEASON_MAX_RANK
);
$st->execute(['power']);
$out = [];
foreach ($st->fetchAll() as $r) {
$out[] = [
'user_id' => (int)$r['user_id'],
'name' => (string)$r['name'],
'power' => (int)$r['score'],
];
}
return $out;
} catch (Throwable $e) {
// 兼容架构文档旧约定：rank_cache(rank_key, entries JSON Top100)
try {
$pdo = db();
$st = $pdo->prepare("SELECT entries FROM rank_cache WHERE rank_key = 'power' LIMIT 1");
$st->execute();
$row = $st->fetch();
$entries = $row? json_decode((string)$row['entries'], true): [];
return is_array($entries)? array_slice(array_values($entries), 0, SEASON_MAX_RANK): [];
} catch (Throwable $e2) {
throw new SeasonFlowEx(
'RANK_DEP_MISSING',
'赛季结算依赖排行榜模块：rank_cache 表不可用（P3-排行尚未交付）'
);
}
}
}

/** 名次 → 奖励档：1-3=t1，4-10=t2，11-100=t3；之外返回 null */
function season_tier_of_rank(int $rank):?string
{
if ($rank >= 1 && $rank <= 3) {
return 't1';
}
if ($rank >= 4 && $rank <= 10) {
return 't2';
}
if ($rank >= 11 && $rank <= SEASON_MAX_RANK) {
return 't3';
}
return null;
}

/**
* 结算当前赛季并发放奖励、开启新赛季（仅供管理后台调用，非游戏 API）。
* 流程：① active→settling（防重入）② rank_refresh('power') ③ Top100 分档
* ④ 每人一封个人邮件（附件=奖励，不动存档）⑤ 写 season_rewards ⑥ 旧赛季→closed
* ⑦ 建新赛季（第N赛季，N=旧id+1，+90天，active）
* 注意：不校验赛季是否到期——是否结算由管理员在后台决定。
* 返回 ['winners'=>['t1'=>n1,'t2'=>n2,'t3'=>n3],'new_season_id'=>..]
*/
function season_settle(): array
{
$pdo = db();

// ① 防重入：已有 settling 未处理完直接抛错
$st = $pdo->prepare("SELECT id FROM seasons WHERE status = 'settling' LIMIT 1");
$st->execute();
if ($st->fetch()) {
throw new SeasonFlowEx('SETTLING', '已有赛季正在结算中，请等待其处理完成后再试');
}

$cur = season_current();
if ($cur === null) {
throw new SeasonFlowEx('NO_ACTIVE_SEASON', '当前没有进行中的赛季，无法结算');
}
$oldId = (int)$cur['id'];

// ① 置 settling（原子 CAS，防止双管理员并发）
$st = $pdo->prepare("UPDATE seasons SET status = 'settling' WHERE id =? AND status = 'active'");
$st->execute([$oldId]);
if ($st->rowCount()!== 1) {
throw new SeasonFlowEx('SETTLING', '赛季已被其他进程结算，请刷新后查看');
}

try {
// ② 刷新战力榜（依赖 P3-排行模块）
season_require_rank();
rank_refresh('power');

// ③ 取 Top100 分档
$top = season_top100();
$tiers = season_tiers();
$winners = ['t1' => 0, 't2' => 0, 't3' => 0];
$now = time();
$seasonName = $cur['name'];
$title = '赛季结算奖励 · '. $seasonName;

db_begin_write();
try {
foreach ($top as $i => $e) {
if (!is_array($e)) {
continue;
}
$uid = (int)($e['user_id']?? 0);
if ($uid <= 0) {
continue;
}
$tierKey = season_tier_of_rank($i + 1);
if ($tierKey === null) {
continue;
}
$tier = $tiers[$tierKey];
$att = season_tier_attachments($tier);
$attJson = json_encode($att, JSON_UNESCAPED_UNICODE);
if (!is_string($attJson)) {
throw new SeasonFlowEx('ATTACH_ENCODE', '奖励附件编码失败');
}
$gains = [];
foreach ($att as $a) {
$gains[] = ($a['kind'] === 'fate'? '气运': ($a['kind'] === 'pills'? '丹药': '秘境令'))
. '×'. $a['amount'];
}
$content = '道友在「'. $seasonName. '」战力榜中位列第'. ($i + 1). '名，'
. '获得档奖励：'. implode('、', $gains)
. '。奖励已随信附上，请在邮件中领取。';

// ④ 个人邮件（附件发奖励，不直接改存档）
$st = $pdo->prepare(
'INSERT INTO mails (user_id, title, content, attachments, created_at) VALUES (?,?,?,?,?)'
);
$st->execute([$uid, $title, $content, $attJson, $now]);

// ⑤ 奖励记录
$st = $pdo->prepare(
'INSERT INTO season_rewards (season_id, user_id, tier, granted_at) VALUES (?,?,?,?)'
);
$st->execute([$oldId, $uid, $tierKey, $now]);
$winners[$tierKey]++;
}

// ⑥ 旧赛季关闭
$pdo->prepare("UPDATE seasons SET status = 'closed' WHERE id =?")
->execute([$oldId]);

// ⑦ 建新赛季
$newName = '第'. ($oldId + 1). '赛季';
$st = $pdo->prepare(
"INSERT INTO seasons (name, starts_at, ends_at, status) VALUES (?,?,?, 'active')"
);
$st->execute([$newName, $now, $now + SEASON_DURATION_SEC]);
$newId = (int)$pdo->lastInsertId();
if ($newId <= 0) {
throw new SeasonFlowEx('SEASON_CREATE', '新赛季创建失败');
}

db_commit();
} catch (Throwable $e) {
db_rollback();
throw $e;
}

return ['winners' => $winners, 'new_season_id' => $newId];
} catch (Throwable $e) {
// 失败时把 settling 打回 active，允许管理员排查后重试
try {
$pdo->prepare("UPDATE seasons SET status = 'active' WHERE id =? AND status = 'settling'")
->execute([$oldId]);
} catch (Throwable $ignored) {
}
throw $e;
}
}

/** 开启首个赛季（无 active 赛季时用，ends_at=+90天；已有则抛错） */
function season_create_first(): array
{
if (season_current()!== null) {
throw new SeasonFlowEx('HAS_ACTIVE', '已有进行中的赛季，无需开启首个赛季');
}
$pdo = db();
$now = time();
$st = $pdo->prepare("SELECT COALESCE(MAX(id), 0) FROM seasons");
$st->execute();
$n = (int)$st->fetchColumn() + 1;
$st = $pdo->prepare(
"INSERT INTO seasons (name, starts_at, ends_at, status) VALUES (?,?,?, 'active')"
);
$st->execute(['第'. $n. '赛季', $now, $now + SEASON_DURATION_SEC]);
return ['id' => (int)$pdo->lastInsertId(), 'name' => '第'. $n. '赛季'];
}
