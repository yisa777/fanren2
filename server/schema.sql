-- 凡人修真2 后端表结构（MySQL 8 / MariaDB）
-- 建库：CREATE DATABASE fanren2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 用户表
CREATE TABLE IF NOT EXISTS users (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(32)  NOT NULL UNIQUE COMMENT '用户名，唯一',
    pass_hash  VARCHAR(255) NOT NULL COMMENT 'bcrypt 哈希',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    updated_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    KEY idx_users_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户表';

-- 登录 token 表（存 sha256(token) 哈希，不存明文）
CREATE TABLE IF NOT EXISTS tokens (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    token_hash CHAR(64) NOT NULL UNIQUE COMMENT 'sha256(token) hex',
    expires_at INT UNSIGNED NOT NULL COMMENT '过期时间，服务端 time()',
    created_at INT UNSIGNED NOT NULL,
    KEY idx_tokens_user (user_id),
    CONSTRAINT fk_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='登录 token 表';

-- 存档表（每用户一条，PUT 时覆盖 + version 自增）
CREATE TABLE IF NOT EXISTS saves (
    user_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT '关联 users.id',
    blob       MEDIUMTEXT NOT NULL COMMENT '存档 JSON，≤512KB',
    version    INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '上传次数自增',
    updated_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    CONSTRAINT fk_saves_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='存档表';

-- 心跳状态表（反作弊：服务端差分 + 速率检查）
CREATE TABLE IF NOT EXISTS ac_hb (
    user_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT '关联 users.id',
    kills      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '上次心跳累计击杀',
    total_exp  BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '上次心跳总经验（含等级折算）',
    stones     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '上次心跳灵石',
    hb_at      INT UNSIGNED NOT NULL COMMENT '上次心跳服务端 time()',
    CONSTRAINT fk_ac_hb_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='反作弊心跳状态';

-- 风控日志（反作弊：只记元信息，不记完整存档）
CREATE TABLE IF NOT EXISTS ops_log (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    action     VARCHAR(32) NOT NULL COMMENT 'LEVEL_MISMATCH / STAT_MISMATCH / RATE_EXCEEDED / HB_RATE_EXCEEDED',
    detail     TEXT COMMENT 'JSON 摘要',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    KEY idx_ops_user (user_id),
    KEY idx_ops_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='风控日志';

-- ============================================================
-- P2 交易行（2026-10-06）：寄售模式，税率 5%（税直接销毁）
-- 全部 IF NOT EXISTS，老库重导安全
-- ============================================================

-- 交易行挂单
CREATE TABLE IF NOT EXISTS trades (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    seller_id  BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    item_json  TEXT NOT NULL COMMENT '物品快照 JSON',
    price      INT UNSIGNED NOT NULL COMMENT '售价（灵石整数）',
    status     VARCHAR(16) NOT NULL DEFAULT 'listed' COMMENT 'listed=在售/sold=已售/cancelled=已撤/expired=过期',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    expires_at INT UNSIGNED NOT NULL COMMENT '到期时间，服务端 time()（上架+7天）',
    KEY idx_trades_status (status, expires_at),
    KEY idx_trades_seller (seller_id),
    KEY idx_trades_browse (status, id DESC) COMMENT 'P7：浏览页 WHERE status=listed ORDER BY id DESC',
    CONSTRAINT fk_trades_seller FOREIGN KEY (seller_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='交易行挂单';

-- idx_trades_browse（兼容写法：索引不存在才加，老库重导安全；MySQL 8 支持 DESC，MariaDB 会忽略为 ASC，仍可用）
SET @__has_tb := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trades' AND INDEX_NAME = 'idx_trades_browse'
);
SET @__alter_tb := IF(@__has_tb = 0,
    'ALTER TABLE trades ADD KEY idx_trades_browse (status, id DESC)',
    'SELECT 1');
PREPARE __stmt_tb FROM @__alter_tb;
EXECUTE __stmt_tb;
DEALLOCATE PREPARE __stmt_tb;

-- 交易流水（反作弊用：PUT 速率校验时把服务端流水计入灵石上界）
CREATE TABLE IF NOT EXISTS trade_settle (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    trade_id   BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '关联 trades.id，0=非交易记账',
    amount     INT NOT NULL COMMENT '灵石净变动，可正可负',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    claimed_at INT UNSIGNED NULL DEFAULT NULL COMMENT '卖家领取时间，pending 时为 NULL',
    KEY idx_settle_user (user_id, created_at),
    KEY idx_settle_trade (trade_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='交易行资金流水';

-- trade_settle.trade_id（兼容写法：列已存在则跳过，老库重导安全）
SET @__has_tid := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trade_settle' AND COLUMN_NAME = 'trade_id'
);
SET @__alter_tid := IF(@__has_tid = 0,
    'ALTER TABLE trade_settle ADD COLUMN trade_id BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''关联 trades.id''',
    'SELECT 1');
PREPARE __stmt_tid FROM @__alter_tid;
EXECUTE __stmt_tid;
DEALLOCATE PREPARE __stmt_tid;

-- trade_settle.claimed_at（兼容写法：列已存在则跳过，老库重导安全）
SET @__has_claimed := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trade_settle' AND COLUMN_NAME = 'claimed_at'
);
SET @__alter_claimed := IF(@__has_claimed = 0,
    'ALTER TABLE trade_settle ADD COLUMN claimed_at INT UNSIGNED NULL DEFAULT NULL COMMENT ''卖家领取时间''',
    'SELECT 1');
PREPARE __stmt_claimed FROM @__alter_claimed;
EXECUTE __stmt_claimed;
DEALLOCATE PREPARE __stmt_claimed;

-- ============================================================
-- 以下为 Phase 3c 占位：仙盟、PVP 相关表，暂不建表
-- ============================================================
-- guilds:  仙盟
--   id, name(唯一), leader_id, notice, level, created_at
-- guild_members: 仙盟成员
--   guild_id, user_id, role(盟主/长老/成员), joined_at  (PK: guild_id+user_id)
-- pvp_records: PVP 战报
--   id, attacker_id, defender_id, winner_id, replay(JSON 摘要),
--   rating_delta, created_at
-- pvp_seasons: 赛季/段位快照（如需要）

-- ============================================================
-- P1 运营化：管理后台 + 公告/邮件/活动 相关表（2026-10-06）
-- 全部 IF NOT EXISTS，老库重导安全
-- ============================================================

-- 管理员表（后台独立 session 登录，与游戏 token 体系隔离）
CREATE TABLE IF NOT EXISTS admins (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username   VARCHAR(32)  NOT NULL UNIQUE COMMENT '管理员账号，唯一',
    pass_hash  VARCHAR(255) NOT NULL COMMENT 'bcrypt 哈希',
    role       VARCHAR(16)  NOT NULL DEFAULT 'admin' COMMENT 'super=超级管理员/admin=普通管理员',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    KEY idx_admins_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='管理后台账号';

-- 公告表
CREATE TABLE IF NOT EXISTS announces (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title      VARCHAR(60)   NOT NULL COMMENT '标题≤60字',
    content    VARCHAR(2000) NOT NULL COMMENT '正文≤2000字',
    starts_at  INT UNSIGNED NOT NULL COMMENT '生效开始，服务端 time()',
    ends_at    INT UNSIGNED NOT NULL COMMENT '生效结束，服务端 time()',
    created_at INT UNSIGNED NOT NULL,
    KEY idx_ann_window (starts_at, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='游戏内公告';

-- 邮件表（user_id=0 为全服邮件）
CREATE TABLE IF NOT EXISTS mails (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id     BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=全服邮件，否则为玩家 id',
    title       VARCHAR(60)   NOT NULL COMMENT '标题≤60字',
    content     VARCHAR(2000) NOT NULL COMMENT '正文≤2000字',
    attachments TEXT          NOT NULL DEFAULT '[]' COMMENT 'JSON 数组 [{kind:stones|fate|pills|tokens, amount}]',
    is_read     TINYINT       NOT NULL DEFAULT 0 COMMENT '个人邮件：1=已领取；全服邮件以 mail_claims 为准',
    created_at  INT UNSIGNED  NOT NULL,
    KEY idx_mails_user (user_id),
    KEY idx_mails_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='玩家邮件';

-- 全服邮件领取记录（每人限领一次；个人邮件用 mails.is_read）
CREATE TABLE IF NOT EXISTS mail_claims (
    mail_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 mails.id',
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '领取玩家 id',
    claimed_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (mail_id, user_id),
    KEY idx_mclaim_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='全服邮件领取记录';

-- 系统配置（活动开关等，k/v 键值）
CREATE TABLE IF NOT EXISTS sys_config (
    k          VARCHAR(64) NOT NULL PRIMARY KEY COMMENT '配置键，如 double_exp / double_drop',
    v          TEXT        NOT NULL COMMENT 'JSON 值，如 {"on":1,"starts_at":0,"ends_at":0}',
    updated_at INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='系统配置（活动开关）';

-- 活动开关默认值（INSERT IGNORE，老库重导不覆盖已有配置）
INSERT IGNORE INTO sys_config (k, v, updated_at) VALUES
    ('double_exp',  '{"on":0,"starts_at":0,"ends_at":0}', UNIX_TIMESTAMP()),
    ('double_drop', '{"on":0,"starts_at":0,"ends_at":0}', UNIX_TIMESTAMP());

-- 后台操作审计日志
CREATE TABLE IF NOT EXISTS admin_log (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_id   BIGINT UNSIGNED NOT NULL COMMENT '关联 admins.id',
    action     VARCHAR(64) NOT NULL COMMENT '操作类型，如 login/ban/announce_add',
    detail     TEXT COMMENT '操作摘要',
    created_at INT UNSIGNED NOT NULL,
    KEY idx_alog_admin (admin_id),
    KEY idx_alog_action (action),
    KEY idx_alog_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='后台操作审计日志';

-- users.banned 封禁标志（兼容写法：列已存在则跳过，老库重导安全）
SET @__has_banned := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'banned'
);
SET @__alter_banned := IF(@__has_banned = 0,
    'ALTER TABLE users ADD COLUMN banned TINYINT NOT NULL DEFAULT 0 COMMENT ''封禁标志：1=封禁''',
    'SELECT 1');
PREPARE __stmt_banned FROM @__alter_banned;
EXECUTE __stmt_banned;
DEALLOCATE PREPARE __stmt_banned;
-- 凡人修真2 · P3 排行榜缓存表（2026-10-06）
-- IF NOT EXISTS，老库重导安全；插入位置：schema.sql 末尾（sys_config 段之后）

CREATE TABLE IF NOT EXISTS rank_cache (
    board      VARCHAR(16)  NOT NULL COMMENT '榜单：power=战力/level=等级/realm=境界',
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    name       VARCHAR(32)  NOT NULL COMMENT '用户名快照（刷新时 JOIN users 取）',
    score      INT          NOT NULL COMMENT '榜单分数',
    updated_at INT UNSIGNED NOT NULL COMMENT '本次刷新时间，服务端 time()',
    PRIMARY KEY (board, user_id),
    KEY idx_rank_board (board, score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='排行榜缓存（10分钟懒刷新）';
-- 凡人修真2 · 赛季系统建表（P3-赛季）
-- 生产（MySQL）执行；老库重导安全（含 IF NOT EXISTS）
-- SQLite 本地测试时把 BIGINT UNSIGNED→INTEGER、AUTO_INCREMENT→AUTOINCREMENT、INT UNSIGNED→INT 即可

CREATE TABLE IF NOT EXISTS seasons (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(40)   NOT NULL COMMENT '如：第1赛季',
    starts_at  INT UNSIGNED  NOT NULL COMMENT '赛季开始（unix 时间）',
    ends_at    INT UNSIGNED  NOT NULL COMMENT '赛季结束（unix 时间，+90天）',
    status     VARCHAR(16)   NOT NULL DEFAULT 'active' COMMENT 'active=进行中 settling=结算中 closed=已结束',
    KEY idx_seasons_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='赛季';

CREATE TABLE IF NOT EXISTS season_rewards (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    season_id  BIGINT UNSIGNED NOT NULL COMMENT '被结算的赛季 id',
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '获奖玩家 id',
    tier       VARCHAR(8)      NOT NULL COMMENT 't1=第1-3名 t2=第4-10名 t3=第11-100名',
    granted_at INT UNSIGNED    NOT NULL COMMENT '发放时间（unix 时间）',
    KEY idx_sr_season (season_id),
    KEY idx_sr_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='赛季结算奖励记录';

-- 三档奖励默认配置（JSON：t1/t2/t3 各含 name/fate/pills/tokens）
-- 老库重导不覆盖已有配置（INSERT IGNORE）
INSERT IGNORE INTO sys_config (k, v, updated_at) VALUES
('season_reward_tiers',
 '{"t1":{"name":"第1-3名","fate":200,"pills":10,"tokens":30},'
 '"t2":{"name":"第4-10名","fate":100,"pills":5,"tokens":15},'
 '"t3":{"name":"第11-100名","fate":40,"pills":2,"tokens":5}}',
 UNIX_TIMESTAMP());
-- 凡人修真2 · P3 异步斗法表结构（MySQL 版；SQLite 测试时把 AUTO_INCREMENT 改为 AUTOINCREMENT 即可）
-- 注意：rank_cache 表由排行榜 worker 负责建（P3 排行榜），本文件只含斗法三表。

CREATE TABLE IF NOT EXISTS pvp_defense (
    user_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT '关联 users.id',
    name       VARCHAR(32)  NOT NULL COMMENT '用户名快照',
    level      INT          NOT NULL COMMENT '上报时等级',
    classKey   VARCHAR(16)  NOT NULL COMMENT '职业 key',
    atk        INT          NOT NULL COMMENT '快照攻击（ac_expected_stats 独立重算校验）',
    hp         INT          NOT NULL COMMENT '快照气血',
    def        INT          NOT NULL COMMENT '快照防御',
    score      INT          NOT NULL DEFAULT 0 COMMENT '竞技分：胜+10/败+2',
    updated_at INT UNSIGNED NOT NULL COMMENT '服务端 time()'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='斗法防守快照';

CREATE TABLE IF NOT EXISTS pvp_log (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    attacker_id BIGINT UNSIGNED NOT NULL COMMENT '挑战方 users.id',
    defender_id BIGINT UNSIGNED NOT NULL COMMENT '防守方 users.id',
    win         TINYINT       NOT NULL COMMENT '1=攻方胜/0=攻方败',
    created_at  INT UNSIGNED  NOT NULL COMMENT '服务端 time()',
    KEY idx_pl_a (attacker_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='斗法对局日志';

CREATE TABLE IF NOT EXISTS pvp_daily (
    user_id BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    day     CHAR(10)        NOT NULL COMMENT '日期 Y-m-d',
    count   INT             NOT NULL DEFAULT 0 COMMENT '当日挑战次数，上限 5',
    PRIMARY KEY (user_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='斗法每日挑战计数';

-- ============================================================
-- P4 聊天系统（2026-10-06）
-- ============================================================
CREATE TABLE IF NOT EXISTS chat_msgs (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    channel    VARCHAR(16)  NOT NULL COMMENT 'world=世界/faction=阵营/guild=宗门',
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id（服务端 token 取）',
    name       VARCHAR(64)  NOT NULL COMMENT '用户名快照',
    content    VARCHAR(600) NOT NULL COMMENT '内容≤200字，敏感词已替换为***',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    KEY idx_chat_ch (channel, id),
    CONSTRAINT fk_chat_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='聊天记录';
SET @__has_muted := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'muted_until');
SET @__alter_muted := IF(@__has_muted = 0, 'ALTER TABLE users ADD COLUMN muted_until INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''禁言到期时间，服务端 time()，0=未禁言''', 'SELECT 1');
PREPARE __stmt_muted FROM @__alter_muted;
EXECUTE __stmt_muted;
DEALLOCATE PREPARE __stmt_muted;
INSERT IGNORE INTO sys_config (k, v, updated_at) VALUES ('chat_badwords', '["傻逼","脑残","白痴","蠢货","废物","垃圾","混蛋","王八","贱人","狗娘养","草泥马","他妈的","去死","找死","杀你全家","外挂","代练","骗子","黄赌毒","嫖娼"]', UNIX_TIMESTAMP());

-- ============================================================
-- P4 宗门服务端化（2026-10-06）
-- ============================================================
CREATE TABLE IF NOT EXISTS guilds (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(32)  NOT NULL UNIQUE COMMENT '宗门名，2-12字，唯一',
    leader_id  BIGINT UNSIGNED NOT NULL COMMENT '宗主 users.id',
    level      INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '宗门等级',
    funds      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '宗门资金（累计捐献）',
    created_at INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    KEY idx_guilds_leader (leader_id),
    CONSTRAINT fk_guilds_leader FOREIGN KEY (leader_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='宗门';
CREATE TABLE IF NOT EXISTS guild_members (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    guild_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 guilds.id',
    user_id     BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id，全局唯一',
    role        VARCHAR(16)  NOT NULL DEFAULT 'disciple' COMMENT 'leader=宗主/elder=长老/disciple=弟子',
    contributed INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '累计捐献灵石',
    joined_at   INT UNSIGNED NOT NULL COMMENT '服务端 time()',
    UNIQUE KEY uq_gm_user (user_id),
    KEY idx_gm_guild (guild_id),
    CONSTRAINT fk_gm_guild FOREIGN KEY (guild_id) REFERENCES guilds (id) ON DELETE CASCADE,
    CONSTRAINT fk_gm_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='宗门成员';

-- ============================================================
-- P4 签到 + 成就（2026-10-06）
-- ============================================================
CREATE TABLE IF NOT EXISTS sign_ins (
    user_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT '关联 users.id',
    last_day   CHAR(10)        NOT NULL COMMENT '上次签到日期 Y-m-d（服务端日期）',
    streak     INT             NOT NULL DEFAULT 0 COMMENT '连续签到天数'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每日签到';
CREATE TABLE IF NOT EXISTS achieve_claims (
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    ach_id     VARCHAR(32)     NOT NULL COMMENT '成就 id（如 lv_10）',
    claimed_at INT UNSIGNED    NOT NULL COMMENT '领取时间，服务端 time()',
    PRIMARY KEY (user_id, ach_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='成就领取记录';

-- ============================================================
-- P6 斗法战报重算（2026-10-06）
-- ============================================================
CREATE TABLE IF NOT EXISTS battle_logs (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    attacker_id BIGINT UNSIGNED NOT NULL,
    defender_id BIGINT UNSIGNED NOT NULL,
    seed        INT UNSIGNED NOT NULL,
    formula     VARCHAR(16) NOT NULL DEFAULT 'duel-v1',
    atk_snap    TEXT NOT NULL,          -- JSON {atk,hp,def,level}
    def_snap    TEXT NOT NULL,          -- JSON {atk,hp,def,level,name}
    battle_log  MEDIUMTEXT NULL,        -- JSON {seed, formula, rounds:[...]}，settle 时写入
    claimed_win TINYINT NULL,           -- 客户端声称的胜负
    verified    TINYINT NOT NULL DEFAULT 0, -- 0未验/1抽查通过/2全量重算通过/3重算失败判负
    reported    TINYINT NOT NULL DEFAULT 0,
    created_at  INT UNSIGNED NOT NULL,
    settled_at  INT UNSIGNED NULL,
    KEY idx_bl_a (attacker_id), KEY idx_bl_d (defender_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='斗法战报（3c 第一阶段）';

-- ============ P8: schema_p8_cave.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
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

-- ============ P8: schema_p8_fishing.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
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

-- ============ P8: schema_p8_wboss.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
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

-- ============ P8: schema_p8_auction.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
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

-- ============ P8: schema_p8_guildquest.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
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

-- ============ P8: schema_p8_seclusion.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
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

-- ============ P8: schema_p8_petdeep.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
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

-- ============ P8: schema_p8_breakrisk.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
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

-- ============ P8: schema_p8_dungeonchoice.sql (appended by integration, CREATE TABLE IF NOT EXISTS) ============
-- 凡人修真2 · P8 副本抉择（轻量版）表结构
-- 用法：由 coordinator 在部署时追加到 server/schema.sql 之后执行，或单独执行本文件。
-- 注意：本文件为 MySQL 版；本地 SQLite 冒烟（server/test_p8_dungeonchoice.sh）
-- 用同名字段的 SQLite 等价建表（INTEGER PRIMARY KEY AUTOINCREMENT、REAL 代替
-- DECIMAL），字段名、唯一键语义与本文件一致。
CREATE TABLE IF NOT EXISTS dungeon_choices (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  run_id VARCHAR(128) NOT NULL COMMENT '副本局标识 dc:<副本序号>:<层数>:<日期>:<当日序号>',
  dungeon TINYINT NOT NULL DEFAULT 0 COMMENT '副本序号 0-3（诛神塔/十绝诛仙阵/五行神殿/降魔古殿）',
  layer INT NOT NULL DEFAULT 1,
  pick VARCHAR(16) NOT NULL COMMENT 'zhen 镇守 / duan 断后 / duo 夺宝',
  mult DECIMAL(5,2) NOT NULL COMMENT '服务端核定的奖励倍率',
  risk DECIMAL(5,2) NOT NULL COMMENT '服务端核定的本局反噬概率',
  created_at INT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_dungeon_choices_user_run (user_id, run_id),
  KEY idx_dungeon_choices_user (user_id),
  KEY idx_dungeon_choices_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============ P9: ac_daily_gains (appended, CREATE TABLE IF NOT EXISTS) ============
-- 凡人修真2 · P9 存档日累计表（MySQL 8 / MariaDB，与 P8 追加段格式一致）
-- 用途：速率检查“当日累计 + 本次增量 ≤ 当日上限”的累计账本；day 为服务端自然日 Y-m-d
-- （与 guildquest/signin 的 day 口径一致）；stones/exp/kills 为当日正增量累计。
-- 旧库未重导时服务端代码对该表查询/记账全部 try/catch fail-open，只走 elapsed 比例上限。
CREATE TABLE IF NOT EXISTS ac_daily_gains (
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    day        CHAR(10)        NOT NULL COMMENT '服务端自然日 Y-m-d',
    stones     INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT '当日灵石正增量累计',
    exp        INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT '当日总经验正增量累计',
    kills      INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT '当日击杀正增量累计',
    updated_at INT UNSIGNED    NOT NULL COMMENT '服务端 time()',
    PRIMARY KEY (user_id, day),
    KEY idx_acdaily_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='存档日累计（P9 速率按日封顶）';

-- ============ P10: 举报追回 / 重修 / 限流（appended） ============
-- pvp_clawbacks：举报追回记账（log_id 唯一，防二次追回）
CREATE TABLE IF NOT EXISTS pvp_clawbacks (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    log_id        BIGINT UNSIGNED NOT NULL UNIQUE COMMENT 'battle_logs.id',
    attacker_id   BIGINT UNSIGNED NOT NULL COMMENT '被追回方',
    fate_deducted INT             NOT NULL DEFAULT 0 COMMENT '实际扣减气运（已领取分支；未领取分支为 0）',
    mail_state    VARCHAR(16)     NOT NULL COMMENT 'voided=胜场邮件已作废 / deducted=已从 blob 扣减',
    created_at    INT UNSIGNED    NOT NULL COMMENT '服务端 time()',
    KEY idx_pvp_clawbacks_attacker (attacker_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='PvP 举报追回（P10/S4）';

-- auth_attempts：G11 注册/登录限流记账
CREATE TABLE IF NOT EXISTS auth_attempts (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind       VARCHAR(16)     NOT NULL COMMENT 'register=成功注册/login_try=登录尝试/login_fail=登录失败',
    ip         VARCHAR(64)     NOT NULL DEFAULT '' COMMENT '来源 IP',
    name       VARCHAR(32)     NOT NULL DEFAULT '' COMMENT '登录失败时为账号名，其余为空',
    created_at INT UNSIGNED    NOT NULL COMMENT '服务端 time()',
    KEY idx_auth_ip_kind (ip, kind, created_at),
    KEY idx_auth_name_kind (name, kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='注册/登录限流记账（P10/G11）';

-- MySQL 8 无 ADD COLUMN IF NOT EXISTS：以下两列用 information_schema 判定后执行，重复导入安全。
SET @p10_has_rebirth := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'rebirth_at');
SET @p10_ddl := IF(@p10_has_rebirth = 0, 'ALTER TABLE users ADD COLUMN rebirth_at INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''重修时间戳（服务端秒）''', 'SELECT 1');
PREPARE p10_stmt FROM @p10_ddl; EXECUTE p10_stmt; DEALLOCATE PREPARE p10_stmt;
SET @p10_has_settle := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'battle_logs' AND COLUMN_NAME = 'settle_mail_id');
SET @p10_ddl := IF(@p10_has_settle = 0, 'ALTER TABLE battle_logs ADD COLUMN settle_mail_id BIGINT UNSIGNED NULL COMMENT ''胜场邮件 id（举报追回用）''', 'SELECT 1');
PREPARE p10_stmt FROM @p10_ddl; EXECUTE p10_stmt; DEALLOCATE PREPARE p10_stmt;

-- ============================================================
-- P11：通用日次计数（宝石合成 / 寻宝 / 答题共用；在线奖励暂缓未用）
-- 全部 IF NOT EXISTS，老库重导安全
-- ============================================================
CREATE TABLE IF NOT EXISTS p11_daily (
    user_id    BIGINT UNSIGNED NOT NULL COMMENT '关联 users.id',
    kind       VARCHAR(32) NOT NULL COMMENT 'gem_synth / treasure / quiz',
    day        CHAR(10) NOT NULL COMMENT '服务端日期 YYYY-MM-DD',
    count      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '当日累计次数',
    PRIMARY KEY (user_id, kind, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='P11 通用日次计数';
