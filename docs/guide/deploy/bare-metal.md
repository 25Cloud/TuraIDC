# 裸机源码部署

面向不使用宝塔面板、不使用 Docker 的服务器：以系统原生服务从源码部署 TuraIDC 的完整流程。

## 1. 前置环境

| 软件                  | 来源             | 说明                                                  |
| --------------------- | ---------------- | ----------------------------------------------------- |
| nginx                 | 发行版仓库       | 1.26+                                                 |
| PHP 8.4-FPM + CLI     | 发行版仓库       | Debian 13 自带 8.4；无需第三方源。                    |
| MySQL 8.4 LTS         | MySQL 官方源     | 官方源已支持 trixie；trixie 无 8.0 官包，安装 8.4 LTS |
| Redis                 | 发行版仓库       | 8.x，仅监听 127.0.0.1，默认无密码即可                 |
| Composer              | 发行版仓库       | 2.8+                                                  |
| python3               | 系统自带         | `install_db.py` 依赖                                  |
| Node.js 20.19+ / pnpm | **仅构建机需要** | 见第 6 节。小内存服务器不建议构建前端                 |

内存：最低建议 2G；

> [!WARNING] 注意
> 若要在服务器上构建前端，须另加 swap
>
> LXC/VE 类容器通常被禁止使用 `swap`，建议改为本机构建并上传 dist。

### 域名解析

**内网 / 无公网部署**：在访问端机器的 hosts 中添加四条记录（如 `192.168.1.170 api.example.com` 等）；更换服务器 IP /域名下线时同理增删。

**有独立公网 IP**：到域名所在 DNS 服务商控制台配置解析并指向服务器公网 IP：

| 记录类型 | 主机记录 | 记录值            |
| -------- | -------- | ----------------- |
| A        | api      | `<服务器公网 IP>` |
| A        | www      | `<服务器公网 IP>` |
| A        | console  | `<服务器公网 IP>` |
| A        | admin    | `<服务器公网 IP>` |

- 生产环境建议 HTTPS：解析生效后申请证书，公开地址改为 `https://` 并设 `SESSION_SECURE_COOKIE=true`。
- 配置完成后等待 TTL 生效，使用 `dig` / `ping` 确认域已指向服务器。

## 2. 安装系统依赖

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

说明：

- 确认存在 PHP 扩展：`php -m | grep -iE "pdo_mysql|redis|gd|zip|intl|bcmath|mbstring|opcache|fileinfo"`。`putenv`/`proc_open`/`symlink` 默认可用。

### 时区对齐

项目为 PHP `Asia/Shanghai`、数据库连接 `+08:00`（`config/app.php`、`config/database.php`），裸机需自行对齐：

```bash
timedatectl set-timezone Asia/Shanghai
echo -e "[mysqld]\ndefault-time-zone=+08:00" > /etc/mysql/mysql.conf.d/99-turaidc-timezone.cnf
systemctl restart mysql
```

## 3. 上传代码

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

## 4. 后端部署

### 4.1 建库授权

Debian 的 MySQL root 登录下直接执行：

```sql
CREATE DATABASE IF NOT EXISTS idc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'idc'@'127.0.0.1' IDENTIFIED BY '<强密码>';
GRANT ALL PRIVILEGES ON idc.* TO 'idc'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 4.2 配置 .env

将 `backend/.env.example` **修改为 `.env`**，并编辑 `.env` 内容：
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
然后修改权限

```bash
chown www-data:www-data .env && chmod 600 .env
```

> [!IMPORTANT] 注意
> `地址分配` 建议填入不同的域名，该内容将用于构建前端
>
> `APP_KEY` 留空，`install_db.py` 检测为空时自动生成并写回。
>
> `INSTALL_ADMIN_PASSWORD` 是首次初始化管理员 `cerbo` 的临时密码，仅首次生效。

### 4.3 安装依赖并初始化

```bash
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
# 关键：先预建 Laravel 运行目录，再初始化（否则 optimize:clear 报 View path not found）
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs storage/app/public bootstrap/cache public/uploads public/media

python3 scripts/install_db.py
```

### 4.4 权限

```bash
cd /opt/turaidc/backend
chown -R www-data:www-data storage bootstrap/cache public/uploads public/media
chmod -R 775 storage bootstrap/cache public/uploads public/media
```

### 4.5 生产缓存

```bash
cd /opt/turaidc/backend
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
```

## 5. 前端构建与产物

在构建机（Node.js 20.19+、pnpm）上执行：

```bash
CI=true \
APP_URL=https://api.example.com \
FRONTEND_URL=https://www.example.com \
CLIENT_CONSOLE_URL=https://console.example.com \
ADMIN_URL=https://admin.example.com \
CLIENT_SESSION_COOKIE_DOMAIN=.example.com \
pnpm run build:frontends
```

- 构建脚本从 **环境变量** 读取公开地址，其次才是 `backend/.env`，因此无需改动构建机上的 `backend/.env`。
- 构建产物在三个前端目录各自的 `dist/`。

构建完成后把三个 `dist` 追加进第 4 节的上传包（`tar -rf`），或单独打包上传，解压后落在 `/opt/turaidc/<前端目录>/dist`。

## 6. Nginx 反代

配置文件放 `/etc/nginx/sites-available/`，软链到 `sites-enabled`，并移除发行版默认站点：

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
> 纯 HTTP 内部转发不存在强制 HTTPS 301 拦截问题；若日后启用 HTTPS，需遵守宝塔指南 3.1 节的说明。

## 7. 调度与守护进程

### 7.1 每分钟调度（cron）

`/etc/cron.d/turaidc`（文件名不能含点号，属主 root，权限 644）：

```txt
* * * * * www-data cd /opt/turaidc/backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

### 7.2 VNC Relay 常驻

转到 [进阶操作 - systemd 常驻](generic-more.md#_2-systemd-常驻-裸机)

## 8. 部署验证

```bash
curl -s -H "Host: api.example.com" http://127.0.0.1/api/health   # {"status":"alive"}
curl -s -H "Host: api.example.com" http://127.0.0.1/api/ready    # status: ready
```

## 9. 升级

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

升级前先备份数据库；回滚见[部署与调度指南](scheduling.md)。

## 关联文档

- [通用部署](generic.md)：通用部署步骤。
- [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)：站点伪静态规则。
