# 通用部署

本文档说明如何将图拉云业务/财务系统部署到生产环境。

## 1. 环境要求

- Linux（推荐 Ubuntu 22.04+ / Debian 12）或 Windows Server
- PHP 8.3 +
- MySQL 8.0 +
- Redis 6.0 +
- Composer 2.x
- Node.js 20+（构建前端）
- Nginx（或任意静态服务器 + 反代）

> [!WARNING] 警告：对于 PHP 8.3 用户
> 请使用**已修补 [CVE-2026-109618](https://nvd.nist.gov/vuln/detail/cve-2026-109618) / [CVE-2026-109619](https://nvd.nist.gov/vuln/detail/cve-2026-109619) 的版本**
>
> 若无法立刻应用补丁，请将 `session.upload_progress.enabled=0` 写入 php.ini / FPM 池并重启全部 worker，并择日升级PHP

> [!TIP] 注意
> 该系统最低兼容MySQL 5.7.8。MySQL5.7 已 EOL，仅做兼容性支持。
>
> 使用 8.0 的 mysqldump 客户端备份 5.7 服务端时需增加 `--column-statistics=0`。
>
> **5.7 部署必须在 my.cnf 的 `mysqld` 段设置 `explicit_defaults_for_timestamp=ON`**

### 扩展与禁用函数

PHP 版本、扩展与禁用函数清单位于 `backend/app/Support/EnvironmentRequirements.php`

本文档不重复维护该清单。装完依赖后可自查：

```bash
cd backend
php artisan app:doctor          # 必选项：版本、必需扩展、禁用函数
php artisan app:doctor --all    # 附带列出建议安装但不阻断的扩展
```

> [!IMPORTANT] 注意
> 宝塔面板默认禁用 `putenv`、`proc_open`、`symlink`，导致 `.env` 读取与进程调用失败。
>
> 解除方式：宝塔 → 软件商店 → PHP → 禁用函数，删除这三个函数后重启 PHP，再使用 `php artisan app:doctor` 复核。

## 2. 准备代码

```bash
git clone https://github.com/25Cloud/TuraIDC TuraIDC
cd TuraIDC
```

## 3. 后端部署

### 3.1 安装依赖与配置

```bash
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

编辑 `.env` 内容：
::: code-group

```bash [应用配置]
APP_ENV=production
APP_DEBUG=false
```

```bash [地址配置]
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
```

```bash [数据库配置]
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=finance
DB_USERNAME=finance
DB_PASSWORD=你的强密码
```

```bash [Redis配置]
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
```

> [!IMPORTANT] 多机部署必须用共享缓存
> 下单/支付/退款/上游开通/提现等资金链路的并发保护（幂等键、互斥锁、支付会话）全部依赖
> `Cache::lock`。`CACHE_STORE` 必须是 **Redis**（或多机共享的缓存服务）；
> 配成 `file` 或 `array` 时这些锁只在单机生效——两台以上 PHP 节点会各自持锁，
> 等于并发保护失效（可能出现重复下单、重复开通、重复退款）。
> 单机部署用 `file` 可以使用，但一旦扩到多机，务必先切 Redis 再扩。

:::

> [!IMPORTANT] 注意
> `地址分配` 建议填入不同的域名，该内容将用于构建前端

### 3.2 初始化数据库

```bash
mysql -u root -p -e "CREATE DATABASE finance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p finance < database/schema/mysql-schema.sql
php artisan migrate --force
php artisan db:seed --class=Database\\Seeders\\SettingsSeeder
```

### 3.3 创建超管账号

```bash
php artisan tinker
App\Models\AdminUser::create([
    'username' => 'admin',
    'password' => '你的强密码',
    'role_id'  => 1,
    'nickname' => '管理员',
    'status'   => 1,
]);
```

> [!TIP]
> 超管创建后，您可在管理后台继续创建其他角色/员工账号。

### 3.4 配置计划任务

将以下 `cron` 任务加入系统 crontab：

```bash
* * * * * cd /TuraIDC根目录/backend && php artisan schedule:run >> /dev/null 2>&1
```

> [!CAUTION] 警告：禁止配置多个Cron任务
> 禁止多次配置常驻 `queue:work`，否则可能出现重复账单等问题；如需排查队列堆积，详见 [部署与调度指南](scheduling.md) 的手动消费命令。

### 3.5 缓存清理

```bash
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

## 4. 前端构建

在根目录执行：

```bash
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run build:frontends
```

| 前端       | 产物目录                         | 端口（开发） |
| ---------- | -------------------------------- | ------------ |
| 官网       | `frontend-user-v3-www/dist/`     | 5175         |
| 用户控制台 | `frontend-user-v4-console/dist/` | 5173         |
| 管理后台   | `frontend-admin-v3/dist/`        | 5174         |

发布时请将各自 `dist/` 内容部署到对应 Nginx 站点

## 5. Nginx 配置

::: code-group

```nginx [后端配置]
server {
    listen 443 ssl http2;
    server_name api.example.com;

    root /path/to/TuraIDC/backend/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_read_timeout 120s;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

```nginx [前端配置]
<!-- 三个前端使用同一套配置模板，替换 `server_name` 与 `root` 即可 -->
server {
    listen 443 ssl http2;
    server_name www.example.com;

    root /path/to/TuraIDC/frontend-user-v3-www/dist;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

:::

## 6. 进程守护（supervisor）

队列由调度器驱动，**无需**常驻；需要进程守护的是 [VNC Relay](generic-more.md#vnc-relay进程驻守-控制台远程桌面)（可选）。

## 7. 备份

参考 `backend/scripts/backup_mysql.sh`（每日凌晨备份 MySQL 并保留 14 天）：

```bash
bash backend/scripts/backup_mysql.sh
```

建议同时备份：

- 数据库（`mysqldump --single-transaction --routines --triggers`）
- `backend/storage/app/private/`（上传文件、票据附件、日志归档）
- `backend/.env`（应用密钥与配置）

## 关联文档

- [宝塔部署](bt-panel.md)：面板化部署流程。
- [Docker / 1Panel 部署指南](docker-1panel.md)：容器化部署。
- [裸机源码](bare-metal.md)：无面板、无容器部署。
- [部署与调度指南](scheduling.md)：调度、队列与运维规则。
- [进阶操作](generic-more.md)：SEO、防串站等内容。
