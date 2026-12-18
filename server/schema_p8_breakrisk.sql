-- 凡人修真2 · P8 突破风险状态表结构（MySQL 8 / MariaDB，与 schema.sql 同方言）
-- 虚弱 2 小时 / 心魔 4 小时，各上限 3 层；过期由服务端读取时清零，不依赖客户端时间。
CREATE TABLE IF NOT EXISTS breakrisk_state (
    user_id      BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT '用户 id',
    weak_stacks  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '虚弱层数，上限 3',
    weak_until   INT UNSIGNED NULL COMMENT '虚弱到期时间（服务端 time）',
    demon_stacks INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '心魔层数，上限 3',
    demon_until  INT UNSIGNED NULL COMMENT '心魔到期时间（服务端 time）',
    last_fail_key VARCHAR(64) NULL COMMENT '最近一次失败上报 client_key（幂等）',
    last_fail_at INT UNSIGNED NULL COMMENT '最近一次失败上报时间',
    updated_at   INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='突破风险状态';

CREATE TABLE IF NOT EXISTS breakrisk_log (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '用户 id',
    action     VARCHAR(32) NOT NULL COMMENT 'fail/cure_weak/cure_demon',
    detail     TEXT COMMENT 'JSON 摘要（挂层类型）',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time（失败限流按此统计）',
    KEY idx_breakrisk_log_user (user_id, action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='突破风险审计日志';
