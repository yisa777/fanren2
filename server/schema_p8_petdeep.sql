-- 凡人修真2 · P8 灵兽深线表结构（MySQL 8 / MariaDB，与 schema.sql 同方言）
-- 心情/羁绊/兽魂/放养全部服务端记账；beast_idx 对应存档 blob.beast.list 下标（不另建宠物表）。
CREATE TABLE IF NOT EXISTS petdeep_beasts (
    user_id          BIGINT UNSIGNED NOT NULL COMMENT '用户 id',
    beast_idx        INT UNSIGNED NOT NULL COMMENT '存档 beast.list 下标',
    mood             INT NOT NULL DEFAULT 60 COMMENT '心情 0-100，每小时 -1',
    bond             INT NOT NULL DEFAULT 10 COMMENT '羁绊 0-100，每天 -1',
    soul             INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '兽魂（满级灵兽放养结算所得）',
    star             INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '通灵星级，上限 5',
    last_interact_at INT UNSIGNED NOT NULL COMMENT '衰减锚点（服务端 time）',
    day              CHAR(10) NOT NULL COMMENT '当日日期（UTC），用于每日上限重置',
    pet_today        INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '当日抚摸次数，上限 5',
    feed_today       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '当日喂养次数，上限 3',
    foster_tier      INT NULL COMMENT '放养档 0=2h 1=6h 2=12h，NULL=未放养',
    foster_until     INT UNSIGNED NULL COMMENT '放养到期时间（服务端 time）',
    updated_at       INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, beast_idx),
    KEY idx_petdeep_foster (foster_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='灵兽深线状态';

CREATE TABLE IF NOT EXISTS petdeep_log (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '用户 id',
    action     VARCHAR(32) NOT NULL COMMENT 'interact_pet/interact_feed/foster_start/foster_recall/foster_claim/star_up',
    detail     TEXT COMMENT 'JSON 摘要（灵兽下标、档位）',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time（放养日上限按此统计）',
    KEY idx_petdeep_log_user (user_id, action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='灵兽深线审计日志';
