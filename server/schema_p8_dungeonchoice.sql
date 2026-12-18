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
