---
status: 进行中
updated: 2026-12-16
owner: frontend-www
---

# www 内容页与选购页体验修复（2026-12-16）

**Goal:** 修掉站长在 www 端反馈的一批体验缺陷：公告/帮助详情页在宽屏与超宽屏铺满无留白、公告阅读数刷新 +2、发布时间不遵循后台配置；侧栏二级分组展开时骨架固定三行导致跳动；卡片式选购进入配置页与返回时侧栏整块重渲闪白、右侧切换无骨架。

**Architecture:** 内容页（公告/帮助）共用 `ContentDetailPage` / `ContentListPage`，宽度约束与发布时间口径在组件内统一；阅读数在后端 `ContentArticleService::publishedDetail` 做「同 IP+UA 30 分钟去重」；目录数据从「实例级 Map」提升为模块级共享缓存（`sharedCatalogCache.js`），配置页不再请求目录类型；配置页外壳与加载态拆开，异步组件补 `loadingComponent`（含侧栏占位的壳骨架）。

**Tech Stack:** Vue 3、Vite、Element Plus、Playwright、Laravel 12、PHPUnit。

---

## 现状与根因（均已实证）

| 现象                      | 根因                                                                                                                                                              | 证据                                                                         |
| ------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| 公告/帮助详情页左右贴边   | `.content-reader-page` 没有任何宽度约束，靠 `.site-main` 块级宽度撑满视口（站点标准是 `.container` 的 `min(1200px, 100% - 48px)`）                                | 生产实测 2560px 视口下容器宽 2554px、`left=0`                                |
| 列表页同样铺满            | `.content-list-page` 同上                                                                                                                                         | 同一套布局                                                                   |
| 阅读数刷新一次 +2         | `api.25y.cn` 走腾讯 EdgeOne（CNAME `*.mpaid.cn`，响应头 `l-via`），一次页面访问可能回源两次（边缘预热/回源合并），后端直接 `increment` 就翻倍                     | 生产日志每次页面加载仅 1 条 GET，但 `view_count` 13→15→17；单次 curl 只 +1   |
| 发布时间不遵循配置        | `currentPublishTime` 把 `updated_at` 排在最前，编辑正文即覆盖站长填的 `publish_at`（www 与 console 两处都有）                                                     | 本地 mock：配置 `2026-12-01`、`updated_at=2026-12-10`，页面显示 12-10        |
| 侧栏三级分组骨架固定 3 行 | `ProductGroupNav.vue` 写死 `v-for="index in 3"`，而真实的 `children_count` 在点开前就已经随 `groups` 到位                                                         | 实测 children_count=2 时骨架 122px、真实列表 78px（差 44px）；=7 时差 156px  |
| 卡片 → 配置页侧栏闪白     | 配置页整块 `.pd-shell`（含侧栏）被 `v-if="loading && !product"` 藏在骨架后；且目录缓存是 `<script setup>` 里的实例级 Map，重挂载即清空 → 每次进出重打三遍目录接口 | 代码定位：`ProductDetail/index.vue` 模板头 + `catalogGroupCache = new Map()` |
| 右侧切换无骨架            | `defineAsyncComponent` 只传 loader，没有 `loadingComponent`，chunk（52KB）下载期渲染空注释节点 = 纯白                                                             | `ProductsRoute.vue` 原实现                                                   |

---

## 已完成的改动

### 1. 内容页宽度与发布时间

- `views/website/content/ContentDetailPage.vue`
  - `.content-reader-page` 加 `width: min(1200px, calc(100% - 48px)); margin: 0 auto;`（与站点 `.container` 同口径，公告与帮助共用同一组件，一处修好两条路由）
  - `currentPublishTime` 优先级改为 `publish_at → last_published_at → created_at`（编辑正文不再挪动发布时间）
- `views/website/content/ContentListPage.vue`：同样的容器约束 + `padding-top: 8px`，与详情页宽度一致（列表 ↔ 详情切换不再横向跳）
- `frontend-user-v4-console/src/domains/content/useContent.ts`：控制台的 `currentPublishTime` 同一口径修正

### 2. 阅读数去重

- `backend/app/Services/Content/ContentArticleService.php::publishedDetail`
  - 同 IP + UA 指纹在 30 分钟内只 `increment` 一次（`Cache::add` 原子占位），窗口足够覆盖刷新、CDN 双回源与连续点开，又不会合并不同访客
  - 拿不到 IP（CLI/队列）时跳过去重，保持既有行为
- 新增 `backend/tests/Feature/ContentArticleViewDedupTest.php`：同访客刷新只 +1、不同 IP/UA 各 +1、帮助与公告同一套去重

### 3. 侧栏骨架按真实数量渲染

- `views/website/products/ProductGroupNav.vue`：新增 `skeletonRowCount(group)` 取 `children_count`（拿不到才退回 3），并删掉骨架容器的 `padding: 2px 0`（消除 4px 残余差）
- `views/website/products/MobileCatalogPicker.vue`：骨架条数改为「已钻取分组取 `children_count`，否则取已知 `groups.length`」
- `layout/WebsiteLayout.vue`：移动端菜单新增 `mobileGroupSkeletonCount(type)` 取 `group_count`
- 实测：`children_count=2` 时骨架 2 行 78px、真实列表 78px，**diff=0**

### 4. 卡片 → 配置页切换体验

- `views/website/ProductDetail/index.vue`
  - 拆开 `v-else`：`.pd-shell` 与侧栏始终渲染（只由 `isMobile` 决定），右侧内容区独立三态（有商品 / 加载中骨架 / 空态）
  - 首帧优先用共享缓存同步渲染侧栏（`peekCatalogTypes/Groups/Children`），缓存齐全时零请求
  - **配置页不再请求 `product-types`**：没有缓存时用商品自带的一级分组信息构造最小侧栏（深链直接打开也成立），目录接口只由选购页负责
- 新增 `views/website/products/sharedCatalogCache.js`：模块级缓存（跨组件实例存活）+ 并发去重 + `auth/guest` 分区（与 `api/site.js` 的 `catalogAuthScope` 同口径，避免代理价串号）；空数组不算命中，避免把「空侧栏」当成结果
- `views/website/products/ProductsRoute.vue`：两个异步组件补 `loadingComponent`，配置页那侧用新增的 `ProductDetailRouteSkeleton.vue`（左栏 216 + 244 与 `ProductCatalogNav` 完全等宽 + 右侧配置骨架），chunk 下载期左侧不消失
- 新增 `views/website/products/productDetailPreload.js` + `ProductCardGrid.vue` 的 `@mouseenter/@focus` 预取：悬停「立即选购」时提前拉配置页 chunk，点击时已在内存

---

## 测试与验证

- 新增 `frontend-user-v3-www/tests/e2e/content-and-catalog-experience.spec.ts`（8 条）：公告/帮助详情页与列表页 2560px 下的容器宽度与左右留白、发布时间用配置值、桌面侧栏骨架条数=children_count 且高度零跳动、移动端骨架条数=group_count
- 新增 `frontend-user-v3-www/tests/e2e/product-view-switch-no-flash.spec.ts`（3 条）：切换过程中左侧目录区采样不消失、进配置页不额外请求目录、右侧切换有骨架而非纯白、返回后目录请求不增加
- 全量 www e2e：79 passed；仅剩 7 条**既有** i18n 失败（干净基线上同样失败，见下）

---

## 遗留问题（既有，非本次引入）

| 问题                                                                | 状态 | 证据                                                                                                                   |
| ------------------------------------------------------------------- | ---- | ---------------------------------------------------------------------------------------------------------------------- |
| SEO 落地页英文语言下仍渲染中文（5 条 `seo-landing-i18n`）           | 待修 | 干净基线（stash 我的改动后）同样失败；`.seo-hero__content h1` 断言 `not.toContainText(CJK)` 得到「稳定易用的云服务器」 |
| 语言切换四语言往返、首访即英文无中文闪烁（2 条 `locale-switching`） | 待修 | 同上，基线同样失败                                                                                                     |

结论：与本次改动无关，需单独一轮排查「语言包按需加载与首帧渲染顺序」。

---

## 进度

- [x] 内容页宽度与发布时间口径
- [x] 阅读数去重（后端 + Feature 测试）
- [x] 侧栏骨架按真实数量渲染（桌面 / 移动 / 抽屉三处）
- [x] 卡片 → 配置页切换不重渲侧栏 + 右侧壳骨架 + chunk 预取
- [x] e2e：内容页与目录 8 条、切换体验 3 条；全量 www 79 passed
- [ ] SEO 落地页英文漏译（既有问题，单独一轮）

## 决策日志

- **阅读数用去重而不是拦 CDN**：EdgeOne 的回源策略不在应用控制范围内，且「同一访客短时间多次访问只算一次」本身是合理的产品口径（也顺带防刷）。
- **不做「把侧栏提到路由层」的重构**：那能彻底消除侧栏重挂载，但要同时改 `.pd-shell` / `.shop-wrap` 两套版心、900px 断点分支与大量 e2e 依赖，风险远大于收益；共享缓存 + 壳骨架已达到「侧栏不消失、数据不重拉」的效果。
- **配置页不请求目录类型**：目录接口的职责收归选购页，配置页只在缓存缺失时请求二级/三级分组，避免两个页面各拉一套（此前正是两套数据源的根源）。
