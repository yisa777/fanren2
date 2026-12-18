# 凡人修真2 · 后端（Phase 3a 骨架）

PHP 8.3 + MySQL（PDO），**零 composer 依赖**，全部手写。
目录：

```
server/
  public/index.php      # 前端控制器：路由分发 + JSON 统一封装
  src/db.php            # PDO 连接（环境变量配置；注释含 SQLite fallback 改法）
  src/auth.php          # 注册/登录/token（Bearer，库中存哈希，30天过期）
  src/api_time.php      # 服务端时间
  src/api_save.php      # 存档上传/下载 + 校验（≤512KB、v/player 字段、level 1~120）
  src/api_validate.php  # 战斗结算校验示例（回合/伤害上限/时长）
  schema.sql            # users、tokens、saves 三表；trades/guilds/pvp 为 3b/3c 占位注释
```

## API 契约（v1）

| 方法 | 路径 | 说明 |
|---|---|---|
| POST | /api/register | {name, password} → {ok, uid, token}（name 唯一，password≥6，bcrypt） |
| POST | /api/login | {name, password} → {ok, uid, token} |
| GET | /api/time | 需 token → {ok, now, date} |
| PUT | /api/save | 需 token，{blob} → {ok, version} |
| GET | /api/save | 需 token → {ok, blob, updated_at}（无存档 blob 为 null） |
| POST | /api/validate/battle | 需 token，{replay:{rounds,dmgDealt,duration}} → {ok, checks:[]} |

统一错误：`{ok:false, err:"CODE", msg:"..."}`；所有时间用服务端 `time()`。

## 本地运行（php -S）

```bash
cd server
# 无 MySQL 时用 SQLite 本地测试（需 php-sqlite3）：
export GAME_DB_DSN="sqlite:$PWD/data.db"
# SQLite 版建表（把 AUTO_INCREMENT→AUTOINCREMENT、MEDIUMTEXT→TEXT）：
#   按 schema.sql 手工建三表，或用项目内脚本建（见下）
php -S 127.0.0.1:8091 -t public
```

SQLite 快速建表（一次性）：

```bash
export GAME_DB_DSN="sqlite:$PWD/data.db"
php -r '
$pdo = new PDO(getenv("GAME_DB_DSN"));
$pdo->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(32) NOT NULL UNIQUE, pass_hash VARCHAR(255) NOT NULL, created_at INT NOT NULL, updated_at INT NOT NULL)");
$pdo->exec("CREATE TABLE IF NOT EXISTS tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, expires_at INT NOT NULL, created_at INT NOT NULL)");
$pdo->exec("CREATE TABLE IF NOT EXISTS saves (user_id INT NOT NULL PRIMARY KEY, blob TEXT NOT NULL, version INT NOT NULL DEFAULT 1, updated_at INT NOT NULL)");
echo "tables ok\n";'
```

本地冒烟（token 换成实际返回）：

```bash
curl -s -X POST 127.0.0.1:8091/api/register -d '{"name":"test1","password":"<your-password>"}'; echo
T=<token>
curl -s -H "Authorization: Bearer $T" 127.0.0.1:8091/api/time; echo
curl -s -X PUT -H "Authorization: Bearer $T" 127.0.0.1:8091/api/save -d '{"blob":{"v":6,"player":{"level":10,"atk":50}}}'; echo
curl -s -H "Authorization: Bearer $T" 127.0.0.1:8091/api/save; echo
curl -s -X POST -H "Authorization: Bearer $T" 127.0.0.1:8091/api/validate/battle -d '{"replay":{"rounds":10,"dmgDealt":1200,"duration":60}}'; echo
```

## 部署到 www.example.com（nginx + PHP 8.3）

1. 建库导表：
   ```sql
   CREATE DATABASE fanren2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   -- 再依次导入 schema.sql、schema_p8_*.sql、schema_p12.sql
   ```
   并建专用 MySQL 用户（只给 fanren2 库权限）。
2. 上传文件：把 `server/` 整个传到主机，例如 `/var/www/fanren2-server/`；
   **只让 nginx 暴露 `public/` 目录**，`src/`、`schema.sql` 不得直接对外。
3. nginx 参考（按主机实际路径调整）：
   ```nginx
   server {
       listen 80;
       server_name api.example.com;   # 或 www.example.com 下的 /api/ 路径
       root /var/www/fanren2-server/public;
       index index.php;
       location / {
           try_files $uri $uri/ /index.php?$query_string;
       }
       location ~ \.php$ {
           include fastcgi_params;
           fastcgi_pass unix:/run/php/php8.3-fpm.sock;  # 按主机实际 sock 调整
           fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
       }
   }
   ```
4. 环境变量（php-fpm 池配置或 nginx `fastcgi_param`）：
   ```
   GAME_DB_DSN=mysql:host=127.0.0.1;port=3306;dbname=fanren2;charset=utf8mb4
   GAME_DB_USER=fanren2
   GAME_DB_PASS=******
   ```
   fpm 方式：在 `/etc/php/8.3/fpm/pool.d/www.conf` 加 `env[GAME_DB_DSN]=...` 后 reload。
5. 上线前检查：`php -l` 全文件通过；`curl` 走一遍注册→登录→time→PUT/GET save→validate。

## 安全说明

- SQL 全部预处理，无拼接；密码 bcrypt；token 明文只返回一次，库中存 sha256。
- 存档 512KB 上限 + 字段白名单校验；所有时间取服务端 `time()`。
- 生产建议再加：HTTPS（Let's Encrypt）、Nginx 限流（防爆破注册/登录）、
  错误日志落盘不回显堆栈（已做兜底）。
