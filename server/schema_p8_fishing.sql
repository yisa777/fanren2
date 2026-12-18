-- 凡人修真2 · P8 钓鱼小游戏表结构（MySQL 8 / MariaDB）
-- 全部 IF NOT EXISTS，老库重导安全；与 server/schema.sql 同风格。
-- 注意：本文件只建 P8 钓鱼表，不改任何已存在表。
-- 竿档以 fishing_profile 为准，不信任客户端存档 blob 的任何竿字段。

-- 钓鱼档案：每用户一条，竿档 0=青竹/1=银竹/2=金竹
CREATE TABLE IF NOT EXISTS fishing_profile (
    user_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT '关联 users.id',
    rod_tier   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=青竹竿/1=银竹竿/2=金竹竿',
    updated_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    CONSTRAINT fk_fish_profile_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='钓鱼档案（竿档服务端为准）';

-- 抛竿记录：鱼获在开竿时预抽入库（fish_key/rarity），提竿只揭示不重抽
CREATE TABLE IF NOT EXISTS fishing_casts (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    bait       VARCHAR(16) NOT NULL COMMENT 'cao=糙饵/ling=灵饵/xiang=香饵',
    fish_key   VARCHAR(32) NOT NULL COMMENT '预抽鱼 key',
    rarity     VARCHAR(16) NOT NULL COMMENT 'common/uncommon/rare',
    cast_at    INT UNSIGNED NOT NULL COMMENT '抛竿服务端 time()',
    done_at    INT UNSIGNED NOT NULL COMMENT '可提竿服务端 time()（cast_at+180）',
    status     VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT 'pending=进行中/collected=已结算',
    KEY idx_fish_casts_pending (user_id, status),
    KEY idx_fish_casts_user (user_id, id DESC),
    CONSTRAINT fk_fish_casts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='钓鱼抛竿记录';

-- 每日计数：casts=当日竿数（上限按竿档 5/10/15），cult=当日钓鱼修为（上限 120）
CREATE TABLE IF NOT EXISTS fishing_daily (
    user_id BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    day     CHAR(10) NOT NULL COMMENT '服务端日期 YYYY-MM-DD',
    casts   INT UNSIGNED NOT NULL DEFAULT 0,
    cult    INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, day),
    CONSTRAINT fk_fish_daily_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='钓鱼每日计数';

-- 鱼谱图鉴：钓到即点亮（first_at），集齐 8 条为集齐
CREATE TABLE IF NOT EXISTS fishing_codex (
    user_id  BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    fish_key VARCHAR(32) NOT NULL COMMENT '鱼 key',
    first_at INT UNSIGNED NOT NULL COMMENT '首次钓到服务端 time()',
    PRIMARY KEY (user_id, fish_key),
    CONSTRAINT fk_fish_codex_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='钓鱼图鉴';
