<?php
/**
 * 凡人修真2 · P8 宗门悬赏 + 宗门宝库服务端
 * 路由（见 WIRING.md，由 coordinator 接入 public/index.php）：
 *   GET  /api/guildquests          当日悬赏列表（含进度/已领态）
 *   POST /api/guildquests/:id/claim 领取悬赏奖励（宗门贡献）
 *   GET  /api/guildquest/shop      宝库列表（含今日已购数/我的贡献）
 *   POST /api/guildquest/shop/buy  兑换（扣宗门贡献，奖励写服务端存档）
 * 规矩：
 * - 无宗门：全部接口 NO_GUILD（客户端隐藏只是展示层，服务端是硬门禁）。
 * - 完成条件全部服务端核验，不信任客户端上报：斗法查 pvp_log、签到查 sign_ins、
 *   宗门发言查 chat_msgs；捐献/击杀/交易用“当日首次打开悬赏时的服务端快照”作
 *   基线，进度 = 当前服务端值 - 基线（快照前已完成的不计入，防上线即白领）。
 * - 悬赏奖励只加 guild_members.contributed（个人宗门贡献），不加 guilds.funds，
 *   不推宗门升级；宝库兑换只扣 contributed。复用宗门贡献体系，不另起货币。
 * - 领取幂等：claimed=1 后重复领取返回 ALREADY_CLAIMED，不再发奖励。
 * - 兑换限购：guildquest_shop_log 按（用户, 记账键, 物品）记账，事务内校验；
 *   除秘境令（token_1）按自然周记账外，其余商品按日记账（见 gq_limit_key）。
 * - 限流：同一用户同一动作每分钟 ≤30 次（guildquest_rate 表，事务内记账）。
 * - 存档读写用本文件自带的 gq_get_blob / gq_put_blob（直读 saves 表），不依赖
 *   其他模块的加载顺序；奖励写档时 version+1，与邮件领取保持一致。
 */
declare(strict_types=1);

/** 悬赏池（8 个，每日轮换取连续 4 个；名称/数值均为本游戏已有体系内新写） */
const GQ_QUEST_POOL = [
    ['id' => 'donate_100', 'kind' => 'donate', 'name' => '宗门捐献·小', 'need' => 100, 'reward' => 10, 'desc' => '当日向宗门捐献 100 灵石'],
    ['id' => 'donate_500', 'kind' => 'donate', 'name' => '宗门捐献·大', 'need' => 500, 'reward' => 40, 'desc' => '当日向宗门捐献 500 灵石'],
    ['id' => 'pvp_1',      'kind' => 'pvp',    'name' => '斗法初试',     'need' => 1,   'reward' => 15, 'desc' => '当日完成 1 场斗法'],
    ['id' => 'pvp_3',      'kind' => 'pvp',    'name' => '斗法连捷',     'need' => 3,   'reward' => 35, 'desc' => '当日完成 3 场斗法'],
    ['id' => 'kills_50',   'kind' => 'kills',  'name' => '斩妖五十',     'need' => 50,  'reward' => 20, 'desc' => '当日累计击杀 50 只妖兽'],
    ['id' => 'trade_1',    'kind' => 'trade',  'name' => '初涉商海',     'need' => 1,   'reward' => 15, 'desc' => '当日交易行成功卖出 1 笔'],
    ['id' => 'signin_1',   'kind' => 'signin', 'name' => '晨钟暮鼓',     'need' => 1,   'reward' => 10, 'desc' => '当日完成每日签到'],
    ['id' => 'chat_1',     'kind' => 'chat',   'name' => '宗门畅谈',     'need' => 1,   'reward' => 10, 'desc' => '当日于宗门频道发言 1 条'],
];

/** 宝库商品：price = 宗门贡献；grant 键与存档字段对应（stones/pills/tokens/fate 为顶层，resources.* 为嵌套） */
const GQ_SHOP_ITEMS = [
    ['id' => 'pill_1',   'name' => '突破丹',   'price' => 20, 'limit' => 3, 'grant' => ['pills' => 1],              'desc' => '突破丹 ×1'],
    ['id' => 'token_1',  'name' => '秘境令',   'price' => 50, 'limit' => 2, 'period' => 'week', 'grant' => ['tokens' => 1], 'desc' => '秘境令 ×1'],
    ['id' => 'meridian', 'name' => '通脉灵息', 'price' => 30, 'limit' => 3, 'grant' => ['resources.meridian' => 10], 'desc' => '通脉灵息 ×10'],
    ['id' => 'stones',   'name' => '灵石袋',   'price' => 40, 'limit' => 2, 'grant' => ['stones' => 500],           'desc' => '灵石 ×500'],
    ['id' => 'fate_2',   'name' => '气运符',   'price' => 120, 'limit' => 1, 'grant' => ['fate' => 2],              'desc' => '气运 ×2'],
];

class GuildQuestFlowEx extends Exception
{
    public string $qErr;
    public function __construct(string $err, string $msg)
    {
        $this->qErr = $err;
        parent::__construct($msg);
    }
}
function gq_fail(string $err, string $msg): void
{
    throw new GuildQuestFlowEx($err, $msg);
}

/** 我的宗门成员行（无则 null；不依赖 api_guild.php 的加载顺序） */
function gq_my_member($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT * FROM guild_members WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $m = $st->fetch();
    return $m ?: null;
}

/** 当日悬赏：按服务端日期取连续 4 个（8 选 4 轮换，全服同日同单） */
function gq_daily_quests(): array
{
    $pool = GQ_QUEST_POOL;
    $n = count($pool);
    $start = (int)(floor(time() / 86400) % $n);
    $out = [];
    for ($i = 0; $i < 4; $i++) {
        $out[] = $pool[($start + $i) % $n];
    }
    return $out;
}

function gq_shop_def(string $id): ?array
{
    foreach (GQ_SHOP_ITEMS as $it) {
        if ($it['id'] === $id) {
            return $it;
        }
    }
    return null;
}

/**
 * 宝库限购记账键（P9 第 9 项③）：默认当日日期 Y-m-d；period=week 的商品
 * （目前仅 token_1 秘境令）用所在自然周的周一日期作键，周一 00:00 起算、
 * 下周一 00:00 前同一键，跨周自动清零。复用 guildquest_shop_log.day 列
 * （CHAR(10)，周一日期格式与原日键一致，无需改表；切换后首周旧日记账
 * 不计入新周键，相当于新周重新起算）。
 */
function gq_limit_key(array $item, string $day): string
{
    if (($item['period'] ?? 'day') === 'week') {
        return date('Y-m-d', strtotime('monday this week', strtotime($day)));
    }
    return $day;
}

/** 服务端存档读写（直读 saves 表；失败返回 null） */
function gq_get_blob($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}
function gq_put_blob($pdo, int $uid, array $blob): void
{
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, version = version + 1, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}

/** 限流：同一用户同一动作每分钟 ≤30 次；独立事务记账（主事务回滚不抹掉计数）。
 *  P10 fail-closed：记账出错（含表缺失）时拒绝，不放行。调用方须在主事务开始前调用。 */
function gq_rate_check($pdo, int $uid, string $action): bool
{
    try {
        $minute = (int)(floor(time() / 60));
        db_begin_write();
        try {
            $st = $pdo->prepare('SELECT count FROM guildquest_rate WHERE user_id = ? AND action = ? AND minute = ? LIMIT 1');
            $st->execute([$uid, $action, $minute]);
            $r = $st->fetch();
            if ($r && (int)$r['count'] >= 30) {
                db_rollback();
                return false;
            }
            if ($r) {
                $st = $pdo->prepare('UPDATE guildquest_rate SET count = count + 1 WHERE user_id = ? AND action = ? AND minute = ?');
                $st->execute([$uid, $action, $minute]);
            } else {
                $st = $pdo->prepare('INSERT INTO guildquest_rate (user_id, action, minute, count) VALUES (?, ?, ?, 1)');
                $st->execute([$uid, $action, $minute]);
            }
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        return true;
    } catch (Throwable $e) {
        // P10 fail-closed：限流记账本身出错时拒绝（不再放行），并记日志。
        error_log('[fanren2] gq_rate_check: ' . $e->getMessage());
        if (function_exists('ac_log')) {
            ac_log($uid, 'GQ_RATE_ERROR', ['action' => $action]);
        }
        return false;
    }
}

/** 服务端存量击杀（ac_hb.kills，心跳校验后的服务端基线；表缺失/无行时为 0） */
function gq_hb_kills($pdo, int $uid): int
{
    try {
        $st = $pdo->prepare('SELECT kills FROM ac_hb WHERE user_id = ? LIMIT 1');
        $st->execute([$uid]);
        $r = $st->fetch();
        return $r ? (int)$r['kills'] : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 服务端卖出笔数（只计卖出侧）：trades status='sold' 的卖家单数，
 * 加 trade_settle 中未对应到 sold 单的正向卖出流水（同一笔卖出在两表各记一笔，
 * 按去重后的笔数计，避免一笔算两笔）。买入侧不计（trades 表尚无 buyer_id/sold_at 列）。
 */
function gq_server_trade_count($pdo, int $uid): int
{
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM trades WHERE seller_id = ? AND status = 'sold'");
        $st->execute([$uid]);
        $sold = (int)$st->fetchColumn();
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM trade_settle WHERE user_id = ? AND amount > 0 ' .
            "AND trade_id NOT IN (SELECT id FROM trades WHERE seller_id = ? AND status = 'sold')"
        );
        $st->execute([$uid, $uid]);
        return $sold + (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** 快照基线：捐献用 contributed，击杀用 ac_hb 服务端存量，交易用服务端卖出笔数（均在首次打开当日悬赏时快照） */
function gq_baseline($pdo, int $uid, array $quest, array $member, ?array $blob): int
{
    switch ($quest['kind']) {
        case 'donate':
            return (int)$member['contributed'];
        case 'kills':
            return gq_hb_kills($pdo, $uid);
        case 'trade':
            return gq_server_trade_count($pdo, $uid);
        default:
            return 0;
    }
}

/** 当日已领的捐献类奖励合计（捐献进度需剔除奖励本身造成的 contributed 增长） */
function gq_claimed_donate_rewards($pdo, int $uid, string $day): int
{
    try {
        $st = $pdo->prepare('SELECT reward FROM guildquest_progress WHERE user_id = ? AND day = ? AND claimed = 1 AND kind = ?');
        $st->execute([$uid, $day, 'donate']);
        $sum = 0;
        foreach ($st->fetchAll() as $r) {
            $sum += (int)$r['reward'];
        }
        return $sum;
    } catch (Throwable $e) {
        return 0;
    }
}

/** 服务端核验某一悬赏的当前进度（权威来源，全部为服务端表/服务端存档） */
function gq_progress($pdo, int $uid, array $quest, array $row, array $member, ?array $blob, string $day): int
{
    $dayStart = strtotime($day . ' 00:00:00');
    switch ($quest['kind']) {
        case 'donate':
            $cur = (int)$member['contributed'] - gq_claimed_donate_rewards($pdo, $uid, $day);
            return max(0, $cur - (int)$row['baseline']);
        case 'kills':
            return max(0, gq_hb_kills($pdo, $uid) - (int)$row['baseline']);
        case 'trade':
            return max(0, gq_server_trade_count($pdo, $uid) - (int)$row['baseline']);
        case 'pvp':
            try {
                $st = $pdo->prepare('SELECT COUNT(*) FROM pvp_log WHERE attacker_id = ? AND created_at >= ?');
                $st->execute([$uid, $dayStart]);
                return (int)$st->fetchColumn();
            } catch (Throwable $e) {
                return 0;
            }
        case 'signin':
            try {
                $st = $pdo->prepare('SELECT last_day FROM sign_ins WHERE user_id = ? LIMIT 1');
                $st->execute([$uid]);
                $r = $st->fetch();
                return ($r && $r['last_day'] === $day) ? 1 : 0;
            } catch (Throwable $e) {
                return 0;
            }
        case 'chat':
            try {
                $st = $pdo->prepare("SELECT COUNT(*) FROM chat_msgs WHERE user_id = ? AND channel = 'guild' AND created_at >= ?");
                $st->execute([$uid, $dayStart]);
                return (int)$st->fetchColumn();
            } catch (Throwable $e) {
                return 0;
            }
        default:
            return 0;
    }
}

/** 首次打开当日悬赏时建进度行（写基线；已存在的不覆盖） */
function gq_ensure_rows($pdo, int $uid, string $day, array $quests, array $member, ?array $blob): array
{
    $rows = [];
    foreach ($quests as $q) {
        $st = $pdo->prepare('SELECT * FROM guildquest_progress WHERE user_id = ? AND day = ? AND quest_id = ? LIMIT 1');
        $st->execute([$uid, $day, $q['id']]);
        $row = $st->fetch();
        if (!$row) {
            $st = $pdo->prepare(
                'INSERT INTO guildquest_progress (user_id, day, quest_id, kind, baseline, reward, progress, claimed, updated_at) ' .
                'VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?)'
            );
            $st->execute([$uid, $day, $q['id'], $q['kind'], gq_baseline($pdo, $uid, $q, $member, $blob), (int)$q['reward'], time()]);
            $row = ['user_id' => $uid, 'day' => $day, 'quest_id' => $q['id'], 'kind' => $q['kind'],
                'baseline' => gq_baseline($pdo, $uid, $q, $member, $blob), 'reward' => (int)$q['reward'], 'progress' => 0, 'claimed' => 0];
        }
        $rows[$q['id']] = $row;
    }
    return $rows;
}

/** GET /api/guildquests */
function guildquest_list(int $uid): array
{
    try {
        $pdo = db();
        $member = gq_my_member($pdo, $uid);
        if (!$member) {
            gq_fail('NO_GUILD', '尚未加入任何宗门');
        }
        $day = date('Y-m-d');
        $quests = gq_daily_quests();
        $blob = gq_get_blob($pdo, $uid);
        db_begin_write();
        try {
            $rows = gq_ensure_rows($pdo, $uid, $day, $quests, $member, $blob);
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        $out = [];
        foreach ($quests as $q) {
            $row = $rows[$q['id']];
            $prog = gq_progress($pdo, $uid, $q, $row, $member, $blob, $day);
            $out[] = [
                'id' => $q['id'], 'name' => $q['name'], 'desc' => $q['desc'],
                'need' => (int)$q['need'], 'progress' => $prog, 'reward' => (int)$q['reward'],
                'claimed' => ((int)$row['claimed'] === 1),
                'done' => $prog >= (int)$q['need'],
            ];
        }
        return ['ok' => true, 'day' => $day, 'contributed' => (int)$member['contributed'], 'quests' => $out];
    } catch (GuildQuestFlowEx $e) {
        return ['ok' => false, 'err' => $e->qErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guildquest_list: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** POST /api/guildquests/:id/claim */
function guildquest_claim(int $uid, string $qid): array
{
    try {
        $pdo = db();
        $member = gq_my_member($pdo, $uid);
        if (!$member) {
            gq_fail('NO_GUILD', '尚未加入任何宗门');
        }
        $day = date('Y-m-d');
        $quests = gq_daily_quests();
        $quest = null;
        foreach ($quests as $q) {
            if ($q['id'] === $qid) {
                $quest = $q;
                break;
            }
        }
        if (!$quest) {
            gq_fail('QUEST_NOT_TODAY', '该悬赏不在今日轮换中');
        }
        $blob = gq_get_blob($pdo, $uid);
        if (!gq_rate_check($pdo, $uid, 'claim')) {
            gq_fail('RATE_LIMITED', '操作过于频繁，请稍后再试');
        }
        db_begin_write();
        try {
            $rows = gq_ensure_rows($pdo, $uid, $day, $quests, $member, $blob);
            $row = $rows[$qid];
            if ((int)$row['claimed'] === 1) {
                db_rollback();
                gq_fail('ALREADY_CLAIMED', '该悬赏奖励已领取');
            }
            $prog = gq_progress($pdo, $uid, $quest, $row, $member, $blob, $day);
            if ($prog < (int)$quest['need']) {
                db_rollback();
                gq_fail('COND_NOT_MET', '条件未达成（进度 ' . $prog . '/' . $quest['need'] . '）');
            }
            $st = $pdo->prepare('UPDATE guildquest_progress SET progress = ?, claimed = 1, updated_at = ? WHERE user_id = ? AND day = ? AND quest_id = ?');
            $st->execute([$prog, time(), $uid, $day, $qid]);
            $st = $pdo->prepare('UPDATE guild_members SET contributed = contributed + ? WHERE user_id = ?');
            $st->execute([(int)$quest['reward'], $uid]);
            db_commit();
        } catch (GuildQuestFlowEx $e) {
            throw $e;
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        if (function_exists('ac_log')) {
            ac_log($uid, 'GUILDQUEST_CLAIM', ['quest_id' => $qid, 'reward' => (int)$quest['reward']]);
        }
        return ['ok' => true, 'quest_id' => $qid, 'reward' => (int)$quest['reward'],
            'contributed' => (int)$member['contributed'] + (int)$quest['reward']];
    } catch (GuildQuestFlowEx $e) {
        return ['ok' => false, 'err' => $e->qErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guildquest_claim: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** GET /api/guildquest/shop */
function guildquest_shop_list(int $uid): array
{
    try {
        $pdo = db();
        $member = gq_my_member($pdo, $uid);
        if (!$member) {
            gq_fail('NO_GUILD', '尚未加入任何宗门');
        }
        $day = date('Y-m-d');
        $out = [];
        foreach (GQ_SHOP_ITEMS as $it) {
            $key = gq_limit_key($it, $day);
            $st = $pdo->prepare('SELECT count FROM guildquest_shop_log WHERE user_id = ? AND day = ? AND item_id = ? LIMIT 1');
            $st->execute([$uid, $key, $it['id']]);
            $r = $st->fetch();
            $out[] = [
                'id' => $it['id'], 'name' => $it['name'], 'desc' => $it['desc'],
                'price' => (int)$it['price'], 'limit' => (int)$it['limit'],
                'period' => (string)($it['period'] ?? 'day'),
                'bought' => $r ? (int)$r['count'] : 0,
            ];
        }
        return ['ok' => true, 'day' => $day, 'contributed' => (int)$member['contributed'], 'items' => $out];
    } catch (GuildQuestFlowEx $e) {
        return ['ok' => false, 'err' => $e->qErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guildquest_shop_list: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** POST /api/guildquest/shop/buy {item_id} */
function guildquest_shop_buy(int $uid, string $itemId): array
{
    try {
        $pdo = db();
        $member = gq_my_member($pdo, $uid);
        if (!$member) {
            gq_fail('NO_GUILD', '尚未加入任何宗门');
        }
        $item = gq_shop_def($itemId);
        if (!$item) {
            gq_fail('ITEM_NOT_FOUND', '宝库商品不存在');
        }
        if ((int)$member['contributed'] < (int)$item['price']) {
            gq_fail('NO_CONTRIB', '宗门贡献不足（需 ' . $item['price'] . '）');
        }
        $blob = gq_get_blob($pdo, $uid);
        if ($blob === null) {
            gq_fail('NO_SAVE', '请先同步一次存档再兑换');
        }
        $day = date('Y-m-d');
        if (!gq_rate_check($pdo, $uid, 'buy')) {
            gq_fail('RATE_LIMITED', '操作过于频繁，请稍后再试');
        }
        $logDay = gq_limit_key($item, $day);
        db_begin_write();
        try {
            $st = $pdo->prepare('SELECT count FROM guildquest_shop_log WHERE user_id = ? AND day = ? AND item_id = ? LIMIT 1');
            $st->execute([$uid, $logDay, $itemId]);
            $r = $st->fetch();
            $bought = $r ? (int)$r['count'] : 0;
            if ($bought >= (int)$item['limit']) {
                db_rollback();
                gq_fail('DAILY_LIMIT', ($item['period'] ?? 'day') === 'week' ? '该商品本周限购已满' : '该商品今日限购已满');
            }
            // 事务内重读贡献（防并发双扣）
            $st = $pdo->prepare('SELECT contributed FROM guild_members WHERE user_id = ? LIMIT 1');
            $st->execute([$uid]);
            $cur = $st->fetch();
            if (!$cur || (int)$cur['contributed'] < (int)$item['price']) {
                db_rollback();
                gq_fail('NO_CONTRIB', '宗门贡献不足');
            }
            $st = $pdo->prepare('UPDATE guild_members SET contributed = contributed - ? WHERE user_id = ?');
            $st->execute([(int)$item['price'], $uid]);
            if ($r) {
                $st = $pdo->prepare('UPDATE guildquest_shop_log SET count = count + 1 WHERE user_id = ? AND day = ? AND item_id = ?');
                $st->execute([$uid, $logDay, $itemId]);
            } else {
                $st = $pdo->prepare('INSERT INTO guildquest_shop_log (user_id, day, item_id, count) VALUES (?, ?, ?, 1)');
                $st->execute([$uid, $logDay, $itemId]);
            }
            foreach ($item['grant'] as $k => $v) {
                if (strpos($k, '.') !== false) {
                    [$top, $sub] = explode('.', $k, 2);
                    if (!isset($blob[$top]) || !is_array($blob[$top])) {
                        $blob[$top] = [];
                    }
                    $blob[$top][$sub] = (int)($blob[$top][$sub] ?? 0) + (int)$v;
                } else {
                    $blob[$k] = (int)($blob[$k] ?? 0) + (int)$v;
                }
            }
            gq_put_blob($pdo, $uid, $blob);
            db_commit();
        } catch (GuildQuestFlowEx $e) {
            throw $e;
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        if (function_exists('ac_log')) {
            ac_log($uid, 'GUILDQUEST_BUY', ['item_id' => $itemId, 'price' => (int)$item['price']]);
        }
        return ['ok' => true, 'item_id' => $itemId, 'price' => (int)$item['price'],
            'contributed' => (int)$member['contributed'] - (int)$item['price'],
            'bought' => $bought + 1, 'grant' => $item['grant']];
    } catch (GuildQuestFlowEx $e) {
        return ['ok' => false, 'err' => $e->qErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guildquest_shop_buy: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
