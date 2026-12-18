-- 凡人修真2 · P8 洞府经营表结构（MySQL 8 / MariaDB）
-- 全部 IF NOT EXISTS，老库重导安全；与 server/schema.sql 同风格。
-- 注意：本文件只建 P8 洞府表，不改任何已存在表。

-- 洞府主表：每用户一条，lines_json 存五线等级
CREATE TABLE IF NOT EXISTS caves (
    user_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT '关联 users.id',
    lines_json TEXT NOT NULL COMMENT '五线等级 JSON：lingmai/jingshi/danfang/qishi/dazhen',
    is_public  TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=公开可拜访',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    updated_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    CONSTRAINT fk_caves_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='洞府主表';

-- 药园地块：开辟时建 7 块（基础 2 + 灵脉最多 5），status=empty/growing
CREATE TABLE IF NOT EXISTS cave_plots (
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    plot       TINYINT UNSIGNED NOT NULL COMMENT '地块序号 0~6',
    seed       VARCHAR(32) NULL DEFAULT NULL COMMENT '种子 key：julingcao/qingyuzhi/zijinshen',
    planted_at INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '播种服务端 time()',
    done_at    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '成熟服务端 time()',
    status     VARCHAR(16) NOT NULL DEFAULT 'empty' COMMENT 'empty=空/growing=生长中',
    PRIMARY KEY (user_id, plot),
    KEY idx_cave_plots_user (user_id),
    CONSTRAINT fk_cave_plots_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='洞府药园地块';

-- 每日采药计数：服务端日期判定，日上限 12
CREATE TABLE IF NOT EXISTS cave_daily (
    user_id  BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    day      CHAR(10) NOT NULL COMMENT '服务端日期 YYYY-MM-DD',
    harvests INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, day),
    CONSTRAINT fk_cave_daily_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='洞府每日采药计数';

-- 洞府留言：仅 target_id（对方）可读；day 字段用于每日上限判定
CREATE TABLE IF NOT EXISTS cave_msgs (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sender_id   BIGINT UNSIGNED NOT NULL COMMENT '留言人，取自 token',
    sender_name VARCHAR(64) NOT NULL COMMENT '留言人用户名快照',
    target_id   BIGINT UNSIGNED NOT NULL COMMENT '洞府主人',
    content     VARCHAR(600) NOT NULL COMMENT '内容≤200字，敏感词已替换为***',
    day         CHAR(10) NOT NULL COMMENT '服务端日期 YYYY-MM-DD',
    created_at  INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    KEY idx_cave_msgs_target (target_id, id DESC),
    KEY idx_cave_msgs_sender_day (sender_id, day),
    CONSTRAINT fk_cave_msgs_sender FOREIGN KEY (sender_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_cave_msgs_target FOREIGN KEY (target_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='洞府拜访留言';
