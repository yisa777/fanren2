<?php
/**
 * 凡人修真2 · 后端前端控制器
 * 负责：路由分发、JSON 输入输出统一封装、错误格式统一。
 * 运行方式（本地）：php -S 127.0.0.1:8091 -t public
 */
declare(strict_types=1);

require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/api_time.php';
require __DIR__ . '/../src/api_save.php';
require __DIR__ . '/../src/api_validate.php';
require __DIR__ . '/../src/anticheat.php';
require __DIR__ . '/../src/api_ops.php';
require __DIR__ . '/../src/api_trade.php';
require __DIR__ . '/../src/api_wboss.php';
require __DIR__ . '/../src/api_auction.php';
require __DIR__ . '/../src/api_rank.php';
require __DIR__ . '/../src/api_season.php';
require __DIR__ . '/../src/api_pvp.php';
require __DIR__ . '/../src/api_chat.php';
require __DIR__ . '/../src/api_guild.php';
require __DIR__ . '/../src/api_signin.php';
require __DIR__ . '/../src/api_achieve.php';
require __DIR__ . '/../src/api_petdeep.php';
require __DIR__ . '/../src/api_breakrisk.php';
require __DIR__ . '/../src/api_cave.php';
require __DIR__ . '/../src/api_fishing.php';
require __DIR__ . '/../src/api_guildquest.php';
require __DIR__ . '/../src/api_seclusion.php';
require __DIR__ . '/../src/api_linggen.php';
require __DIR__ . '/../src/api_chapter.php';
require __DIR__ . '/../src/api_dungeonchoice.php';
require __DIR__ . '/../src/api_p12.php';

header('Content-Type: application/json; charset=utf-8');

/** 成功输出并结束 */
function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** 统一错误格式 {ok:false, err, msg} */
function json_err(string $err, string $msg, int $code = 400): void
{
    json_out(['ok' => false, 'err' => $err, 'msg' => $msg], $code);
}

/** 读取 JSON 请求体，失败返回空数组 */
function json_in(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

/** 从 Authorization: Bearer xxx 取 token */
function bearer_token(): ?string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (stripos($h, 'Bearer ') === 0) {
        $t = trim(substr($h, 7));
        return $t === '' ? null : $t;
    }
    return null;
}

/** 需要登录的接口调用：失败直接输出错误并结束 */
function require_auth(): array
{
    $t = bearer_token();
    if ($t === null) {
        json_err('NO_TOKEN', '缺少登录凭证', 401);
    }
    $user = auth_verify($t);
    if ($user === null) {
        json_err('BAD_TOKEN', '登录凭证无效或已过期', 401);
    }
    if ((int)($user['banned'] ?? 0) === 1) {
        json_err('BANNED', '账号已被封禁', 403);
    }
    return $user;
}

// ---------- 路由 ----------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

try {
    // 注册
    if ($method === 'POST' && $path === '/api/register') {
        $in = json_in();
        $r  = auth_register((string)($in['name'] ?? ''), (string)($in['password'] ?? ''));
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], 400);
        }
        json_out(['ok' => true, 'uid' => $r['uid'], 'token' => $r['token']]);
    }

    // 登录
    if ($method === 'POST' && $path === '/api/login') {
        $in = json_in();
        $r  = auth_login((string)($in['name'] ?? ''), (string)($in['password'] ?? ''));
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'BANNED' ? 403 : 401);
        }
        json_out(['ok' => true, 'uid' => $r['uid'], 'token' => $r['token'], 'events' => ops_events()]);
    }

    // 服务端时间（需登录）
    if ($method === 'GET' && $path === '/api/time') {
        require_auth();
        json_out(api_time());
    }

    // 存档上传（需登录）
    if ($method === 'PUT' && $path === '/api/save') {
        $user = require_auth();
        $in   = json_in();
        $r    = save_put((int)$user['id'], $in['blob'] ?? null);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], 400);
        }
        json_out(['ok' => true, 'version' => $r['version']]);
    }

    // 存档下载（需登录）
    if ($method === 'GET' && $path === '/api/save') {
        $user = require_auth();
        json_out(save_get((int)$user['id']));
    }

    // 存档删除（重修转世，需登录，一号一档）
    if ($method === 'DELETE' && $path === '/api/save') {
        $user = require_auth();
        json_out(save_delete((int)$user['id']));
    }

    // 战斗结算校验（需登录）
    if ($method === 'POST' && $path === '/api/validate/battle') {
        $user = require_auth();
        $in   = json_in();
        json_out(api_validate_battle((int)$user['id'], $in['replay'] ?? null));
    }

    // 心跳（需登录）：上报增量做速率检查，返回服务端时间
    if ($method === 'POST' && $path === '/api/heartbeat') {
        $user = require_auth();
        $in   = json_in();
        $r    = ac_heartbeat((int)$user['id'], $in);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], 400);
        }
        json_out(['ok' => true, 'now' => $r['now'], 'date' => $r['date'], 'events' => ops_events()]);
    }

    // 公告（需登录）：当前有效公告
    if ($method === 'GET' && $path === '/api/announce') {
        require_auth();
        json_out(['ok' => true, 'announces' => ops_announce_list()]);
    }

    // 邮件列表（需登录）：全服 + 个人
    if ($method === 'GET' && $path === '/api/mails') {
        $user = require_auth();
        json_out(['ok' => true, 'mails' => ops_mail_list((int)$user['id'])]);
    }

    // 领取邮件附件（需登录）
    if ($method === 'POST' && preg_match('#^/api/mails/(\d+)/claim$#', $path, $m)) {
        $user = require_auth();
        $r = ops_mail_claim((int)$user['id'], (int)$m[1]);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'MAIL_NOT_FOUND' ? 404 : 400);
        }
        json_out(['ok' => true, 'gained' => $r['gained']]);
    }

    // P11：宝石合成（需登录，服务端校验 + 日次上限）
    if ($method === 'POST' && $path === '/api/gems/synth') {
        $user = require_auth();
        $in   = json_in();
        $r    = p11_gem_synth((int)$user['id'], $in['gemType'] ?? '', $in['gemLv'] ?? 0);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }

    // P11 装备子系统：镶嵌 / 摘除 / 打孔 / 熔炼 / 重铸（需登录，服务端校验 + 日次上限）
    if ($method === 'POST' && $path === '/api/gems/embed') {
        $user = require_auth();
        $in   = json_in();
        $r    = p11_gem_embed((int)$user['id'], $in['slot'] ?? '', $in['gemType'] ?? '', $in['gemLv'] ?? 0);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/gems/remove') {
        $user = require_auth();
        $in   = json_in();
        $r    = p11_gem_remove((int)$user['id'], $in['slot'] ?? '', $in['socketIndex'] ?? -1);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/gear/hole') {
        $user = require_auth();
        $in   = json_in();
        $r    = p11_gear_hole((int)$user['id'], $in['slot'] ?? '');
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/gear/melt') {
        $user = require_auth();
        $in   = json_in();
        $r    = p11_gear_melt((int)$user['id'], $in['warehouseId'] ?? '');
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/gear/recast') {
        $user = require_auth();
        $in   = json_in();
        $r    = p11_gear_recast((int)$user['id'], $in['slot'] ?? '');
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }

    // P11：寻宝开图（需登录，服务端掷骰 + 日次上限）
    if ($method === 'POST' && $path === '/api/treasure/open') {
        $user = require_auth();
        $r    = p11_treasure_open((int)$user['id']);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }

    // P11：活动状态（需登录：双倍时段、日次计数、藏宝图数）
    if ($method === 'GET' && $path === '/api/ops/status') {
        $user = require_auth();
        json_out(p11_status((int)$user['id']));
    }

    // P11：答题取题（需登录）
    if ($method === 'GET' && $path === '/api/ops/quiz/question') {
        require_auth();
        json_out(p11_quiz_question());
    }

    // P11：答题提交（需登录，服务端判题 + 日次上限）
    if ($method === 'POST' && $path === '/api/ops/quiz/answer') {
        $user = require_auth();
        $in   = json_in();
        $r    = p11_quiz_answer((int)$user['id'], $in['qid'] ?? -1, $in['answer'] ?? '');
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }

    // 交易行：上架（需登录）
    if ($method === 'POST' && $path === '/api/trades') {
        $user = require_auth();
        $in   = json_in();
        $r    = trade_list_item((int)$user['id'], $in['item_id'] ?? null, $in['price'] ?? null);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }

    // 交易行：浏览 / 我的挂单（需登录）
    if ($method === 'GET' && $path === '/api/trades') {
        $user = require_auth();
        json_out(trade_browse($_GET, (int)$user['id']));
    }

    // 交易行：购买（需登录）
    if ($method === 'POST' && preg_match('#^/api/trades/(\d+)/buy$#', $path, $m)) {
        $user = require_auth();
        $r    = trade_buy((int)$user['id'], (int)$m[1]);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }

    // 交易行：领取售出收入（需登录，仅卖家本人，幂等）
    if ($method === 'POST' && preg_match('#^/api/trades/(\\d+)/claim$#', $path, $m)) {
        $user = require_auth();
        $r    = trade_claim((int)$user['id'], (int)$m[1]);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }

    // 交易行：撤单（需登录）
    if ($method === 'POST' && preg_match('#^/api/trades/(\d+)/cancel$#', $path, $m)) {
        $user = require_auth();
        $r    = trade_cancel((int)$user['id'], (int)$m[1]);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }

    if ($method === 'GET' && preg_match('#^/api/rank/(power|level|realm)$#', $path, $m)) {
        $u = require_auth();
        try { json_out(rank_get($m[1], (int)$u['id'])); }
        catch (Throwable $e) { json_err('BAD_BOARD', '榜单不存在', 404); }
        return;
    }

    if ($method === 'GET' && $path === '/api/season/current') {
        $u = require_auth();
        json_out(season_info_for_client());
        return;
    }

    // 上报防守快照（需登录）
    if ($method === 'POST' && $path === '/api/pvp/defense') {
        $user = require_auth();
        $in   = json_in();
        $r    = pvp_report_defense((int)$user['id'], $in);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'] ?? '防守快照校验失败', 400);
        }
        json_out(['ok' => true]);
    }

    // 匹配对手（需登录）：返回 {'list':[{'tid':user_id,'name','power','level'}]}，tid 只在此接口暴露
    if ($method === 'GET' && $path === '/api/pvp/opponents') {
        $user = require_auth();
        json_out(['list' => pvp_opponents((int)$user['id'])]);
    }

    // 发起挑战（需登录）：body = {"target_id": 对手 user_id}（兼容 tid）
    // P6：返回 {"challenge_id","seed","defender","atk","daily_left"}，不再直接出结果/发奖
    if ($method === 'POST' && $path === '/api/pvp/challenge') {
        $user = require_auth();
        $in   = json_in();
        $r    = pvp_challenge((int)$user['id'], (int)($in['target_id'] ?? $in['tid'] ?? 0));
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'] ?? '挑战失败', 400);
        }
        json_out($r);
    }

    // 结算战报（需登录）：body = {"challenge_id":..,"win":bool,"rounds":[...]}
    if ($method === 'POST' && $path === '/api/pvp/settle') {
        $user = require_auth();
        $in   = json_in();
        $r    = pvp_settle((int)$user['id'], (int)($in['challenge_id'] ?? 0), (bool)($in['win'] ?? false), $in['rounds'] ?? null);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'] ?? '结算失败', 400);
        }
        json_out($r);
    }

    // 举报战报（需登录）：body = {"log_id":..}，只能由对局双方举报
    if ($method === 'POST' && $path === '/api/pvp/report') {
        $user = require_auth();
        $in   = json_in();
        $r    = pvp_report((int)$user['id'], (int)($in['log_id'] ?? 0));
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'] ?? '举报失败', 400);
        }
        json_out($r);
    }

    // 聊天：发送（需登录，user_id 取自 token）
    if ($method === 'POST' && preg_match('#^/api/chat/(world|faction|guild)$#', $path, $m)) {
        $user = require_auth();
        $in   = json_in();
        $r    = chat_send((int)$user['id'], $m[1], $in['content'] ?? '');
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 聊天：拉取（需登录）
    if ($method === 'GET' && preg_match('#^/api/chat/(world|faction|guild)$#', $path, $m)) {
        $user = require_auth();
        $r    = chat_list((int)$user['id'], $m[1], $_GET['after_id'] ?? 0);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 宗门：创建（需登录）
    if ($method === 'POST' && $path === '/api/guilds') {
        $user = require_auth(); $in = json_in();
        $r = guild_create((int)$user['id'], $in['name'] ?? '');
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 宗门：按名搜索（需登录）
    if ($method === 'GET' && $path === '/api/guilds') {
        require_auth();
        json_out(guild_search((string)($_GET['name'] ?? '')));
    }
    // 宗门：我的宗门（需登录）
    if ($method === 'GET' && $path === '/api/guilds/mine') {
        $user = require_auth();
        $r = guild_info((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], $r['err'] === 'NO_GUILD' ? 404 : 400); }
        json_out($r);
    }
    // 宗门：退出（需登录；宗主须先转让）
    if ($method === 'POST' && $path === '/api/guilds/leave') {
        $user = require_auth();
        $r = guild_leave((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 宗门：捐献（需登录）
    if ($method === 'POST' && $path === '/api/guilds/donate') {
        $user = require_auth(); $in = json_in();
        $r = guild_donate((int)$user['id'], $in['stones'] ?? null);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 宗门：踢人（需登录）
    if ($method === 'POST' && $path === '/api/guilds/kick') {
        $user = require_auth(); $in = json_in();
        $r = guild_kick((int)$user['id'], (int)($in['target_id'] ?? 0));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 宗门：任命（需登录）
    if ($method === 'POST' && $path === '/api/guilds/promote') {
        $user = require_auth(); $in = json_in();
        $r = guild_promote((int)$user['id'], (int)($in['target_id'] ?? 0), $in['role'] ?? '');
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 宗门：转让宗主（需登录）
    if ($method === 'POST' && $path === '/api/guilds/transfer') {
        $user = require_auth(); $in = json_in();
        $r = guild_transfer((int)$user['id'], (int)($in['target_id'] ?? 0));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 宗门：加入（需登录）
    if ($method === 'POST' && preg_match('#^/api/guilds/(\\d+)/join$#', $path, $m)) {
        $user = require_auth();
        $r = guild_join((int)$user['id'], (int)$m[1]);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 签到：签到（需登录）
    if ($method === 'POST' && $path === '/api/signin') {
        $user = require_auth();
        $r = signin_do((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // 签到：状态（需登录）
    if ($method === 'GET' && $path === '/api/signin/status') {
        $user = require_auth();
        json_out(signin_status((int)$user['id']));
    }
    // 成就：领取（需登录）
    if ($method === 'POST' && preg_match('#^/api/achieve/([a-z0-9_]+)/claim$#', $path, $m)) {
        $user = require_auth();
        $r = achieve_claim((int)$user['id'], $m[1]);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], $r['err'] === 'UNKNOWN_ACHIEVE' ? 404 : 400); }
        json_out($r);
    }
    // 成就：已领取列表（需登录）
    if ($method === 'GET' && $path === '/api/achieve/claimed') {
        $user = require_auth();
        json_out(achieve_claimed((int)$user['id']));
    }

    // P8 世界 Boss: 状态 / 贡献榜 / 行动 (需登录)
    if ($method === 'GET' && $path === '/api/wboss/status') {
        $user = require_auth();
        json_out(wboss_status((int)$user['id']));
    }
    if ($method === 'GET' && $path === '/api/wboss/board') {
        $user = require_auth();
        json_out(wboss_board((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/wboss/act') {
        $user = require_auth();
        $in = json_in();
        $r = wboss_act((int)$user['id'], (string)($in['action'] ?? ''));
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    // P8 拍卖行: 上架 / 浏览 / 出价 / 撤单 / 领取 / 结算 (需登录)
    if ($method === 'POST' && $path === '/api/auctions') {
        $user = require_auth();
        $in = json_in();
        $r = auc_list_item((int)$user['id'], $in['item_id'] ?? null, $in['start_price'] ?? null);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    if ($method === 'GET' && $path === '/api/auctions') {
        $user = require_auth();
        json_out(auc_browse($_GET, (int)$user['id']));
    }
    if ($method === 'POST' && preg_match('#^/api/auctions/(\d+)/bid$#', $path, $m)) {
        $user = require_auth();
        $in = json_in();
        $r = auc_bid((int)$user['id'], (int)$m[1], $in['amount'] ?? null);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    if ($method === 'POST' && preg_match('#^/api/auctions/(\d+)/cancel$#', $path, $m)) {
        $user = require_auth();
        $r = auc_cancel((int)$user['id'], (int)$m[1]);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    if ($method === 'POST' && preg_match('#^/api/auctions/(\d+)/claim$#', $path, $m)) {
        $user = require_auth();
        $r = auc_claim((int)$user['id'], (int)$m[1]);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    if ($method === 'POST' && preg_match('#^/api/auctions/(\d+)/settle$#', $path, $m)) {
        $user = require_auth();
        $r = auc_settle((int)$user['id'], (int)$m[1]);
        if (!$r['ok']) {
            json_err($r['err'], $r['msg'], $r['err'] === 'SERVER_ERROR' ? 500 : 400);
        }
        json_out($r);
    }
    // P8 洞府: 状态 / 开辟 / 升级 / 播种 / 采药 / 拜访 / 留言 / 收件箱 (需登录)
    if ($method === 'GET' && $path === '/api/cave/status') {
        $user = require_auth();
        json_out(cave_status((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/cave/open') {
        $user = require_auth();
        $r = cave_open((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/cave/upgrade') {
        $user = require_auth(); $in = json_in();
        $r = cave_upgrade((int)$user['id'], (string)($in['line'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/cave/sow') {
        $user = require_auth(); $in = json_in();
        $r = cave_sow((int)$user['id'], (int)($in['plot'] ?? -1), (string)($in['seed'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/cave/harvest') {
        $user = require_auth(); $in = json_in();
        $r = cave_harvest((int)$user['id'], (int)($in['plot'] ?? -1));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'GET' && $path === '/api/cave/visit') {
        $user = require_auth();
        $r = cave_visit((int)$user['id'], (int)($_GET['uid'] ?? 0), (string)($_GET['name'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], $r['err'] === 'NOT_FOUND' ? 404 : 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/cave/message') {
        $user = require_auth(); $in = json_in();
        $r = cave_message_send((int)$user['id'], (int)($in['target_id'] ?? 0), (string)($in['target_name'] ?? ''), (string)($in['content'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'GET' && $path === '/api/cave/messages') {
        $user = require_auth();
        json_out(cave_messages((int)$user['id']));
    }
    // P8 钓鱼: 状态 / 抛竿 / 提竿 / 升竿 (需登录)
    if ($method === 'GET' && $path === '/api/fishing/status') {
        $user = require_auth();
        json_out(fish_status((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/fishing/cast') {
        $user = require_auth(); $in = json_in();
        $r = fish_cast((int)$user['id'], (string)($in['bait'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/fishing/collect') {
        $user = require_auth();
        $r = fish_collect((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/fishing/upgrade') {
        $user = require_auth();
        $r = fish_upgrade((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // P8 宗门悬赏+宝库 (需登录)
    if ($method === 'GET' && $path === '/api/guildquests') {
        $user = require_auth();
        json_out(guildquest_list((int)$user['id']));
    }
    if ($method === 'POST' && preg_match('#^/api/guildquests/([a-z0-9_]+)/claim$#', $path, $m)) {
        $user = require_auth();
        $r = guildquest_claim((int)$user['id'], $m[1]);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'GET' && $path === '/api/guildquest/shop') {
        $user = require_auth();
        json_out(guildquest_shop_list((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/guildquest/shop/buy') {
        $user = require_auth(); $in = json_in();
        $r = guildquest_shop_buy((int)$user['id'], (string)($in['item_id'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // P8 深度闭关 (需登录)
    if ($method === 'POST' && $path === '/api/seclusion/start') {
        $user = require_auth(); $in = json_in();
        $r = seclusion_start((int)$user['id'], $in['hours'] ?? null);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'GET' && $path === '/api/seclusion/status') {
        $user = require_auth();
        json_out(seclusion_status((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/seclusion/settle') {
        $user = require_auth();
        $r = seclusion_settle((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/seclusion/exit') {
        $user = require_auth();
        $r = seclusion_exit((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // Year1 灵根 B1：状态 / 测灵 / 弃选 / 选根 / 引气 / 淬灵（需登录）
    if ($method === 'GET' && $path === '/api/linggen/status') {
        $user = require_auth();
        json_out(linggen_status((int)$user['id']));
    }
    // Year1 灵根 B2：系数与总开关状态下发（客户端 T3/同气感知关停用）
    if ($method === 'GET' && $path === '/api/linggen/fx') {
        $user = require_auth();
        json_out(linggen_fx((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/linggen/draw') {
        $user = require_auth();
        $r = linggen_draw((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/abandon') {
        $user = require_auth();
        $r = linggen_abandon((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/pick') {
        $user = require_auth(); $in = json_in();
        $r = linggen_pick((int)$user['id'], $in['idx'] ?? 0);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/yinqi') {
        $user = require_auth();
        $r = linggen_yinqi((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/cui') {
        $user = require_auth();
        $r = linggen_cui((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // Year1 灵根 B3 后期线：变异觉醒 / 问灵（掷+锁）/ 归一 / 洗灵（确认+锁）/ 工艺计数（需登录）
    if ($method === 'POST' && $path === '/api/linggen/bianyi') {
        $user = require_auth(); $in = json_in();
        $r = linggen_bianyi((int)$user['id'], !empty($in['confirm']));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/wen_draw') {
        $user = require_auth();
        $r = linggen_wen_draw((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/wen_pick') {
        $user = require_auth(); $in = json_in();
        $r = linggen_wen_pick((int)$user['id'], $in['idx'] ?? 0);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/guiyi') {
        $user = require_auth(); $in = json_in();
        $r = linggen_guiyi((int)$user['id'], (string)($in['src'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/wash') {
        $user = require_auth(); $in = json_in();
        $r = linggen_wash((int)$user['id'], !empty($in['confirm']));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/wash_pick') {
        $user = require_auth(); $in = json_in();
        $r = linggen_wash_pick((int)$user['id'], $in['idx'] ?? 0);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/linggen/gong') {
        $user = require_auth(); $in = json_in();
        $r = linggen_gong((int)$user['id'], (string)($in['line'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // Year1 章节剧情链 P1：面板 / 投递检查 / 回看 / 断点 / 寻NPC / 事件上报（需登录）
    if ($method === 'GET' && $path === '/api/chapter/status') {
        $user = require_auth();
        json_out(chapter_status((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/chapter/check') {
        $user = require_auth();
        json_out(chapter_check((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/chapter/open') {
        $user = require_auth(); $in = json_in();
        $r = chapter_open((int)$user['id'], (string)($in['id'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/chapter/advance') {
        $user = require_auth(); $in = json_in();
        $r = chapter_advance((int)$user['id'], (string)($in['id'] ?? ''), $in['pos'] ?? 0);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/chapter/talk') {
        $user = require_auth(); $in = json_in();
        $r = chapter_talk((int)$user['id'], (string)($in['npc'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/chapter/event') {
        $user = require_auth(); $in = json_in();
        $r = chapter_event((int)$user['id'], (string)($in['type'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // Year1 章节 P2：pay_stone 落点付费（需登录）
    if ($method === 'POST' && $path === '/api/chapter/pay') {
        $user = require_auth();
        $r = chapter_pay((int)$user['id']);
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // P8 灵兽深线 (需登录)
    if ($method === 'GET' && $path === '/api/petdeep/status') {
        $user = require_auth();
        json_out(petdeep_status((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/petdeep/interact') {
        $user = require_auth(); $in = json_in();
        try { json_out(petdeep_interact((int)$user['id'], $in['beast_idx'] ?? -1, $in['kind'] ?? '')); }
        catch (PetDeepFlowEx $e) { json_err($e->pErr, $e->getMessage(), 400); }
    }
    if ($method === 'POST' && $path === '/api/petdeep/foster/start') {
        $user = require_auth(); $in = json_in();
        try { json_out(petdeep_foster_start((int)$user['id'], $in['beast_idx'] ?? -1, $in['tier'] ?? -1)); }
        catch (PetDeepFlowEx $e) { json_err($e->pErr, $e->getMessage(), 400); }
    }
    if ($method === 'POST' && $path === '/api/petdeep/foster/recall') {
        $user = require_auth(); $in = json_in();
        try { json_out(petdeep_foster_recall((int)$user['id'], $in['beast_idx'] ?? -1)); }
        catch (PetDeepFlowEx $e) { json_err($e->pErr, $e->getMessage(), 400); }
    }
    if ($method === 'POST' && $path === '/api/petdeep/foster/claim') {
        $user = require_auth(); $in = json_in();
        try { json_out(petdeep_foster_claim((int)$user['id'], $in['beast_idx'] ?? -1)); }
        catch (PetDeepFlowEx $e) { json_err($e->pErr, $e->getMessage(), 400); }
    }
    if ($method === 'POST' && $path === '/api/petdeep/star') {
        $user = require_auth(); $in = json_in();
        try { json_out(petdeep_star((int)$user['id'], $in['beast_idx'] ?? -1)); }
        catch (PetDeepFlowEx $e) { json_err($e->pErr, $e->getMessage(), 400); }
    }
    // P8 突破风险 (需登录)
    if ($method === 'GET' && $path === '/api/breakrisk/status') {
        $user = require_auth();
        json_out(breakrisk_status((int)$user['id']));
    }
    if ($method === 'POST' && $path === '/api/breakrisk/fail') {
        $user = require_auth(); $in = json_in();
        try { json_out(breakrisk_fail((int)$user['id'], $in['client_key'] ?? '')); }
        catch (BreakRiskFlowEx $e) { json_err($e->bErr, $e->getMessage(), 400); }
    }
    // P10 突破服务端掷骰（唯一入口；旧 fail 已废弃，见 breakrisk_fail）
    if ($method === 'POST' && $path === '/api/breakrisk/attempt') {
        $user = require_auth(); $in = json_in();
        try { json_out(breakrisk_attempt((int)$user['id'], $in['bonus'] ?? false, $in['client_key'] ?? '')); }
        catch (BreakRiskFlowEx $e) { json_err($e->bErr, $e->getMessage(), 400); }
    }
    if ($method === 'POST' && $path === '/api/breakrisk/cure') {
        $user = require_auth(); $in = json_in();
        try { json_out(breakrisk_cure((int)$user['id'], $in['kind'] ?? '')); }
        catch (BreakRiskFlowEx $e) { json_err($e->bErr, $e->getMessage(), 400); }
    }
    // P8 副本抉择: 提交 (需登录; 倍率与风险服务端算, 客户端 mult/risk 忽略)
    // 注意: ALREADY_CHOSEN 必须原样 json_out (带原 pick/mult/risk), 不能走 json_err, 否则统一错误格式会丢掉原记录.
    if ($method === 'POST' && $path === '/api/dungeonchoice') {
        $user = require_auth(); $in = json_in();
        $r = dungeonchoice_submit((int)$user['id'], $in);
        if (!$r['ok'] && $r['err'] === 'ALREADY_CHOSEN') { json_out($r, 409); }
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 400); }
        json_out($r);
    }
    // P8 副本抉择: 核验读取 (需登录, 只返回本人记录)
    if ($method === 'GET' && $path === '/api/dungeonchoice') {
        $user = require_auth();
        $r = dungeonchoice_get((int)$user['id'], (string)($_GET['run_id'] ?? ''));
        if (!$r['ok']) { json_err($r['err'], $r['msg'], 404); }
        json_out($r);
    }
    // P12 坐骑 + 经脉（服务端判定；函数返回 ok/err 数组，路由统一转 json）
    if ($method === 'GET' && $path === '/api/p12/status') {
        $user = require_auth();
        $r = p12_status((int)$user['id']);
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/p12/accrue') {
        $user = require_auth();
        $r = p12_status((int)$user['id']);
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/p12/saddle/grant') {
        $user = require_auth();
        $r = p12_saddle_grant((int)$user['id']);
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/p12/saddle/feed') {
        $user = require_auth(); $in = json_in();
        $r = p12_saddle_feed((int)$user['id'], $in['tier'] ?? 0, $in['count'] ?? 1);
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/p12/saddle/advance') {
        $user = require_auth(); $in = json_in();
        $r = p12_saddle_advance((int)$user['id'], $in['client_key'] ?? '');
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/p12/saddle/toggle') {
        $user = require_auth(); $in = json_in();
        $r = p12_saddle_toggle((int)$user['id'], $in['active'] ?? true);
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/p12/saddle/egg/open') {
        $user = require_auth(); $in = json_in();
        $r = p12_saddle_egg_open((int)$user['id'], $in['choice'] ?? -1);
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/p12/shop/buy') {
        $user = require_auth(); $in = json_in();
        $r = p12_shop_buy((int)$user['id'], $in['kind'] ?? '', $in['tier'] ?? 0, $in['count'] ?? 1);
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    if ($method === 'POST' && $path === '/api/p12/meridian/open') {
        $user = require_auth(); $in = json_in();
        $r = p12_meridian_open((int)$user['id'], $in['meridian'] ?? -1, $in['hole'] ?? -1);
        if (!$r['ok']) json_err($r['err'], $r['msg'], 400);
        json_out($r);
    }
    // 健康检查（不需登录）
    if ($method === 'GET' && ($path === '/api/ping' || $path === '/')) {
        json_out(['ok' => true, 'service' => 'fanren2-server', 'v' => 1]);
    }

    json_err('NOT_FOUND', '接口不存在', 404);
} catch (Throwable $e) {
    // 兜底：不把堆栈吐给客户端
    error_log('[fanren2] ' . $e->getMessage());
    json_err('SERVER_ERROR', '服务端内部错误', 500);
}
