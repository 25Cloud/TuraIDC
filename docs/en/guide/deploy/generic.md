---
source: guide/deploy/generic.md
sourceHash: 04c407ffa2ac66b863497e43d39958206620c21a50be853138d8f0b30d381465
translatedAt: 2026-11-28
---

# General Deployment Guide

This document describes how to deploy the TuraIDC business/finance system to a production environment.

## 1. Environment Requirements

- Linux (Ubuntu 22.04+ / Debian 12 recommended) or Windows Server
- PHP 8.3+
- MySQL 8.0+
- Redis 6.0+
- Composer 2.x
- Node.js 20+ (for building the frontends)
- Nginx (or any static server and reverse proxy)

> [!WARNING] Warning for PHP 8.3 users
> Use **a version that has been patched for [CVE-2026-109618](https://nvd.nist.gov/vuln/detail/cve-2026-109618) / [CVE-2026-109619](https://nvd.nist.gov/vuln/detail/cve-2026-109619)**.
>
> If you cannot apply the patch immediately, write `session.upload_progress.enabled=0` into php.ini / the FPM pool and restart all workers, then upgrade PHP at the earliest opportunity.

> [!TIP] Note
> The minimum compatible version is MySQL 5.7.8. MySQL 5.7 is EOL and is supported for compatibility only.
>
> When backing up a 5.7 server with an 8.0 mysqldump client, add `--column-statistics=0`.
>
> **A 5.7 deployment must set `explicit_defaults_for_timestamp=ON` in the `mysqld` section of my.cnf.**

### Extensions and Disabled Functions

The PHP version, required extensions and disabled-function list live in `backend/app/Support/EnvironmentRequirements.php`.

This document does not duplicate that list. After installing the dependencies you can check at any time:

```bash
cd backend
php artisan app:doctor          # Required: version, required extensions, disabled functions
php artisan app:doctor --all    # Also list recommended but non-blocking extensions
```

> [!IMPORTANT] Note
> BaoTa Panel disables `putenv`, `proc_open` and `symlink` by default, which breaks `.env` reading and process invocation.
>
> To fix it: BaoTa → App Store → PHP → Disabled Functions, remove those three functions, restart PHP, then re-check with `php artisan app:doctor`.

## 2. Prepare the Code

```bash
git clone https://github.com/25Cloud/TuraIDC TuraIDC
cd TuraIDC
```

## 3. Backend Deployment

### 3.1 Install Dependencies and Configure

```bash
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Edit the contents of `.env`:
::: code-group

```bash [App settings]
APP_ENV=production
APP_DEBUG=false
```

```bash [URL settings]
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
```

```bash [Database settings]
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=finance
DB_USERNAME=finance
DB_PASSWORD=你的强密码
```

```bash [Redis settings]
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
```

> [!IMPORTANT] Multi-node deployments must use a shared cache
> Concurrency protection on the money paths (order creation, payment, refunds, upstream
> provisioning, withdrawals) relies on `Cache::lock`. `CACHE_STORE` must be **Redis**
> (or another cache shared by all nodes); with `file` or `array` those locks only hold
> on a single machine, so two or more PHP nodes would each hold their own lock — the
> protection silently disappears (duplicate orders, duplicate provisioning, duplicate refunds).
> `file` is fine for a single-node install, but switch to Redis before scaling out.

:::

> [!IMPORTANT] Note
> Give each URL a distinct domain; these addresses are used when building the frontends.

### 3.2 Initialize the Database

```bash
mysql -u root -p -e "CREATE DATABASE finance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p finance < database/schema/mysql-schema.sql
php artisan migrate --force
php artisan db:seed --class=Database\\Seeders\\SettingsSeeder
```

### 3.3 Create the Super Administrator Account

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
> After the super administrator is created, you can create additional roles and staff accounts in the admin panel.

### 3.4 Configure Scheduled Tasks

Add the following `cron` entry to the system crontab:

```bash
* * * * * cd /TuraIDC根目录/backend && php artisan schedule:run >> /dev/null 2>&1
```

> [!CAUTION] Warning: do not configure multiple cron entries
> Do not configure multiple resident `queue:work` processes, otherwise duplicate invoices and other issues may occur; to investigate a queue backlog, see the manual consumption commands in the [Deployment and Scheduling Guide](scheduling.md).

### 3.5 Clear Caches

```bash
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

## 4. Frontend Build

Run from the repository root:

```bash
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run build:frontends
```

| Frontend         | Output directory                 | Port (development) |
| ---------------- | -------------------------------- | ------------------ |
| Official website | `frontend-user-v3-www/dist/`     | 5175               |
| User console     | `frontend-user-v4-console/dist/` | 5173               |
| Admin panel      | `frontend-admin-v3/dist/`        | 5174               |

When publishing, deploy the contents of each `dist/` to its corresponding Nginx site.

## 5. Nginx Configuration

::: code-group

```nginx [Backend settings]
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

```nginx [Frontend settings]
<!-- All three frontends share this template; just replace `server_name` and `root` -->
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

## 6. Process Supervision (supervisor)

Queues are driven by the scheduler and need **no** resident worker; the only process needing supervision is [VNC Relay](generic-more.md#vnc-relay-process-console-remote-desktop) (optional).

## 7. Backup

See `backend/scripts/backup_mysql.sh` (backs up MySQL every night and keeps 14 days):

```bash
bash backend/scripts/backup_mysql.sh
```

Also back up:

- The database (`mysqldump --single-transaction --routines --triggers`)
- `backend/storage/app/private/` (uploaded files, invoice attachments, log archives)
- `backend/.env` (application keys and configuration)

## Related Documentation

- [BaoTa Panel Deployment Guide](bt-panel.md): panel-based deployment workflow.
- [Docker / 1Panel Deployment Guide](docker-1panel.md): containerized deployment.
- [Bare-metal Source Deployment Guide](bare-metal.md): deployment without a panel or containers.
- [Deployment and Scheduling Guide](scheduling.md): scheduling, queues and operations rules.
- [Advanced Operations](generic-more.md): SEO, anti-site-hijacking and more.
