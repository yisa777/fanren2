-- 全局日志落库（patched59）：客户端随存档上报的 glog 事件由 save_put 追加写入本表，
-- 供后端核对（按 user_id 查询玩家近期事件）。(user_id, client_ts, event) 唯一键负责
-- 重复 PUT 时的去重（INSERT IGNORE）。应用：mysql < sql/event_log.sql 或整库执行 schema.sql。
CREATE TABLE IF NOT EXISTS event_log (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id INT NOT NULL, client_ts BIGINT NOT NULL, event VARCHAR(200) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_user_evt (user_id, client_ts, event), KEY idx_user (user_id, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
