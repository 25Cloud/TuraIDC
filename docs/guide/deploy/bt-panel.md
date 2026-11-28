# 宝塔部署

面向全新服务器的完整部署流程。已有生产环境运维请直接看 [部署与调度指南.md](scheduling.md)。

> [!WARNING] 🧭 从智简魔方财务系统迁移
> 若您 **正在使用智简魔方/财务** ，请先阅读 [**从智简魔方财务迁移**](../migrate/zjmf-finance.md)，完成数据迁移与上游对接后再接入本指南的站点配置。

## 1. 前置环境

### 1.1 宝塔面板安装

若未安装宝塔面板，请参考[宝塔 官方文档](https://bt.cn)。

登录宝塔面板后，进入 **软件商店** 安装以下运行环境：

| 软件               | 版本要求          | 说明                                                                                        |
| ------------------ | ----------------- | ------------------------------------------------------------------------------------------- |
| Nginx              | 1.20+             | Web 服务器                                                                                  |
| PHP                | 8.3+              | 安装向导环境检测硬性要求 PHP >= 8.3。                                                       |
| MySQL              | 8.0（最低 5.7.8） | 5.7 需在 my.cnf 设 `explicit_defaults_for_timestamp=ON`（详见 [deployment.md](generic.md)） |
| Redis              | 7.0+              | 缓存                                                                                        |
| Node.js 版本管理器 | -                 | 管理 Node.js 版本                                                                           |

### 1.2 PHP 关键配置

**安装 PHP 扩展**（PHP → 安装扩展）：

- `fileinfo`
- `redis`
- `opcache`
- `pdo_mysql`

**取消禁用函数**（PHP → 禁用函数 → 删除以下函数）：

- `putenv`
- `proc_open`
- `symlink`

重启 PHP 并执行如下命令复核：

```bash
php artisan app:doctor
```

PHP 版本、扩展与禁用函数清单位于 `backend/app/Support/EnvironmentRequirements.php`。
本文档不重复维护该清单。

### 1.3 Node.js 配置

在 Node.js 版本管理器中安装 **Node.js 20.19+**（项目 package.json 的最低版本）。

### 1.4 DNS、网络与账户

- 为 `api`、`www`、`console`、`admin` 四个域名添加 DNS 记录。
- 防火墙开放 `80`/`443`；内部服务应仅监听内网。
- 申请并绑定证书。地址须统一 HTTP 或 HTTPS；生产环境建议使用 HTTPS。
- 记录宝塔站点运行用户，仅授予其 `backend/storage` 与 `backend/bootstrap/cache` 的写权限。

## 2. 创建宝塔站点

### 2.1 创建后端 API 站点

宝塔 → 网站 → 添加站点：

| 配置项   | 值                            |
| -------- | ----------------------------- |
| 域名     | `api.你的域名.com`            |
| 根目录   | `你的项目路径/backend/public` |
| PHP 版本 | PHP 8.3（建议 ≥ 8.3.36）      |
| 数据库   | 新建（后续导入）              |

### 2.2 创建前端站点

创建前端站点。**网站目录填前端应用目录**：

| 站点          | 域名                   | 网站目录                            | 运行目录 |
| ------------- | ---------------------- | ----------------------------------- | -------- |
| 官网/用户入口 | `www.你的域名.com`     | `项目路径/frontend-user-v3-www`     | `/dist`  |
| 用户控制台    | `console.你的域名.com` | `项目路径/frontend-user-v4-console` | `/dist`  |
| 管理端        | `admin.你的域名.com`   | `项目路径/frontend-admin-v3`        | `/dist`  |

> [!CAUTION] 警告
> **站点根目录禁止指向 `dist/`。** 「防跨站攻击」会在根目录生成 `.user.ini` 影响构建
>
> 正确做法：「网站目录」填应用目录（如 `项目路径/frontend-admin-v3`），「运行目录」填 `/dist`。

## 3. 宝塔站点与伪静态配置

在宝塔面板完成下列设置后，编辑每个站点的“设置 → 伪静态”：

| 站点       | 网站目录                   | 运行目录 | 宝塔面板设置             |
| ---------- | -------------------------- | -------- | ------------------------ |
| 官网       | `frontend-user-v3-www`     | `/dist`  | 静态站点，申请 SSL。     |
| 用户控制台 | `frontend-user-v4-console` | `/dist`  | 静态站点，申请 SSL。     |
| 管理端     | `frontend-admin-v3`        | `/dist`  | 静态站点，申请 SSL。     |
| API        | `backend/public`           | 留空     | 选择 PHP 8.3，申请 SSL。 |

> [!CAUTION] 警告
> 不要在“配置文件”中替换或粘贴完整的 `server {}`，以免覆盖宝塔生成的设置。

证书通过宝塔“SSL”页面配置；纯 HTTP 环境不启用强制 HTTPS，并将 `SESSION_SECURE_COOKIE=false`。

四个公开地址必须使用相同协议。

### 3.1 站点伪静态

该项目所需的伪静态配置如下：

::: code-group

```nginx [后端API]
# VNC WebSocket 仅由 API 站点转发到内部 Relay。
# 项目未启用 VNC 远程控制时，可以删除该 `location` 块。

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

```nginx [控制台/首页/后台]
location / {
    try_files $uri $uri/ /index.html;
}
```

```nginx [首页 SEO 附加]
# SEO 动态渲染：公开路径转发到 API 站点（Laravel 读库渲染 title/meta/正文，
# 站名与 Logo 实时取自数据库）。将 api.你的域名.com 换成实际 API 域名。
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

# 落地页 / 关于 / 条款 / 隐私 / 开源许可 / 产品列表（单段路径，含尾斜杠变体）
location ~ ^/(cloud-server|hong-kong-server|us-server|high-defense-server|cloud-pc|about|terms|privacy|open-source|products)/?$ {
    proxy_pass http://127.0.0.1/seo/www$request_uri;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

# 公告/帮助列表与详情（/notices、/notices/123、/help、/help/123，含尾斜杠）
location ~ ^/(notices|help)(/[0-9]+)?/?$ {
    proxy_pass http://127.0.0.1/seo/www$request_uri;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

# 产品详情（/products/123；多段购买页路径保持 SPA 静态回退）
location ~ ^/products/[0-9]+/?$ {
    proxy_pass http://127.0.0.1/seo/www$request_uri;
    proxy_set_header Host              api.你的域名.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}

# 其余单段路径转发后端渲染：已登记路径返回可索引的完整 HTML，
# 未登记路径返回品牌 404 壳 + HTTP 404，避免爬虫把 SPA 裸壳 200 当可索引页面。
# 前提：官网自己的单段路由须先在后端 SeoRenderService::resolvePage() 登记，
# 否则登录 / 注册 / 购物车这类路径会被转成 404 壳。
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

> [!TIP] 提示
> API 请求路径是 PHP-FPM 直连，Laravel 以 `REMOTE_ADDR` 为准，不受 `X-Forwarded-*` 影响。
>
> 若改为宿主机反向代理，须遵守 [受信代理与来源 IP 契约](scheduling.md#_3-4-受信代理与来源-ip-契约) ：将 `X-Forwarded-For` 重置为 `$remote_addr`。

> [!WARNING] 注意
> 内部转发地址为 `127.0.0.1:80`（HTTP）。API 站点“强制 HTTPS”可能会拦截80端口内部转发。
>
> 需在 API 站点 Nginx 配置中对本机放行（`location = /` 等加 `if ($remote_addr != 127.0.0.1) { return 301 ...; }` 判断）
>
> 或将上述 `proxy_pass` 改为 `https://api.你的域名.com/...`。
>
> 受信回环/私有网段代理（`bootstrap/app.php` 的 `trustProxies`），`X-Forwarded-Proto` 可正常使用

> [!CAUTION] 禁止
> **禁止** 在前端站点添加 `/api`、`/uploads`、`/media` 或 `/ws/vnc` 的代理。浏览器直接访问 API 域名；`/vnc/vnc.html` 是控制台的静态构建产物，会由该规则直接命中。

### 3.2 非伪静态项

- 上传大小：在宝塔 PHP 设置中同时调整 `upload_max_filesize` 和 `post_max_size`；站点级 Nginx 上传限制仅在 413 时通过面板提供的设置调整。

## 4. 后端部署

### 4.1 上传代码

推荐方式：

- **Git 克隆**：宝塔 → 软件商店 → Git 插件，或命令行 `git clone`
- **宝塔文件上传**：压缩包上传后解压

### 4.2 配置 .env

```bash
cd /www/wwwroot/你的项目/backend
cp .env.example .env
```

编辑 `.env`，修改以下必填项：

::: code-group

```ini [应用配置]
APP_NAME="图拉云"
APP_ENV=production
APP_DEBUG=false
APP_KEY=                            # 首次初始化脚本会在为空时生成
INSTALL_ADMIN_PASSWORD=请设置至少12位强密码
```

```ini [地址配置]
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
CLIENT_SESSION_COOKIE_DOMAIN=.你的域名.com
SESSION_SECURE_COOKIE=true
```

```ini [数据库配置]
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=你的数据库名
DB_USERNAME=你的数据库用户
DB_PASSWORD=你的数据库密码
```

```ini [Redis配置]
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
```

:::

> [!WARNING] 注意
> `INSTALL_ADMIN_PASSWORD` 是初始化管理员的临时配置；生产环境不能为空 / 不可默认且至少 12 位。
>
> 请通过受控渠道保存它，不要提交 `.env` 或把实际密码写入计划任务、Git 或本文档。

官网 SEO 的选填配置（默认值见 `config/idc.php → idc.seo`）：

```ini
# 官网公开地址，用于 canonical / sitemap / JSON-LD；默认取 APP_URL
SEO_SITE_URL=https://www.你的域名.com
# 官网 index.html 模板：源码部署直接读本机前端产物文件（零网络依赖）
SEO_FRONTEND_SHELL_URL=file:///www/wwwroot/你的项目/frontend-user-v3-www/dist/index.html
# shell 模板 / 页面渲染结果缓存秒数（默认 600 / 300）
SEO_SHELL_CACHE_TTL=600
SEO_CACHE_TTL=300
```

> [!WARNING] 警告
> `file://` 可直接访问文件，但其路径必须与官网站点根目录一致；使用 HTTP （如 `http://127.0.0.1/index.html`）亦可，但需确认其返回**原始 index.html**。
>
> 前端重新构建后，最迟在 `SEO_SHELL_CACHE_TTL` 秒后新产物生效。

### 4.3 安装后端依赖

```bash
cd /www/wwwroot/你的项目/backend
# 安装依赖
composer install --no-dev --optimize-autoloader
```

### 4.4 初始化数据库

对**无业务数据**的空数据库，脚本会在缺少时生成 `APP_KEY`，并导入 schema baseline、执行增量迁移、初始化默认配置和管理员：

```bash
cd /www/wwwroot/你的项目/backend
python3 scripts/install_db.py
```

> [!CAUTION] 注意
> **禁止**额外执行 `php artisan key:generate` 或首次 `php artisan migrate --force`；上述脚本已完成该步骤。脚本使用的数据库账户需要有创建目标库、导入表结构和执行迁移的权限。

---

对**已有生产数据库**，先完成备份，再执行：

```bash
cd /www/wwwroot/你的项目/backend
php artisan migrate --force # 仅执行增量迁移
php artisan optimize:clear # 清缓存并生成生产缓存
php artisan config:cache && php artisan route:cache
```

### 4.5 设置文件权限

```bash
cd /www/wwwroot/你的项目/backend

sudo chown -R www:www storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
sudo chmod -R 775 public/uploads public/media
```

### 4.6 重启 PHP

宝塔面板 → 软件商店 → PHP → 重启，使生产缓存生效。

## 5. 构建前端

确保 Node.js 版本满足要求后，在项目根目录只安装一次 workspace 依赖并统一构建：

```bash
cd /www/wwwroot/你的项目
pnpm run build:frontends --dry-run
CI=true pnpm install --frozen-lockfile --shamefully-hoist --config.verify-deps-before-run=false
pnpm run build:frontends
```

> [!TIP] 注意
> 如使用独立 CDN 域名部署静态资源，在各项目 `.env` 中配置 `VITE_ADMIN_ASSET_BASE_URL` / `VITE_CONSOLE_ASSET_BASE_URL` / `VITE_WWW_ASSET_BASE_URL`。默认以根路径 `/` 发布。

## 6. 计划任务配置

宝塔面板 → 计划任务 → 添加：

- **任务类型**：Shell 脚本
- **任务名称**：`Laravel 调度`
- **执行周期**：每分钟
- **脚本内容**：

```bash
cd /www/wwwroot/你的项目/backend
php artisan schedule:run >> /dev/null 2>&1
```

同时在宝塔进程守护中常驻：

```bash
cd /www/wwwroot/你的项目/backend
php artisan vnc:relay
```

确认 `127.0.0.1:8100` 监听后再部署新代码；Relay 由守护进程自动重启，`vnc:ensure-relay` 仅用于手工健康检查。

计划任务中的 `php` 必须与 API 站点相同。若宝塔默认 CLI 版本不一致，请将命令中的 `php` 替换为实际路径。

## 7. 导入旧库（仅数据迁移）

以下步骤只用于有专项迁移方案的旧库数据导入，执行前必须核对目标库并建立独立备份：

```bash
cd /www/wwwroot/你的项目/backend
python3 scripts/migrate_legacy_dump.py --dump "你的dump文件.sql" --dry-run
# 确认无误后执行
python3 scripts/migrate_legacy_dump.py --dump "你的dump文件.sql"
```

## 关联文档

- [通用部署](generic.md)：通用部署步骤。
- [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)：站点伪静态规则。
- [部署与调度指南](scheduling.md)：调度与队列配置。
