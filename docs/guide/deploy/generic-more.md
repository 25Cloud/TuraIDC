# 进阶操作

## 前端站点 CSP 与点击劫持

由于前端为静态 HTML，CSP应由 Nginx 执行中间操作。

默认文件位于 `deploy/nginx/frontend-csp.conf`，复制进对应 `server {}` 即可，策略含义是：

| 策略                         | 说明                                                                             |
| ---------------------------- | -------------------------------------------------------------------------------- |
| `script-src 'unsafe-inline'` | 官网、控制台和管理端内联；静态托管无 nonce 可用。脚本外移至 `/assets` 后可去掉。 |
| `script-src 'unsafe-eval'`   | 三端使用 vue-i18n 编译语言包。若接入预编译可去掉。                               |
| 极验域名                     | 登录验证码；`gt4.js` 使用标签加载验证库，仅放行 `static` 会在初始化阶段被拦截。  |
| `https://res.25y.cn`         | 人机验证适配脚本（Corptcha）的外网 SDK，由插件配置的 `script_url` 决定。         |
| `https://tdesign.gtimg.com`  | TDesign `t-icon` 默认 `loadDefaultIcons` 的 SVG 雪碧图。                         |
| `style-src 'unsafe-inline'`  | TDesign / Element Plus 运行时注入样式，首屏 splash 与验证码样式也是内联。        |
| `frame-src ... alipays:`     | 控制台充值页用隐藏 iframe 拉起支付宝 App。                                       |
| `frame-ancestors 'self'`     | 只允许同源页面嵌入（`dash.example.com` 等同域面板）。                            |

> [!WARNING] 警告：有关Nginx
> 在Nginx下，`add_header` 不会继承。
>
> 任一 `location` 里的 `add_header`（例如静态资源的 `Cache-Control`），都会导致该路径的`index.html` 无法使用策略，必须在该 `location` 内再贴一遍 CSP
>
> 建议存为 `snippets/frontend-csp-<端>.conf` ，然后再使用 `include`，避免出现错误。

> [!TIP] 自检
> 运行 `curl -sI https://console.example.com/ | grep -i content-security-policy` 以确认响应头存在；
>
> 若控制台出现 `Refused to load ...` 就是漏了来源，请按照上面的表格修补域名。

## SEO 部署

完整伪静态规则见 [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)，本节只列出各部署方式的部分与自检方法。

### 1 三种部署形态

| 部署形态        | 转发规则                                                                     | 前端 shell 地址                                               |
| --------------- | ---------------------------------------------------------------------------- | ------------------------------------------------------------- |
| 宝塔            | [宝塔部署](bt-panel.md#_3-1-站点伪静态)                                      | `file://TuraIDC工作目录/frontend-user-v3-www/dist/index.html` |
| Docker / 1Panel | 内置                                                                         | 默认 `http://frontends:8081/index.html`                       |
| 裸机部署        | [裸机部署](bare-metal.md#_7-2-www-tura-cloud-官网-静态回退-seo-动态渲染转发) | 同宝塔                                                        | 注意 API 站点强制 HTTPS 的跳转 |

### 2 环境变量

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

### 3 自检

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
> CDN 回源规则同样生效，但 CDN 可能缓存旧壳，必要时在 CDN 侧刷新缓存。

## VNC Relay 进程驻守（控制台远程桌面）

若要启用 VNC 远程桌面功能，需运行 `vnc:relay` 进程，并将对外 WebSocket 路径（默认 `/ws/vnc`）反代到 `127.0.0.1:8100`。下面两种守护方式按实际环境二选一。

### 1. supervisor 常驻

```ini
[program:finance-vnc-relay]
directory=/path/to/TuraIDC/backend
command=php artisan vnc:relay --host=127.0.0.1 --port=8100
autostart=true
autorestart=true
user=www-data
```

也可使用 `php artisan app:serve --with-schedule` 同时托管多个服务，但生产环境建议拆分进程。

### 2. systemd 常驻（裸机）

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

## CI 自动打包推送

`.github/workflows/docker-image.yml` 在以下时机触发构建：

| 触发                                | 说明                                            |
| ----------------------------------- | ----------------------------------------------- |
| push 到 `main` / `master`           | 常规发版，推 `latest` + `main` + `sha-<短哈希>` |
| push 任意 tag（如 `v1.2.0`）        | 推 `1.2.0`、`1.2`、`latest` + `sha-<短哈希>`    |
| 手动触发（Actions 页 Run workflow） | 需要时手动出一版                                |

构建产物（GHCR，包名全小写）：

```
ghcr.io/<owner>/turaidc-app
ghcr.io/<owner>/turaidc-frontends
```

### 1. 首次使用需要配置

1. 仓库 **Settings → Secrets and variables → Actions → New repository secret**，新增：

   | Secret                         | 示例                          | 说明                                           |
   | ------------------------------ | ----------------------------- | ---------------------------------------------- |
   | `APP_URL`                      | `https://api.example.com`     | 必填，前端构建注入 API 地址                    |
   | `FRONTEND_URL`                 | `https://www.example.com`     | 必填                                           |
   | `CLIENT_CONSOLE_URL`           | `https://console.example.com` | 必填                                           |
   | `ADMIN_URL`                    | `https://admin.example.com`   | 必填                                           |
   | `CLIENT_SESSION_COOKIE_DOMAIN` | `.example.com`                | 选填，跨子域共享登录态时配置；不配置则构建传空 |

   四个公开地址未配置时前端构建会直接失败（`build_frontends.mjs` 校验），这是有意的，提醒你补全。

2. 首次推送后，打开 GitHub → 头像 → Your packages（或仓库右侧 Packages），把 2 个 `turaidc-*` 包设为 **public**，服务器才能匿名拉取；私有包需要在服务器 `docker login ghcr.io`。

### 2. 切换镜像仓库（如腾讯云 TCR / 阿里云 ACR）

国内服务器拉 GHCR 较慢时可切到国内镜像仓库：

1. 在对应云厂商开通个人版容器镜像服务，创建 `turaidc-app` / `turaidc-frontends` 两个仓库。
2. 在仓库增加 `REGISTRY` 与 `IMAGE_NAMESPACE` 的 Secrets/变量（如 `REGISTRY=ccr.ccs.tencentyun.com`），并在 workflow 的 `env.REGISTRY` 处改用对应值。
3. 在 workflow 中把 GHCR 登录步骤换成目标仓库的用户名/密码（或云厂商的长期凭证 Secret），并给对应 `login-action` 配置。
4. 服务器 `.env` 中同步修改 `REGISTRY` / `IMAGE_NAMESPACE`。
