---
source: guide/deploy/bt-panel.md
sourceHash: 552b402a615d9bce0d206bbb074a2468d6bff9cd0a0aa4eda97c3523862fcce5
translatedAt: 2026-11-28
---

# BaoTa Panel Deployment Guide

A complete deployment walkthrough for a brand-new server. For day-to-day operations on an existing production environment, see the [Deployment and Scheduling Guide](scheduling.md).

> [!WARNING] 🧭 Migrating from ZJMF Finance
> If you **are currently using ZJMF/Finance**, first read [Migrating from ZJMF Finance](../migrate/zjmf-finance.md), complete the data migration and upstream integration, and only then continue with the site configuration in this guide.

## 1. Prerequisites

### 1.1 Installing BaoTa Panel

If BaoTa Panel is not installed yet, refer to the [official BaoTa documentation](https://bt.cn).

After logging in, go to **App Store** and install the following runtime components:

| Software                | Version requirement | Notes                                                                                         |
| ----------------------- | ------------------- | --------------------------------------------------------------------------------------------- |
| Nginx                   | 1.20+               | Web server                                                                                    |
| PHP                     | 8.3+                | The installation wizard hard-requires PHP >= 8.3.                                             |
| MySQL                   | 8.0 (minimum 5.7.8) | 5.7 requires `explicit_defaults_for_timestamp=ON` in my.cnf (see [deployment.md](generic.md)) |
| Redis                   | 7.0+                | Cache                                                                                         |
| Node.js Version Manager | -                   | Manage the Node.js version                                                                    |

### 1.2 Key PHP Settings

**Install PHP extensions** (PHP → Install Extensions):

- `fileinfo`
- `redis`
- `opcache`
- `pdo_mysql`

**Unblock disabled functions** (PHP → Disabled Functions → remove the following):

- `putenv`
- `proc_open`
- `symlink`

Restart PHP and verify with:

```bash
php artisan app:doctor
```

The PHP version, required extensions and disabled-function list live in `backend/app/Support/EnvironmentRequirements.php`. This document does not duplicate that list.

### 1.3 Node.js Configuration

Install **Node.js 20.19+** in the Node.js version manager (the minimum version in the project's package.json).

### 1.4 DNS, Network and Accounts

- Add DNS records for the four domains `api`, `www`, `console` and `admin`.
- Open ports `80`/`443` in the firewall; internal services should listen on the private network only.
- Request and bind certificates. All addresses must use HTTP or all must use HTTPS; HTTPS is recommended in production.
- Note the runtime user of the BaoTa sites, and grant write access only to `backend/storage` and `backend/bootstrap/cache` for that user.

## 2. Creating BaoTa Sites

### 2.1 Create the Backend API Site

BaoTa → Websites → Add Site:

| Setting        | Value                         |
| -------------- | ----------------------------- |
| Domain         | `api.你的域名.com`            |
| Root directory | `你的项目路径/backend/public` |
| PHP version    | PHP 8.3 (8.3.36+ recommended) |
| Database       | Create new (imported later)   |

### 2.2 Create the Frontend Sites

Create the frontend sites. **Set the website directory to the frontend application directory**:

| Site             | Domain                 | Website directory                   | Run directory |
| ---------------- | ---------------------- | ----------------------------------- | ------------- |
| Official website | `www.你的域名.com`     | `项目路径/frontend-user-v3-www`     | `/dist`       |
| User console     | `console.你的域名.com` | `项目路径/frontend-user-v4-console` | `/dist`       |
| Admin panel      | `admin.你的域名.com`   | `项目路径/frontend-admin-v3`        | `/dist`       |

> [!CAUTION] Warning
> **The site root must never point at `dist/`.** BaoTa's "cross-site attack protection" writes a `.user.ini` into the root directory, which breaks builds.
>
> The correct setup: set "website directory" to the application directory (for example `项目路径/frontend-admin-v3`), and "run directory" to `/dist`.

## 3. BaoTa Site and Rewrite Rule Configuration

After completing the following settings in BaoTa Panel, edit each site's "Settings → Rewrite Rules":

| Site             | Website directory          | Run directory | BaoTa Panel setting          |
| ---------------- | -------------------------- | ------------- | ---------------------------- |
| Official website | `frontend-user-v3-www`     | `/dist`       | Static site; request SSL.    |
| User console     | `frontend-user-v4-console` | `/dist`       | Static site; request SSL.    |
| Admin panel      | `frontend-admin-v3`        | `/dist`       | Static site; request SSL.    |
| API              | `backend/public`           | Leave empty   | Select PHP 8.3; request SSL. |

> [!CAUTION] Warning
> Do not replace or paste a complete `server {}` into the "Config File", or you will overwrite the settings BaoTa generated.

Certificates are configured on BaoTa's "SSL" page. In a plain HTTP environment do not enable Force HTTPS, and set `SESSION_SECURE_COOKIE=false`.

All four public addresses must use the same protocol.

### 3.1 Site Rewrite Rules

The rewrite rules required by this project are below:

::: code-group

```nginx [API]
# VNC WebSocket is forwarded only by the API site to the internal Relay.
# If VNC remote control is not enabled, this `location` block can be removed.

location ^~ /ws/vnc {
    proxy_http_version 1.1;
    proxy_set_header Host              $host;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Upgrade           $http_upgrade;
    proxy_set_header Connection        "upgrade";
    proxy_buffering off;
    proxy_read_timeout 3600s;
    proxy_send_timeout 3600s;
    proxy_pass http://127.0.0.1:8100;
}

location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

```nginx [Console/Homepage/Admin]
location / {
    try_files $uri $uri/ /index.html;
}
```

```nginx [Homepage SEO additions]
# SEO dynamic rendering: public paths are forwarded to the API site (Laravel reads
# the database and renders title/meta/body). Replace api.你的域名.com with the real API domain.
location = / {
    proxy_pass http://127.0.0.1/seo/www;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

location ~ ^/(robots\.txt|sitemap\.xml)$ {
    proxy_pass http://127.0.0.1;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

# Landing pages / About / Terms / Privacy / Open source / Product list (single-segment paths, with optional trailing slash)
location ~ ^/(cloud-server|hong-kong-server|us-server|high-defense-server|cloud-pc|about|terms|privacy|open-source|products)/?$ {
    proxy_pass http://127.0.0.1/seo/www$request_uri;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

# Notice/help lists and details (/notices, /notices/123, /help, /help/123, with optional trailing slash)
location ~ ^/(notices|help)(/[0-9]+)?/?$ {
    proxy_pass http://127.0.0.1/seo/www$request_uri;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

# Product details (/products/123; multi-segment purchase pages keep the SPA fallback)
location ~ ^/products/[0-9]+/?$ {
    proxy_pass http://127.0.0.1/seo/www$request_uri;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

# Forward remaining single-segment paths to the backend: registered paths return full
# indexable HTML, unregistered paths return a branded 404 with HTTP 404 (not a 200 SPA shell).
# Prerequisite: register the official site's own single-segment routes in SeoRenderService::resolvePage()
# first, otherwise login / register / cart paths will be turned into a 404 shell.
location ~ ^/[^./]+/?$ {
    proxy_pass http://127.0.0.1/seo/www$request_uri;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

location / {
    try_files $uri $uri/ /index.html;
}
```

:::

> [!TIP] Note
> API request paths connect directly to PHP-FPM, and Laravel relies on `REMOTE_ADDR`, so `X-Forwarded-*` does not affect them.
>
> If you switch to a host-level reverse proxy, follow the [trusted proxy and source IP contract](scheduling.md#_3-4-受信代理与来源-ip-契约): reset `X-Forwarded-For` to `$remote_addr`.

> [!WARNING] Note
> The internal forwarding address is `127.0.0.1:80` (HTTP). BaoTa's "Force HTTPS" on the API site may intercept internal forwarding on port 80.
>
> Allow the local machine in the API site's Nginx configuration (for example add `if ($remote_addr != 127.0.0.1) { return 301 ...; }` to `location = /` and similar blocks).
>
> Or change the `proxy_pass` above to `https://api.你的域名.com/...`.
>
> For trusted loopback/private-network proxies (`trustProxies` in `bootstrap/app.php`), `X-Forwarded-Proto` works normally.

> [!CAUTION] Forbidden
> **Never** add proxies for `/api`, `/uploads`, `/media` or `/ws/vnc` on the frontend sites. The browser reaches the API domain directly; `/vnc/vnc.html` is a static build artifact of the console and is served by this rule.

### 3.2 Settings Outside Rewrite Rules

- Upload size: adjust both `upload_max_filesize` and `post_max_size` in BaoTa's PHP settings; adjust the site-level Nginx upload limit through the panel only if you hit HTTP 413.

## 4. Backend Deployment

### 4.1 Upload the Code

Recommended options:

- **Git clone**: BaoTa → App Store → Git plugin, or `git clone` on the command line
- **BaoTa file upload**: upload an archive and extract it

### 4.2 Configure .env

```bash
cd /www/wwwroot/你的项目/backend
cp .env.example .env
```

Edit `.env` and set the required values:

::: code-group

```ini [App settings]
APP_NAME="图拉云"
APP_ENV=production
APP_DEBUG=false
APP_KEY=                            # Generated by the first-run script when empty
INSTALL_ADMIN_PASSWORD=请设置至少12位强密码
```

```ini [URL settings]
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
CLIENT_SESSION_COOKIE_DOMAIN=.你的域名.com
SESSION_SECURE_COOKIE=true
```

```ini [Database settings]
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=你的数据库名
DB_USERNAME=你的数据库用户
DB_PASSWORD=你的数据库密码
```

```ini [Redis settings]
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
```

:::

> [!WARNING] Note
> `INSTALL_ADMIN_PASSWORD` is a temporary setting for initializing the administrator; in production it must not be empty or the default, and must be at least 12 characters.
>
> Store it through a controlled channel; do not commit `.env` or write the actual password into scheduled tasks, Git or this document.

Optional official-website SEO settings (defaults are in `config/idc.php → idc.seo`):

```ini
# Public address of the official website for canonical / sitemap / JSON-LD; defaults to APP_URL
SEO_SITE_URL=https://www.你的域名.com
# Official index.html template: source deployments read the local frontend artifact directly (no network dependency)
SEO_FRONTEND_SHELL_URL=file:///www/wwwroot/你的项目/frontend-user-v3-www/dist/index.html
# Shell template / rendered result cache TTL in seconds (defaults 600 / 300)
SEO_SHELL_CACHE_TTL=600
SEO_CACHE_TTL=300
```

> [!WARNING] Warning
> `file://` reads the file directly, but the path must match the official site's root directory; HTTP (for example `http://127.0.0.1/index.html`) also works if you confirm it returns the **original index.html**.
>
> After the frontend is rebuilt, the new artifact takes effect within `SEO_SHELL_CACHE_TTL` seconds at the latest.

### 4.3 Install Backend Dependencies

```bash
cd /www/wwwroot/你的项目/backend
# Install dependencies
composer install --no-dev --optimize-autoloader
```

### 4.4 Initialize the Database

For an **empty database with no business data**, the script generates `APP_KEY` if missing, imports the schema baseline, runs incremental migrations, and initializes the default settings and administrator:

```bash
cd /www/wwwroot/你的项目/backend
python3 scripts/install_db.py
```

> [!CAUTION] Note
> **Do not** additionally run `php artisan key:generate` or the first `php artisan migrate --force`; the script above already performs those steps. The database account used by the script needs permission to create the target database, import the schema and run migrations.

---

For an **existing production database**, back it up first, then run:

```bash
cd /www/wwwroot/你的项目/backend
php artisan migrate --force # Incremental migrations only
php artisan optimize:clear # Clear caches and generate production caches
php artisan config:cache && php artisan route:cache
```

### 4.5 Set File Permissions

```bash
cd /www/wwwroot/你的项目/backend

sudo chown -R www:www storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
sudo chmod -R 775 public/uploads public/media
```

### 4.6 Restart PHP

BaoTa Panel → App Store → PHP → Restart, so the production caches take effect.

## 5. Build the Frontends

After confirming the Node.js version meets the requirement, install the workspace dependencies once and build everything from the repository root:

```bash
cd /www/wwwroot/你的项目
pnpm run build:frontends --dry-run
CI=true pnpm install --frozen-lockfile --shamefully-hoist --config.verify-deps-before-run=false
pnpm run build:frontends
```

> [!TIP] Note
> If static assets are served from a separate CDN domain, set `VITE_ADMIN_ASSET_BASE_URL` / `VITE_CONSOLE_ASSET_BASE_URL` / `VITE_WWW_ASSET_BASE_URL` in each project's `.env`. By default assets are published under the root path `/`.

## 6. Scheduled Task Configuration

BaoTa Panel → Scheduled Tasks → Add:

- **Task type**: Shell script
- **Task name**: `Laravel 调度`
- **Schedule**: every minute
- **Script**:

```bash
cd /www/wwwroot/你的项目/backend
php artisan schedule:run >> /dev/null 2>&1
```

Also keep the VNC Relay running under BaoTa's process daemon:

```bash
cd /www/wwwroot/你的项目/backend
php artisan vnc:relay
```

Confirm `127.0.0.1:8100` is listening before deploying new code; the Relay restarts automatically under the daemon, and `vnc:ensure-relay` is only for manual health checks.

The `php` used in the scheduled task must be the same as the API site's. If BaoTa's default CLI version differs, replace `php` in the command with the actual path.

## 7. Importing a Legacy Database (Data Migration Only)

The following steps are only for importing legacy data with a dedicated migration plan. Verify the target database and create an independent backup before running:

```bash
cd /www/wwwroot/你的项目/backend
python3 scripts/migrate_legacy_dump.py --dump "你的dump文件.sql" --dry-run
# Run after confirming everything is correct
python3 scripts/migrate_legacy_dump.py --dump "你的dump文件.sql"
```

## Related Documents

- [Deployment Guide](generic.md): general deployment steps.
- [Nginx Rewrite Rules for the Four Sites](../maintain/nginx-rules.md): site rewrite rules.
- [Deployment and Scheduling Guide](scheduling.md): scheduler and queue configuration.
