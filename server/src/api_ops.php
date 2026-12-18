<?php
/**
 * 凡人修真2 · 运营功能 API（公告 / 邮件 / 活动事件）
 * 供游戏 /api/* 路由调用；管理后台直接操作同名表。
 * 货币附件映射（存档顶层字段）：stones=灵石 fate=气运 pills=丹药 tokens=秘境令
 */
declare(strict_types=1);

const OPS_MAIL_KINDS = ['stones', 'fate', 'pills', 'tokens'];
const OPS_MAIL_MAX_ATTACH = 10;      // 单封邮件附件条目上限
const OPS_MAIL_MAX_AMOUNT = 1000000; // 单条附件数量上限

/** 读 sys_config 原始 JSON（表缺失时返回 null，视为未配置） */
function ops_config_raw(string $k): ?array
{
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT v FROM sys_config WHERE k = ? LIMIT 1');
        $st->execute([$k]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        $d = json_decode((string)$row['v'], true);
        return is_array($d) ? $d : null;
    } catch (Throwable $e) {
        return null;
    }
}

/** 活动是否生效：on=1 且在时间窗内（starts_at/ends_at 为 0 表示该端不限） */
function ops_event_active(string $k): int
{
    $c = ops_config_raw($k);
    if (!$c || (int)($c['on'] ?? 0) !== 1) {
        return 0;
    }
    $now = time();
    $s = (int)($c['starts_at'] ?? 0);
    $e = (int)($c['ends_at'] ?? 0);
    if ($s > 0 && $now < $s) {
        return 0;
    }
    if ($e > 0 && $now > $e) {
        return 0;
    }
    return 1;
}

/** P11 限时双倍时段：每日固定 1 小时（服务端时间说了算，客户端只展示） */
const P11_DOUBLE_HOUR = 19;
function p11_double_hour_active(): int
{
    return ((int)date('G') === P11_DOUBLE_HOUR) ? 1 : 0;
}

/** 登录 / 心跳下发的 events */
function ops_events(): array
{
    $dh = p11_double_hour_active();
    return [
        'double_exp'  => ($dh === 1) ? 1 : ops_event_active('double_exp'),
        'double_drop' => ops_event_active('double_drop'),
        'double_hour' => $dh,
        'double_hour_window' => '19:00-20:00',
    ];
}

/** 当前有效公告（starts_at<=now<=ends_at），按 id 倒序，最多 20 条 */
function ops_announce_list(): array
{
    $pdo = db();
    $now = time();
    $st = $pdo->prepare(
        'SELECT id, title, content, starts_at, ends_at FROM announces ' .
        'WHERE starts_at <= ? AND ends_at >= ? ORDER BY id DESC LIMIT 20'
    );
    $st->execute([$now, $now]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'        => (int)$r['id'],
            'title'     => $r['title'],
            'content'   => $r['content'],
            'starts_at' => (int)$r['starts_at'],
            'ends_at'   => (int)$r['ends_at'],
        ];
    }
    return $out;
}

/**
 * 玩家邮件（全服 user_id=0 + 个人），按 id 倒序，最多 50 封。
 * 全服邮件的 is_read 按该玩家的领取记录计算（mail_claims）。
 */
function ops_mail_list(int $uid): array
{
    $pdo = db();
    $st = $pdo->prepare(
        'SELECT id, user_id, title, content, attachments, is_read, created_at FROM mails ' .
        'WHERE user_id = 0 OR user_id = ? ORDER BY id DESC LIMIT 50'
    );
    $st->execute([$uid]);
    $rows = $st->fetchAll();

    $claimed = [];
    $gids = [];
    foreach ($rows as $r) {
        if ((int)$r['user_id'] === 0) {
            $gids[] = (int)$r['id'];
        }
    }
    if ($gids) {
        $ph = implode(',', array_fill(0, count($gids), '?'));
        $st = $pdo->prepare("SELECT mail_id FROM mail_claims WHERE user_id = ? AND mail_id IN ($ph)");
        $st->execute(array_merge([$uid], $gids));
        foreach ($st->fetchAll() as $r) {
            $claimed[(int)$r['mail_id']] = true;
        }
    }

    $out = [];
    foreach ($rows as $r) {
        $mid = (int)$r['id'];
        $isGlobal = ((int)$r['user_id'] === 0);
        $att = json_decode((string)$r['attachments'], true);
        $out[] = [
            'id'          => $mid,
            'title'       => $r['title'],
            'content'     => $r['content'],
            'attachments' => is_array($att) ? array_values($att) : [],
            'is_read'     => $isGlobal ? (isset($claimed[$mid]) ? 1 : 0) : (int)$r['is_read'],
            'created_at'  => (int)$r['created_at'],
        ];
    }
    return $out;
}

/** 附件白名单校验：成功返回 ['ok'=>true,'items'=>规范化条目] */
function ops_attachments_validate($raw): array
{
    $items = is_string($raw) ? json_decode($raw, true) : $raw;
    if ($items === null || $items === '') {
        $items = [];
    }
    if (!is_array($items)) {
        return ['ok' => false];
    }
    if (count($items) > OPS_MAIL_MAX_ATTACH) {
        return ['ok' => false];
    }
    $norm = [];
    foreach ($items as $it) {
        if (!is_array($it)) {
            return ['ok' => false];
        }
        $kind = (string)($it['kind'] ?? '');
        $amount = $it['amount'] ?? 0;
        if (!in_array($kind, OPS_MAIL_KINDS, true)) {
            return ['ok' => false];
        }
        if (!is_int($amount) && !ctype_digit((string)$amount)) {
            return ['ok' => false];
        }
        $amount = (int)$amount;
        if ($amount <= 0 || $amount > OPS_MAIL_MAX_AMOUNT) {
            return ['ok' => false];
        }
        $norm[] = ['kind' => $kind, 'amount' => $amount];
    }
    return ['ok' => true, 'items' => $norm];
}

/**
 * 领取邮件附件：服务端直接把货币加到 saves.blob 顶层字段。
 * 全服邮件用 mail_claims 记每人领取态；个人邮件用 mails.is_read。
 * 个人邮件写事务内用 is_read=0 条件更新（CAS）并校验 rowCount，非 1 即已领取，
 * 快照读到的 is_read=0 在并发下不再双领。
 * 返回 ['ok'=>true,'gained'=>[...]] 或 ['ok'=>false,'err'=>...]
 * 注意：客户端领取成功后应重新 GET /api/save 同步本地，否则下次 PUT 会被反作弊拒收（货币回退）。
 */
function ops_mail_claim(int $uid, int $mailId): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT id, user_id, attachments, is_read FROM mails WHERE id = ? LIMIT 1');
    $st->execute([$mailId]);
    $m = $st->fetch();
    if (!$m || ((int)$m['user_id'] !== 0 && (int)$m['user_id'] !== $uid)) {
        return ['ok' => false, 'err' => 'MAIL_NOT_FOUND', 'msg' => '邮件不存在'];
    }
    $isGlobal = ((int)$m['user_id'] === 0);
    if ($isGlobal) {
        $st = $pdo->prepare('SELECT 1 FROM mail_claims WHERE mail_id = ? AND user_id = ? LIMIT 1');
        $st->execute([$mailId, $uid]);
        if ($st->fetch()) {
            return ['ok' => false, 'err' => 'ALREADY_CLAIMED', 'msg' => '附件已领取'];
        }
    } elseif ((int)$m['is_read'] === 1) {
        return ['ok' => false, 'err' => 'ALREADY_CLAIMED', 'msg' => '附件已领取'];
    }

    $va = ops_attachments_validate($m['attachments']);
    if (!$va['ok']) {
        return ['ok' => false, 'err' => 'ATTACH_INVALID', 'msg' => '邮件附件数据非法'];
    }
    $items = $va['items'];

    // 无存档直接报错，不自动建档
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $s = $st->fetch();
    $st->closeCursor(); // P7：释放读快照
    if (!$s) {
        return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法领取'];
    }
    $blob = json_decode((string)$s['blob'], true);
    if (!is_array($blob)) {
        return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '存档损坏，无法领取'];
    }
    foreach ($items as $it) {
        $k = $it['kind'];
        $cur = (isset($blob[$k]) && is_numeric($blob[$k])) ? (int)$blob[$k] : 0;
        $blob[$k] = $cur + $it['amount'];
    }
    $newJson = json_encode($blob, JSON_UNESCAPED_UNICODE);
    if (!is_string($newJson) || strlen($newJson) > SAVE_MAX_BYTES) {
        return ['ok' => false, 'err' => 'BLOB_TOO_LARGE', 'msg' => '存档超限，领取失败'];
    }

    $now = time();
    db_begin_write();
    try {
        $st = $pdo->prepare('UPDATE saves SET `blob` = ?, version = version + 1, updated_at = ? WHERE user_id = ?');
        $st->execute([$newJson, $now, $uid]);
        if ($isGlobal) {
            $st = $pdo->prepare('INSERT INTO mail_claims (mail_id, user_id, claimed_at) VALUES (?, ?, ?)');
            $st->execute([$mailId, $uid, $now]);
        } else {
            $st = $pdo->prepare('UPDATE mails SET is_read = 1 WHERE id = ? AND is_read = 0');
            $st->execute([$mailId]);
            if ($st->rowCount() !== 1) {
                db_rollback();
                return ['ok' => false, 'err' => 'ALREADY_CLAIMED', 'msg' => '附件已领取'];
            }
        }
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        // 并发重复领（唯一键冲突）视为已领取
        return ['ok' => false, 'err' => 'ALREADY_CLAIMED', 'msg' => '附件已领取'];
    }
    return ['ok' => true, 'gained' => $items];
}

/* ============================================================
 * P11：通用日次计数 + 寻宝 + 答题 + 活动状态
 * 蓝本机制依据（仅结构参考，数值与文案均为本游戏自定）：
 *   寻宝 t_explorer_config（三档/上下限）+ t_lottery（权重）+ t_explore_shop_item/refresh + t_random_gift_bag
 *   活动 t_active_config + t_activity_config（次数/门槛）+ t_guess_questions（题库结构）+ t_online_rewards
 * 反作弊口径：次数服务端计数、奖励服务端掷骰、奖励表服务端常量；写 blob 一律 version+1，
 * 客户端须按返回合并后 pushSave（或 GET 同步），否则下次 PUT 可能因版本冲突回滚。
 * 在线时长奖励本批暂缓：ac_hb 仅存末次心跳时间戳 hb_at，无当日累计时长字段，
 * 不改心跳代码就无法服务端核验，故不设领取接口（见报告遗留）。
 * ============================================================ */

const P11_DAILY_LIMITS = ['gem_synth' => 10, 'treasure' => 5, 'quiz' => 10];
const P11_TREASURE_LIMIT = 5;
const P11_QUIZ_LIMIT = 10;
/* 寻宝五档权重（总和 100）：灵石 40 / 材料 25 / 宝石 20 / 装备 12 / 稀有 3 */
const P11_TREASURE_W = [['stones', 40], ['mats', 25], ['gem', 20], ['equip', 12], ['rare', 3]];
const P11_GEM_NAMES = [
    'ri' => '日曜石', 'yue' => '月曜石', 'jin' => '金曜石', 'huo' => '火曜石',
    'luohou' => '罗睺石', 'mu' => '木曜石', 'shui' => '水曜石', 'jidu' => '计都石', 'tu' => '土曜石',
];
/* 答题题库：约 20 道本游戏修仙常识题（自写，未抄蓝本原题；结构仿 t_guess_questions） */
const P11_QUIZ_BANK = [
    ['突破境界除了修为还需要什么？', ['突破丹', '灵石', '秘境令'], 0],
    ['同品质装备凑齐几件激活套装共鸣？', ['2 件', '3 件', '4 件'], 1],
    ['宝石合成是几合一？', ['2 合 1', '3 合 1', '5 合 1'], 1],
    ['宝石最高可以合成到几阶？', ['三阶', '四阶', '五阶'], 2],
    ['每日签到奖励以几天为一轮循环？', ['5 天', '7 天', '10 天'], 1],
    ['挂机时斩杀妖兽主要获得什么？', ['经验与修为', '气运', '秘境令'], 0],
    ['世界首领每天固定在哪两个整点开场？', ['10 点与 18 点', '12 点与 20 点', '14 点与 22 点'], 1],
    ['灵宠成长有哪两条线？', ['开窍与血脉', '等级与星级', '攻击与防御'], 0],
    ['交易行寄售的税率是多少？', ['3%', '5%', '10%'], 1],
    ['属性点每升一级获得几点？', ['3 点', '5 点', '8 点'], 1],
    ['以下哪种材料用于淬炼装备？', ['聚灵草', '赤铜矿', '灵宠蛋'], 1],
    ['秘境令的主要用途是什么？', ['进入秘境', '强化装备', '镶嵌宝石'], 0],
    ['气运不足时，改换阵营需要消耗什么？', ['灵石', '气运', '突破丹'], 1],
    ['钓鱼图鉴集齐 8 种以上有何加成？', ['全属性 2%', '攻击 5%', '速度 10%'], 0],
    ['闭关修炼的时长档位不包括哪一项？', ['4 小时', '6 小时', '12 小时'], 1],
    ['宗门悬赏奖励发放到哪里？', ['直接进仓库', '宗门宝库领取', '邮件附件'], 1],
    ['装备强化失败会怎样？', ['装备消失', '回退一级', '品质下降'], 1],
    ['一件装备最多镶嵌几颗宝石？', ['2 颗', '3 颗', '4 颗'], 1],
    ['探索度达到多少可以领取区域奖励？', ['按档位分段领取', '必须满 100%', '满 50% 一次领完'], 0],
    ['重修转世会删除什么？', ['仅云端存档', '仅本地缓存', '账号本身'], 0],
];

/** 当日日期键（服务端时间） */
function p11_today(): string
{
    return date('Y-m-d');
}

/**
 * 日次计数 +1（须在 db_begin_write() 事务内调用；表缺失时 fail-closed 报错）。
 * 成功返回 ['ok'=>true,'count'=>新计数]；达上限返回 DAILY_LIMIT。
 */
function p11_daily_bump($pdo, int $uid, string $kind, int $limit): array
{
    $day = p11_today();
    $lock = ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') ? ' FOR UPDATE' : '';
    try {
        $st = $pdo->prepare('SELECT count FROM p11_daily WHERE user_id = ? AND kind = ? AND day = ? LIMIT 1' . $lock);
        $st->execute([$uid, $kind, $day]);
        $row = $st->fetch();
        $cur = $row ? (int)$row['count'] : 0;
        if ($cur >= $limit) {
            return ['ok' => false, 'err' => 'DAILY_LIMIT', 'msg' => '今日次数已用完', 'count' => $cur];
        }
        $new = $cur + 1;
        if ($row) {
            $st = $pdo->prepare('UPDATE p11_daily SET count = ? WHERE user_id = ? AND kind = ? AND day = ?');
            $st->execute([$new, $uid, $kind, $day]);
        } else {
            $st = $pdo->prepare('INSERT INTO p11_daily (user_id, kind, day, count) VALUES (?, ?, ?, ?)');
            $st->execute([$uid, $kind, $day, $new]);
        }
        return ['ok' => true, 'count' => $new];
    } catch (Throwable $e) {
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '日次计数失败'];
    }
}

/** 当日各 kind 计数（表缺失时 fail-open 返回 0，不阻塞展示） */
function p11_daily_counts(int $uid): array
{
    $out = ['gem_synth' => 0, 'treasure' => 0, 'quiz' => 0];
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT kind, count FROM p11_daily WHERE user_id = ? AND day = ?');
        $st->execute([$uid, p11_today()]);
        foreach ($st->fetchAll() as $r) {
            if (isset($out[(string)$r['kind']])) {
                $out[(string)$r['kind']] = (int)$r['count'];
            }
        }
    } catch (Throwable $e) {
    }
    return $out;
}

/** 服务端 blob 写回（version+1；调用方须已在写事务内并用 db_lock_save 读过 blob） */
function p11_put_blob($pdo, int $uid, array $blob): void
{
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, version = version + 1, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}

/** 活动状态（供每日活动表 view 与横幅校验；时段判定一律服务端时间） */
function p11_status(int $uid): array
{
    $pdo = db();
    $maps = 0;
    try {
        $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
        $st->execute([$uid]);
        $s = $st->fetch();
        if ($s) {
            $b = json_decode((string)$s['blob'], true);
            if (is_array($b)) {
                $maps = max(0, (int)($b['treasureMaps'] ?? 0));
            }
        }
    } catch (Throwable $e) {
    }
    return [
        'ok' => true,
        'server_hour' => (int)date('G'),
        'double_hour' => p11_double_hour_active(),
        'double_hour_window' => '19:00-20:00',
        'maps' => $maps,
        'daily' => p11_daily_counts($uid),
        'limits' => P11_DAILY_LIMITS,
    ];
}

/** 寻宝掷骰：返回档位 key */
function p11_treasure_roll(): string
{
    $r = random_int(1, 100);
    $acc = 0;
    foreach (P11_TREASURE_W as $w) {
        $acc += $w[1];
        if ($r <= $acc) {
            return $w[0];
        }
    }
    return 'stones';
}

/**
 * POST /api/treasure/open —— 事务内：图 ≥1、当日 ≤5 次、扣图、服务端掷骰、写 blob。
 * 返回 ['ok'=>true,'tier'=>档,'reward'=>{stones?,fate?,items?},'maps_left'=>剩余图,'used_today'=>今日次数]
 */
function p11_treasure_open(int $uid): array
{
    $pdo = db();
    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法寻宝'];
        }
        $maps = max(0, (int)($blob['treasureMaps'] ?? 0));
        if ($maps < 1) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_MAP', 'msg' => '藏宝图不足（挂机斩杀妖兽有概率拾得）'];
        }
        $bump = p11_daily_bump($pdo, $uid, 'treasure', P11_TREASURE_LIMIT);
        if (!$bump['ok']) {
            db_rollback();
            return $bump;
        }
        $blob['treasureMaps'] = $maps - 1;
        $tier = p11_treasure_roll();
        $reward = [];
        $items = [];
        if ($tier === 'stones') {
            $blob['stones'] = (int)($blob['stones'] ?? 0) + 300;
            $reward['stones'] = 300;
        } elseif ($tier === 'mats') {
            $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
            foreach (['紫芝', '青藤'] as $nm) {
                $items[] = ['name' => $nm, 'kind' => '灵药材料', 'value' => 25, 'id' => 'p11-' . bin2hex(random_bytes(6))];
            }
            foreach ($items as $it) {
                $wh[] = $it;
            }
            $blob['warehouse'] = $wh;
            $reward['items'] = $items;
        } elseif ($tier === 'gem') {
            $keys = array_keys(P11_GEM_NAMES);
            $gt = $keys[random_int(0, count($keys) - 1)];
            $items[] = ['name' => P11_GEM_NAMES[$gt] . '·一曜', 'kind' => '宝石', 'value' => 60, 'rare' => true, 'gemType' => $gt, 'gemLv' => 1, 'id' => 'p11-' . bin2hex(random_bytes(6))];
            $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
            foreach ($items as $it) {
                $wh[] = $it;
            }
            $blob['warehouse'] = $wh;
            $reward['items'] = $items;
        } elseif ($tier === 'equip') {
            $slots = [['佩', '青玉佩'], ['防', '青布衣'], ['足', '草鞋']];
            $s = $slots[random_int(0, 2)];
            $items[] = ['name' => $s[1], 'kind' => '装备', 'value' => 120, 'rare' => true, 'slot' => $s[0], 'quality' => '绿', 'lv' => 0, 'id' => 'p11-' . bin2hex(random_bytes(6))];
            $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
            foreach ($items as $it) {
                $wh[] = $it;
            }
            $blob['warehouse'] = $wh;
            $reward['items'] = $items;
        } else { /* rare：紫装 + 气运，全服公告广播（1 小时有效，不发奖励邮件） */
            $slots = [['佩', '紫玉佩'], ['防', '紫绸法衣'], ['足', '紫云靴']];
            $s = $slots[random_int(0, 2)];
            $items[] = ['name' => $s[1], 'kind' => '装备', 'value' => 800, 'rare' => true, 'slot' => $s[0], 'quality' => '紫', 'lv' => 2, 'id' => 'p11-' . bin2hex(random_bytes(6))];
            $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
            foreach ($items as $it) {
                $wh[] = $it;
            }
            $blob['warehouse'] = $wh;
            $blob['fate'] = (int)($blob['fate'] ?? 0) + 5;
            $reward['items'] = $items;
            $reward['fate'] = 5;
            try {
                $st = $pdo->prepare('INSERT INTO announces (title, content, starts_at, ends_at, created_at) VALUES (?, ?, ?, ?, ?)');
                $st->execute(['寻宝喜讯', '有道友在寻宝中觅得稀世珍宝，仙缘深厚。', time(), time() + 3600, time()]);
            } catch (Throwable $e) {
                /* 公告表异常不影响发奖 */
            }
        }
        p11_put_blob($pdo, $uid, $blob);
        if (function_exists('ac_log')) {
            ac_log($uid, 'P11_TREASURE', ['tier' => $tier]);
        }
        db_commit();
        return ['ok' => true, 'tier' => $tier, 'reward' => $reward, 'maps_left' => $maps - 1, 'used_today' => $bump['count']];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p11_treasure_open: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** GET 答题取题：随机一题，只返回题干与选项（答案不出网） */
function p11_quiz_question(): array
{
    $i = random_int(0, count(P11_QUIZ_BANK) - 1);
    $q = P11_QUIZ_BANK[$i];
    return ['ok' => true, 'qid' => $i, 'q' => $q[0], 'options' => $q[1]];
}

/**
 * POST 答题：同题当日答对只奖一次（blob.activityUsed 记 quiz-<day>-<qid>），
 * 每日提交上限 10 次（答对/答错均计次，重复领奖不计次）。
 * 答对：灵石 120 + 气运 1；答错：无奖励。
 */
function p11_quiz_answer(int $uid, $qid, $answer): array
{
    $qid = (int)$qid;
    if (!isset(P11_QUIZ_BANK[$qid])) {
        return ['ok' => false, 'err' => 'BAD_QID', 'msg' => '题目不存在'];
    }
    $bank = P11_QUIZ_BANK[$qid];
    $correctText = $bank[1][$bank[2]];
    $day = p11_today();
    $key = 'quiz-' . $day . '-' . $qid;

    $pdo = db();
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $s = $st->fetch();
    if (!$s) {
        return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法答题'];
    }
    $snap = json_decode((string)$s['blob'], true);
    if (is_array($snap) && !empty($snap['activityUsed'][$key])) {
        return ['ok' => true, 'correct' => true, 'already' => true, 'reward' => [], 'msg' => '此题今日已领取过奖励'];
    }

    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法答题'];
        }
        if (!empty($blob['activityUsed'][$key])) {
            db_rollback();
            return ['ok' => true, 'correct' => true, 'already' => true, 'reward' => [], 'msg' => '此题今日已领取过奖励'];
        }
        $bump = p11_daily_bump($pdo, $uid, 'quiz', P11_QUIZ_LIMIT);
        if (!$bump['ok']) {
            db_rollback();
            return $bump;
        }
        $correct = ((string)$answer === $correctText);
        $reward = [];
        if ($correct) {
            $blob['stones'] = (int)($blob['stones'] ?? 0) + 120;
            $blob['fate'] = (int)($blob['fate'] ?? 0) + 1;
            if (!is_array($blob['activityUsed'] ?? null)) {
                $blob['activityUsed'] = [];
            }
            $blob['activityUsed'][$key] = 1;
            $reward = [['kind' => 'stones', 'amount' => 120], ['kind' => 'fate', 'amount' => 1]];
            if (function_exists('ac_log')) {
                ac_log($uid, 'P11_QUIZ', ['qid' => $qid, 'correct' => 1]);
            }
        }
        p11_put_blob($pdo, $uid, $blob);
        db_commit();
        return ['ok' => true, 'correct' => $correct, 'already' => false, 'reward' => $reward, 'used_today' => $bump['count']];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p11_quiz_answer: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
