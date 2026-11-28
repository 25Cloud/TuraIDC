---
source: guide/deploy/bare-metal.md
sourceHash: 002e20bf49038127a818daa876667a35b1ecfc1e37e04df13181bf11a25572d0
translatedAt: 2026-11-28
---

# Bare-Metal Source Deployment

For servers that use neither BaoTa Panel nor Docker: a complete walkthrough of deploying TuraIDC from source with native system services.

## 1. Prerequisites

| Software              | Source                    | Notes                                                                             |
| --------------------- | ------------------------- | --------------------------------------------------------------------------------- |
| nginx                 | Distribution repository   | 1.26+                                                                             |
| PHP 8.4-FPM + CLI     | Distribution repository   | Debian 13 ships 8.4; no third-party repository needed.                            |
| MySQL 8.4 LTS         | MySQL official repository | The official repo supports trixie; trixie has no 8.0 package, so install 8.4 LTS  |
| Redis                 | Distribution repository   | 8.x, listening on 127.0.0.1 only; no password needed by default                   |
| Composer              | Distribution repository   | 2.8+                                                                              |
| python3               | Built into the system     | Required by `install_db.py`                                                       |
| Node.js 20.19+ / pnpm | **Build machine only**    | See section 6. Building the frontends on a small-memory server is not recommended |

Memory: 2G minimum recommended.

> [!WARNING] Note
> If you build the frontends on the server, add swap space.
>
> LXC/VE containers usually forbid `swap`; build locally and upload the `dist` instead.

### DNS Resolution

**Private network / no public IP**: add four records to the hosts file on each client machine (for example `192.168.1.170 api.example.com`); add/remove records the same way when the server IP changes or a domain is retired.

**With a dedicated public IP**: configure resolution at your DNS provider to point at the server's public IP:

| Record type | Host    | Value                |
| ----------- | ------- | -------------------- |
| A           | api     | `<server public IP>` |
| A           | www     | `<server public IP>` |
| A           | console | `<server public IP>` |
| A           | admin   | `<server public IP>` |

- HTTPS is recommended in production: once DNS resolves, request certificates, change the public addresses to `https://` and set `SESSION_SECURE_COOKIE=true`.
- Wait for the TTL, then use `dig` / `ping` to confirm the domains point at the server.

## 2. Install System Dependencies

```bash
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y wget gnupg ca-certificates curl lsb-release
apt-get install -y nginx redis-server composer \
  php8.4-fpm php8.4-cli php8.4-mysql php8.4-gd php8.4-zip php8.4-intl \
  php8.4-bcmath php8.4-mbstring php8.4-curl php8.4-xml php8.4-redis

# MySQL official APT repository (non-interactive mode uses the default: mysql-8.4-lts)
wget -q https://dev.mysql.com/get/mysql-apt-config_0.8.36-1_all.deb -O /tmp/mysql-apt-config.deb
apt-get install -y /tmp/mysql-apt-config.deb
apt-get update -y
apt-get install -y mysql-server
```

Notes:

- Confirm the PHP extensions exist: `php -m | grep -iE "pdo_mysql|redis|gd|zip|intl|bcmath|mbstring|opcache|fileinfo"`. `putenv`/`proc_open`/`symlink` are available by default.

### Time Zone Alignment

The project uses PHP `Asia/Shanghai` and database connection `+08:00` (`config/app.php`, `config/database.php`); on bare metal you must align them yourself:

```bash
timedatectl set-timezone Asia/Shanghai
echo -e "[mysqld]\ndefault-time-zone=+08:00" > /etc/mysql/mysql.conf.d/99-turaidc-timezone.cnf
systemctl restart mysql
```

## 3. Upload the Code

```bash
# On the build machine (with Node/pnpm): create the archive
git archive --format=tar -o code.tar HEAD
tar -rf code.tar frontend-admin-v3/dist frontend-user-v3-www/dist frontend-user-v4-console/dist
# Upload. scp can silently fail in some environments; an ssh pipe with an md5 check is more reliable:
cat code.tar | ssh root@<服务器> 'cat > /tmp/turaidc-code.tar && md5sum /tmp/turaidc-code.tar'

# On the server: extract into the unified deployment directory
mkdir -p /opt/turaidc
tar -xf /tmp/turaidc-code.tar -C /opt/turaidc
```

## 4. Backend Deployment

### 4.1 Create the Database and Grant Privileges

Run directly under Debian's MySQL root login:

```sql
CREATE DATABASE IF NOT EXISTS idc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'idc'@'127.0.0.1' IDENTIFIED BY '<强密码>';
GRANT ALL PRIVILEGES ON idc.* TO 'idc'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 4.2 Configure .env

**Rename** `backend/.env.example` to `.env`, then edit its contents:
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

:::
Then fix the permissions:

```bash
chown www-data:www-data .env && chmod 600 .env
```

> [!IMPORTANT] Note
> Use a distinct domain for each URL; these values are used when building the frontends.
>
> Leave `APP_KEY` empty; `install_db.py` generates and writes it back when it detects an empty value.
>
> `INSTALL_ADMIN_PASSWORD` is a temporary password for the initial administrator `cerbo` and only applies on first initialization.

### 4.3 Install Dependencies and Initialize

```bash
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
# Important: create the Laravel runtime directories before initialization (otherwise optimize:clear reports View path not found)
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs storage/app/public bootstrap/cache public/uploads public/media

python3 scripts/install_db.py
```

### 4.4 Permissions

```bash
cd /opt/turaidc/backend
chown -R www-data:www-data storage bootstrap/cache public/uploads public/media
chmod -R 775 storage bootstrap/cache public/uploads public/media
```

### 4.5 Production Caches

```bash
cd /opt/turaidc/backend
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
```

## 5. Frontend Build and Artifacts

Run on the build machine (Node.js 20.19+, pnpm):

```bash
CI=true \
APP_URL=https://api.example.com \
FRONTEND_URL=https://www.example.com \
CLIENT_CONSOLE_URL=https://console.example.com \
ADMIN_URL=https://admin.example.com \
CLIENT_SESSION_COOKIE_DOMAIN=.example.com \
pnpm run build:frontends
```

- The build script reads public addresses from **environment variables** first, then `backend/.env`, so there is no need to change `backend/.env` on the build machine.
- Build artifacts land in each frontend directory's own `dist/`.

After the build, append the three `dist` directories to the upload archive from section 4 (`tar -rf`), or package them separately; after extraction they land in `/opt/turaidc/<frontend directory>/dist`.

## 6. Nginx Reverse Proxy

Put the configuration files in `/etc/nginx/sites-available/`, symlink them into `sites-enabled`, and remove the distribution's default site:

```bash
for h in api www console admin; do
  ln -sf /etc/nginx/sites-available/$h.tura.cloud.conf /etc/nginx/sites-enabled/
done
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx
```

::: code-group

```nginx [API site]
server {
    listen 80;
    server_name api.example.com;
    root /opt/turaidc/backend/public;
    index index.php index.html;
    client_max_body_size 100m;

    # VNC WebSocket is forwarded only by the API site to the internal Relay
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

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
```

```nginx [Homepage]
server {
    listen 80;
    server_name www.tura.cloud;
    root /opt/turaidc/frontend-user-v3-www/dist;
    index index.html;

    location = / {
        proxy_pass http://127.0.0.1/seo/www;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    location ~ ^/(robots\.txt|sitemap\.xml)$ {
        proxy_pass http://127.0.0.1;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    location ~ ^/(cloud-server|hong-kong-server|us-server|high-defense-server|cloud-pc|about|terms|privacy|products)$ {
        proxy_pass http://127.0.0.1/seo/www$request_uri;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    location ~ ^/(notices|help)(/[0-9]+)?$ {
        proxy_pass http://127.0.0.1/seo/www$request_uri;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    location ~ ^/products/[0-9]+$ {
        proxy_pass http://127.0.0.1/seo/www$request_uri;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    # Forward remaining single-segment paths to the backend: registered paths return full
    # indexable HTML, unregistered paths return a branded 404 shell with HTTP 404 (not a 200 SPA shell).
    # Prerequisite: register the official site's own single-segment routes in SeoRenderService::resolvePage().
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
}
```

```nginx [Console/Admin]
server {
    listen 80;
    server_name console.tura.cloud;   # Same for the admin site; replace server_name and root
    root /opt/turaidc/frontend-user-v4-console/dist;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

:::

> [!WARNING] Note
> Plain HTTP internal forwarding has no forced-HTTPS 301 interception; if HTTPS is enabled later, follow section 3.1 of the BaoTa guide.

## 7. Scheduling and Daemons

### 7.1 Per-Minute Scheduling (cron)

`/etc/cron.d/turaidc` (the filename must not contain a dot, owned by root, mode 644):

```txt
* * * * * www-data cd /opt/turaidc/backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

### 7.2 Resident VNC Relay

See [Advanced Operations - systemd](generic-more.md#_2-systemd-常驻-裸机).

## 8. Deployment Verification

```bash
curl -s -H "Host: api.example.com" http://127.0.0.1/api/health   # {"status":"alive"}
curl -s -H "Host: api.example.com" http://127.0.0.1/api/ready    # status: ready
```

## 9. Upgrading

```bash
# On the build machine: repackage the new commit (with rebuilt dist), upload and extract over /opt/turaidc
# On the server:
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader
php artisan migrate --force
chown -R www-data:www-data storage bootstrap/cache
php artisan optimize:clear && php artisan config:cache && php artisan route:cache
systemctl restart php8.4-fpm
systemctl status turaidc-vnc-relay   # relay is supervised by systemd; usually no action needed
```

Back up the database before upgrading; rollback guidance is in the [Deployment and Scheduling Guide](scheduling.md).

## Related Documentation

- [Deployment Guide](generic.md): general deployment steps.
- [Nginx Rewrite Rules for the Four Sites](../maintain/nginx-rules.md): site rewrite rules.
