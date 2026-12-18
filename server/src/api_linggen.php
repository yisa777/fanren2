<?php
/**
 * 凡人修真2 · Year1 灵根 B1（灵根本体）
 * 路由（见 public/index.php，由 coordinator 接入）：
 *   GET  /api/linggen/status   灵根状态（兼老档迁移：lg_notice 一次性补测提示）
 *   POST /api/linggen/draw     测灵：服务端按 P1 权重不放回掷 3 候选（待选态幂等重显）
 *   POST /api/linggen/abandon  测灵 弃：弃当前候选重抽（每日限 1 次，Asia/Shanghai 日界）
 *   POST /api/linggen/pick     测灵 1~3：锁定主根 {idx:1|2|3}（once，ce_done 锁）
 *   POST /api/linggen/yinqi    引气：掷纯度初值 P2，老玩家按 P3 补偿下限（once）
 *   POST /api/linggen/cui      淬灵：纯度 +1，周限 1 次（服务端周戳判定），成本 S1 递增
 * B3 后期线（本文件末尾 B3 段）：
 *   POST /api/linggen/bianyi   变异觉醒：{confirm:bool} 两段式（预览→确认），四条件＋S2 成本，once
 *   POST /api/linggen/wen_draw 问灵：掷副根候选（S3 成本在掷候选时扣，过期重抽不重扣）
 *   POST /api/linggen/wen_pick 问灵 1~3：锁定副根 {idx}（once，生涯 1 次）
 *   POST /api/linggen/guiyi    归一：混元专属 {src:金|木|水|火|土}，纯度 +10 受 cap 约束（once）
 *   POST /api/linggen/wash     洗灵：{confirm:bool} 两段式；确认扣 S5 递增成本并掷候选（排除原主根）
 *   POST /api/linggen/wash_pick 洗灵锁定新主根 {idx}：纯度按 P4 在 [40, 当前境界 cap] 重掷
 *   POST /api/linggen/gong     引灵试炼计数上报 {line}：完成主根源系工艺线时 +1（变异条件③）
 * 规矩（与 api_seclusion.php 同范式）：
 * - 全部时间用服务端 time()；周戳/日界一律 Asia/Shanghai（复算口径，拍板项 6 定案）。
 * - 掷根概率、品阶、成本全部照《灵根系统设计.md》§四 P/S 表，常量集中在本文件头。
 * - 状态存 saves.blob 的 `linggen` 对象（设计 §3.1）+ 顶层 `lg_notice` bool；
 *   写操作一律 db_begin_write() + db_lock_save() 行锁事务，死锁由 wrapper 重试。
 * - 幂等：draw 待选态未过期时重显原候选；pick/yinqi 在已完成时返回 already=true
 *   且不重复结算；cui 以 cui_week 周戳天然防重（同周第二次直接 WEEK_LIMIT）。
 * - B1 范围外（B2/B3）：T1~T4 数值效果、变异/问灵/归一/洗灵——本模块只落数据与流程，
 *   sub/variant 等预留字段给默认值，不提供任何效果计算。
 * - 淬灵材料：设计 S1 含「对应系中阶材料 ×2」，但现行材料体系（craft.mat 的
 *   ore/herb/core+阶 等键）无五行系映射，B1 只扣灵石，材料待映射定案（见 BUILD-NOTES）。
 * - $now 参数仅供 CLI 自测注入（模拟周/日滚动），路由层不传，恒为 time()。
 */
declare(strict_types=1);

/* ---------- §四 常量表（数字唯一出处，禁改口径） ---------- */

/** §2.1 名册 11 根 + §四 P1 权重（总和 100） */
const LG_ROOTS = [
    'jin'     => ['name' => '金根',   'kind' => 'base',    'src' => '金',   'weight' => 15, 'prof' => '武灵', 'half' => '幻羽',       'craft' => '打造',       'temper' => '锋锐',     'rare' => '常见'],
    'mu'      => ['name' => '木根',   'kind' => 'base',    'src' => '木',   'weight' => 15, 'prof' => '幻羽', 'half' => '武灵',       'craft' => '炼丹',       'temper' => '生机',     'rare' => '常见'],
    'shui'    => ['name' => '水根',   'kind' => 'base',    'src' => '水',   'weight' => 15, 'prof' => '天机', 'half' => '法尊',       'craft' => '炼符',       'temper' => '清冷',     'rare' => '常见'],
    'huo'     => ['name' => '火根',   'kind' => 'base',    'src' => '火',   'weight' => 15, 'prof' => '法尊', 'half' => '天机',       'craft' => '淬星',       'temper' => '炽烈',     'rare' => '常见'],
    'tu'      => ['name' => '土根',   'kind' => 'base',    'src' => '土',   'weight' => 15, 'prof' => '武灵', 'half' => '幻羽',       'craft' => '升阶',       'temper' => '厚重',     'rare' => '常见'],
    'guang'   => ['name' => '光根',   'kind' => 'variant', 'src' => '金',   'weight' => 4,  'prof' => '法尊', 'half' => '天机',       'craft' => '打造',       'temper' => '昭明',     'rare' => '少见'],
    'feng'    => ['name' => '风根',   'kind' => 'variant', 'src' => '木',   'weight' => 4,  'prof' => '幻羽', 'half' => '武灵',       'craft' => '炼丹',       'temper' => '疾逸',     'rare' => '少见'],
    'bing'    => ['name' => '冰根',   'kind' => 'variant', 'src' => '水',   'weight' => 4,  'prof' => '法尊', 'half' => '天机',       'craft' => '炼符',       'temper' => '凝寂',     'rare' => '少见'],
    'lei'     => ['name' => '雷根',   'kind' => 'variant', 'src' => '火',   'weight' => 4,  'prof' => '天机', 'half' => '法尊',       'craft' => '淬星',       'temper' => '迅烈',     'rare' => '少见'],
    'an'      => ['name' => '暗根',   'kind' => 'variant', 'src' => '土',   'weight' => 4,  'prof' => '天机', 'half' => '法尊',       'craft' => '升阶',       'temper' => '幽邃',     'rare' => '少见'],
    'hunyuan' => ['name' => '混元根', 'kind' => 'special', 'src' => '五行', 'weight' => 5,  'prof' => '无',   'half' => '四职业皆半亲', 'craft' => '五线皆小成', 'temper' => '驳杂包容', 'rare' => '稀有'],
];

/** §2.3 品阶五档（按下限降序判定） */
const LG_TIERS = [
    ['min' => 90, 'id' => 'tian',  'name' => '天'],
    ['min' => 75, 'id' => 'shang', 'name' => '上'],
    ['min' => 60, 'id' => 'liang', 'name' => '良'],
    ['min' => 40, 'id' => 'fan',   'name' => '凡'],
    ['min' => 0,  'id' => 'zhuo',  'name' => '浊'],
];

/** 大境界（下标与 LG_MAJOR_* 对齐）：炼气0 筑基1 金丹2 元婴3 化神4 炼虚5 合体6 大乘7 */
const LG_MAJOR_NAMES = ['炼气', '筑基', '金丹', '元婴', '化神', '炼虚', '合体', '大乘'];
/** §2.3 境界门控纯度上限 */
const LG_MAJOR_CAPS  = [40, 50, 60, 70, 80, 90, 100, 100];
/** §四 P3 老玩家补测补偿纯度 */
const LG_MAJOR_COMP  = [30, 40, 50, 60, 70, 80, 88, 92];
/** realm 下标 → 大境界下标的起始阶：炼气9阶(0-8) 筑基4阶(9-12) 金丹4(13-16) 元婴4(17-20) 化神4(21-24) 炼虚4(25-28) 合体4(29-32) 大乘1(33) */
const LG_MAJOR_START = [0, 9, 13, 17, 21, 25, 29, 33];

/** §四 S1 淬灵灵石成本（按淬前纯度段）：[段下限, 灵石] 降序判定 */
const LG_CUI_COST = [
    ['min' => 90, 'stones' => 12000],
    ['min' => 75, 'stones' => 5000],
    ['min' => 60, 'stones' => 2000],
    ['min' => 40, 'stones' => 800],
    ['min' => 0,  'stones' => 300],
];

const LG_PICK_TTL = 600;        // 待选态 10 分钟过期（设计 §3.1 pick.expire_ts）
const LG_HISTORY_CAP = 50;      // history 封顶（设计 §3.1，FIFO）
const LG_TZ = 'Asia/Shanghai';  // 周戳/日界时区（复算定案，设计拍板项 6）

class LinggenFlowEx extends Exception
{
    public string $lErr;
    public function __construct(string $err, string $msg)
    {
        $this->lErr = $err;
        parent::__construct($msg);
    }
}
function lg_fail(string $err, string $msg): void
{
    throw new LinggenFlowEx($err, $msg);
}

/* ---------- 纯函数（便于单测） ---------- */

/** realm 下标（0~33）→ 大境界下标（0~7） */
function lg_major_of(int $realm): int
{
    $major = 0;
    foreach (LG_MAJOR_START as $i => $start) {
        if ($realm >= $start) {
            $major = $i;
        }
    }
    return $major;
}

/** 纯度 → 品阶 ['id','name'] */
function lg_tier_of(int $purity): array
{
    $purity = max(0, min(100, $purity));
    foreach (LG_TIERS as $t) {
        if ($purity >= $t['min']) {
            return ['id' => $t['id'], 'name' => $t['name']];
        }
    }
    return ['id' => 'zhuo', 'name' => '浊'];
}

/** 淬灵灵石成本（按淬前纯度，§四 S1） */
function lg_cui_cost(int $purity): int
{
    foreach (LG_CUI_COST as $c) {
        if ($purity >= $c['min']) {
            return $c['stones'];
        }
    }
    return 300;
}

/** 周戳 "YYYY-Www"（ISO 年周，Asia/Shanghai；设计 §3.1 cui_week 格式） */
function lg_week_key(int $now): string
{
    $dt = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(LG_TZ));
    return $dt->format('o-\WW');
}

/** 日界 "Y-m-d"（Asia/Shanghai，弃候选日限用） */
function lg_day_key(int $now): string
{
    $dt = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(LG_TZ));
    return $dt->format('Y-m-d');
}

/** §四 P1：加权不放回抽 3 个不重复候选 */
function lg_draw_candidates(): array
{
    $pool = [];
    foreach (LG_ROOTS as $id => $r) {
        $pool[$id] = (int)$r['weight'];
    }
    $out = [];
    for ($n = 0; $n < 3; $n++) {
        $total = array_sum($pool);
        $roll = random_int(1, $total);
        $acc = 0;
        foreach ($pool as $id => $w) {
            $acc += $w;
            if ($roll <= $acc) {
                $out[] = $id;
                unset($pool[$id]);
                break;
            }
        }
    }
    return $out;
}

/** §四 P2 引气掷值：25~39 均匀，保底补至 30（实际 30~39） */
function lg_roll_purity(): int
{
    $r = random_int(25, 39);
    return $r < 30 ? 30 : $r;
}

/* ---------- 存档对象 ---------- */

/** §3.1 linggen 全字段默认值（root=null 表示尚未锁定主根） */
function lg_default_obj(): array
{
    return [
        'root'        => null,
        'purity'      => 0,
        'tier'        => 'zhuo',
        'sub'         => null,
        'variant'     => false,
        'ce_done'     => false,
        'yinqi_done'  => false,
        'wash_count'  => 0,
        'wash_window' => 0,
        'cui_week'    => '',
        'cui_total'   => 0,
        'gong_total'  => 0,
        'codex'       => [],
        'pick'        => null,
        'history'     => [],
        // 实现侧记账（设计 §3.1 未列）：测灵「弃」的日限落点，读取端缺省 '' 处理
        'abandon_day' => '',
        // B3 追加（同 §3.3 缺省兼容口径，老档缺失按默认值处理）：
        'titles'      => [],     // 称号梯已授予的称号 id 列表（服务端记账，达标只增不减）
        'wen_paid'    => false,  // 问灵已扣费未锁定：候选过期重抽不重扣（实现侧记账）
        'wash_pending' => false, // 洗灵已扣费未锁定：同上，锁定后清零（实现侧记账）
    ];
}

/** 字段缺省兼容（设计 §3.3 第 2 条）：旧档缺字段一律按默认值补齐，不假设存在 */
function lg_normalize($lg): array
{
    $d = lg_default_obj();
    if (!is_array($lg)) {
        return $d;
    }
    foreach ($d as $k => $v) {
        if (array_key_exists($k, $lg)) {
            $d[$k] = $lg[$k];
        }
    }
    // 类型收敛（防脏档把后续判定带偏）
    $d['purity']     = max(0, min(100, (int)$d['purity']));
    $d['tier']       = lg_tier_of($d['purity'])['id'];
    $d['wash_count'] = (int)$d['wash_count'];
    $d['cui_total']  = (int)$d['cui_total'];
    $d['gong_total'] = (int)$d['gong_total'];
    if (!is_array($d['codex'])) {
        $d['codex'] = [];
    }
    if (!is_array($d['history'])) {
        $d['history'] = [];
    }
    if (!is_array($d['titles'] ?? null)) {
        $d['titles'] = [];
    }
    $d['wen_paid'] = !empty($d['wen_paid']);
    $d['wash_pending'] = !empty($d['wash_pending']);
    if ($d['root'] !== null && !isset(LG_ROOTS[(string)$d['root']])) {
        $d['root'] = null;
        $d['ce_done'] = false;
    }
    return $d;
}

/** history 追加（封顶 50 条 FIFO，ts 用毫秒对齐 wash_window 单位） */
function lg_history_push(array $lg, int $now, string $kind, $from, $to): array
{
    $lg['history'][] = [
        'ts' => $now * 1000,
        'kind' => $kind,
        'from' => $from,
        'to' => $to,
        'purity' => (int)$lg['purity'],
    ];
    while (count($lg['history']) > LG_HISTORY_CAP) {
        array_shift($lg['history']);
    }
    return $lg;
}

/** 服务端存档读写（直读 saves 表；与 sec_get_blob/sec_put_blob 同式，独立命名防重声明） */
function lg_get_blob($pdo, int $uid): ?array
{
    $st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $d = json_decode((string)$r['blob'], true);
    return is_array($d) ? $d : null;
}
function lg_put_blob($pdo, int $uid, array $blob): void
{
    $st = $pdo->prepare('UPDATE saves SET `blob` = ?, version = version + 1, updated_at = ? WHERE user_id = ?');
    $st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}

/** 根信息（面板/候选展示用） */
function lg_root_view(?string $id): ?array
{
    if ($id === null || !isset(LG_ROOTS[$id])) {
        return null;
    }
    $r = LG_ROOTS[$id];
    return [
        'id' => $id, 'name' => $r['name'], 'kind' => $r['kind'], 'src' => $r['src'],
        'temper' => $r['temper'], 'craft' => $r['craft'], 'prof' => $r['prof'],
        'half' => $r['half'], 'rare' => $r['rare'],
    ];
}

/**
 * 面板视图模型（客户端渲染 + 自测断言共用）。
 * $blob 须为完整存档；未测灵（无 linggen 对象或未锁根）时 has_root=false。
 */
function lg_view(array $blob, int $now): array
{
    $realm = (int)($blob['player']['realm'] ?? 0);
    $major = lg_major_of($realm);
    $cap = LG_MAJOR_CAPS[$major];
    $stones = (int)($blob['stones'] ?? 0);
    $hasObj = isset($blob['linggen']) && is_array($blob['linggen']);
    $lg = $hasObj ? lg_normalize($blob['linggen']) : lg_default_obj();
    $tier = lg_tier_of((int)$lg['purity']);

    $pick = null;
    if (is_array($lg['pick'] ?? null) && (int)($lg['pick']['expire_ts'] ?? 0) > $now) {
        $cands = [];
        foreach ((array)($lg['pick']['candidates'] ?? []) as $cid) {
            $v = lg_root_view((string)$cid);
            if ($v !== null) {
                $cands[] = $v;
            }
        }
        if ($cands) {
            $pick = ['kind' => (string)($lg['pick']['kind'] ?? 'ce'), 'candidates' => $cands, 'expire_ts' => (int)$lg['pick']['expire_ts']];
        }
    }

    $weekDone = $lg['cui_week'] !== '' && $lg['cui_week'] === lg_week_key($now);
    $atCap = (int)$lg['purity'] >= $cap;
    $canCui = (bool)$lg['yinqi_done'] && !$weekDone && !$atCap;

    return [
        'has_root'    => $hasObj && !empty($lg['ce_done']) && $lg['root'] !== null,
        'ce_done'     => (bool)$lg['ce_done'],
        'yinqi_done'  => (bool)$lg['yinqi_done'],
        'root'        => lg_root_view($lg['root'] !== null ? (string)$lg['root'] : null),
        'sub'         => lg_root_view($lg['sub'] !== null ? (string)$lg['sub'] : null),
        'variant'     => (bool)$lg['variant'],
        'purity'      => (int)$lg['purity'],
        'tier'        => $tier,
        'cap'         => $cap,
        'major'       => LG_MAJOR_NAMES[$major],
        'major_idx'   => $major,
        'codex_count' => count((array)$lg['codex']),
        'codex_total' => count(LG_ROOTS),
        'pick'        => $pick,
        'abandon_used_today' => ($lg['abandon_day'] ?? '') === lg_day_key($now),
        'cui'         => [
            'can'            => $canCui,
            'done_this_week' => $weekDone,
            'at_cap'         => $atCap,
            'cost'           => $lg['yinqi_done'] && !$atCap ? lg_cui_cost((int)$lg['purity']) : null,
            'total'          => (int)$lg['cui_total'],
        ],
        'stones'      => $stones,
        'wash_count'  => (int)$lg['wash_count'],
        // B3：后期线视图（图鉴格/称号梯/四动作条件与状态/履历），lg_b3_view 在本文件 B3 段
        'b3'          => lg_b3_view($blob, $lg, $now),
    ];
}

/* ---------- 事务骨架（与 seclusion 同范式：_once 内核 + wrapper 死锁重试） ---------- */

/** 在写事务内对存档做 $fn($blob): ?array 变换：$fn 返回 [新blob, 附加返回数组] 或抛 LinggenFlowEx */
function lg_mutate(int $uid, callable $fn): array
{
    for ($i = 0; $i < 3; $i++) {
        try {
            $pdo = db();
            db_begin_write();
            try {
                $blob = db_lock_save($pdo, $uid);
                if ($blob === null) {
                    db_rollback();
                    lg_fail('NO_SAVE', '请先同步一次存档再来测灵');
                }
                [$newBlob, $extra] = $fn($blob);
                if ($newBlob !== null) {
                    lg_put_blob($pdo, $uid, $newBlob);
                }
                db_commit();
                return ['ok' => true] + $extra;
            } catch (LinggenFlowEx $e) {
                db_rollback();
                throw $e;
            } catch (Throwable $e) {
                db_rollback();
                throw $e;
            }
        } catch (LinggenFlowEx $e) {
            return ['ok' => false, 'err' => $e->lErr, 'msg' => $e->getMessage()];
        } catch (Throwable $e) {
            if (db_is_deadlock($e)) {
                continue;
            }
            error_log('[fanren2] linggen: ' . $e->getMessage());
            return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
        }
    }
    return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/* ---------- 端点 ---------- */

/**
 * GET /api/linggen/status
 * 兼老档迁移：无 linggen 且 lg_notice 未置 → 置位并持久化，本次返回 notice=true（仅一次）。
 */
function linggen_status(int $uid, ?int $now = null): array
{
    $now = $now ?? time();
    try {
        $pdo = db();
        $blob = lg_get_blob($pdo, $uid);
        if ($blob === null) {
            return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '请先同步一次存档再来测灵'];
        }
        $notice = false;
        $hasObj = isset($blob['linggen']) && is_array($blob['linggen']);
        if (!$hasObj && empty($blob['lg_notice'])) {
            // 一次性补测提示：写事务内复查再置位，防并发双发
            $r = lg_mutate($uid, function (array $b) use (&$notice) {
                if (!(isset($b['linggen']) && is_array($b['linggen'])) && empty($b['lg_notice'])) {
                    $b['lg_notice'] = true;
                    $notice = true;
                    return [$b, []];
                }
                return [null, []];
            });
            if (!$r['ok']) {
                return $r;
            }
            $blob = lg_get_blob($pdo, $uid) ?? $blob;
            if ($notice) {
                $blob['lg_notice'] = true;
            }
        }
        // B3：称号梯补记账——B3 上线前已达标的老档（品阶/变异/双根/归一）首次
        // status 时把应得称号一次性落档（只增不减，与各动作内的同步同口径）。
        if (isset($blob['linggen']) && is_array($blob['linggen'])) {
            $lg0 = lg_normalize($blob['linggen']);
            $missing = array_diff(lg_titles_derive($lg0), (array)$lg0['titles']);
            if ($missing) {
                $r2 = lg_mutate($uid, function (array $b) {
                    $l = lg_normalize($b['linggen'] ?? null);
                    $l = lg_titles_sync($l);
                    $b['linggen'] = $l;
                    return [$b, []];
                });
                if ($r2['ok']) {
                    $blob = lg_get_blob($pdo, $uid) ?? $blob;
                }
            }
        }
        return ['ok' => true, 'notice' => $notice, 'state' => lg_view($blob, $now)];
    } catch (Throwable $e) {
        error_log('[fanren2] linggen_status: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** POST /api/linggen/draw —— 测灵掷候选（待选态未过期 → 幂等重显，不重掷） */
function linggen_draw(int $uid, ?int $now = null): array
{
    $now = $now ?? time();
    return lg_mutate($uid, function (array $blob) use ($now) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (!empty($lg['ce_done'])) {
            lg_fail('ALREADY_DONE', '主根已锁定，测灵一生一次（变更走洗灵/变异）');
        }
        if (is_array($lg['pick'] ?? null) && (int)($lg['pick']['expire_ts'] ?? 0) > $now) {
            return [null, ['state' => lg_view($blob, $now), 'redrawn' => false]];
        }
        $lg['pick'] = [
            'kind' => 'ce',
            'candidates' => lg_draw_candidates(),
            'expire_ts' => $now + LG_PICK_TTL,
        ];
        $blob['linggen'] = $lg;
        return [$blob, ['state' => lg_view($blob, $now), 'redrawn' => true]];
    });
}

/** POST /api/linggen/abandon —— 弃当前候选并重抽（每日限 1 次，Asia/Shanghai 日界） */
function linggen_abandon(int $uid, ?int $now = null): array
{
    $now = $now ?? time();
    return lg_mutate($uid, function (array $blob) use ($now) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (!empty($lg['ce_done'])) {
            lg_fail('ALREADY_DONE', '主根已锁定，无需弃选');
        }
        if (!is_array($lg['pick'] ?? null) || (int)($lg['pick']['expire_ts'] ?? 0) <= $now) {
            lg_fail('NO_PICK', '当前没有待选候选，先测灵');
        }
        $today = lg_day_key($now);
        if (($lg['abandon_day'] ?? '') === $today) {
            lg_fail('ABANDON_LIMIT', '今日已弃过一次，明日再来');
        }
        $lg['abandon_day'] = $today;
        $lg['pick'] = [
            'kind' => 'ce',
            'candidates' => lg_draw_candidates(),
            'expire_ts' => $now + LG_PICK_TTL,
        ];
        $blob['linggen'] = $lg;
        return [$blob, ['state' => lg_view($blob, $now)]];
    });
}

/** POST /api/linggen/pick {idx:1|2|3} —— 锁定主根（once；已锁定重复调用返回 already） */
function linggen_pick(int $uid, $idx, ?int $now = null): array
{
    $now = $now ?? time();
    $idx = (int)$idx;
    return lg_mutate($uid, function (array $blob) use ($now, $idx, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (!empty($lg['ce_done']) && $lg['root'] !== null) {
            return [null, ['state' => lg_view($blob, $now), 'already' => true]];
        }
        if ($idx < 1 || $idx > 3) {
            lg_fail('BAD_IDX', '回复测灵 1~3 锁定主根');
        }
        if (!is_array($lg['pick'] ?? null)) {
            lg_fail('NO_PICK', '当前没有待选候选，先测灵');
        }
        if ((int)($lg['pick']['expire_ts'] ?? 0) <= $now) {
            // 过期候选不落档清理：lg_view 不展示过期候选，draw 会直接覆盖重掷
            lg_fail('PICK_EXPIRED', '候选已过期，请重新测灵');
        }
        $cands = (array)($lg['pick']['candidates'] ?? []);
        $root = (string)($cands[$idx - 1] ?? '');
        if ($root === '' || !isset(LG_ROOTS[$root])) {
            lg_fail('BAD_IDX', '候选不存在，请重新测灵');
        }
        $lg['root'] = $root;
        $lg['ce_done'] = true;
        $lg['pick'] = null;
        if (!in_array($root, (array)$lg['codex'], true)) {
            $lg['codex'][] = $root;
        }
        $lg = lg_history_push($lg, $now, 'ce', null, $root);
        $blob['linggen'] = $lg;
        if (function_exists('ac_log')) {
            ac_log($uid, 'LINGGEN_CE', ['root' => $root]);
        }
        return [$blob, ['state' => lg_view($blob, $now), 'already' => false]];
    });
}

/** POST /api/linggen/yinqi —— 引气掷纯度（P2 掷值 × P3 补偿取 max，再受境界 cap 约束；once） */
function linggen_yinqi(int $uid, ?int $now = null): array
{
    $now = $now ?? time();
    return lg_mutate($uid, function (array $blob) use ($now, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (empty($lg['ce_done']) || $lg['root'] === null) {
            lg_fail('NOT_PICKED', '先测灵锁定主根，再行引气');
        }
        if (!empty($lg['yinqi_done'])) {
            return [null, ['state' => lg_view($blob, $now), 'already' => true]];
        }
        $major = lg_major_of((int)($blob['player']['realm'] ?? 0));
        $purity = max(lg_roll_purity(), LG_MAJOR_COMP[$major]);
        $purity = min($purity, LG_MAJOR_CAPS[$major]);
        $lg['purity'] = $purity;
        $lg['tier'] = lg_tier_of($purity)['id'];
        $lg['yinqi_done'] = true;
        $lg = lg_history_push($lg, $now, 'yinqi', null, $lg['root']);
        $lg = lg_titles_sync($lg); // B3：补偿直达高品阶的老玩家在引气时一并记称号
        $blob['linggen'] = $lg;
        if (function_exists('ac_log')) {
            ac_log($uid, 'LINGGEN_YINQI', ['root' => $lg['root'], 'purity' => $purity]);
        }
        return [$blob, ['state' => lg_view($blob, $now), 'already' => false, 'purity' => $purity]];
    });
}

/** POST /api/linggen/cui —— 淬灵：周限 1（服务端周戳）+ S1 成本递增 + 境界 cap 门控 */
function linggen_cui(int $uid, ?int $now = null): array
{
    $now = $now ?? time();
    return lg_mutate($uid, function (array $blob) use ($now, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (empty($lg['yinqi_done'])) {
            lg_fail('NOT_YINQI', '尚未引气，先完成测灵仪式');
        }
        $major = lg_major_of((int)($blob['player']['realm'] ?? 0));
        $cap = LG_MAJOR_CAPS[$major];
        $from = (int)$lg['purity'];
        if ($from >= $cap) {
            lg_fail('AT_CAP', '灵台已满，待突破');
        }
        $week = lg_week_key($now);
        if ($lg['cui_week'] === $week) {
            lg_fail('WEEK_LIMIT', '本周已淬，下周再来');
        }
        $cost = lg_cui_cost($from);
        $stones = (int)($blob['stones'] ?? 0);
        if ($stones < $cost) {
            lg_fail('NO_STONES', '灵石不足（需 ' . $cost . '，现有 ' . $stones . '）');
        }
        $blob['stones'] = $stones - $cost;
        $oldTier = lg_tier_of($from)['id'];
        $to = $from + 1;
        $lg['purity'] = $to;
        $lg['tier'] = lg_tier_of($to)['id'];
        $lg['cui_week'] = $week;
        $lg['cui_total'] = (int)$lg['cui_total'] + 1;
        $lg = lg_history_push($lg, $now, 'cui', $from, $to);
        $tierUp = $lg['tier'] !== $oldTier;
        if ($tierUp) {
            $lg = lg_history_push($lg, $now, 'tier', $oldTier, $lg['tier']);
        }
        $lg = lg_titles_sync($lg); // B3：跨品阶称号在结算点记账
        $blob['linggen'] = $lg;
        if (function_exists('ac_log')) {
            ac_log($uid, 'LINGGEN_CUI', ['from' => $from, 'to' => $to, 'cost' => $cost]);
        }
        return [$blob, [
            'state' => lg_view($blob, $now),
            'result' => ['from' => $from, 'to' => $to, 'cost' => $cost, 'tier_up' => $tierUp],
        ]];
    });
}

/* ==========================================================================
 * LINGGEN B2 · 数值效果（系数层）
 * 数字唯一出处：《灵根系统设计.md》§四 T1/T2/T3/T4；上限经复算报告保留
 * （闭关 ≤+8% / 战斗 ≤+6% clamp / 工艺 ≤+2% 本稿口径，独立乘区、可整体关停）。
 * 本段全部为纯函数：只读存档 blob（或根/职业标识），不写档、无副作用。
 * 接入点：T1 → api_seclusion.php 闭关结算（cult 末段乘区）；
 *         T2/T4 → PVP 镜像公式（服务端 api_pvp.php 与客户端 duelSim 逐行一致，
 *                 本批 api_pvp.php 不在本地基线内，此处只备系数源，接入方案
 *                 见 b2/BUILD-NOTES.md 存疑 1）；
 *         T3 → 客户端百工坊成功率判定（与本段同表，客户端 LINGGEN B2 块镜像）；
 *         同气 → 客户端灵宠伤害段（宠系字段缺位时恒 0，见 lg_fx_tongqi）。
 * 关停：环境变量 GAME_LG_FX_OFF=1（或任意真值）→ 全部系数回中性（T1/亲和/
 *       克制/工艺/同气全 0、战斗倍率 1.0），行为与 B1 完全一致；改环境变量后
 *       需重启 PHP 进程池（FPM/内置服务器）生效。各函数每次调用现读，不缓存。
 * ========================================================================== */

/** B2 总开关：true=关停（全系数归零）。运维关停法见上注。 */
function lg_fx_off(): bool
{
    $v = getenv('GAME_LG_FX_OFF');
    return $v !== false && $v !== '' && $v !== '0';
}

/** §四 T1：闭关产出系数（按品阶 id） */
const LG_T1 = ['zhuo' => 0.0, 'fan' => 0.02, 'liang' => 0.04, 'shang' => 0.06, 'tian' => 0.08];

/** §四 T2 克制表（按源系）：攻方源系 => 被克的守方源系（混元中性、同系不克） */
const LG_BEATS = ['金' => '木', '木' => '土', '土' => '水', '水' => '火', '火' => '金'];

/** §四 T2 灵宠同气：主根源系 = 灵宠系别 → 灵宠伤害 +2% */
const LG_TONGQI_RATE = 0.02;

/** §四 T4：战斗乘区 clamp 上限（亲和 + 克制 合计封顶） */
const LG_BATTLE_CAP = 0.06;

/** 职业标识归一：classKey 拼音 / 一转名 / 二转名（随一转继承亲和）→ 一转中文名 */
const LG_CLASS_NAMES = [
    'huanyu' => '幻羽', 'wuling' => '武灵', 'fazun' => '法尊', 'tianji' => '天机',
    '幻羽' => '幻羽', '武灵' => '武灵', '法尊' => '法尊', '天机' => '天机',
    '羿神' => '幻羽', '武圣' => '武灵', '法皇' => '法尊', '天尊' => '天机',
];
function lg_class_name(string $cls): ?string
{
    return LG_CLASS_NAMES[$cls] ?? null;
}

/** 已引气生效的灵根对象（未测/未锁根/未引气/flag 关停 → null，效果一律归零） */
function lg_fx_active(array $blob): ?array
{
    if (lg_fx_off()) {
        return null;
    }
    if (!isset($blob['linggen']) || !is_array($blob['linggen'])) {
        return null;
    }
    $lg = lg_normalize($blob['linggen']);
    if ($lg['root'] === null || empty($lg['ce_done']) || empty($lg['yinqi_done'])) {
        return null;
    }
    return $lg;
}

/** T1 系数：已引气灵根按品阶（品阶以纯度重算为准，防脏档冗余 tier 被改） */
function lg_fx_t1(array $blob): float
{
    $lg = lg_fx_active($blob);
    if ($lg === null) {
        return 0.0;
    }
    $tierId = lg_tier_of((int)$lg['purity'])['id'];
    return LG_T1[$tierId] ?? 0.0;
}

/** T2 亲和（单方，依自身主根与自身职业）：主亲 4% / 半亲 2% / 跨攻击类型 0；混元根四职业皆半亲 2% */
function lg_fx_affinity(string $rootId, string $cls): float
{
    if (lg_fx_off() || !isset(LG_ROOTS[$rootId])) {
        return 0.0;
    }
    $name = lg_class_name($cls);
    if ($name === null) {
        return 0.0;
    }
    $r = LG_ROOTS[$rootId];
    if ($r['kind'] === 'special') { // 混元根：无主亲，四职业皆半亲
        return 0.02;
    }
    if ($r['prof'] === $name) {
        return 0.04;
    }
    if ($r['half'] === $name) {
        return 0.02;
    }
    return 0.0;
}

/** T2 克制（攻方源系克守方源系 → 4%；同系/被克方向/任一混元/任一无根 → 0） */
function lg_fx_counter(string $atkRootId, string $defRootId): float
{
    if (lg_fx_off() || !isset(LG_ROOTS[$atkRootId]) || !isset(LG_ROOTS[$defRootId])) {
        return 0.0;
    }
    $a = LG_ROOTS[$atkRootId]['src'];
    $d = LG_ROOTS[$defRootId]['src'];
    if ($a === '五行' || $d === '五行' || $a === $d) {
        return 0.0;
    }
    return (LG_BEATS[$a] ?? null) === $d ? 0.04 : 0.0;
}

/**
 * T2+T4 战斗乘区（仅供玩家间对战镜像公式在末段调用）：
 * mult = 1 + min(攻方亲和 + 攻方克制, 6%)。任一方无生效灵根，对应项自然为 0
 * （亲和只看攻方自身根与职业；克制需双方根）。PVE 不调用本函数（恒 0 由
 * 「不接线」保证：怪物无灵根、无职业，本函数无 PVE 调用点）。
 * 返回 ['mult','aff','counter','clamped']，clamped 表示合计曾触顶 6%。
 */
function lg_fx_battle(array $atkBlob, array $defBlob): array
{
    $zero = ['mult' => 1.0, 'aff' => 0.0, 'counter' => 0.0, 'clamped' => false];
    $atk = lg_fx_active($atkBlob);
    if ($atk === null) {
        return $zero;
    }
    $cls = (string)($atkBlob['player']['classKey'] ?? $atkBlob['player']['class'] ?? '');
    $aff = lg_fx_affinity((string)$atk['root'], $cls);
    $cnt = 0.0;
    $def = lg_fx_active($defBlob);
    if ($def !== null) {
        $cnt = lg_fx_counter((string)$atk['root'], (string)$def['root']);
    }
    $sum = $aff + $cnt;
    $clamped = $sum > LG_BATTLE_CAP;
    return ['mult' => 1.0 + min($sum, LG_BATTLE_CAP), 'aff' => $aff, 'counter' => $cnt, 'clamped' => $clamped];
}

/**
 * T2 同气系数：$petSrc 为灵宠的五行系别（金/木/水/火/土）。
 * 现行灵宠数据无五行系别字段（beast.series 只有爪牙/灵咒/守心三系），
 * 调用方传 null → 恒 0（不自创映射）；字段定案后按真实值传参即生效。
 * 混元根源系为「五行」，与任何单系皆不相等 → 恒 0（中性口径）。
 */
function lg_fx_tongqi(array $blob, ?string $petSrc): float
{
    if ($petSrc === null || $petSrc === '') {
        return 0.0;
    }
    $lg = lg_fx_active($blob);
    if ($lg === null) {
        return 0.0;
    }
    $src = LG_ROOTS[(string)$lg['root']]['src'] ?? null;
    return ($src !== null && $src === $petSrc) ? LG_TONGQI_RATE : 0.0;
}

/** 百工坊五线名（T3 作用域；与 LG_ROOTS[*].craft 口径一致） */
const LG_CRAFT_LINES = ['打造', '炼丹', '炼符', '淬星', '升阶'];

/**
 * T3 工艺修正（对应线成功率的相对修正，非百分点）：主根偏向线按品阶——
 * 品阶 ≥ 良 +2%（封顶）、≥ 凡 +1%、浊 0；混元根五线各 +1%（不随品阶升档，
 * 照 T3 表独立行）；副根偏向线（必与主根不同线）+1%，与主根取较高不叠加。
 * 非偏向线 0。品阶以纯度重算为准。
 */
function lg_fx_craft(array $blob, string $line): float
{
    if (!in_array($line, LG_CRAFT_LINES, true)) {
        return 0.0;
    }
    $lg = lg_fx_active($blob);
    if ($lg === null) {
        return 0.0;
    }
    $main = LG_ROOTS[(string)$lg['root']] ?? null;
    if ($main === null) {
        return 0.0;
    }
    $bonus = 0.0;
    if ($main['kind'] === 'special') {
        $bonus = 0.01; // 混元：五线皆小成
    } elseif ($main['craft'] === $line) {
        $tierId = lg_tier_of((int)$lg['purity'])['id'];
        if ($tierId === 'liang' || $tierId === 'shang' || $tierId === 'tian') {
            $bonus = 0.02;
        } elseif ($tierId === 'fan') {
            $bonus = 0.01;
        }
    }
    // 副根（B3 问灵后才有值；本批 sub 恒 null，此支为前向兼容，取较高不叠加）
    if (is_string($lg['sub'] ?? null) && isset(LG_ROOTS[$lg['sub']])) {
        $sub = LG_ROOTS[$lg['sub']];
        if ($sub['craft'] === $line && $sub['craft'] !== $main['craft']) {
            $bonus = max($bonus, 0.01);
        }
    }
    return $bonus;
}

/** T3 合成成功率：rate × (1 + 修正)，clamp 到 [0, 1]（设计例：90% → 91.8%） */
function lg_fx_craft_rate(array $blob, string $line, float $baseRate): float
{
    $b = lg_fx_craft($blob, $line);
    if ($b <= 0.0) {
        return $baseRate;
    }
    return max(0.0, min(1.0, $baseRate * (1.0 + $b)));
}

/**
 * GET /api/linggen/fx（B2）：把服务端系数与总开关状态下发客户端。
 * 客户端百工坊 T3 与灵宠同气在本地结算，靠本端点感知 GAME_LG_FX_OFF，
 * 保证 flag 关停时全端系数一致归零（拉取失败/未拉取时客户端按未关停处理，
 * 但 T1 在服务端恒以服务端 flag 为准，不受客户端状态影响）。
 * 无存档/无生效灵根时各系数为 0，off 照实返回。
 */
function linggen_fx(int $uid): array
{
    $pdo = db();
    $blob = lg_get_blob($pdo, $uid);
    $craft = [];
    foreach (LG_CRAFT_LINES as $line) {
        $craft[$line] = $blob !== null ? lg_fx_craft($blob, $line) : 0.0;
    }
    return [
        'ok' => true,
        'off' => lg_fx_off(),
        't1' => $blob !== null ? lg_fx_t1($blob) : 0.0,
        'craft' => $craft,
        'tongqi_ready' => false, // 灵宠五行系别字段未定案，同气恒未就绪（见 lg_fx_tongqi）
    ];
}

/* ==========================================================================
 * LINGGEN B3 · 后期线（变异觉醒 / 问灵 / 归一 / 洗灵 / 图鉴格 / 称号梯 /
 * §2.7 剧情接口的灵根侧落点）
 * 数字唯一出处：《灵根系统设计.md》§2.4/§2.5/§四 S2/S3/S4/S5/P4。
 * 纪律：全部服务端判定；once/次数锁落 blob 的 linggen 对象（B1 预留字段
 * sub/variant/codex/history 在此启用）；洗灵/问灵的扣费点在「掷候选」一步，
 * 候选过期后凭 wen_paid/wash_pending 记账免费重抽（一次付费必换一次锁定，
 * 不让 10 分钟过期吞掉玩家的灵石与次数）。本段无任何 require（守入口链纪律）。
 * ========================================================================== */

/** §2.4 变异定向：基础根 → 唯一对应变异根 */
const LG_VARIANT_OF = ['jin' => 'guang', 'mu' => 'feng', 'shui' => 'bing', 'huo' => 'lei', 'tu' => 'an'];
/** §2.4 归一目标：五行 → 基础根 id */
const LG_SRC_BASE = ['金' => 'jin', '木' => 'mu', '水' => 'shui', '火' => 'huo', '土' => 'tu'];
/** §四 S2 变异觉醒：纯度 ≥85、大境界 ≥炼虚（下标 5）、引灵试炼 150 次、灵石 50,000 */
const LG_BIANYI_PURITY = 85;
const LG_BIANYI_MAJOR = 5;
const LG_BIANYI_GONG = 150;
const LG_BIANYI_COST = 50000;
/** §四 S3 问灵：品阶 ≥上（纯度 ≥75）、大境界 ≥合体（下标 6）、灵石 30,000、生涯 1 次 */
const LG_WEN_PURITY = 75;
const LG_WEN_MAJOR = 6;
const LG_WEN_COST = 30000;
/** §2.4 归一：混元专属、大境界 ≥金丹（下标 2）、免费、纯度 +10 受境界 cap 约束 */
const LG_GUIYI_MAJOR = 2;
const LG_GUIYI_PURITY = 10;
/** §四 S5 洗灵：成本三档递增、生涯 ≤3 次、窗口 = 突破后 7 天（wash_window 为 ms 戳） */
const LG_WASH_COST = [20000, 60000, 150000];
const LG_WASH_MAX = 3;
const LG_WASH_WINDOW_MS = 7 * 86400 * 1000;
/** §四 P4 洗灵纯度重掷下限（上限为当前大境界 cap） */
const LG_WASH_PURITY_MIN = 40;

/**
 * 称号梯（设计锚点：§2.3 跨品阶一次性结算称号、§2.4 变异/问灵/归一的身份回报；
 * 设计稿未给称号名册表，本梯按上述锚点定级，id 上线即冻结，只增不改）。
 * 授予口径：达标只增不减（洗灵重掷掉品阶不回收已授称号——称号是历史身份）。
 */
const LG_TITLES = [
    'lg_tier_fan'   => ['name' => '灵台初明', 'hint' => '灵根达凡品'],
    'lg_tier_liang' => ['name' => '玉质初成', 'hint' => '灵根达良品'],
    'lg_tier_shang' => ['name' => '灵华内蕴', 'hint' => '灵根达上品'],
    'lg_tier_tian'  => ['name' => '天根道骨', 'hint' => '灵根达天品'],
    'lg_bianyi'     => ['name' => '蜕根化异', 'hint' => '完成变异觉醒'],
    'lg_dual'       => ['name' => '双根并蒂', 'hint' => '问灵得副根'],
    'lg_guiyi'      => ['name' => '归一守元', 'hint' => '混元归一'],
];
/** 品阶 id → 序（称号梯判定用） */
const LG_TIER_RANK = ['zhuo' => 0, 'fan' => 1, 'liang' => 2, 'shang' => 3, 'tian' => 4];

/** 某根的「同源系对应根」：基础根→其变异根、变异根→其基础根、混元→null（问灵排除用） */
function lg_variant_counterpart(string $root): ?string
{
    if (isset(LG_VARIANT_OF[$root])) {
        return LG_VARIANT_OF[$root];
    }
    $base = array_search($root, LG_VARIANT_OF, true);
    return $base === false ? null : (string)$base;
}

/** §四 P1 加权不放回抽 3（带排除表；问灵/洗灵用，权重与测灵同表） */
function lg_draw_pool(array $exclude): array
{
    $pool = [];
    foreach (LG_ROOTS as $id => $r) {
        if (!in_array($id, $exclude, true)) {
            $pool[$id] = (int)$r['weight'];
        }
    }
    $out = [];
    for ($n = 0; $n < 3 && $pool; $n++) {
        $total = array_sum($pool);
        $roll = random_int(1, $total);
        $acc = 0;
        foreach ($pool as $id => $w) {
            $acc += $w;
            if ($roll <= $acc) {
                $out[] = $id;
                unset($pool[$id]);
                break;
            }
        }
    }
    return $out;
}

/** 当前状态应得的称号 id 列表（按梯序；归一称号以 history 中的 guiyi 记录为准） */
function lg_titles_derive(array $lg): array
{
    $rank = LG_TIER_RANK[lg_tier_of((int)$lg['purity'])['id']] ?? 0;
    $out = [];
    if ($rank >= 1) {
        $out[] = 'lg_tier_fan';
    }
    if ($rank >= 2) {
        $out[] = 'lg_tier_liang';
    }
    if ($rank >= 3) {
        $out[] = 'lg_tier_shang';
    }
    if ($rank >= 4) {
        $out[] = 'lg_tier_tian';
    }
    if (!empty($lg['variant'])) {
        $out[] = 'lg_bianyi';
    }
    if (($lg['sub'] ?? null) !== null) {
        $out[] = 'lg_dual';
    }
    foreach ((array)($lg['history'] ?? []) as $h) {
        if (($h['kind'] ?? '') === 'guiyi') {
            $out[] = 'lg_guiyi';
            break;
        }
    }
    return $out;
}

/** 称号同步：把应得而未记的称号补进 titles（只增不减，按梯序排列） */
function lg_titles_sync(array $lg): array
{
    $have = (array)($lg['titles'] ?? []);
    foreach (lg_titles_derive($lg) as $id) {
        if (!in_array($id, $have, true)) {
            $have[] = $id;
        }
    }
    $ordered = [];
    foreach (array_keys(LG_TITLES) as $id) {
        if (in_array($id, $have, true)) {
            $ordered[] = $id;
        }
    }
    foreach ($have as $id) { // 名册外的历史 id 保序附后（防御，不应发生）
        if (!in_array($id, $ordered, true)) {
            $ordered[] = $id;
        }
    }
    $lg['titles'] = $ordered;
    return $lg;
}

/**
 * 突破钩子（设计 §3.1/§五：wash_window 由突破事件写入）：api_save 在 PUT 合并
 * 时调用——新档大境界高于旧档时，给保留下来的 linggen 打洗灵窗口戳（ms）。
 * 返回打戳后的 linggen 数组；无跃升/无灵根对象时返回 null（调用方不改档）。
 * 纯函数（只读入参），便于单测。
 */
function lg_wash_stamp(array $oldBlob, array $newBlob, int $nowSec): ?array
{
    if (!isset($oldBlob['linggen']) || !is_array($oldBlob['linggen'])) {
        return null;
    }
    $oldMajor = lg_major_of((int)($oldBlob['player']['realm'] ?? 0));
    $newMajor = lg_major_of((int)($newBlob['player']['realm'] ?? 0));
    if ($newMajor <= $oldMajor) {
        return null;
    }
    $lg = lg_normalize($oldBlob['linggen']);
    $lg['wash_window'] = $nowSec * 1000;
    return $lg;
}

/** 变异觉醒条件预览（纯函数：预览端点与确认端点共用同一份判定） */
function lg_bianyi_preview(array $blob, array $lg): array
{
    $major = lg_major_of((int)($blob['player']['realm'] ?? 0));
    $root = $lg['root'] !== null ? (string)$lg['root'] : null;
    $target = $root !== null ? lg_variant_counterpart($root) : null;
    $applicable = $root !== null && (LG_ROOTS[$root]['kind'] ?? '') === 'base';
    $conds = [
        'purity' => (int)$lg['purity'] >= LG_BIANYI_PURITY,
        'realm'  => $major >= LG_BIANYI_MAJOR,
        'gong'   => (int)$lg['gong_total'] >= LG_BIANYI_GONG,
        'stones' => (int)($blob['stones'] ?? 0) >= LG_BIANYI_COST,
    ];
    return [
        'applicable' => $applicable,
        'done'       => !empty($lg['variant']),
        'target'     => $applicable && $target !== null ? lg_root_view($target) : null,
        'cost'       => LG_BIANYI_COST,
        'purity'     => (int)$lg['purity'], 'need_purity' => LG_BIANYI_PURITY,
        'major'      => LG_MAJOR_NAMES[$major], 'major_idx' => $major, 'need_major' => LG_BIANYI_MAJOR,
        'gong'       => (int)$lg['gong_total'], 'need_gong' => LG_BIANYI_GONG,
        'stones'     => (int)($blob['stones'] ?? 0),
        'conds'      => $conds,
        'can'        => $applicable && empty($lg['variant']) && !in_array(false, $conds, true),
    ];
}

/** 洗灵状态预览（纯函数：窗口/次数/成本一处判定，预览与确认共用） */
function lg_wash_preview(array $blob, array $lg, int $now): array
{
    $win = (int)($lg['wash_window'] ?? 0);
    $left = $win > 0 ? $win + LG_WASH_WINDOW_MS - $now * 1000 : 0;
    $pending = !empty($lg['wash_pending']);
    $count = (int)($lg['wash_count'] ?? 0);
    return [
        'count'         => $count,
        'max'           => LG_WASH_MAX,
        'next_cost'     => $count < LG_WASH_MAX ? LG_WASH_COST[$count] : null,
        'window_open'   => $pending || ($win > 0 && $left > 0),
        'window_left_ms' => $pending ? LG_WASH_WINDOW_MS : max(0, $left),
        'pending'       => $pending,
        'stones'        => (int)($blob['stones'] ?? 0),
    ];
}

/** B3 视图段（lg_view 的 b3 键：图鉴格/称号梯/四动作/履历，客户端渲染用） */
function lg_b3_view(array $blob, array $lg, int $now): array
{
    $major = lg_major_of((int)($blob['player']['realm'] ?? 0));
    $grid = [];
    foreach (LG_ROOTS as $id => $r) {
        $grid[] = [
            'id' => $id, 'name' => $r['name'], 'kind' => $r['kind'], 'src' => $r['src'],
            'temper' => $r['temper'], 'rare' => $r['rare'],
            'lit' => in_array($id, (array)$lg['codex'], true),
        ];
    }
    $effTitles = lg_titles_sync($lg)['titles'];
    $titles = [];
    foreach (LG_TITLES as $id => $t) {
        $titles[] = ['id' => $id, 'name' => $t['name'], 'hint' => $t['hint'], 'got' => in_array($id, $effTitles, true)];
    }
    $hist = array_slice((array)$lg['history'], -20);
    $hist = array_reverse($hist);
    $bp = lg_bianyi_preview($blob, $lg);
    $wp = lg_wash_preview($blob, $lg, $now);
    return [
        'codex_grid'  => $grid,
        'titles'      => $titles,
        'history'     => $hist,
        'gong_total'  => (int)$lg['gong_total'],
        'bianyi'      => $bp,
        'wen'         => [
            'done'        => ($lg['sub'] ?? null) !== null,
            'cost'        => LG_WEN_COST,
            'need_purity' => LG_WEN_PURITY,
            'need_major'  => LG_WEN_MAJOR,
            'major_idx'   => $major,
            'can'         => ($lg['sub'] ?? null) === null && !empty($lg['yinqi_done'])
                && (int)$lg['purity'] >= LG_WEN_PURITY && $major >= LG_WEN_MAJOR
                && (!empty($lg['wen_paid']) || (int)($blob['stones'] ?? 0) >= LG_WEN_COST),
        ],
        'guiyi'       => [
            'applicable' => ($lg['root'] ?? null) === 'hunyuan',
            'need_major' => LG_GUIYI_MAJOR,
            'major_idx'  => $major,
            'can'        => ($lg['root'] ?? null) === 'hunyuan' && $major >= LG_GUIYI_MAJOR,
        ],
        'wash'        => $wp,
    ];
}

/* ---------- B3 端点 ---------- */

/**
 * POST /api/linggen/bianyi {confirm} —— 变异觉醒（§2.4/S2，once）
 * confirm=false 只回预览（条件清单，不落档）；true 时事务内复核四条件＋扣费＋换根。
 */
function linggen_bianyi(int $uid, bool $confirm = false, ?int $now = null): array
{
    $now = $now ?? time();
    if (!$confirm) {
        try {
            $pdo = db();
            $blob = lg_get_blob($pdo, $uid);
            if ($blob === null) {
                return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '请先同步一次存档再来'];
            }
            $lg = lg_normalize($blob['linggen'] ?? null);
            return ['ok' => true, 'preview' => lg_bianyi_preview($blob, $lg), 'state' => lg_view($blob, $now)];
        } catch (Throwable $e) {
            error_log('[fanren2] linggen_bianyi: ' . $e->getMessage());
            return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
        }
    }
    return lg_mutate($uid, function (array $blob) use ($now, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (empty($lg['ce_done']) || $lg['root'] === null || empty($lg['yinqi_done'])) {
            lg_fail('NOT_READY', '先完成测灵引气');
        }
        if (!empty($lg['variant'])) {
            lg_fail('ALREADY_DONE', '变异觉醒一生一次，已完成');
        }
        $pv = lg_bianyi_preview($blob, $lg);
        if (!$pv['applicable']) {
            lg_fail('NOT_BASE', '只有基础根可变异觉醒（变异根/混元根无此途）');
        }
        if (is_array($lg['pick'] ?? null) && (int)($lg['pick']['expire_ts'] ?? 0) > $now) {
            lg_fail('PICK_BUSY', '有待选候选未定，先定根再来');
        }
        if ((int)$lg['purity'] < LG_BIANYI_PURITY) {
            lg_fail('NO_PURITY', '纯度需 ≥' . LG_BIANYI_PURITY . '（现 ' . (int)$lg['purity'] . '）');
        }
        if ($pv['major_idx'] < LG_BIANYI_MAJOR) {
            lg_fail('NO_REALM', '需炼虚境界（现 ' . $pv['major'] . '）');
        }
        if ((int)$lg['gong_total'] < LG_BIANYI_GONG) {
            lg_fail('NO_GONG', '引灵试炼未满（' . (int)$lg['gong_total'] . '/' . LG_BIANYI_GONG . '）');
        }
        $stones = (int)($blob['stones'] ?? 0);
        if ($stones < LG_BIANYI_COST) {
            lg_fail('NO_STONES', '灵石不足（需 ' . LG_BIANYI_COST . '，现有 ' . $stones . '）');
        }
        $from = (string)$lg['root'];
        $to = LG_VARIANT_OF[$from];
        $blob['stones'] = $stones - LG_BIANYI_COST;
        $lg['root'] = $to;
        $lg['variant'] = true;
        if (!in_array($to, (array)$lg['codex'], true)) {
            $lg['codex'][] = $to; // §2.4：源根与变异根图鉴双点亮（源根在引气时已入）
        }
        $lg = lg_history_push($lg, $now, 'bianyi', $from, $to);
        $lg = lg_titles_sync($lg);
        $blob['linggen'] = $lg;
        if (function_exists('ac_log')) {
            ac_log($uid, 'LINGGEN_BIANYI', ['from' => $from, 'to' => $to, 'cost' => LG_BIANYI_COST]);
        }
        return [$blob, [
            'state' => lg_view($blob, $now),
            'result' => ['from' => $from, 'to' => $to, 'cost' => LG_BIANYI_COST],
        ]];
    });
}

/**
 * POST /api/linggen/wen_draw —— 问灵掷副根候选（§2.4/S3，once）
 * 候选排除：当前主根、其同源系对应根、混元根（混元主根仅排除混元根本身）。
 * 扣费在此步；候选过期后重抽凭 wen_paid 记账免费（见 B3 段头注）。
 */
function linggen_wen_draw(int $uid, ?int $now = null): array
{
    $now = $now ?? time();
    return lg_mutate($uid, function (array $blob) use ($now, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (empty($lg['ce_done']) || $lg['root'] === null || empty($lg['yinqi_done'])) {
            lg_fail('NOT_READY', '先完成测灵引气');
        }
        if ($lg['sub'] !== null) {
            lg_fail('ALREADY_DONE', '副根已定，问灵一生一次');
        }
        $pick = $lg['pick'] ?? null;
        if (is_array($pick) && (int)($pick['expire_ts'] ?? 0) > $now) {
            if (($pick['kind'] ?? '') === 'wen') {
                return [null, ['state' => lg_view($blob, $now), 'redrawn' => false]];
            }
            lg_fail('PICK_BUSY', '有待选候选未定，先定根再来');
        }
        if ((int)$lg['purity'] < LG_WEN_PURITY) {
            lg_fail('NO_TIER', '主根品阶需达上品（纯度 ≥' . LG_WEN_PURITY . '，现 ' . (int)$lg['purity'] . '）');
        }
        $major = lg_major_of((int)($blob['player']['realm'] ?? 0));
        if ($major < LG_WEN_MAJOR) {
            lg_fail('NO_REALM', '需合体境界（现 ' . LG_MAJOR_NAMES[$major] . '）');
        }
        $paid = false;
        if (empty($lg['wen_paid'])) {
            $stones = (int)($blob['stones'] ?? 0);
            if ($stones < LG_WEN_COST) {
                lg_fail('NO_STONES', '灵石不足（需 ' . LG_WEN_COST . '，现有 ' . $stones . '）');
            }
            $blob['stones'] = $stones - LG_WEN_COST;
            $lg['wen_paid'] = true;
            $paid = true;
        }
        $exclude = [(string)$lg['root'], 'hunyuan'];
        $cp = lg_variant_counterpart((string)$lg['root']);
        if ($cp !== null) {
            $exclude[] = $cp;
        }
        $lg['pick'] = [
            'kind' => 'wen',
            'candidates' => lg_draw_pool(array_values(array_unique($exclude))),
            'expire_ts' => $now + LG_PICK_TTL,
        ];
        $blob['linggen'] = $lg;
        if ($paid && function_exists('ac_log')) {
            ac_log($uid, 'LINGGEN_WEN_PAY', ['cost' => LG_WEN_COST]);
        }
        return [$blob, ['state' => lg_view($blob, $now), 'redrawn' => true, 'paid' => $paid]];
    });
}

/** POST /api/linggen/wen_pick {idx:1|2|3} —— 锁定副根（once；已锁定重复调用返回 already） */
function linggen_wen_pick(int $uid, $idx, ?int $now = null): array
{
    $now = $now ?? time();
    $idx = (int)$idx;
    return lg_mutate($uid, function (array $blob) use ($now, $idx, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if ($lg['sub'] !== null) {
            return [null, ['state' => lg_view($blob, $now), 'already' => true]];
        }
        if ($idx < 1 || $idx > 3) {
            lg_fail('BAD_IDX', '回复问灵 1~3 锁定副根');
        }
        $pick = $lg['pick'] ?? null;
        if (!is_array($pick) || ($pick['kind'] ?? '') !== 'wen') {
            lg_fail('NO_PICK', '当前没有问灵候选，先问灵');
        }
        if ((int)($pick['expire_ts'] ?? 0) <= $now) {
            lg_fail('PICK_EXPIRED', '候选已过期，请重新问灵（已扣灵石不重扣）');
        }
        $cands = (array)($pick['candidates'] ?? []);
        $sub = (string)($cands[$idx - 1] ?? '');
        if ($sub === '' || !isset(LG_ROOTS[$sub])) {
            lg_fail('BAD_IDX', '候选不存在，请重新问灵');
        }
        $lg['sub'] = $sub;
        $lg['pick'] = null;
        $lg['wen_paid'] = false;
        if (!in_array($sub, (array)$lg['codex'], true)) {
            $lg['codex'][] = $sub;
        }
        $lg = lg_history_push($lg, $now, 'wen', $lg['root'], $sub);
        $lg = lg_titles_sync($lg);
        $blob['linggen'] = $lg;
        if (function_exists('ac_log')) {
            ac_log($uid, 'LINGGEN_WEN', ['sub' => $sub]);
        }
        return [$blob, ['state' => lg_view($blob, $now), 'already' => false]];
    });
}

/**
 * POST /api/linggen/guiyi {src} —— 归一（§2.4/S4，混元专属，once 由根属天然保证）
 * src 接受五行字（金/木/水/火/土）或对应基础根 id；纯度 +10 不超过当前境界 cap。
 */
function linggen_guiyi(int $uid, string $src, ?int $now = null): array
{
    $now = $now ?? time();
    return lg_mutate($uid, function (array $blob) use ($now, $src, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (($lg['root'] ?? null) !== 'hunyuan') {
            lg_fail('NOT_HUNYUAN', '归一是混元根专属的抉择');
        }
        $target = LG_SRC_BASE[$src] ?? null;
        if ($target === null && in_array($src, LG_SRC_BASE, true)) {
            $target = $src; // 容基础根 id 入参
        }
        if ($target === null) {
            lg_fail('BAD_SRC', '归一需指定五行之一（金/木/水/火/土）');
        }
        if (is_array($lg['pick'] ?? null) && (int)($lg['pick']['expire_ts'] ?? 0) > $now) {
            lg_fail('PICK_BUSY', '有待选候选未定，先定根再来');
        }
        $major = lg_major_of((int)($blob['player']['realm'] ?? 0));
        if ($major < LG_GUIYI_MAJOR) {
            lg_fail('NO_REALM', '金丹境界后方可归一（现 ' . LG_MAJOR_NAMES[$major] . '）');
        }
        $from = (int)$lg['purity'];
        $to = min($from + LG_GUIYI_PURITY, LG_MAJOR_CAPS[$major]);
        $lg['root'] = $target;
        $lg['purity'] = $to;
        $lg['tier'] = lg_tier_of($to)['id'];
        if (!in_array($target, (array)$lg['codex'], true)) {
            $lg['codex'][] = $target;
        }
        $lg = lg_history_push($lg, $now, 'guiyi', 'hunyuan', $target);
        $lg = lg_titles_sync($lg);
        $blob['linggen'] = $lg;
        if (function_exists('ac_log')) {
            ac_log($uid, 'LINGGEN_GUIYI', ['to' => $target, 'purity' => $to]);
        }
        return [$blob, [
            'state' => lg_view($blob, $now),
            'result' => ['from' => 'hunyuan', 'to' => $target, 'purity_from' => $from, 'purity_to' => $to],
        ]];
    });
}

/**
 * POST /api/linggen/wash {confirm} —— 洗灵（§2.5/S5）
 * confirm=false 只回预览；true 时：未付费则复核窗口/次数/灵石→扣费计数→掷候选
 * （排除原主根）；已付费未锁定（wash_pending）凭记账重抽，不重扣不重计数。
 */
function linggen_wash(int $uid, bool $confirm = false, ?int $now = null): array
{
    $now = $now ?? time();
    if (!$confirm) {
        try {
            $pdo = db();
            $blob = lg_get_blob($pdo, $uid);
            if ($blob === null) {
                return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '请先同步一次存档再来'];
            }
            $lg = lg_normalize($blob['linggen'] ?? null);
            return ['ok' => true, 'preview' => lg_wash_preview($blob, $lg, $now), 'state' => lg_view($blob, $now)];
        } catch (Throwable $e) {
            error_log('[fanren2] linggen_wash: ' . $e->getMessage());
            return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
        }
    }
    return lg_mutate($uid, function (array $blob) use ($now, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (empty($lg['ce_done']) || $lg['root'] === null) {
            lg_fail('NOT_PICKED', '先测灵锁定主根');
        }
        $pick = $lg['pick'] ?? null;
        $paidCost = 0;
        if (empty($lg['wash_pending'])) {
            if (is_array($pick) && (int)($pick['expire_ts'] ?? 0) > $now) {
                lg_fail('PICK_BUSY', '有待选候选未定，先定根再来');
            }
            if ((int)$lg['wash_count'] >= LG_WASH_MAX) {
                lg_fail('WASH_MAX', '洗灵生涯三次已用尽');
            }
            $pv = lg_wash_preview($blob, $lg, $now);
            if (!$pv['window_open']) {
                lg_fail('NO_WINDOW', '洗灵只在大境界突破后 7 天内可发起');
            }
            $cost = LG_WASH_COST[(int)$lg['wash_count']];
            $stones = (int)($blob['stones'] ?? 0);
            if ($stones < $cost) {
                lg_fail('NO_STONES', '灵石不足（需 ' . $cost . '，现有 ' . $stones . '）');
            }
            $blob['stones'] = $stones - $cost;
            $lg['wash_count'] = (int)$lg['wash_count'] + 1;
            $lg['wash_pending'] = true;
            $paidCost = $cost;
            if (function_exists('ac_log')) {
                ac_log($uid, 'LINGGEN_WASH_PAY', ['count' => $lg['wash_count'], 'cost' => $cost]);
            }
        } elseif (is_array($pick) && (int)($pick['expire_ts'] ?? 0) > $now && ($pick['kind'] ?? '') === 'wash') {
            return [null, ['state' => lg_view($blob, $now), 'redrawn' => false]];
        }
        $lg['pick'] = [
            'kind' => 'wash',
            'candidates' => lg_draw_pool([(string)$lg['root']]),
            'expire_ts' => $now + LG_PICK_TTL,
        ];
        $blob['linggen'] = $lg;
        return [$blob, [
            'state' => lg_view($blob, $now),
            'redrawn' => true, 'paid_cost' => $paidCost,
        ]];
    });
}

/**
 * POST /api/linggen/wash_pick {idx:1|2|3} —— 洗灵锁定新主根（§2.5/P4）
 * 纯度重掷为 [40, 当前大境界 cap] 均匀整数，原纯度作废；副根/变异记账不随洗灵清除
 * （variant 是「已完成变异觉醒」的生涯锁；sub 是已得副根，均按只增口径保留）。
 */
function linggen_wash_pick(int $uid, $idx, ?int $now = null): array
{
    $now = $now ?? time();
    $idx = (int)$idx;
    return lg_mutate($uid, function (array $blob) use ($now, $idx, $uid) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        if (empty($lg['wash_pending'])) {
            lg_fail('NO_PENDING', '没有进行中的洗灵，先确认洗灵');
        }
        if ($idx < 1 || $idx > 3) {
            lg_fail('BAD_IDX', '回复洗灵 1~3 锁定新主根');
        }
        $pick = $lg['pick'] ?? null;
        if (!is_array($pick) || ($pick['kind'] ?? '') !== 'wash') {
            lg_fail('NO_PICK', '当前没有洗灵候选，请重新确认洗灵（不重扣灵石）');
        }
        if ((int)($pick['expire_ts'] ?? 0) <= $now) {
            lg_fail('PICK_EXPIRED', '候选已过期，请重新确认洗灵（不重扣灵石）');
        }
        $cands = (array)($pick['candidates'] ?? []);
        $new = (string)($cands[$idx - 1] ?? '');
        if ($new === '' || !isset(LG_ROOTS[$new])) {
            lg_fail('BAD_IDX', '候选不存在，请重新确认洗灵');
        }
        $old = (string)$lg['root'];
        $major = lg_major_of((int)($blob['player']['realm'] ?? 0));
        $cap = LG_MAJOR_CAPS[$major];
        $purity = random_int(LG_WASH_PURITY_MIN, max(LG_WASH_PURITY_MIN, $cap));
        $lg['root'] = $new;
        $lg['purity'] = $purity;
        $lg['tier'] = lg_tier_of($purity)['id'];
        $lg['pick'] = null;
        $lg['wash_pending'] = false;
        if (!in_array($new, (array)$lg['codex'], true)) {
            $lg['codex'][] = $new;
        }
        $lg = lg_history_push($lg, $now, 'wash', $old, $new);
        $lg = lg_titles_sync($lg);
        $blob['linggen'] = $lg;
        if (function_exists('ac_log')) {
            ac_log($uid, 'LINGGEN_WASH', ['from' => $old, 'to' => $new, 'purity' => $purity]);
        }
        return [$blob, [
            'state' => lg_view($blob, $now),
            'result' => ['from' => $old, 'to' => $new, 'purity' => $purity],
        ]];
    });
}

/**
 * POST /api/linggen/gong {line} —— 引灵试炼计数上报（§3.2/§五 百工坊咬合）
 * 客户端在五条工艺线「完成」时上报线名；仅当线名恰为当前主根的源系工艺线
 * 时 gong_total +1（§3.1 定义即源系对应线计数）。变异不改变源系工艺线，
 * 故变异前后同线连续累计。无根/异线一律不计（counted=false，不报错）。
 */
function linggen_gong(int $uid, string $line, ?int $now = null): array
{
    if (!in_array($line, LG_CRAFT_LINES, true)) {
        return ['ok' => false, 'err' => 'BAD_LINE', 'msg' => '未知工艺线'];
    }
    return lg_mutate($uid, function (array $blob) use ($line) {
        $lg = lg_normalize($blob['linggen'] ?? null);
        $root = $lg['root'] !== null ? (string)$lg['root'] : null;
        if ($root === null || (LG_ROOTS[$root]['craft'] ?? null) !== $line) {
            return [null, ['gong_total' => (int)$lg['gong_total'], 'counted' => false]];
        }
        $lg['gong_total'] = (int)$lg['gong_total'] + 1;
        $blob['linggen'] = $lg;
        return [$blob, ['gong_total' => (int)$lg['gong_total'], 'counted' => true]];
    });
}
