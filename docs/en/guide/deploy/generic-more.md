---
source: guide/deploy/generic-more.md
sourceHash: 0cd67d3a6eddb5543638f93f4a4cf40e0ae26ef798b029edd33bff7c980c4233
translatedAt: 2026-11-28
---

# Advanced Operations

## Frontend Site CSP and Clickjacking

Because the frontends serve static HTML, the CSP has to be applied by Nginx as an intermediary.

The default file is `deploy/nginx/frontend-csp.conf`; copy it into the matching `server {}` block. The directives mean:

| Directive                    | Description                                                                                                                                                     |
| ---------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `script-src 'unsafe-inline'` | Inline scripts on the official website, console, and admin panel; no nonce is available for static hosting. Can be dropped once scripts are moved to `/assets`. |
| `script-src 'unsafe-eval'`   | The three frontends use vue-i18n to compile language packs at runtime. Can be dropped with precompiled packs.                                                   |
| GeeTest domains              | Login CAPTCHA; `gt4.js` loads the verification library through a script tag, so allowing only `static` blocks initialization.                                   |
| `https://res.25y.cn`         | External SDK for the CAPTCHA adapter script (Corptcha), determined by the plugin's `script_url` setting.                                                        |
| `https://tdesign.gtimg.com`  | SVG sprite used by TDesign `t-icon` with `loadDefaultIcons` enabled.                                                                                            |
| `style-src 'unsafe-inline'`  | TDesign / Element Plus inject styles at runtime; the first-paint splash and CAPTCHA styles are inline as well.                                                  |
| `frame-src ... alipays:`     | The console's top-up page uses a hidden iframe to open the Alipay app.                                                                                          |
| `frame-ancestors 'self'`     | Only same-origin embedding is allowed (panels on the same domain, such as `dash.example.com`).                                                                  |

> [!WARNING] Warning: about Nginx
> Under Nginx, `add_header` is not inherited.
>
> Any `add_header` inside a `location` block (for example `Cache-Control` for static assets) stops the `index.html` on that path from using the policy, so the CSP must be repeated inside that `location` block.
>
> Save it as `snippets/frontend-csp-<app>.conf` and load it with `include` to avoid mistakes.

> [!TIP] Self-check
> Run `curl -sI https://console.example.com/ | grep -i content-security-policy` to confirm the response header is present;
>
> If the console shows `Refused to load ...`, a source is missing. Patch the domains according to the table above.

## SEO Deployment

For the complete rewrite rules see [Nginx rewrite rules for the four sites](../maintain/nginx-rules.md); this section only lists the pieces needed for each deployment form and how to verify them.

### 1 Three Deployment Forms

| Deployment form | Forwarding rules                                                                                                     | Frontend shell address                                        |
| --------------- | -------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------- |
| BaoTa           | [BaoTa deployment](bt-panel.md#_3-1-site-rewrite-rules)                                                              | `file://TuraIDC工作目录/frontend-user-v3-www/dist/index.html` |
| Docker / 1Panel | Built in                                                                                                             | Defaults to `http://frontends:8081/index.html`                |
| Bare metal      | [Bare-metal deployment](bare-metal.md#_7-2-www-tura-cloud-official-site-static-fallback-seo-dynamic-rendering-proxy) | Same as BaoTa; note the forced HTTPS redirect on the API site |

### 2 Environment Variables

```bash
# Leaving it empty falls back to the API domain, canonicalizing the whole site to a non-HTML endpoint.
SEO_SITE_URL=https://www.你的域名.com

# Frontend shell template address. Empty auto-detects local files via file:// (source) or the
# compose internal network (containers); set it explicitly only for a custom path.
# SEO_FRONTEND_SHELL_URL=file:///www/wwwroot/你的项目/frontend-user-v3-www/dist/index.html

# Shell template / rendered result cache TTL in seconds. Published content invalidates
# automatically via the content version number; these two values only cap the stale fallback.
SEO_SHELL_CACHE_TTL=600
SEO_CACHE_TTL=300
```

### 3 Self-check

```bash
# 1) robots and sitemap
curl -s https://www.你的域名.com/robots.txt | head -3
curl -s https://www.你的域名.com/sitemap.xml | head -c 200

# 2) Fetch with a crawler UA: expect canonical and JSON-LD, no noindex
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/ \
  | grep -E 'rel="canonical"|ld\+json|name="robots"'

# 3) Product detail pages should carry Product structured data
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/products/1 \
  | grep -o '"@type":"Product"'
```

> [!TIP] Note
> CDN origin-pull rules apply as well, but a CDN may cache an old shell; refresh the cache on the CDN side when necessary.

## VNC Relay Process (Console Remote Desktop)

To enable the VNC remote desktop feature, run the `vnc:relay` process and reverse proxy the public WebSocket path (default `/ws/vnc`) to `127.0.0.1:8100`. Choose one of the two supervision methods below based on your environment.

### 1. Supervisor

```ini
[program:finance-vnc-relay]
directory=/path/to/TuraIDC/backend
command=php artisan vnc:relay --host=127.0.0.1 --port=8100
autostart=true
autorestart=true
user=www-data
```

You can also use `php artisan app:serve --with-schedule` to host multiple services at once, but in production it is recommended to split processes.

### 2. systemd (bare metal)

`/etc/systemd/system/turaidc-vnc-relay.service`:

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
ss -tlnp | grep 8100   # Confirm 127.0.0.1:8100 is listening
```

## CI Automatic Build and Push

`.github/workflows/docker-image.yml` triggers a build on:

| Trigger                                  | Description                                                   |
| ---------------------------------------- | ------------------------------------------------------------- |
| push to `main` / `master`                | Normal release, pushes `latest` + `main` + `sha-<short hash>` |
| push any tag (e.g. `v1.2.0`)             | Pushes `1.2.0`, `1.2`, `latest` + `sha-<short hash>`          |
| Manual trigger (Run workflow in Actions) | Build a version on demand                                     |

Build artifacts (GHCR, package names are all lowercase):

```
ghcr.io/<owner>/turaidc-app
ghcr.io/<owner>/turaidc-frontends
```

### 1. First-Time Setup

1. In the repository, go to **Settings → Secrets and variables → Actions → New repository secret** and add:

   | Secret                         | Example                       | Description                                                           |
   | ------------------------------ | ----------------------------- | --------------------------------------------------------------------- |
   | `APP_URL`                      | `https://api.example.com`     | Required; injected into the frontend build as the API address         |
   | `FRONTEND_URL`                 | `https://www.example.com`     | Required                                                              |
   | `CLIENT_CONSOLE_URL`           | `https://console.example.com` | Required                                                              |
   | `ADMIN_URL`                    | `https://admin.example.com`   | Required                                                              |
   | `CLIENT_SESSION_COOKIE_DOMAIN` | `.example.com`                | Optional; for cross-subdomain login sharing; passed as empty if unset |

   The frontend build fails outright if the four public addresses are unset (`build_frontends.mjs` checks them). This is intentional, to remind you to fill them in.

2. After the first push, open GitHub → avatar → Your packages (or Packages in the repository sidebar) and set both `turaidc-*` packages to **public** so the server can pull them anonymously; for private packages, run `docker login ghcr.io` on the server.

### 2. Switching the Image Registry (e.g. Tencent Cloud TCR / Alibaba Cloud ACR)

If pulling from GHCR is slow on servers in China, switch to a domestic registry:

1. Open a personal container registry service with your cloud provider and create two repositories, `turaidc-app` and `turaidc-frontends`.
2. Add `REGISTRY` and `IMAGE_NAMESPACE` secrets/variables to the repository (for example `REGISTRY=ccr.ccs.tencentyun.com`) and use the corresponding value in the workflow's `env.REGISTRY`.
3. Replace the GHCR login step in the workflow with the target registry's username/password (or a long-lived credential secret from the provider) and configure the matching `login-action`.
4. Update `REGISTRY` / `IMAGE_NAMESPACE` in the server's `.env` accordingly.
