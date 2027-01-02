# 变更记录

> **AI 不要通读本文件**：203KB 的版本变更记录，只在需要「某功能是哪一版加的」或「起草新版本说明」时才查。
>
> 用法：`grep` 功能名、模块名或日期定位到对应版本小节，读那一节即可。
> 当前版本状态与待办看 [执行计划索引](execution-plans/README.md)，不要从变更记录推断现状。

本项目采用 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/) 格式，并遵循 [语义化版本](https://semver.org/lang/zh-CN/)。

## [v0.6.1] - 2027-01-02

v0.6.0 之后的累计发布（48 个提交）。主题是**管理端实例商品改绑与 TDesign 控制台修复**、**下游贡献补丁两批回流**（Hitmux LLC 公开补丁 16 个）、**商品展示价与支付后体验修正**、**安全基线与 CI 工程加固**，以及 **Docker 后端镜像补齐前端模板注册表** 的紧急修复。

### 新增

- **管理端实例商品改绑（本地改绑）**：新增 `PUT /api/v2/admin/users/{user}/services/{service}/product`，只修改服务关联的本地商品、金额与续费价快照（默认按目标商品当前计费周期价重建，其余周期按当前周期价折算、不套用商品各周期单标价，且会覆盖已有手工续费价；可关闭以保留原价），并同步上游服务绑定的商品绑定指针与 `provision_data` 里的上游商品标记；不修改实例名称、域名、状态、到期时间、计费周期与自动续费，不调用上游、不生成账单。仅允许同商品分组、同类型、周期订阅且上游接口/供应商一致的商品；支持 `expected_product_id` 乐观并发校验、同商品幂等与操作日志。

### 改进

- **商品展示价计入默认配置加价**：新增 `ProductDefaultConfigPriceResolver`，与前端默认配置 / 报价同一套计价；站点商品卡片、详情、摘要、聚合与 SEO 的 `pricing_entries` / `primary_price` 纳入默认配置加价（某商品月付 9.90 → 展示 12.90），`pricing` 与报价 `base_amount` 仍为基础价不变；站点商品查询补选 `pay_type`，避免免费 / 一次性商品被误加默认配置。
- **支付成功后自动跳转实例管理页**：两套控制台（TDesign / Arco）的余额、零元与网关轮询支付成功后会跳转 `/client/services/:id`；异步开通时从账单 / 订单取实例 ID 并退避轮询约 19 秒，超时给出提示并回到实例列表；充值等非商品账单不误跳。
- **账单支付页响应式布局**：TDesign 在 `<78rem` 切单列、摘要 / 支付卡上置、支付记录奇数项通栏；Arco 支付方式栅格自适应、余额抵扣层级与分隔、续费步骤序号补回、支付按钮 `aria-label`。
- **安全基线与供应链加固**（含 Hitmux 第二批公开补丁）：新增 fail-closed `SecretSigner` HMAC 签名原语与单测（纯新增，尚未接入业务）；`app:doctor --security` 运行时安全基线检查、静态安全架构检查规则、客户端租户 IDOR 矩阵 / 支付回调安全不变量 / Sanitizer 语料等不变量测试；Open API 写端点不受账户级 `require_*` 策略拦截的边界回归测试。`/api/ready` 增加每 IP 30 次 / 分钟的文件锁限流（`ThrottleReadiness`，超限 429、锁不可用 fail-closed 503），默认锁目录为系统临时目录下的 `turaidc-ready-<hash>`（可用 `HEALTH_READINESS_LIMITER_PATH` 覆盖）；安装时 `.env` 等敏感文件改为 0600 原子写入（`PrivateFileWriter`）；DemoPay 空密钥 fail-closed。新增 CodeQL 静态分析工作流（Actions 固定 40 位 SHA）与 Dependabot（5 个生态），`pnpm-workspace.yaml` 的 overrides 固定 cross-spawn、follow-redirects、source-map-js、decode-uri-component、brace-expansion、probe-image-size、@babel/runtime-corejs3 等间接依赖安全版本。
- **依赖与包体预算**：`laravel/framework` 安全升级 `v12.66.0 → v12.77.0`；依赖批次更新（vue 3.5.48、tdesign-icons-vue-next 0.4.12、@astrojs/sitemap 3.7.8、typescript-eslint 8.77.0、eslint-config-prettier 10.2.0、laravel/pint 1.33.0、docker/login-action v4、docker/build-push-action v7、actions/checkout v7、actions/upload-artifact v7、docker/metadata-action v6 等）。回滚 `qs` 6.17.2 升级并恢复依赖锁文件；因上游依赖更新实测管理端包体增长，将 total 预算微调至 9100KB（js 仍在 5400KB 内），随后 #165 因「修改商品」弹窗与四语言文案将 admin js 预算上调至 5440KB。

### 修复

- **控制台实例列表组合筛选丢条件、「已删除」状态未透出**：TDesign 控制台实例列表在选了「续费方式」后会把已选的「状态分类」丢掉，现在状态与续费方式各自独立下发（后端本就支持组合）；上游明确回报 Deleted 的已取消实例（魔方财务 / 魔方云）此前在列表与详情都显示「已取消」，现在按 `ServiceStatus::label()` 展示「已删除」，只做展示、不改变退款等业务放行口径。Arco 控制台此前已修复。
- **控制台 API 凭据权限目录缺自动化域、魔方财务对接状态误报**：TDesign 控制台「开放接口密钥」的权限矩阵只有 5 个基础域，无法授予后端已支持的批量任务、Webhook、通知、安全组与快照策略等 15 个自动化域；现在按后端 `ApiKeyService::SCOPE_DOMAINS` 补齐 20 域（只读域仅只读、只写域仅允许操作），已有密钥编辑可正确回显。魔方财务对接面板在凭据缺密码、已过期或 `login_url` 缺失/非法时不再显示正常的「已开启」状态，改为明确警示并保留重置密码/重试入口。
- **下游贡献包第一批回流（Hitmux LLC，Entity CLA 已签署）**：从基于 v0.5.4 的 54 个候选补丁中吸收 10 个高价值、可在 v0.6.0 干净应用的修复：人工混合支付记录剩余金额、财务流水发票上下文批量加载、余额幂等绑定调账方向、支付入账前要求交易参考号、六个运行时 bug（工单 user id/quote id、管理端日志 id 脱敏、空集合返回类型、DatabaseStatus env() 缓存安全、生产就绪 Redis 队列检查、AliPay 回调入口调用）、财务票据防串单并跳过已入账支付、代理折扣默认回退底价与成本率保护、渠道对账分块并避免 dry-run 回填、SEO 商品分类过滤空/隐藏分类与孤儿商品。作者提交与版权声明保留；`laravel/framework` 同步升级 `v12.66.0 → v12.77.0`（安全修复，composer install 已验证）。
- **下游贡献包第二批回流（Hitmux LLC）**：继续吸收 6 个公开补丁（`/api/ready` 限流与 `.env` 0600 原子写入、Open API 写端点边界回归测试、静态安全架构检查与运行时安全基线、`SecretSigner` 原语、CodeQL + Dependabot、pnpm 安全 overrides），详见「改进 / 安全基线与供应链加固」；同一来源的私密披露批次未纳入。
- **Docker 后端镜像缺少前端模板注册表**：v0.6.0 引入仓库根 `frontend-templates.json` 作为前端模板唯一注册表，但后端镜像只打包 `backend/`，容器内首页缓存预热（cron 报「缺少前端模板注册表：frontend-templates.json」）、站点配置与后台模板设置全部读不到；现在构建镜像时把注册表一并放进 `backend/` 根目录（运行时 `/var/www/backend/frontend-templates.json`），`FrontendTemplateRegistry` 优先读该副本、找不到再回落仓库根，兼容容器 `open_basedir` 仅放行 `backend/` 的限制。已更新到 v0.6.0 Docker 镜像的用户请升级到 v0.6.1 镜像。
- **v0.6.0 CI 基线修复**：修回分组直属商品计数回归，补齐快快弹性云 / 心跳 / 开通主机名 / 瑞云 / 电源重装 / VNC / 站点商品读等测试与站点报价服务、商品详情数据盘摘要 E2E 夹具；修正依赖锁文件与 `docs-web` workspace 不一致导致的 frozen-lockfile 失败，并清理已修复缺陷的 PHPStan 过期基线、统一测试 Pint 格式、修正实例密码测试正则的多余转义。

### 文档与工程

- 登记 Hitmux LLC Entity CLA 备案与两批贡献补丁回流记录，收口 CI 基线与贡献回流执行计划。
- 新增管理端「修改商品」e2e（同组候选、默认同步续费价、幂等 / 冲突、CDN 入口显隐等 9 条）、TDesign 实例列表与概览、开放接口密钥 20 域与魔方财务对接状态 e2e；两套控制台新增账单支付后跳转与响应式 e2e；后端新增注册表定位 / Docker 打包回归单测与多种安全不变量测试。

### 升级注意

- 本次无新增数据库迁移、无新增必填环境变量；可选新增 `MYSQLDUMP_PATH`（`mysqldump` 不在 PATH 时指定路径）与 `HEALTH_READINESS_LIMITER_PATH`（`/api/ready` 限流锁目录，默认系统临时目录）。常规升级执行 `composer install`、`pnpm install --frozen-lockfile`、全模板构建并清理 / 重建配置与路由缓存即可。
- **Docker 用户必须更新镜像**：v0.6.0 的后端镜像缺少 `frontend-templates.json`，表现为计划任务「首页缓存预热」失败并提示缺少注册表；拉取 v0.6.1 镜像后重建容器（`docker compose pull && docker compose up -d`）即可，无需手工拷文件。
- 源码 / 裸机部署请保留仓库根 `frontend-templates.json`（升级时不要只覆盖 `backend/` 目录）；管理端侧栏版本号在构建期从 `docs/internal/changelog.md` 最新版本小节注入，升级后需重新构建管理端才会显示 v0.6.1。
- 如从 v0.6.0 升级：`backend/composer.lock` 含 `laravel/framework v12.77.0` 安全升级，`pnpm-lock.yaml` 含依赖更新与安全 overrides，请同步安装；`/api/ready` 新增按 IP 限流，锁目录需要可写。


## [v0.6.0] - 2026-12-31

v0.5.4 之后的累计发布（84 个提交）。主题是**前端 UI 模板化与 Arco 控制台第二套模板**、**fork 非前端功能深度回流**（V10/local 原生供应商协议、自动续费与退款守卫、OpenAPI 自动化/文档/SDK/调试、控制台与开发者报告）、**快快弹性云插件**、**实例主机名与连接地址分离**，以及**金额联动、安全回跳与开放 API 可观测性加固**。

### 新增

- **前端 UI 模板化与 Arco 控制台第二套模板**：根 `frontend-templates.json` 成为「端 → 模板 → 源码目录/workspace/UI 库」唯一注册表，构建、部署、架构检查与后台选项统一读取。后台「站点设置 → 界面模板」维护 `basic.frontend_template_www` / `frontend_template_console`，选项由后端动态返回；`FrontendTemplateRuntimeService` 把 `frontend-runtime/<端>/current` 软链原子切到所选模板，对外 URL、路径与 SEO 不变，旧模板产物保留可随时切回；管理端固定 TDesign 不参与切换。`frontend-user-v4-console-arco` 作为控制台 Arco Design 模板，对齐 main 的 Passkey/2FA/社交绑定/个人中心概览/多 IP 服务列表/财务/工单能力，不含 AI 助手等 fork 私有功能。`deploy/build-frontends.sh` 全模板独立构建并发布到 `frontend-runtime/<端>/<模板>/`，产物校验确保同一运行产物不混装两套 UI 库。
- **魔方财务 V10 原生供应商协议**：新增入站供应商 17 条路由（认证、余额、原生目录、选配/报价/试加购、自动新购、余额支付、预约确认/释放/补偿、续费与 `financeV10` 回推），保留旧财务协议与 main 安全加固；默认购买关闭（`ZJMF_UPSTREAM_V10_PURCHASE_ENABLED=false`）。
- **魔方财务本地代理 `/local` 协议**：39 条路由的本地代理供应端切片，按对接用户授权商品，只读目录/多区域固定套餐/自定义数据盘/同价双网络/固定 NAT 导出；Phase2 真实新购/余额支付/预约补偿、续费、暂停恢复退订、电源控制、VNC/改密/保守单镜像重装/救援、NAT ACL/VPC 逻辑网络约束与只读监控逐步接入。默认购买/管理/控制开关全关；`ZJMF_UPSTREAM_LOCAL_VPC_ENABLED` 默认 false，须真实主控验收隔离后才可开启。
- **退款守卫与资金安全**：退款资源守卫全关联实例/软删/缺失/多实例/在途/PENDING 资源检查，账单/服务/订单全入口默认执行期锁内校验；独立上游删除证据表与精准放行；`service_refund_holds` 持久 hold、串行锁与人工释放命令；自动续费 P0/P1 修复（MySQL 5.7 pending 补偿、按剩余应付额扣款、服务行锁内复核授权/到期/状态、已履约旧账单误退修正）；管理端安全免费加时（仅 ACTIVE、本地自营、锁内 expected 到期校验、审计、不产生账单/上游调用）。
- **快快弹性云插件 `kuaikuai_ecs`**：Phase A 目录/托管导入/开通/控制/续费/到期映射，Phase B1 规格升级/实例安全组/快照与自动策略/字符串 host 管理兼容；升级人工对账 API（confirm-success/confirm-failed 权限审计）、失败升级可退款判定与高级 `purchase_lines` 目录投影。
- **开放 API 扩展**：开放 API 商品报价读接口（单件诊断、purchase-options、reference-prices、batch-quotes 与审计）、批处理任务与签名 Webhook、自动化终态记录保留清理、实例安全组与自动快照策略端点、调用报告/洞察/CSV 导出与开发者控制台自动化代理；API 文档五语言 SDK、发布/回滚/草稿清理、只读 Debug 票据与动态白名单；调用监控与审计可观测字段、429 `Retry-After` 与鉴权前限流审计、管理端/用户端监控面板。
- **其他新增**：BTR 短信插件、管理端批量关单、管理端手工状态订正与魔方云管理员回收、魔方迁移器增强与安全实名迁移命令、`mofang_cloud` 魔方云旧版适配修复（只读重连、VNC 独立密码、重装 OS 回显、未知开通只读复查）、固定 NAT `previous_nat` 自动可信备份。

### 改进

- **用户控制台 / 管理端**：个人中心概览化、多 IP 服务列表、实例详情直达原账单/退款、支付方式目录、零元发票可点击确认支付、工单富文本与附件、打印按钮、Passkey/2FA/社交绑定等 main 功能在 TDesign 与 Arco 两套模板保持一致。
- **官网/控制台体验**：登录回跳统一安全校验、优惠券代理资格统一、商品目录批量查询降内存、实例金额续费价联动、首页预热默认 8 组、实例主机名显示 `domain` 与连接地址分离并清理历史脏值。
- **工程与运维**：Docker 后端镜像 composer 下载回落官方 Packagist（保留 lock 校验）；`check_architecture` 按模板注册表检查 UI 框架不混用并按端校验 e2e；构建/部署/校验脚本去除模板目录硬编码；新增模板注册表与构建配置单测、后台模板设置 E2E。

### 修复

- **资金与履约**：自动续费并发/授权/幂等回归、续费账单恢复、下游状态回推持久化重试与事件有序、魔方云旧主控成功回执兼容、魔方上游 `second_verify`/已付未履约回执不再假报成功、上游异步激活后补完成订单投影、固定配置默认值与镜像名解析、退款资源守卫与并发开通互斥。
- **安全与边界**：第三方支付回调商户号缺失/签名字段含 `&`/`=` 拒绝；下游回推地址禁止内网/回环/保留地址；自定义面板与端口转发越权修复；魔方云 Legacy 快照越权与 `disk_id` 归属校验；上游 JWT 必须带 `exp`；`console-area/asset` 禁止跨主机重定向；区间配置项整数溢出保护；`free` 周期仅放行免费领取商品。
- **控制台与实例**：重装后密码/端口/连接地址不再被空值覆盖、实例连接地址优先独立 IP、顶栏语言切换取 `dropdownItem.value`、免费加时与续费并发覆盖修正、开通失败不回显上游原始响应改为脱敏摘要日志。
- **其他**：手机端商品卡片试用角标/费用明细/折扣说明布局修复、试用按小时单位与折后价展示、上游试用台数极大值归一、独立 IP 实例不再显示端口转发、优惠券商品树/代理资格统一、实例密码生成规则统一。

### 文档与工程

- 更新 `docs/develop/frontend.md`（1.1 模板注册表与 5.1 Arco 模板）、`AGENTS.md`、`WORKING_RULES.md`、脚本说明与执行计划索引；新增 `frontend-ui-templates-2026-12-31.md` 等完成态计划并记录生产部署/回滚证据。
- 新增 `frontend_templates.test.mjs`、`build_frontends.test.mjs`、`FrontendTemplateSettingsTest.php`、`frontend-template-settings.spec.ts` 等回归；Arco 模板纳入根 lint/typecheck/verify 门禁。

### 升级注意

- 本次新增 8 个数据库迁移（开放 API 可观测字段/outcome、V10 local VPC/控制请求、OpenAPI 自动化、API 文档、退款删除证据、退款 hold），部署前请先备份数据库并按常规执行 `php artisan migrate --force`。
- 生产 Nginx 的 www / console root 指向 `frontend-runtime/<端>/current`（原各应用 `dist` 备份保留）；升级后先运行 `bash deploy/build-frontends.sh`，再确认后台「站点设置 → 界面模板」选择与 `php artisan frontend:templates:sync` 一致。
- 新增 V10/local 自动购买、管理、控制、VPC 开关默认全部关闭；未完成真实主控/供应商实机验收前请保持关闭。`kuaikuai_ecs`、BTR 等插件需按需安装配置。
- 本次无数据订正；如从 v0.5.4 直接升级，请按仓库常规执行 `composer install`、`pnpm install --frozen-lockfile` 与前端全模板构建。

## [v0.5.4] - 2026-12-25

v0.5.3 之后的累计发布（68 个提交）。主题是**用户侧通行密钥与账号安全**、**SEO（分类浏览页服务端渲染、四段商品地址、IndexNow 主动提交）**、**控制台个人中心概览化与 Markdown 编辑器**、**商品试用与结算链路修复**、**魔方上游续费与到期巡检修正**，以及**支付 / 回调 / 下推安全加固**、**Docker 后端镜像构建修复**。

### 新增

- **用户侧通行密钥（Passkey）**：控制台登录页新增「用通行密钥登录」，安全设置页可查看 / 添加 / 删除已绑定密钥；后端新增客户端 Passkey 接口（列表、注册挑战与注册、删除、登录挑战与登录），与管理端共用 `WebAuthnService`；断言通过即签发会话（不叠加 TOTP），失败按 WebAuthn 原因给可执行中文。修复客户端登录挑战读取不存在的 `users.username` 导致 500。
- **SEO：分类浏览页服务端渲染与商品四段地址统一**：`/products/{类型}`、`/{类型}/{二级}`、`/{类型}/{二级}/{三级}` 按分组数据服务端渲染面包屑、子分类与商品清单，仅含有在售商品的分组进入 sitemap；商品 canonical、sitemap 与站内链接统一为四段 `/products/{类型}/{二级}/{三级}/{商品}`（此前白名单只放行两段，762 条商品 sitemap 都指向无 canonical 的 SPA 空壳）；nginx 将 `/products` 全量交后端，旧两段 / 三段地址兼容，未识别形态落 404，SPA 回退补 `X-Robots-Tag: noindex`；分类链优先于商品解析，避免分组 ID 与商品 ID 相撞。
- **SEO 插件（IndexNow）**：新增 `backend/plugins/addons/seo` 插件，按心跳把最近变更的地址增量提交给 IndexNow（Bing / Yandex 等）；提交地址与 sitemap 共用 `SeoRenderService` 同一真源，插件不能注册路由，密钥文件由核心 `/seo/indexnow-key.txt` 提供（未安装 / 未启用 / 无密钥 404）；配置启用开关、密钥、提交接口、单批上限与每次增量上限。
- **控制台个人中心 / 安全 / 提醒页面概览化**：资料页改为「左表单 + 右账号概览」两列（窄屏收单列），概览卡承载头像、昵称、已注册天数、账号 ID（可复制）、注册时间、余额、实名状态、代理分组、最近登录、登录 IP、会员等级；安全页与提醒页也补上开启项计数与进度条；顺带修 ISO 日期解析失败原样吐回 ISO 字符串。
- **公告与帮助正文 Markdown 工具栏与实时预览**：支持 H2/H3、加粗、斜体、无序 / 有序列表、引用、链接、图片、分隔线，按 DOM 选区改写并回填光标（行首前缀再点一次取消）；预览复用线上同一份 `createMarkdownRenderer` 并动态导入不进首屏，补回被全局 reset 清掉的列表符号；补「按 Markdown 解析」提示、窄屏工具栏横向滚动与单列表单项溢出修复。
- **卡片式配置页费用明细抽屉与商品介绍同源**：卡片式手机端底栏新增「费用明细」入口（抽屉表格展示商品 + 各配置项 + 总价），与列表式移动端共用同一组件；卡片式与列表式商品介绍共用 `ProductDescriptionBlock`，都渲染商品自己的 `description_html`，无描述才回落原兜底文案。

- **第三方登录「信任已验证邮箱」开关（`oauth_providers.email_claim_enabled`，默认关闭）**：只有该服务商显式开启，且上游声明 `email_verified=true`，才允许按邮箱认领同邮箱的本地账号 / 自动注册；关闭时未绑定的第三方身份一律走注册表单（已验证邮箱也不认领、不自动建号）。已有绑定仍按 `social_uid` 登录不受影响。管理端第三方登录配置抽屉新增开关与说明（四语言）。

### 改进

- **用户控制台主机名与实例 ID 同级展示**：主机名是实例的主唯一标识（客户对上游报障报的就是它）。实例概览「基本信息」卡在实例 ID 旁新增主机名（加粗 + 可复制）；登录凭据卡里原标「主机名」的那项实际是连接地址（IP / 域名），标签改为「连接地址」不再混淆概念；实例列表的卡片与表格在 ID 徽标旁并排展示主机名徽标（同规格、超长省略），列表接口新增下发 `domain`。

- **后台侧栏版本号跟随变更记录**：版本号真源改为 `docs/internal/changelog.md` 的最新版本小节，构建期注入（后台侧栏不再读停留在旧版本的 `package.json`）；三个业务前端 `package.json` 的版本兜底同步到当前版本；系统名与版本号之间补不换行空格。
- **后端业务消息英文补齐**：补齐后台业务错误消息英文词表并修复翻译生成器对子类的盲区，英文用户看到的业务异常不再回落中文。

### 修复

- **到期巡检每天 02:00 崩溃，续费后到期服务的暂停通知与终止阶段从不执行**：`ServiceLifecycleAutomationService::sendSuspendNotifications()` 声明返回 `int`，但局部 `$count` 从未初始化；没有待通知服务时闭包不执行、`return $count` 返回 `null` 触发 `TypeError`。`suspendExpiredServices()` 已在崩溃前跑完，所以「到期暂停」看起来正常；但同一 `handle()` 里的暂停通知与超期终止永远不执行（生产 `schedule_run_logs` 从 2026-11-26 起每天 02:xx 都是 `failed`）。补 `$count = 0` 与两条回归用例（无暂停服务返回 0；有暂停服务计数并落 `automation_logs`）。
- **魔方上游续费把「支付失败」当成功，用户付了钱到期时间没动**：真实魔方 `/check_order` 已付回 `status=1000 支付成功`，未付回 `status=1001 支付失败`；插件却把 1000/1001 都当已付。供应商余额不足时 `/pay` 没扣款、上游回了 1001，本地仍记为续费成功（`renew_fulfillment_status=succeeded`），到期时间照抄未变的 `nextduedate`，也不重试、不告警。现在只有 1000（或带 `data.invoices.status=paid` 字符串状态）才算已付，1001 按未付走 pending / 恢复重试 / 失败告警链路。补 `ZjmfRenewAndStatusServiceTest` 回归用例并更正 `ZjmfUpstreamInvoiceStatusTest`。
- **商品目录拖动排序松手不保存、换位没有动画**：实时让位后指针往往停在「被拖行自身」或展开的子行上，旧 drop 处理器要求目标必须是另一个同层兄弟而直接返回，浏览器有时也不再派发 drop——预览看似生效，松手却不发请求，刷新就还原。现在分类树（二级 / 三级）、一级分组条、商品卡片与列表式表格整行都按当前预览顺序提交：drop 落在宿主内或在宿主内触发 dragend（Chromium 不派发 drop 的兜底）都提交，拖出宿主才还原；拖二级分组经过别组展开的三级子行时按所属二级分组落位，表格整行都能作为落点（此前只有 name 单元格响应）。FLIP 动画改为等 Vue DOM 更新（nextTick）后再量落位、用 Web Animations 播反向位移，补齐一级分组与表格行的 `data-flip-id`，四处实时让位都可见换位滑动；取消拖拽还原同样走动画。新增 `product-catalog-drag-sort.spec.ts` 覆盖慢拖提交、刷新后保持、动画触发与取消还原。
- **上游 JWT 不再接受没有 `exp` 的令牌**：`UpstreamJwt::decode()` 原来只在 `exp` 存在时检查有效期，缺 `exp` 的令牌（即便签名正确）也会被当作有效、永久不过期。现在 `exp` 必须存在且为可解析的时间戳、`nbf` 非法同样拒绝；签发端本来就总是写 `exp`（30 天），正常令牌不受影响。补 `UpstreamJwtTest`。
- **支付宝当面付通知验签也拒绝含 `&` / `=` 或数组的可签名字段**：`AlipayClient::verifyNotify()` 的待签名串是 `urldecode(http_build_query($params))`，键或值含 `&` / `=` 就能让同一串签名被重新切分（同平台另一商户的合法回调可被改写成指向本站账单），数组/对象不被签名串覆盖却被下游当标量读。补上与易支付/GorixPay 同一道 `hasAmbiguousSignedField()` 护栏与回归测试。
- **`console-area/asset` 不再让上游 302 把回源请求带走**：原来 `file_get_contents` 用 `follow_location=1` 自动跟最多 3 跳——上游只要对某个资源回 302 到内网地址就被代理过去。现在关闭自动跳转，改为手动跟同主机重定向，每跳都校验 scheme 仍为 http/https 且主机仍是同一供应商根域（拒绝跨域、回环、元数据地址、协议相对地址与非法 scheme），超过 3 跳同样拒绝。
- **区间配置项极端值不再整数溢出**：无上限档位 + step=1 时，用户提交的 `PHP_INT_MAX` 会让 `ceil($value / $rangeStep)` 的浮点转 int 溢出成负数、总价变负。新增 `guardChargeSteps()`，步数非有限或超过 int 上限直接抛「配置项数量过大，超出可选范围」，不再靠下游总价检查兜底。
- **部署脚本 `deploy/build-frontends.sh` 的 API 基址校验改为扫描全部 JS**：管理端请求模块被拆进 store/settings 等异步 chunk，只扫入口 chunk 会误报「无」并以非零退出（上次部署实际遇到）；现在汇总 `dist/assets/**/*.js` 的全部 /api 域名，必须恰好等于期望的 `VITE_API_BASE_URL`。

- **余额支付的账单完全退不了款（提示「未找到可退款的支付记录」）**：余额扣款走 `account_transactions` 不产生 `payments` 记录，而退款可用性判定把「无第三方支付单」直接当成不可退款——`can_balance` 与 `can_original` 一起为 false。实际上 `PaymentService::refundInvoiceToBalance()` 只校验账单状态与用户归属，不依赖 payment。修复三处：① 无第三方支付单时按余额支付放行 `can_balance` 并给出原路退款不可用的原因；② 账单详情接口补返回 `refund_actions`（此前只有列表项有）；③ 前端 `normalizeInvoiceDetail()` 白名单漏了 `refund_actions`、退款弹窗自己按 `gateway === 'alipay'` 猜，改为读后端判定并展示原因。生产验证（`INV202612171944043199`：先充值 13 元再用余额付 20 元）：`can_balance=true`、原路退款禁用并提示「该账单以余额支付，没有第三方交易可原路退回」。
- **手机端配置页底部留白不足，固定费用栏盖住最后一行**：`.pd-page` 的 `padding-bottom: 108px` 是折扣说明行加入**之前**的高度——折扣行把固定费用栏撑高约 30px，页面滚到底时「购买数量」最后一行被底栏盖住（真机反馈截图）。留白提到 150px；360px 视口量化验证：最后一行 bottom=607px < 底栏顶 629px，不再重叠。
- **手机端费用合计行窄屏适配**：真机（支付宝内嵌 WebView ~360px）反馈三个问题一次修——① 价格行「¥30.00 /半年付」的周期后缀在窄屏被挤成单字竖排，去掉（meta 行已有周期名，不丢信息）；② 价格行 9折 与折扣说明行 9折 重复展示，说明行只保留折扣来源；③ 划线原价与折扣标签加 `white-space: nowrap`，宁可省略也不单字竖排。360px 视口截图验证：合计行、折扣说明、meta 三行结构清晰无折行。
- **卡片试用角标显示折后价**：同一张卡主周期显示「¥4.50 9折」，试用角标却显示原价——同一套用户层级折扣两个口径，客户会以为试用要多花钱。卡片资源 trial 块新增 `discounted_price`（与主周期同一折扣率计算，无折扣 = 与 price 相同）；前端 `trialAmount` 优先折后价。生产实测角标显示「试用 6 小时 · ¥0.45」。
- **手机端配置页折扣说明独立成行**：费用合计行塞了原价/折扣标签/折后价/「客户折扣 9折」四个元素，390px 下折行错位。折扣说明挪到价格下方独立一行（橙色 11px），meta 行保留库存/周期/地区/优惠券入口；顺带修「客户折扣（）」空括号——未登录无分组名时改用无参文案（四语言补 `customerDiscountPlain` / `agentDiscountPlain`）。
- **报价接口对试用周期返回 0.00**：`SiteProductQuoteService::findSaleProductForQuote()` 的限列 select 漏了 `trial_*` 与 `pay_type`——报价链路读 `trialPrice()` / `hasTrial()` 时属性不存在静默读到 0，配置页选中试用后合计显示 ¥0.00（生产实测 2630，截图确认）。select 补齐（走 `optionalSelectColumns` 过滤）。
- **配置页默认激活试用**：试用条目排在 `pricing_entries` 最前，`initProductDefaults` 直接取 `[0]` 导致一进页面就选中试用。改为默认选第一个常规周期（月付等）；仅当商品只有试用周期（或 free）时才选中它。截图确认默认态为「月付 ¥8.00 / 合计 ¥7.20」。
- **手机端商品卡片试用角标与价格 / 购买按钮挤同一行**：价格与角标包进 `product-card-pricing` 纵向容器，角标独占一行贴在价格下方（390px 视口截图确认）。
- **上游「每人试用台数」极大值撑爆 int 列，整批试用同步失败**：NM（CNMCDN）供应商的 22 个 CDN 商品上游 `pay_ontrial_status=1`、`pay_ontrial_num=9999999999`（魔方用极大值表达「不限」），原样透传落库触发 `SQLSTATE[22003] 1264 Out of range for products.trial_max_per_user`（int，管理端校验上限 1000），首个商品就抛错、整批同步中断——表现正是「上游开了试用但本地一直同步不下来」，22 个里只有早期偶然成功的 1 个落了库。新增 `ProductSyncService::normalizeImportedTrialMaxPerUser()`：语义与本地一致（-1 不限 / 0 不允许 / 1..上限 每人上限），超上限一律归一为 -1，上限常量 `TRIAL_MAX_PER_USER_CAP=1000` 与管理端校验对齐。生产实测：CNMCDN 全部 28 个商品一次同步成功（22 个开试用、6 个上游本就没开的保持关闭），台数全部归一为 -1。
- **按小时卖的试用被显示成「试用 N 天」**：`pricing_entries` 的 ontrial 条目 label 写死 `sprintf('试用 %d 天')`，前端合计区与卡片角标也只用「试用 {days} 天」——而上游按小时卖试用（生产实测 CNMCDN 全是「6 小时 ¥0.50」），客户看到「试用 6 天」实际只有 6 小时。后端按 `trial_cycle_type` 选单位（小时/天）并额外下发 `trial_cycle_type` 与 `trial_unit_label`；前端 `productPrice.js` 与购买页合计区按 `trial.cycle_type` 分支到 `trialBadgeHour` / `trialBadgeDay` 两个键（四语言补齐）。
- **独立 IP 实例不再显示端口转发面板**：上游按供应商级下发模块列表，里面带 NAT 转发模块，导致独立 IP 商品（生产实例 `ser111608170755`）的控制台也出现「端口转发」——独立 IP 直接 `IP:端口` 访问，端口转发是共享 IP 产品的补充手段。判定抽成 `ServiceConsoleAreaService::resolveNatSupported(moduleDeclaresNat, dedicatedIp)`（空 / `--` / `0.0.0.0` 视为未分配），具独立 IP 时关闭该能力。生产实测：实例 3993（独立 IP）`nat_supported=false`，实例 4094（共享 IP）仍为 `true`，未误伤。
- **试用被导入成 0 元（「试用 3 天 ¥0.00」→ 0 元账单无入口支付）**：上游 `ontrial=-1` 表示未配置试用价，但 `ZjmfCatalogService::extractTrialFromResponse()` 以「`ontrial >= 0` 才算有效」判断，未配置时仍回落默认 `0.00`，`ProductSyncService::buildImportedTrialPayload()` 再把它写成 `trial_enabled=1, trial_price=0.00`。全站 23 个试用商品只有商品 2049（上游 904 `pay_ontrial_status=0, ontrial=-1.00`）是这样。修复：上游未配置试用价（`ontrial<=0`）不导试用；`Product::hasTrial()` 要求 `trial_price > 0`；`quote()` 拒绝未开放试用的试用周期；后台开启试用时 `trial_price` 必填且 `> 0`（关闭试用时可不传）。生产订正：商品 2049 关闭试用，待付的 0 元试用账单 `INV202612232034326855`（用户确认非站点零元售卖）取消。
- **重装系统后密码 / 端口 / 连接地址有概率一起变 `-`**：状态同步把上游 `host` 规范化成定长结构（缺失字段补成 `''`/`0`/`[]`），随后 `syncServiceSnapshot()` 这些空默认值直接覆盖本地 `connection_secret` 与 `provision_data`，下次完整详情同步才恢复；上游那段时间本身是正常的。修复：新增 `ServiceHostname::mergeConnection()`（自定义主机名 → 独立 IP → 缓存主机名 → 展示域名；用户名 / 密码 / 端口 / 内网 IP 空值保留本地缓存，掩码密码同样回落缓存），`ServiceStatusSyncService` 与 `ServiceDetailService::syncServiceFromRemote` 共用；`ServiceTransformService::transformDetail` 同样只以非空上游值覆盖。
- **实例控台的「连接地址」显示实例主机名（`ser955666174`）而不是 IP**：`ServiceHostname::resolveConnectionHostname()` 之前优先取 `resolveDisplayDomain()`（custom_hostname → `host.domain` → `service.domain` → `requested_host`），把实例标识当连接地址。改为优先独立 IP（上游 `dedicatedip` 或本地 `dedicated_ip`）；有自定义主机名仍优先。
- **顶栏语言切换无效（设置抽屉里的切换正常）**：TDesign `t-dropdown` 的 `click` 回调给的是选项对象 `{ value, content, ... }`，管理端 / 控制台 Header 直接 `String(dropdownItem)` 得到 `[object Object]`，`changeLocale()` 不匹配任何 locale；设置抽屉用的是 radio 字符串因此正常。两端 Header 统一取 `dropdownItem.value`。
- **0 元账单没有可点的支付入口**：前端对 `payable_amount<=0` 只下发 `free` 一种方式且渲染成禁用的「零元账单无需操作」按钮；后端只在清理任务里批量收口 0 元账单（生产 `order-cleanup` 配成每日 03:30，而非每 15 分钟），5 分钟支付窗口过期时还会被当超时未付取消。修复：前端 `free` 按钮改为可点的「确认支付（零元账单）」并调用 `pay/balance`（后端 0 元收口）；客户端下单后在 `ClientInvoicePaymentWorkflowService::create` 当场收口 0 元账单；`CheckoutService::cancelExpiredUnpaidInvoice()` 对 0 元账单改走收口而非取消。
- **试用名额不计未付账单**：`CheckoutService::assertTrialQualification()` 只统计已建服务，用户可连下多张待付试用单（每张都「还没占名额」），支付后拿到多台试用机。现在把同商品 `billing_cycle=ontrial` 且 `status in (unpaid, overdue)` 的账单也计入名额；支付窗口过期取消后自然释放。
- **魔方云（Legacy）改配的 `disk_id` 未校验归属**：`LegacyCloudOperations::resizeOrCreateDataDisk()` 直接 `PUT /disks/{id}`，上游只看磁盘 ID 不校验实例归属，可扩容别人的磁盘。现在指定 `disk_id` 时必须在本实例 `GET /clouds/{id}` 的 `disk[]` 里，否则抛「磁盘不属于该实例」，不发出写请求。
- **作为上游时 `pricing` 行的试用价永远是 -1**：`ZjmfUpstream\ProductService::toPricing()` 把 `ontrial` 当普通周期价取 `priceForCycle()`，本地 `pricing` 无该键 → 下游 `extractTrialFromResponse()` 读到 `<0` → 下游判定未配置试用价、无法试用。现在按 `hasTrial()` 上报 `ontrial = trialPrice()`（否则 -1），`ontrialfee` 恒为 0（不把全局 `setup_fee` 加到免费试用上）。

- **付费商品可用 `free` 周期 0 元下单**：`free` 周期只放行 `pay_type=free` 的免费领取商品；`HandlesOrderCalculation::quote()` 与 `CheckoutService::create()` 事务内双处拦截；站点、开放 API、魔方协议与管理端代客下单共用该链路。
- **第三方支付回调商户号缺失放行 / 签名串可被重新切分**：通用回调 `app_id` / `mch_id` / `pid` 缺失、空白或数组一律拒绝，缺失与不匹配分开记日志；易支付 / GorixPay 验签前拒绝含 `&` / `=` 的签名字段，出站 `name` 字段替换 `&` / `=` 避免合法回调被误拒；验签同时拒绝数组与对象形式的签名字段。
- **魔方云（Legacy）快照越权**：删除 / 回滚快照、指定磁盘创建快照前先比对当前实例自己的快照 / 磁盘列表，列表拉取失败按「不属于」处理。
- **下游回推地址可指向内网 / 回环 / 保留地址**：新增 `PublicHttpUrl::assertPublicTarget()`，三处下游地址写入入口与发送出口都校验 http(s) 与 IP 段（私网、回环、保留、CGNAT、文档段、IPv4-mapped 等），关闭自动重定向，防止任意注册用户经 302 探测内网；默认拒绝内网，仅 `ZJMF_UPSTREAM_DOWNSTREAM_ALLOWED_HOSTS` 可显式放行。
- **自定义面板与端口转发越权**：自定义面板禁止回发内置安全组与端口转发动作；删除端口转发前先校验规则归属当前实例，防止跨实例操作。

- **Docker 后端镜像构建长期失败（腾讯云 Composer 镜像 HTTP 567）**：`composer.lock` 的 dist 下载地址全部指向 `mirrors.cloud.tencent.com/repository/composer/...`，GitHub Actions 出口下载这些 zip 全部返回 HTTP/2 567，`deploy/docker/backend/Dockerfile` 的 `composer install` 退出码 100；后端镜像从 12 月下旬起持续构建失败（前端镜像正常）。现在 Dockerfile 先按 lock 原地址安装，任一包下载失败就切回官方 Packagist，用 `composer update --lock` 仅刷新下载地址（0 installs / 0 updates / 0 removals）后再安装；由于 lock 条目没有 `source`，更新前保存原 lock 并在更新后校验全部 122 条的分组 / 名称 / 版本 / `dist.reference`，不一致立即停止构建，校验后删掉临时备份。国内本地构建仍优先走腾讯镜像。

## [未发布]

## [v0.5.3] - 2026-12-17

v0.5.2 之后的累计发布（79 个提交）。主题是**魔方商品编辑「必须做」11 项对齐**（单账户限购与计数规则、密码生成规则、主机名字符集、开通方式四档、配置项折扣豁免、多件购买、每周期独立初装费、付款类型、子项初装费与系数、商品级推介佣金、配置项联动）、**商品试用**（配置 / 展示 / 下单 / 上游透传与资格四项）、**管理员 Passkey 与账号安全入口**，以及 **选购与内容页体验修正**（返回选购页过渡帧、内容页宽屏留白、阅读数去重、开发态语言包加载、结构化数据语言）。

### 新增

- **配置项联动（对齐魔方商品编辑的「配置项联动」）**：`config_options[]` 支持 `depends_on = {field, values[]}`——仅当依赖项取值落在 `values` 内时该配置项才可选。后端在报价与下单两条入口校验（不满足抛出业务异常，不静默丢弃以免账单口径错误）；站点详情接口下发 `depends_on`（白名单归一）；管理端配置项弹窗新增「联动依赖字段 / 允许的取值」两项；购买页对依赖不满足的配置项置灰并显示「需先选择 XX」提示。
- **商品级推介佣金率（对齐魔方商品编辑的「推介佣金」）**：商品新增 `referral_reward_rate`（百分比，NULL = 跟随会员等级/全局费率）。佣金结算（账单与订单两条链路）先取商品级费率、未配置才回落等级费率；管理端商品编辑的付款类型块可填「推荐佣金率」（0-100，留空跟随等级）。站点接口不下发该字段——佣金率是商家成本信息，不暴露给前台。
- **配置项子项初装费与系数（对齐魔方子项 setup_fee / coefficient）**：`config_options[].sub[]` 支持 `coefficient`（默认 1，作用于子项周期价与范围型档位步价）与 `setup_fee`（该子项被选中时的一次性初装费，汇总进设置费，不乘系数、不参与折扣基数）。管理端配置项弹窗的子项表新增「初装费」「系数」两列（留空不写键，旧结构不受影响）；计价链路（quote、账单、快照）自动带上两项。
- **商品付款类型（对齐魔方 pay_type）**：商品新增 `pay_type` 列（recurring/free/onetime/day/hour，默认 recurring），决定购买页的周期按钮形态。`free` 免费领取：单条 free 周期、0 元、不计配置项与设置费，走既有零元账单直接收口链路；`onetime` 一次性买断：单条 one_time 周期，价格取 `pricing.one_time`；管理端编辑页「付款类型」下拉可切换并回填。`day`/`hour` 枚举与校验已就绪，到期推进与续费语义待产品确认，购买页暂不开放。
- **商品试用（配置 / 展示 / 下单 / 上游透传）**：商品新增 `trial_enabled` / `trial_days` / `trial_price` / `trial_once_per_user` 四个列，后台编辑页「详情」分区多了试用块（开关、天数、试用价、每人限一次）。站点详情与卡片接口下发 `trial` 块，`pricing_entries` 追加 `cycle=ontrial` 条目（金额=试用价、设置费恒 0），所以购买页周期里自动出现「试用 N 天」，卡片显示「试用 N 天 · ¥X」角标；选中试用周期时合计区显示「试用 N 天 ¥0.00」而不是「¥0.00 / 月」。
- **试用下单与履约**：试用周期报价只收试用价（不计配置项价格与设置费），0 元试用单走既有的「零元账单直接收口」链路结算并开通；服务记为 `billing_cycle=ontrial`、`expires_at=now+trial_days`、`auto_renew=0`（不进续费白名单，试用到期由既有的到期暂停/终止巡检接管）。「每人限一次」在结算前校验，未开放试用商品的试用单直接拒绝。
- **试用资格（对齐魔方 pay_type 的试用四项）**：新增 `trial_cycle_type`（日/小时）、`trial_max_per_user`（每人最多试用台数，0=不允许、-1=不限）、`trial_num_rule`（只统计已开通状态）、`trial_conditions`（`email` / `phone` / `wechat` / `realname` 四项资格）。后台编辑页试用块可配时长单位、每人台数、统计口径与试用资格（需实名/需绑手机/需填邮箱/需绑微信）；下单时按魔方同口径校验，提示文案为「试用需要实名认证、手机验证」，不满足直接拦住。
- **同步上游带试用**：目录树的「同步上游」勾选「同步价格」时，试用配置（开关/时长/单位/试用价/每人台数/资格条件）随上游 catalog 的 `ontrial_*` 一起更新——上游开了试用本地跟着开、上游关了本地不再白送；此前试用只在首次批量对接时落库，上游调整后同步按钮不会更新它。
- **试用上游对接**：上游 catalog（魔方财务 `api/product/proList` 口径）的 `ontrial` / `ontrial_cycle` / `ontrial_cycle_type` / `ontrial_price` / `ontrial_max_per_user` / `ontrial_conditions` 会被归一并在批量对接商品时落到本地 `trial_*`（时长保留日/小时单位）；我们作为上游时 `pay_type` 合成 `pay_ontrial_status` / `cycle` / `cycle_type` / `num` / `num_rule` / `condition` 六项、`cart/ontrialmax` 返回真实 `ontrial`，下游魔方财务能直接识别并执行同样的资格校验。

### 新增

- **管理员 Passkey（WebAuthn）**：管理端支持用设备生物识别（触控 ID / Windows Hello）或 USB 安全密钥免密登录，也支持在个人中心绑定多台设备。新增 `webauthn_credentials` 表（`user_type` + `user_id` 归属，唯一索引建在凭证 ID 的 sha256 上以避开 MySQL 5.7 索引长度上限）与 `WebAuthnService`（注册挑战 / attestation 校验 / 登录挑战 / assertion 校验，challenge 一次性、5 分钟过期；账号不存在与未绑定 Passkey 返回同一错误，不给账号探测留信号）。依赖 `lbuchs/WebAuthn`（MIT，纯 PHP，CBOR/COSE/签名校验交给成熟库）。Passkey 断言通过即视为完整认证（持有私钥 + 用户验证本身就是强因子），走与密码登录相同的收尾（last_login / 角色同步 / 登录审计 / token 签发），不叠加 TOTP 第二步——两条登录路径并存。接口：`GET /v2/admin/auth/passkey`（列表）、`POST register/options`、`POST register`、`DELETE /{credential}`（登录态、不挂权限），`POST /v2/admin/auth/passkey/login/options` 与 `/login`（免鉴权 + 限流）。
- **个人中心的账号安全冗余入口**：`/user/index` 个人中心新增「账号安全」卡片——两步验证状态与设置入口、Passkey 列表 / 添加 / 删除都在页面上，不再只有右上角菜单一条路；登录页同时提供「用 Passkey 登录」。浏览器侧新增 `utils/webauthn.ts`（base64url 与 ArrayBuffer 互转、能力探测）。rpId 取发起认证页面的 Origin 域名而不是 API 域名——管理端与 API 不同域时按 API 域名下发会被浏览器直接拒绝。

### 改进

- **「同步上游描述」入口合并进「同步上游」弹窗**：商品目录的分组菜单、商品行菜单与批量条此前各有「同步上游描述」一键入口，与「同步上游」弹窗里的「同步描述」勾选重复。现在三处统一走「同步上游」弹窗（默认全选，直接确认即等价于旧的一键描述同步 + 价格 + 配置），批量条入口按勾选的商品集合提交（`scope_type=products`）。
- **「同步试用」成为独立勾选**：试用同步此前藏在「同步价格」里，界面上看不出来。弹窗新增第四个勾选「同步试用」（默认勾选），后端 `sync_trial` 开关独立于价格，可以只同步试用不动价格；上游关了试用本地会跟着关。
- **缓存列表页返回自动刷新**：列表页带 `keepAliveName` 被 keep-alive 缓存，从编辑/创建页返回只触发 `onActivated`，此前全部列表只在 `onMounted` 拉数据——新建/编辑公告、商品、通知模板后返回列表仍显示老状态。新增 `list-invalidation` store（脏标记登记 + take 即清除），编辑页保存成功登记、对应列表页被激活时命中才重拉，不是每次切 tab 都请求。
- **拖拽排序动画与提示**：卡片视图、分类树、一级分组的实时让位加 FLIP 过渡动画（顺序真正变化才播放，连续换位自然衔接）；排序成功提示统一为「商品排序修改成功 / 分类排序修改成功 / 一级分组排序修改成功」。

### 修复

- **公告 / 帮助详情页在宽屏与超宽屏左右贴边**：内容页（公告与帮助共用同一组件）此前没有任何宽度约束，靠正文块撑满视口——2560px 屏上正文 2554px、左右贴边没法读。按站点容器口径补 `min(1200px, 100% - 48px)` 居中约束，列表与详情宽度一致，切换不再横向跳动。发布时间同步修正为取后台配置的 `publish_at`（此前 `updated_at` 优先，编辑一次正文就把发布时间挪到编辑时刻；留空由后端落当前时间的行为不变），站点与用户控制台两处同口径。
- **公告阅读数刷新一次加二**：接口每次只调一次、后端每次只加一次，但 api 域名走 EdgeOne 加速，一次页面访问可能回源两次（边缘预热），计数被重复累加。阅读数改为按「同 IP + UA」30 分钟窗口去重，刷新、预取与双回源都不再虚增，不同访客仍各计一次。
- **选购侧栏展开二级分组时跳动**：三级分组骨架固定画三行，而真实的 `children_count` 在点开前就已随分组列表返回——分组多的目录数据回来整块下撑、分组少的先撑高再塌陷。骨架改取真实数量并去掉 4px 内边距残差；移动端菜单与手机目录抽屉的同类写死条数一并改掉。
- **卡片式选购进出配置页侧栏整块重渲**：侧栏原先被配置页整页加载态一起藏起来，目录缓存又是组件实例级的（重挂载即清空），每次进出重打三遍目录接口。现在外壳与加载态拆开、目录数据改模块级共享缓存（按登录态分区），配置页不再请求目录类型，异步组件补 loadingComponent（带左侧两栏等宽占位的壳骨架）并在卡片悬停时预取配置页代码块。
- **开发态英文 / 繁中整站回退中文**：非默认语言包用「动态 JSON import 带 import attribute」加载，开发服务器把 JSON 当 ESM 以 text/javascript 返回，浏览器按 MIME 拒绝加载，语言包注入失败后静默回退中文——`pnpm run dev` 下英文访客全站中文，而构建产物正常（attribute 打包时被剥掉），e2e 门禁跑 preview 所以长期未发现。改为每语言一个 .pack.js 包装模块（外层动态 import .js、内层静态 JSON import），dev 与产物都通。

### 修复

- **魔方财务上游的试用同步不下来（CDN / CNMCDN 等商品）**：这类商品的供应商走 `zjmf_finance_api` 驱动，目录来自 `/cart/all`——而魔方 3.7.6/3.8.0 的 `/cart/all` 商品节点只有 `id/type/name/description`，试用信息在 `cart/get_product_config`（`products.pay_type` 的 `pay_ontrial_*` 与 `product_pricings.ontrial`）。`ZjmfCatalogService` 新增 `hydrateSelectedTrial`（并发批量拉取 + WAF 挑战页回退，与价格 hydrate 同一套通道），批量对接与同步上游两个入口都接上，`ZjmfFinanceAdapter` 转发该能力。两版兼容：3.7.6 该接口整行直出 `pay_type`；3.8.0 过 `UpstreamProductExposurePolicy::forSync()` 白名单但 `SYNC_FIELDS` 含 `pay_type`——无需版本分支。生产实测 NM 供应商 11 个 CDN 商品：`国内CDN-试用版` 同步后落库 `6 小时 / ¥0.50 / 需实名 / 不限次数`。
- **编辑页保存一次就把库存/设置费/购买要求/排序/试用重置**：`ProductAdminService::updateProduct()` 的 payload 组装对 `stock`、`setup_fee`、`purchase_requires`、`sort_order`（本期新增 `trial_*`）是无条件写默认值，而编辑页与「最小字段集」脚本都不传它们——保存一次就把库存改成不限、设置费清 0、实名/手机/主机名要求丢失、目录排序归零。现在更新路径按「未传即保持原值」回填（与 `console_template` 同一口径），编辑页也把五项原样回传并补上了库存、排序、设置费的输入入口。
- **admin 端 i18n 脚本可写多端语言包**：`frontend-admin-v3/scripts/i18n-set.mjs` 增加 `--root` 参数，www / console 的语言包也能用同一个脚本写，不再因为脚本固定 admin 根目录而写错文件。

## [v0.5.2] - 2026-12-15

v0.5.1 之后的累计发布（58 个提交）。主题是**账号安全**（验证器两步验证与恢复码、两步验证自助恢复、配置驱动的第三方登录）、**上游同步**（商品目录树的二级 / 三级分组与商品节点直接发起同步）、**支付方式展示与站长统计代码**、**弹性商品计价与官网展示修正**，以及 **i18n 维护工具化**。

### 新增

- **验证器两步验证（TOTP + 恢复码）**：新增 `user_two_factors` / `user_two_factor_recovery_codes` 两张表与 `TwoFactorService`，客户端与管理员登录链路全部接入两步验证挑战；客户端设置页可绑定验证器、生成恢复码，管理员可重置客户的验证器。登录第二步用一次性 challenge_token + UA 绑定，恢复码逐条作废。
- **两步验证自助恢复**：验证器应用与恢复码全部丢失时，客户可在登录第二步用**绑定邮箱或手机**收一次性验证码找回。三道闸与登录第二步同口径（挑战一次性 + UA 绑定 + 与账号绑定邮箱 / 手机比对），核验通过即重置 2FA、吊销全部会话并作废挑战；发码 3/分钟 / IP、验证 10/分钟 / IP 分别限流。
- **配置驱动的第三方登录**：新增 `oauth_providers` 表，站长在管理端配置 GitHub、标准 OIDC（填 issuer 自动发现端点）或任意 OAuth2 服务商，客户端登录页即出现对应按钮，个人中心支持绑定 / 解绑。安全约束：state 一次性消费、PKCE 只存服务端、回调后只发一次性 exchange code（30 秒消费即删），token 不进浏览器历史；启用两步验证的用户走同一挑战链路，不可绕过。
- **商品目录树同步上游**：管理端商品目录的二级分组、三级分组、商品三处菜单（三个点 / 右键）各加「同步上游」：弹窗三选（同步描述 / 同步价格 / 同步配置）默认全选，「同步价格」= 商品价格 + 配置项价格。`POST /v2/admin/products/catalog-sync` 按范围解析商品（二级分组含其下全部三级分组），价格与配置走批量同步（逐商品结果、跳过带原因），描述走描述同步链路。生产实测 MD 供应商两个美国 CN2 分组：16 个商品价格 / 配置全部同步成功、描述全部更新。
- **支付方式展示目录**：用户收银台上的「支付宝」「微信」不再由插件拼出来。新增 `payment_methods` 表与管理端「支付方式展示」抽屉（展示名 / 图标 / slug / 说明 / 启用 / 排序）；网关出口统一过 `PaymentMethodCatalogService::forClient()`，未登记或已禁用的方式不展示，用户端图标只走品牌令牌与 `http(s)` 图片地址。易支付与 GorixPay 插件去掉渠道名前缀，账单与流水的支付方式列改为查目录取展示名，插件版本对齐 `1.4.0`。
- **实例详情下发面板登录信息**：`ServiceDetailResource` 白名单补 `panel` 与 `machine_category`——CDN 商品的 SSO 一键登录链接与虚拟主机的面板地址 / 账号 / 密码此前三年始终 undefined，现在控制台实例详情的 CDN 总览面板卡直接给入口；同批修正共享根分组下 `main_area` 的解析。
- **站长统计代码设置并注入三端**：管理端系统设置新增统计代码输入，注入官网 / 控制台 / 管理端三端；占位符不用花括号（规避 vue-i18n 编译错误），接入失败有 shell 回退。
- **上游商品列表按魔方排序字段展示并可切换排序方式**：管理端供应商商品目录列表对齐魔方后台的排序字段，可切换。
- **独立 GorixPay 网关插件**：从易支付插件拆出独立 GorixPay 网关（Go 重写的彩虹易支付，协议兼容但接口域名与密钥不同），按 V1（MD5）/ V2（RSA）版本分派接口。
- **商品目录拖拽排序体验改进**：拖拽过程实时让位、提交更稳，一级分组也支持拖拽排序；目录树行右键菜单与三个点菜单同一套动作。
- **弹性数量配置展示单位**：数量型配置项的单位此前依赖魔方后台「高级设置」里手填，绝大多数商品没填，官网弹性配置的滑块、摘要、订单快照与规格亮点全是裸数字（「每月流量 100」）。现在 `ProductConfigOptionPresenter::resolveUnit()` 按 option_type 兜底魔方默认单位（4/15→个、7/16→核、9/17→GB、11/18→Mbps、14/19→GB），呈现层各处统一走这一份；作为上游时 `cart/get_product_config` 也把有效单位与真实 `qty_maximum` 下发（此前恒空 / 恒 0，下游数量钳制会把客户选的数量钳成 0）。

### 优化

- **商品读取热点分批优化**：合并重复的规格与绑定查询逻辑，商品读取热点改分批拉取，降低大目录下的查询扇出。
- **上游库存与服务状态联合同步改由插件声明**：是否支持联合同步由插件声明，主干不再按供应商枚举硬编码。
- **EdgeOne 部署提速**：演示站安装排除文档站依赖，缩短部署时长占用。
- **admin 端 i18n 维护工具化**：新增 `frontend-admin-v3/scripts/i18n-set.mjs`（parse → 按点路径设键 → 按原缩进序列化 → 双道自校验），语言包写入不再靠临时脚本拼 JSON；四语言包顺带规范化，修掉重复键与历史缩进噪音。

### 修复

- **审计日志主源从未写入**：`OperationLogService::write()` 写的列名（`target_id` / `detail`）与真实表结构（`subject_id` / `context`）不一致，SQL 必抛异常又被 try/catch 吞掉——主操作者审计一条都没落过库。列名对齐后 2FA 重置等关键操作的审计真实落库。
- **代客下单标记已付后不派发履约**：管理员把代客订单标记为已付后没有触发开通派发，订单永远停在未开通状态。现在标记已付后补派发履约。
- **弹性商品计价三连修**：非阶梯数量型按步长向上取整计价（`ceil(value/step)`）、阶梯 / 非阶梯按魔方口径分流、档位空隙兜底改回最小一步计价；允许基础价为 0 的弹性商品正常询价与下单，修掉起始价重复计算与商品名被覆盖。
- **弹性商品计费周期不再显示误导性的 ¥0.00**：价格全在配置项里的弹性商品，基础价为 0 的周期此前要么显示 ¥0.00、要么整排被隐藏，现在周期照常可选且不渲染零价。
- **官网折扣价两行式补齐并修重复原价**：目录卡片 / 网格卡 / 详情页三处折扣价统一两行式（折后价一行，折扣标签 + 划线原价收进第二行小字），窄卡片不再截断；修复网格卡里原价渲染两遍、无折扣分支被拆成三行的回归。
- **第三方登录上游对接修正**：`oauth_providers` 表名显式声明（Eloquent 把 `OAuthProvider` 拆成 `o_auth_providers` 导致 CI 冒烟 500）、控制器改用基类响应方法、`oauth_providers.client_id` 补外键审计分类。

### 文档与工程

- **站点目录响应体积阈值按单位兜底放宽**：基线商品的数量型规格亮点从裸数字变成带单位，`V2ProductGroupCatalogTest` 响应体积阈值按该用例历次惯例放宽到 140KB 并注明原因。
- **PHPStan baseline 清理**：删掉因性能重构消失的死条目；SEO 首屏骨架修复补回归测试。

### 升级注意

本次包含 4 个新迁移，升级需执行 `php artisan migrate --force`：`payment_methods`（表为空时播种 `alipay` / `wxpay` 两条默认展示方式）、`user_two_factors`、`user_two_factor_recovery_codes`、`oauth_providers`。两步验证依赖服务器时钟准确（TOTP 30 秒窗口）；自定义支付方式 slug（例如 `unionpay`）本期能建但不生效——插件侧白名单仍只认 `alipay` / `wxpay`，放开属第二期。

## [v0.5.1] - 2026-12-13

v0.5.0 之后的累计发布（44 个提交）。主题是**后台运营能力补齐**（侧栏按业务对象重排、同页多面板收为页内页签、代客下单、财务三张报表）、**资金一致性深化**（支付渠道对账与手续费净收入、易支付/GorixPay 原路退款 V1+V2、自助退款原路退回）、**客户组折扣打通普通用户与访客**、**官网 SEO 正文快照与 sitemap 时间戳**、**服务列表多 IP**、**第三方聚合登录**，以及**把 AI 文档里可机检的规则转成程序检查**。

### 新增

- **客户组折扣**：折扣体系此前只认代理组，普通用户与未登录访客在任何位置都看不到折扣价。新增与代理组并列的客户组层（`customer_groups` + 客户组折扣矩阵 + 组默认折扣率），未指派客户组的用户与访客统一落到 `is_default` 的默认组；两层互斥不叠加——代理用户永远走代理折扣，不拿客户折扣。目录、详情、询价、结算、续费五处调用点共用 `AgentDiscountService` 一个入口。
- **商品目录价格口径统一**：ZX 上游批量对接出现「提示完成、实际新增 0」——上游 1638「香港CN2虚拟主机-弹性」基础价为 0、价格全在配置项里，导入校验「基础价 > 0」于是整条被跳过，而前端无条件弹「批量对接完成」。现在按配置项推导起始价并按真实原因回显跳过项；同批修掉弹性虚拟主机在首页 / 列表 / 控制台显示 ¥0.00。
- **控制台服务列表多 IP 显示**：数据链（上游同步 → `provision_data.assigned_ips`）本来就通，断在列表层只渲染主 IP。列表与详情现在展示全部 IPv4 / IPv6，主 IP 仍置顶。
- **支付渠道对账与手续费净收入**：新增 `payment_reconciliations`、`payment_reconciliation_items` 两张表与 `payments.fee_amount` 字段，支持按渠道拉取账单与本地流水逐笔比对、差异单独立项；收入统计改为扣除渠道手续费后的净收入，资金流水加防篡改校验。
- **易支付 / GorixPay 原路退款（V1 + V2）与渠道多实例**：V1（MD5 签名）与 V2（RSA-SHA256）是两组不同接口，退款按各自协议分别实现；同一插件现在可配置多家上游，按支付单回落到对应实例退款。
- **自助退款支持原路退回**：`auto_refund` 此前把 `refund_method => 'balance'` 写死，钱只能回余额。现在按原支付渠道退回，失败才回落余额并留痕；同批补齐上游可见性复查（结算前确认上游实例状态）。
- **彩虹聚合登录第三方登录插件**：新增 `social/rainbow` 插件与 `user_social_bindings` 表，支持第三方账号绑定与登录。同批给易支付插件补 GorixPay 说明提示——它是 Go 重写的彩虹易支付，协议兼容但接口域名与密钥不同。
- **后台代客下单**：新增 `POST /v2/admin/orders/quote` 与 `POST /v2/admin/orders`，管理员可替客户询价并建单，走与前台相同的定价与校验链路。
- **后台财务三张报表**：资金流水台账（页内 tab：账单 / 余额 / 充值 / 调账，支持关键字、收支方向、业务类型、日期区间筛选）、产品收入报表、年度收入统计（补齐 12 个月，缺月给 0）与收入排名。这三项都是后端接口早已存在、前端一直没有入口。
- **官网 SEO 正文快照加厚**：生产实测技术链路正常，问题在正文太薄。现在按路径渲染语义化正文快照（首页 / 商品目录 / 落地页 / 公告 / 帮助），注入 `#app` 供爬虫读取。
- **`AGENTS.md` 引用有效性检查**：`docs:check` 只校验 `docs/` 内部链接，管不到根文件；AGENTS.md 指向的路径失效会让 AI 找不到文档转而猜测。补上检查并配变异测试。

### 优化

- **后台侧栏按业务对象重排**：菜单按商品 / 订单 / 用户 / 财务 / 内容 / 系统等业务对象重组，消灭只含单项的子分组，层级更浅。
- **同页多面板收为页内页签**：原本靠侧栏拆开的多个入口合并为页内 tab，侧栏进一步精简。
- **管理端矮屏可用性**：矮屏下弹窗不再超出视口，侧栏列表可滚动。
- **插件提示条留白**：修正提示条与内容区贴边。
- **管理端列表页补齐卡片切换**：列表 / 卡片视图切换在更多列表页可用。

### 修复

- **会话 Cookie 跨域同名残留导致登录态失效**：历史构建把 `client_token` 写成 host-only、现构建写 `.25y.cn`，浏览器先返回旧值 → 401 → `logout()` 只删配置域，旧值永久残留，表现为「在控制台登录了，官网顶栏仍显示注册 / 登录，手动清一次 Cookie 才正常」。现在读取取全部候选值、空闲判定取最新时间戳，清理与写入都遍历 host-only 与各级父域。
- **官网首屏裸文字闪现**：SEO 渲染此前把 `#app-splash` 骨架连内联样式一起剥掉，真人在 CSS/JS 到位前会看到 `#app` 里无样式的正文快照。现在保留骨架、把样式搬进 `<head>`，正文仍被全屏骨架盖住。
- **选购页切换分组重复闪白**：切换分类 / 分组 / 三级分组时无条件置加载态并清空旧数据，即使缓存命中也要退回骨架。现在命中缓存直接切、不清空。
- **顶栏下拉骨架条数与真实分组不一致**：骨架固定画 6 条，而实际分组数为 1~13，面板先撑高再塌下去。改用目录接口的 `group_count`。
- **弹性虚拟主机计费少算**：`ProductStartingPriceResolver` 对按量配置项只取单价、未乘最小数量（ZX 1638 实测应为 ¥2.00，旧算法得 ¥1.10）。
- **商品页无限重定向**：`/client/products` 既是分组路由又带 `redirect` 指向自己的子路由 `/client/services`，匹配成环。
- **sitemap `lastmod` 改为真实来源**：原来取渲染时间，现在取内容 / 目录版本对应的真实更新时间。
- **上游复查可用性判定与接口契约对齐**：修正复查时把「接口 404」误判为「上游实例不存在」。
- **一级分组管理弹窗分组列表显示不完整**。

### 文档与工程

- **AI 文档里可机检的规则转成程序检查**：控制器薄层、迁移只新增、MySQL 5.7 兼容、Payment 不物理删除、插件边界、UI 框架、生成物标记、文档引用、前端改动带 e2e 共 10 条规则进 `check:architecture`，每条配变异自测（故意违规必须报错、合法代码必须放过）。
- **文档瘦身 22.2%**：点名的 AI 文档 141920B → 110414B；`testing.md` 四语言同步精简；`AGENTS.md` 硬规则 11 条逐项解释压成 4 行脚本清单（规则名保留，因为检查报错本身已含规则原文与改法）。
- **纠正一条坏规则**：`pitfalls.md` 原写「必须 `--no-verify`」——那会连带跳过 commitlint 与架构检查。根因（prettier 重排 `backend/public/media/` 下的 minified 资产）已通过 `.prettierignore` 修掉，文本反转为「不要用 `--no-verify`」。
- **CI**：文档改动也跑架构检查；优化无需校验名单与基线缺失时的回退判定。

### 升级注意

本次包含 5 个新迁移，升级需执行 `php artisan migrate --force`：`user_social_bindings`、`payment_reconciliations`、`payment_reconciliation_items`、`payments.fee_amount`、`customer_group_discount_tables`。

客户组折扣依赖一个 `is_default` 且启用的默认客户组：新装环境的迁移会创建 `code=default` 的默认组；已在跑的环境若早已执行过该迁移，需确认 `customer_groups` 里存在 `is_default=1` 且 `status=1` 的行，否则访客与未指派用户拿不到任何折扣。

## [v0.5.0] - 2026-12-06

v0.4.6 之后的累计发布（235 个提交）。主题是**三端质量深化（无障碍归零、首屏体积与性能、体积预算与视觉回归守卫）**、**重复提交与并发防护审计修复**、**魔方财务 3.8.0 全面兼容与主机面板模板收口**、**官网条款后台化与多语言语言包全量收口**、**AI Skill 文档面与开放接口补齐**，以及**服务交付对账与自助退款闭环**。

### 新增

- **三端产物体积预算守卫与视觉回归工具**：`shared/scripts/check-bundle-budget.mjs` 按 `dist` 实测字节（gzip 前）比对每端阈值（官网 total 3100 / js 1330KB、控制台 6050 / 3330KB、管理端 8260 / 4850KB），超阈值退出码 1 并打印超出项，`--report` 打印实测值供重定基线，无 dist 时跳过；已挂进 CI 的 `Frontend E2E` 作业（构建后执行）。
  配套 `shared/scripts/visual-diff.mjs` 做手工视觉回归：桌面 1440×900 与移动 390×844 双视口，控制台 15 页 + 管理端 14 页全页截图 + pixelmatch 像素差异，差异页列出并把差异图落到 `diff/`，供「TDesign 按需引入」这类全局样式改动逐页比对（按需运行，不进 CI 门槛）。
- **三端统一打印样式与详情页打印入口**：`shared/style/print.css`（206 行）三端共用，打印态隐藏导航、侧栏、操作按钮与页脚，正文 12pt，表格行与键值卡片不跨页断开；控制台账单详情、账单查看、订单详情加「打印」按钮，统一走 `utils/print.ts` 的 `printCurrentPage()`——只对详情页开放，列表页打印没有业务意义，还会把筛选条件与分页一起印出去。`tests/e2e/print-detail.spec.ts`（177 行）覆盖打印态排版。
- **AI Skill 文档面（SKILL.md + manifest）**：`backend/resources/ai-skill/turaidc/SKILL.md` 带 YAML frontmatter（鉴权、铁律、全部端点、四类任务配方、错误码），`{{base_url}}` 在出站时替换为当前站点地址，同一份包在任何部署域名下装下去即用；`manifest.json` 给 29 个工具带 method / path / scope / risk 与参数 schema，agent 可据此自描述调用。`GET /api/v2/site/ai-skill/{skill}`、`.../SKILL.md`、`.../manifest.json` 公开只读，带 ETag、Cache-Control 与 `X-Skill-Version`，限流 60/1，slug 走白名单正则，未知 skill 与路径穿越一律 404——真正的业务调用仍走既有开放接口（Bearer 密钥 + 作用域）。
- **AI Skill 接入入口（控制台 + 官网）**：新增 `GET /api/v2/site/ai-skill/{skill}/install.json`，返回 `skill_url` / `manifest_url` / `api_base_url` / `required_scopes` 与两条可复制命令，站点地址按 `config('app.url')` 生成，`required_scopes` 与 `ApiKeyService::SCOPE_DOMAINS` 在测试里锁死防漂移；控制台「API 凭据」页新增接入卡片（两条命令各带复制按钮，取不到整块隐藏，不影响密钥管理主流程），官网首页新增 `HomeAiSkillSection.vue`（三张能力卡 + 可复制安装命令 + 获取密钥按钮），走 `DeferredHomeSection` 懒挂载不占首屏带宽。
- **开放接口补工单与重置密码**：`GET /api/v2/open/tickets`、`GET /open/tickets/{ticket}`、`GET /open/tickets/{ticket}/replies`、`POST /open/tickets`、`POST /open/tickets/{ticket}/replies`、`POST /open/services/{service}/password-resets`；作用域新增 `tickets`（读走 `tickets,read`、写走 `tickets,write` + `open-api-write` 限流），全部复用控制台 `TicketService` / `ClientActionV2Service`，归属校验、内容净化、附件校验、上游同步与并发锁都在服务层，控制器只做密钥所属用户取数与字段投影。
- **上游对接业务与拒绝调用全量审计落表**：`EnsureZjmfUpstreamAuthenticated` 此前只记登录，业务端点没有任何留痕，出问题无法回答「谁在什么时候调了什么、结果如何」；现在成功与拒绝都写 `api_key_usage_logs`（`channel=zjmf_upstream`，拒绝记 405），与登录共用同一 channel，写失败只记 warning、不影响业务响应。
- **自助退款结算后销毁上游实例**：`AutoRefundService::terminateUpstreamAfterSettle()` 在结算事务提交后调 `ServiceSuspensionService::tryTerminateUpstream()`（幂等、失败不抛），成功记 `upstream_terminated`，失败在台账 `response_meta` 留 `upstream_termination_pending` 并告警供人工或到期链路补做；`settle()` 与 `settleImmediately()` 两条路径都接入，新增配置项 `terminate_upstream_on_settle`（默认开）。销毁是 HTTP 调用，刻意放在账单事务之外——失败绝不回滚已成立的退款。
- **PENDING 服务对账命令与看门狗人审清单**：`php artisan services:reconcile-pending` 默认 dry-run 只报告（`--execute` 才写、`--limit` 默认 500、`--service-ids` 可指定），对「订单已取消但服务仍 PENDING 且无任何上游绑定 / checkpoint」的服务直接置 CANCELLED，对带上游绑定的 PENDING 服务交 `ServiceStatusSyncService` 回查上游（Active 则升 ACTIVE 并回填 `expires_at`，否则留 PENDING）；已接入每日调度，且只对「需人工关注」的结论发管理员邮件（`AdminSupplierBalanceNotifier` 通道与模板默认值）。
  `provision:retry-failed --report` 不重试、逐条回查上游产出结论与动作建议：`upstream-active` / `upstream-exists-*` / `upstream-deleted`（上游 406「未找到该产品」，自动重试会建全新实例并扣供应商余额）/ `no-upstream`（从未走到建机）/ `upstream-unreachable`。
- **管理端工单分栏、自动刷新与重新打开**：列表接口新增 `pending` / `handled` / `closed` 三个分桶（按「谁在等谁」而不是状态码，保留 `ongoing` 兼容旧链接），汇总接口补 `staff_reply` / `pending` / `handled` / `closed` 供 tab 角标，原状态下拉被分栏取代；列表每 30 秒静默同步（切回页面立刻对齐、后台标签页不请求、顺序未变不替换数组以免表格重渲染顶回滚动、越界自动退回最后一页、静默失败保持旧数据不弹错），详情页同样静默轮询并在客户有新回复时提示；补回「重新打开」按钮（仅已关闭状态显示——后端 reopen 端点一直存在，管理端此前没有入口，客服误关只能让客户重开新单）。
- **站内信新增维护公告类型**：`UserNotificationType::MAINTENANCE_NOTICE`，机房 / 节点维护通知可按用户定点触达，标签归入「维护公告」。
- **服务条款与隐私政策后台化**：新增 `GET /v2/site/legal/{kind}`，从 settings 读正文解析成 `{title, paragraphs}`——单独成接口而不塞进 `/v2/site/config`，因为每份约 10KB，塞进首页配置等于给首屏加几十 KB；正文 `##` 开头为节标题、其余非空行为段落，支持 `{{site_name}}` / `{{contact_email}}` / `{{icp_record}}` 占位，站点改名后条款跟随；后台「设置 → 合规」两个文本框，前端条款页先读接口、后台没填或接口不可用回落内置文案，页面不会开天窗；附带幂等 `seed-legal.php` 把现有内置文案灌成初始值。
- **首页布局配置层**：站点配置新增 `home_sections`（JSON）控制区块顺序、开关与变体，可用 key：hero / products / ai_skill / solutions / partners / news / register；首页按配置渲染——未知 key 丢弃、配置没写到的区块追加到默认顺序之后、JSON 非法退回默认布局（不能因为一处拼错就白页），原有数据就绪判定与骨架屏逻辑保留，延迟区块改统一哨兵元素触发；后台「设置 → 首页布局」提供带 key 说明的 JSON 编辑区。
- **7 个行业解决方案独立页**：新增 `/solutions/:key`，含 Hero（行业标签 + 标题 + 描述 + 配图缓慢浮动）、方案能力、适用场景（每行业 3 条）、接入流程四步（需求梳理 / 资源选型 / 部署开通 / 运维保障）、深色 CTA 区与其余行业互链，key 不存在时给「没有这个行业方案」而不白屏；`homeSolutions.js` 补 `scenarios` 与 `findIndustrySolution`，locales 导出补 `tm` / `rt`（`t()` 只处理单条消息，数组必须先 `tm` 取再 `rt` 转换），7 个行业各补 3 条场景、四语言同步，全部为中性能力描述、不含客户名与编造数字。配套 `/solutions` 索引页（7 张行业卡片 + hover 抬升）与顶栏「解决方案」下拉，条目与首页方案区共用同一份数据源。
- **换套餐降级到 3.8.0 的 `/upgrade/*` 通道**：3.8.0 删掉 `/v1` 整族后 `previewHostUpgrade` / `checkoutHostUpgrade` 必然失败，客户无法自助换套餐；`purchaseHostUpgrade` 捕获 `ZjmfEndpointMissingException` 或 HTTP 404 后改走 `POST /upgrade/upgrade_product_post` 与 `/upgrade/checkout_upgrade_product`（参数 hid / pid / billingcycle），付费走既有 `fundInvoice` 候选链，非降级类异常照常抛出、失败原因不混淆。
  同批补齐三个上游能力：`getModuleButtons()` 读 `/host/header` 的 `module_button`（保留 default 与 custom，custom 典型是「退出救援系统」）、`getTrafficUsage()` 走 `GET /host/trafficusage {id, is_api}` 取按日用量（详情里的 `bwusage` / `bwlimit` 只是标量快照）、`buyReinstallTimes()` 走 `POST /dcim/buy_reinstall_times {id, is_api, num}`；Adapter 桥接四个新方法并入能力清单。
- **魔方财务上游补齐重装进度、取消任务与退出救援**：重装进度改按 type 分流——`type=reinstall` 走 `GET /dcim/resintall_status`（此前一律发 `func=status`，用户提交重装后永远拿不到 `progress` / `step` / `error`，只能盲等），`host` 仍走 `func=status`；`POST /dcim/cancel_task` 撤销误发的重装 / 救援；`POST /provision/default {func: exit_rescue}` 退出救援（魔方把它做成独立动作而不是重启，缺这条链路时用户排障完只能发工单让上游手工切回）。新增路由 `POST services/{service}/rescues/exit` 与 `task-cancellations`，控制台救援弹窗加「退出救援」按钮，四语言词条同步。
- **魔方 3.7.6 续费通道的余额支付与账单查询**：新增 `POST /pay`（body `{invoiceid, use_credit, payment}`，语义同 `apply_credit`，复用同一服务入口做余额扣减与幂等）与 `POST /check_order`（body `{id}`，业务码 1001 表示已付、`data.invoices.status` 给字符串状态，仅查询不扣款，且按 `user_id` 限定本账号账单不越权）；续费建单响应补 `payment: 'credit'`，下游插件据此发起 `/pay` 余额支付主通道。
- **三端语言下拉**：官网桌面顶栏加语言下拉（切换入口不再只在页脚）、移动菜单增加语言切换行；控制台头部与管理端头部同样加下拉，管理端切语言不再进二级抽屉。
- **备案与许可信息补齐、注册强制同意条款**：增值电信业务经营许可证改成可点击链接（按配置证号拼 `tsm.miit.gov.cn?type=xuke&num=证号` 查询地址，没配证号退化为查询页，支持 `value_added_license_url` 覆盖）；认证页页脚补 ICP / 公安备案 / 增值电信许可三件套外链（此前只在官网首页出现，认证页完全缺失）；注册页新增同意勾选（链接优先用站点配置 `terms_url` / `privacy_url`，否则落官网 `/terms`、`/privacy`），未勾选阻止提交并提示；后端 `basic` 设置组新增三个键并进入配置白名单与首帧注入。

### 优化

- **管理端与控制台首屏瘦身**：移动端 Lighthouse admin 61–63 → **91**、console 65–71 → **94**，FCP 5.6s → 2.6s / 4.7s → 2.3s；首屏 gzip admin 848 → **515KB**、console 679 → **445KB**。四组动作：① 语言包按需（admin -200KB / console -87KB gzip，与官网同一手法）；② TDesign 图标本地化（去掉 `tdesign.gtimg.com` 202KB 第三方脚本与对应 CSP 白名单项，`components/localIcons.ts` 按后端 `ProductGroupIcon` 归一的 13 个 kebab 名显式引入 SVG 组件）；③ 自写色阶替换 tvision-color（`shared/color/gradation.ts`，HCT + CIEDE2000，920 样本 0 差异，甩掉 core-js-pure 的 358 个模块）；④ 控制台公告 markdown 渲染后移（-56KB）。
- **官网语言包按需加载与编译期摇除**：locales 从 260KB 压到 114KB（-52KB gzip），移动端 Lighthouse 50 → 69，FCP/LCP 3.7s → 2.0s，桌面 93。切换语言改为先按需注入目标语言包（`ensureLocaleMessages`，成功才生效、失败保持当前语言并提示，带切换态与防重入），并补 `tests/locales.test.mjs` 与 `locale-switching.spec.ts` 守住四语言键集与切换链路。
- **管理端 TDesign 组件按需引入**：去掉 `app.use(TDesign)` 全量注册，改用 `unplugin-vue-components` + `TDesignResolver`；`esm: false` 让 from 走 es 主入口，与各文件的 `MessagePlugin` / `DialogPlugin` 同一模块图，避免 es/esm 两套公共 chunk 重复进包（`esm: true` 实测 index chunk 反增 200KB raw）。函数式插件与弹层基座（message / dialog / popup / loading）样式显式加载，`tdesign-vue-next/es/style/index.css` 的全局 token / reset 基座必须保留——组件样式只声明 `var(--td-*)`，缺了会全站颜色与布局塌陷。
- **图表延迟初始化与首屏请求并行**：管理端看板把图表的「实例创建 + 首次 `setOption`」推迟到容器进入视口（`IntersectionObserver`，500ms 超时放行）且浏览器空闲（`requestIdleCallback`，1200ms 兜底），首屏关键渲染与可交互不再被 zrender 树构建同步抢占，重复调度用令牌作废；控制台首屏把 `getUserInfo()` 从串行前置 await 并入 `Promise.allSettled`，少一个来回。
- **控制台首屏改为按需加载面板**：`system.console_area_preload_all_enabled` 默认由 `'1'` 改为 `'0'`（`SettingsSeeder` 与 `ServiceConsoleAreaService` 两处，`interpretPreloadSetting` 空值口径同步改「按需」）；关闭预热时首屏一个 iframe 都不挂，改为「切到哪个区域才挂哪个」并记住已访问区域（切回只做显隐、不重建——内容接口 `no-store`，重建就是重新回源）；需要零等待的管理员显式置 1 即恢复原行为，能力接口仍照常下发 `area_preload_all`。
- **上游只读缓存加单飞与短 TTL 头缓存**：新增 `App\Support\UpstreamReadCache`——缓存过期瞬间只让一个请求打上游并回填，其余等回填后读缓存；抢不到锁或锁后端抖动时退化为原行为，绝不因为加锁拖慢或拖挂。先接 `ServiceConsoleAreaService::areaContentForTicket`（平均 8.5 秒、最大 18.5 秒，慢请求榜首）。`HostingPanelApiTransport` 对 `/host/header` 加 30 秒读缓存并按写请求版本号失效、面板自定义页内容加 15 秒缓存；`capabilities` 探测也加单飞保护（TTL 仍按 NAT 结果自行分档）。
- **CI 三端 e2e 门禁（跑构建产物）**：新增 `frontend-e2e` 作业，admin / www / console 各一个 job 并行、只跑 desktop project、跑 `vite preview` 的构建产物而不是 dev server——dev server 按需编译，4 个 worker 同时首屏互相抢编译。同一套 admin 138 个用例：dev server 12.5 分钟且 39 条超时假红，构建产物 + preview **81 秒 138 全绿**。`PW_E2E_PREVIEW=1` 下 webServer 换 `vite preview`、超时 120s → 60s、trace 改 `on-first-retry`、关 video（常开 trace 持续抓 DOM 快照，重交互用例会被拖到超时），CI 缓存 `~/.cache/ms-playwright`。
- **三端 e2e 打开并行**：三端 playwright 从 `fullyParallel: false` + 单 worker 改为并行（`PLAYWRIGHT_WORKERS` 覆盖，CI 默认 4、本地默认 8）；admin 138 用例串行 749s → 并行 159s、www 64 用例约 3 分 → 85s、console 53 用例约 2 分 → 55s，两种模式下失败集合完全相同，故只改并行度不动用例。
- **窄视口 e2e 与官网单测进 CI**：官网 / 控制台整套用例在 390×844 下重跑（`test:e2e:narrow`，桌面口径红不代表窄屏形态对），管理端窄屏由 mobile / tablet 项目与本地窄屏契约覆盖；官网 8 条 node 单测（含 i18n 契约）无需浏览器、秒级完成，一并进门禁。
- **PHPStan 基线容器化重生成**：`backend/phpstan-baseline.neon` 用容器化 PHPStan 重生成并上传工件，-1466 / +116 行，一千四百余条陈旧忽略项出清；静态分析步骤改为同环境重生成基线，不再因跨环境误报靠忽略项硬扛。
- **三端构建模块收敛**：三端静态资源分类与预压缩统一到 `shared/vite/buildAssets.mjs`（采纳 PR #81 内容，-317 / +64 行），清理三个确认无引用的遗留文件。
- **网页端自建 AI 助手退役**：删除 `addons/ai_assistant` 插件（70 文件，含 Anthropic / ChatCompletions / Responses 三个驱动、会话 / 消息 / 工具调用 / 每日用量四模型、剪枝任务与 doctor 命令、16 个工具）、三端聊天界面与 `shared/runtime/ai`，`OptionalFeature` 只保留 `auto_refund`（其守护测试改用 auto_refund 证明开关跟着插件状态走）；新增幂等迁移注销 `integration_plugins` 登记行，四张 `ai_*` 表按「迁移只增不删表」保留、不再读写。

### 修复

- **上游开通按订单串行化，避免重复下单**：同一订单原本有三条互不相识的开通通道（队列履约 `ProcessPaidOrderFulfillmentJob` 的 `WithoutOverlapping`、管理员手动「重新开通」、同步履约），可能同时读到 `upstream_host_id` 为空、同时通过方法体内幂等回查，然后先后进入购物车 checkout——后到者再 checkout 一次，上游生成两张账单 / 两台实例，平台二次扣供应商余额。现在 `ProvisionService::submitUpstreamProvision()` 进入原逻辑前按订单加串行锁 `lock:order-provision:{orderId}`（TTL 复用 `supplierCartLockTtl()`，等待上限 15 秒），后到者等锁后重新执行方法体，开头的幂等回查就能看到已落库的 `upstream_host_id` 直接复用；原方法体零改动、仅重命名 + 外层包锁（锁只负责串行、不新增判断），`--filter=Provision` 79 项全绿。
- **提现申请在事务锁内复查在途单据**：「单笔在途」规则此前只由事务外预检保证，两笔并发请求可以同时通过预检、在 `users` 行锁上串行执行后各建一笔 PENDING 提现。现在 `ReferralService::createWithdrawal()` 在拿到 `users` 行锁与账户锁之后追加一次「是否已有 PENDING 提现」检查（与事务外预检相同的查询与文案），纯增量、零 schema 变更，`--filter=Referral` 24 passed。
- **指纹去重把已付账单当重复单、幂等键撞唯一索引返 500**：① 同一商品 / 周期 / 配置在 3 分钟内重复购买时，指纹去重命中上一张**已支付**账单并直接返回，用户被带到支付页看到「无需支付」，以为买了第二台、实际没有新实例；`CheckoutService` 新增 `isReusableByFingerprint()`，指纹分支只复用仍可支付（UNPAID / OVERDUE 且支付窗口未过期）的账单。② 幂等键对应账单已作废后再用同一键下单会插入同键记录，撞 `invoices_user_idempotency_key_unique` 抛未捕获异常；现捕获 `QueryException`，仅在确认冲突来自该唯一索引时按 `(user_id, idempotency_key)` 再查回落，账单已作废则抛业务错误「该次下单已作废，请重新下单」。新增 `CheckoutIdempotencyGuardTest` 两条用例，去掉守卫后复现 `Duplicate entry`。
- **插件缺位时消息频控回落到内置阈值**：发码接口的多维频控依赖短信 / 邮件插件配置，插件未绑定时 `MessageRateLimitService::getConfig()` 直接返回 `enabled=false`，频控全部短路，只剩路由级 `throttle:3,1` + 人机验证，轮换 IP 即可绕过。现在配置缺失时回落到类内常量（IP 每分钟 6 次、同目标每分钟 1 次 / 每小时 5 次 / 每天 10 次），已绑定时行为不变，站长显式把 `rate_limit_enabled` 置 false 仍保留原语义。新增 `MessageRateLimitFallbackTest`（清空绑定后换 IP 第二次发送被拦）。
- **批量同步价格前补齐上游定价**：ZJMF 商品列表接口不返回价格，价格需按所选商品单独补——`bulkConnectSupplierProducts()` 有 `hydrateSelectedPricing()` 这一步，`batchSyncProducts()` 没有，于是「批量同步商品 → 勾选价格」对 ZJMF 类上游整批跳过、每条都报「上游商品缺少可导入价格」，供应商调价后只能逐个手工改。现在 `batchSyncProducts()` 在 `$syncPricing` 分支里补同一步，`$selectedIds` 只取本批商品绑定的上游商品 ID；实测重绑的 34 个 MW 商品可整批同步为上游当前标价。
- **3.8.0+ 上游库存永远取不到、售罄仍可下单**：`fetchBatchProductStocks` 主路径改为全版本都在、一次返回整份上架清单的 `api/product/proinfo`（每行带 `stock_control` 与 `qty`，单批 200 个 pid），`/v1/productsconfig` 仅作 3.7.6 及更早老站的兼容回退；proinfo 里「请求了却没返回」按售罄（`stock=0`）下发，不再留 null 让上层回落本地旧快照。插件侧 `ZjmfCatalogService::fillUnresolvedStocks()` 再补一层：商品配置网关对 `stock_control=1 且 qty=0`（3.8.0+ 会从前端目录隐藏）的商品只能返回 null，改用 `fetchBatchProductStocks` 补齐并记日志，补齐失败保持原回退行为。
- **上游配置同步不再回滚本地已下架的配置项**：`ProductSyncService::mergeConfigOptionsPreservingPricing` 此前只保留 pricing / default_value / markup，配置项的 `hidden` 会被远端覆盖——商家后台下架某个配置项，第二天每日 `product-upstream-config-sync` 就把它重新放出来，连带加价重新参与计价。改为单向合并：本地已下架则保持下架，上游自行下架仍按远端走，商家取消下架后也不会被这条规则拦回去。
- **区间配置项的零价占位档与档位空隙**：① 上游把「首档免费」写成 `qty_minimum=0` / `qty_maximum=0` 的占位 sub，而 0 同时表示「无上限」，零价档先命中就返回 0 元，加硬盘 `datadisk=10/20/100` 全为 0.00（等于硬盘白送）；改为零价档只作兜底，遍历完找正价档、全部无正价才按 0 元返回。② 档位空隙（系统盘「120 免费 + 131 起 0.8 元/G」的 121~130 无档位覆盖）此前拖到 121 就报「超出可选范围」，现按紧邻档位计价（优先起点更高的下一档），越界篡改仍拒绝；0/0 占位档不再吞掉溢出校验，可选范围收缩到子项真实覆盖的包络。生产库 879 个商品 / 7925 个配置项 / 1316 个区间项复检：范围内抛错 0 处、有价却算 0 元 0 处、越界未拒绝 0 处，收缩范围 13 处。
- **开通主机名按总位数语义并加全局上限**：上游 `len_num` 是「主机前缀 + 主机名」的总位数，历史实现按「`len_num` + 前缀长度」计算、把前缀算了两遍——紫熙云虚拟主机把前缀设成 `chengdumn`（8 位）再配 `len_num: 12`，实际生成 21 位主机名，而上游把主机名直接当虚拟主机的 MySQL 用户名下发，超过 5.6/5.7 的 16 字符硬上限，客户在 phpMyAdmin 连不上库。现在解析层按总位数取值，新增系统配置 `provision_hostname_max_length`（默认 16）与 `provision_hostname_unify_prefix`（开启后统一用系统前缀 + 随机数），商品级主机名规则写入时即按全局上限收口，管理端「自动化」页新增「开通主机名」分组，并补四条回归用例锁住 21 位事故。
- **退款门槛：未交付的 PROCESSING 订单可退，已交付必须先终止服务**：① `PaymentService::assertOrderStatusRefundable()` 放行「PROCESSING 且关联服务未交付」的订单——上游无库存、用户已付款的订单此前被一刀切拒绝，退款只能靠人工把状态改成 PAID；支付宝退款门槛同步放行。② `orderHasDeliveredService()` 判定从「服务是 ACTIVE」放宽为「服务不是 PENDING / CANCELLED」——SUSPENDED 只是停机（补费还能恢复）、EXPIRED 已到期未删，三种都算已交付过，否则客户拿回钱的同时仍持有可恢复实例。
- **对账补录把历史账单刷成当日营业额、手工退款残留不收敛**：`InvoiceOrderReconciliationService` 补录账单的 `paid_at` 此前回退 `now()`，实测 2026-12-02 补跑把约 ¥2.0 万历史单计入「今日已支付」；现在落回订单创建时间，并在 `trace_id` 打 `reconcile-backfill` 前缀供仪表盘与对账区分「数据修复回填」与「真实当日支付」。`services:reconcile-pending` 同时把已退款订单也纳入孤儿收敛，手工退款残留可自动清理。
- **上游边缘网关自动限流识别与批量同步熔断**：上游站点挂在阿里云 ESA 后面、「自动频率限制」把批量请求拦成 HTTP 200 + HTML（`x-tengine-error: denied by http_auto_ratelimit`），此前只报「供应商接口返回异常页面」，批量同步还继续逐台重试、每轮给封禁续期，最终从「API 路径被限」升级到「出口 IP 全站被拦」。现在 `HostingPanelApiTransport` 在解析失败前先看响应头与 429，识别限流时抛独立错误码 42900 与指向 ESA 频次控制、加白 IP 的文案；`ServiceStatusSyncService` 两条批量同步路径捕获 42900 后本轮熔断——该供应商剩余分片直接跳过（计 skipped），每台仍写 `status_sync_error` 供前端与排查，`runtime_status` 保留上次已知值不清空；上游放行后下一轮定时同步自动恢复。
- **魔方下游调用契约对齐（`is_api` / VNC / 监控图表）**：① `/provision/default` 全链路补 `is_api=1`——魔方下游所有指令必带，上游据此跳过操作二次验证并决定 VNC 是否返回可直连参数，缺字段时上游开启二次验证的账号所有电源 / 重装 / 密码指令都被 400「请输入验证码」。② VNC 请求补 `more=1` 并读 `vnc_url` / `vnc_pass`（缺省 `more` 只返回上游面板页 URL），同时兼容 `url` / `vnc` / `link` 旧形状；上游 noVNC 链接另有两种写法（`?url=` 放 base64 原文、base64 之后再 URL 编码一层 `%2F` / `%3D`），`parse_str` 只解一层会让 `base64_decode` 严格模式返回 false，现先 `urldecode` 再解 base64、失败退回原文解，`ServiceVncUpstreamUrlParsingTest` 覆盖三种形态。③ 监控图表删掉 v10 协议类型集 `[cpu, bw, disk_io, memory]` 的伪造兜底——请求打的是只认 cpu / disk / memory / flow 的经典端点，`bw` / `disk_io` 必空，用户看到「暂无监控数据」的假卡片；`module_chart` 为空数组时 `hasMonitorCharts` 判 false，上游没声明图表就不渲染。
- **qzmf 系上游的端口转发与防火墙面板读不到规则**：同一个功能上游有两套面板模板，解析器只认旧的那套。NAT：qzmf 结构是 `table.qzmf-table`（无 table-responsive、无 tbody）、删除按钮 class `delete-nat`、创建 `AddNatAcl` / 删除 `DelNatAcl`、字段 `interior_port` + `sport`、没有协议下拉——导致规则行与协议选项全解析为空、面板一直「暂无端口转发规则」且 `can_create=false`；现按 `resolveNatTemplate()` 分派、qzmf 下协议给 `all`（否则「协议不在允许范围」把创建整个挡掉）、删除带 dport + sport（只给 natid 上游不认）。安全组同理：上游 `func=firewall` 只有一张防火墙规则表、没有安全组这一层，7 列方向 / 动作 / 协议 / 端口 / IP / 优先级 / 操作，`select` 用 id 而非 name，创建 `AddFirewallRule`、删除 `DeleteFirewallRule(id)`；单层规则挂到哨兵虚拟组（id=1「防火墙规则」）保住前端「组 → 组内规则」契约，不为一个上游模板改前端。生产实测 service 4034 `total=2`、`can_create=true`。
- **魔方云老接口空响应体误报与 TCP+UDP 协议被拦**：老接口写操作成功时可能回 HTTP 204 / 空响应体，`LegacyCloudClient::decode()` 一律按 JSON 解析，于是规则在上游实际已创建、页面却报「返回的不是有效 JSON」，用户重试还会造成重复规则；现 2xx + 空响应体视为成功（返回 `['status' => 200]`），非 2xx 空响应体仍按失败。`CreateNatForwardingRequest` / `CreateServiceNatForwardingRequest` 的协议正则改为 `/\A[A-Za-z0-9_.+-]+\z/`，放行 `tcp+udp`，仍拒空格、分号、`&`、尖括号与换行。
- **NAT 能力探测与缓存**：① 冷启动探页次数 1 → 8（间隔 120ms、上限约 1 秒），最差主机单轮全失败率 7.8% → 1.7%——header 的「NAT转发」与模块页面两个信号会同时抖动甚至反相关，单次探测形同掷硬币。② `nat_supported=true` 仍缓存 300 秒，`false` 只缓存 20 秒（此前一次探不到会把 false 一起缓存满 5 分钟，客户刷多少次都看不到 tab）；③ 负向标记 600 秒 → 60 秒。生产复测 6 台 MW 主机 × 10 轮 nat tab：0/60 失败。
- **无障碍：对比度、可访问名与键盘焦点收敛**：品牌色 / 对比度 / placeholder 三层令牌修复（先在令牌层清，再修页面写法，最后才动组件结构），color-contrast 200+ → 0（生产复扫 20 次全 0）；深色模式 5 类对比度（白字压实底品牌色 3.10、状态标签 4.21 等）全修，12 页深色 color-contrast 归零；键盘 K2「Esc 后焦点丢失」0/12 → 12/12，K1 关闭态设置抽屉抢焦点、K3 表格焦点不可见一并修。TDesign 内部结构问题登记偏差并提上游 issue（#7135 Table、#7136 Menu、#7137 InputNumber/Textarea）。
- **控制台与管理端接口失败态与重试入口**：`shared/user-v3/components/DataState.vue` 补错误态与重试（+104 行），订单、支付、退款、服务、工单等页接上，`tests/e2e/error-state-retry.spec.ts`（308 行）覆盖；官网首页与报价接口失败时也给出错误态与重试入口。主文案固定走 `$t('common.listPage.loadFailed')`，具体原因放 `error-detail`。
- **后台文案里的花括号炸掉 vue-i18n，整页空白**：`legalContentHint` 写了 `{{site_name}}` 这类双层大括号（vue-i18n 不允许嵌套占位），两处 placeholder 用了裸 `{` 的 JSON 示例，vue-i18n 在初始化解析消息阶段就抛 `Not allowed nest placeholder`，整个 app 挂载中断——`/admin/site-info` 与 `/admin/site-hero` 完全没内容（`#app` 子节点 0）。代码示例型 placeholder 移出语言包、改由 `settings/index.vue` 内常量提供，两条 hint 改写为不含花括号的表述，四语言同步，全仓 `{{ }}` 嵌套清零。
- **多标签页之间登录态不同步**：令牌存 Cookie 不在 localStorage，`storage` 事件不触发，多标签间没有任何同步通道——A 标签退出或会话失效后，切回 B 标签继续操作才发现已被踢，体感是「莫名要重新登录」。管理端新增 `app/runtime/session.ts` 跨标签页守卫：切回标签时校验一次令牌，失效则 `reload` 交路由守卫重新判定（用 reload 而非路由跳转，不依赖 router 实例、不引入新事件协议）；登录页排除（否则无令牌会刷新死循环）、同一页面生命周期只 reload 一次、读 Cookie 失败静默返回交接口 401 链路。
- **官网 SEO 渲染的 404 与缓存键**：① `/solutions` 未进 SEO 渲染白名单，直接返回 404；② 内容详情不存在时改为落品牌 404 壳；③ 商品页 SEO 缓存键补 `SiteCatalogCacheInvalidator` 的目录版本——商品上架 / 下架 / 改价只 bump 目录版本、不 bump 内容版本，此前官网商品页要等 300 秒 TTL 才更新。
- **生产构建与文档链接的域名口径**：AI Skill 的 `{{console_url}}` 一度兜底成 `app.frontend_url`（官网地址），而官网 SPA 上没有 `/client/api-keys`，兜出来的链接点进去是白页——`AiSkillController::consoleUrl()` 现在只认 `app.console_url`，没配置就返回空串、文档里只留相对路径。`deploy/build-frontends.sh` 改成在生产机显式注入 `VITE_API_BASE_URL` 与 `VITE_CONSOLE_SITE_URL` 再构建（本地 `.env` 里留着模板演示域名，直接 `vite build` 上传等于把开发域名发布到生产，这条路径真实踩过一次），构建后校验入口 chunk 烧的基址必须等于期望值、并全量扫描 dist 里的 `coyjs.cn`，命中即失败；构建前再补一条提示「本机 env 仍是模板域名，已被注入值覆盖」。
- **CI 与镜像构建链路修复**：① 前端镜像补 `libatomic1`——pnpm 从 corepack 换成 npm 全局安装后 `@pnpm/exe` 是单文件二进制，`node:22-slim` 缺 `libatomic.so.1`，构建直接 exit 127；② `demo/fixtures` 未进 Docker 构建上下文，镜像在 `vue-tsc` 阶段报 TS2307（CI 一直是绿的，因为 CI 是完整仓库），新增 `check_frontend_build_context.mjs` 交叉比对三端 tsconfig paths / vite alias 的跨目录目标与 COPY 清单，并在 CI 与镜像流水线各加一次秒级校验；③ e2e 门禁补全构建期变量（`VITE_API_BASE_URL` / `VITE_BASE_URL` / `*_ASSET_BASE_URL` / `VITE_PUBLIC_SITE_URL` / `VITE_CONSOLE_SITE_URL` / `VITE_CONSOLE_BASE_PATH`，其中 `ASSET_BASE_URL` 必须保持 `/`，写成完整地址 preview 下会 404），此前 www 64 条、console 50 条全红在「element(s) not found」；④ webServer 直连 `node_modules/vite/bin/vite.js`，绕开 corepack 自动升级到 pnpm v12 后的 `ERR_PNPM_BAD_PM_VERSION`。
- **管理端走查五处缺陷与工单富文本兜底**：新增 `shared/content/richText.ts`——历史数据里有一部分工单消息 / 上游回填描述被整段 HTML 转义（库里存成 `&lt;!DOCTYPE html&gt;…`），此前管理员看到满屏实体字符；展示层识别「被转义 / 未转义的 HTML」后解码 + 白名单净化按富文本渲染，纯文本与普通 markdown 原样返回，只用 `&lt;p&gt;` 这类转义标签特征加白名单标签集判定（不能用「任意 `<xxx>`」判断，否则正文里写「填写 `<tag>` 即可」会被吞成空消息），且只在展示层处理、不改库不回写。另修媒体库缺失占位、标签页标题、面包屑首项、窄屏表格策略。
- **输入边界收口与外链安全属性**：console 首页「加入客服群」外链补 `rel="noopener noreferrer"`（三端其余外链都有，只这条漏了）；官网内容列表标题加 `overflow-wrap: anywhere`（标题可能是无空格超长串，原样式无换行策略会顶出容器）；工单列表 subject 列加 `ellipsis: true`（超长主题把行高撑成一大块）；开放接口 `billing_cycle` → `max:30`、`quote_token` → `max:120`，与客户端 `Invoice\StoreRequest` 口径对齐（此前只靠后续查表兜底）。
- **实例已过期却提示「即将到期」**：`expiresAt - now <= 7天` 把已过期（负数）也算「将到期」，现已过期显示红色提示并保留续费按钮、仅未来 7 天内显示黄色预警，控制台与管理端同步，四语文案补齐。
- **官网窄屏与布局缺陷集中收敛**：开源页窄屏栅格改 `minmax(0,1fr)`（不可断行长串把页面撑出横向滚动）、页脚为 Cookie 横幅自动让位（改走 body 级留白，兼容三种页脚形态，不再压住正文与按钮）、首页 AI 区块窄屏横向滚动条、首页分类 tabs 窄屏改横向滚动轨（折行孤字与贴边挤压一并解决）、落地页能力条 CTA 卡片改纵向堆叠（英文标题被挤成窄柱、链接贴边溢出）、商品网格 768 两列、提交工单弹窗限高内部滚动（提交按钮常驻可见）、轮播未选中标签改继承深色（浅底白字不可读）、配置长文案换行与底部抽屉圆角失效、官网默认域名兜底改生产并中性化测试占位。
- **其余轻微缺陷与文案口径集中收敛**：三端与插件可见文案统一为「智简魔方财务」（供应商与账单余额称谓收口，中英繁不再混排）、日志中心图标改用 `HistoryIcon`（与财务管理不再同图）、站点内容组 API 目录菜单改名消除与开放接口撞名、插件卡片动作文案走语言包、管理端实名双入口合并为单入口加面板内切换、控制台平板断点对齐与控制台细节五处、商品卡标题语义与目录按钮可访问名对齐、`useListPage` 与管理端列表页请求序号（旧响应不再覆盖新数据）、管理端 e2e 门禁并行度降到 2 且重试 2 次（其余两端保持 1 次）以吸收 4 核 runner 的假红。

## [v0.4.6] - 2026-11-09

v0.4.5 之后的累计发布（16 个提交）。主题是**魔方云（DCIMS）直连上游插件落地**、**流量包双通道与成本价加价**、**魔方财务 3.8.0 兼容层收口**，以及**插件装载顺序不再跟随文件系统**。

### 新增

- **魔方财务上游版本档位**：供应商表单新增「接口版本」（自动探测 / 3.7.6 及更早 / 3.8.0 及以后）与「走 /v1 接口」（自动 / 强制开启 / 关闭），落在 `supplier_plugin_bindings.config_json` 的 `provider_config` 里，老记录不迁移、缺省即自动探测
- **商品配置双通道自动回退**：新增 `ZjmfProductConfigGateway`，优先 `api/product/prodetail`（3.7.6 → 3.8.0 都在），失败自动换 `cart/get_product_config`（老站），并把走通的那条按供应商记 6 小时；`prodetail` 返回体归一成 `cart/get_product_config` 的老结构，所有既有解析代码零改动
- **批量商品配置合并请求**：`prodetail` 支持一次带多个 `pids`，价格/配置项/库存同步从「每商品一次请求」变成「每批一次请求」
- **同步推送签名 v2**：新增 `ZjmfSyncSignature`（3.8.0 的 HMAC-SHA256 规范化载荷算法）；本系统作为上游向下游推送 `api/host/sync` 时先发 v2，下游回「签名验证失败」再自动回退 legacy；作为下游接收 `api/host/sync`、`api/ticket_reply/sync` 时两代签名都收，v2 额外校验时间戳（±300 秒）与 32 位 nonce 并做重放拦截
- **流量包加价**：目录项新增 `cost_price`（上游成本价）、`markup_type`（不加价 / 按比例 / 固定）、`markup_value`，售价一律由「成本 + 加价」算出（`SettingService::applyTrafficPackageMarkup`，与后台前端同一套算法）；一键对接从上游拉档位时按当前分组规则直接生成售价，老数据缺省不加价、原价不动
- **上游侧流量包通道**：本系统作为上游时，魔方财务可以在站内买流量包——`/host/header` 下发 `data.dcim.flowpacket` 档位（`id` 复用流量值 GB），`/dcim/buy_flow_packet` 按档位建账单并按 `idempotency_key` 幂等，付款仍走 `/apply_credit`，支付后复用站内同一套链路向供应商真实采购；3.8.0 额外支持 `GET /dcim/flow_packet_order_status` 的 `Unpaid/Pending/Paid` 三态
- **一键对接拉流量包改异步**：`POST /products/traffic-package-pulls` 立即返回任务号，`GET /products/traffic-package-pulls/{task}` 轮询进度（阶段文案 + 百分比），管理端改成进度条轮询；`QUEUE_CONNECTION=sync` 时仍就地执行并保留原来的 `source/traffic/packages` 平铺结构
- **存量流量包目录回填命令**：`php artisan traffic:backfill-catalog` 按商品分类跑一遍与一键对接相同的拉取逻辑写入目录（成本价 + 加价，上游没报价的档位写 `enabled=0`），`--repair-config` 只补空串与「两种模式都关」的坏配置，不动总开关
- **控制台「配置项升级」入口**：服务控制台头部「更多 → 规格升级」原来点了没反应，现在打开对话框展示当前配置、可选目标与补差价，确认后生成升级账单并跳转支付；上游没有可用配置时给空态提示
- **魔方云（DCIMS）直连上游插件**：新增 `mofang_cloud_api` 供应商类型，按供应商配置的「接口代际」分别对接魔方云老版 `/v1`（账号密码换 `access-token`、表单编码、401 重登重放、响应体无信封）与新版 `/api/v1`（AppID/AppSecret 双 HMAC 签名、JSON 报文、`status|code` 信封），两代的端点路径与鉴权方式互不混用；选「自动分辨」时先探新版再试老版，结果按供应商缓存 1 小时。支持下单开通（老版 `POST /v1/clouds`，新版 `POST /server/auto_assign` 后补装系统，开通前先按「客户名前缀 + 本地用户 ID」确保上游客户存在）、流量包购买、实例详情、开机/关机/重启、VNC、改密、重装与镜像列表、救援、任务进度、流量用量与曲线、暂停/恢复/删除、镜像与区域目录、安全组与 NAT 转发；批量状态同步复用同一套归一化结构。新版接口没有的能力（强制断电/强制重启、安全组、NAT、区域、监控统计）显式报可读错误，不发注定 404 的请求
- **魔方云插件补齐快照/ISO/安全组写/改配**：老版 `/v1` 侧新增快照与备份（列表/创建/删除/回滚）、ISO 挂载与卸载、启动项（硬盘/光驱优先）、安全组全套写操作（建组/删组/建规则/删规则/应用）与改配（CPU、内存、进/出带宽、流量上限、附加 IPv4/IPv6、数据盘扩容或新建、快照与备份配额）；安全组每个写操作都先校验「组属于该实例的归属客户」、删规则再校验「规则属于该组」，因为驱动用单个面板账号管着上游所有客户。新版 `/api/v1` 侧只放开带宽、流量上限与附加 IP，CPU/内存/磁盘/快照配额在该代没有端点，逐项给中文原因且一个请求都不发；多端点部分失败时消息里带「已生效」前缀。平台侧：控制台新增「快照/备份」与「ISO」两个面板（三态与安全组一致，能力标志位 `snapshot_supported`/`iso_supported` 由驱动具名方法决定，与自定义 HTML 模块无关），安全组与 NAT 的写操作改为能力驱动（驱动有原生方法就走原生，zjmf 适配器行为不变），改配只在管理端开放（`POST /admin/v2/users/{user}/services/{service}/host-config`），因为本平台没有按配置项补差价的上游改配订单模型
- **演示站（纯静态，无后端）**：`demo/` 独立 EdgeOne Pages 项目，根目录 `demo/`。`/` 是系统首页
  （用户端 `base=/`），`/console/`、`/admin/` 各在自己子路径，`/start/` 是说明页（三端入口、
  演示账号、使用须知）。三端在 `VITE_DEMO_MODE=true` 下把 axios adapter 换成不出网的传输层，
  按 `METHOD /path` 命中 `demo/fixtures` 的示例数据（基础数据一套，派生三端：控制台 47 条、
  管理端 105 条、用户端 67 条）；写操作假成功，危险动作返回业务错误。演示构建改用 hash 路由
  （静态托管下 deep link 不依赖服务端回退），右下角挂注入式导览浮层做三端互跳并写清账号，
  控制台登录页预填演示凭据、管理端在 demo 模式直接进看板；官网 hero 增加三端直链。
  冒烟用例入库（`tests/e2e/demo/`，默认套件 `testIgnore` 排除）。

### 优化

- **实例概览信息补齐**：流量改成「已用 / 总量 + 百分比进度条」，操作系统显示真实系统名（取 `specs[].key=os` 的 value，不再显示上游 os ID），并把它旁边的「重装系统」「重置密码」入口提到操作系统同一行；连接端口在上游没下发时按机器类产品兜底 22
- **本地增量验证脚本**：新增 `pnpm run verify:changed`——按改动文件跑语法检查、只分析改动文件的 phpstan、命中相关测试、改动到的前端才构建、文档改动才校验；同一批改动从「全量十几分钟」降到约 105 秒
- **本地验证入口口径修正**：`php artisan test` 与 `phpstan` 会按 `.env` 连开发库（本机那个连接 40 秒级），同一个 7 条测试的文件 artisan 48.1 秒 / `vendor/bin/phpunit` 5.2 秒，phpstan 单文件 90.3 秒 / 带 `APP_ENV=testing` 6.3 秒；文档已改成正确口径
- **账单余额支付走全版本通道**：`/apply_credit`（3.7.6 → 3.8.0 都在）优先、`/v1/invoices/{id}/fund`（仅老版本）兜底；上游回「账单已处理」归一成 `already_paid` 成功，幂等重试不再被判失败
- **`/v1/user` 降级**：3.8.0+ 没有 `/v1/user` 时改用 `/cart/credit` 拼等价结构，供应商卡片与余额同步照常
- **`/v1` 明确的报错**：升级配置/升级套餐这类只有 `/v1` 才有入口的操作，在关闭 `/v1` 或实测 404 后直接给出「请到供应商后台手工操作，或把接口版本设为 3.7.6」的提示，不再抛「供应商接口返回异常页面（HTTP 404）」

### 修复

- **插件装载顺序跟着文件系统走，Linux 上随机致命错误**：`PluginFileLoader` 原来按文件系统返回顺序 `require` 每个 PHP 文件——NTFS 大体按文件名，ext4 走目录哈希，于是魔方云插件把 `CloudApiClient` / `CloudOperations` 接口与实现类放进同一个 `lib/` 之后，本地全绿、CI 上却是 `Interface "..." not found`（PHP 在**声明期**就解析 `implements`），从插件落地那三个提交起一路挡红主线。现在先按路径排序、把声明了接口 / trait / enum 的文件整批提前装载，再装载其余文件；`backend/tests/Unit/PluginFileLoaderDeclarationOrderTest.php` 用「实现类文件名排在接口前面」的临时目录把这条钉死，`docs/develop/plugins/` 的加载顺序说明同步改写
- **供应商升级到 3.8.0 后整批商品开不出来**：3.8.0 删除了 openapi 的整套 `/v1/*`，并把 `cart/get_product_config` 挂上「仅下游 API 账号可用」的 `UpstreamApiCheck`（部分商家直接删掉该路由），导致商品配置读不到、库存同步静默失败、付完款的订单开不出来
- **降级会建出负金额账单**：配置升级的差价直接取上游 `amount_total`，负数会被支付链路算成「无需支付」并直接置为已付，等于白送一次降配；现在 `amount_total < 0` 直接回业务错误并提示走人工

## [v0.4.5] - 2026-11-07

v0.4.4 之后的累计发布（28 个提交）。主题是**自助退款插件与上游对账口径对齐**、**账户策略与支付渠道统一**、**CI 恢复可用并接入后端测试**，以及**浏览与库存路径全面去掉上游同步等待**。

### 新增

- **自助退款插件**（`addons/auto_refund`）：复刻上游 AutoRefund 的四种退款类型（人工 / 自动 / `api.php` 插件对接 / 上游 API 工单）、三种退款规则（按时长 / 按月 / 全额）、三种退款要求与逐商品策略；控制台出「退款中心」，管理端出「自助退款 → 商品策略」与申请台账。结算仍走既有 `UserService::refundService()`，受账单可退上限保护；取消只对桥接通道开放
- **商品定价「按月价一键同步到其他周期」**（#77）：预览按 月价 ×1/3/6/12 换算，可勾选目标周期、可跳过已有价格，结果按「覆盖 / 跳过」分列回报
- **账户策略可配置**：强制实名 / 手机 / 邮箱三项开关（默认关，升级不改存量行为），收敛到 `AccountPolicyService` 唯一判据，只拦下单、支付、充值、提现；`auth/info` 下发缺失项，控制台据此给提示条与 40301 直达按钮
- **后端测试进 CI**：新增 `backend-tests` 作业（MySQL 8 + Redis 7），插件 / 单元 / 功能三套共 2300 余条
- **`audit:admin-routes` 权限审计命令**：解析已注册 admin 路由的鉴权中间件，缺权限、重复权限码、未知权限码判红，「权限表里有但没有任何路由在用」只报告；已挂进 CI
- **三端 CSP**：`index.html` meta 兜底 + `deploy/nginx/frontend-csp.conf` 响应头片段（`frame-ancestors` 只能进响应头），dev 环境由 Vite 插件注入实际 API origin
- **0 元账单自动收口**：不建支付流水、不动余额，收口后照常履约，且不再被「未支付超时」取消
- **支付渠道投影统一**：余额 / 免费 / 第三方三种情形共用一套字段与文案，客户端订单详情补上 `payment_summary`

### 优化

- **浏览与库存接口不再同步等上游**：新鲜 15 秒 / 陈旧 900 秒 / 失败退避 60 秒三层缓存，请求内零网络调用；命中陈旧时异步推一次后台同步（同供应商 60 秒去重，同步驱动下不推）；只有真取到上游值才回写快照，扣除在途预留后的净值永不落库。下单 strict 校验保留，退避窗口内直接失败不放行
- **邮件与站内通知投递**：失败分类（永久失败一次判死、可重试按 30/120/300 秒退避）、空收件人跳过且不拖累同批其他收件人、同一次投递按 key 合并成一条日志；收件箱分页改 `count()` + `limit`，不再整表进内存
- **调度运行日志**：按「任务 + 时间片」指纹去重（唯一索引保证并发下同槽只有一条 running），`skipped` 与 `failed` 分离，失败原因带异常类、任务、槽位与第几次尝试
- **管理端列表页请求序号**：`useListPage` 与四个页面，旧响应不再覆盖新数据
- **服务实例权限码解耦**：新增 `service.view` / `service.manage`，批量改实例主机名与 `os-options` 不再借 `user.manage`
- **项目官网首页**：徽章墙换成实时徽章 + Star 走势 + 贡献者头像墙 + 语言构成，文案只讲项目本身

### 修复

- **上游账单支付状态误读**：`/v1/invoices/{id}` 的支付状态在 `data.invoices.status`，按顶层业务码 200 读会恒判「未付」，于是对已付账单再补付、上游回 400「Bill paid」，幂等回查直接失败；同时账单查询与 fund 改用带 HTTP 状态的请求，5xx 且业务码正常不再被误判成已付
- **开通检查点被失败回写抹掉**：重试时只剩 token 可依，账单与实例标识双丢，只能重开一单；现在失败回写会先回库取最新快照再合并
- **商品配置项选项塌缩**：可见 sub 只有 1 个时会退回 `parameter` 拼串，导致「美国数据中心【原生】/【非原生】」这类区域变体只剩一个；`option_type=20`（单选框-层级联动）还会被当成数量型渲染成数字框
- **兼容上游 `semi_annual` 周期键**：命不中会落回月付，价格按 1/3 算错
- **插件用例与共享测试库耦合**：改为翻页取全量与按条预算，不再随测试库里商品数量随机变红
- **死代码清理**：删掉零引用的 `EmailLog` / `NotificationLog` 模型与零路由使用的 `EnsureEmailIsVerified` 中间件
- **CI 恢复可用**：门禁改为推送与 PR 触发（此前只有手动触发，等于从不运行），全仓 Pint 格式化、刷新 PHPStan 基线、修掉前端 lint 阻塞，测试作业补齐运行期目录与 Redis 服务

## [v0.4.4] - 2026-11-01

v0.4.3 之后的累计发布（60 个提交）。主题是**插件市场支持 monorepo 条目**、**AI 助手整体插件化与导购口径**、**列表与商品目录查询的性能收口**、**资金与库存一致性修复**，以及**项目官网首页上线真实系统截图与项目动态**。

### 修复

- **资金与库存一致性（一轮专项）**：① 下单时的库存校验从事务行锁里移出，账单清理改成分批执行并排除续费单，自动续费改用滚动窗口，避免漏扫导致的永久漏续；② 库存回补统一按结账时写入的快照扣减，履约锁竞争不再直接失败而是转队列重试，堵住「用户付了钱、库存却虚增或吞单」的两头跑法；③ 商品库存缓存放宽到 60 秒、上游请求超时硬钳到 60 秒，慢上游不再拖死队列 worker
- **异常响应不再被同步 Sentry 上报拖慢约 2 秒**：上报改为不阻塞响应，同时消掉管理端列表的逐行查询
- **资金流水空指针与上游错误被掩盖**：流水汇总在缺少关联记录时直接崩、上游原始错误被包装成通用文案；同时新增请求耗时采样，并治理了日志膨胀
- **清理任务锁 TTL 与孤儿单告警**：锁的 TTL 对齐任务实际耗时，避免上一轮还没结束下一轮就拿不到锁；孤儿单告警升为 error 并写明「只告警不重试」
- **官网商品列表缓存失败时留日志**：`Cache::tags()->remember()` 抛错原本静默回退查库，线上表现是「接口一直慢」却毫无线索；现在记一条含异常类与消息的 warning，缓存不可用不影响功能
- **管理端日志详情空值崩溃与代理折扣价泄露**：日志详情缺字段时直接抛错；代理折扣价被下发到不该看到它的角色
- **工单列表整页只有一张工单带回复**：回复预加载误用了 `limit(1)`，改为按当前页工单 id 批量预载
- **商品必须选三级分类、上传接口不再直接 500**：未选三级分类时给出可操作提示；上传接口在缺 `ext-fileinfo` 或文件类型不支持时改为业务错误而不是 500
- **官网没有公告时不再渲染「资讯动态」空区块**
- **markdown 列表符号被全局 reset 清掉**：补回 `list-style`，顺带统一管理端会话审计抽屉的排版
- **服务生命周期任务收窄扫描窗口并分批**：避免对着整个暂停集合做无界扫描
- **实例详情「远程地址」长期是 `--`**：前端 `isNatConsole()` 按 `console_template=port_mapping`
  判定「这是 NAT 控制台」并显示「远程地址」，后端 `shouldFetchNatRemote()` 却只认商品类型与
  关键词（云电脑 / 云桌面 / cloud pc……），于是被运营标成「端口映射控制台」的 NAT 游戏云
  （`product_type=game_cloud`，分组名里没有这些关键词）永远不去抓 `servicedetail?action=nat`——
  而上游官方 API 的 `dedicatedip` / `assignedips` 对 NAT 机器本来就是空，两处一叠加就是
  「远程地址」长期 `--`。现后端补上 `console_template=port_mapping` 这一口径，实例 3965
  （上游主机 9132）实测可取到 `43.249.194.227:10015`
- **商品「控制台面板」保存成功、刷新又变回通用计算**：详情接口把模板放在
  `configuration.console_template` 下，管理端 `normalizeV2ProductDetail()` 只平铺了
  `config_options`，漏掉这个键——编辑页永远读到 `undefined` 并被归一成 `compute`。
  于是「切成端口映射控制台、提示保存成功、刷新还是通用计算」，更麻烦的是管理员在编辑页
  改任何其它字段时提交的 `console_template` 都是 `compute`，会把库里正确的值覆盖掉。
  现按详情结构补上映射；同时「批量设置控制台类型」弹窗不再默认选中通用计算（商品列表接口
  不下发该列，预填不了现有值，默认选中等于「点开看一眼再点确认」就把选中商品批量重置），
  没选时直接提示并不发请求
- **官网重新可被抓取**：官网是 SPA，裸壳 `index.html` 带 `noindex, nofollow`，正文由 API 站点动态渲染后注入。生产 nginx 未按《四端 Nginx 伪静态配置》配置 SEO 转发，爬虫拿到的始终是带 `noindex` 的空壳，首页、落地页、商品详情页全部进不了索引；同时后端取前端壳的默认地址是 Docker 服务名 `frontends:8081`，源码部署下渲染直接 500。现按文档补齐官网转发规则、源码部署改用 `file://` 读本机构建产物，并把在售商品详情页纳入 sitemap
- **已支付续费不再被永久拦截**：上游续费已付款成功、但本地履约记账在后续写入中丢失时，
  同周期续费会一直被「该周期已有一笔正在处理的续费（已支付）」挡在门外且没有自愈入口。
  现在续费建单前会先按上游账单号对账：上游已收款则按上游结果补齐履约并放行，
  对账不通过（上游不可达、账单号未知）才维持拦截，既不放过也不重复提交上游续费。
- **到期时间以上游口径为准**：已履约续费的到期时间不再被本地估算（支付时间 + 周期）覆盖，
  上游给多久就按多久生效，避免凭空多给或少给周期。
- **后台同步了商品描述，前台卡片却还是旧的**：两个缺陷叠在一起。① 官网商品卡的响应缓存
  （`ProductGroupController::products` / `catalog`，按标签 `site-products` 存 60 / 300 秒）
  键里不含目录版本号，只有 `SiteCatalogCacheInvalidator::flush()` 漏清这个标签，而管理端
  保存商品走 `Product::withoutEvents()` 不触发模型事件那条失效链——于是后台任何商品保存，
  卡片最长 300 秒都还在展示旧描述；② 「从上游同步」三个入口无论结果如何都回
  「商品描述同步完成」，「上游商品没有描述」「目录里已找不到该商品」「拉取目录失败」
  以及「上游与本地逐字一致、什么都没改」全被报成成功。现失效入口统一清标签缓存并收敛了
  三处重复实现；同步接口按真实结果返回 `outcome`（synced / unchanged / skipped / failed /
  partial）与对应提示，前端按成功 / 警告 / 失败三档提示并直接说明「为什么没变」
- **保存商品不再抹掉描述**：`description` 此前是 `sanitize($data['description'] ?? null)`
  无条件回写，任何不携带该字段的保存（前端详情接口失败后表单里是空串、脚本按最小字段集
  改商品）都会把描述写成空串，前台随即退回 `remark` 里的旧上游描述。现在只有提交里真的
  带了 `description` 才动这一列
- **停用/卸载插件后侧栏与调度仍留着死入口**：AI 助手的接口由 `addons/ai_assistant` 插件的
  Provider 注册，插件一停用这些接口就整体 404，但管理端侧栏的「AI 助手」分组、`/admin/ai/*`
  路由、以及核心 `routes/console.php` 里那条 `ai:prune-conversations` 调度都无条件存在——
  点进去是一串报错，每天 04:40 还稳定产生一条「命令不存在」的失败记录。现新增
  `App\Support\OptionalFeature`（口径：已安装且已启用），管理端登录/取用户信息接口下发
  `features`，前端侧栏分组与路由 `meta.requiresFeature` 按它隐藏并拦下直接访问；
  那条调度则改为**插件清单声明**（`info.extra.scheduled_tasks` → 心跳 15 分钟槽位），
  核心 `routes/console.php` 里不再出现本插件任何命令。插件规范文档（`docs/develop/plugins/index.md`
  第 7/9 节）补上「核心不得 schedule 插件命令」与「核心必须为插件提供的入口收口」两条
- **插件市场支持 monorepo 条目**：索引规范一直写着「插件随主仓发布就用 `repo` + `path` + `ref`」，
  但安装器 `PluginMarketService::downloadArchive()` 只读 `repo` / `tag` / `sha`，`path` / `ref`
  在代码里从未被引用——这类条目执行 `plugin:market:install` 会直接报「缺少 tag/sha」。
  现补齐：`path` / `ref` 进入条目归一化；`{ref}` 按 `sha` → `refs/tags/{tag}` → `refs/heads/{ref}`
  解析，三者皆无时报可读错误；带 `path` 时按声明子目录**精确落位**（monorepo 存档里每个插件
  的 `config.php` 深度相同，原先「取深度最小」会挑到另一个插件）；`path` 逐段校验并拒绝 `..`
  与绝对路径；monorepo 整仓下载单独的超时上限（`PLUGIN_MARKET_MONOREPO_TIMEOUT`，默认 120 秒）。
  另有 `PluginMarketMonorepoEntryTest` 锁住这四条
- **插件市场索引的 `ai_assistant` 条目改为可安装形态**：原条目是 monorepo 形态且落在上面那个
  缺口上。现改为指向独立发行镜像仓 + `tag v1.1.0` + `sha` 审核锁定，`version` 同步到 1.1.0；
  索引 README 补齐「两种条目形态各自的要求」
- **AI 助手插件按插件规范补齐**：会话清理从核心调度改为清单声明的
  `Automation/AiPruneConversationsTask`（逻辑抽到 `Services/AiConversationPruner`，与运维命令
  `ai:prune-conversations` 共用一份）；插件开发指南补记「大插件用 `src/` + `logic/autoload.php`
  自注册 PSR-4」的正式做法（核心加载器按目录顺序 `require`，子类先于接口加载会 fatal）；
  插件清单补齐 `extra.scheduled_tasks`；`ai_assistant` 补进指南第 11 节插件包清单与第 12 节
  说明文档索引
- **脚手架模板（`plugin:make` / 独立模板仓库同源）补上踩过的坑**：生成的 README 现在自带
  「配置在清单里由管理端渲染」「周期任务走 `extra.scheduled_tasks`」「不要做的事（不注册系统级
  路由/调度/中间件、不建表带迁移、不让核心无条件引用插件）」三块约定，并新增
  `PluginMakeCommandTest` 锁死模板契约（文件齐全 / 清单可 require / `--task` 真写进清单 /
  README 不留占位符）——此前模板没有任何回归，改一处两边就开始漂
- **站点商品查询补选描述列**：`ProductSiteService` 的分组商品与选购页商品详情两处显式
  `select` 漏选 `products.description`（此前 `ProductGroupV2QueryService::paginateSiteProducts`
  与 `ProductV2QueryService::siteProductListColumns` 已修过同一处），描述服务会静默退回
  255 字节的 `remark`

### 新增

- **官网商品列表接口加 60 秒目录缓存**：按筛选条件与登录态缓存完整分页响应体，写进 `site-products` 标签，命中后只剩一次 Redis 读。`GET /api/v2/site/products` 生产实测 350–420ms（9 条 SQL 约 110ms + 逐条资源组装约 290ms）降到毫秒级；商品与分组变更时按标签整体失效，改价与上下架立即生效。测试环境透传，避免事务回滚后商品 id 复用读到上一次的快照
- **魔方财务上游商品目录接口加缓存**：按目录版本号缓存 `infos` / `all` / `details` 响应，商品或三级分组保存 / 删除时自增版本号立即失效，60 秒 TTL 兜底直接改库的情况；同时把 `all()` 的逐分组查库改成一次 `whereIn`、`config()` / `trialLimit()` 改为按 id 直查。生产实测（809 个上架商品）`infos` 583ms → 约 3ms、`all` 763ms → 约 4ms
- **请求耗时采样**：每个 API 响应带 `X-Response-Time-Ms` 头；PHP 侧单请求耗时超过 `SLOW_REQUEST_THRESHOLD_MS`（默认 1000ms）记一条慢请求告警，设为 0 只保留响应头不写日志
- **AI 助手三端统一机器人头**：浮球、抽屉头、消息头像、空状态、独立页头与侧栏菜单图标换成同一份内联 SVG 机器人头；浮球统一 52px 加品牌渐变，控制台抽屉 420/380/360/100% 分档、独立页左栏 260/200/折叠，输入区粘底、textarea 40–168px、移动端发送键改纯图标；权限文案三端统一为「仅可查看 / 完全权限 / 自动审批（beta）」
- **雨云（RCS）上游对接模块**：新增服务端插件 `backend/plugins/servers/rainyun_rcs/`（目录拉取、计费、绑定、API 客户端、控制台动作与配置），并补齐上游契约——控制台购买履约、浏览器控制台、本地控制台动作、重装超时——以及支付流程与服务控制台区域（区域/电源/VNC）的兼容；同时新增试用周期相关配置。自带 27 条 Feature 测试（`RainyunRcsPluginTest` / `RainyunRcsPurchaseTest`，覆盖控制台类型、签名地址、跨供应商越权、重复履约与退款单据），随本版收录
- **商品描述可同步上游**：管理端商品列表的行操作与批量操作新增「同步上游描述」，按供应商拉一次上游目录、按上游商品 id 命中后把描述归一（解码实体 → 补列表容器 → 富文本白名单）覆盖到 `products.description` 并记录 `description_synced_at`；未绑定上游、供应商不支持目录能力、上游目录已无该商品的，逐条返回跳过原因，不中断整批
- **二级 / 三级分组批量同步描述**：分组菜单新增「同步上游描述」与「同步设置」；「同步设置」弹窗可批量开关该分组下商品（含其下三级分组）的「描述自动同步」，并展示受影响商品数
- **商品描述自动同步（定时）**：新增 `products.description_sync_enabled` 开关与 `description_synced_at` 列；开启后由新增的心跳任务「商品描述同步」按 `automation.product_description_sync_schedule_mode` / `_time` 的节拍刷新（节拍在管理端「系统设置 → 自动化」里配置，沿用既有 `AutomationScheduleExpression` 词表）；未开启的商品不会被定时任务触碰，人工填写的描述也不会被静默覆盖
- **商品配置页可直接操作描述**：管理端商品编辑页的描述分区新增「自动同步」开关与「从上游同步」按钮，开关改动即保存到商品级开关，从上游同步后会重新拉一次只读描述把自动生成结果与来源一起刷新；全局节拍放在「系统设置 → 自动化 → 商品描述同步」，与既有服务生命周期 / 账单维护的节拍同构
- **项目官网首页（site-web）**：新增独立营销站 `site-web/`（Astro 静态构建、零客户端 JS），四语言（简中 / 繁中 / 繁港 / 英文）预渲染页与 hreflang，明 / 暗 / 跟随系统三态主题，合作伙伴 Logo 墙与在线演示入口（二五云）；部署在 EdgeOne Pages 独立项目，域名为 `www.turaidc.com`。README 的 Trusted Partners 同步新增山水画路
- **官网首页换成真实系统截图 + 项目动态**：Hero 右侧手写的界面示意图（图注自认「数值为占位」）换成二五云线上站点的商品选购页实拍，截图由 `site-web/scripts/capture-shots.mjs` 用无头 Chrome 打开线上站点截取，产物 `public/shots/catalog.webp` 入库，构建不依赖浏览器与网络；新增「项目动态」区块，展示最新 release 版本号与发布日期、Star / Fork / 未关闭 issue / 许可 / 最近提交五项徽章与近五版记录，数据由 `scripts/fetch-github.mjs` 挂在 `prebuild` 上抓取并写进 `src/data/github.json`，抓不到就沿用上一次快照
- **描述来源口径收敛**：上游描述归一此前在导入路径与 remark 兜底各有一份实现，现抽到 `ProductDescriptionService::normalizeUpstreamHtml()` 统一供给，两条路径对同一段上游 HTML 产出同一结果
- **AI 助手改成会卖东西的导购**：① 商品类工具（`search_products` / `get_product_detail` /
  `quote_price`）现在统一输出「区域 · 机房/线路 · 规格」的完整叫法、分组全路径与官网链接——
  此前只把 `custom_display_name`（如 `2核2G20Mbps`）交给模型，用户根本看不出是哪台机器、
  在哪个区；② `search_products` 的关键词同时匹配**分组名**，「有没有香港的」这类问句里
  没有一个字出现在商品名上，此前永远搜不到；③ 系统提示改成真人售前口径：先问需求再给
  2-3 个候选、多候选用表格对比（区域/机房 | 规格 | 月付 | 购买）、每次推荐必须带
  `[名称](配置页链接)`，禁止只报规格或只报价格、禁止自己拼链接

### 优化

- **表结构探测统一走 `DatabaseSchema` 记忆化**：插件注册表 / 提供者 / 配置仓库、供应商 Resource 与 Service 模型、驱动绑定解析器、易支付客服端、Payment / EmailLog / SmsLog 等十余处 `integration_plugins` 之类的表结构探测，从「每个模型每请求一次」收敛到「每请求一次」，测试起点统一重置缓存
- **列表页整页只读作用域 + 批量预载**：管理端服务列表预载运行时与连接快照、上游绑定一次 join 取代逐行四表 join；客户端服务列表与账单列表预载上游绑定、支付回调与快照；服务详情先按缓存键做一次轻量查询，命中后不再预载七个关系
- **商品目录查询按组缓存**：代理折扣改为请求级缓存、折扣组按组缓存，目录页每张商品卡的重复查询压到一次
- **AI 助手整体插件化到 `addons/ai_assistant`**：控制器 / 请求 / 服务 / 工具 / 驱动 / 模型 / 命令整体迁入插件目录，旧路径删除不留空壳，16 条 AI 路由的方法、路径、名称、中间件逐条不变；新增通用契约 `PluginLifecycleInterface` 与 `PluginLifecycleRunner`（v1 插件无 lifecycle 时 no-op），内置插件登记迁移让老实例 `migrate` 后自动登记并启用，`ai_*` 四张表仍由核心迁移创建
- **管理端设置信息架构统一**：清掉死 tab，字段命名改为自解释，描述与控件分行，保存条吸底
- **日志默认按天切分**：`LOG_STACK` 默认 `daily`（`single` 会让 `laravel.log` 无限增长，实测线上单文件涨到 1.2GB），`LOG_LEVEL` 由配置推导为 `info`，避免 `debug` 把上游完整响应体逐条落盘
- **AI 回复流式期间就解析 markdown**：此前流式过程中按纯文本渲染，表格、列表、代码块要等
  整段结束才成形，长回答看起来像「卡住不动，然后突然全出来」。现在正文全程走 markdown-it，
  配合解析结果缓存（同一段内容只解析一次，上限 80 条按插入顺序淘汰）与挂在最后一个块元素上
  的行内光标，表格在生成途中就能读

### 移除

本版清掉了一批长期无人引用、但仍占维护面积的历史结构，行为不变（已确认全仓无调用方）：

- **V1 站点控制器与配套 Resource**：7 个无引用文件；站点侧只剩 `Site/V2` 一条链路
- **V1 集成层与旧控制台遗留类**：10 个无引用类与接口
- **shared 层与三端内的死代码**：另有三个无引用的商品 Resource，连同 `phpstan` baseline 里的陈旧条目一并清理
- **黑洞与历史迁移配置**：无引用的 `config/*_migration.php` 与对应 env 键（`ACCOUNT_MIGRATION_*`、`CATALOG_MIGRATION_*`、`CONTENT_SYSTEM_MIGRATION_*`、`IDENTITY_MIGRATION_*`、`SERVICE_MIGRATION_*`、`TRADE_MIGRATION_*`），`FRONTEND_DIST_PATH` 一并移除

## [v0.4.3] - 2026-10-22

v0.4.2 之后的累计发布（78 个提交）。主题是**选购页目录导航与分组侧栏重做**、**商品与实例术语统一**、**上游绑定切换与状态同步提速**、**三端 i18n 与页面巡检收口**，以及 **CLA 双许可与商业授权合规落地**与 **PHP 紧急安全补丁收口**。

### 新增

- **CLA 签署记录与历史贡献覆盖清单落地**：新增内部件 `docs/internal/legal/cla-signing-register.md`，把 `CLA.md` 与可行性核对里承诺的「贡献者签署记录 + 历史贡献覆盖清单」落成可核对的文件——按 git 全量历史（1171 次提交、2892 个跟踪文件）归并出 13 个身份组：3 个项目方身份组（待书面确认归属）、9 个外部贡献者组、1 个来源待核实；列出仅由未签署外部贡献者写过、当前仍在仓库的 156 个文件，作为商业许可版本的默认排除范围（核心运行时 45、测试 31、插件 25、前端 13、迁移 11、部署 10，其余为文档与配置），并给出补签流程与商业交付前的核对清单
- **CLA 与 AGPL + 商业双许可**：新增 `CLA.md`（个人/组织贡献者许可，明确允许项目方以 AGPL 与商业许可双许可分发）、`LICENSE-COMMERCIAL.md`（200 元/年、按组织与生产部署计、可闭源使用并免除 AGPL 第 13 条义务）、`CODE_OF_CONDUCT.md`、`SECURITY.md` 与 `docs/guide/licensing.md`；README 许可章节改为双许可口径。官网新增 `/open-source` 页面与页脚「开源版本 / 开源仓库」入口，说明 AGPL 强制开源义务、源码获取方式（GitHub / `git clone` / Release 源码包）与商业授权联系方式
- **一级分组（商品种类）URL 标识可自定义**：后台「管理商品种类」新增「URL 标识（slug）」字段，用于商品页地址 `/products/{slug}/...`，只允许 2-60 位小写字母、数字与短横线且不能是纯数字；留空自动按内部 code 生成。目录同步不再覆盖已有 slug，改完后旧链接仍可用
- **生产一级分组 slug 整理**：`vps → cloud-server`、`dedicated（游戏云）→ game-cloud`、`hosting → web-hosting`、`domain（云电脑）→ cloud-desktop`、`type_hopdwk（面板游戏云）→ panel-game-cloud`、`type_xo7hkf（轻量云）→ light-cloud`、`invalid_products → invalid-products`；`bare-metal` / `nat` / `isp` / `cdn` / `other` 保持。旧 code 链接由前端双匹配后自动规范成新地址

### 优化

- **官网加载统一为骨架动画**：移除页面级 `v-loading` 遮罩与转圈，首屏 `#app-splash`、顶栏用户区、路由切换、首页各 section、帮助/公告/关于/联系/SEO 落地页与移动端抽屉统一使用与真实布局同尺寸的骨架扫光（1.2s），`prefers-reduced-motion` 下静止；异步内容到达后原地替换，不再白屏或整页遮罩
- **术语统一为「商品 / 实例」**：三端 12 个语言包 842 处文案与菜单/路由 20 处口径统一——销售对象一律「商品」（Product），开通后对象一律「实例」（Instance），保留「服务条款 / 客服 / 服务器 / 服务支持」等固定搭配；SEO 落地页 CTA 与内容搜索关键词同步修正
- **侧栏商品目录动画重做**：目录两栏内层固定展开宽度，收起改为裁切 + 位移 + 淡出（260ms `cubic-bezier(.4,0,.2,1)`），宽度过渡期间文字不再被逐帧挤扁；一级分组折叠时文字区定宽淡出、图标滑到窄栏中心；手机端抽屉内目录钻取/返回改为 240ms 淡入上移，开关图标与手机入口箭头补旋转反馈
- **一级分组图标收口到内置图标库**：管理端移除媒体库图片上传/图片地址入口，只保留 TDesign 图标选择器；`ProductGroupIcon` 解析优先级改为 `icon → icon_text → 缩写`，历史值（Platform / Gamepad / Grid / Node / Network 等）统一归一为真实 kebab 图标名，`icon_image` 列保留但不再渲染与写入。生产按分组语义回填 12 个 `icon`（`vps→server`、`轻量云→cloud`、`isp→internet`、`游戏云→control-platform` 等）；`/site/product-purchase-context` 补下发 `icon/icon_resolved`，官网目录侧栏、移动端抽屉与商品卡片角标不再退化成文字缩写
- **生产库清理与运维健康**：清理下架/上游失效商品——无任何历史关联的 238 个商品连同其上游绑定硬删，仍挂着终态实例或历史订单账单的 109 个商品软删（保留行供订单/账单/服务关联），仍有开通中/已开通/已暂停实例的 56 个原样保留；随后删除 43 个已无商品的三级分组、修正 5 个重复 slug。运维侧：`log-archive` 定时任务此前一直失败（服务器没装 `pt-archiver`、`/etc/turaidc/pt-archiver.cnf` 也不存在），日志表只增不减涨到 232MB，现已安装 Percona Toolkit 并落地配置文件，一次归档清除 291609 行超期日志（导出 CSV 留档）；清空 152 条历史失败队列；把 7 个已过期仍为「已开通」的服务收敛为暂停
- **商品名统一成「三级分组名 + 规范规格摘要」**：此前商品名直接沿用上游自由文本——「宿迁AMD 锐龙 Threadripper 3960X三线BGP 2G2H」「枣庄BGP 13900K 2核2G」「襄阳一区 2H2G20M」与只有配置的「2vCPU2GiB」混在一起，核数写 2核 / 2H / 2C、内存写 2G / 2GiB / 2048、带宽有的写 20M 有的干脆没有，同一目录里横向比较完全对不上。现在展示名统一为「三级分组名 + 核数内存带宽」，如「宿迁BGP Threadripper 3960X 2核2G30Mbps」「湖北襄阳 电信 2核2G20Mbps」：规格摘要由商品自己的结构化配置算出，配置给的是规格族（4核 / 8核 / 12核…）时从商品名里取具体档位并用规格族校验，型号数字（13900K、3960X）不会被当成规格；虚拟主机 / CDN / 挂机宝这类没有处理器规格的商品保持原名。生产库 748 个在售商品已按新口径改名（旧名留有 SQL 备份）。对接同步行为不变，同步完新商品可执行 `php artisan product-catalog:normalize-product-names --execute` 再规范化（幂等，默认 dry-run）
- **控制台服务实例按一级分组切分**：此前「服务实例」列表只有一个不起眼的「服务分类」下拉，云服务器 / 游戏云 / 虚拟主机混在一起，看不出自己每个产品线有几台机器。现在桌面端列表上方是一条一级分组 tab，第一项是「全部产品」，每项带该分组的实例数（取自 `grouped-overview` 的一级分组统计），点一下就切到该组；窄屏仍用同源的下拉，两者改的是同一个筛选值。切换后地址带上 `catalog_type`，刷新和分享能停在同一分组，仪表盘的「我的产品」磁贴跳转也走同一条路
- **选购页目录导航重做：一级分组与二 / 三级分组分成两个侧栏**。此前一级分组和二 / 三级分组挤在同一列里（后者字号只有 12.5px / 13px），点开三级分组要在一堆小字里找；现在桌面端左边一栏只放一级分组（可折成缩写方块），右边一栏只放当前一级分组下的二 / 三级分组，字号统一到 13.5–15px。点二 / 三级分组时左边一栏自动收起，把宽度让给配置区；顶部「分组顶部 / 分组侧栏」二选一开关换成「收起 / 展开目录」（偏好存本机），不再需要为放哪儿做选择。手机端不再先弹一整页一级分组卡片、再在顶部折叠面板里选二 / 三级分组：展示方式条左侧的当前层级就是目录入口，点开一个底部抽屉——一级分组是横向标签，点二级分组原地钻取三级分组（带返回），选完自动收起
- **选购页目录加载变快、不再时快时慢**：此前打开一个目录要先拉分组，再把每个三级分组的商品逐个拉一遍（最多 30 个子分组就是 30 多条请求），卡片式还会额外预取 8 个商品详情，加上首页重复请求 `/v2/site/config`，一条链路三十多个请求、好几秒才出内容；服务端本身是毫秒级，慢在请求扇出与网络往返。现在新增聚合接口 `GET /v2/site/product-groups/{group}/catalog`，一次返回二级/三级分组与该目录下的商品，服务端按 `site-products` 标签缓存 5 分钟（目录变更自动失效）；前端目录缓存从只存内存改为内存（3 分钟）+ `sessionStorage`（60 秒，按登录态分区），刷新页面不再全部重拉；三级分组商品改为点开才拉，卡片式不再预取商品详情，首页去掉重复的 config 预取

### 修复

- **管理端「切换上游绑定」不再卡 20 多秒并误报失败**：实例 3783（用户 1086）把上游主机改到 10308，nginx 记 `PUT /api/v2/admin/users/1086/services/3783/meta` 两次 499（客户端 10s 超时先断开），界面报「失败」，但库里其实已经写完（`service_upstream_bindings` 已出现 `upstream_service_id=10308`）。根因是改完本地库还要在请求内强制回源上游（`getDetailForUser(..., true)`），实测单次回源要 26.2s：主机详情 0.9s + 电源状态 5.4s + 3 个自定义区域 HTML 页 6.7/5.0/6.4s + NAT 远程地址抓取，而管理端 axios 默认超时 10s。现在①切换只做本地写：事务提交后读本地快照立即返回，上游回源交给后台同步任务；②回源时云服务器（`console_template=compute`）不再抓自定义区域 HTML（该片段只用于拼面板入口，云服务器上是快照/备份/安全组页）、非 NAT 控制台不再抓 NAT 远程地址，单次回源降到约 6s；③管理端这几个慢请求单独放宽到 60s 超时并关掉 GET 自动重试，超时改为中性提示「同步请求已提交，后台正在同步，请稍后刷新查看」，不再弹红色失败；④切换上游主机后收敛 `provision_data.upstream_host_ids`，不再继续显示切换前的旧主机；⑤保存成功后前端轮询本地详情直到新上游数据回填（后台同步任务由队列每分钟消费，真正的上游拉取只有那一次，页面不用空着等管理员手动刷新）
- **状态同步不再被电源状态读取失败整条打断**：上游「读取电源状态」失败（实例关机、暂停、上游返回 406「不能执行该操作」等）此前会让整条定时同步直接判失败，实例的 IP、到期时间、运行状态全部不再更新（生产日志里 3711/3790/3897/3900/3912 等实例持续失败）。现在电源/运行状态是辅助信息：读不到就降级为「仅同步实例详情」，失败原因写进 `status_sync_error` 与告警日志；上游实例真的读不到（已删除/不存在）仍然判失败

- **CLA / 商业许可按法务审查结论修订（影响能否对外商用）**：审查发现三处会直接导致「商业许可卖出去却交付不了」的问题，已在文件层面改掉——① **授权链的根未被证明**：仓库 2893 个跟踪文件里有 2093 个（72.3%）来自两次「一次性导入」提交（`c124e4cc` 1729 文件/29.8 万行、`b83eef91` 882 文件/16.6 万行），git blame 对这批代码无法反映真实作者；另有 `remotes/caiwu/main` 起点早于开源初始化且不是 HEAD 祖先，权属需另行举证；② **文件级排除在法律上不成立**：AGPL 第 0 条把「修改」定义为复制或改编全部/部分作品，第 5(c) 条要求按 AGPL 授权整体作品，从同一代码树删掉若干文件，剩下的仍是受 AGPL 覆盖的修改版，闭源仍会触发第 13 条——能切断授权链的只有补签，或「分离构建 + 独立实现」；③ **550 个混合文件被漏判**（项目方与外部都写过，其中核心运行时 178、前端 203），此前按「项目方写过即项目方自有」处理高估了可用范围。据此：`CLA.md` 新增「商业版本构建规则」（R1 全量补签 / R2 分离构建 + 独立实现 / R3 放弃闭源 + 门禁），历史贡献口径第 3–6 条重写（项目方自有贡献需书面权属证据、混合文件按行/块判定），精神权利与适用法律改为可执行的双轨文本，签署留档补齐取证字段与保存期限；`LICENSE-COMMERCIAL.md` 补专利许可与专利报复条款、删掉「AGPL 的替代授权」这一错误表述、修正「商业版与 AGPL 版源码完全相同」与登记表的矛盾、统一部署计数与私有化交付口径、给 30 日续费宽限期并修正「自动回落 AGPL」的不利格式条款、放宽「向自身客户提供服务」但保留禁转售白牌、补齐待法务清单；`docs/guide/licensing.md` 与 `.github/CONTRIBUTING.md` 同步口径并修掉死锚点；`docs/internal/legal/cla-signing-register.md` 重做方法论（文件三分类 + 导入历史取证 + 混合文件清单），并在公开仓库内不再公示逐人邮箱与逐人签署状态
- **CLA 补签函已发出（7 组 / 8 封）**：用新建的 `contact@turaidc.com` 经 SMTP 465 认证投递，7 组早期贡献者全部送达（yealqp/仙林loy、YeHuaiJing 叶淮璟、FurLLCN（与 YeHuaiJing 同一人，已合并）、Shanshui、PigFully/PingFully、xiobb/xioiox（同一自然人，已合并）、lan134342、咕咕摆烂真君）；发信通道与 DNS 实测结果记入[补签执行包](legal/cla-outreach-template.md) §9；逐人签署状态与声明原文仍存项目方私有记录，仓库只留聚合口径
- **CLA 落地为可执行流程（R1 补签路径）**：按法务审查结论选定 R1（全量补签），新增内部件 `docs/internal/legal/cla-outreach-template.md`——中英文联系函模板、追溯覆盖用的签署声明原文（「并适用于我在 2026-10-21 前已提交的全部贡献」）、9 组外部贡献者的执行清单与登记表，以及话术边界（不施压、不声称默认同意、保留匿名署名选项）；`docs/internal/legal/cla-signing-register.md` 同步记录导入历史的权属结论：该批代码（约七成文件）系向第三方购买取得，卖方已表示可自由开源、二次开发与售卖并转让著作权，项目方按自有代码处理，仍需归档的只有购买合同与卖方书面声明
- **R1 补签函成稿 + 商业许可赠与通道**：新增内部件 `docs/internal/legal/cla-outreach-letters-2026-10-21.md`——8 组早期贡献者逐封成稿（`xiobb` 与 `xioiox` 经项目方确认为同一自然人，已合并为一组）（含各自提交数、首末提交时间与贡献面统计），随函附一年期商业许可赠与；`docs/internal/legal/cla-outreach-template.md` 补第 8 节赠与流程与赠与函模板；`LICENSE-COMMERCIAL.md` 新增第 2.5 条（赠与与优惠）与第 3 条的赠与口径，并在待法务清单里登记赠与的财税处理项（0 元发票/不开票、受赠方个税）。赠与**无条件**：与是否签署 CLA 无关，避免把赠与变成签署条件
- **管理端/控制台「同步信息」不再被电源状态读取失败阻断**：实例 3783（用户 1086）点同步返回 `{"code":42200,"message":"电源状态失败，请稍后重试"}`，原因是同步先读电源状态、上游关机或暂停时读不到就抛错，后面的实例详情刷新被中断；且管理端 `loadDetailBase(forceRefresh)` 丢失了 `refresh=1` 参数，详情只读缓存。现在 `type=host` 的电源状态读取失败降级为 `available=false`（写 warning 日志，不抛 42200），前端无论电源状态成功与否都强制拉取最新详情（到期时间、商品、IP、状态），只提示「实例信息已同步，电源状态暂时不可用」
- **内容页加载失败态与重试**：帮助中心/公告/文档的列表与详情接口失败时不再无限保持骨架，改为显示错误文案与「重新加载」按钮；侧栏分类读取失败只影响侧栏，不阻断正文或列表；四语言文案补齐，新增 e2e 覆盖失败→重试→恢复
- **卡片式配置页单选项恢复主题色选中态**：`cfg.options.length === 1` 的配置组此前渲染成灰色按钮，现改为与多选项一致的 `.opt-btn active` 主题色、`aria-pressed="true"` 且不可取消；桌面与手机一致，配置摘要与报价均包含该选项值
- **官网头部 logo 恢复**：品牌改造里 `stores/app.js` 是对品牌 store 的字段代理，漏了新增的 `brandingResolved`，导致头部/页脚 logo 永远不渲染（只剩空白占位）。补齐代理字段后线上已恢复（logo 取站点配置、首帧未解析前仍保持中性不闪默认品牌）
- **品牌首帧一致性（www + 控制台）**：① 构建期 `VITE_APP_TITLE` 不再作为兜底品牌——生产构建会在服务器本地 env 写死品牌，导致首访先闪「图拉云」与默认 favicon 再被站点配置覆盖；现在站点配置接口是品牌唯一真源，未解析前用中性描述、静态 favicon 用 data URI 中性占位、不渲染默认 logo/站点名。② 控制台补上官网已有的首帧缓存注入脚本与 store 读写（`turaidc:site-config`），浏览器标签页标题/favicon 在 Vue 挂载前就用上次访问缓存覆盖；两端 store 增加 `brandingResolved`，未解析前模板不渲染默认品牌。实测（首次访问 + 二次访问）www 与 dash 均无「图拉云」/默认 favicon 痕迹，标题为「二五云」/「用户登录 - 二五云」，favicon 为站点配置图标
- **商品目录交互与加载态（www 桌面/手机）**：① 目录收起/展开补 0.2s 宽度+透明度过渡（原为瞬间消失），不再产生横向滚动条；② 切换分组时侧栏选中态与三级分组列表立即切换、商品区显示卡片/表格骨架屏（移除全屏 loading），内容就绪后淡入；③ 配置页（`/products/{type}/{group}/{child}/{productId}`）补上与选购页一致的目录、收起/展开、页面宽度调节，支持切分组跳转；④ 顶栏「产品」菜单链接统一为 `/products/{typeSlug}` 与 `/products/{typeSlug}/{groupId}`（slug 而非 code、去掉旧的 `?type=` 参数）；⑤ NAT 商品卡片左上角标签由「其他」修正为「NAT服务器」（后续后端也补了标签兜底）。列表式「切组后必须再点一次才出商品」已按最坏竞态加固（切组先清态、切换 token、陈旧响应归属校验）
- **一级分组图标（三端）**：`first_product_groups` 新增 `icon_text` / `icon_image` 两列（保留既有 `icon` 内置图标名），新增 `ProductGroupIcon` 统一解析优先级「图片 → 文字 → 内置图标 → 名称缩写」，缩写照半角宽度取前 4 单位（中文/全角=2、英文/数字=1，如 轻量云→轻量、GameCloud→Game、双ISP/住宅云→双IS）；管理端商品目录新增「图标」配置（内置图标/文字图标/图片上传）与列表预览列（四语言词条），控制台实例管理分类 tab、官网折叠后的一级分组侧栏与商品卡片角标均按 `icon_resolved` 渲染；shared 新增 `text/abbr` 工具与测试。接口 `site/product-types`、`admin/product-types`、`client/services/grouped-overview` 等已统一下发 `icon/icon_text/icon_image/icon_resolved`
- **商品描述清洗（生产库）**：上游按图标排版抓下来的 HTML（`icon-specs-final`/`div`/`span`/`h6` 等）在白名单消毒后样式丢失、卡片上挤成一坨，185 条结构化 HTML + 14 条 `h6/br` 排版描述已用规格维度重新生成为规范 `<ul><li>`；改前备份 `backend/storage/app/product-description-cleanup-*.json`。全站在售商品描述已无 div/span/h 标签残留
- **清理重复上架商品与历史坏数据（生产库）**：① 「襄阳电信IPV6云」分组里上游商品 992/993/1200 各被导入两次（#2109/#2354、#2110/#2355、#2111/#2356），把重复行的服务引用迁到保留商品后删除重复行，保留 #2108/#2354/#2355/#2356；② 「香港CN2 活动②」的 #768 只有年付价、没有月付价，属历史坏数据且无任何订单/服务引用，已删除；③ 「端午安康」分组里的「香港轻量区 A/B/C/D 型」与「宁波电信机房 16核16G」看起来是同地区同规格同价，核对上游原名后确认是**上游按活动周期拆出来的重复商品**（香港 A/B/C/D 型 × 季度/半年活动；宁波 16核16G × 月度/季度/半年/年度活动），本地价格、配置、周期完全一致，用户无法分辨，保留每种规格一条（#2318/#2319/#2321/#2324/#2326）。删除前把完整商品行、绑定与引用计数备份到 `backend/storage/app/product-cleanup-20261020-144058/`。清理后全站在售商品「同组同名」为 0；外键完整性已核对（orders 中 3369 条 `product_id` 为空的是充值类订单，非孤儿引用）。注意：若之后对该供应商重新执行「批量导入/对接」，这些上游商品可能被再次导入（同步会按上游 ID 恢复），需要长期排除的话要加「上游商品排除名单」
- **修正商品命名：改为「区域 + 规格」，只写规格会让同组商品分不清**：上一条把商品名简化成纯规格（`2核2G`）后，同一个三级分组里不同地区／线路的商品撞成同名——例如「美国/香港/日本 轻量」分组里美国、香港、日本三档同规格商品都叫 `2核2G`，「16核16G 99元」活动分组 11 台不同机房机器都叫 `16核16G`，用户无法判断买的是哪台。现已改为：**同一三级分组内存在多个区域时，名字 = 区域 + 规格**（如 `美国轻量区 2核2G`、`十堰电信机房 16核16G`）；只有单一区域的分组仍用纯规格（分组名已说明地区）；取不到区域又处于多区域分组的商品保留原名，避免再次撞名。区域标签取自 `product_upstream_bindings.option_schema_json` 里的数据中心／区域／线路配置项。生产库 743 个在售商品已按新口径改名（备份 `backend/storage/app/product-name-normalizations/product-names-20261020-135742.sql`，回滚用；上一版 `product-names-20261020-122659.sql` 可回到纯规格口径）。CDN、虚拟主机等没有规格摘要的商品自始至终未被改名，已抽样确认仍是上游原名。仍有 9 组同组同名商品属**重复上架**（同一上游被导入两次，或不同上游同区域同规格同价），需运营决定合并／下架
- **商品名改回「只含规格」，分组路径独立展示**：商品名统一成「三级分组名 + 规格」后在各处（实例、订单、卡片）重复分组信息、又长又难读，现在 `custom_display_name` 只保留规范规格摘要（如 `2核2G`、`2核2G30Mbps`），生产库 748 个在售商品已按新口径改名（备份 `backend/storage/app/product-name-normalizations/product-names-20261020-122659.sql`，回滚 SQL 在其中）。分组上下文单独展示：控制台实例管理卡片补「二级 / 三级」路径行、列表式/卡片式配置页摘要补「分组」行（完整路径）、订单/账单/管理端实例沿用既有 `product_full_path`；同时修掉解析器把 `2核2G` 误判为上游默认名（等价 2 vCPU 2G）而丢弃的问题，实例列表的商品名也改为优先当前目录名、订单快照只作兜底
- **控制台登录页左下角多出一个「>」**：模板里密码登录、验证码登录两个表单在 `</t-button>` 后各多了一行游离的 `>`，被 Vue 原样渲染成文本节点。删除后全仓扫描三端模板的同类笔误（闭合标签后多余尖括号），无其它残留；登录/注册/找回密码（控制台 + 官网）与管理端登录页均复查无游离字符
- **商品目录视觉细节（www 桌面/手机 × 卡片/列表/配置页 + 管理端商品系列页巡检）**：① 卡片式配置页的「卡片式 / 列表式」切换原先另写了一套裸文字按钮（无图标、无分段底色与选中阴影），改为与选购页共用同一个 `DisplayModeSwitch` 组件，样式只维护一处；② 列表式机型表第一列商品名（现为「分组名 + 规格」）在 180px 列宽里被截成「美国/香港/日本 轻…」，列宽加至 220px 并允许换行；③ 列表式商品介绍原先把规格摘要用「 · 」拼成一整段，改为按条换行（桌面与手机抽屉一致）；④ 选购页顶部路径被右侧按钮组挤到只剩「美…」，改为 flex 换行、路径优先占宽，手机端目录入口同样允许两行。巡检结果：以上页面无横向溢出、无 JS 报错；管理端商品表超宽属于容器内横向滚动、分类名省略号为既有省略策略，均未改动
- **选购页交互细节（列表式切组 / 返回 / 产品名 / 悬停）**：① 列表式切换二级或三级分组后没有自动选中并渲染第一个商品，要再手动选一次，现在用户主动切组后强制选中首个商品并推进地址（优惠券等关闭「自动选中」的场景同样生效，卡片式仍保持不选中以展示卡片网格）；② 卡片式配置页顶部「返回」原先走浏览器历史（从消息/外链进来时历史是别处，会把人带走），改为固定跳该商品的上级目录；③ 产品名一律原样展示，撤掉机型表与手机端选择器里对商品名的前缀裁剪；④ 商品卡片加 `translateY(-3px)` 轻微上浮 + 描边/阴影过渡（售罄卡片保持静止，`prefers-reduced-motion` 下不动）
- **手机端列表式的产品选择**：单机型族或「每个商品各成一族」时，产品规格下拉只显示一项分组级名字、点开也没法切商品。改为直接列商品（规格名 + 价格），选中即切换，确认按钮按选中商品生效；只有真正多机型族的商品才保留「机型族 → CPU → 内存」的分组式选择
- **移动端弹层打开时右侧露缝、顶栏被压窄**：底部弹层是 fixed 定位，遮罩只盖到内容区，右侧留下一条未被遮住的滚动条槽；Element Plus 锁滚动时又按「滚动条 6px」给 body 写 `width: calc(100% - 6px)`，把顶栏和内容压窄 6px。现在移动端布局隐藏滚动条轨道、遮罩按整个视口铺满、并取消该宽度补偿（桌面端保留 `scrollbar-gutter: stable`）
- **选购页一级分组地址不自动补全**：直接打开 `/products/{typeSlug}`（或只有二级分组的地址）时，目录已经自动选中第一个二 / 三级分组，地址却停在原层级——卡片式尤其明显，刷新、分享、从配置页返回都会掉回类型层；列表式还会出现「机型表每行都显示同一个分组名」的错觉（商品名现在含分组前缀，列宽不够被截断成同一段）。现在：卡片式把自动选中的三级分组补进地址（三段），列表式继续补到第一个商品（四段）；列表式机型表首列剥掉与当前二 / 三级分组重名的前缀、只显示规格（`2核2G` / `4核4G`），且要求「分组名 + 分隔符」才剥，避免「美国高防主机-A」被误剥成「高防主机-A」。e2e 增补三条回归（卡片式补全、列表式从一级直接补全、机型名不误剥），`frontend-user-v3-www` 19 条用例全绿
- **三端全量页面巡检（www / 控制台 / 管理端共 130 个路由 × 中英双语）**：用 Playwright 逐页截图并自动统计「横向溢出 / 控制台报错 / 英文界面残留中文」。修掉：① 管理端通知模板三页因词条 `notifications.emailRecipientPlaceholder` 里的 `@` 被 vue-i18n 当作链接语法，整页抛 SyntaxError（改为 `{'@'}` 转义）；② 商品卡片售罄时「立即选购」仍是主色蓝——Element Plus 的 primary 按钮用 `!important` 设背景，普通特异度盖不过去，且列表式/移动端结算按钮的 disabled 条件漏了售罄，两处一并修正（售罄卡片按钮现为中性灰 + `not-allowed`）；③ 超宽表格右侧列被页面裁掉（商品目录、通知模板等）：TDesign 的 `.t-table__content` 自带 overflow 声明把它压住了，改为 `!important` 横向滚动；④ 管理端英文菜单标题过长被截成「Product Configur...」，侧栏宽度又受 TDesign 内部规则约束，改为收短英文标题（Catalog / Products / Services / Finance / Settings 等，中文标题不变）；⑤ 控制台公告/帮助页的标题、描述、搜索占位、分类标签是模块级中文常量，切语言不生效，改为读取时才求值的 getter + 四语言词条
- **全站 i18n 补齐（三端）**：官网、控制台、管理端此前有大量页面可见中文硬编码（页脚、导航、表格列、筛选项、表单 label、确认弹窗、Message、空状态等），切到英文/繁体后仍是中文；三端四个语言包补齐并接线，管理端新增 1287 条、控制台 640 条、官网 97 条，另修正 7 处把 JS 模板串 ``当占位符的既有词条。共享组件 `shared/user-v3/components/DataState.vue` 的「加载中 / 暂无数据」也改为由调用方传``（组件本身不引 vue-i18n，避免 shared 目录类型检查缺全局增强），并修掉 admin 侧栏版本号链接、`productTypeSlugHint` 中文占位符 `{标识}` 与英文 `{slug}` 不一致、控制台缺 `verification.verifyNow` 等收口问题
- **品牌与版权去模板化**：管理端/控制台的 `appName`、版权行、浏览器推荐文案里的 TDesign Starter 与 Tencent 版权声明全部换成 TuraIDC 与 AGPL-3.0-or-later；管理端侧栏底部由静态「TDesign Starter v1.0.0」改为可点击的 `TuraIDC v0.4.2`，链到开源仓库 <https://github.com/25Cloud/TuraIDC>；三个前端 package.json 版本对齐产品版本 0.4.2
- **视觉巡检修复（三端逐页截图核对）**：首页 Hero 容器 1280 与页头/其它区块 1200 不一致（Hero 左右各宽 40px），统一到 1200；管理端仪表盘环形图外层标签互相压住（改为图例 + tooltip 承载），收入趋势图单日退款把 Y 轴拉到 -100（负值按 0 记，退款在财务页看）；管理端商品表格列宽合计 1472 远超可用宽度、右侧「库存/状态/操作」被页面裁掉（补横向滚动，固定列仍 sticky）；控制台服务列表空态「去选购产品」按钮贴左窄小（改为居中并留间距）
- **没有上游商品名时不再显示「2 vCPU 2 GiB」**：商品名解析的兜底此前只给半截规格（`2 vCPU 2 GiB`），脱离目录上下文看不出是哪个产品线；现在兜底走「三级分组名 + 规范规格摘要」，与目录展示同口径
- **展示方式与路由绑定**：此前列表式的商品地址是「类型/分组/商品」、卡片式另有独立配置页 `/products/{id}`，同一个链接换个模式就变成另一种页面甚至打不开。现在两种形态共用 1-4 段地址：`/products/:typeSlug`、`/:groupId`、`/:childGroupId`、`/:productId`；目录地址下卡片式保持层级、列表式自动补全到第一个商品；四段商品地址下列表式内联配置、卡片式渲染配置页，展示方式只由本机偏好（没有则后台默认值）决定。旧单段商品地址与三段商品深链仍兼容并规范到四段
- **卡片式商品描述被截断、与详情页不一致**：分组浏览的卡片数据源（`ProductGroupV2QueryService::paginateSiteProducts`）只选了 `remark` 没选 `description`，描述服务于是回退到 `varchar(255)` 的历史上游描述——卡片显示到半句就断，还会带出 remark 里的「系统」等旧行，点进配置页看到的却是完整 `description`。现已补齐查询列，卡片描述与详情页使用同一份完整描述
- **卡片式描述排版**：自动生成的规格列表与上游卡片列表由两列改为一行一项；去掉描述区 136px 限高截断，长描述不再只显示前几行；自动生成的描述不再拼「系统」维度（操作系统是下单时才选的配置项，不属于商品规格）
- **卡片整块误触进入配置页**：卡片正文（商品名、描述）不再绑跳转，去掉 `role="link"`、键盘触发与悬停位移；只有「立即选购」按钮进入商品配置地址

### 安全

- **PHP 未认证 RCE（CVE-2026-109618 / CVE-2026-109619）**：PHP 官方 2026-10-21 发布紧急安全版本 8.5.12 / 8.4.27 / 8.3.36 / 8.2.35，修复两个可在应用代码执行前触发的未认证远程代码执行（CVSS 9.2）。本项目三条 PHP 落点同步收口：CI 的 `php-version: '8.3'` 与两处 `php:8.3-*` 基础镜像都是浮动标签，始终取该分支最新补丁版（重建即生效）；本地 Docker CI 脚本此前只在镜像缺失时才构建，缓存镜像会一直沿用旧 PHP，现补 `REFRESH_PHP_IMAGE=1` 强制刷新，并在 backend job 开头打印 `php -v` 便于核验；部署文档（通用 / 裸机 / 宝塔 / 1Panel）补上各分支补丁下限与官方缓解措施（`session.upload_progress.enabled=0` 并重启全部 FPM worker）

## [v0.4.2] - 2026-10-19

v0.4.1 之后的累计发布（44 个提交）。主题是**选购页展示形态与分组导航重做**、**商品数据与上游一致性修复**与**管理端列表体验统一**。

### 新增

- **选购页支持列表式 / 卡片式切换**：后台「商品展示」设站点默认形态，访客可在选购页分组筛选条右侧自行切换，偏好记在本机 `localStorage`（不写后端、不影响其他访客）。卡片式把商品与配置页拆开——卡片承载名称、描述、价格与立即选购，点击进入已有的 `/products/:id` 独立配置页
- **卡片式视觉重做**：顶部「商品类型 + 库存」徽标、加粗商品名、自动生成的规格列表改为两列标签卡片、底部大号价格与主按钮；新增键盘可达（Enter/Space 进入配置页）
- **卡片式地址保留目录**：未选中商品时地址不再是裸 `/products`，而是 `/products/:typeId/:groupId/:childGroupId`（三级分组直接作为路径段），刷新与从配置页返回都能回到原分类；旧的商品深链三段路径仍兼容
- **独立配置页可切换列表 / 卡片**：`/products/:id` 顶部增加展示方式切换，切列表式带着当前商品回到列表配置页，切卡片式回到该三级分组的商品网格
- **分组导航改为纵向折叠 + 可放侧栏**：二级分组纵向排列，点开后纵向列出三级分组，不再用横向 tab 与左右箭头滚动；访客可把整组导航移入左侧栏（偏好只存本机），手机端默认收起、展开时向下推内容而不是浮层遮挡
- **修正二 / 三级分组标签**：选购页此前把二级、三级分组分别标成「一级分组」「二级分组」（与侧栏真实一级分组撞名），现在按层级显示「二级分组 / 三级分组」
- **访客可调宽屏版心**：选购页右上角「页面宽度」面板可选固定宽度（1200 / 1280 / 1440 / 1600 / 1920）或撑满屏幕，偏好只存本机 `localStorage`（`turaidc:shop-page-width`）；切换用 `max-width` 0.34s 过渡，独立配置页跟随同一选择
- **手机端可切换列表 / 卡片**：展示方式切换条在移动端也显示（此前只在桌面渲染，手机上改不了）
- **管理端插件管理支持列表 / 卡片切换**：插件多起来后需要逐行扫状态与最近运行记录；切换条与其它列表页一致放在工具条右侧，卡片视图保留原有信息，列表视图复用同一套操作按钮（启用条件不分叉）
- **服务实例独立成「服务管理」菜单分组**：此前挂在「工单处理 → 服务与工单」下，服务开通/到期/续费入口与工单混层；现为独立一级分组，工单分组只保留工单列表、传递设置与预回复设置
- **商品描述**：新增 `products.description` 富文本列，管理端提供结构化（键值对增删改排序）与高级（直接改 HTML 源码）双模式编辑器；落库前过 `RichHtmlSanitizer` 白名单，前台按原样渲染
- **描述留空时按规格维度自动生成 `<ul><li>键: 值</li></ul>`**，复用 `ProductSpecHighlightService` 已有的 21 维识别（与列表页 `spec_highlights` 同源），只读不写库，识别规则改进后历史商品立即生效
- **管理端补齐可点击链接**：用户、实例、订单、工单、商品等列表与详情页里「有 ID 却点不动」的位置改为可跳转（23 处），并抽出 `utils/route/adminEntityLink.ts` 收敛重复跳转逻辑
- **语言首屏自适应与持久化收敛**：三端共用 `shared/locale` 的归一化与探测逻辑，首次访问按浏览器语言自动选择（显式选择优先于探测），存储 key 按应用区分——此前管理端与控制台共用 tdesign 遗留 key，同域部署会互相覆盖偏好；三端 `<html lang>` 也统一跟随实际语言

### 修复

- **「云服务器/华中」页面 500**：规格取值清洗用 `trim($value, '，,;；')` 去首尾标点——`trim` 是字节级操作，中文标点含 0x8C 字节，会把「100M下行」末尾的 0x8C 一并裁掉，产生非法 UTF-8，接口 JSON 编码失败。改为正则按字符去首尾标点，并补单测
- **失效商品隔离**：254 个上游商品已不存在/供应商不可达、但仍在售的商品已下架（`status=0`），并统一移入隐藏分组「失效商品（一级分组 → 二级分组 → 三级分组）」；分组 `is_visible=0` 不出现在前台站点。改动前的商品清单与旧分组已备份到服务器 `/tmp/isolate-invalid-backup-*.json`
- **选购页细节**：卡片式手机端不再显示没有作用的「产品规格选择」；手机端补回「切换一级分组」入口（此前移除旧分类抽屉后无法返回）；分组导航去掉「二级分组 / 三级分组」字样，只展示实际分组名
- **商品描述与上游不一致**：上游商品描述此前从未导入 `products.description`；历史导入把转义后的描述 HTML 存进 255 字节的 `remark`，既被截断又因未解码而无法解析；更关键的是站点商品查询（`ProductV2QueryService` 的列表/详情列）从来没有选 `description` / `remark` 两列，前台描述服务永远读到空值，只能退回按规格拼描述。现在导入时把完整上游描述解码、补列表容器、过白名单后写入 `description`；描述为空时优先回退 `remark` 中的上游描述，最后才按规格维度自动生成；查询列已补齐。线上已从上游目录回填 879 条商品描述
- **规格亮点 / 自动描述解析错误**：`remark` 里的 HTML 实体未解码，导致整段上游描述等于没读（硬盘、防御、流量、线路全部丢失）；导入数据给所有配置项补了 `qty_minimum=0`，下拉项被误判为「最小值为 0」而丢值；商品名「4C4G20M」的 C 未被识别成核；容量行（硬盘 30G）被误判成内存；`varchar(255)` 截断留下的非法字节会让规格 JSON 编码失败。均已修复并补单测
- **上游商品配置项全量校准**：执行两轮上游配置同步（保留本地 pricing / default_value / markup），分别更新 957 / 958 个商品的配置项；抽样核对 QX / ZX / MC 的三个商品，配置项名称与顺序已与上游完全一致。另对 10 个上游 ID 失效、但名称在同一供应商内唯一匹配的商品做了重新绑定
- **上游商品数据巡检结果**（未自动改状态，需站长确认）：311 个商品绑定指向当前上游目录已不存在的商品，其中 246 个仍在售（重新绑定 10 个后约剩 301 个 / 236 个在售）；FS 供应商域名 `ww.stay33.cn` 无法解析；QS 拉取超时。这些商品的配置与描述无法再与上游对齐
- **选购页二 / 三级分组名称错位**：主区域把二级分组标成「一级分组」、三级分组标成「二级分组」，与侧栏真实一级分组重名；改为按层级显示「二级分组 / 三级分组」，并移除旧的横向 tab 行
- **选购页从独立配置页返回时整块空白**：布局层给路由视图套了 `<transition name="page-fade" mode="out-in">`，但 `.page-fade-*` 样式从未定义，返回时视图卡在离场态——路由已切回分类页，`<main>` 里只剩注释节点，必须刷新才恢复。移除这层没有实际动效的过渡
- **工单预回复设置页排版**：保存按钮孤零零贴在卡片右上角、开关与说明文字紧贴、文本域宽度不统一。现补齐「页头说明 + 右侧保存」结构，控件与说明统一 12px 可换行间距，文本域撑满整行，平板竖屏与手机改为单列全宽
- **官网整站白屏**（P0）：v0.4.1 国际化时 `import { t } from '@/locales'` 被插到了 `.vue` 文件第 1 行、即 `<template>` 标签**之外**，SFC 解析器直接忽略，导致 setup 阶段抛 `ReferenceError: t is not defined`，布局与首页组件整个挂掉。构建、类型检查、`vue-tsc` 全部无法发现，只有运行时才暴露。受害文件：官网布局、首页轮播、首页商品 Tab
- **i18n 守卫从未生效**：`test_templates_have_no_hardcoded_chinese` 有两处缺陷——`preg_match_all(...) === 1` 把「匹配条数」写成了布尔比较（真实页面几十处命中时条件恒为假），命中后又用 `str_contains($text, "\n")` 整条跳过（而 Vue 模板文本节点几乎总带缩进换行，真命中全被放过）。修好后暴露三端共 **482 处**模板层硬编码中文，长期无人发现
- **繁体用户会拿到简体界面与简体业务消息**：`zh-Hant-HK-MO` 这类标签原先只退回主语言匹配，`zh-hant-hk-mo → zh` 被判成简体中文；改为逐级前缀回退，前端 `shared/locale` 与后端 `SetLocale` 同步修正
- **业务异常在未启动容器的场景下不再抛错**：v0.4.1 起 `BusinessException` 构造时会查翻译表，而裸 PHPUnit 场景与配置缓存、队列反序列化等早期启动路径尚未绑定 `translator`，取译文反而抛 `BindingResolutionException` 把业务异常替换掉；现改为取译文失败即放行中文原文

### 测试与工程

- **e2e 在各端 Playwright 配置里钉住 UI 语言**：界面语言改为按浏览器偏好自适应后，宿主语言为英文的环境会让「断言写中文」的用例整批变红（控制台一次跑出 13 failed / 7 passed，全部是环境差异而非回归）。改为在配置层钉 `locale: 'zh-CN'`，一处覆盖全部用例；控制台随后 20 passed / 0 failed
- **模板扫描口径修正为「栈式取根 `<template>` 块」**：原先每份 `.vue` 只扫到文件里**第一个** `<template>` 段，选购页这类 3000+ 行的 SFC 从第二段起完全落在检测外；而按「开标签 → 其后第一个闭标签」的线性配对又会在嵌套 `<template #slot>` 的内层闭合处提前截断。现取根块（含标签，保证 `>文本<` 判据可用），既覆盖全部嵌套内容也不重复计数
- **硬编码中文改为债务棘轮**：482 处存量按「app → 文件 → 处数」冻结在 `TEMPLATE_CHINESE_BASELINE`——清单外的文件出现中文即失败，清单内文件处数超过登记值即失败（消息带 `89 → 90` 差值），变少则通过。既堵死新增，也把欠账摊开记账。守卫本身已用「基线绿 → 调低 1 即红 → 还原复绿」验证过确实会红

### 兼容

- 展示方式默认列表式，升级后行为与此前完全一致；存量商品描述为空即走自动生成，无需回填
- `remark` 列职责不变（内部备注 + 回传魔方 `description`），魔方对接、展示名兜底与订单快照均不受影响

## [v0.4.1] - 2026-10-15

v0.4.0 之后的累计发布（22 个提交）。主题是**界面国际化（四语言）**、**面板型商品配置项按魔方口径提交上游**与**品牌主题后台可配**。

### 新增

- **界面国际化，支持简体中文 / 繁體中文（台灣）/ 繁體中文（香港）/ English**：管理端、用户控制台、官网三端统一接入 vue-i18n；繁体按地区分别用词（台灣「網路、資料、記憶體、軟體」，香港「網絡、數據、記憶體、軟件」），由 OpenCC `cn->twp` / `cn->hkp` 生成
- **语言切换器**：管理端与控制台放在设置面板，官网放在页脚；Element Plus 组件语言随切换生效（改由 `<el-config-provider>` 承载）
- **后端业务异常消息支持四语言**：611 条 `BusinessException` 消息按 locale 返回译文，未翻译自动回落中文；语言协商优先 `X-Locale` 头，其次 `Accept-Language`
- **品牌主色与圆角改为后台可配**，三端统一
- **面板区域首屏全量预热**，并加后台开关控制
- **商品控制台面板新增虚拟主机类型**，管理端判定同步补齐
- **i18n 规范与护栏**：`docs/develop/i18n.md`（含翻译边界）与 17 项自动化测试

### 修复

- **虚拟主机与 CDN 配置项按魔方口径提交上游**：此前本地直接拿 `field` 当键，而上游把这两种商品的全部配置项 `field` 都给成了 `cpu`，导致官网只剩一项可见、选中值互相覆盖、订单规格与计价取错值；改为按「配置项 id → 子项 id / 数量」提交，与魔方 `Host.php` 一致
- **未预期异常不再被掩码成通用文案**：`api/*` 缺少兜底渲染器，Laravel 默认返回英文 `Server Error`，前端只信任中文消息，于是管理员只看到「保存员工失败」而无任何线索；现返回带请求编号的中文文案，可直接关联日志定位
- **操作日志写入补兜底**：日志失败不再把已成功的业务动作顶成 500
- **控制台面板运行时 404 与图标缺失**
- **NAT 产品控制台出现两个功能重复的 tab**
- **手机端无法切换一级分组**，并统一商品分层术语
- **康乐上游无余额接口**：不再声明余额能力，也不再伪造 0 余额
- **官网桌面端商品页补齐 CPU/内存 配置项**，弹性配置不再只能吃默认规格
- **官网结算栏「合计费用」与「/月付」被拆行**，并收敛价格字号
- **控制台换绑手机与邮箱补上原号码验证码入口**

### 文档

- 补工程踩坑记录与现网增量更新的实测坑

## [v0.4.0] - 2026-10-13

v0.3.6 之后的累计发布（73 个提交）。主题是**结算与履约链路的资金安全加固**、**魔方财务双向对接打通**与**官网/控制台表现层统一**。

### 新增

- **魔方财务（ZJMF）双向对接全链路协议**：上游侧补齐 OS 配置项下发与重装 OS 参数三级适配、`sub id` 反查真实值、工单 `create`/`reply` 端点、删除推送与暂停健壮性；中间层补 host header、自定义模块页、操作透传与流量图表端点；下游侧新增 `/api/host/sync` 接收端（验签 + 状态/连接/到期镜像同步，legacy 签名兼容 int/string 两种 id 形式），并落地 `ProvidesHostTermination` 契约与 `/host/cancel` 终止销毁——到期自动取消改为「预检 → 销毁上游 → 写前重读」三段式编排
- **商品分类三级层级显式分层**：同类型一级菜单不再并项，层级关系在菜单与列表中显式呈现
- **单域名子路径与多域名双部署**：官网与控制台既可是同源子路径，也可是独立域名；登录注册导向与代登录地址同步统一
- **首页轮播图与导航栏效果**
- **CDN 专属控制台**，含面板信息预加载
- **虚拟主机控制台**与账户设置，并修复手机端若干视图问题
- **实例详情页对齐用户端细粒度控制台**
- **支付账单查看**入口
- **后台缓存状态页与缓存清理**
- **`app:doctor` 环境自检命令**，含禁用函数检测
- **用户控制台设置抽屉入口**
- **上游售罄校准与开通门禁**：被上游以库存不足拒绝后，立刻归零本地库存快照，避免继续超卖
- **校验文案中文字段名词典**：表单校验的中文字段名集中维护，不再散落在各控制器
- 商品目录拖动排序；组件报价新增加价选项；结算栏常驻

### 变更

- **UI 体系收敛**：圆角统一为容器 6px / 控件 3px，官网与控制台设计语言对齐
- **`user_coupons.uid` 更名为 `coupon_code`**：该列实际存储券码串（`uc_xxx`），与生态内 `uid` = 用户 ID 的既有语义（`users.id`、JWT claims、上游 API）直接冲突、易引起误用；列与唯一索引（`user_coupons_uid_unique` → `user_coupons_coupon_code_unique`）一并更名
- 业务编号命名统一，清理失效的迁移工具链
- 账单支付方式收敛为单一组装点
- 供应商状态汇总下沉到查询服务，控制器不再直接查库
- 合作伙伴条幅本地化，并修复横向滚动右侧露空

### 修复

**安全**

- 角色扩权封堵；安装脚本弱口令校验与登录重定向加固
- 安全组跨用户越权与缓存凭据驻留加固
- 优惠券双花事前拦截与生命周期治理
- 支付退款链路幂等、超额退款拦截与空商户号校验；混付/重复支付账款的超额退款不再放行，原路退款不超过网关实收
- 续费防双扣、未付清理豁免与开通幂等回查加固
- 管理员手动调账补幂等标识，重复提交不再二次动账
- 充值查询补金额校验与待人工开通履约判定，避免重复入账与误判完成

**结算与履约**

- 续费履约失败或到期时间漂移时不再被误判为「周期已完成」，消除用户付了款却被永久拦死的死结
- 结账库存预扣写入快照，并按快照精确回补
- 修正服务金额写回折后价导致的代理折扣复利叠加
- 修正续费重复拦截判据，消除月付合法续费被误拒
- 等级更新未传字段沿用现值，避免只改名称时重置销售区间与返利比例
- 账单创建替身签名跟上调账幂等新增的标识参数
- 账单详情的优惠券区块此前永远不显示
- 官网新购选券无效（报价资源丢弃了券的 id）
- 商品规格文本回退链补入 legacy 名称链，避免无规格绑定时落到未配置规格占位

**上游与目录**

- 上游库存拉取失败不再吞掉原因，也不留日志痕迹
- 修复上游插件执行对接失败（传输层被插件组合转发的方法收窄为私有）
- 魔方上游自选 CPU 与内存对接不过来
- 缓存监控指标在 phpredis 驱动下全部为空
- 账户投影命令与同步命令修复已删列引用，并补齐外键审计映射

**官网与控制台**

- 站点名配置全链路生效，清理默认品牌硬编码
- 官网 SEO 渲染整改：裸壳 `noindex`、品牌 404 壳、社交卡片 meta 补齐、canonical 同源
- 顶栏下拉在当前页打不开，并补上取数占位（不再先闪「暂无产品分类」）
- 结算栏「合计费用」与「/月付」被拆行，并收敛价格字号
- 公告与帮助中心分类按钮宽度参差不齐
- 站内信点击弹窗展示全文，公告现场拉取详情渲染并保留跳转入口
- 支付方式渠道图标用官方品牌色区分，零元账单改用折扣图标
- 管理端主题色选择器补回，并修复刷新丢主题与 iframe 高度空指针
- 实例控制台页签改用 `label`，修复「选项卡N」占位
- 管理端财务列表空参验证与搜索图标导入
- VNC 手机端控制栏遮挡与打开灰屏，新增移动端软键盘
- 凭据页接入地址直观化并对齐边距行距
- 用户侧滑块问题；自建站不再漏出默认品牌与「AI 感」首页加载动画

**测试与工程**

- 三批既有测试失败修复：通知域/安全组顺序性/百度人脸判定/ZJMF 桥接、商品/服务/用户账单白名单与服务计数、调度队列快照索引权限与白名单漂移
- 补齐共享测试库污染源的数据库事务回滚；内存 SQLite 库不做 schema 记忆化，避免测试间结构探测结果串味
- 补齐冒烟降级豁免与测试库事务回滚，修正脱敏与排空断言；补两处测试夹具清理，消除外键审计的顺序性假失败

### 文档

- 归档 20260925 VNC 手机端修复与 20260927 续费误拦截修复记录
- 归档 20260930 代理折扣续费二次叠加修复记录
- 新增商品分类层级与控制台路由修复执行计划

### 升级提示

- 执行 `php artisan migrate`：本版含 1 个迁移，把 `user_coupons.uid` 更名为 `coupon_code` 并同步唯一索引名。迁移幂等（列/索引已是目标状态时无操作），回滚仅在无新列名数据写入时安全
- 新增 `HOSTING_PANEL_API_JWT_CACHE_STORE`，用于面板代理 API 的 JWT 缓存存储；未配置时沿用默认缓存
- 官网新增 `VITE_PUBLIC_SITE_URL`、`VITE_CONSOLE_SITE_URL`、`VITE_CONSOLE_BASE_PATH`：**源码部署必须配置**。缺失时构建会直接失败，这是有意的守卫——留空会让登录/注册退化成同源 `/client/*` 并落进官网 SPA。多域名部署填控制台完整域名；单域名子路径部署填到子路径（如 `https://域名/console`）
- 对接或被魔方财务对接的站点，按双向对接文档核对协议路径与对接账号状态

## [v0.3.6] - 2026-09-19

### 新增

- **tura_open_api 上游驱动插件**：把上游 TuraIDC 实例的开放接口（`/api/v2/open`）封装为本地供应商能力，纯自有协议 TuraIDC↔TuraIDC 无限级转售链闭环——商品目录导入与按周期报价、报价→下单→余额支付→轮询开通（幂等键 `tura-open-provision-{orderId}`，队列重试不重复扣上游余额）、同步续费与账单状态恢复、批量状态同步、供应商余额与低余额预警、电源/重装透传；上游账单投影补 `service_id` 供开通轮询映射
- **入站 WAF 层**（`backend/config/waf.php`）：正则载荷特征匹配 SQLi/命令执行/目录穿越/扫描器，作为纵深防御外层；规则库元数据化、支持类别停用开关与观察模式，新增 header 检测维度；同时收敛此前散落的 SQL/XSS 防护补丁到统一入口

### 变更

- **易支付网关标识统一为 epay**：插件目录 `backend/plugins/gateways/yi_pay` → `epay`、命名空间 `YiPay` → `Epay`、插件 slug/key 与业务网关编码 `yipay`/`yi_pay` → `epay`，对齐「目录名 = slug = key」的单标识约定；用户端支付记录筛选项同步。兼容处理：存量 `payments.gateway_key`/`payment_callbacks.gateway_key`/`gateway_logs.gateway_key` 由迁移改写为 `epay`（插件注册行保 id 改名，配置与绑定不丢）；`normalize()` 保留 `yipay`/`yi_pay` 别名，改名前下发给网关的回调地址 `/payment/notify/yipay` 无需网关侧改动即可继续入账

### 修复

- **开放 API 写端点加固**：重装端点参数对齐控制台（`os_template_id` → `os_id`）并补 `GET /services/{id}/reinstall-options`；写端点（电源/续费/重装）补 Feature 测试；认证失败与非业务异常也进用量审计；上游能力契约分层（新增 8 个 `Provides*` 接口，编排层 `method_exists` 改 instanceof），空凭据前置拒服务
- **开通失败资金悬挂**：开通队列重试耗尽后，已付未履约账单打 `requires_refund` 标记（仅标记不自动退款），对齐续费链路口径；开放 API 下单补幂等 DB 兜底（`invoices.idempotency_key`）
- **面板型产品控制台对齐魔方财务**：中间层接可控供应商时透传其自定义面板区域与按钮，取内容走 API 协议端点并把下游 `api_url` 继续下传；CDN/虚拟主机等 tab 分流与登录信息下发对齐
- **续费代理折扣回归保护**：带代理折扣的账单以 `original_renew_amount` 为上游对账基准（折扣差是本地让利，不再每次误报 WARNING），与原价仍不一致才告警
- **开放接口配置开关显示为关闭**：管理端「开放接口 → 配置」的三个开关（启用开放接口 / 必须绑定手机号 / 必须实名认证）把后端返回的数字 0/1 直接绑给 `t-switch`，而该组件未声明 `custom-value` 时以布尔 `true` 判定开启，`1 !== true` 导致开关恒显示关闭、切换后又把值写成布尔 `true`，保存成功也被回写拽回关闭。现按项目既有约定补 `:custom-value="[1, 0]"`，并补 e2e 用例钉住「按接口返回渲染 + 保存提交数字且不被拽回」
- **魔方财务自定义面板控制台修复**：`/console/capabilities` 跨对象读私有属性必然 500，改用公开代理方法；面板响应跳过点击劫持头并按白名单下发 `frame-ancestors`，解决 iframe 内「拒绝连接」；`module_button` 混入导致按钮误成 tab、安全组 tab 撞车，改为仅 `select=client_area` 成 tab；面板片段内嵌的转售 API 凭据（`Authorization: JWT`）会随 HTML 下发终端用户，改写时剥离并改走本地票据代理；上游静态资源改经 `console-area/asset` 反代并缓存 24h，不再暴露上游域名；为半页与整页两种面板注入 jQuery/Bootstrap/SweetAlert2 运行时（含 SweetAlert2 v11 `type`→`icon` 兼容垫片），修复面板按钮弹窗失效与「一条样式都没有」
- **面板加载态与监控图表标签**：iframe 内容未就绪时加载态不再提前消失（改用 `load` 事件驱动的覆盖式加载态），并修复加载圈被全局直角规则压成直线；监控图表标签改读上游 `title` 且不再对指标名做曲线名归一，消除 `cpu`/`cpu`/`内存`/`cpu` 退化

## [v0.3.5] - 2026-09-05

### 修复

- **被魔方财务对接持续 405**：登录与鉴权的账号条件不一致——登录只校验 API 开关与密码，鉴权中间件额外要求账号启用，账号停用时形成「登录成功 → 每次请求 405 → 强制重登 → 再 405」死循环。现登录与鉴权条件对齐，停用/关闭 API 的账号登录直接拒绝；405 响应细分原因（JWT 失效/账号不可用/API 未开放）并记录日志便于定位
- **对接智简魔方财务续费假成功**：续费周期下拉此前由本地商品定价派生（仅配月付价也会派生出季/半年/年），用户选中上游不支持的周期后本地扣款成功、上游「换周期续费」被拒，履约失败且用户不可见。现续费周期按上游 `/host/renewpage` 官方可续周期收敛（本地定价与上游集合取交集），预览、建账单、建订单、自动续费共用；上游不可达时回退本地集合并告警
- **leaf 实名认证签名失败**：签名算法对齐官方 SDK 规范——签名串改为 `METHOD\nPATH\nTIMESTAMP\nNONCE\nBODY_SHA256`，时间戳使用毫秒 ISO8601（`.000Z`），签名 PATH 不含域名与 query；平台业务错误从 `{error:{code,message}}` 子对象展开映射为中文提示

### 新增

- **充值实名开关**：`finance.recharge_requires_verification`（默认开启，行为与既往一致），管理端设置页新增「账户与财务」分组可关闭，面向非大陆主体部署允许未实名用户充值
- **代理组全局默认折扣率**（`agent_groups.default_discount_rate`）：折扣矩阵未覆盖的商品（未挂折扣组/折扣组停用/矩阵无记录）按默认折扣率兜底生效，矩阵命中优先；管理端代理组表单可配置，留空保持仅矩阵生效的既有行为
- 被对接补充 `/provision/button` 控制按钮接口（`id` + `func` 分发电源/VNC 操作）与硬关机、硬重启支持
- 官方文档站新增 [TuraIDC 作为上游被魔方财务对接参考](../develop/integrations/zjmf-upstream-api.md)（hostname 前缀、账号要求、状态码语义与 405 排查指引）

### 变更

- 后端测试提速与稳定性：`redis_volatile` 缓存 driver 可经 `CACHE_VOLATILE_DRIVER` 覆盖（测试环境切 array，无需真实 Redis）；测试基类适配本机 mysql CLI 路径；修复两个既有坏测试；测试文档新增 Windows 直跑 phpunit 的快速路径指引

### 升级提示

- 执行 `php artisan migrate`（`agent_groups` 新增 `default_discount_rate` 可空列，不配置不影响现有行为）
- 需要全局代理折扣的站点，到管理端「代理折扣 → 代理组」配置默认折扣率
- 对接魔方财务的站点，确认上游 hostname 为 `https://域名/api/v2/zjmf` 形式（详见对接参考文档）且对接账号处于启用状态

## [v0.3.4] - 2026-09-04

### 新增

- **代理折扣体系**：商品折扣分组、代理组与折扣矩阵，新购/续费计价接入代理折扣，含成本价保护与优惠券兼容；管理端新增折扣管理页面，官网商品列表展示代理折扣价
- **开放 API（Open API v2）**：API 密钥生成/校验、scope 与 IP 白名单、调用审计；开放商品目录与报价、订单、服务、余额接口；用户端新增「API 密钥」管理页，管理端新增开放接口配置与密钥管理
- **魔方财务上游协议**：TuraIDC 可作为上游服务商被魔方财务（ZJMF）对接；新增上游余额自动同步与商品库存定时刷新
- **工单上游传递**：工单按规则转发上游，含传递规则管理、上游附件上传接口启用开关（默认关闭）、回调签名校验与推送日志；传递设置权限独立化
- **Web 安装向导**：新增可视化安装向导与 `app:install` 安装命令，支持部署级令牌控制与失败锁清理
- **插件市场**：插件索引同步、审核锁定下载、安全解压与手动 zip 安装；新增 `plugin:make` 脚手架与插件包规范（独立插件模板仓库 [25Cloud/turaidc-plugin-template](https://github.com/25Cloud/turaidc-plugin-template)）
- **MySQL 5.7 支持**：兼容 MySQL 5.7.8+，移除窗口函数依赖、修复 5.7 隐式时间戳缺陷，并加装安装期数据库版本闸门
- **服务实例增强**：实例详情本地快照与异步同步，补齐上游控制操作（含 ZJMF 暂停/解除暂停）；后台服务实例独立管理页，全站实例名称可点击直达
- 用户控制台改动态 tab 导航，兼容魔方财务自定义区域
- 管理端支持编辑用户实名认证信息（状态/姓名/证件号/状态说明）；代理分组支持「无代理分组」
- 官网 SEO 动态渲染：Laravel 读库生成完整 HTML，利于搜索引擎收录
- 用户端充值支持小数金额（最多两位小数）
- 用户新建工单可指定管理员，自动以其名义预回复
- 产品目录批量操作与强制删除、拖拽排序、多标签页增强
- 选购页规格亮点展示，商品名移除规格 slug 后缀
- 官方文档站上线（[docs-web](https://github.com/25Cloud/TuraIDC/tree/main/docs-web)，VitePress 构建），主题支持深浅色切换动效与增强阅读面板

### 性能

- 拆除会员等级长事务、消除 schema 内省风暴、管理端日志分页改延迟关联
- CORS 允许浏览器缓存预检结果，减少约三分之一的跨源往返
- 心跳调度削减每分钟冗余查询；插件配置 60 秒缓存，去掉每次调用的 information_schema 检查
- 官网商品卡改标签缓存（商品/分组/折扣组变更 2 秒合并失效）；优惠券商品分组新增整树接口，替代递归逐层分页

### 修复

- **安全**：修复 zjmf_bridge 任意用户 JWT 伪造漏洞并补齐续费金额口径；修复官网 SEO 存储型 XSS；开放 API 密钥校验改等值命中并落实限流；收敛散落的 XSS 防护，撤回误伤邮件模板的净化方案
- 修复续费 500 与商品展示名 remark HTML 渗入；状态同步增加续费保护，避免续费成功后仍被上游暂停误杀
- 修复管理端编辑用户资料保存失败；用户写操作失败时补上错误提示，并分离写入与刷新的错误处理
- 启动屏改用管理员设置的站点名，不再固定显示「图拉云」
- 修复多标签页切换后页面状态重置、右键菜单瞬间消失、中键触发浏览器滚动
- 修复人机验证（Corptcha）内联渲染，未验证提交不再无限转圈
- 删除对接商品后释放上游商品，允许重新对接
- 修复 CPU 型号/睿频批量设置与代理折扣全链路
- 修复管理端会话与标签页缺陷、插件哈希静默丢弃与关系类型缺失
- 锁定 vue 运行时 3.5.41 修复循环 chunk 初始化崩溃；压平 VitePress 构建分块消除循环依赖

### 文档

- 官方文档站与 EdgeOne Pages 构建配置；新增裸机源码部署指南
- 统一文档结构基线（目录英文化、编号元信息与目录归属），整理仓库根目录分散文档
- 插件市场落地状态与开发者发布流程（PR 审核 + tag/sha 锁定）、插件包规范模板仓库链接

### 升级提示

- 新增 19 个迁移（工单上游传递、代理折扣、开放 API、上游余额等表），升级后执行 `php artisan migrate`
- 启用工单上游传递需在 `backend/.env` 设置 `TICKET_UPSTREAM_CALLBACK_SECRET`（生产环境必须为随机高强度值，留空则拒绝服务）
- 队列拆分为 provision 与业务两组（`TURAIDC_PROVISION_QUEUES` / `TURAIDC_BUSINESS_QUEUES`），未配置时代码默认值即生效，Docker 部署建议同步 `.env.example`
- 官网 SEO 动态渲染新增 `SEO_FRONTEND_SHELL_URL` 等配置，源码部署需按 `.env.example` 指向前端产物路径

## [v0.3.3] - 2026-08-20

### 修复

- ZJMF Bridge 插件启用失败（"Provider 初始化未完成"）：`PluginProviderRegistry` 的系统级组件检查误伤 addons 域插件——addons（如 zjmf_bridge）注册自己的路由命名空间与中间件别名属合法能力，现豁免该检查，但仍禁止注册系统级调度

### 文档

- README Trusted Partners 新增合作伙伴：7iNet、StarVM 星空云、二五云

## [v0.3.2] - 2026-08-20

### 修复

- 短信找回密码报"短信服务暂不可用"：
  - 阿里云短信错误码（`biz.FREQUENCY` 等）映射为用户可读文案并透传，不再被两层通用化吞掉
  - 新增"每分钟/目标号码"限流（默认 1 条），提前拦截避免打到服务商触发阿里云频繁限制
  - `sendPhoneCode` 对插件层 `BusinessException` 直接透传用户可读原因
- 人机验证（Corptcha）内嵌组件预先完成被重置回退：
  - 无挂起动作时保留验证结果（`verifiedResult` 一次性消费），按钮触发时取出并重置组件，保证 token 单次使用
  - 未完成验证时点击操作先提示"请先完成人机验证"再唤起组件（登录/注册/找回密码/换绑手机邮箱）

## [v0.3.1] - 2026-08-20

首个开源发布版本，欢迎试用与反馈。开发交流：QQ 群 1105174267。

### 开源初始化

- 项目自有代码许可证由 Apache-2.0 调整为 AGPL-3.0-or-later，TDesign 原始代码保留 MIT 许可
- 重构仓库结构为 monorepo（backend / frontend-admin-v3 / frontend-user-v3-www / frontend-user-v4-console / shared）
- 移除测试文件、AI 协作中间态文档与内部工具脚本，适配开源发布
- 新增开源许可证与部署、贡献文档
- 源码中硬编码的生产域名替换为占位符 `example.com`

### 新增

- 人机验证插件 Corptcha（与 GeeTest / Vaptcha 同接口，`initGeetest4` 兼容适配，登录/注册/找回密码页可见容器渲染）
- Docker / 1Panel 一键部署（`deploy/docker/`，GitHub Actions 自动构建推送镜像）
- 三个前端页面合一与混合部署模式
- 智简魔方财务（ZJMF）迁移工具集：
  - `app:reorganize-product-groups` 三级分组重建与 `service_type_code` 派生
  - `app:sync-upstreams` 上游同步与 API 密钥解密（DES-CBC / openssl legacy）
  - `app:migrate-real-name` 实名认证迁移
  - `app:fix-os-versions` OS 配置项 version 修复
  - `app:backfill-config-options` 跨库补齐配置项
  - `services:backfill-upstream-bindings` 服务实例上游绑定回填
  - `mofang_config_options_migrator.py` 配置项迁移脚本
- 完整迁移教程：[从智简魔方财务系统迁移](../guide/migrate/zjmf-finance.md)

### 修复

- 官网品牌配置不同步：Logo / Favicon / 网页标题 / QQ 群链接
- 接口 500：`perPage` 签名与基类不一致（工单/账单/通知列表）
- PR #13 审查的 4 个 Critical 安全风险
- 邮件模板明暗色适配完善（各模板独立 accent 与暗色亮色映射）
- CORS 支持 `CORS_ALLOWED_ORIGINS` 额外来源（官网备用域名）
- 迁移器 pricing 扁平格式 `{"monthly":"25.00"}`（修复价格为零与"无效计费周期"）
- 补充 tencentos 系统图标

### 文档

- README：Logo、动态徽章、架构图、生态合作、Star History（加密嵌入）、贡献者、开发交流群
- README 对比板块「我们没有 / 我们有」与 Roadmap
- 部署指南（宝塔 / Docker 与 1Panel / 部署与调度）、迁移教程、AGPL 许可说明

## [1.0.0] - 初始开源版本

### 功能

- 管理后台：商品 / 订单 / 财务 / 用户 / 工单 / 插件 / 内容管理
- 官网门户：产品展示、下单、内容与帮助中心
- 用户控制台：服务管理、续费、充值、工单、分销
- 后端：Laravel 12 API、Sanctum 鉴权、调度任务、队列、日志归档
