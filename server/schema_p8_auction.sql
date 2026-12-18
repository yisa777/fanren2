-- 凡人修真2 · P8 拍卖行（MySQL 8 / MariaDB，全部 IF NOT EXISTS，老库重导安全）
-- 与固定价交易行 trades 并存：拍卖 24h 截止、价高者得、成交税 5% 销毁。
-- 命名全部用 auction_ 前缀；资金流水独立成 auction_settle，不复用 trade_settle
-- （trade_id 与 auction id 会撞号，复用会串账）。

-- 拍卖挂单：current_price/current_bidder_id 服务端为准，出价事务内更新
CREATE TABLE IF NOT EXISTS auctions (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    seller_id         BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    item_json         TEXT NOT NULL COMMENT '物品快照 JSON（上架时移出卖家仓库）',
    start_price       INT UNSIGNED NOT NULL COMMENT '起拍价（灵石整数）',
    current_price     INT UNSIGNED NOT NULL COMMENT '当前最高价（无人出价时 = 起拍价）',
    current_bidder_id BIGINT UNSIGNED NULL DEFAULT NULL COMMENT '当前最高出价人，NULL=无人出价',
    status            VARCHAR(16) NOT NULL DEFAULT 'active' COMMENT 'active=竞拍中/sold=已成交/unsold=流拍/cancelled=已撤',
    created_at        INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    ends_at           INT UNSIGNED NOT NULL COMMENT '截止时间 = 上架 + 24h（服务端时间）',
    settled_at        INT UNSIGNED NULL DEFAULT NULL COMMENT '结算时间',
    KEY idx_auc_status (status, ends_at),
    KEY idx_auc_seller (seller_id),
    KEY idx_auc_browse (status, id DESC)
) COMMENT='拍卖行挂单';

-- 出价记录：只记账不做资金依据，资金以 auctions.current_* + auction_settle 为准
CREATE TABLE IF NOT EXISTS auction_bids (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    auction_id BIGINT UNSIGNED NOT NULL COMMENT '关联 auctions.id',
    bidder_id  BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    amount     INT UNSIGNED NOT NULL COMMENT '出价（灵石整数）',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    KEY idx_auc_bids_auction (auction_id, id DESC),
    KEY idx_auc_bids_user (bidder_id)
) COMMENT='拍卖出价记录';

-- 拍卖资金流水（pending-claims 模式，复用交易行 claim 语义）：
-- 卖家成交净收入、被超越者的出价返还都记 amount>0、claimed_at=NULL 的行；
-- 客户端 claim 后才计入本地灵石并同步存档，防 PUT 覆盖丢失。
-- 同一拍品同一人可有多行（如多次被超越），claim 时按行全量结算。
CREATE TABLE IF NOT EXISTS auction_settle (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    auction_id BIGINT UNSIGNED NOT NULL COMMENT '关联 auctions.id',
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    amount     INT NOT NULL COMMENT '待领取灵石（正数）',
    kind       VARCHAR(16) NOT NULL DEFAULT 'sale' COMMENT 'sale=卖家成交收入/refund=被超越返还',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    claimed_at INT UNSIGNED NULL DEFAULT NULL COMMENT '领取时间，pending 时为 NULL',
    KEY idx_auc_settle_user (user_id, claimed_at),
    KEY idx_auc_settle_auction (auction_id)
) COMMENT='拍卖资金流水';
