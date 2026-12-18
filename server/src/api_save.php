<?php
/**
 * 存档上传 / 下载
 * 上传校验（防脏数据进库）：
 *   1. blob 转成 JSON 字符串后 ≤ 512KB
 *   2. 必须是合法 JSON
 *   3. 顶层含 v（存档版本）和 player（玩家对象）字段
 *   4. player.level 为整数且在 1~120 之间
 * 每次上传 version 自增 1。
 * P9 乐观锁：客户端须在 blob 顶层带 expectedVersion（= 上次 save_get 返回的 version，
 * 或直接调用 save_put 的第 3 参数）；有存档行且 expectedVersion 缺失或不等于当前
 * version 时返回 VERSION_CONFLICT 且不写库；无存档行时接受任意版本（仍走首档基线校验）。
 * expectedVersion 不入库：写库前从 blob 中剔除。
 */
declare(strict_types=1);

const SAVE_MAX_BYTES = 512 * 1024; // 512KB

/** 存档上传：$blob 可为 JSON 字符串或已解码数组；$expectedVersion 为空时从 blob 顶层取 */
function save_put(int $uid, $blob, $expectedVersion = null): array
{
    $json = is_string($blob) ? $blob : json_encode($blob, JSON_UNESCAPED_UNICODE);
    if (!is_string($json) || $json === '') {
        return ['ok' => false, 'err' => 'BAD_BLOB', 'msg' => '存档内容为空'];
    }
    if (strlen($json) > SAVE_MAX_BYTES) {
        return ['ok' => false, 'err' => 'BLOB_TOO_LARGE', 'msg' => '存档超过512KB上限'];
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return ['ok' => false, 'err' => 'BAD_BLOB', 'msg' => '存档不是合法 JSON'];
    }
    if (!array_key_exists('v', $data) || !isset($data['player']) || !is_array($data['player'])) {
        return ['ok' => false, 'err' => 'BAD_BLOB', 'msg' => '存档缺少 v 或 player 字段'];
    }
    $level = $data['player']['level'] ?? null;
    if (!is_int($level) && !ctype_digit((string)$level)) {
        return ['ok' => false, 'err' => 'BAD_LEVEL', 'msg' => 'player.level 非法'];
    }
    $level = (int)$level;
    if ($level < 1 || $level > 120) {
        return ['ok' => false, 'err' => 'BAD_LEVEL', 'msg' => 'player.level 必须在 1~120 之间'];
    }

    // 反作弊强校验：等级↔经验自洽、面板自洽、收益速率（失败只拒收，不封号）
    // 注意顺序：先跑反作弊（保留原有 RATE_EXCEEDED 等错误码），再做乐观锁，
    // 且日累计记账只在写库成功后做，避免被拒 PUT 污染当日累计。
    $ac = ac_validate_save($uid, $data);
    if (!$ac['ok']) {
        return $ac;
    }

    $pdo = db();
    // 取当前版本号与旧档（旧档用于乐观锁比对与日累计记账）
    $st = $pdo->prepare('SELECT `blob`, version FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $row = $st->fetch();
    $oldData = null;
    if ($row && isset($row['blob'])) {
        $d = json_decode((string)$row['blob'], true);
        if (is_array($d)) $oldData = $d;
    }
    // P10/G9 重修 guard：savedAt（客户端毫秒戳，见 state.js buildSaveData）早于
    // users.rebirth_at（服务端秒戳）时拒收，防旧设备 30 秒自动上传复活旧档。
    // rebirth_at 列未建（DDL 未应用）时 fail-open（当作 0）；无 savedAt 的 blob 不触发。
    $rebirthAt = 0;
    try {
        $st2 = $pdo->prepare('SELECT rebirth_at FROM users WHERE id = ? LIMIT 1');
        $st2->execute([$uid]);
        $rr = $st2->fetch();
        if ($rr && isset($rr['rebirth_at'])) $rebirthAt = (int)$rr['rebirth_at'];
    } catch (Throwable $e) {
        $rebirthAt = 0;
    }
    if ($rebirthAt > 0 && isset($data['savedAt']) && is_numeric($data['savedAt'])) {
        $savedSec = (int)$data['savedAt'];
        if ($savedSec > 100000000000) $savedSec = (int)($savedSec / 1000); // 毫秒 → 秒
        if ($savedSec < $rebirthAt) {
            return ['ok' => false, 'err' => 'REBIRTH_STALE', 'msg' => '存档早于重修时间，已失效请重新开始'];
        }
    }
    // 乐观锁：有存档行时必须带等于当前 version 的 expectedVersion
    if ($row) {
        if ($expectedVersion === null && isset($data['expectedVersion'])) {
            $expectedVersion = $data['expectedVersion'];
        }
        if ($expectedVersion === null || (int)$expectedVersion !== (int)$row['version']) {
            return ['ok' => false, 'err' => 'VERSION_CONFLICT', 'msg' => '存档版本冲突，请先下载最新存档再上传'];
        }
    }
    // expectedVersion 不入库
    if (isset($data['expectedVersion'])) {
        unset($data['expectedVersion']);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    }
    // LINGGEN B1 + CHAPTER P1: linggen/lg_notice/quest_status/quest_marks/quest_meta
    // are server-authoritative; a client full-blob PUT (buildSaveData has no
    // linggen/quest field) must not wipe them. Preserve the stored values
    // whenever an old save exists.
    if ($oldData !== null) {
        $merged = false;
        foreach (['linggen', 'lg_notice', 'quest_status', 'quest_marks', 'quest_meta'] as $k) {
            if (array_key_exists($k, $oldData)) {
                $data[$k] = $oldData[$k];
                $merged = true;
            }
        }
        // LINGGEN B3: 大境界突破钩子（灵根设计 §3.1/§五）——境界只经客户端 PUT
        // 上行，新档大境界高于旧档即视为刚突破，给保留下来的 linggen 打
        // wash_window 戳（洗灵 7 天窗口起点，ms）。判定与打戳在灵根模块
        // lg_wash_stamp（纯函数）；模块缺失时跳过，不影响存档主流程。
        if ($merged && function_exists('lg_wash_stamp')) {
            $stamped = lg_wash_stamp($oldData, $data, time());
            if ($stamped !== null) {
                $data['linggen'] = $stamped;
            }
        }
        if ($merged) {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        }
    }
    $version = $row ? ((int)$row['version'] + 1) : 1;
    $now = time();
    // MySQL 用 ON DUPLICATE KEY；SQLite 本地测试用 INSERT OR REPLACE（按驱动自动选）
    $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $st = $pdo->prepare(
            'INSERT OR REPLACE INTO saves (user_id, `blob`, version, updated_at) VALUES (?, ?, ?, ?)'
        );
    } else {
        $st = $pdo->prepare(
            'INSERT INTO saves (user_id, `blob`, version, updated_at) VALUES (?, ?, ?, ?) ' .
            'ON DUPLICATE KEY UPDATE `blob` = VALUES(`blob`), version = VALUES(version), updated_at = VALUES(updated_at)'
        );
    }
    $st->execute([$uid, $json, $version, $now]);
    // 写库成功后记当日累计（表缺失时函数内部 fail-open，不影响返回）
    if (function_exists('ac_record_daily_gains')) {
        ac_record_daily_gains($uid, $data, $oldData);
    }
    // 全局日志落库（patched59）：客户端随存档上报的 glog（[{t,s}]）追加写入 event_log，
    // 供后端按账号核对事件。整段 fail-open：任何异常（含 event_log 表未建）都不得
    // 影响存档结果；重复 PUT 由 (user_id, client_ts, event) 唯一键去重。
    try {
        $glog = $data['glog'] ?? null;
        if (is_array($glog) && $glog !== []) {
            $evSql = $driver === 'sqlite'
                ? 'INSERT OR IGNORE INTO event_log (user_id, client_ts, event) VALUES (?, ?, ?)'
                : 'INSERT IGNORE INTO event_log (user_id, client_ts, event) VALUES (?, ?, ?)';
            $stEv = $pdo->prepare($evSql);
            foreach ($glog as $ev) {
                if (!is_array($ev)) continue;
                $evT = $ev['t'] ?? null;
                $evS = $ev['s'] ?? null;
                if (!is_numeric($evT) || (int)$evT <= 0) continue;
                if (!is_string($evS) || $evS === '') continue;
                if (function_exists('mb_strlen')) {
                    if (mb_strlen($evS) > 200) $evS = mb_substr($evS, 0, 200);
                } elseif (strlen($evS) > 200) {
                    $evS = substr($evS, 0, 200);
                }
                $stEv->execute([$uid, (int)$evT, $evS]);
            }
        }
    } catch (Throwable $e) {
        // 事件落库失败不影响存档
    }
    return ['ok' => true, 'version' => $version];
}

/**
 * 存档删除（重修转世）：单写事务内清理 + users 表记 rebirth_at + 吊销全部 token。
 * 必须清理：在售 trades（取消，物品随旧档消失不返还）、进行中 auctions（流拍，
 * 竞拍者按 refund 记 pending 可领）、trade_settle/auction_settle 未领取行（作废：
 * claimed_at 置 now，保留记录）、pvp_defense、个人 mails 未读（标已读作废，保留
 * 记录）、guildquest_progress/shop_log/rate、cave/cave_plots/cave_msgs（发送与接收
 * 均清）、petdeep_beasts、fishing 全套、seclusion_sessions、wboss_contrib/rewards、
 * breakrisk_state/log、dungeon_choices、achieve_claims、ac_hb、ac_daily_gains、
 * rank_cache、saves 本行、tokens 全行。
 * 必须保留：users 行、guild_members 与 contributed 累计、seasons/season_rewards、
 * pvp_log/battle_logs/ops_log、chat_msgs、mail_claims（全服邮件按人领取记录）。
 * 注意：petdeep_log、sign_ins、pvp_daily、auction_bids（他人拍品上的出价）不在
 * 任务清理清单内，默认保留；mail_claims 保留的残留边角：重修后首次领取旧全服
 * 邮件仍可能发生，属 bounded 旧邮件范畴。
 * rebirth_at 列未建时该 UPDATE 失败不阻断清理（DDL 应用后生效）。
 */
function save_delete(int $uid): array
{
    $pdo = db();
    $now = time();
    for ($attempt = 0; $attempt < 3; $attempt++) {
        db_begin_write();
        try {
            // 表缺失（老库/增量建表的测试库未建该表）时跳过该步，其余错误抛给外层回滚。
            // 与下方的 $tables 循环同口径：只忽略表缺失，不吞其他错误。
            $ignoreMissing = function (callable $fn) {
                try { $fn(); }
                catch (Throwable $te) {
                    $m = $te->getMessage();
                    if (stripos($m, 'no such table') === false && stripos($m, "doesn't exist") === false) throw $te;
                }
            };
            // 进行中拍品先给竞拍者记 refund pending，再统一流拍（物品随旧档消失不返还）
            $activeAuctions = [];
            $ignoreMissing(function () use ($pdo, $uid, &$activeAuctions) {
                $st = $pdo->prepare("SELECT id, current_bidder_id, current_price FROM auctions WHERE seller_id = ? AND status = 'active'");
                $st->execute([$uid]);
                $activeAuctions = $st->fetchAll();
            });
            foreach ($activeAuctions as $a) {
                if ($a['current_bidder_id'] !== null) {
                    $ignoreMissing(function () use ($pdo, $a, $now) {
                        $s = $pdo->prepare('INSERT INTO auction_settle (auction_id, user_id, amount, kind, created_at, claimed_at) VALUES (?, ?, ?, ?, ?, NULL)');
                        $s->execute([(int)$a['id'], (int)$a['current_bidder_id'], (int)$a['current_price'], 'refund', $now]);
                    });
                }
            }
            $ignoreMissing(function () use ($pdo, $now, $uid) {
                $pdo->prepare("UPDATE auctions SET status = 'unsold', settled_at = ? WHERE seller_id = ? AND status = 'active'")
                    ->execute([$now, $uid]);
            });
            // 在售挂单取消（物品不返还，随旧档消失）
            $ignoreMissing(function () use ($pdo, $uid) {
                $pdo->prepare("UPDATE trades SET status = 'cancelled' WHERE seller_id = ? AND status = 'listed'")
                    ->execute([$uid]);
            });
            // 未领取流水作废（claimed_at 置 now，保留记录）
            $ignoreMissing(function () use ($pdo, $now, $uid) {
                $pdo->prepare('UPDATE trade_settle SET claimed_at = ? WHERE user_id = ? AND claimed_at IS NULL')
                    ->execute([$now, $uid]);
            });
            $ignoreMissing(function () use ($pdo, $now, $uid) {
                $pdo->prepare('UPDATE auction_settle SET claimed_at = ? WHERE user_id = ? AND claimed_at IS NULL')
                    ->execute([$now, $uid]);
            });
            // 个人邮件未读标已读作废（保留记录；全服邮件 user_id=0 不动）
            $pdo->prepare('UPDATE mails SET is_read = 1 WHERE user_id = ? AND is_read = 0')
                ->execute([$uid]);
            $tables = [
                'pvp_defense', 'guildquest_progress', 'guildquest_shop_log', 'guildquest_rate',
                'caves', 'cave_plots', 'petdeep_beasts',
                'fishing_profile', 'fishing_casts', 'fishing_daily', 'fishing_codex',
                'seclusion_sessions', 'wboss_contrib', 'wboss_rewards',
                'breakrisk_state', 'breakrisk_log', 'dungeon_choices', 'achieve_claims',
                'p12_state', 'p12_log',
                'ac_hb', 'ac_daily_gains', 'rank_cache',
            ];
            foreach ($tables as $t) {
                try {
                    $pdo->prepare("DELETE FROM $t WHERE user_id = ?")->execute([$uid]);
                } catch (Throwable $te) {
                    // 表缺失（老库未建该表）时跳过，其余错误抛给外层回滚
                    $m = $te->getMessage();
                    if (stripos($m, 'no such table') === false && stripos($m, "doesn't exist") === false) throw $te;
                }
            }
            // cave_msgs：发送与接收均清（表缺失时跳过）
            try {
                $pdo->prepare('DELETE FROM cave_msgs WHERE sender_id = ? OR target_id = ?')->execute([$uid, $uid]);
            } catch (Throwable $te) {
                $m = $te->getMessage();
                if (stripos($m, 'no such table') === false && stripos($m, "doesn't exist") === false) throw $te;
            }
            // 存档本行
            $st = $pdo->prepare('DELETE FROM saves WHERE user_id = ?');
            $st->execute([$uid]);
            $deleted = $st->rowCount();
            // 吊销该用户全部 token
            $pdo->prepare('DELETE FROM tokens WHERE user_id = ?')->execute([$uid]);
            // 记重修时间（列未建时忽略，DDL 应用后生效）
            try {
                $pdo->prepare('UPDATE users SET rebirth_at = ? WHERE id = ?')->execute([$now, $uid]);
            } catch (Throwable $e) {
                // 列缺失不阻断清理
            }
            db_commit();
            return ['ok' => true, 'deleted' => $deleted];
        } catch (Throwable $e) {
            db_rollback();
            if (db_is_deadlock($e) && $attempt < 2) continue;
            error_log('[fanren2] save_delete: ' . $e->getMessage());
            return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
        }
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/** 存档下载：无存档时 blob 为 null；P9 起同时返回 version（无存档时为 null） */
function save_get(int $uid): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT `blob`, version, updated_at FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $row = $st->fetch();
    if (!$row) {
        return ['ok' => true, 'blob' => null, 'version' => null, 'updated_at' => null];
    }
    return ['ok' => true, 'blob' => $row['blob'], 'version' => (int)$row['version'], 'updated_at' => (int)$row['updated_at']];
}
