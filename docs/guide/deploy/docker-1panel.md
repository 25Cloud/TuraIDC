# Docker / 1Panel 部署指南

面向使用容器化方式部署 TuraIDC。使用 Docker Compose 拉起服务，配合 GitHub Actions 推送镜像；也可使用 1Panel 的编排与反代能力托管同一套 Compose 文件。

> [!WARNING] 🧭 从智简魔方财务系统迁移
> 若您 **正在使用智简魔方/财务** ，请先阅读 [**从智简魔方财务迁移**](../migrate/zjmf-finance.md)，完成数据迁移与上游对接后再接入本指南的站点配置。

## 1. 容器拓扑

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

镜像：GitHub Actions 构建并推送 `ghcr.io/<owner>/turaidc-{app,frontends}` → 服务器 `docker compose pull`。

## 2. 前置条件

- 服务器：Linux（Ubuntu 20.04+/Debian 11+/CentOS 7+），内存建议 4G+，磁盘 20G+
- Docker Engine 24+ 与 Compose v2
- 域名解析到本机（`api`、`www`、`console`、`admin`），生产环境须同一协议（HTTPS）
- GitHub 仓库（当前 `github.com/25Cloud/TuraIDC`），用于 CI 构建与 GHCR 镜像托管

## 3. 配置说明

复制模板并编辑：

```bash
cd deploy/docker
cp .env.example .env
vim .env
```

编辑 `.env`，按组填写以下配置（标「必填」的项务必修改）：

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
> `INSTALL_ADMIN_PASSWORD`、`DB_PASSWORD`、`DB_ROOT_PASSWORD` 须改为强密码。
>
> 密码与地址值不要包含双引号 `"` 和反斜杠 `\`，避免破坏解析。
>
> 远程数据库 / Redis 模式：`DB_HOST` 或 `REDIS_HOST` 填写远程地址后，对应本地容器不会被创建，`docker compose pull` 也不拉取其镜像。

## 4. CI 自动打包推送

CI 构建、Secrets 配置与切换国内镜像仓库的完整说明见 [CI 自动打包推送](generic-more.md#ci-自动打包推送)。本节只说明容器部署侧如何配合：构建机或服务器 `.env` 中的 `REGISTRY` / `IMAGE_NAMESPACE` / `IMAGE_TAG` 必须与 CI 推送目标一致，否则 `docker compose pull` 拉不到镜像。

## 5. Docker Compose 部署

### 5.1 上传代码

```bash
git clone <你的仓库地址> /opt/turaidc && cd /opt/turaidc
```

### 5.2 配置并启动

```bash
cd deploy/docker
cp .env.example .env
vim .env            # 填写四个地址、密码等

# 拉取 CI 推送的镜像并启动（推荐）
docker compose pull && docker compose up -d
# 或本地直接构建（无镜像仓库时）
docker compose up -d --build
```

### 5.3 验证

```bash
docker compose ps                      # 全部 running
curl http://127.0.0.1:8080/api/health  # {"status":"ok"} 类响应
curl http://127.0.0.1:8080/api/ready   # DB/Cache/Storage/Scheduler 就绪检查
```

浏览器访问 `http://服务器IP:8081`（官网）、`:8082`（控制台）、`:8083`（管理端），用 `cerbo` + `INSTALL_ADMIN_PASSWORD` 登录管理端。

## 6. 1Panel 部署

1Panel（https://1panel.cn）自带 Docker 与 Compose 编排，推荐流程：

### 6.1 上传代码

面板 → 文件，将仓库上传/解压到 `/opt/turaidc`，或 SSH 里 `git clone`。

### 6.2 准备 .env

SSH 执行：

```bash
cd /opt/turaidc/deploy/docker
cp .env.example .env
vim .env
```

### 6.3 创建编排

面板 → 容器 → 编排 → 创建编排：

| 配置项 | 值                                              |
| ------ | ----------------------------------------------- |
| 名称   | `turaidc`                                       |
| 来源   | 本机路径                                        |
| 路径   | `/opt/turaidc/deploy/docker/docker-compose.yml` |

创建后点击"构建并启动"。查看"容器"页确认 `turaidc-app`、`turaidc-frontends` 等容器均运行；检查 `turaidc-app` 的日志确认 entrypoint 完成数据库初始化。

### 6.4 反向代理与 HTTPS

面板 → 网站 → 创建网站 → 反向代理，为四个域名各建一条：

| 域名               | 目标地址                |
| ------------------ | ----------------------- |
| `api.你的域名`     | `http://127.0.0.1:8080` |
| `www.你的域名`     | `http://127.0.0.1:8081` |
| `console.你的域名` | `http://127.0.0.1:8082` |
| `admin.你的域名`   | `http://127.0.0.1:8083` |

### 6.5 安全收口

反代生效后，把 `.env` 中四个端口改为仅本机监听（避免公网直连 8080 等端口），然后重建容器：

```bash
cd /opt/turaidc/deploy/docker
# 例如 API_PORT=127.0.0.1:8080 其余同理
docker compose up -d
```

面板 → 防火墙只放行 `80`/`443`（与面板端口）。

## 7. 纯 Docker 环境的 HTTPS

不使用 1Panel 时，可用宿主机 Nginx/Caddy 或 Cloudflare 反代到四个端口。宿主机 Nginx 示例（每个域名一个 server）：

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

前端站点去掉 WebSocket 段即可。要求：地址协议统一（全 HTTPS）、`.env` 中 `SESSION_SECURE_COOKIE=true`。

> **来源 IP**：不要向公网暴露容器端口。详见 [部署与调度指南](scheduling.md) 的“受信代理与来源 IP 契约”。

压缩已由容器内部负责。宿主机 Nginx **无需** 再次配置，代理响应带 `Content-Encoding` 时 Nginx 不会二次压缩。

若宿主机上还有其他不经这两个容器的响应需要压缩（例如宿主机直接提供的静态文件或第三方上游），可在 http 块按需加入。

注意 Nginx 默认 `gzip off`，不存在“自动生效的全局压缩”：

```nginx
gzip            on;
gzip_vary       on;
gzip_min_length 1024;
gzip_proxied    any;               # 必须，否则代理响应不会被压缩
gzip_types      text/plain text/css application/javascript application/json
                application/xml image/svg+xml;
```

## 8. 升级与回滚

### 8.1 升级（拉取 CI 新镜像）

```bash
cd /opt/turaidc
git pull                      # 更新 compose 与 .env 模板（若有变化）
cd deploy/docker
docker compose pull           # 拉取 CI 推送的最新镜像
docker compose up -d          # 增量迁移由 app 容器启动时自动执行（migrate --force）
docker compose ps
```

### 8.2 回滚

指定旧镜像 tag 重新拉起：

```bash
cd deploy/docker
sed -i 's/^IMAGE_TAG=.*/IMAGE_TAG=<上一版本或 sha-xxx>/' .env
docker compose pull && docker compose up -d
```

数据库迁移原则上不可逆；需回滚数据库时用备份还原，禁止对生产库执行 `migrate:rollback` 不可逆迁移。

## 9. 备份与恢复

### 9.1 定时备份（宿主机 crontab）

```bash
0 3 * * * cd /opt/turaidc/deploy/docker && ./backup.sh >> /var/log/turaidc-backup.log 2>&1
```

备份文件位于 `deploy/docker/backups/turaidc-<时间戳>.sql.gz`，默认保留 14 天（`./backup.sh 30` 可改）。

### 9.2 手动备份

```bash
cd /opt/turaidc/deploy/docker && ./backup.sh
```

### 9.3 恢复

```bash
gunzip -c backups/turaidc-xxx.sql.gz | docker compose exec -T mysql \
  sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'
```

## 关联文档

- [部署指南](generic.md)：通用部署步骤。
- [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)：站点伪静态规则。
- [部署与调度指南](scheduling.md)：调度与队列配置。
