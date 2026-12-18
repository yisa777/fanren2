-- 凡人修真2 · P8 深度闭关建表（MySQL 8 / MariaDB）
-- 全部 IF NOT EXISTS，老库重导安全；SQLite 本地测试时把 BIGINT UNSIGNED→INTEGER、
-- AUTO_INCREMENT→AUTOINCREMENT、INT UNSIGNED→INT 即可（见 test_p8_seclusion.sh）。
-- 同一时间只能有一段 status='active' 的会话（服务端 start 时事务内复查）；
-- 每日最多完成 1 次：settled_day + status IN ('settled','early') 计次。

CREATE TABLE IF NOT EXISTS seclusion_sessions (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id      BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    hours        INT             NOT NULL COMMENT '档位：4/8/12',
    started_at   INT UNSIGNED    NOT NULL COMMENT '开始时间，服务端 time()',
    ends_at      INT UNSIGNED    NOT NULL COMMENT '到期时间 = started_at + hours*3600',
    status       VARCHAR(16)     NOT NULL DEFAULT 'active' COMMENT 'active=进行中/settled=到期结算/early=强行出关',
    start_level  INT             NOT NULL DEFAULT 1 COMMENT '开始时等级（收益按此等级 xpNeed 计）',
    start_kills  INT             NOT NULL DEFAULT 0 COMMENT '开始时累计击杀（审计快照）',
    start_exp    INT             NOT NULL DEFAULT 0 COMMENT '开始时剩余经验（审计快照）',
    settled_at   INT UNSIGNED    NULL COMMENT '结算时间，服务端 time()',
    settled_day  CHAR(10)        NULL COMMENT '结算日期 Y-m-d（每日完成 1 次计次用）',
    granted_json TEXT            NULL COMMENT '结算奖励 JSON {exp,cult,meridian}，幂等返回用',
    KEY idx_sec_user_status (user_id, status),
    KEY idx_sec_settled_day (user_id, settled_day),
    CONSTRAINT fk_sec_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='深度闭关会话';
