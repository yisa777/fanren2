<?php
/**
 * 凡人修真2 · 交易行服务端（P2，寄售模式）
 * API：POST /api/trades 上架 · GET /api/trades 浏览/我的挂单
 *      POST /api/trades/:id/buy 购买 · POST /api/trades/:id/cancel 撤单
 * 税率 5%（税直接销毁）；买卖/税同事务；全部需鉴权；金额全整数。
 * 反作弊衔接：买卖流水记 trade_settle，PUT 速率校验时把服务端流水计入灵石上界。
 */
declare(strict_types=1);

const TRADE_EXPIRE_SEC = 7 * 86400; // 挂单 7 天过期
const TRADE_MAX_LISTED = 20;        // 每人同时在售上限

/** 交易流程内部异常：携带 err 码，外层转统一错误格式 */
class TradeFlowEx extends Exception
{
    public string $tErr;
    public function __construct(string $err, string $msg)
    {
        $this->tErr = $err;
        parent::__construct($msg);
    }
}
function trade_fail(string $err, string $msg): void
{
    throw new TradeFlowEx($err, $msg);
}

/** 品质估价（装备与无 kind 兜底用；与 auc_quality_value 同表） */
function trade_quality_value($quality): int
{
    $m = ['白' => 50, '绿' => 120, '蓝' => 300, '紫' => 800, '橙' => 2000];
    return $m[(string)$quality] ?? 50;
}

/**
 * 服务端估价（P9 第 8 项）：只按 kind/品质查表，客户端自填 value 一律忽略。
 * 装备按品质；宝石按 gemLv（1~5 档，超范围截断）；其余 kind 按固定值；
 * 未知 kind 或缺品质时按品质估价兜底（无品质则按白 50）。
 */
function trade_server_value(array $item): int
{
    $kind = (string)($item['kind'] ?? '');
    if ($kind === '装备') {
        return trade_quality_value($item['quality'] ?? '白');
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
    return trade_quality_value($item['quality'] ?? '白');
}

/** 价格上下限：[max(1,floor(服务端估值*0.5)), 服务端估值*20] —— 防 RMT 转移核心，不许放宽 */
function trade_price_bounds(array $item): array
{
    $value = trade_server_value($item);
    return [max(1, (int)floor($value * 0.5)), $value * 20];
}

/** 返回给客户端的物品快照（白名单字段） */
function trade_item_view($item): array
{
    if (!is_array($item)) return [];
    $o = [];
    foreach (['id', 'name', 'kind', 'quality', 'lv', 'value', 'slot', 'prof', 'wtype', 'gemType', 'gemLv'] as $k) {
        if (array_key_exists($k, $item)) $o[$k] = $item[$k];
    }
    return $o;
}

/** 读某用户服务端存档 blob（失败返回 null） */
function trade_get_blob($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}

/** 写回某用户服务端存档 blob（整档覆盖） */
function trade_put_blob($pdo, int $uid, array $blob): void
{
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}

/** 交易流水（反作弊用）：amount 灵石净变动，可正可负；claimed_at 为卖家领取时间（pending 时为 NULL） */
function trade_settle_add($pdo, int $uid, int $tradeId, int $amount, ?int $claimedAt): void
{
    try {
        $st = $pdo->prepare('INSERT INTO trade_settle (user_id, trade_id, amount, created_at, claimed_at) VALUES (?, ?, ?, ?, ?)');
        $st->execute([$uid, $tradeId, $amount, time(), $claimedAt]);
    } catch (Throwable $e) {
        // 流水表缺失不影响主流程（本地单机可降级）
    }
}

/**
 * 过期扫：listed 且 expires_at 到期的挂单 → expired，物品退回卖家仓库（按 id 去重）。
 * 在 GET/buy 入口与心跳里顺带调用（懒处理）。
 * P10：整扫包进写事务（嵌套时只减计数、提交归外层），每单的返还写 blob 与
 * 状态翻转（status='listed' 的 CAS 更新）同一事务；单条失败不影响其余。
 */
function trade_expire_sweep($pdo = null): int
{
    if ($pdo === null) $pdo = db();
    $nested = !empty($GLOBALS['__db_wdepth']);
    db_begin_write();
    try {
        $now = time();
        $st = $pdo->prepare("SELECT * FROM trades WHERE status = 'listed' AND expires_at <= ?");
        $st->execute([$now]);
        $rows = $st->fetchAll();
        $st->closeCursor(); // P7：释放读快照，后续同连接的写事务才不会撞 SQLITE_BUSY_SNAPSHOT
        $n = 0;
        foreach ($rows as $t) {
            try {
                $item = json_decode((string)$t['item_json'], true);
                $sb = trade_get_blob($pdo, (int)$t['seller_id']);
                if ($sb !== null && is_array($item)) {
                    $wh = $sb['warehouse'] ?? [];
                    if (!is_array($wh)) $wh = [];
                    $iid = (string)($item['id'] ?? '');
                    $found = false;
                    foreach ($wh as $x) {
                        if (is_array($x) && (string)($x['id'] ?? '') === $iid) { $found = true; break; }
                    }
                    if (!$found) $wh[] = $item;
                    $sb['warehouse'] = $wh;
                    trade_put_blob($pdo, (int)$t['seller_id'], $sb);
                }
                $u = $pdo->prepare("UPDATE trades SET status = 'expired' WHERE id = ? AND status = 'listed'");
                $u->execute([(int)$t['id']]);
                trade_settle_add($pdo, (int)$t['seller_id'], (int)$t['id'], 0, $now);
                ac_log((int)$t['seller_id'], 'TRADE_EXPIRED', ['trade_id' => (int)$t['id']]);
                $n++;
            } catch (Throwable $e) {
                // 单条失败不影响其余
            }
        }
        db_commit();
        return $n;
    } catch (Throwable $e) {
        // 嵌套时把错误抛给外层由其回滚；独立调用时回滚并返回 0（扫失败不挡主流程）
        if ($nested) throw $e;
        db_rollback();
        error_log('[fanren2] trade_expire_sweep: ' . $e->getMessage());
        return 0;
    }
}

/**
 * 上架 POST /api/trades {item_id, price}
 * 物品必须在该用户服务端 save blob 的 warehouse 里（按 id 找）；上架后移出仓库写回。
 * P10：上架全程包进写事务，事务内先锁用户存档行再复查 ALREADY_LISTED，
 * 最后写 blob + INSERT（同一事务，原子进出）。
 */
function trade_list_item_once(int $uid, $itemId, $price): array
{
    try {
        $pdo = db();
        if (!is_numeric($price)) trade_fail('PRICE_INVALID', '价格非法');
        $price = (int)$price;
        if ($price < 1) trade_fail('PRICE_INVALID', '价格必须 ≥1');
        db_begin_write();
        try {
            $blob = db_lock_save($pdo, $uid);
            if ($blob === null) trade_fail('NO_SAVE', '请先同步一次存档再上架');
            trade_expire_sweep($pdo); // 嵌套加入本事务
            $st = $pdo->prepare("SELECT COUNT(*) FROM trades WHERE seller_id = ? AND status = 'listed'");
            $st->execute([$uid]);
            if ((int)$st->fetchColumn() >= TRADE_MAX_LISTED) {
                trade_fail('LIST_LIMIT', '在售挂单已达上限（' . TRADE_MAX_LISTED . '）');
            }
            $wh = $blob['warehouse'] ?? [];
            if (!is_array($wh)) $wh = [];
            $idx = -1;
            foreach ($wh as $i => $it) {
                if (is_array($it) && (string)($it['id'] ?? '') === (string)$itemId) { $idx = $i; break; }
            }
            if ($idx < 0) trade_fail('ITEM_NOT_FOUND', '仓库中没有该物品（可能已上架或已出售）');

            // 事务内复查：防同一物品重复上架（客户端旧档重传时）
            $st = $pdo->prepare("SELECT item_json FROM trades WHERE seller_id = ? AND status = 'listed'");
            $st->execute([$uid]);
            foreach ($st->fetchAll() as $r) {
                $jj = json_decode((string)$r['item_json'], true);
                if (is_array($jj) && (string)($jj['id'] ?? '') === (string)$itemId) {
                    trade_fail('ALREADY_LISTED', '该物品已在售');
                }
            }

            $item = $wh[$idx];
            [$lo, $hi] = trade_price_bounds($item);
            if ($price < $lo || $price > $hi) {
                trade_fail('PRICE_RANGE', '价格超出允许区间 [' . $lo . ', ' . $hi . ']');
            }

            array_splice($wh, $idx, 1);
            $blob['warehouse'] = $wh;
            trade_put_blob($pdo, $uid, $blob);

            $now = time();
            $st = $pdo->prepare(
                'INSERT INTO trades (seller_id, item_json, price, status, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$uid, json_encode($item, JSON_UNESCAPED_UNICODE), $price, 'listed', $now, $now + TRADE_EXPIRE_SEC]);
            $tid = (int)$pdo->lastInsertId();

            trade_settle_add($pdo, $uid, $tid, 0, $now);
            ac_log($uid, 'TRADE_LIST', ['trade_id' => $tid, 'price' => $price]);
            db_commit();
        } catch (TradeFlowEx $e) {
            db_rollback();
            throw $e;
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        return ['ok' => true, 'trade_id' => $tid, 'price' => $price, 'bounds' => [$lo, $hi]];
    } catch (TradeFlowEx $e) {
        return ['ok' => false, 'err' => $e->tErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        if (db_is_deadlock($e)) return ['ok' => false, 'err' => 'DB_DEADLOCK', 'msg' => 'deadlock retry'];
        error_log('[fanren2] trade_list: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P10 wrapper：死锁最多重试 2 次 */
function trade_list_item(int $uid, $itemId, $price): array
{
    for ($i = 0; $i < 3; $i++) {
        $r = trade_list_item_once($uid, $itemId, $price);
        if (($r['err'] ?? '') !== 'DB_DEADLOCK') return $r;
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/**
 * 浏览 GET /api/trades {page, limit, kind, quality, sort, mine}
 * 不暴露 seller_id（只显示卖家名）；mine=1 时只看自己的挂单（含已售/已撤/过期）。
 */
function trade_browse(array $in, int $uid): array
{
    $pdo = db();
    trade_expire_sweep($pdo);
    $page  = max(1, (int)($in['page'] ?? 1));
    $limit = min(50, max(1, (int)($in['limit'] ?? 20)));
    $mine  = !empty($in['mine']);
    $kind  = trim((string)($in['kind'] ?? ''));
    $qual  = trim((string)($in['quality'] ?? ''));
    $sort  = (string)($in['sort'] ?? 'new');

    if ($mine) {
        $st = $pdo->prepare(
            'SELECT t.*, u.name AS seller_name, (s.claimed_at IS NOT NULL) AS claimed ' .
            'FROM trades t JOIN users u ON u.id = t.seller_id ' .
            'LEFT JOIN trade_settle s ON s.trade_id = t.id AND s.user_id = t.seller_id AND s.amount > 0 ' .
            'WHERE t.seller_id = ? ORDER BY t.id DESC LIMIT 200'
        );
        $st->execute([$uid]);
    } else {
        $st = $pdo->prepare(
            "SELECT t.*, u.name AS seller_name FROM trades t JOIN users u ON u.id = t.seller_id " .
            "WHERE t.status = 'listed' ORDER BY t.id DESC LIMIT 500"
        );
        $st->execute();
    }
    $rows = $st->fetchAll();

    $list = [];
    foreach ($rows as $t) {
        $item = json_decode((string)$t['item_json'], true);
        if (!is_array($item)) continue;
        if ($kind !== '' && (string)($item['kind'] ?? '') !== $kind) continue;
        if ($qual !== '' && (string)($item['quality'] ?? '') !== $qual) continue;
        $list[] = [
            'id'          => (int)$t['id'],
            'price'       => (int)$t['price'],
            'status'      => (string)$t['status'],
            'claimed'     => !empty($t['claimed']),
            'seller_name' => (string)$t['seller_name'],
            'created_at'  => (int)$t['created_at'],
            'expires_at'  => (int)$t['expires_at'],
            'item'        => trade_item_view($item),
        ];
    }
    if ($sort === 'price_asc') {
        usort($list, fn($a, $b) => $a['price'] <=> $b['price']);
    } elseif ($sort === 'price_desc') {
        usort($list, fn($a, $b) => $b['price'] <=> $a['price']);
    }
    $total = count($list);
    $pages = max(1, (int)ceil($total / $limit));
    $page  = min($page, $pages);
    $slice = array_slice($list, ($page - 1) * $limit, $limit);
    return ['ok' => true, 'list' => $slice, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/**
 * 购买 POST /api/trades/:id/buy —— 单事务：
 * 买家灵石 -= price；卖家灵石 += floor(price*0.95)；税销毁；
 * 物品进买家仓库；status=sold。
 */
function trade_buy(int $buyerId, int $tradeId): array
{
    $pdo = db();
    trade_expire_sweep($pdo);
    db_begin_write();
    try {
        $st = $pdo->prepare('SELECT * FROM trades WHERE id = ? LIMIT 1');
        $st->execute([$tradeId]);
        $t = $st->fetch();
        if (!$t || $t['status'] !== 'listed') trade_fail('TRADE_UNAVAILABLE', '该挂单已售出/已撤下/已过期');
        $sellerId = (int)$t['seller_id'];
        if ($sellerId === $buyerId) trade_fail('CANNOT_BUY_OWN', '不能购买自己的挂单');
        $price = (int)$t['price'];
        if ($price < 1) trade_fail('TRADE_UNAVAILABLE', '挂单价格异常');

        $item = json_decode((string)$t['item_json'], true);
        if (!is_array($item)) trade_fail('TRADE_UNAVAILABLE', '挂单物品数据异常');

        $bb = trade_get_blob($pdo, $buyerId);
        if ($bb === null) trade_fail('NO_SAVE', '请先同步一次存档再购买');
        if ((int)($bb['stones'] ?? 0) < $price) trade_fail('INSUFFICIENT_STONES', '灵石不足');

        $sb = trade_get_blob($pdo, $sellerId);
        if ($sb === null) trade_fail('SELLER_NO_SAVE', '卖家存档异常，请稍后再试');

        $net = (int)floor($price * 0.95); // 税 5% 直接销毁

        $bb['stones'] = (int)$bb['stones'] - $price;
        $bwh = $bb['warehouse'] ?? [];
        if (!is_array($bwh)) $bwh = [];
        $iid = (string)($item['id'] ?? '');
        $found = false;
        foreach ($bwh as $x) {
            if (is_array($x) && (string)($x['id'] ?? '') === $iid) { $found = true; break; }
        }
        if (!$found) $bwh[] = $item;
        $bb['warehouse'] = $bwh;
        trade_put_blob($pdo, $buyerId, $bb);

        // 卖家收入不写 blob，只记 pending 流水，卖家 claim 后才计入本地（防 PUT 覆盖丢失）
        $st = $pdo->prepare("UPDATE trades SET status = 'sold' WHERE id = ? AND status = 'listed'");
        $st->execute([$tradeId]);
        if ($st->rowCount() !== 1) trade_fail('TRADE_UNAVAILABLE', '该挂单已被抢购');

        trade_settle_add($pdo, $buyerId, $tradeId, -$price, time());
        trade_settle_add($pdo, $sellerId, $tradeId, $net, null);
        ac_log($buyerId, 'TRADE_BUY', ['trade_id' => $tradeId, 'price' => $price]);
        ac_log($sellerId, 'TRADE_SELL', ['trade_id' => $tradeId, 'price' => $price, 'net' => $net]);
        db_commit();
        return [
            'ok' => true, 'price' => $price, 'net' => $net, 'tax' => $price - $net,
            'item' => trade_item_view($item),
        ];
    } catch (TradeFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->tErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] trade_buy: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 撤单 POST /api/trades/:id/cancel —— 仅卖家本人，物品退回其仓库 */
function trade_cancel(int $uid, int $tradeId): array
{
    $pdo = db();
    trade_expire_sweep($pdo);
    db_begin_write();
    try {
        $st = $pdo->prepare('SELECT * FROM trades WHERE id = ? LIMIT 1');
        $st->execute([$tradeId]);
        $t = $st->fetch();
        if (!$t || $t['status'] !== 'listed') trade_fail('TRADE_UNAVAILABLE', '该挂单已售出/已撤下/已过期');
        if ((int)$t['seller_id'] !== $uid) trade_fail('NOT_OWNER', '只能撤下自己的挂单');

        $item = json_decode((string)$t['item_json'], true);
        if (!is_array($item)) trade_fail('TRADE_UNAVAILABLE', '挂单物品数据异常');

        $sb = trade_get_blob($pdo, $uid);
        if ($sb === null) trade_fail('NO_SAVE', '存档异常');
        $wh = $sb['warehouse'] ?? [];
        if (!is_array($wh)) $wh = [];
        $iid = (string)($item['id'] ?? '');
        $found = false;
        foreach ($wh as $x) {
            if (is_array($x) && (string)($x['id'] ?? '') === $iid) { $found = true; break; }
        }
        if (!$found) $wh[] = $item;
        $sb['warehouse'] = $wh;
        trade_put_blob($pdo, $uid, $sb);

        $st = $pdo->prepare("UPDATE trades SET status = 'cancelled' WHERE id = ? AND status = 'listed'");
        $st->execute([$tradeId]);
        if ($st->rowCount() !== 1) trade_fail('TRADE_UNAVAILABLE', '撤单失败');

        trade_settle_add($pdo, $uid, $tradeId, 0, time());
        ac_log($uid, 'TRADE_CANCEL', ['trade_id' => $tradeId]);
        db_commit();
        return ['ok' => true, 'item' => trade_item_view($item)];
    } catch (TradeFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->tErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] trade_cancel: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 领取售出收入 POST /api/trades/:id/claim —— 仅卖家本人，该单 sold 且未领取。
 * 收入以 pending 记在 trade_settle（claimed_at IS NULL），claim 后置 claimed_at=now 并返回金额，
 * 客户端收到后计入本地灵石并立即同步存档。幂等：重复领取返回 ALREADY_CLAIMED。
 */
function trade_claim(int $uid, int $tradeId): array
{
    $pdo = db();
    db_begin_write();
    try {
        $st = $pdo->prepare('SELECT * FROM trades WHERE id = ? LIMIT 1');
        $st->execute([$tradeId]);
        $t = $st->fetch();
        if (!$t || $t['status'] !== 'sold') trade_fail('TRADE_UNAVAILABLE', '该挂单未售出或已处理');
        if ((int)$t['seller_id'] !== $uid) trade_fail('NOT_OWNER', '只能领取自己的售出收入');

        $st = $pdo->prepare('SELECT id, amount, claimed_at FROM trade_settle WHERE trade_id = ? AND user_id = ? AND amount > 0 LIMIT 1');
        $st->execute([$tradeId, $uid]);
        $row = $st->fetch();
        if (!$row) trade_fail('NOT_FOUND', '没有待领取的收入');
        if ($row['claimed_at'] !== null) trade_fail('ALREADY_CLAIMED', '该笔收入已领取');

        $now = time();
        $u = $pdo->prepare('UPDATE trade_settle SET claimed_at = ? WHERE id = ? AND claimed_at IS NULL');
        $u->execute([$now, (int)$row['id']]);
        if ($u->rowCount() !== 1) trade_fail('ALREADY_CLAIMED', '该笔收入已领取');

        ac_log($uid, 'TRADE_CLAIM', ['trade_id' => $tradeId, 'amount' => (int)$row['amount']]);
        db_commit();
        return ['ok' => true, 'amount' => (int)$row['amount'], 'trade_id' => $tradeId];
    } catch (TradeFlowEx $e) {
        db_rollback();
        return ['ok' => false, 'err' => $e->tErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] trade_claim: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/* ============================================================
 * P11：宝石合成服务端化（3 合 1、5 阶封顶、GEM_BASE 基线不动）
 * 蓝本机制依据（仅结构参考）：孔位限定 t_jewel_embed_pos、跨类型转换 t_jewel_transform、
 * 熔炼 t_smelt_category/type/plan（含“宝石进阶”“宝石合成”两类）。
 * 事务内校验：同种同级、数量 ≥3、宝石来源合法（kind=宝石、gemLv 与服务端估值 60×lv 一致）；
 * 扣 3 发 1、写日志；每日上限 10 次（p11_daily，api_ops.php）；失败不扣材料。
 * 客户端按返回合并后 pushSave（或 GET 同步），本地不再直接改宝石。
 * ============================================================ */
const P11_GEM_SYNTH_LIMIT = 10;
const P11_GEM_NAMES = [
    'ri' => '日曜石', 'yue' => '月曜石', 'jin' => '金曜石', 'huo' => '火曜石',
    'luohou' => '罗睺石', 'mu' => '木曜石', 'shui' => '水曜石', 'jidu' => '计都石', 'tu' => '土曜石',
];
const P11_GEM_LV_NAMES = ['', '一曜', '二曜', '三曜', '四曜', '五曜'];

function p11_gem_synth(int $uid, $gemType, $gemLv): array
{
    $t = (string)$gemType;
    $lv = (int)$gemLv;
    if (!isset(P11_GEM_NAMES[$t]) || $lv < 1 || $lv > 4) {
        return ['ok' => false, 'err' => 'BAD_GEM', 'msg' => '宝石种类或等级非法（合成封顶 5 阶）'];
    }
    $pdo = db();
    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法合成'];
        }
        $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
        $matched = [];
        foreach ($wh as $idx => $it) {
            if (!is_array($it)) {
                continue;
            }
            /* 来源合法：kind、gemType、gemLv、服务端估值 60×lv 四项一致 */
            if ((string)($it['kind'] ?? '') === '宝石'
                && (string)($it['gemType'] ?? '') === $t
                && (int)($it['gemLv'] ?? 0) === $lv
                && (int)($it['value'] ?? 0) === 60 * $lv) {
                $matched[] = $idx;
            }
        }
        if (count($matched) < 3) {
            db_rollback();
            return ['ok' => false, 'err' => 'INSUFFICIENT', 'msg' => '同种同级宝石不足 3 颗'];
        }
        $bump = p11_daily_bump($pdo, $uid, 'gem_synth', P11_GEM_SYNTH_LIMIT);
        if (!$bump['ok']) {
            db_rollback();
            return $bump;
        }
        $take = array_slice($matched, 0, 3);
        $removed = [];
        foreach ($take as $idx) {
            $removed[] = (string)($wh[$idx]['id'] ?? '');
        }
        $drop = array_flip($take);
        $newWh = [];
        foreach ($wh as $idx => $it) {
            if (!isset($drop[$idx])) {
                $newWh[] = $it;
            }
        }
        $item = [
            'name' => P11_GEM_NAMES[$t] . '·' . P11_GEM_LV_NAMES[$lv + 1],
            'kind' => '宝石', 'value' => 60 * ($lv + 1), 'rare' => true,
            'gemType' => $t, 'gemLv' => $lv + 1, 'id' => 'p11-' . bin2hex(random_bytes(6)),
        ];
        $newWh[] = $item;
        $blob['warehouse'] = array_values($newWh);
        /* 写回 version+1（p11_put_blob 在 api_ops.php，与 trade_put_blob 的不升版区分开） */
        if (function_exists('p11_put_blob')) {
            p11_put_blob($pdo, $uid, $blob);
        } else {
            trade_put_blob($pdo, $uid, $blob);
        }
        if (function_exists('ac_log')) {
            ac_log($uid, 'P11_GEM_SYNTH', ['gemType' => $t, 'gemLv' => $lv]);
        }
        db_commit();
        return ['ok' => true, 'removed' => $removed, 'item' => $item, 'used_today' => $bump['count']];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p11_gem_synth: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/* ============================================================
 * P11 装备子系统补齐（镶嵌服务端化 / 摘除 / 打孔 / 熔炼 / 重铸）
 * 全部仿 p11_gem_synth 事务模板：db_lock_save 锁存档 → 校验 → 改 blob →
 * p11_put_blob 写回 version+1 → ac_log 记账 → db_commit，校验失败 db_rollback。
 * 日次计数 p11_daily_bump fail-closed（表缺失则报错不执行）；校验失败或
 * 日次封顶均不扣材料、不扣灵石。客户端一律按返回合并后 pushSave，不本地先改。
 * holes 口径：存量无 holes 字段的装备视为 3（不降级）；新装备 holes 初始 0
 * （由客户端 equipItem 落盘，服务端只认读到的 holes，缺失按 3 计）。
 * 淬炼材料：复用仓库已有 kind='淬炼材' 物品，不新增物品类型；熔炼返还
 * 材料固定用已有淬炼材物品（与仓库现有材料同 kind）。
 * ============================================================ */
const P11_EMBED_LIMIT = 30;
const P11_GEM_REMOVE_LIMIT = 30;
const P11_HOLE_LIMIT = 10;
const P11_MELT_LIMIT = 30;
const P11_RECAST_LIMIT = 20;
const P11_GEAR_SLOTS = ['兵', '佩', '防', '足'];
const P11_HOLE_COST = [0 => 100, 1 => 300, 2 => 800]; // 下标=当前孔数，结果孔数=下标+1
const P11_MELT_RETURN = ['白' => 0, '绿' => 1, '蓝' => 2, '紫' => 3, '橙' => 5];
const P11_RECAST_ATTRS = ['atk', 'hp', 'def', 'crit'];
const P11_RECAST_PCTS = [0.02, 0.03, 0.04, 0.05, 0.06];

function p11_gear_idx(array $blob, string $slot): int
{
    $gear = is_array($blob['gear'] ?? null) ? $blob['gear'] : [];
    foreach ($gear as $i => $g) {
        if (is_array($g) && (string)($g['slot'] ?? '') === $slot) return $i;
    }
    return -1;
}

function p11_holes(array $g): int
{
    if (!isset($g['holes'])) return 3; // 存量无字段视为 3，不降级
    $h = (int)$g['holes'];
    return max(0, min(3, $h));
}

function p11_temper_idx(array $wh): int
{
    foreach ($wh as $i => $it) {
        if (is_array($it) && (string)($it['kind'] ?? '') === '淬炼材') return $i;
    }
    return -1;
}

function p11_gem_item(string $t, int $lv): array
{
    // 名称与估值一律由服务端常量重建，不采信客户端传的名称/价值
    return [
        'name' => P11_GEM_NAMES[$t] . '·' . P11_GEM_LV_NAMES[$lv],
        'kind' => '宝石', 'value' => 60 * $lv, 'rare' => true,
        'gemType' => $t, 'gemLv' => $lv, 'id' => 'p11-' . bin2hex(random_bytes(6)),
    ];
}

function p11_save_after_op($pdo, int $uid, array $blob, string $action, array $detail): array
{
    if (function_exists('p11_put_blob')) {
        p11_put_blob($pdo, $uid, $blob);
    } else {
        trade_put_blob($pdo, $uid, $blob);
    }
    if (function_exists('ac_log')) ac_log($uid, $action, $detail);
    db_commit();
    return ['ok' => true];
}

/** P0 镶嵌 POST /api/gems/embed {slot, gemType, gemLv}，日次 30 */
function p11_gem_embed(int $uid, $slot, $gemType, $gemLv): array
{
    $slot = (string)$slot;
    $t = (string)$gemType;
    $lv = (int)$gemLv;
    if (!in_array($slot, P11_GEAR_SLOTS, true)) {
        return ['ok' => false, 'err' => 'BAD_SLOT', 'msg' => '装备槽位非法'];
    }
    if (!isset(P11_GEM_NAMES[$t]) || $lv < 1 || $lv > 5) {
        return ['ok' => false, 'err' => 'BAD_GEM', 'msg' => '宝石种类或等级非法'];
    }
    $pdo = db();
    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法镶嵌'];
        }
        $gi = p11_gear_idx($blob, $slot);
        if ($gi < 0) {
            db_rollback();
            return ['ok' => false, 'err' => 'GEAR_NOT_FOUND', 'msg' => '该槽位没有装备'];
        }
        $g = $blob['gear'][$gi];
        $holes = p11_holes($g);
        $sockets = is_array($g['sockets'] ?? null) ? $g['sockets'] : [];
        if (count($sockets) >= $holes) {
            db_rollback();
            return ['ok' => false, 'err' => 'SOCKET_FULL', 'msg' => '宝石孔已满'];
        }
        $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
        $wi = -1;
        foreach ($wh as $i => $it) {
            // 宝石在仓库且 kind/类型/等级/服务端估值（60×lv）四项一致
            if (is_array($it) && (string)($it['kind'] ?? '') === '宝石'
                && (string)($it['gemType'] ?? '') === $t
                && (int)($it['gemLv'] ?? 0) === $lv
                && (int)($it['value'] ?? 0) === 60 * $lv) {
                $wi = $i;
                break;
            }
        }
        if ($wi < 0) {
            db_rollback();
            return ['ok' => false, 'err' => 'INSUFFICIENT', 'msg' => '仓库中没有该宝石'];
        }
        $bump = p11_daily_bump($pdo, $uid, 'embed', P11_EMBED_LIMIT);
        if (!$bump['ok']) {
            db_rollback();
            return $bump;
        }
        $removed = (string)($wh[$wi]['id'] ?? '');
        array_splice($wh, $wi, 1);
        $sockets[] = ['t' => $t, 'lv' => $lv];
        $g['sockets'] = $sockets;
        $g['holes'] = $holes; // 存量缺失时落盘为 3，之后读写一致
        $blob['gear'][$gi] = $g;
        $blob['warehouse'] = array_values($wh);
        p11_save_after_op($pdo, $uid, $blob, 'P11_GEM_EMBED', ['slot' => $slot, 'gemType' => $t, 'gemLv' => $lv]);
        return ['ok' => true, 'slot' => $slot, 'holes' => $holes, 'sockets' => $sockets,
            'removed' => $removed, 'used_today' => $bump['count']];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p11_gem_embed: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P0 摘除 POST /api/gems/remove {slot, socketIndex}，日次 30，无损耗 */
function p11_gem_remove(int $uid, $slot, $socketIndex): array
{
    $slot = (string)$slot;
    $si = (int)$socketIndex;
    if (!in_array($slot, P11_GEAR_SLOTS, true)) {
        return ['ok' => false, 'err' => 'BAD_SLOT', 'msg' => '装备槽位非法'];
    }
    $pdo = db();
    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法摘除'];
        }
        $gi = p11_gear_idx($blob, $slot);
        if ($gi < 0) {
            db_rollback();
            return ['ok' => false, 'err' => 'GEAR_NOT_FOUND', 'msg' => '该槽位没有装备'];
        }
        $g = $blob['gear'][$gi];
        $sockets = is_array($g['sockets'] ?? null) ? $g['sockets'] : [];
        if ($si < 0 || $si >= count($sockets)) {
            db_rollback();
            return ['ok' => false, 'err' => 'BAD_SOCKET', 'msg' => '孔位序号无效'];
        }
        $bump = p11_daily_bump($pdo, $uid, 'gem_remove', P11_GEM_REMOVE_LIMIT);
        if (!$bump['ok']) {
            db_rollback();
            return $bump;
        }
        $sock = $sockets[$si];
        $t = (string)($sock['t'] ?? '');
        $lv = (int)($sock['lv'] ?? 1);
        if (!isset(P11_GEM_NAMES[$t]) || $lv < 1 || $lv > 5) {
            db_rollback();
            return ['ok' => false, 'err' => 'BAD_GEM', 'msg' => '孔内宝石数据异常'];
        }
        array_splice($sockets, $si, 1);
        $g['sockets'] = $sockets;
        $blob['gear'][$gi] = $g;
        $item = p11_gem_item($t, $lv); // 服务端常量重建名称与估值，不采信客户端
        $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
        $wh[] = $item;
        $blob['warehouse'] = array_values($wh);
        p11_save_after_op($pdo, $uid, $blob, 'P11_GEM_REMOVE', ['slot' => $slot, 'socketIndex' => $si]);
        return ['ok' => true, 'slot' => $slot, 'sockets' => $sockets, 'item' => $item,
            'used_today' => $bump['count']];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p11_gem_remove: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P1 打孔 POST /api/gear/hole {slot}，日次 10；每次 +1 上限 3，成功率 100% */
function p11_gear_hole(int $uid, $slot): array
{
    $slot = (string)$slot;
    if (!in_array($slot, P11_GEAR_SLOTS, true)) {
        return ['ok' => false, 'err' => 'BAD_SLOT', 'msg' => '装备槽位非法'];
    }
    $pdo = db();
    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法打孔'];
        }
        $gi = p11_gear_idx($blob, $slot);
        if ($gi < 0) {
            db_rollback();
            return ['ok' => false, 'err' => 'GEAR_NOT_FOUND', 'msg' => '该槽位没有装备'];
        }
        $g = $blob['gear'][$gi];
        $holes = p11_holes($g);
        if ($holes >= 3) {
            db_rollback();
            return ['ok' => false, 'err' => 'HOLE_MAX', 'msg' => '孔位已达上限 3'];
        }
        // 费用按结果孔数递增：开第 1 孔 100、第 2 孔 300、第 3 孔 800（下标=当前孔数）
        $cost = P11_HOLE_COST[$holes] ?? 800;
        $stones = (int)($blob['stones'] ?? 0);
        if ($stones < $cost) {
            db_rollback();
            return ['ok' => false, 'err' => 'INSUFFICIENT_STONES', 'msg' => '灵石不足（需 ' . $cost . '）'];
        }
        $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
        $ti = p11_temper_idx($wh);
        if ($ti < 0) {
            db_rollback();
            return ['ok' => false, 'err' => 'INSUFFICIENT_MATERIAL', 'msg' => '仓库中没有淬炼材料'];
        }
        $bump = p11_daily_bump($pdo, $uid, 'hole', P11_HOLE_LIMIT);
        if (!$bump['ok']) {
            db_rollback();
            return $bump;
        }
        $blob['stones'] = $stones - $cost;
        array_splice($wh, $ti, 1);
        $blob['warehouse'] = array_values($wh);
        $g['holes'] = $holes + 1;
        $blob['gear'][$gi] = $g;
        p11_save_after_op($pdo, $uid, $blob, 'P11_GEAR_HOLE', ['slot' => $slot, 'holes' => $holes + 1, 'cost' => $cost]);
        return ['ok' => true, 'slot' => $slot, 'holes' => $holes + 1, 'cost' => $cost,
            'stones' => $blob['stones'], 'used_today' => $bump['count']];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p11_gear_hole: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P1 熔炼 POST /api/gear/melt {warehouseId}，日次 30；仅仓库内装备可熔 */
function p11_gear_melt(int $uid, $warehouseId): array
{
    $wid = (string)$warehouseId;
    $pdo = db();
    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法熔炼'];
        }
        $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
        $wi = -1;
        foreach ($wh as $i => $it) {
            if (is_array($it) && (string)($it['id'] ?? '') === $wid) { $wi = $i; break; }
        }
        // 不在仓库即不可熔：穿戴中装备已离仓，同样落入此分支被拒，不扣任何物
        if ($wi < 0) {
            db_rollback();
            return ['ok' => false, 'err' => 'ITEM_NOT_FOUND', 'msg' => '仓库中没有该装备（穿戴中装备不可熔炼）'];
        }
        $item = $wh[$wi];
        if ((string)($item['kind'] ?? '') !== '装备') {
            db_rollback();
            return ['ok' => false, 'err' => 'NOT_EQUIP', 'msg' => '只有装备可以熔炼'];
        }
        $bump = p11_daily_bump($pdo, $uid, 'melt', P11_MELT_LIMIT);
        if (!$bump['ok']) {
            db_rollback();
            return $bump;
        }
        $quality = (string)($item['quality'] ?? '白');
        $nMat = P11_MELT_RETURN[$quality] ?? 0;
        $value = (int)($item['value'] ?? 0);
        $lv = (int)($item['lv'] ?? 0);
        // 返还：品质档材料份数 + 价值 50% 灵石 + 强化每级 20 灵石（不返满）
        $gain = (int)floor($value * 0.5) + $lv * 20;
        array_splice($wh, $wi, 1);
        $mats = [];
        for ($k = 0; $k < $nMat; $k++) {
            $m = ['name' => '玄铁精', 'kind' => '淬炼材', 'value' => 90, 'rare' => true,
                'id' => 'p11-melt-' . bin2hex(random_bytes(6))];
            $wh[] = $m;
            $mats[] = $m;
        }
        $blob['warehouse'] = array_values($wh);
        $blob['stones'] = (int)($blob['stones'] ?? 0) + $gain;
        p11_save_after_op($pdo, $uid, $blob, 'P11_GEAR_MELT', ['warehouseId' => $wid, 'quality' => $quality, 'gain' => $gain, 'materials' => $nMat]);
        return ['ok' => true, 'stones_gain' => $gain, 'stones' => $blob['stones'],
            'materials' => $nMat, 'items' => $mats, 'used_today' => $bump['count']];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p11_gear_melt: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** P1 重铸 POST /api/gear/recast {slot}，日次 20；必出新值，无失败分支 */
function p11_gear_recast(int $uid, $slot): array
{
    $slot = (string)$slot;
    if (!in_array($slot, P11_GEAR_SLOTS, true)) {
        return ['ok' => false, 'err' => 'BAD_SLOT', 'msg' => '装备槽位非法'];
    }
    $pdo = db();
    db_begin_write();
    try {
        $blob = db_lock_save($pdo, $uid);
        if ($blob === null) {
            db_rollback();
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '暂无存档，无法重铸'];
        }
        $gi = p11_gear_idx($blob, $slot);
        if ($gi < 0) {
            db_rollback();
            return ['ok' => false, 'err' => 'GEAR_NOT_FOUND', 'msg' => '该槽位没有装备'];
        }
        $stones = (int)($blob['stones'] ?? 0);
        if ($stones < 300) {
            db_rollback();
            return ['ok' => false, 'err' => 'INSUFFICIENT_STONES', 'msg' => '灵石不足（需 300）'];
        }
        $wh = is_array($blob['warehouse'] ?? null) ? $blob['warehouse'] : [];
        $ti = p11_temper_idx($wh);
        if ($ti < 0) {
            db_rollback();
            return ['ok' => false, 'err' => 'INSUFFICIENT_MATERIAL', 'msg' => '仓库中没有淬炼材料'];
        }
        $bump = p11_daily_bump($pdo, $uid, 'recast', P11_RECAST_LIMIT);
        if (!$bump['ok']) {
            db_rollback();
            return $bump;
        }
        // 服务端掷骰：属性 4 选 1、幅度 5 档（2%~6%），旧附加直接被覆盖
        $attr = P11_RECAST_ATTRS[random_int(0, count(P11_RECAST_ATTRS) - 1)];
        $pct = P11_RECAST_PCTS[random_int(0, count(P11_RECAST_PCTS) - 1)];
        $blob['stones'] = $stones - 300;
        array_splice($wh, $ti, 1);
        $blob['warehouse'] = array_values($wh);
        $g = $blob['gear'][$gi];
        $g['affix'] = ['attr' => $attr, 'pct' => $pct];
        $blob['gear'][$gi] = $g;
        p11_save_after_op($pdo, $uid, $blob, 'P11_GEAR_RECAST', ['slot' => $slot, 'attr' => $attr, 'pct' => $pct]);
        return ['ok' => true, 'slot' => $slot, 'affix' => ['attr' => $attr, 'pct' => $pct],
            'stones' => $blob['stones'], 'used_today' => $bump['count']];
    } catch (Throwable $e) {
        db_rollback();
        error_log('[fanren2] p11_gear_recast: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
