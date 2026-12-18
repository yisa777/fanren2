<?php
/**
 * 凡人修真2 · P8 拍卖行服务端（与固定价交易行并存）
 * 上架定起拍价 + 24h 截止（服务端时间）；出价必须高于当前价，加价幅度 =
 * max(10, floor(当前价*5%))；截止后最高价成交，流拍退回卖家。
 * 成交税 5% 销毁；卖家收入与被超越返还一律走 auction_settle pending-claims 模式
 * （与 trade_claim 同语义：claim 后才计入本地灵石并同步存档，防 PUT 覆盖丢失）。
 * 出价时买家灵石即时扣除（与 trade_buy 扣款同模式），被超越者改为 pending 返还。
 * 并发：出价/结算全程 db_begin_write() 事务 + 状态位 CAS，同一拍品多人同时出价
 * 只认最高价；截止结算幂等（重复结算不双发、不双退）。
 * 函数名全部 auc_ 前缀，避免与 api_trade.php 同进程加载时重名。
 */
declare(strict_types=1);

const AUC_DURATION_SEC = 86400; // 24h
const AUC_MAX_ACTIVE = 10;      // 每人同时竞拍中上限

class AucFlowEx extends Exception
{
    public string $aErr;
    public function __construct(string $err, string $msg)
    {
        $this->aErr = $err;
        parent::__construct($msg);
    }
}
function auc_fail(string $err, string $msg): void
{
    throw new AucFlowEx($err, $msg);
}

/** 读某用户服务端存档 blob（失败返回 null） */
function auc_get_blob($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}

/** 写回某用户服务端存档 blob（整档覆盖） */
function auc_put_blob($pdo, int $uid, array $blob): void
{
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}

/** 物品进仓库（按 id 去重，与 trade_expire_sweep 同语义） */
function auc_warehouse_add(array $blob, array $item): array
{
    $wh = $blob['warehouse'] ?? [];
    if (!is_array($wh)) $wh = [];
    $iid = (string)($item['id'] ?? '');
    foreach ($wh as $x) {
        if (is_array($x) && (string)($x['id'] ?? '') === $iid) return $blob;
    }
    $wh[] = $item;
    $blob['warehouse'] = $wh;
    return $blob;
}

/** 物品出仓库（按 id 找，返回 [blob, item|null]） */
function auc_warehouse_take(array $blob, $itemId): array
{
    $wh = $blob['warehouse'] ?? [];
    if (!is_array($wh)) $wh = [];
    foreach ($wh as $i => $it) {
        if (is_array($it) && (string)($it['id'] ?? '') === (string)$itemId) {
            $item = $it;
            array_splice($wh, $i, 1);
            $blob['warehouse'] = $wh;
            return [$blob, $item];
        }
    }
    return [$blob, null];
}

/** 品质估价（装备与无 kind 兜底用；与 trade_quality_value 同表，不复用以免跨文件耦合） */
function auc_quality_value($quality): int
{
    $m = ['白' => 50, '绿' => 120, '蓝' => 300, '紫' => 800, '橙' => 2000];
    return $m[(string)$quality] ?? 50;
}

/**
 * 服务端估价（P9 第 8 项，与 trade_server_value 同表，函数名不同以免同进程重名）：
 * 只按 kind/品质查表，客户端自填 value 一律忽略；宝石按 gemLv（1~5 档，超范围截断）；
 * 未知 kind 或缺品质时按品质估价兜底（无品质则按白 50）。
 */
function auc_server_value(array $item): int
{
    $kind = (string)($item['kind'] ?? '');
    if ($kind === '装备') {
        return auc_quality_value($item['quality'] ?? '白');
    }
    if ($kind === '宝石') {
        $lv = (int)($item['gemLv'] ?? 1);
        if ($lv < 1) $lv = 1;
        if ($lv > 5) $lv = 5;
        return 60 * $lv;
    }
    $m = [
        '货币' => 18, '灵药材料' => 40, '淬炼材' => 50, '碎片' => 32, '符篆' => 40,
        '秘卷' => 150, '宝箱' => 200, '术谱' => 160, '灵宠蛋' => 150, '缚灵索' => 120,
        '灵鱼' => 120, '战利' => 35, '元神' => 180, '灵药' => 25, '材料' => 25,
    ];
    if (isset($m[$kind])) {
        return $m[$kind];
    }
    return auc_quality_value($item['quality'] ?? '白');
}

/** 起拍价上下限：[max(1,floor(服务端估值*0.5)), 服务端估值*20]（与交易行同口径，防 RMT） */
function auc_price_bounds(array $item): array
{
    $value = auc_server_value($item);
    return [max(1, (int)floor($value * 0.5)), $value * 20];
}

/** 最低加价幅度（客户端 aucMarketMinNext 同公式，仅展示用） */
function auc_min_increment(int $cur): int
{
    return max(10, (int)floor($cur * 0.05));
}

/** 物品快照白名单字段（与 trade_item_view 同表） */
function auc_item_view($item): array
{
    if (!is_array($item)) return [];
    $o = [];
    foreach (['id', 'name', 'kind', 'quality', 'lv', 'value', 'slot', 'prof', 'wtype', 'gemType', 'gemLv'] as $k) {
        if (array_key_exists($k, $item)) $o[$k] = $item[$k];
    }
    return $o;
}

/** 拍卖行对外行（含 mine 用的待领取额，不暴露 seller_id） */
function auc_row_view(array $t, string $sellerName, int $claimable = 0): array
{
    return [
        'id' => (int)$t['id'], 'seller_name' => $sellerName,
        'start_price' => (int)$t['start_price'], 'current_price' => (int)$t['current_price'],
        'status' => (string)$t['status'], 'created_at' => (int)$t['created_at'],
        'ends_at' => (int)$t['ends_at'], 'min_next' => (int)$t['current_price'] + auc_min_increment((int)$t['current_price']),
        'has_bid' => $t['current_bidder_id'] !== null, 'claimable' => $claimable,
        'item' => auc_item_view(json_decode((string)$t['item_json'], true)),
    ];
}

/**
 * 结算一单（幂等，调用方须已在 db_begin_write() 内）：
 * 仅当 status=active 且已过 ends_at；CAS 更新状态，rowCount!=1 即已结算过，直接返回。
 * 有出价：物品进赢家仓库 + 卖家 pending 净收入 floor(价*0.95)；
 * 无出价：物品退回卖家仓库，状态 unsold。
 */
function auc_settle_one_locked($pdo, array $t, int $now): string
{
    $u = $pdo->prepare("UPDATE auctions SET status = ?, settled_at = ? WHERE id = ? AND status = 'active'");
    $next = ($t['current_bidder_id'] !== null) ? 'sold' : 'unsold';
    $u->execute([$next, $now, (int)$t['id']]);
    if ($u->rowCount() !== 1) return 'already';
    $item = json_decode((string)$t['item_json'], true);
    if (!is_array($item)) return $next;
    if ($next === 'sold') {
        $wb = auc_get_blob($pdo, (int)$t['current_bidder_id']);
        if ($wb !== null) {
            auc_put_blob($pdo, (int)$t['current_bidder_id'], auc_warehouse_add($wb, $item));
        }
        $net = (int)floor((int)$t['current_price'] * 0.95);
        $s = $pdo->prepare('INSERT INTO auction_settle (auction_id, user_id, amount, kind, created_at, claimed_at) VALUES (?, ?, ?, ?, ?, NULL)');
        $s->execute([(int)$t['id'], (int)$t['seller_id'], $net, 'sale', $now]);
        if (function_exists('ac_log')) ac_log((int)$t['seller_id'], 'AUC_SOLD', ['auction_id' => (int)$t['id'], 'price' => (int)$t['current_price'], 'net' => $net]);
    } else {
        $sb = auc_get_blob($pdo, (int)$t['seller_id']);
        if ($sb !== null) {
            auc_put_blob($pdo, (int)$t['seller_id'], auc_warehouse_add($sb, $item));
        }
        if (function_exists('ac_log')) ac_log((int)$t['seller_id'], 'AUC_UNSOLD', ['auction_id' => (int)$t['id']]);
    }
    return $next;
}

/** 懒结算：扫全部已截止未结算单，逐单独立事务（单条失败不影响其余） */
function auc_expire_sweep($pdo = null): int
{
    if ($pdo === null) $pdo = db();
    $now = time();
    $st = $pdo->prepare("SELECT * FROM auctions WHERE status = 'active' AND ends_at <= ?");
    $st->execute([$now]);
    $rows = $st->fetchAll();
    $st->closeCursor();
    $n = 0;
    foreach ($rows as $t) {
        try {
            db_begin_write();
            $st2 = $pdo->prepare('SELECT * FROM auctions WHERE id = ? LIMIT 1');
            $st2->execute([(int)$t['id']]);
            $fresh = $st2->fetch();
            if ($fresh && $fresh['status'] === 'active' && (int)$fresh['ends_at'] <= time()) {
                auc_settle_one_locked($pdo, $fresh, time());
                $n++;
            }
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            error_log('[fanren2] auc_sweep: ' . $e->getMessage());
        }
    }
    return $n;
}

/** 上架 POST /api/auctions {item_id, start_price}
 *  P10：上架全程包进写事务，事务内先锁用户存档行再复查 ALREADY_LISTED，
 *  最后写 blob + INSERT；过期扫本身已按单包事务（auc_expire_sweep 内逐单
 *  db_begin_write + auc_settle_one_locked 的 CAS），故仍在事务外先扫。
 */
function auc_list_item_once(int $uid, $itemId, $price): array
{
    try {
        $pdo = db();
        auc_expire_sweep($pdo);
        if (!is_numeric($price)) auc_fail('PRICE_INVALID', '价格非法');
        $price = (int)$price;
        if ($price < 1) auc_fail('PRICE_INVALID', '价格必须 ≥1');
        db_begin_write();
        try {
            $blob = db_lock_save($pdo, $uid);
            if ($blob === null) auc_fail('NO_SAVE', '请先同步一次存档再上架');
            $st = $pdo->prepare("SELECT COUNT(*) FROM auctions WHERE seller_id = ? AND status = 'active'");
            $st->execute([$uid]);
            if ((int)$st->fetchColumn() >= AUC_MAX_ACTIVE) {
                auc_fail('LIST_LIMIT', '竞拍中挂单已达上限（' . AUC_MAX_ACTIVE . '）');
            }
            [$blob2, $item] = auc_warehouse_take($blob, $itemId);
            if ($item === null) auc_fail('ITEM_NOT_FOUND', '仓库中没有该物品（可能已上架或已出售）');
            $st = $pdo->prepare("SELECT item_json FROM auctions WHERE seller_id = ? AND status = 'active'");
            $st->execute([$uid]);
            foreach ($st->fetchAll() as $r) {
                $jj = json_decode((string)$r['item_json'], true);
                if (is_array($jj) && (string)($jj['id'] ?? '') === (string)$itemId) {
                    auc_fail('ALREADY_LISTED', '该物品已在拍');
                }
            }
            [$lo, $hi] = auc_price_bounds($item);
            if ($price < $lo || $price > $hi) {
                auc_fail('PRICE_RANGE', '起拍价超出允许区间 [' . $lo . ', ' . $hi . ']');
            }
            auc_put_blob($pdo, $uid, $blob2);
            $now = time();
            $st = $pdo->prepare(
                'INSERT INTO auctions (seller_id, item_json, start_price, current_price, current_bidder_id, status, created_at, ends_at) ' .
                'VALUES (?, ?, ?, ?, NULL, ?, ?, ?)'
            );
            $st->execute([$uid, json_encode($item, JSON_UNESCAPED_UNICODE), $price, $price, 'active', $now, $now + AUC_DURATION_SEC]);
            $aid = (int)$pdo->lastInsertId();
            if (function_exists('ac_log')) ac_log($uid, 'AUC_LIST', ['auction_id' => $aid, 'price' => $price]);
            db_commit();
        } catch (AucFlowEx $e) {
            db_rollback();
            throw $e;
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        return ['ok' => true, 'auction_id' => $aid, 'start_price' => $price, 'bounds' => [$lo, $hi], 'ends_at' => $now + AUC_DURATION_SEC];
    } catch (AucFlowEx $e) {
        return ['ok' => false, 'err' => $e->aErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        if (db_is_deadlock($e)) return ['ok' => false, 'err' => 'DB_DEADLOCK', 'msg' => 'deadlock retry'];
        error_log('[fanren2] auc_list: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P10 wrapper：死锁最多重试 2 次 */
function auc_list_item(int $uid, $itemId, $price): array
{
    for ($i = 0; $i < 3; $i++) {
        $r = auc_list_item_once($uid, $itemId, $price);
        if (($r['err'] ?? '') !== 'DB_DEADLOCK') return $r;
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/** 浏览 GET /api/auctions {mine}：active 对外，mine 看自己全部（含已结算） */
function auc_browse(array $in, int $uid): array
{
    $pdo = db();
    auc_expire_sweep($pdo);
    $mine = !empty($in['mine']);
    if ($mine) {
        $st = $pdo->prepare(
            'SELECT t.*, u.name AS seller_name FROM auctions t JOIN users u ON u.id = t.seller_id ' .
            'WHERE t.seller_id = ? OR t.current_bidder_id = ? ORDER BY t.id DESC LIMIT 200'
        );
        $st->execute([$uid, $uid]);
    } else {
        $st = $pdo->prepare(
            "SELECT t.*, u.name AS seller_name FROM auctions t JOIN users u ON u.id = t.seller_id " .
            "WHERE t.status = 'active' ORDER BY t.id DESC LIMIT 200"
        );
        $st->execute();
    }
    $rows = $st->fetchAll();
    $claim = [];
    if ($mine && $rows) {
        $st = $pdo->prepare('SELECT auction_id, COALESCE(SUM(amount), 0) AS s FROM auction_settle WHERE user_id = ? AND claimed_at IS NULL GROUP BY auction_id');
        $st->execute([$uid]);
        foreach ($st->fetchAll() as $r) $claim[(int)$r['auction_id']] = (int)$r['s'];
    }
    $list = [];
    foreach ($rows as $t) {
        $list[] = auc_row_view($t, (string)$t['seller_name'], $claim[(int)$t['id']] ?? 0);
    }
    return ['ok' => true, 'list' => $list, 'total' => count($list)];
}

/**
 * 出价 POST /api/auctions/:id/bid {amount} —— 单事务：
 * 校验 active + 未截止 + 非卖家 + ≥当前价+加价幅度 + 灵石足够；
 * 扣新买家灵石（写 blob），旧最高价记 pending 返还行，更新 current_*，记 bid 行。
 * 并发：写事务串行化 + 最终 current_price 校验，低价/同价后来者必被 MIN_INCREMENT 挡下。
 */
function auc_bid(int $uid, int $aid, $amount): array
{
    $pdo = db();
    auc_expire_sweep($pdo);
    db_begin_write();
    try {
        $st = $pdo->prepare('SELECT * FROM auctions WHERE id = ? LIMIT 1');
        $st->execute([$aid]);
        $t = $st->fetch();
        if (!$t || $t['status'] !== 'active') auc_fail('AUC_UNAVAILABLE', '该拍品已成交/流拍/已撤下');
        if (time() >= (int)$t['ends_at']) auc_fail('AUC_ENDED', '竞拍已截止');
        if ((int)$t['seller_id'] === $uid) auc_fail('CANNOT_BID_OWN', '不能竞拍自己的拍品');
        if (!is_numeric($amount)) auc_fail('PRICE_INVALID', '出价非法');
        $amount = (int)$amount;
        $cur = (int)$t['current_price'];
        $minNext = $cur + auc_min_increment($cur);
        if ($amount < $minNext) auc_fail('MIN_INCREMENT', '出价须 ≥ ' . $minNext . ' 灵石');
        // P9 第 4 项：出价上限 = 20×服务端估值（与起拍价上限定价同口径，估值取 auc_price_bounds）
        $aucItem = json_decode((string)$t['item_json'], true);
        if (!is_array($aucItem)) auc_fail('AUC_UNAVAILABLE', '拍品物品数据异常');
        [, $bidCap] = auc_price_bounds($aucItem);
        if ($amount > $bidCap) auc_fail('BID_TOO_HIGH', '出价超出上限 ' . $bidCap . ' 灵石（20×服务端估值）');
        $bb = auc_get_blob($pdo, $uid);
        if ($bb === null) auc_fail('NO_SAVE', '请先同步一次存档再出价');
        if ((int)($bb['stones'] ?? 0) < $amount) auc_fail('INSUFFICIENT_STONES', '灵石不足');
        $prevBidder = $t['current_bidder_id'] !== null ? (int)$t['current_bidder_id'] : null;
        $bb['stones'] = (int)$bb['stones'] - $amount;
        auc_put_blob($pdo, $uid, $bb);
        if ($prevBidder !== null) {
            $s = $pdo->prepare('INSERT INTO auction_settle (auction_id, user_id, amount, kind, created_at, claimed_at) VALUES (?, ?, ?, ?, ?, NULL)');
            $s->execute([$aid, $prevBidder, $cur, 'refund', time()]);
        }
        $u = $pdo->prepare('UPDATE auctions SET current_price = ?, current_bidder_id = ? WHERE id = ? AND status = ? AND current_price = ?');
        $u->execute([$amount, $uid, $aid, 'active', $cur]);
        if ($u->rowCount() !== 1) auc_fail('AUC_UNAVAILABLE', '出价被超越，请刷新后重试');
        $b = $pdo->prepare('INSERT INTO auction_bids (auction_id, bidder_id, amount, created_at) VALUES (?, ?, ?, ?)');
        $b->execute([$aid, $uid, $amount, time()]);
        if (function_exists('ac_log')) ac_log($uid, 'AUC_BID', ['auction_id' => $aid, 'amount' => $amount]);
        db_commit();
        return ['ok' => true, 'auction_id' => $aid, 'current_price' => $amount, 'min_next' => $amount + auc_min_increment($amount)];
    } catch (AucFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->aErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] auc_bid: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 撤单 POST /api/auctions/:id/cancel —— 仅卖家本人且无人出价，物品退回仓库 */
function auc_cancel(int $uid, int $aid): array
{
    $pdo = db();
    auc_expire_sweep($pdo);
    db_begin_write();
    try {
        $st = $pdo->prepare('SELECT * FROM auctions WHERE id = ? LIMIT 1');
        $st->execute([$aid]);
        $t = $st->fetch();
        if (!$t || $t['status'] !== 'active') auc_fail('AUC_UNAVAILABLE', '该拍品已成交/流拍/已撤下');
        if ((int)$t['seller_id'] !== $uid) auc_fail('NOT_OWNER', '只能撤下自己的拍品');
        if ($t['current_bidder_id'] !== null) auc_fail('HAS_BID', '已有出价，不能撤单');
        $item = json_decode((string)$t['item_json'], true);
        if (!is_array($item)) auc_fail('AUC_UNAVAILABLE', '拍品物品数据异常');
        $sb = auc_get_blob($pdo, $uid);
        if ($sb === null) auc_fail('NO_SAVE', '存档异常');
        auc_put_blob($pdo, $uid, auc_warehouse_add($sb, $item));
        $u = $pdo->prepare("UPDATE auctions SET status = 'cancelled' WHERE id = ? AND status = 'active'");
        $u->execute([$aid]);
        if ($u->rowCount() !== 1) auc_fail('AUC_UNAVAILABLE', '撤单失败');
        if (function_exists('ac_log')) ac_log($uid, 'AUC_CANCEL', ['auction_id' => $aid]);
        db_commit();
        return ['ok' => true, 'item' => auc_item_view($item)];
    } catch (AucFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->aErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] auc_cancel: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 手动结算 POST /api/auctions/:id/settle —— 未截止返回 NOT_ENDED；已结算返回 already */
function auc_settle(int $uid, int $aid): array
{
    $pdo = db();
    db_begin_write();
    try {
        $st = $pdo->prepare('SELECT * FROM auctions WHERE id = ? LIMIT 1');
        $st->execute([$aid]);
        $t = $st->fetch();
        if (!$t) { db_commit(); return ['ok' => false, 'err' => 'NOT_FOUND', 'msg' => '拍品不存在']; }
        if ($t['status'] !== 'active') { db_commit(); return ['ok' => true, 'already' => true, 'status' => (string)$t['status']]; }
        if (time() < (int)$t['ends_at']) { db_commit(); return ['ok' => false, 'err' => 'NOT_ENDED', 'msg' => '竞拍尚未截止']; }
        $next = auc_settle_one_locked($pdo, $t, time());
        db_commit();
        return ['ok' => true, 'already' => ($next === 'already'), 'status' => $next === 'already' ? (string)$t['status'] : $next];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] auc_settle: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 领取 POST /api/auctions/:id/claim —— 卖家成交净收入 / 被超越返还通用口。
 * 同一拍品同一人多行 pending 全量合计、一次性置 claimed_at；重复领返回 ALREADY_CLAIMED。
 * 与 trade_claim 同语义：只返回金额，客户端计入本地灵石并立即同步存档。
 */
function auc_claim(int $uid, int $aid): array
{
    $pdo = db();
    db_begin_write();
    try {
        $st = $pdo->prepare('SELECT id, amount FROM auction_settle WHERE auction_id = ? AND user_id = ? AND claimed_at IS NULL');
        $st->execute([$aid, $uid]);
        $rows = $st->fetchAll();
        if (!$rows) {
            db_commit();
            return ['ok' => false, 'err' => 'ALREADY_CLAIMED', 'msg' => '没有待领取的金额'];
        }
        $sum = 0;
        $ids = [];
        foreach ($rows as $r) { $sum += (int)$r['amount']; $ids[] = (int)$r['id']; }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $u = $pdo->prepare("UPDATE auction_settle SET claimed_at = ? WHERE id IN ($ph) AND claimed_at IS NULL");
        $u->execute(array_merge([time()], $ids));
        if ($u->rowCount() !== count($ids)) auc_fail('ALREADY_CLAIMED', '该笔金额已领取');
        if (function_exists('ac_log')) ac_log($uid, 'AUC_CLAIM', ['auction_id' => $aid, 'amount' => $sum]);
        db_commit();
        return ['ok' => true, 'amount' => $sum, 'auction_id' => $aid];
    } catch (AucFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->aErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] auc_claim: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
