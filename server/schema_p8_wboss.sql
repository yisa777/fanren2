-- 凡人修真2 · P8 世界 Boss 分工制（MySQL 8 / MariaDB，全部 IF NOT EXISTS，老库重导安全）
-- 命名全部用 wboss_ 前缀，与单人首领 boss.js / wboss 存档字段无冲突。
-- 服务端时间：starts_at / ends_at 均为服务端 time()（秒）。

-- 世界 Boss 场次：每窗口一行，window_key 唯一（同一窗口并发建场靠唯一键去重）
CREATE TABLE IF NOT EXISTS wboss_events (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    window_key VARCHAR(64)  NOT NULL UNIQUE COMMENT 'YYYY-MM-DD-HH 当日窗口',
    name       VARCHAR(32)  NOT NULL COMMENT 'Boss 名（沿用本游戏已有首领名）',
    hp_max     INT UNSIGNED NOT NULL COMMENT '全服共享总血量',
    hp         INT UNSIGNED NOT NULL COMMENT '剩余血量（服务端为准）',
    vuln       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '破幡累计增伤百分点，上限 50',
    rage       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '狂暴值 0-100，降 Boss 承伤',
    formation  INT UNSIGNED NOT NULL DEFAULT 50 COMMENT '全服阵势 0-100，抬全服承伤',
    starts_at  INT UNSIGNED NOT NULL COMMENT '窗口开始（服务端时间）',
    ends_at    INT UNSIGNED NOT NULL COMMENT '窗口结束（服务端时间）',
    status     VARCHAR(16)  NOT NULL DEFAULT 'open' COMMENT 'open=进行中/settled=已结算',
    settled_at INT UNSIGNED NULL DEFAULT NULL COMMENT '结算时间',
    created_at INT UNSIGNED NOT NULL,
    KEY idx_wboss_status (status, ends_at),
    KEY idx_wboss_window (window_key)
) COMMENT='世界 Boss 场次';

-- 个人贡献：每场每人一行，last_action/streak 供服务端算重复行动递减
CREATE TABLE IF NOT EXISTS wboss_contrib (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 wboss_events.id',
    user_id     BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    total       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '累计贡献',
    actions     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '累计行动次数',
    last_action VARCHAR(16)  NOT NULL DEFAULT '' COMMENT '上次行动',
    streak      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '连续同行动次数',
    last_at     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '上次行动服务端时间（冷却用）',
    created_at  INT UNSIGNED NOT NULL,
    UNIQUE (event_id, user_id),
    KEY idx_wboss_contrib_event (event_id, total DESC),
    KEY idx_wboss_contrib_user (user_id)
) COMMENT='世界 Boss 个人贡献';

-- 结算奖励：每场每人一行，mail_id 指向 mails.id，重复结算靠唯一键 + 状态位拦截
CREATE TABLE IF NOT EXISTS wboss_rewards (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id   BIGINT UNSIGNED NOT NULL COMMENT '关联 wboss_events.id',
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    tier       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=参与/1/2/3 贡献档',
    stones     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '邮件灵石附件',
    fate       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '邮件气运附件',
    mail_id    BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '结算邮件 id',
    created_at INT UNSIGNED NOT NULL,
    UNIQUE (event_id, user_id),
    KEY idx_wboss_rewards_user (user_id)
) COMMENT='世界 Boss 结算奖励';
