---
source: guide/deploy/bare-metal.md
sourceHash: 002e20bf49038127a818daa876667a35b1ecfc1e37e04df13181bf11a25572d0
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/deploy/bare-metal.md 產生，請勿手動編輯。 -->
# 裸機原始碼部署

面向不使用寶塔面板、不使用 Docker 的伺服器：以系統原生服務從原始碼部署 TuraIDC 的完整流程。

## 1. 前置環境

| 軟體                  | 來源             | 說明                                                  |
| --------------------- | ---------------- | ----------------------------------------------------- |
| nginx                 | 發行版倉庫       | 1.26+                                                 |
| PHP 8.4-FPM + CLI     | 發行版倉庫       | Debian 13 自帶 8.4；無需第三方源。                    |
| MySQL 8.4 LTS         | MySQL 官方源     | 官方源已支援 trixie；trixie 無 8.0 官包，安裝 8.4 LTS |
| Redis                 | 發行版倉庫       | 8.x，僅監聽 127.0.0.1，預設無密碼即可                 |
| Composer              | 發行版倉庫       | 2.8+                                                  |
| python3               | 系統自帶         | `install_db.py` 依賴                                  |
| Node.js 20.19+ / pnpm | **僅構建機需要** | 見第 6 節。小記憶體伺服器不建議構建前端                 |

記憶體：最低建議 2G；

> [!WARNING] 注意
> 若要在伺服器上構建前端，須另加 swap
>
> LXC/VE 類容器通常被禁止使用 `swap`，建議改為本機構建並上傳 dist。

### 域名解析

**內網 / 無公網部署**：在訪問端機器的 hosts 中新增四條記錄（如 `192.168.1.170 api.example.com` 等）；更換伺服器 IP /域名下線時同理增刪。

**有獨立公網 IP**：到域名所在 DNS 服務商控制台配置解析並指向伺服器公網 IP：

| 記錄型別 | 主機記錄 | 記錄值            |
| -------- | -------- | ----------------- |
| A        | api      | `<服务器公网 IP>` |
| A        | www      | `<服务器公网 IP>` |
| A        | console  | `<服务器公网 IP>` |
| A        | admin    | `<服务器公网 IP>` |

- 生產環境建議 HTTPS：解析生效後申請證書，公開地址改為 `https://` 並設 `SESSION_SECURE_COOKIE=true`。
- 配置完成後等待 TTL 生效，使用 `dig` / `ping` 確認域已指向伺服器。

## 2. 安裝系統依賴

```bash
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y wget gnupg ca-certificates curl lsb-release
apt-get install -y nginx redis-server composer \
  php8.4-fpm php8.4-cli php8.4-mysql php8.4-gd php8.4-zip php8.4-intl \
  php8.4-bcmath php8.4-mbstring php8.4-curl php8.4-xml php8.4-redis

# MySQL 官方 APT 源（非交互模式使用默认选择：mysql-8.4-lts）
wget -q https://dev.mysql.com/get/mysql-apt-config_0.8.36-1_all.deb -O /tmp/mysql-apt-config.deb
apt-get install -y /tmp/mysql-apt-config.deb
apt-get update -y
apt-get install -y mysql-server
```

說明：

- 確認存在 PHP 擴充套件：`php -m | grep -iE "pdo_mysql|redis|gd|zip|intl|bcmath|mbstring|opcache|fileinfo"`。`putenv`/`proc_open`/`symlink` 預設可用。

### 時區對齊

專案為 PHP `Asia/Shanghai`、資料庫連線 `+08:00`（`config/app.php`、`config/database.php`），裸機需自行對齊：

```bash
timedatectl set-timezone Asia/Shanghai
echo -e "[mysqld]\ndefault-time-zone=+08:00" > /etc/mysql/mysql.conf.d/99-turaidc-timezone.cnf
systemctl restart mysql
```

## 3. 上傳程式碼

```bash
# 构建机（有 Node/pnpm 环境）打包：
git archive --format=tar -o code.tar HEAD
tar -rf code.tar frontend-admin-v3/dist frontend-user-v3-www/dist frontend-user-v4-console/dist
# 上传。scp 在部分环境下会静默失败，用 ssh 管道传输并 md5 校验更可靠：
cat code.tar | ssh root@<服务器> 'cat > /tmp/turaidc-code.tar && md5sum /tmp/turaidc-code.tar'

# 服务器：解压到统一部署目录
mkdir -p /opt/turaidc
tar -xf /tmp/turaidc-code.tar -C /opt/turaidc
```

## 4. 後端部署

### 4.1 建庫授權

Debian 的 MySQL root 登入下直接執行：

```sql
CREATE DATABASE IF NOT EXISTS idc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'idc'@'127.0.0.1' IDENTIFIED BY '<强密码>';
GRANT ALL PRIVILEGES ON idc.* TO 'idc'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 4.2 配置 .env

將 `backend/.env.example` **修改為 `.env`**，並編輯 `.env` 內容：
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

:::
然後修改許可權

```bash
chown www-data:www-data .env && chmod 600 .env
```

> [!IMPORTANT] 注意
> `地址分配` 建議填入不同的域名，該內容將用於構建前端
>
> `APP_KEY` 留空，`install_db.py` 檢測為空時自動生成並寫回。
>
> `INSTALL_ADMIN_PASSWORD` 是首次初始化管理員 `cerbo` 的臨時密碼，僅首次生效。

### 4.3 安裝依賴並初始化

```bash
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
# 关键：先预建 Laravel 运行目录，再初始化（否则 optimize:clear 报 View path not found）
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs storage/app/public bootstrap/cache public/uploads public/media

python3 scripts/install_db.py
```

### 4.4 許可權

```bash
cd /opt/turaidc/backend
chown -R www-data:www-data storage bootstrap/cache public/uploads public/media
chmod -R 775 storage bootstrap/cache public/uploads public/media
```

### 4.5 生產快取

```bash
cd /opt/turaidc/backend
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
```

## 5. 前端構建與產物

在構建機（Node.js 20.19+、pnpm）上執行：

```bash
CI=true \
APP_URL=https://api.example.com \
FRONTEND_URL=https://www.example.com \
CLIENT_CONSOLE_URL=https://console.example.com \
ADMIN_URL=https://admin.example.com \
CLIENT_SESSION_COOKIE_DOMAIN=.example.com \
pnpm run build:frontends
```

- 構建指令碼從 **環境變數** 讀取公開地址，其次才是 `backend/.env`，因此無需改動構建機上的 `backend/.env`。
- 構建產物在三個前端目錄各自的 `dist/`。

構建完成後把三個 `dist` 追加進第 4 節的上傳包（`tar -rf`），或單獨打包上傳，解壓後落在 `/opt/turaidc/<前端目录>/dist`。

## 6. Nginx 反代

配置檔案放 `/etc/nginx/sites-available/`，軟鏈到 `sites-enabled`，並移除發行版預設站點：

```bash
for h in api www console admin; do
  ln -sf /etc/nginx/sites-available/$h.tura.cloud.conf /etc/nginx/sites-enabled/
done
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx
```

::: code-group

```nginx [API 站点]
server {
    listen 80;
    server_name api.example.com;
    root /opt/turaidc/backend/public;
    index index.php index.html;
    client_max_body_size 100m;

    # VNC WebSocket 仅由 API 站点转发到内部 Relay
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

```nginx [首页]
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

    # 其余单段路径转发后端渲染：已登记路径返回可索引的完整 HTML，
    # 未登记路径返回品牌 404 壳 + HTTP 404，避免爬虫把 SPA 裸壳 200 当可索引页面。
    # 前提：官网自己的单段路由须先在后端 SeoRenderService::resolvePage() 登记。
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

```nginx [控制台/后台管理]
server {
    listen 80;
    server_name console.tura.cloud;   # admin 站点同理，替换 server_name 与 root
    root /opt/turaidc/frontend-user-v4-console/dist;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

:::

> [!WARNING] 注意
> 純 HTTP 內部轉發不存在強制 HTTPS 301 攔截問題；若日後啟用 HTTPS，需遵守寶塔指南 3.1 節的說明。

## 7. 排程與守護程序

### 7.1 每分鐘排程（cron）

`/etc/cron.d/turaidc`（檔名不能含點號，屬主 root，許可權 644）：

```txt
* * * * * www-data cd /opt/turaidc/backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

### 7.2 VNC Relay 常駐

轉到 [進階操作 - systemd 常駐](generic-more.md#_2-systemd-常駐-裸機)

## 8. 部署驗證

```bash
curl -s -H "Host: api.example.com" http://127.0.0.1/api/health   # {"status":"alive"}
curl -s -H "Host: api.example.com" http://127.0.0.1/api/ready    # status: ready
```

## 9. 升級

```bash
# 构建机：新提交重新打包（含重新构建的 dist），上传并解压覆盖 /opt/turaidc
# 服务器：
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader
php artisan migrate --force
chown -R www-data:www-data storage bootstrap/cache
php artisan optimize:clear && php artisan config:cache && php artisan route:cache
systemctl restart php8.4-fpm
systemctl status turaidc-vnc-relay   # relay 由 systemd 自动守护，一般无需处理
```

升級前先備份資料庫；回滾見[部署與排程指南](scheduling.md)。

## 關聯文件

- [通用部署](generic.md)：通用部署步驟。
- [四端 Nginx 偽靜態配置](../maintain/nginx-rules.md)：站點偽靜態規則。
