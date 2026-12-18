-- 凡人修真2 · P12 坐骑 + 经脉表结构（MySQL 8 / MariaDB；SQLite 测试时把 AUTO_INCREMENT 改为 AUTOINCREMENT）
-- 全部 IF NOT EXISTS；老库直接导入即可，不删旧表。

CREATE TABLE IF NOT EXISTS p12_state (
    user_id        INT NOT NULL PRIMARY KEY,
    last_accrual_at INT NOT NULL DEFAULT 0,
    qi_day         CHAR(10) NOT NULL DEFAULT '',
    qi_today       INT NOT NULL DEFAULT 0,
    feed_day       CHAR(10) NOT NULL DEFAULT '',
    feed_today     INT NOT NULL DEFAULT 0,
    root_day       CHAR(10) NOT NULL DEFAULT '',
    root_today     INT NOT NULL DEFAULT 0,
    updated_at     INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS p12_log (
    id         INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    action     VARCHAR(32) NOT NULL,
    detail     TEXT,
    created_at INT NOT NULL DEFAULT 0,
    KEY idx_p12_log_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
