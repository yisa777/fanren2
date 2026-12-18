# 凡人修真2 · 管理后台

独立于游戏 `/api/*` 的运营后台：玩家管理、风控日志、公告、邮件、活动开关。

## 目录

| 文件 | 说明 |
|---|---|
| `config.php` / `lib.php` | 公共引导：独立 session（`FR2ADMIN`，cookie Path=`/admin/`）、鉴权、审计、CSRF、HTML 转义 |
| `login.php` / `logout.php` | 管理员登录/退出（bcrypt 验密） |
| `index.php` | 总览：注册总数、日新增、心跳在线、近7天活跃玩家货币均值与灵石 Top10、最近后台操作 |
| `players.php` | 玩家搜索/档案/封禁解封/强制下线/查看风控记录 |
| `opslog.php` | 风控日志浏览（按类型/时间/玩家过滤） |
| `announces.php` | 公告增删改查 |
| `mails.php` | 全服/个人邮件发送（附件白名单校验） |
| `events.php` | 活动开关（`double_exp` / `double_drop`，JSON 时间窗） |
| `seed_admin.php` | 命令行创建管理员账号 |
| `smoke_admin.sh` | 后台冒烟测试（可复跑） |

## 部署（nginx，独立 `/admin/` 目录）

后台不要挂到游戏 `/api/*` 路由下，单独一个 location：

```nginx
server {
listen 80;
server_name admin.example.com; # 建议单独域名或内网域名

root /var/www/fanren2/server;

# 游戏 API（已有）
location /api/ {
#... 现有 php-fpm 配置
}

# 管理后台
location /admin/ {
alias /var/www/fanren2/server/admin/;
index index.php;
location ~ \.php$ {
include fastcgi_params;
fastcgi_param SCRIPT_FILENAME $request_filename;
fastcgi_pass unix:/run/php/php8.3-fpm.sock;
}
# 可选：再加一层 IP 白名单
# allow 1.2.3.4; deny all;
}

# 禁止直接访问 seed 脚本（它只能在命令行跑，web 访问会 403）
location = /admin/seed_admin.php { return 403;}
}
```

注意：

- `alias` 末尾斜杠与 `location /admin/` 末尾斜杠保持一致。
- session cookie 的 Path 固定为 `/admin/`，只随后台请求发送；游戏 API 只认 `Authorization: Bearer`，两者完全隔离。
- 建议后台域名只放内网/VPN，或加 IP 白名单；登录失败会记 `admin_log`（`login_fail`）。

## 创建首个管理员

```bash
cd server
php admin/seed_admin.php
# 按提示输入用户名 / 密码（≥6位，bcrypt 存储）
# 第一个创建的账号角色为 super，之后为 admin
```

非交互（脚本/冒烟测试用）：

```bash
FR2_ADMIN_USER=boss FR2_ADMIN_PASS='xxxxxx' php admin/seed_admin.php
```

## 数据表

`schema.sql` 已包含（全部 `IF NOT EXISTS`，老库重导安全）：

- `admins`（id, username 唯一, pass_hash, role, created_at）
- `announces`（id, title≤60, content≤2000, starts_at, ends_at, created_at）
- `mails`（id, user_id, title≤60, content≤2000, attachments JSON, is_read, created_at）
- `mail_claims`（mail_id, user_id 联合主键：全服邮件每人限领一次）
- `sys_config`（k, v：`double_exp` / `double_drop`，值为 `{"on":0/1,"starts_at":0,"ends_at":0}`，时间戳为 0 表示该端不限）
- `admin_log`（id, admin_id, action, detail, created_at）
- `users.banned`（TINYINT，兼容写法追加；=1 时登录与所有鉴权接口返回 `BANNED`）

## 冒烟测试

```bash
bash server/admin/smoke_admin.sh
```

流程：建 sqlite 测试库 → seed 建号 → 未登录跳转 → 登录 → 总览有数 → 发公告 → 发全服/个人邮件 → 封禁/解封玩家 → 查 `admin_log` 有记录。
