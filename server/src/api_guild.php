<?php
/**
 * 凡人修真2 · 宗门服务端化（P4）
 * 与单机宗门（state.sect）完全独立的新系统：创建/加入/捐献/职位管理全走服务端。
 * API：POST /api/guilds 创建 · GET /api/guilds?name= 搜索 · GET /api/guilds/mine 我的宗门
 *      POST /api/guilds/:id/join 加入 · POST /api/guilds/leave 退出
 *      POST /api/guilds/donate 捐献 · POST /api/guilds/kick 踢人
 *      POST /api/guilds/promote 任命 · POST /api/guilds/transfer 转让宗主
 * 宗门 buff：level * 1% 攻击/气血（客户端乘进 stats；上报 panel/pushDefense 时客户端剔除，
 * 服务端 ac_expected_stats 保持 2% 不动）。user_id 一律取自 require_auth，不信任客户端。
 * 全部 SQL 预处理；错误格式 ['ok'=>false,'err'=>'CODE','msg'=>'中文']。
 * 灵石读写复用 api_trade 的 trade_get_blob / trade_put_blob（index.php 已先 require）。
 */
declare(strict_types=1);

const GUILD_CREATE_COST = 5000;   // 创建宗门消耗灵石
const GUILD_LV1_FUNDS = 50000;    // Lv1→2 需累计资金 5 万，之后每级 ×3（15万/45万…）
const GUILD_ROLES = ['leader', 'elder', 'disciple'];
const GUILD_ROLE_TXT = ['leader' => '宗主', 'elder' => '长老', 'disciple' => '弟子'];

/** 宗门流程内部异常：携带 err 码，外层转统一错误格式 */
class GuildFlowEx extends Exception
{
    public string $gErr;
    public function __construct(string $err, string $msg)
    {
        $this->gErr = $err;
        parent::__construct($msg);
    }
}
function guild_fail(string $err, string $msg): void
{
    throw new GuildFlowEx($err, $msg);
}

/** 字数统计（中文按字算） */
function guild_name_len(string $s): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($s, 'UTF-8');
    }
    return strlen($s);
}

/** 升到下一级所需累计资金：Lv1→2 需 5 万，之后每级 ×3 */
function guild_level_need(int $level): int
{
    return (int)(GUILD_LV1_FUNDS * pow(3, $level - 1));
}

/** 取我的宗门行 + 我的成员行（无则对应为 null） */
function guild_my_rows($pdo, int $uid): array
{
    $st = $pdo->prepare('SELECT * FROM guild_members WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $m = $st->fetch();
    if (!$m) {
        return [null, null];
    }
    $st = $pdo->prepare('SELECT * FROM guilds WHERE id = ? LIMIT 1');
    $st->execute([(int)$m['guild_id']]);
    $g = $st->fetch();
    return [$g ?: null, $m];
}

/** 宗门公开视图（不暴露 leader_id 等内部字段） */
function guild_view(array $g, int $memberCount): array
{
    $level = (int)$g['level'];
    return [
        'id'           => (int)$g['id'],
        'name'         => (string)$g['name'],
        'level'        => $level,
        'funds'        => (int)$g['funds'],
        'member_count' => $memberCount,
        'buff_pct'     => $level, // 攻击/气血 +level%
        'created_at'   => (int)$g['created_at'],
    ];
}

function guild_member_count($pdo, int $gid): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM guild_members WHERE guild_id = ?');
    $st->execute([$gid]);
    return (int)$st->fetchColumn();
}

/**
 * 创建宗门 POST /api/guilds {name}
 * 扣 5000 灵石（读该用户 saves.blob，不足 → NO_STONES）；建宗门 + 自己为宗主。
 */
function guild_create(int $uid, $name): array
{
    try {
        $pdo = db();
        $name = trim((string)$name);
        $len = guild_name_len($name);
        if ($len < 2 || $len > 12) {
            guild_fail('GUILD_NAME_BAD', '宗门名需 2-12 个字');
        }

        [, $mine] = guild_my_rows($pdo, $uid);
        if ($mine) {
            guild_fail('IN_GUILD', '已加入宗门，请先退出当前宗门');
        }
        $st = $pdo->prepare('SELECT id FROM guilds WHERE name = ? LIMIT 1');
        $st->execute([$name]);
        if ($st->fetch()) {
            guild_fail('GUILD_NAME_TAKEN', '宗门名已被占用');
        }
        $st->closeCursor(); // P7：释放读快照

        $blob = trade_get_blob($pdo, $uid);
        if ($blob === null) {
            guild_fail('NO_SAVE', '请先同步一次存档再创建宗门');
        }
        if ((int)($blob['stones'] ?? 0) < GUILD_CREATE_COST) {
            guild_fail('NO_STONES', '灵石不足（创建宗门需 ' . GUILD_CREATE_COST . ' 灵石）');
        }

        $now = time();
        db_begin_write();
        try {
            $blob['stones'] = (int)$blob['stones'] - GUILD_CREATE_COST;
            trade_put_blob($pdo, $uid, $blob);

            $st = $pdo->prepare(
                'INSERT INTO guilds (name, leader_id, level, funds, created_at) VALUES (?, ?, 1, 0, ?)'
            );
            $st->execute([$name, $uid, $now]);
            $gid = (int)$pdo->lastInsertId();

            $st = $pdo->prepare(
                "INSERT INTO guild_members (guild_id, user_id, role, contributed, joined_at) VALUES (?, ?, 'leader', 0, ?)"
            );
            $st->execute([$gid, $uid, $now]);
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }

        ac_log($uid, 'GUILD_CREATE', ['guild_id' => $gid, 'name' => $name]);
        return ['ok' => true, 'guild_id' => $gid, 'cost' => GUILD_CREATE_COST];
    } catch (GuildFlowEx $e) {
        return ['ok' => false, 'err' => $e->gErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guild_create: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 按名搜索宗门 GET /api/guilds?name=xxx（加入入口用，最多 20 条）
 */
function guild_search(string $q): array
{
    $pdo = db();
    $q = trim($q);
    if ($q === '') {
        return ['ok' => true, 'list' => []];
    }
    $st = $pdo->prepare(
        'SELECT g.*, (SELECT COUNT(*) FROM guild_members m WHERE m.guild_id = g.id) AS member_count ' .
        'FROM guilds g WHERE g.name LIKE ? ORDER BY g.level DESC, g.id DESC LIMIT 20'
    );
    $st->execute(['%' . $q . '%']);
    $out = [];
    foreach ($st->fetchAll() as $g) {
        $out[] = guild_view($g, (int)$g['member_count']);
    }
    return ['ok' => true, 'list' => $out];
}

/**
 * 加入宗门 POST /api/guilds/:id/join
 */
function guild_join(int $uid, int $gid): array
{
    try {
        $pdo = db();
        if ($gid <= 0) {
            guild_fail('GUILD_NOT_FOUND', '宗门不存在');
        }
        [, $mine] = guild_my_rows($pdo, $uid);
        if ($mine) {
            guild_fail('IN_GUILD', '已加入宗门，请先退出当前宗门');
        }
        $st = $pdo->prepare('SELECT * FROM guilds WHERE id = ? LIMIT 1');
        $st->execute([$gid]);
        $g = $st->fetch();
        if (!$g) {
            guild_fail('GUILD_NOT_FOUND', '宗门不存在');
        }

        $st = $pdo->prepare(
            "INSERT INTO guild_members (guild_id, user_id, role, contributed, joined_at) VALUES (?, ?, 'disciple', 0, ?)"
        );
        $st->execute([$gid, $uid, time()]);
        ac_log($uid, 'GUILD_JOIN', ['guild_id' => $gid]);
        return ['ok' => true, 'guild_id' => $gid, 'guild' => guild_view($g, guild_member_count($pdo, $gid))];
    } catch (GuildFlowEx $e) {
        return ['ok' => false, 'err' => $e->gErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guild_join: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 退出宗门 POST /api/guilds/leave（宗主须先转让）
 */
function guild_leave(int $uid): array
{
    try {
        $pdo = db();
        [$g, $mine] = guild_my_rows($pdo, $uid);
        if (!$mine) {
            guild_fail('NO_GUILD', '尚未加入任何宗门');
        }
        if ($mine['role'] === 'leader') {
            guild_fail('LEADER_CANNOT_LEAVE', '宗主不能直接退出，请先转让宗主之位');
        }
        $st = $pdo->prepare('DELETE FROM guild_members WHERE user_id = ?');
        $st->execute([$uid]);
        ac_log($uid, 'GUILD_LEAVE', ['guild_id' => (int)$mine['guild_id']]);
        return ['ok' => true];
    } catch (GuildFlowEx $e) {
        return ['ok' => false, 'err' => $e->gErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guild_leave: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/** 目标成员行（必须与操作者同宗门），否则报错 */
function guild_target_row($pdo, array $actorMember, int $target): array
{
    if ($target <= 0) {
        guild_fail('TARGET_NOT_FOUND', '目标不存在');
    }
    $st = $pdo->prepare('SELECT * FROM guild_members WHERE user_id = ? LIMIT 1');
    $st->execute([$target]);
    $t = $st->fetch();
    if (!$t || (int)$t['guild_id'] !== (int)$actorMember['guild_id']) {
        guild_fail('TARGET_NOT_FOUND', '目标不在你的宗门');
    }
    return $t;
}

/**
 * 踢人 POST /api/guilds/kick {target_id}
 * 宗主可踢长老/弟子；长老只能踢弟子；不能踢宗主/自己。
 */
function guild_kick(int $actor, int $target): array
{
    try {
        $pdo = db();
        [, $am] = guild_my_rows($pdo, $actor);
        if (!$am) {
            guild_fail('NOT_IN_GUILD', '你尚未加入宗门');
        }
        if ($am['role'] === 'disciple') {
            guild_fail('PERMISSION_DENIED', '只有宗主/长老可以踢人');
        }
        $tm = guild_target_row($pdo, $am, $target);
        if ($target === $actor) {
            guild_fail('CANNOT_KICK_SELF', '不能踢自己，请用退出宗门');
        }
        if ($tm['role'] === 'leader') {
            guild_fail('CANNOT_KICK_LEADER', '不能踢宗主');
        }
        if ($am['role'] === 'elder' && $tm['role'] === 'elder') {
            guild_fail('PERMISSION_DENIED', '长老不能踢长老');
        }
        $st = $pdo->prepare('DELETE FROM guild_members WHERE user_id = ?');
        $st->execute([$target]);
        ac_log($actor, 'GUILD_KICK', ['guild_id' => (int)$am['guild_id'], 'target' => $target]);
        return ['ok' => true];
    } catch (GuildFlowEx $e) {
        return ['ok' => false, 'err' => $e->gErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guild_kick: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 任命 POST /api/guilds/promote {target_id, role}
 * 仅宗主可操作，role 只能是 elder/disciple。
 */
function guild_promote(int $actor, int $target, $role): array
{
    try {
        $pdo = db();
        [, $am] = guild_my_rows($pdo, $actor);
        if (!$am) {
            guild_fail('NOT_IN_GUILD', '你尚未加入宗门');
        }
        if ($am['role'] !== 'leader') {
            guild_fail('PERMISSION_DENIED', '只有宗主可以任命职位');
        }
        $role = (string)$role;
        if ($role !== 'elder' && $role !== 'disciple') {
            guild_fail('BAD_ROLE', '职位非法（只能任命长老/弟子）');
        }
        $tm = guild_target_row($pdo, $am, $target);
        if ($target === $actor) {
            guild_fail('CANNOT_CHANGE_SELF', '不能变更自己的职位（交接请用转让宗主）');
        }
        if ($tm['role'] === 'leader') {
            guild_fail('CANNOT_CHANGE_LEADER', '不能变更宗主的职位');
        }
        $st = $pdo->prepare('UPDATE guild_members SET role = ? WHERE user_id = ?');
        $st->execute([$role, $target]);
        ac_log($actor, 'GUILD_PROMOTE', ['guild_id' => (int)$am['guild_id'], 'target' => $target, 'role' => $role]);
        return ['ok' => true, 'role' => $role, 'role_txt' => GUILD_ROLE_TXT[$role]];
    } catch (GuildFlowEx $e) {
        return ['ok' => false, 'err' => $e->gErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guild_promote: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 转让宗主 POST /api/guilds/transfer {target_id}
 * 仅宗主可操作；原宗主降为长老。
 */
function guild_transfer(int $actor, int $target): array
{
    try {
        $pdo = db();
        [$g, $am] = guild_my_rows($pdo, $actor);
        if (!$am) {
            guild_fail('NOT_IN_GUILD', '你尚未加入宗门');
        }
        if ($am['role'] !== 'leader') {
            guild_fail('PERMISSION_DENIED', '只有宗主可以转让');
        }
        $tm = guild_target_row($pdo, $am, $target);
        if ($target === $actor) {
            guild_fail('CANNOT_TRANSFER_SELF', '不能转让给自己');
        }
        $gid = (int)$am['guild_id'];

        db_begin_write();
        try {
            $st = $pdo->prepare("UPDATE guild_members SET role = 'elder' WHERE user_id = ?");
            $st->execute([$actor]);
            $st = $pdo->prepare("UPDATE guild_members SET role = 'leader' WHERE user_id = ?");
            $st->execute([$target]);
            $st = $pdo->prepare('UPDATE guilds SET leader_id = ? WHERE id = ?');
            $st->execute([$target, $gid]);
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }
        ac_log($actor, 'GUILD_TRANSFER', ['guild_id' => $gid, 'new_leader' => $target]);
        return ['ok' => true, 'new_leader' => $target];
    } catch (GuildFlowEx $e) {
        return ['ok' => false, 'err' => $e->gErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guild_transfer: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 捐献 POST /api/guilds/donate {stones}
 * stones>0 整数；blob 扣灵石；guilds.funds += stones；members.contributed += stones；
 * 达阈值自动升级（可连升），返回新 level。
 */
function guild_donate(int $uid, $stones): array
{
    try {
        $pdo = db();
        if (!is_numeric($stones) || (int)$stones <= 0 || (float)$stones != (int)$stones) {
            guild_fail('DONATE_INVALID', '捐献数量必须为正整数');
        }
        $stones = (int)$stones;
        if ($stones > 100000000) {
            guild_fail('DONATE_INVALID', '单次捐献不能超过 1 亿灵石');
        }

        [$g, $mine] = guild_my_rows($pdo, $uid);
        if (!$mine || !$g) {
            guild_fail('NO_GUILD', '尚未加入任何宗门');
        }
        $blob = trade_get_blob($pdo, $uid);
        if ($blob === null) {
            guild_fail('NO_SAVE', '请先同步一次存档再捐献');
        }
        if ((int)($blob['stones'] ?? 0) < $stones) {
            guild_fail('NO_STONES', '灵石不足');
        }

        $gid = (int)$mine['guild_id'];
        db_begin_write();
        try {
            $blob['stones'] = (int)$blob['stones'] - $stones;
            trade_put_blob($pdo, $uid, $blob);

            $st = $pdo->prepare('UPDATE guild_members SET contributed = contributed + ? WHERE user_id = ?');
            $st->execute([$stones, $uid]);

            $funds = (int)$g['funds'] + $stones;
            $level = (int)$g['level'];
            while ($funds >= guild_level_need($level)) {
                $level++;
            }
            $st = $pdo->prepare('UPDATE guilds SET funds = ?, level = ? WHERE id = ?');
            $st->execute([$funds, $level, $gid]);
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            throw $e;
        }

        $oldLevel = (int)$g['level'];
        ac_log($uid, 'GUILD_DONATE', ['guild_id' => $gid, 'stones' => $stones, 'level' => $level]);
        return [
            'ok' => true, 'donated' => $stones, 'funds' => $funds,
            'level' => $level, 'leveled_up' => $level > $oldLevel,
            'next_need' => guild_level_need($level),
        ];
    } catch (GuildFlowEx $e) {
        return ['ok' => false, 'err' => $e->gErr, 'msg' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[fanren2] guild_donate: ' . $e->getMessage());
        return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
    }
}

/**
 * 我的宗门 GET /api/guilds/mine
 * 宗门信息 + 成员列表（含每人 contributed）+ 我的 role。无宗门 → NO_GUILD。
 */
function guild_info(int $uid): array
{
    $pdo = db();
    [$g, $mine] = guild_my_rows($pdo, $uid);
    if (!$mine || !$g) {
        return ['ok' => false, 'err' => 'NO_GUILD', 'msg' => '尚未加入任何宗门'];
    }
    $gid = (int)$mine['guild_id'];
    $st = $pdo->prepare(
        'SELECT m.user_id, m.role, m.contributed, m.joined_at, u.name FROM guild_members m ' .
        'JOIN users u ON u.id = m.user_id WHERE m.guild_id = ? ' .
        "ORDER BY CASE m.role WHEN 'leader' THEN 0 WHEN 'elder' THEN 1 ELSE 2 END, m.contributed DESC"
    );
    $st->execute([$gid]);
    $members = [];
    foreach ($st->fetchAll() as $r) {
        $members[] = [
            'user_id'     => (int)$r['user_id'],
            'name'        => (string)$r['name'],
            'role'        => (string)$r['role'],
            'role_txt'    => GUILD_ROLE_TXT[$r['role']] ?? (string)$r['role'],
            'contributed' => (int)$r['contributed'],
            'joined_at'   => (int)$r['joined_at'],
        ];
    }
    $role = (string)$mine['role'];
    return [
        'ok'      => true,
        'guild'   => guild_view($g, count($members)),
        'members' => $members,
        'my'      => [
            'role'        => $role,
            'role_txt'    => GUILD_ROLE_TXT[$role] ?? $role,
            'contributed' => (int)$mine['contributed'],
        ],
    ];
}
