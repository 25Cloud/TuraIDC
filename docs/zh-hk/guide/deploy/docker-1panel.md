---
source: guide/deploy/docker-1panel.md
sourceHash: 617ca66f491491a89f6c83940d1b64e4a5aebe140ce34bedc82ef37500a2d282
generated: zh-hk
---

<!-- 本檔案由 docs-i18n.mjs trad zh-hk 從 docs/guide/deploy/docker-1panel.md 產生，請勿手動編輯。 -->
# Docker / 1Panel 部署指南

面向使用容器化方式部署 TuraIDC。使用 Docker Compose 拉起服務，配合 GitHub Actions 推送鏡像；也可使用 1Panel 的編排與反代能力託管同一套 Compose 文件。

> [!WARNING] 🧭 從智簡魔方財務系統遷移
> 若您 **正在使用智簡魔方/財務** ，請先閲讀 [**從智簡魔方財務遷移**](../migrate/zjmf-finance.md)，完成數據遷移與上游對接後再接入本指南的站點配置。

## 1. 容器拓撲

```
deploy/docker/docker-compose.yml  (project: turaidc)
├── mysql (mysql:8.0, 卷 mysql-data)      [可选：DB_HOST 留空时才拉取并启动]
├── redis (redis:7-alpine, 卷 redis-data) [可选：REDIS_HOST 留空时才拉取并启动]
├── app   (后端镜像, :80)
│     ├── php-fpm   (PHP 8.3, 含 pdo_mysql/redis/pcntl/opcache/gd/zip/intl/bcmath；镜像用 php:8.3-fpm 浮动标签，)
│     ├── nginx     (API + /ws/vnc WebSocket -> 127.0.0.1:8100)
│     ├── cron      (每分钟 php artisan schedule:run，驱动心跳与队列消费)
│     └── vnc:relay (VNC WebSocket 中继, 127.0.0.1:8100)
│     卷: app-storage / app-uploads / app-media
├── frontends (nginx:alpine, 端口: 8081=官网 / 8082=控制台 / 8083=管理端)
│     └── 官网公开路径转发到 app 的 /seo/www/*（SEO 动态渲染）
```

鏡像：GitHub Actions 構建並推送 `ghcr.io/<owner>/turaidc-{app,frontends}` → 伺服器 `docker compose pull`。

## 2. 前置條件

- 伺服器：Linux（Ubuntu 20.04+/Debian 11+/CentOS 7+），記憶體建議 4G+，磁盤 20G+
- Docker Engine 24+ 與 Compose v2
- 域名解析到本機（`api`、`www`、`console`、`admin`），生產環境須同一協議（HTTPS）
- GitHub 倉庫（當前 `github.com/25Cloud/TuraIDC`），用於 CI 構建與 GHCR 鏡像託管

## 3. 配置説明

複製模板並編輯：

```bash
cd deploy/docker
cp .env.example .env
vim .env
```

編輯 `.env`，按組填寫以下配置（標「必填」的項務必修改）：

::: code-group

```ini [镜像配置]
# 与 CI 推送目标一致；默认 ghcr.io / 25cloud / latest
REGISTRY=ghcr.io
IMAGE_NAMESPACE=25cloud
IMAGE_TAG=latest
```

```ini [地址配置]
# 四个公开地址：互不相同、同一协议、无路径无账号信息
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
# 跨子域共享登录态时填父域（如 .example.com）；单域留空
CLIENT_SESSION_COOKIE_DOMAIN=
# HTTPS 环境 true，纯 HTTP 环境 false
SESSION_SECURE_COOKIE=true
```

```ini [应用配置]
APP_NAME=图拉云
APP_ENV=production
APP_DEBUG=false
# APP_KEY 不要在此设置：env_file 会注入容器环境变量，Dotenv 不覆盖已有变量，
# 导致 entrypoint 生成的 key 被忽略。容器启动时自动生成并写入 backend/.env。
# 必填：至少 12 位强密码，仅空库首次初始化生效；示例值会被 entrypoint 拒绝
INSTALL_ADMIN_PASSWORD=PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD
# 框架级默认驱动；SMTP 凭据由管理端"邮件插件"配置
MAIL_MAILER=log
```

```ini [数据库配置]
# 留空 = 编排内 mysql 容器；填远程地址则本地 mysql 不拉取不启动，app 直连远程库
DB_HOST=
DB_PORT=3306
# 必填：数据库名与账号，同时用于 mysql 容器与 app 容器（远程模式仍需填写）
DB_DATABASE=turaidc
DB_USERNAME=turaidc
# 必填：必须改为强密码，示例值会被拒绝
DB_PASSWORD=PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD
DB_ROOT_PASSWORD=PLEASE_CHANGE_THIS_TO_A_DIFFERENT_STRONG_PASSWORD
```

```ini [Redis配置]
# 留空 = 编排内 redis 容器；填远程地址则本地 redis 不拉取不启动，app 直连远程
REDIS_HOST=
REDIS_PORT=6379
# 公网切勿放行 6379；远程模式必须与远程实例一致
REDIS_PASSWORD=
REDIS_CLIENT=phpredis
```

```ini [端口配置]
# 宿主机映射端口，frontends 容器内部监听 8081/8082/8083
# 走反代时可改成只绑定 127.0.0.1，例如 API_PORT=127.0.0.1:8080
API_PORT=8080
WWW_PORT=8081
CONSOLE_PORT=8082
ADMIN_PORT=8083
```

```ini [可选配置]
# Sentry DSN，留空关闭
SENTRY_LARAVEL_DSN=
# 默认发件人
MAIL_FROM_ADDRESS=hello@example.com
# 官网 SEO：默认即可工作；多域名部署时建议显式填官网域名
# SEO_SITE_URL=https://www.example.com
# SEO_FRONTEND_SHELL_URL=http://frontends:8081/index.html
# SEO_SHELL_CACHE_TTL=600
# SEO_CACHE_TTL=300
```

:::

> [!WARNING] 注意
> `INSTALL_ADMIN_PASSWORD`、`DB_PASSWORD`、`DB_ROOT_PASSWORD` 須改為強密碼。
>
> 密碼與地址值不要包含雙引號 `"` 和反斜槓 `\`，避免破壞解析。
>
> 遠程數據庫 / Redis 模式：`DB_HOST` 或 `REDIS_HOST` 填寫遠程地址後，對應本地容器不會被創建，`docker compose pull` 也不拉取其鏡像。

## 4. CI 自動打包推送

CI 構建、Secrets 配置與切換國內鏡像倉庫的完整説明見 [CI 自動打包推送](generic-more.md#ci-自動打包推送)。本節只説明容器部署側如何配合：構建機或伺服器 `.env` 中的 `REGISTRY` / `IMAGE_NAMESPACE` / `IMAGE_TAG` 必須與 CI 推送目標一致，否則 `docker compose pull` 拉不到鏡像。

## 5. Docker Compose 部署

### 5.1 上傳代碼

```bash
git clone <你的仓库地址> /opt/turaidc && cd /opt/turaidc
```

### 5.2 配置並啟動

```bash
cd deploy/docker
cp .env.example .env
vim .env            # 填写四个地址、密码等

# 拉取 CI 推送的镜像并启动（推荐）
docker compose pull && docker compose up -d
# 或本地直接构建（无镜像仓库时）
docker compose up -d --build
```

### 5.3 驗證

```bash
docker compose ps                      # 全部 running
curl http://127.0.0.1:8080/api/health  # {"status":"ok"} 类响应
curl http://127.0.0.1:8080/api/ready   # DB/Cache/Storage/Scheduler 就绪检查
```

瀏覽器訪問 `http://服务器IP:8081`（官網）、`:8082`（控制台）、`:8083`（管理端），用 `cerbo` + `INSTALL_ADMIN_PASSWORD` 登錄管理端。

## 6. 1Panel 部署

1Panel（https://1panel.cn）自带 Docker 與 Compose 編排，推薦流程：

### 6.1 上傳代碼

面板 → 文件，將倉庫上傳/解壓到 `/opt/turaidc`，或 SSH 裡 `git clone`。

### 6.2 準備 .env

SSH 執行：

```bash
cd /opt/turaidc/deploy/docker
cp .env.example .env
vim .env
```

### 6.3 創建編排

面板 → 容器 → 編排 → 創建編排：

| 配置項 | 值                                              |
| ------ | ----------------------------------------------- |
| 名稱   | `turaidc`                                       |
| 來源   | 本機路徑                                        |
| 路徑   | `/opt/turaidc/deploy/docker/docker-compose.yml` |

創建後點擊"構建並啟動"。查看"容器"頁確認 `turaidc-app`、`turaidc-frontends` 等容器均運行；檢查 `turaidc-app` 的日誌確認 entrypoint 完成數據庫初始化。

### 6.4 反向代理與 HTTPS

面板 → 網站 → 創建網站 → 反向代理，為四個域名各建一條：

| 域名               | 目標地址                |
| ------------------ | ----------------------- |
| `api.你的域名`     | `http://127.0.0.1:8080` |
| `www.你的域名`     | `http://127.0.0.1:8081` |
| `console.你的域名` | `http://127.0.0.1:8082` |
| `admin.你的域名`   | `http://127.0.0.1:8083` |

### 6.5 安全收口

反代生效後，把 `.env` 中四個端口改為僅本機監聽（避免公網直連 8080 等端口），然後重建容器：

```bash
cd /opt/turaidc/deploy/docker
# 例如 API_PORT=127.0.0.1:8080 其余同理
docker compose up -d
```

面板 → 防火牆只放行 `80`/`443`（與面板端口）。

## 7. 純 Docker 環境的 HTTPS

不使用 1Panel 時，可用宿主機 Nginx/Caddy 或 Cloudflare 反代到四個端口。宿主機 Nginx 示例（每個域名一個 server）：

```nginx
# WebSocket 升级映射放在 http 块（例如 /etc/nginx/conf.d/ 下的公共片段）
map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

# 80 端口统一跳转，避免用户直接访问 http 得到 404
server {
    listen 80;
    server_name api.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    http2 on;                       # nginx < 1.25.1 写作 listen 443 ssl http2;
    server_name api.example.com;
    ssl_certificate     /etc/nginx/certs/api/fullchain.pem;
    ssl_certificate_key /etc/nginx/certs/api/privkey.pem;

    client_max_body_size 100m;

    # 关键：转发头必须放在 server 级。nginx 的 proxy_set_header 不跨 location 继承，
    # 若只写在 location / 内，下面的 /ws/vnc 因为自己声明了 proxy_set_header，
    # 会完全拿不到 Host / X-Forwarded-* —— Host 退化为 $proxy_host（127.0.0.1:8080），
    # 导致 VNC token 的 Origin 校验与 wss 地址推导失败。
    proxy_set_header Host              $host;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;

    location / {
        proxy_pass http://127.0.0.1:8080;
    }

    # VNC WebSocket 需升级头
    # 注意：location 里一旦出现 proxy_set_header，就不再继承 server 级的同类指令，
    # 因此 Host / X-Real-IP / X-Forwarded-For / X-Forwarded-Proto 必须在这里重复声明，
    # 否则 VNC 通道会丢失真实客户端 IP 与 HTTPS 标识（后端据此判定 isSecure()）。
    location /ws/vnc {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Host              $host;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade    $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_buffering off;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }
}
```

前端站點去掉 WebSocket 段即可。要求：地址協議統一（全 HTTPS）、`.env` 中 `SESSION_SECURE_COOKIE=true`。

> **來源 IP**：不要向公網暴露容器端口。詳見 [部署與調度指南](scheduling.md) 的“受信代理與來源 IP 契約”。

壓縮已由容器內部負責。宿主機 Nginx **無需** 再次配置，代理響應帶 `Content-Encoding` 時 Nginx 不會二次壓縮。

若宿主機上還有其他不經這兩個容器的響應需要壓縮（例如宿主機直接提供的靜態文件或第三方上游），可在 http 塊按需加入。

注意 Nginx 默認 `gzip off`，不存在“自動生效的全局壓縮”：

```nginx
gzip            on;
gzip_vary       on;
gzip_min_length 1024;
gzip_proxied    any;               # 必须，否则代理响应不会被压缩
gzip_types      text/plain text/css application/javascript application/json
                application/xml image/svg+xml;
```

## 8. 升級與回滾

### 8.1 升級（拉取 CI 新鏡像）

```bash
cd /opt/turaidc
git pull                      # 更新 compose 与 .env 模板（若有变化）
cd deploy/docker
docker compose pull           # 拉取 CI 推送的最新镜像
docker compose up -d          # 增量迁移由 app 容器启动时自动执行（migrate --force）
docker compose ps
```

### 8.2 回滾

指定舊鏡像 tag 重新拉起：

```bash
cd deploy/docker
sed -i 's/^IMAGE_TAG=.*/IMAGE_TAG=<上一版本或 sha-xxx>/' .env
docker compose pull && docker compose up -d
```

數據庫遷移原則上不可逆；需回滾數據庫時用備份還原，禁止對生產庫執行 `migrate:rollback` 不可逆遷移。

## 9. 備份與恢復

### 9.1 定時備份（宿主機 crontab）

```bash
0 3 * * * cd /opt/turaidc/deploy/docker && ./backup.sh >> /var/log/turaidc-backup.log 2>&1
```

備份文件位於 `deploy/docker/backups/turaidc-<时间戳>.sql.gz`，默認保留 14 天（`./backup.sh 30` 可改）。

### 9.2 手動備份

```bash
cd /opt/turaidc/deploy/docker && ./backup.sh
```

### 9.3 恢復

```bash
gunzip -c backups/turaidc-xxx.sql.gz | docker compose exec -T mysql \
  sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'
```

## 關聯文檔

- [部署指南](generic.md)：通用部署步驟。
- [四端 Nginx 偽靜態配置](../maintain/nginx-rules.md)：站點偽靜態規則。
- [部署與調度指南](scheduling.md)：調度與隊列配置。
