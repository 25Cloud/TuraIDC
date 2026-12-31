---
status: current
updated: 2026-12-31
owner: frontend
source: develop/frontend.md
sourceHash: 9beab199221dd499025e75ad22f636a8ae948c27e21371af79bedcb239493058
generated: zh-hk
---

<!-- 本檔案由 docs-i18n.mjs trad zh-hk 從 docs/develop/frontend.md 產生，請勿手動編輯。 -->
# 前端項目規範

本文是前端模板與 `shared` 共享包的當前規範，面向維護這些項目的開發者和代理。UI 框架不可混用：同一套模板只能使用一種 UI 庫，官網默認模板用 Element Plus，用戶控制台默認模板 TDesign、第二套模板 Arco Design，管理端固定 TDesign。

## 1. 當前前端項目

- `frontend-admin-v3`：管理端，Vue 3 + Vite + TypeScript + TDesign Vue Next；固定，不參與模板切換。
- `frontend-user-v3-www`：官網與用戶入口的 Element Plus 默認模板（www 端預留模板機制，後續第二套只需在註冊表登記）。
- `frontend-user-v4-console`：用戶控制台 TDesign 默認模板，Vue 3 + Vite + TypeScript + TDesign Vue Next。
- `frontend-user-v4-console-arco`：用戶控制台 Arco Design 模板（Vue 3 + Vite + TypeScript + `@arco-design/web-vue`），由 fork `0f3c86700` 遷移並按 main 當前業務/權限/路由補齊，不含 AI 助手等 fork 私有功能。
- `shared`：跨端共享包，導出狀態、runtime、content 和用戶控制台基礎組件；新模板可只複用純邏輯層，不要求引入 `shared/user-v3` 的 TDesign UI。

### 1.1 模板註冊表與選擇機制

- 唯一清單是倉庫根 [frontend-templates.json](https://github.com/25Cloud/TuraIDC/blob/main/frontend-templates.json)：登記每個對外端（`www`、`console`、`admin`）的默認模板、可選模板、`dir`、`workspace`、`ui` 與 `switchable`。新增模板只改註冊表並把源碼放進獨立 workspace，不要到處寫死目錄名。構建腳本、架構檢查、後端選項接口與部署腳本都從這裡解析。
- 後台「站點設置 → 界面模板」維護 `basic` 分組的 `frontend_template_www` / `frontend_template_console`，選項由後端讀註冊表動態返回。普通用戶沒有寫入口；管理端 `switchable: false` 固定 TDesign，不參與切換。
- 切換隻改運行時 `frontend-runtime/<端>/current` 軟鏈，指向 `frontend-runtime/<端>/<模板>/`。Nginx 的 www / console root 指向穩定 `current`，因此域名、路徑與 SEO 不變；管理端 root 保持 `frontend-admin-v3/dist`。
- 每套模板獨立 workspace、獨立構建、獨立產物目錄，不把兩套 UI 庫打進同一運行產物。`build_frontends.mjs` 的 `verifyDist` 會檢查每個產物只含所屬 UI 依賴；`check:architecture` 按註冊表的 `ui` 檢查各模板 `package.json` 未混用其它 UI 庫。
- 構建/發佈：

```bash
node backend/scripts/build_frontends.mjs --list-templates
node backend/scripts/build_frontends.mjs --dry-run --target console --template arco
node backend/scripts/build_frontends.mjs --all-templates --runtime-dir frontend-runtime
php artisan frontend:templates:sync            # 按后台配置切换 current；可带 www 或 console 只同步一端
bash deploy/build-frontends.sh                 # 生产：全模板构建 + 发布 + 激活
```

- 回滾：後台把模板選回原值保存即可立即切回，舊模板產物保留在 `frontend-runtime/<端>/<模板>/`；無需重新構建或變更 URL。產物仍受各自 `.gitignore` 與 `frontend-runtime/` 忽略規則保護，不提交構建產物。

舊路徑 `frontend-admin`、`frontend-client`、`frontend-user-v3-console`、`frontend-www-v2`、`frontend-console-v2` 當前不存在，不要新增引用。不要新建一個“合併全部 UI 庫”的 mega-app；模板是獨立 workspace。

各前端模板的構建配置裡，靜態資源分類與 gzip/Brotli 預壓縮統一走 `shared/vite/buildAssets.mjs`（`resolveAssetFileName`、`createPrecompressedAssetsPlugin`）——不要在某一端再寫一份副本；預壓縮按 `configResolved` 的 `build.outDir` 取目錄，自定義輸出路徑也能跟上。產物體積由 `shared/scripts/check-bundle-budget.mjs` 在 CI 裡守衞（超閾值直接紅，避免優化成果被後續隨手引入的大依賴吃掉）。

## 2. 通用規則

- 使用 Vue 3 `script setup` + Composition API。
- HTTP 請求走各端現有 `src/api/*` 與 request/runtime 工具，不直接創建 axios 實例。
- Token、session、站點信息走現有 auth/runtime/store，不直接讀寫 localStorage 鍵。
- 複雜頁面邏輯下沉到同目錄 `composables`、`domains`、`features`、`services` 或 `utils`。
- 用戶可見文案使用簡體中文，錯誤提示優先讀取後端 `message` 和 `data.errors`，不要展示英文異常或第三方原始錯誤。
- 狀態展示先複用 `@turaidc/shared`。

## 3. `frontend-admin-v3`

目錄約定：

- `src/main.ts`：應用入口。
- `src/permission.ts`：路由守衞。
- `src/router/modules/`：按業務域拆分路由。
- `src/store/modules/`：Pinia 狀態。
- `src/pages/`：頁面，按業務域組織。
- `src/api/`：管理端 API 封裝。
- `src/style/`：Less 樣式與主題變量。
- `src/layouts/`：管理端佈局。

實現約束：

- UI 只用 TDesign Vue Next。
- 圖標只用 `tdesign-icons-vue-next`。
- 權限碼與後端 `App\Support\AdminPermissions` 對齊。
- 頁面不新增 Element Plus 組件、樣式或圖標。
- 管理列表頁不做説明型頁頭大卡片，優先篩選區、指標區、工具欄、表格卡片。
- 管理端頁面禁止新增獨立“頭部説明卡片”。

驗證：

```bash
cd frontend-admin-v3
pnpm run build
```

## 4. `frontend-user-v3-www`

目錄約定：

- `src/main.js`：應用入口。
- `src/app/`：bootstrap、router、runtime、stores 等核心能力。
- `src/api/`：站點與用戶 API。
- `src/pages/website/`：官網頁面路由入口；實現主體在 `src/views/website/`，`pages` 下多為轉發殼。
- `src/pages/common/`：通用頁面（當前為 `NotFound.vue`）。
- `src/views/website/`：官網頁面實現主體（首頁、產品、產品詳情、內容、SEO 落地頁）。
- `src/domains/`：領域邏輯（當前僅 `products`）。
- `src/assets/styles/`：Sass token、全局樣式、Element Plus 樣式入口。

實現約束：

- UI 使用 Element Plus 和 `@element-plus/icons-vue`。
- 本應用是純官網門戶，不含登錄註冊與用戶中心；認證與控制台頁面在 `frontend-user-v4-console`。
- 官網首頁與產品頁可以有更強視覺表現。
- 購買、結算、優惠券、恢復下單優先複用 `src/domains/products/*` 與現有 composables。
- SEO 由後端 Laravel 動態渲染（`backend/app/Services/Site/SeoRenderService.php`）：公開頁面 head meta、JSON-LD 與正文快照由後端讀數據庫生成，前端構建不再做 prerender/sitemap/robots 靜態生成（`scripts/generate-sitemap.mjs`、`scripts/prerender-www.mjs` 已移除）；頁面路由 meta 仍用於 SPA 運行時的 `document.title` 等前端同步。
- 新增強公開頁面時，同步在後端 `SeoRenderService::resolvePage()` 登記路徑與 meta，避免前端路由與 SEO 渲染口徑不一致。

驗證：

```bash
cd frontend-user-v3-www
pnpm run build
pnpm run test:e2e
pnpm run verify:refactor
```

只做小改時至少執行 `pnpm run build`；涉及重構或共享邏輯時追加 `verify:refactor`；改動頂欄下拉、加載態、鍵盤交互等可迴歸行為時追加 `test:e2e`（Playwright，用例自帶接口攔截，不依賴後端與數據庫）。

## 5. `frontend-user-v4-console`（控制台 TDesign 默認模板）

目錄約定：

- `src/main.ts`：應用入口。
- `src/permission.ts`：路由守衞。
- `src/router/`：控制台路由。
- `src/store/`：Pinia 狀態。
- `src/pages/client/`：控制台頁面。
- `src/domains/`：賬戶、財務、服務、工單、內容、營銷、工具等領域邏輯。
- `src/composables/`：控制台組合邏輯。
- `src/api/`：用戶端 API 封裝。
- `src/style/`：Less 樣式和 TDesign token。

實現約束：

- UI 只用 TDesign Vue Next。
- 圖標只用 `tdesign-icons-vue-next`。
- 優先複用 `shared/user-v3` 的 `PageScaffold`、`DataState`、`StatusTag`、彈窗/抽屜/佈局組件。
- 控制台頁面優先穩定信息架構，不做官網式 Hero、深色大屏或裝飾優先佈局。
- `/client/*` 控制台業務能力與後端 `/api/v2/client/*` 對齊。
- 財務記錄頁面（賬單、訂單、充值的列表和詳情頁）禁止使用統計/指標卡片。
- 頁面根元素使用 `padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l)`；手機端所有頁面 padding 統一為 12px，禁止使用 `paddingLR-s` 或 `paddingTB-m`。

驗證：

```bash
cd frontend-user-v4-console
pnpm run build
pnpm run verify:refactor
```

只做小改時至少執行 `pnpm run build`；涉及重構或共享邏輯時追加 `verify:refactor`。

### 5.1 `frontend-user-v4-console-arco`（控制台 Arco Design 模板）

- 目錄約定與默認模板同構：`src/api`、`src/domains`、`src/pages`、`src/layouts`、`src/locales` 等獨立成包，不復用 `shared/user-v3` 的 TDesign UI 組件。
- UI 與圖標只用 `@arco-design/web-vue`、`@arco-design/web-vue/es/icon` 與 `@arco-design/color`；禁止引入 `tdesign-vue-next`、`tdesign-icons-vue-next`、`tvision-color` 或 `<t-*>` / `--td-*` 樣式變量。
- 業務、權限、路由、接口與默認模板保持同一套 `/api/v2/client/*`：Passkey、兩步驗證、第三方綁定、個人中心概覽、多 IP 服務列表、支付方式目錄、打印、工單富文本等 main 功能必須同步；不得帶入 fork 的 AI 助手等私有業務。
- 驗證：

```bash
cd frontend-user-v4-console-arco
pnpm run lint
pnpm run build:type
pnpm run build
pnpm run verify:refactor
```

## 6. `shared`

主要導出：

- `@turaidc/shared/statusConfig`（狀態文案、顏色與標籤的唯一真源）
- `@turaidc/shared/runtime`
- `@turaidc/shared/content`
- `@turaidc/shared/user-v3`（含 `StatusTag.vue` 等共用組件）

規則：

- 狀態文案、顏色和標籤不要在頁面裡另寫一套。
- runtime 能力優先從 `shared/runtime` 或各端已有 runtime 封裝接入。
- 修改 `shared` 後至少執行：

```bash
pnpm run typecheck:shared
pnpm run test:shared
```

並按影響範圍執行對應前端 build。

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

根 `package.json` 只保留當前真實 workspace；`pnpm-workspace.yaml` 必須包含每個模板目錄。新增前端模板時，必須同步更新 `frontend-templates.json`、`pnpm-workspace.yaml`、`package.json`、`pnpm-lock.yaml`、`AGENTS.md`、`docs/develop/local-development.md` 和本規範。

## 關聯文檔

- [視覺與交互規範](design.md)：三端視覺 token 與交互邊界。
- [架構現狀説明](architecture.md)：前端在系統中的位置與運行方式。
- [本地啟動指南](local-development.md)：開發與構建命令。
