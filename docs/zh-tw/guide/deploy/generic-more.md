---
source: guide/deploy/generic-more.md
sourceHash: 326187a08db981076a53e7f68579549b0fa6e8b179aa0ebd1dfbcb7b2b8edf77
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/deploy/generic-more.md 產生，請勿手動編輯。 -->
# 進階操作

## 前端站點 CSP 與點選劫持

由於前端為靜態 HTML，CSP應由 Nginx 執行中間操作。

預設檔案位於 `deploy/nginx/frontend-csp.conf`，複製進對應 `server {}` 即可，策略含義是：

| 策略                         | 說明                                                                             |
| ---------------------------- | -------------------------------------------------------------------------------- |
| `script-src 'unsafe-inline'` | 官網、控制台和管理端內聯；靜態託管無 nonce 可用。指令碼外移至 `/assets` 後可去掉。 |
| `script-src 'unsafe-eval'`   | 三端使用 vue-i18n 編譯語言包。若接入預編譯可去掉。                               |
| 極驗域名                     | 登入驗證碼；`gt4.js` 使用標籤載入驗證庫，僅放行 `static` 會在初始化階段被攔截。  |
| `https://res.25y.cn`         | 人機驗證適配指令碼（Corptcha）的外網 SDK，由外掛配置的 `script_url` 決定。         |
| `https://tdesign.gtimg.com`  | TDesign `t-icon` 預設 `loadDefaultIcons` 的 SVG 雪碧圖。                         |
| `style-src 'unsafe-inline'`  | TDesign / Element Plus 執行時注入樣式，首屏 splash 與驗證碼樣式也是內聯。        |
| `frame-src ... alipays:`     | 控制台充值頁用隱藏 iframe 拉起支付寶 App。                                       |
| `frame-ancestors 'self'`     | 只允許同源頁面嵌入（`dash.example.com` 等同域面板）。                            |

> [!WARNING] 警告：有關Nginx
> 在Nginx下，`add_header` 不會繼承。
>
> 任一 `location` 裡的 `add_header`（例如靜態資源的 `Cache-Control`），都會導致該路徑的`index.html` 無法使用策略，必須在該 `location` 內再貼一遍 CSP
>
> 建議存為 `snippets/frontend-csp-<端>.conf` ，然後再使用 `include`，避免出現錯誤。

> [!TIP] 自檢
> 執行 `curl -sI https://console.example.com/ | grep -i content-security-policy` 以確認響應頭存在；
>
> 若控制台出現 `Refused to load ...` 就是漏了來源，請按照上面的表格修補域名。

## SEO 部署

完整偽靜態規則見 [四端 Nginx 偽靜態配置](../maintain/nginx-rules.md)，本節只列出各部署方式的部分與自檢方法。

### 1 三種部署形態

| 部署形態        | 轉發規則                                                                     | 前端 shell 地址                                               |
| --------------- | ---------------------------------------------------------------------------- | ------------------------------------------------------------- |
| 寶塔            | [寶塔部署](bt-panel.md#_3-1-站點偽靜態)                                      | `file://TuraIDC工作目录/frontend-user-v3-www/dist/index.html` |
| Docker / 1Panel | 內建                                                                         | 預設 `http://frontends:8081/index.html`                       |
| 裸機部署        | [裸機部署](bare-metal.md#_7-2-www-tura-cloud-官網-靜態回退-seo-動態渲染轉發) | 同寶塔                                                        | 注意 API 站點強制 HTTPS 的跳轉 |

### 2 環境變數

```bash
# 不填会退回为 API 域名，全站被规范化为非 HTML 端点。
SEO_SITE_URL=https://www.你的域名.com

# 前端 shell 模板地址。源码部署留空即自动判定为 file:// 直读同机构建产物；
# 容器部署留空即用 compose 内部网络地址。只有自定义路径时才需要显式填写。
# SEO_FRONTEND_SHELL_URL=file:///www/wwwroot/你的项目/frontend-user-v3-www/dist/index.html

# shell 模板 / 渲染结果缓存秒数。站点内容发布后靠内容版本号自动失效，
# 这两个值只决定静态兜底的最长延迟。
SEO_SHELL_CACHE_TTL=600
SEO_CACHE_TTL=300
```

### 3 自檢

```bash
# 1) robots 与 sitemap
curl -s https://www.你的域名.com/robots.txt | head -3
curl -s https://www.你的域名.com/sitemap.xml | head -c 200

# 2) 爬虫 UA ：应存在 canonical 与 JSON-LD，无 noindex
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/ \
  | grep -E 'rel="canonical"|ld\+json|name="robots"'

# 3) 商品详情页应带 Product 结构化数据
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/products/1 \
  | grep -o '"@type":"Product"'
```

> [!TIP] 注意
> CDN 回源規則同樣生效，但 CDN 可能快取舊殼，必要時在 CDN 側重新整理快取。

## VNC Relay 程序駐守（控制台遠端桌面）

若要啟用 VNC 遠端桌面功能，需執行 `vnc:relay` 程序，並將對外 WebSocket 路徑（預設 `/ws/vnc`）反代到 `127.0.0.1:8100`。下面兩種守護方式按實際環境二選一。

### 1. supervisor 常駐

```ini
[program:finance-vnc-relay]
directory=/path/to/TuraIDC/backend
command=php artisan vnc:relay --host=127.0.0.1 --port=8100
autostart=true
autorestart=true
user=www-data
```

也可使用 `php artisan app:serve --with-schedule` 同時託管多個服務，但生產環境建議拆分程序。

### 2. systemd 常駐（裸機）

`/etc/systemd/system/turaidc-vnc-relay.service`：

```ini
[Unit]
Description=TuraIDC VNC Relay (php artisan vnc:relay)
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/opt/turaidc/backend
ExecStart=/usr/bin/php artisan vnc:relay
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

```bash
systemctl daemon-reload
systemctl enable --now turaidc-vnc-relay
ss -tlnp | grep 8100   # 确认 127.0.0.1:8100 已监听
```

## CI 自動打包推送

`.github/workflows/docker-image.yml` 在以下時機觸發構建：

| 觸發                                | 說明                                            |
| ----------------------------------- | ----------------------------------------------- |
| push 到 `main` / `master`           | 常規發版，推 `latest` + `main` + `sha-<短哈希>` |
| push 任意 tag（如 `v1.2.0`）        | 推 `1.2.0`、`1.2`、`latest` + `sha-<短哈希>`    |
| 手動觸發（Actions 頁 Run workflow） | 需要時手動出一版                                |

構建產物（GHCR，包名全小寫）：

```
ghcr.io/<owner>/turaidc-app
ghcr.io/<owner>/turaidc-frontends
```

### 1. 首次使用需要配置

1. 倉庫 **Settings → Secrets and variables → Actions → New repository secret**，新增：

   | Secret                         | 示例                          | 說明                                           |
   | ------------------------------ | ----------------------------- | ---------------------------------------------- |
   | `APP_URL`                      | `https://api.example.com`     | 必填，前端構建注入 API 地址                    |
   | `FRONTEND_URL`                 | `https://www.example.com`     | 必填                                           |
   | `CLIENT_CONSOLE_URL`           | `https://console.example.com` | 必填                                           |
   | `ADMIN_URL`                    | `https://admin.example.com`   | 必填                                           |
   | `CLIENT_SESSION_COOKIE_DOMAIN` | `.example.com`                | 選填，跨子域共享登入態時配置；不配置則構建傳空 |

   四個公開地址未配置時前端構建會直接失敗（`build_frontends.mjs` 校驗），這是有意的，提醒你補全。

2. 首次推送後，開啟 GitHub → 頭像 → Your packages（或倉庫右側 Packages），把 2 個 `turaidc-*` 包設為 **public**，伺服器才能匿名拉取；私有包需要在伺服器 `docker login ghcr.io`。

### 2. 切換映象倉庫（如騰訊雲 TCR / 阿里雲 ACR）

國內伺服器拉 GHCR 較慢時可切到國內映象倉庫：

1. 在對應雲廠商開通個人版容器映象服務，建立 `turaidc-app` / `turaidc-frontends` 兩個倉庫。
2. 在倉庫增加 `REGISTRY` 與 `IMAGE_NAMESPACE` 的 Secrets/變數（如 `REGISTRY=ccr.ccs.tencentyun.com`），並在 workflow 的 `env.REGISTRY` 處改用對應值。
3. 在 workflow 中把 GHCR 登入步驟換成目標倉庫的使用者名稱/密碼（或雲廠商的長期憑證 Secret），並給對應 `login-action` 配置。
4. 伺服器 `.env` 中同步修改 `REGISTRY` / `IMAGE_NAMESPACE`。
