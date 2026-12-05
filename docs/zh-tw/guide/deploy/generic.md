---
source: guide/deploy/generic.md
sourceHash: 04c407ffa2ac66b863497e43d39958206620c21a50be853138d8f0b30d381465
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/deploy/generic.md 產生，請勿手動編輯。 -->
# 通用部署

本文件說明如何將圖拉雲業務/財務系統部署到生產環境。

## 1. 環境要求

- Linux（推薦 Ubuntu 22.04+ / Debian 12）或 Windows Server
- PHP 8.3 +
- MySQL 8.0 +
- Redis 6.0 +
- Composer 2.x
- Node.js 20+（構建前端）
- Nginx（或任意靜態伺服器 + 反代）

> [!WARNING] 警告：對於 PHP 8.3 使用者
> 請使用**已修補 [CVE-2026-109618](https://nvd.nist.gov/vuln/detail/cve-2026-109618) / [CVE-2026-109619](https://nvd.nist.gov/vuln/detail/cve-2026-109619) 的版本**
>
> 若無法立刻應用補丁，請將 `session.upload_progress.enabled=0` 寫入 php.ini / FPM 池並重啟全部 worker，並擇日升級PHP

> [!TIP] 注意
> 該系統最低相容MySQL 5.7.8。MySQL5.7 已 EOL，僅做相容性支援。
>
> 使用 8.0 的 mysqldump 客戶端備份 5.7 服務端時需增加 `--column-statistics=0`。
>
> **5.7 部署必須在 my.cnf 的 `mysqld` 段設定 `explicit_defaults_for_timestamp=ON`**

### 擴充套件與停用函式

PHP 版本、擴充套件與停用函式清單位於 `backend/app/Support/EnvironmentRequirements.php`

本文件不重複維護該清單。裝完依賴後可自查：

```bash
cd backend
php artisan app:doctor          # 必选项：版本、必需扩展、禁用函数
php artisan app:doctor --all    # 附带列出建议安装但不阻断的扩展
```

> [!IMPORTANT] 注意
> 寶塔面板預設停用 `putenv`、`proc_open`、`symlink`，導致 `.env` 讀取與程序呼叫失敗。
>
> 解除方式：寶塔 → 軟體商店 → PHP → 停用函式，刪除這三個函式後重啟 PHP，再使用 `php artisan app:doctor` 複核。

## 2. 準備程式碼

```bash
git clone https://github.com/25Cloud/TuraIDC TuraIDC
cd TuraIDC
```

## 3. 後端部署

### 3.1 安裝依賴與配置

```bash
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

編輯 `.env` 內容：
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

> [!IMPORTANT] 多機部署必須用共享快取
> 下單/支付/退款/上游開通/提現等資金鍊路的併發保護（冪等鍵、互斥鎖、支付會話）全部依賴
> `Cache::lock`。`CACHE_STORE` 必須是 **Redis**（或多機共享的快取服務）；
> 配成 `file` 或 `array` 時這些鎖只在單機生效——兩臺以上 PHP 節點會各自持鎖，
> 等於併發保護失效（可能出現重複下單、重複開通、重複退款）。
> 單機部署用 `file` 可以使用，但一旦擴到多機，務必先切 Redis 再擴。

:::

> [!IMPORTANT] 注意
> `地址分配` 建議填入不同的域名，該內容將用於構建前端

### 3.2 初始化資料庫

```bash
mysql -u root -p -e "CREATE DATABASE finance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p finance < database/schema/mysql-schema.sql
php artisan migrate --force
php artisan db:seed --class=Database\\Seeders\\SettingsSeeder
```

### 3.3 建立超管賬號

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
> 超管建立後，您可在管理後臺繼續建立其他角色/員工賬號。

### 3.4 配置計劃任務

將以下 `cron` 任務加入系統 crontab：

```bash
* * * * * cd /TuraIDC根目录/backend && php artisan schedule:run >> /dev/null 2>&1
```

> [!CAUTION] 警告：禁止配置多個Cron任務
> 禁止多次配置常駐 `queue:work`，否則可能出現重複賬單等問題；如需排查佇列堆積，詳見 [部署與排程指南](scheduling.md) 的手動消費命令。

### 3.5 快取清理

```bash
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

## 4. 前端構建

在根目錄執行：

```bash
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run build:frontends
```

| 前端       | 產物目錄                         | 埠（開發） |
| ---------- | -------------------------------- | ------------ |
| 官網       | `frontend-user-v3-www/dist/`     | 5175         |
| 使用者控制台 | `frontend-user-v4-console/dist/` | 5173         |
| 管理後臺   | `frontend-admin-v3/dist/`        | 5174         |

釋出時請將各自 `dist/` 內容部署到對應 Nginx 站點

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

## 6. 程序守護（supervisor）

佇列由排程器驅動，**無需**常駐；需要程序守護的是 [VNC Relay](generic-more.md#vnc-relay程序駐守-控制台遠端桌面)（可選）。

## 7. 備份

參考 `backend/scripts/backup_mysql.sh`（每日凌晨備份 MySQL 並保留 14 天）：

```bash
bash backend/scripts/backup_mysql.sh
```

建議同時備份：

- 資料庫（`mysqldump --single-transaction --routines --triggers`）
- `backend/storage/app/private/`（上傳檔案、票據附件、日誌歸檔）
- `backend/.env`（應用金鑰與配置）

## 關聯文件

- [寶塔部署](bt-panel.md)：面板化部署流程。
- [Docker / 1Panel 部署指南](docker-1panel.md)：容器化部署。
- [裸機原始碼](bare-metal.md)：無面板、無容器部署。
- [部署與排程指南](scheduling.md)：排程、佇列與運維規則。
- [進階操作](generic-more.md)：SEO、防串站等內容。
