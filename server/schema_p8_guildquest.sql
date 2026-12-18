-- 凡人修真2 · P8 宗门悬赏 + 宗门宝库建表（MySQL 8 / MariaDB）
-- 全部 IF NOT EXISTS，老库重导安全；SQLite 本地测试时把 BIGINT UNSIGNED→INTEGER、
-- AUTO_INCREMENT→AUTOINCREMENT、INT UNSIGNED→INT 即可（见 test_p8_guildquest.sh）。
-- 悬赏奖励与宝库兑换均复用 guild_members.contributed（个人宗门贡献），不另起货币；
-- 奖励不写 guilds.funds，不推宗门升级。

-- 每日悬赏进度（每人每天每悬赏一行；claimed=1 后重复领取只返回 ALREADY_CLAIMED）
CREATE TABLE IF NOT EXISTS guildquest_progress (
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    day        CHAR(10)        NOT NULL COMMENT '服务端日期 Y-m-d',
    quest_id   VARCHAR(32)     NOT NULL COMMENT '悬赏 id（见 GQ_QUEST_POOL）',
    kind       VARCHAR(16)     NOT NULL COMMENT 'donate/pvp/kills/trade/signin/chat',
    baseline   INT             NOT NULL DEFAULT 0 COMMENT '当日首次打开时的服务端快照基线',
    reward     INT             NOT NULL DEFAULT 0 COMMENT '奖励宗门贡献',
    progress   INT             NOT NULL DEFAULT 0 COMMENT '最后一次核验的进度',
    claimed    TINYINT         NOT NULL DEFAULT 0 COMMENT '1=已领取',
    updated_at INT UNSIGNED    NOT NULL COMMENT '服务端 time()',
    PRIMARY KEY (user_id, day, quest_id),
    KEY idx_gq_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='宗门每日悬赏进度';

-- 宝库日限购记账（每人每天每商品一行，count 为当日已购数）
CREATE TABLE IF NOT EXISTS guildquest_shop_log (
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    day        CHAR(10)        NOT NULL COMMENT '服务端日期 Y-m-d',
    item_id    VARCHAR(32)     NOT NULL COMMENT '商品 id（见 GQ_SHOP_ITEMS）',
    count      INT             NOT NULL DEFAULT 0 COMMENT '当日已购数量',
    PRIMARY KEY (user_id, day, item_id),
    KEY idx_gqshop_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='宗门宝库日限购记账';

-- 接口限流记账（每人每动作每分钟一行，count 上限 30，见 gq_rate_check）
CREATE TABLE IF NOT EXISTS guildquest_rate (
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    action     VARCHAR(16)     NOT NULL COMMENT 'claim/buy',
    minute     INT UNSIGNED    NOT NULL COMMENT 'floor(time()/60)',
    count      INT             NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, action, minute)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='宗门悬赏接口限流';
