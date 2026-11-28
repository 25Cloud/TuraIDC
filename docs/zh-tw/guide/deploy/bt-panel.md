---
source: guide/deploy/bt-panel.md
sourceHash: 94f871bcd61cff90b7ca8013f929a271cacd94920344ae15ab33706a03a58205
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/deploy/bt-panel.md 產生，請勿手動編輯。 -->
# 寶塔部署

面向全新伺服器的完整部署流程。已有生產環境運維請直接看 [部署與排程指南.md](scheduling.md)。

> [!WARNING] 🧭 從智簡魔方財務系統遷移
> 若您 **正在使用智簡魔方/財務** ，請先閱讀 [**從智簡魔方財務遷移**](../migrate/zjmf-finance.md)，完成資料遷移與上游對接後再接入本指南的站點配置。

## 1. 前置環境

### 1.1 寶塔面板安裝

若未安裝寶塔面板，請參考[寶塔 官方文件](https://bt.cn)。

登入寶塔面板後，進入 **軟體商店** 安裝以下執行環境：

| 軟體               | 版本要求          | 說明                                                                                        |
| ------------------ | ----------------- | ------------------------------------------------------------------------------------------- |
| Nginx              | 1.20+             | Web 伺服器                                                                                  |
| PHP                | 8.3+              | 安裝嚮導環境檢測硬性要求 PHP >= 8.3。                                                       |
| MySQL              | 8.0（最低 5.7.8） | 5.7 需在 my.cnf 設 `explicit_defaults_for_timestamp=ON`（詳見 [deployment.md](generic.md)） |
| Redis              | 7.0+              | 快取                                                                                        |
| Node.js 版本管理器 | -                 | 管理 Node.js 版本                                                                           |

### 1.2 PHP 關鍵配置

**安裝 PHP 擴充套件**（PHP → 安裝擴充套件）：

- `fileinfo`
- `redis`
- `opcache`
- `pdo_mysql`

**取消停用函式**（PHP → 停用函式 → 刪除以下函式）：

- `putenv`
- `proc_open`
- `symlink`

重啟 PHP 並執行如下命令複核：

```bash
php artisan app:doctor
```

PHP 版本、擴充套件與停用函式清單位於 `backend/app/Support/EnvironmentRequirements.php`。
本文件不重複維護該清單。

### 1.3 Node.js 配置

在 Node.js 版本管理器中安裝 **Node.js 20.19+**（專案 package.json 的最低版本）。

### 1.4 DNS、網路與賬戶

- 為 `api`、`www`、`console`、`admin` 四個域名新增 DNS 記錄。
- 防火牆開放 `80`/`443`；內部服務應僅監聽內網。
- 申請並繫結證書。地址須統一 HTTP 或 HTTPS；生產環境建議使用 HTTPS。
- 記錄寶塔站點執行使用者，僅授予其 `backend/storage` 與 `backend/bootstrap/cache` 的寫許可權。

## 2. 建立寶塔站點

### 2.1 建立後端 API 站點

寶塔 → 網站 → 新增站點：

| 配置項   | 值                            |
| -------- | ----------------------------- |
| 域名     | `api.你的域名.com`            |
| 根目錄   | `你的项目路径/backend/public` |
| PHP 版本 | PHP 8.3（建議 ≥ 8.3.36）      |
| 資料庫   | 新建（後續匯入）              |

### 2.2 建立前端站點

建立前端站點。**網站目錄填前端應用目錄**：

| 站點          | 域名                   | 網站目錄                            | 執行目錄 |
| ------------- | ---------------------- | ----------------------------------- | -------- |
| 官網/使用者入口 | `www.你的域名.com`     | `项目路径/frontend-user-v3-www`     | `/dist`  |
| 使用者控制台    | `console.你的域名.com` | `项目路径/frontend-user-v4-console` | `/dist`  |
| 管理端        | `admin.你的域名.com`   | `项目路径/frontend-admin-v3`        | `/dist`  |

> [!CAUTION] 警告
> **站點根目錄禁止指向 `dist/`。** 「防跨站攻擊」會在根目錄生成 `.user.ini` 影響構建
>
> 正確做法：「網站目錄」填應用目錄（如 `项目路径/frontend-admin-v3`），「執行目錄」填 `/dist`。

## 3. 寶塔站點與偽靜態配置

在寶塔面板完成下列設定後，編輯每個站點的“設定 → 偽靜態”：

| 站點       | 網站目錄                   | 執行目錄 | 寶塔面板設定             |
| ---------- | -------------------------- | -------- | ------------------------ |
| 官網       | `frontend-user-v3-www`     | `/dist`  | 靜態站點，申請 SSL。     |
| 使用者控制台 | `frontend-user-v4-console` | `/dist`  | 靜態站點，申請 SSL。     |
| 管理端     | `frontend-admin-v3`        | `/dist`  | 靜態站點，申請 SSL。     |
| API        | `backend/public`           | 留空     | 選擇 PHP 8.3，申請 SSL。 |

> [!CAUTION] 警告
> 不要在“配置檔案”中替換或貼上完整的 `server {}`，以免覆蓋寶塔生成的設定。

證書通過寶塔“SSL”頁面配置；純 HTTP 環境不啟用強制 HTTPS，並將 `SESSION_SECURE_COOKIE=false`。

四個公開地址必須使用相同協議。

### 3.1 站點偽靜態

該專案所需的偽靜態配置如下：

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
> API 請求路徑是 PHP-FPM 直連，Laravel 以 `REMOTE_ADDR` 為準，不受 `X-Forwarded-*` 影響。
>
> 若改為宿主機反向代理，須遵守 [受信代理與來源 IP 契約](scheduling.md#_3-4-受信代理與來源-ip-契約) ：將 `X-Forwarded-For` 重置為 `$remote_addr`。

> [!WARNING] 注意
> 內部轉發地址為 `127.0.0.1:80`（HTTP）。API 站點“強制 HTTPS”可能會攔截80埠內部轉發。
>
> 需在 API 站點 Nginx 配置中對本機放行（`location = /` 等加 `if ($remote_addr != 127.0.0.1) { return 301 ...; }` 判斷）
>
> 或將上述 `proxy_pass` 改為 `https://api.你的域名.com/...`。
>
> 受信迴環/私有網段代理（`bootstrap/app.php` 的 `trustProxies`），`X-Forwarded-Proto` 可正常使用

> [!CAUTION] 禁止
> **禁止** 在前端站點新增 `/api`、`/uploads`、`/media` 或 `/ws/vnc` 的代理。瀏覽器直接訪問 API 域名；`/vnc/vnc.html` 是控制台的靜態構建產物，會由該規則直接命中。

### 3.2 非偽靜態項

- 上傳大小：在寶塔 PHP 設定中同時調整 `upload_max_filesize` 和 `post_max_size`；站點級 Nginx 上傳限制僅在 413 時通過面板提供的設定調整。

## 4. 後端部署

### 4.1 上傳程式碼

推薦方式：

- **Git 克隆**：寶塔 → 軟體商店 → Git 外掛，或命令列 `git clone`
- **寶塔檔案上傳**：壓縮包上傳後解壓

### 4.2 配置 .env

```bash
cd /www/wwwroot/你的项目/backend
cp .env.example .env
```

編輯 `.env`，修改以下必填項：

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
> `INSTALL_ADMIN_PASSWORD` 是初始化管理員的臨時配置；生產環境不能為空 / 不可預設且至少 12 位。
>
> 請通過受控渠道儲存它，不要提交 `.env` 或把實際密碼寫入計劃任務、Git 或本文件。

官網 SEO 的選填配置（預設值見 `config/idc.php → idc.seo`）：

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
> `file://` 可直接訪問檔案，但其路徑必須與官網站點根目錄一致；使用 HTTP （如 `http://127.0.0.1/index.html`）亦可，但需確認其返回**原始 index.html**。
>
> 前端重新構建後，最遲在 `SEO_SHELL_CACHE_TTL` 秒後新產物生效。

### 4.3 安裝後端依賴

```bash
cd /www/wwwroot/你的项目/backend
# 安装依赖
composer install --no-dev --optimize-autoloader
```

### 4.4 初始化資料庫

對**無業務資料**的空資料庫，指令碼會在缺少時生成 `APP_KEY`，並匯入 schema baseline、執行增量遷移、初始化預設配置和管理員：

```bash
cd /www/wwwroot/你的项目/backend
python3 scripts/install_db.py
```

> [!CAUTION] 注意
> **禁止**額外執行 `php artisan key:generate` 或首次 `php artisan migrate --force`；上述指令碼已完成該步驟。指令碼使用的資料庫賬戶需要有建立目標庫、匯入表結構和執行遷移的許可權。

---

對**已有生產資料庫**，先完成備份，再執行：

```bash
cd /www/wwwroot/你的项目/backend
php artisan migrate --force # 仅执行增量迁移
php artisan optimize:clear # 清缓存并生成生产缓存
php artisan config:cache && php artisan route:cache
```

### 4.5 設定檔案許可權

```bash
cd /www/wwwroot/你的项目/backend

sudo chown -R www:www storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
sudo chmod -R 775 public/uploads public/media
```

### 4.6 重啟 PHP

寶塔面板 → 軟體商店 → PHP → 重啟，使生產快取生效。

## 5. 構建前端

確保 Node.js 版本滿足要求後，在專案根目錄只安裝一次 workspace 依賴並統一構建：

```bash
cd /www/wwwroot/你的项目
pnpm run build:frontends --dry-run
CI=true pnpm install --frozen-lockfile --shamefully-hoist --config.verify-deps-before-run=false
pnpm run build:frontends
```

> [!TIP] 注意
> 如使用獨立 CDN 域名部署靜態資源，在各專案 `.env` 中配置 `VITE_ADMIN_ASSET_BASE_URL` / `VITE_CONSOLE_ASSET_BASE_URL` / `VITE_WWW_ASSET_BASE_URL`。預設以根路徑 `/` 釋出。

## 6. 計劃任務配置

寶塔面板 → 計劃任務 → 新增：

- **任務型別**：Shell 指令碼
- **任務名稱**：`Laravel 调度`
- **執行週期**：每分鐘
- **指令碼內容**：

```bash
cd /www/wwwroot/你的项目/backend
php artisan schedule:run >> /dev/null 2>&1
```

同時在寶塔程序守護中常駐：

```bash
cd /www/wwwroot/你的项目/backend
php artisan vnc:relay
```

確認 `127.0.0.1:8100` 監聽後再部署新程式碼；Relay 由守護程序自動重啟，`vnc:ensure-relay` 僅用於手工健康檢查。

計劃任務中的 `php` 必須與 API 站點相同。若寶塔預設 CLI 版本不一致，請將命令中的 `php` 替換為實際路徑。

## 7. 匯入舊庫（僅資料遷移）

以下步驟只用於有專項遷移方案的舊庫資料匯入，執行前必須核對目標庫並建立獨立備份：

```bash
cd /www/wwwroot/你的项目/backend
python3 scripts/migrate_legacy_dump.py --dump "你的dump文件.sql" --dry-run
# 确认无误后执行
python3 scripts/migrate_legacy_dump.py --dump "你的dump文件.sql"
```

## 關聯文件

- [通用部署](generic.md)：通用部署步驟。
- [四端 Nginx 偽靜態配置](../maintain/nginx-rules.md)：站點偽靜態規則。
- [部署與排程指南](scheduling.md)：排程與佇列配置。
