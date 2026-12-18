<?php
/**
 * 凡人修真2 · 副本抉择（P8 轻量版）服务端
 * 路由（由 server/public/index.php 接线，见 WIRING_p8_dungeonchoice.md）：
 *   POST /api/dungeonchoice  {run_id, dungeon, layer, pick}
 *   GET  /api/dungeonchoice?run_id=xxx（核验用，只读）
 * 关键规则：
 *  - 倍率与风险全部服务端算：客户端发来的 mult/risk 字段一律忽略；
 *  - 同一副本局只能抉择一次：(user_id, run_id) 唯一键，重复提交返回 ALREADY_CHOSEN；
 *  - 失败只影响本局结算，不扣玩家已有资产：本接口不读写灵石/存档。
 * 取向（与 src/js/dungeonchoice.js 的 CHOICES 表同值，服务端为准）：
 *   zhen 镇守：倍率 1.00，反噬 0.02；duan 断后：倍率 1.25，反噬 0.10；
 *   duo  夺宝：倍率 1.60，反噬 0.25。
 */
declare(strict_types=1);

const DUNGEONCHOICE_TABLE = [
    'zhen' => ['mult' => 1.00, 'risk' => 0.02, 'txt' => '镇守'],
    'duan' => ['mult' => 1.25, 'risk' => 0.10, 'txt' => '断后'],
    'duo'  => ['mult' => 1.60, 'risk' => 0.25, 'txt' => '夺宝'],
];

class DungeonChoiceEx extends Exception
{
    public string $dcErr;
    public function __construct(string $err, string $msg)
    {
        $this->dcErr = $err;
        parent::__construct($msg);
    }
}
function dc_fail(string $err, string $msg): void
{
    throw new DungeonChoiceEx($err, $msg);
}

/** 局标识校验：dc:<副本序号>:<层数>:<日期>:<当日序号>，长度 ≤128，仅安全字符 */
function dc_valid_run_id($runId): bool
{
    if (!is_string($runId) || $runId === '' || strlen($runId) > 128) {
        return false;
    }
    return preg_match('/^dc:[0-9]+:[0-9]+:[A-Za-z0-9_\-\/:.]+:[0-9]+$/', $runId) === 1;
}

/**
 * 抉择提交 POST /api/dungeonchoice
 * 入参只认 run_id/dungeon/layer/pick；mult/risk 即使随包发来也忽略。
 */
function dungeonchoice_submit(int $uid, $in): array
{
    try {
        $in = is_array($in) ? $in : [];
        $runId = (string)($in['run_id'] ?? '');
        $pick = (string)($in['pick'] ?? '');
        $dungeon = (int)($in['dungeon'] ?? 0);
        $layer = (int)($in['layer'] ?? 0);
        if (!dc_valid_run_id($runId)) {
            dc_fail('BAD_RUN_ID', '副本局标识无效');
        }
        if (!isset(DUNGEONCHOICE_TABLE[$pick])) {
            dc_fail('BAD_PICK', '抉择无效（只能选镇 / 断 / 夺）');
        }
        if ($dungeon < 0 || $dungeon > 3 || $layer < 1) {
            dc_fail('BAD_DUNGEON', '副本或层数无效');
        }
        $spec = DUNGEONCHOICE_TABLE[$pick];

        $pdo = db();
        db_begin_write();
        try {
            $st = $pdo->prepare('SELECT * FROM dungeon_choices WHERE user_id = ? AND run_id = ? LIMIT 1');
            $st->execute([$uid, $runId]);
            $old = $st->fetch();
            if ($old) {
                db_commit();
                $oldPick = (string)$old['pick'];
                $oldSpec = DUNGEONCHOICE_TABLE[$oldPick] ?? ['mult' => (float)$old['mult'], 'risk' => (float)$old['risk'], 'txt' => ''];
                return [
                    'ok' => false, 'err' => 'ALREADY_CHOSEN', 'msg' => '本局已抉择，不可重复抉择',
                    'run_id' => $runId, 'pick' => $oldPick,
                    'mult' => (float)$old['mult'], 'risk' => (float)$old['risk'],
                ];
            }
            $st = $pdo->prepare(
                'INSERT INTO dungeon_choices (user_id, run_id, dungeon, layer, pick, mult, risk, created_at) ' .
                'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$uid, $runId, $dungeon, $layer, $pick, $spec['mult'], $spec['risk'], time()]);
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            // 并发双提交撞唯一键时，读回原记录并按重复抉择处理，不报 500。
            if (strpos($e->getMessage(), 'UNIQUE') !== false || strpos($e->getMessage(), 'Duplicate') !== false) {
                $st = $pdo->prepare('SELECT * FROM dungeon_choices WHERE user_id = ? AND run_id = ? LIMIT 1');
                $st->execute([$uid, $runId]);
                $old = $st->fetch();
                if ($old) {
                    return [
                        'ok' => false, 'err' => 'ALREADY_CHOSEN', 'msg' => '本局已抉择，不可重复抉择',
                        'run_id' => $runId, 'pick' => (string)$old['pick'],
                        'mult' => (float)$old['mult'], 'risk' => (float)$old['risk'],
                    ];
                }
            }
            throw $e;
        }

        if (function_exists('ac_log')) {
            try { ac_log($uid, 'DUNGEON_CHOICE', ['run_id' => $runId, 'pick' => $pick]); } catch (Throwable $e) {}
        }
        return [
            'ok' => true, 'run_id' => $runId, 'pick' => $pick, 'pick_txt' => $spec['txt'],
            'mult' => $spec['mult'], 'risk' => $spec['risk'],
        ];
    } catch (DungeonChoiceEx $e) {
        return ['ok' => false, 'err' => $e->dcErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] dungeonchoice_submit: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 核验读取 GET /api/dungeonchoice?run_id=xxx：只返回本人的记录，无记录返回 NO_CHOICE */
function dungeonchoice_get(int $uid, $runId): array
{
    try {
        $runId = (string)$runId;
        if (!dc_valid_run_id($runId)) {
            return ['ok' => false, 'err' => 'BAD_RUN_ID', 'msg' => '副本局标识无效'];
        }
        $pdo = db();
        $st = $pdo->prepare('SELECT * FROM dungeon_choices WHERE user_id = ? AND run_id = ? LIMIT 1');
        $st->execute([$uid, $runId]);
        $row = $st->fetch();
        if (!$row) {
            return ['ok' => false, 'err' => 'NO_CHOICE', 'msg' => '本局尚未抉择'];
        }
        return [
            'ok' => true, 'run_id' => $runId, 'pick' => (string)$row['pick'],
            'dungeon' => (int)$row['dungeon'], 'layer' => (int)$row['layer'],
            'mult' => (float)$row['mult'], 'risk' => (float)$row['risk'],
            'created_at' => (int)$row['created_at'],
        ];
    } catch (Throwable $e) {
        error_log('[fanren2] dungeonchoice_get: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}
