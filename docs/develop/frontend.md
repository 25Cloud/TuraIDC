---
status: current
updated: 2026-12-31
owner: frontend
---

# 前端项目规范

本文是前端模板与 `shared` 共享包的当前规范，面向维护这些项目的开发者和代理。UI 框架不可混用：同一套模板只能使用一种 UI 库，官网默认模板用 Element Plus，用户控制台默认模板 TDesign、第二套模板 Arco Design，管理端固定 TDesign。

## 1. 当前前端项目

- `frontend-admin-v3`：管理端，Vue 3 + Vite + TypeScript + TDesign Vue Next；固定，不参与模板切换。
- `frontend-user-v3-www`：官网与用户入口的 Element Plus 默认模板（www 端预留模板机制，后续第二套只需在注册表登记）。
- `frontend-user-v4-console`：用户控制台 TDesign 默认模板，Vue 3 + Vite + TypeScript + TDesign Vue Next。
- `frontend-user-v4-console-arco`：用户控制台 Arco Design 模板（Vue 3 + Vite + TypeScript + `@arco-design/web-vue`），由 fork `0f3c86700` 迁移并按 main 当前业务/权限/路由补齐，不含 AI 助手等 fork 私有功能。
- `shared`：跨端共享包，导出状态、runtime、content 和用户控制台基础组件；新模板可只复用纯逻辑层，不要求引入 `shared/user-v3` 的 TDesign UI。

### 1.1 模板注册表与选择机制

- 唯一清单是仓库根 [frontend-templates.json](../../frontend-templates.json)：登记每个对外端（`www`、`console`、`admin`）的默认模板、可选模板、`dir`、`workspace`、`ui` 与 `switchable`。新增模板只改注册表并把源码放进独立 workspace，不要到处写死目录名。构建脚本、架构检查、后端选项接口与部署脚本都从这里解析。
- 后台「站点设置 → 界面模板」维护 `basic` 分组的 `frontend_template_www` / `frontend_template_console`，选项由后端读注册表动态返回。普通用户没有写入口；管理端 `switchable: false` 固定 TDesign，不参与切换。
- 切换只改运行时 `frontend-runtime/<端>/current` 软链，指向 `frontend-runtime/<端>/<模板>/`。Nginx 的 www / console root 指向稳定 `current`，因此域名、路径与 SEO 不变；管理端 root 保持 `frontend-admin-v3/dist`。
- 每套模板独立 workspace、独立构建、独立产物目录，不把两套 UI 库打进同一运行产物。`build_frontends.mjs` 的 `verifyDist` 会检查每个产物只含所属 UI 依赖；`check:architecture` 按注册表的 `ui` 检查各模板 `package.json` 未混用其它 UI 库。
- 构建/发布：

```bash
node backend/scripts/build_frontends.mjs --list-templates
node backend/scripts/build_frontends.mjs --dry-run --target console --template arco
node backend/scripts/build_frontends.mjs --all-templates --runtime-dir frontend-runtime
php artisan frontend:templates:sync            # 按后台配置切换 current；可带 www 或 console 只同步一端
bash deploy/build-frontends.sh                 # 生产：全模板构建 + 发布 + 激活
```

- 回滚：后台把模板选回原值保存即可立即切回，旧模板产物保留在 `frontend-runtime/<端>/<模板>/`；无需重新构建或变更 URL。产物仍受各自 `.gitignore` 与 `frontend-runtime/` 忽略规则保护，不提交构建产物。

旧路径 `frontend-admin`、`frontend-client`、`frontend-user-v3-console`、`frontend-www-v2`、`frontend-console-v2` 当前不存在，不要新增引用。不要新建一个“合并全部 UI 库”的 mega-app；模板是独立 workspace。

各前端模板的构建配置里，静态资源分类与 gzip/Brotli 预压缩统一走 `shared/vite/buildAssets.mjs`（`resolveAssetFileName`、`createPrecompressedAssetsPlugin`）——不要在某一端再写一份副本；预压缩按 `configResolved` 的 `build.outDir` 取目录，自定义输出路径也能跟上。产物体积由 `shared/scripts/check-bundle-budget.mjs` 在 CI 里守卫（超阈值直接红，避免优化成果被后续随手引入的大依赖吃掉）。

## 2. 通用规则

- 使用 Vue 3 `script setup` + Composition API。
- HTTP 请求走各端现有 `src/api/*` 与 request/runtime 工具，不直接创建 axios 实例。
- Token、session、站点信息走现有 auth/runtime/store，不直接读写 localStorage 键。
- 复杂页面逻辑下沉到同目录 `composables`、`domains`、`features`、`services` 或 `utils`。
- 用户可见文案使用简体中文，错误提示优先读取后端 `message` 和 `data.errors`，不要展示英文异常或第三方原始错误。
- 状态展示先复用 `@turaidc/shared`。

## 3. `frontend-admin-v3`

目录约定：

- `src/main.ts`：应用入口。
- `src/permission.ts`：路由守卫。
- `src/router/modules/`：按业务域拆分路由。
- `src/store/modules/`：Pinia 状态。
- `src/pages/`：页面，按业务域组织。
- `src/api/`：管理端 API 封装。
- `src/style/`：Less 样式与主题变量。
- `src/layouts/`：管理端布局。

实现约束：

- UI 只用 TDesign Vue Next。
- 图标只用 `tdesign-icons-vue-next`。
- 权限码与后端 `App\Support\AdminPermissions` 对齐。
- 页面不新增 Element Plus 组件、样式或图标。
- 管理列表页不做说明型页头大卡片，优先筛选区、指标区、工具栏、表格卡片。
- 管理端页面禁止新增独立“头部说明卡片”。

验证：

```bash
cd frontend-admin-v3
pnpm run build
```

## 4. `frontend-user-v3-www`

目录约定：

- `src/main.js`：应用入口。
- `src/app/`：bootstrap、router、runtime、stores 等核心能力。
- `src/api/`：站点与用户 API。
- `src/pages/website/`：官网页面路由入口；实现主体在 `src/views/website/`，`pages` 下多为转发壳。
- `src/pages/common/`：通用页面（当前为 `NotFound.vue`）。
- `src/views/website/`：官网页面实现主体（首页、产品、产品详情、内容、SEO 落地页）。
- `src/domains/`：领域逻辑（当前仅 `products`）。
- `src/assets/styles/`：Sass token、全局样式、Element Plus 样式入口。

实现约束：

- UI 使用 Element Plus 和 `@element-plus/icons-vue`。
- 本应用是纯官网门户，不含登录注册与用户中心；认证与控制台页面在 `frontend-user-v4-console`。
- 官网首页与产品页可以有更强视觉表现。
- 购买、结算、优惠券、恢复下单优先复用 `src/domains/products/*` 与现有 composables。
- SEO 由后端 Laravel 动态渲染（`backend/app/Services/Site/SeoRenderService.php`）：公开页面 head meta、JSON-LD 与正文快照由后端读数据库生成，前端构建不再做 prerender/sitemap/robots 静态生成（`scripts/generate-sitemap.mjs`、`scripts/prerender-www.mjs` 已移除）；页面路由 meta 仍用于 SPA 运行时的 `document.title` 等前端同步。
- 新增强公开页面时，同步在后端 `SeoRenderService::resolvePage()` 登记路径与 meta，避免前端路由与 SEO 渲染口径不一致。

验证：

```bash
cd frontend-user-v3-www
pnpm run build
pnpm run test:e2e
pnpm run verify:refactor
```

只做小改时至少执行 `pnpm run build`；涉及重构或共享逻辑时追加 `verify:refactor`；改动顶栏下拉、加载态、键盘交互等可回归行为时追加 `test:e2e`（Playwright，用例自带接口拦截，不依赖后端与数据库）。

## 5. `frontend-user-v4-console`（控制台 TDesign 默认模板）

目录约定：

- `src/main.ts`：应用入口。
- `src/permission.ts`：路由守卫。
- `src/router/`：控制台路由。
- `src/store/`：Pinia 状态。
- `src/pages/client/`：控制台页面。
- `src/domains/`：账户、财务、服务、工单、内容、营销、工具等领域逻辑。
- `src/composables/`：控制台组合逻辑。
- `src/api/`：用户端 API 封装。
- `src/style/`：Less 样式和 TDesign token。

实现约束：

- UI 只用 TDesign Vue Next。
- 图标只用 `tdesign-icons-vue-next`。
- 优先复用 `shared/user-v3` 的 `PageScaffold`、`DataState`、`StatusTag`、弹窗/抽屉/布局组件。
- 控制台页面优先稳定信息架构，不做官网式 Hero、深色大屏或装饰优先布局。
- `/client/*` 控制台业务能力与后端 `/api/v2/client/*` 对齐。
- 财务记录页面（账单、订单、充值的列表和详情页）禁止使用统计/指标卡片。
- 页面根元素使用 `padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l)`；手机端所有页面 padding 统一为 12px，禁止使用 `paddingLR-s` 或 `paddingTB-m`。

验证：

```bash
cd frontend-user-v4-console
pnpm run build
pnpm run verify:refactor
```

只做小改时至少执行 `pnpm run build`；涉及重构或共享逻辑时追加 `verify:refactor`。

### 5.1 `frontend-user-v4-console-arco`（控制台 Arco Design 模板）

- 目录约定与默认模板同构：`src/api`、`src/domains`、`src/pages`、`src/layouts`、`src/locales` 等独立成包，不复用 `shared/user-v3` 的 TDesign UI 组件。
- UI 与图标只用 `@arco-design/web-vue`、`@arco-design/web-vue/es/icon` 与 `@arco-design/color`；禁止引入 `tdesign-vue-next`、`tdesign-icons-vue-next`、`tvision-color` 或 `<t-*>` / `--td-*` 样式变量。
- 业务、权限、路由、接口与默认模板保持同一套 `/api/v2/client/*`：Passkey、两步验证、第三方绑定、个人中心概览、多 IP 服务列表、支付方式目录、打印、工单富文本等 main 功能必须同步；不得带入 fork 的 AI 助手等私有业务。
- 验证：

```bash
cd frontend-user-v4-console-arco
pnpm run lint
pnpm run build:type
pnpm run build
pnpm run verify:refactor
```

## 6. `shared`

主要导出：

- `@turaidc/shared/statusConfig`（状态文案、颜色与标签的唯一真源）
- `@turaidc/shared/runtime`
- `@turaidc/shared/content`
- `@turaidc/shared/user-v3`（含 `StatusTag.vue` 等共用组件）

规则：

- 状态文案、颜色和标签不要在页面里另写一套。
- runtime 能力优先从 `shared/runtime` 或各端已有 runtime 封装接入。
- 修改 `shared` 后至少执行：

```bash
pnpm run typecheck:shared
pnpm run test:shared
```

并按影响范围执行对应前端 build。

## 7. 根 workspace 命令

```bash
pnpm run dev:admin-v3
pnpm run dev:user-v3-www
pnpm run dev:user-v4-console
pnpm run dev:user-v4-console-arco

pnpm run build:frontends              # 按环境变量/默认选中的每端一套模板构建
pnpm run build:user-v4-console-arco    # 只构建 Arco 控制台
pnpm run build:frontends:all          # 构建注册表内全部模板（各模板独立 dist）
pnpm run build:frontends:runtime      # 全模板构建并发布到 frontend-runtime/
pnpm run test:frontend-templates      # 注册表与构建配置单测
pnpm run typecheck:frontends
pnpm run lint:frontends
pnpm run test:frontends
pnpm run verify:frontends
```

根 `package.json` 只保留当前真实 workspace；`pnpm-workspace.yaml` 必须包含每个模板目录。新增前端模板时，必须同步更新 `frontend-templates.json`、`pnpm-workspace.yaml`、`package.json`、`pnpm-lock.yaml`、`AGENTS.md`、`docs/develop/local-development.md` 和本规范。

## 关联文档

- [视觉与交互规范](design.md)：三端视觉 token 与交互边界。
- [架构现状说明](architecture.md)：前端在系统中的位置与运行方式。
- [本地启动指南](local-development.md)：开发与构建命令。
