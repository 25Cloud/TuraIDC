---
status: current
updated: 2026-09-13
owner: backend-platform
---

# 架构现状说明

本文是系统架构的当前真源，面向新入项开发者、代理和后端/前端/运维协作者，说明仓库结构、后端与前端架构、本地与生产运行方式以及数据库与文档资产口径。细节以运行代码、测试和实库为准。

## 1. 仓库结构

```text
turaidc/
├── backend/                  Laravel 12 后端
├── frontend-admin-v3/        当前管理端，Vue 3 + TDesign
├── frontend-user-v3-www/     官网与用户入口，Vue 3 + Element Plus
├── frontend-user-v4-console/ 新版用户控制台，Vue 3 + TDesign
├── shared/                   跨前端共享包
└── docs/                     项目长期开发文档
```

当前不存在 `frontend-admin`、`frontend-client`、`frontend-user-v3-console`、`frontend-www-v2`、`frontend-console-v2`。文档或脚本中若出现这些路径，先按历史引用处理并核对真实目录。

## 2. 后端架构

技术基线：

- PHP 8.3+
- Laravel 12
- Sanctum 4 Token 鉴权
- MySQL 8
- Redis 缓存
- `database` 队列驱动
- 本地统一入口：`php artisan app:serve`

主要目录：

- `app/Http/Controllers/Admin/V2/`：管理端 API 控制器。
- `app/Http/Controllers/Client/V2/`：用户端 API 控制器。
- `app/Http/Controllers/`：基类控制器与公共入口（如 `SecureAssetController`）；公开站点 API 在 `Controllers/Site/V2/` 下。
- `app/Http/Requests/Admin/V2|Client/V2/`：管理端和用户端 FormRequest。
- `app/Http/Resources/Admin/V2|Client/V2/`：管理端和用户端 API Resource；其余 Resource 按公共业务域组织。
- `app/Services/`：业务主层，已按 `Finance`、`Order`、`ProductCatalog`、`ClientServiceConsole`、`Provisioning`、`Upstream`、`Supplier`、`Integrations`、`OpenApi`、`ZjmfUpstream`、`Notification`、`Ticket` 等领域收敛。
- `app/Services/Integrations/Plugins/`：插件扫描、安装、配置、运行时注册和能力适配。
- `plugins/`：支付、实名、短信、邮件、上游服务器等插件实现目录。
- `plugins/servers/zjmf_finance/`：承载 ZJMF 财务数据面对接，以及旧密码兼容、账单恢复等 ZJMF 专属能力；兼容实现位于其 `lib/`，由插件 Provider 注册。
- `app/Constants/`：状态、枚举、业务常量。
- `app/Console/Commands/`：Artisan 命令，包括迁移、同步、VNC Relay、`app:serve`。

路由分工：

- `routes/api.php`：公开站点 V2 API，主要是 `/api/v2/site/*` 和 `/api/health`、`/api/ready`，以及工单上游回复回调 `/ticket_reply/sync`（独立签名校验）。
- `routes/v2-admin.php`：管理端 V2 API，走 `auth:sanctum` + `ensure.admin` + `permission:{code}`。
- `routes/v2-client.php`：用户端 V2 API，走 `auth:sanctum` + `ensure.client`，支付/实名/VNC token 等回调或公开入口有独立签名/限流。
- `routes/v2-open.php`：开放 API（`/api/v2/open/*`），API Key 认证（`api.key:{domain},{action}` 中间件，scope 授权 + IP 白名单）+ `throttle:open-api` 限流，供系统间对接与转售链调用。
- `routes/v2-zjmf-upstream.php`：ZJMF 上游协议入口（`/api/v2/zjmf/*`），供魔方财务把本系统作为上游服务商对接；`/zjmf_api_login` 换 JWT 后走 `zjmf.upstream` 中间件。
- `routes/console.php`：调度任务（心跳、队列消费、探针与周期清理）。
- `routes/web.php`：非 API 入口（安装向导、SEO 动态渲染、robots/sitemap）与静态兼容。

API 直接重构路由口径：

- 旧接口 `/api/admin/*`、`/api/client/*`、`/api/site/*` 已删除，不再注册或保留兼容层。
- 当前业务接口统一使用 `/api/v2/admin/*`、`/api/v2/client/*`、`/api/v2/site/*` 命名空间。
- v2 路由仍复用现有鉴权、权限码、业务 Service、插件边界和统一响应外层；变化集中在 FormRequest、Resource/Response DTO、字段投影、分页和子资源拆分。
- 具体任务、接口拆分和验收标准见 `docs/internal/designs/backend/direct-api-refactor.md`。

响应规范：

- 成功固定 `code = 0`。
- JSON 外层由 `App\Traits\ApiResponse` / `App\Support\ApiResponseBuilder` 生成。
- 分页结构放在 `data` 内：`list`、`total`、`page`、`page_size`。
- 校验失败统一 `42200`，字段错误在 `data.errors`。
- v2 新接口禁止继承旧 `per_page`、列表详情混用、宽 Resource 和深层聚合响应；默认 JSON 响应应控制在 `100KB` 以内。

关键业务约束：

- Controller 不直接写复杂业务，不直接调用第三方 `Http::*`。
- 第三方和上游调用走插件目录、`Services/Integrations/Plugins`、`Services/Upstream` 等专用层。
- `zjmf_finance_api` 是独立 provider key，禁止归一化为 `hosting_panel_api`。
- `payments` 表只记录真实第三方资金流入，不记录余额支付、手动开服、免费订单；禁止物理删除 Payment。
- 财务、订单、余额、返佣、开通、回调必须考虑事务、幂等和审计字段。

第三方插件化现状：

- 插件元数据和启用配置由 `integration_plugins`、`integration_plugin_configs` 承载。
- 插件按能力域放在 `backend/plugins/{domain}/{slug}/`，当前包含 `addons`、`captcha`、`certification`、`gateways`、`mail`、`servers`、`sms` 等域。
- 插件配置中的敏感字段进入加密存储，前端只展示是否已配置和脱敏预览。
- 支付、实名、短信、邮件、上游服务器能力由平台内部接口/manager 调用，不允许业务 Controller 直接依赖插件实现类。
- 上游供应商驱动统一走 `app/Services/Upstream/` 的 `UpstreamDriver` 契约与 `Provides*` 能力接口分层；`ProviderRegistry` 只从已启用的 upstream 域插件解析驱动。当前 provider key：`hosting_panel_api`（应用内 transport）、`zjmf_finance_api`（ZJMF 财务插件）、`tura_open_api`（TuraIDC 开放接口插件，纯自有协议转售链）。
- ZJMF 财务上游保持独立 `zjmf_finance_api` provider key，不得折叠为 `hosting_panel_api`。
- ZJMF 财务 adapter 必须显式声明平台可调用方法，不得恢复 `__call()` 动态转发。
- 本系统亦可作为上游被魔方财务对接：`app/Services/ZjmfUpstream/` + 路由 `/api/v2/zjmf`，协议参考 `docs/develop/integrations/zjmf-upstream-api.md`。

订单、账单、充值记录职责边界：

- `orders` 是购买契约，承载用户买了什么产品、配置、周期、数量和配置定价快照；`config_snapshot`、`config_pricing_snapshot` 只在订单详情展示。
- `invoices` 是结算凭证，承载应付、实付、账单状态、账单行项目和支付明细；账单详情不展示产品配置快照。
- `payments` 是第三方资金流入记录，只记录支付宝等外部渠道真实入账；余额支付、管理员手动开服、免费订单不产生 Payment。
- 三类记录通过 ID 互联，详情页只保留必要跳转或追溯引用，不内联不属于自身职责的冗余字段。
- 订单、账单、支付状态枚举统一来自 `shared/statusConfig.js`，前端状态展示优先复用共享状态能力。

## 3. 前端架构

### 3.1 `frontend-admin-v3`

- 定位：当前管理端。
- 技术：Vue 3、Vite、TypeScript、TDesign Vue Next、TDesign Icons Vue Next、Pinia、Less。
- 入口：`src/main.ts`、`src/permission.ts`、`src/router/`、`src/store/`。
- 页面：`src/pages/`，按业务域组织。
- API：`src/api/`。
- 样式：`src/style/`，沿用 TDesign/TDesign Starter token。
- 验证：`cd frontend-admin-v3 && pnpm run build`。

### 3.2 `frontend-user-v3-www`

- 定位：官网门户——首页、产品展示与购买、公告、帮助中心与法律条款页。登录注册与用户中心已迁至 `frontend-user-v4-console`（`src/pages/client-auth/` 与 `src/pages/client/`），本应用不再包含认证路由。
- 技术：Vue 3、Vite、Element Plus、Pinia、Sass。
- 入口：`src/main.js`、`src/app/`（bootstrap、http、router、runtime、stores）、`src/router/`。
- 页面：`src/pages/website`、`src/pages/common`。注意实现主体位于 `src/views/website`，`src/pages` 下多数 `index.vue` 只是指向 `views` 的路由转发壳（例如 `pages/website/products/index.vue` 仅 154 字节）。
- 领域逻辑：`src/domains/`（当前仅 `products`）。
- 样式：`src/assets/styles/`。
- SEO：官网公开页面（首页、产品、落地页、公告/帮助等）由后端 Laravel 动态渲染完整 HTML（读数据库站名/Logo/meta + 正文快照），前端 Nginx 将公开路径转发到后端 `/seo/www/{path}`；sitemap.xml / robots.txt 亦由后端动态生成。详见 `backend/app/Services/Site/SeoRenderService.php`。
  - 商品详情页的**规范地址是四段** `/products/{typeSlug}/{二级}/{三级}/{商品}`（与前端 `utils/productRoute.js` 的 `buildWebsiteProductPath` 同一口径，PHP 侧实现见 `backend/app/Support/Seo/ProductCanonicalPath.php`）；两段 `/products/{id}` 只作兼容入口，canonical 一律指向四段。sitemap、正文内链、canonical 都必须用同一个地址，否则同一商品会出现两个"自称规范"的入口。
  - Nginx 白名单必须跟着站点路由一起改：商品地址改成四段后白名单没跟上，四段地址会落到 SPA 回退、变成无 canonical 的裸壳（2026-12 收录掉光的直接原因）。未进白名单的路径由 `location /` 统一加 `X-Robots-Tag: noindex`，不允许以 200 裸壳冒充可索引页面。生产伪静态的仓库参考副本在 `deploy/nginx/idc.25y.cn.rewrite.conf`（真实生效文件在宝塔面板，两处同步改）。
- 验证：`cd frontend-user-v3-www && pnpm run build`，重构时追加 `pnpm run verify:refactor`。

### 3.3 `frontend-user-v4-console`

- 定位：新版用户控制台。
- 技术：Vue 3、Vite、TypeScript、TDesign Vue Next、TDesign Icons Vue Next、Pinia、Less。
- 入口：`src/main.ts`、`src/permission.ts`、`src/router/`、`src/store/`。
- 页面：`src/pages/client/`。
- 领域逻辑：`src/domains/`、`src/composables/`、`src/api/`。
- 共享组件：优先复用 `shared/user-v3` 与 `@turaidc/shared`。
- 验证：`cd frontend-user-v4-console && pnpm run build`，重构时追加 `pnpm run verify:refactor`。

### 3.4 `shared`

跨端共享包，当前承载：

- `status`：状态映射、状态标签。
- `runtime`：session、network、branding、route loading、HTTP runtime。
- `content`：Markdown/HTML 安全渲染。
- `user-v3`：用户控制台通用 TDesign 风格组件。

涉及状态文案、状态颜色、状态标签、控制台基础组件时，先查 `shared`。

## 4. 本地启动

```bash
cd backend
php artisan app:serve

pnpm run dev:admin-v3
pnpm run dev:user-v3-www
pnpm run dev:user-v4-console
```

不要使用 `php artisan serve` 替代 `app:serve`。

## 5. 生产运行

- 后端生产入口：PHP-FPM 指向 `backend/public`。
- 调度与队列：由宝塔每分钟 `php artisan schedule:run` 驱动三个常驻入口——`scheduler:heartbeat`（唯一时钟源，按 15 分钟槽位去重派发定时任务，不内联消费队列）、`queue:drain`（后台子进程消费队列，按 `provision`、业务组 `referral,notification,coupon,default`、定时组 `automation` 三个队列组分别建 Worker，drain 锁保证同一队列不并发）、`scheduler:liveness`（心跳存活探针）。另有每分钟的工单上传文件清理与每周的开放 API 用量日志清理。
- 队列分组由 `TURAIDC_PROVISION_QUEUES` / `TURAIDC_BUSINESS_QUEUES` / `TURAIDC_SCHEDULE_QUEUE` 配置；开通类任务 Worker 超时可达 1200 秒，错过的 15 分钟槽位默认不自动回放。
- VNC Relay：独立运行 `php artisan vnc:relay`，由宝塔守护或进程管理器自动重启，不由心跳任务拉起。
- 异步任务可能有 0-60 秒延迟。
- 前端分别构建后按站点静态发布：
  - `frontend-admin-v3/dist`
  - `frontend-user-v3-www/dist`
  - `frontend-user-v4-console/dist`
- 官网 SEO 渲染（容器部署下）：`frontends` 容器内 Nginx 将官网公开路径（`/`、`/products`、落地页、`/notices`、`/help` 及其详情、商品详情 `{两段|四段}`）转发到 `app` 容器的 `/seo/www/{path}`；Laravel 以 `http://frontends:8081/index.html`（或源码部署下 `file://` 本地路径）为模板组装完整 HTML。其余路径由 `location /` 回退到 SPA 壳并带 `X-Robots-Tag: noindex`。相关配置见 `config/idc.php → idc.seo` 与 `deploy/docker/frontends/nginx-default.conf`。

## 6. 数据库口径

- 表名和字段名使用 `snake_case`。
- 迁移只新增文件，不改历史迁移。
- 仓库存在历史激进迁移，禁止补跑。
- 真实表结构以实库 `information_schema` 为准；文档以 `docs/develop/database.md` 为摘要。

## 7. 文档与历史资产口径

- `docs/` 是长期开发、联调、部署和维护的记录系统。
- 阶段执行记录、审查快照、一次性审计报告和计划按 `docs/` 的分类维护；仍有效的规则应沉淀到对应真源。
- 历史旧系统解包目录、前端 zip 导入包、根目录 SQL dump、旧构建产物属于迁移/导入临时资产，确认无使用后应清理或移出仓库。

## 关联文档

- [后端工程规范](backend.md) / [前端项目规范](frontend.md)：两侧的工程约束细节。
- [使用者文档](../guide/index.md)：部署、调度与日常运营操作入口。
- [设计文档索引](../internal/designs/index.md)：架构与方案级决策记录。
