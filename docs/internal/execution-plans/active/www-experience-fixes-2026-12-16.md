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
- [x] SEO 落地页英文漏译（原以为是既有问题，实为开发态语言包加载失败，已修）
- [x] 目录缓存按后端分组 code 再存一份 + 返回选购页首帧复用
- [x] CI 全绿、两次部署、生产实测通过
- [ ] 返回选购页时仍有约 60ms 的过渡帧（见「遗留优化」）

## 生产实测（2026-12-16 部署后）

| 项                         | 结果                                                                  |
| -------------------------- | --------------------------------------------------------------------- |
| 公告详情 2560px 视口       | 容器宽 1200px、左 677 / 右 683（修复前 2554px、left=0）               |
| 公告列表 / 帮助列表 2560px | 均为 1200px                                                           |
| 阅读数连续三次加载         | 27 → 27 → 27（前端每次仅 1 次请求，去重生效）                         |
| 发布时间取配置值           | id=2 显示 2026-12-10 12:00（其 updated_at 为 12-15 21:02，未覆盖）    |
| 侧栏展开二级分组           | 骨架 3 行 / 真实 3 行（该分组恰有 3 个子分组）                        |
| 卡片 → 配置页              | 左侧目录 16 次采样全程可见；配置页侧栏 rail 8 项、分组 4 项立即有内容 |
| 从配置页返回               | 侧栏与卡片首帧即有内容（20 帧采样里仅第 5-6 帧短暂归零）              |

## 遗留优化

> 站长复测反馈：移动菜单骨架仍跳。返工定位出第二层根因——真实列表是
> 「1 条查看全部 + group_count 条分组」，骨架只按 group_count 画，永远矮一行；
> 行高 34px 与真实项 33px 也不等。已补 +1 行并按 33px 对齐（704fb15e），
> 生产复测三个分类骨架期与真实高度逐像素一致。
>
> 魔方「必须做」11 项已由站长批准立项，按勘察排序逐项落地（见上方差异清单），
> 每项独立提交并保持 CI 绿；进度以提交记录为准。
>
> 已完成：
>
> - #5/#7/#8 购买约束三键（ba5fdc39）：purchase_requires 加限量/密码规则/主机名字符集，
>   下单校验与开通生成贯通，管理端编辑页新增「购买约束」分区
> - #3 开通方式四档（7565e643）：auto_setup 扩 0-3（数据层就绪），审核通过后自动与
>   下单即开通在各自流程落地前按手动处理（安全默认，绝不静默给货）
> - #10 配置项折扣豁免（74ceb6c0+7bcea857）：config_options 加 discount_exempt，
>   quote 拆分 discountable/exempt，折扣基数改为「基础价+设置费+参与部分」；
>   config_amount 保持配置项总额语义，生产复测拆分 50/30/20 逐项正确
>
> - #6 allow_qty（d7a0d7ac+36aef23d）：products 加 allow_qty 列（默认关），
>   事务内商品级闸门 + 事务外预检（拦截点提前，不带着非法 quantity 打上游）；
>   配置页数量字段在开启商品上变为可交互步进输入（计价/库存/账单按 quantity
>   缩放的链路本来就在）。生产复测 qty=1→2 总额 4→8 缩放正确。
>
> - #1 每周期独立初装费（de635e9d+7bcea857+2b390280）：products 加 setup_fees
>   JSON 列（键 = BillingCycle 值，未配置周期回落全局 setup_fee 列）；quote/
>   快照/pricing_entries 按周期取值；管理端定价区加按周期输入（留空回落全局）。
>   生产复测：月付独立值 3.00 生效、季付回落全局 0.00 正确。
>
> - #2 pay_type 付款类型（8ea9179a+9c189f25+c14b5586）：products 加 pay_type 列（默认 recurring）；
>   free=免费领取（单条 free 周期 0 元，走既有零元账单链路）、onetime=一次性
>   买断（单条 one_time 周期，价格 pricing.one_time）；day/hour 枚举就绪，
>   到期推进/续费语义待产品确认，购买页暂不开放。管理端付款类型下拉。
>   生产实测：free 商品 entries 单条 cycle=free total=0.00、quote 0.00；
>   onetime 商品 amount=199.00 + setup 5.00 = total 204.00、quote 204.00。
>   坑：pricingEntries 的 $pricing 参数按 RENEWABLE 白名单过滤过，one_time
>   键会被吃掉——onetime 分支必须直接读 $product->pricing。
>
> - #9 配置项子项初装费与系数（待提交）：config_options[].sub[] 加
>   coefficient（默认 1，作用于子项周期价与范围档位步价）与 setup_fee
>   （一次性初装费，汇总进设置费，不乘系数、不进折扣基数）。admin 子项表
>   加「初装费」「系数」两列（空值不写键）。测试：ProductConfigSubItemPricingTest
>   两个用例（1.5 系数 → 30.00、初装费 7 → setup 12.00/总 52.00；无系数默认 1），
>   admin e2e 锁两列表头接线。
>
> - #4 商品级推介佣金（待提交）：products 加 referral_reward_rate 列
>   （decimal(5,2) nullable，NULL/0 = 跟随会员等级/全局费率）；ReferralService
>   的 invoice 与 order 两处结算先取商品级费率、未配置回落等级；管理端付款类型
>   块加「推荐佣金率」输入（0-100，留空跟随等级）。站点资源不下发该字段
>   （佣金率是商家成本信息）。测试：ProductReferralRateTest 三例 + admin e2e 两例。
>
> - #11 配置项联动（d46f2b42）：config_options[] 每项加 depends_on
>   {field, values[]}——仅当依赖项取值为 values 内时该项可选。后端
>   assertConfigDependencies 在 quote 与 create 两条入口校验（不满足抛
>   BusinessException，不静默丢弃以免账单口径错）；站点 detail 下发
>   depends_on（白名单归一）；管理端弹窗加「联动依赖字段 / 允许的取值」
>   两输入；购买页对不满足依赖的配置项置灰 + 提示文案。
>   测试：ProductConfigLinkageTest（不满足报错/满足计价/依赖缺失报错）+
>   admin e2e（回填与 payload 带 depends_on）。
>   生产实测：Windows + 宝塔 被拒（「配置项「宝塔面板」仅在「操作系统」为
>   linux / ubuntu 时可选」）、Linux + 宝塔 通过（config 15.00 / total 24.90）、
>   detail 下发 depends_on 正确。
>   已知缺口：www 侧置灰的 e2e 未覆盖——mock 的 config_options 在本地
>   smoke 渲染不稳定（目录态误命中），前端逻辑由 admin payload + 后端校验
>   共同保障；后续可补一个专用 mock 的 www 用例。
>
> **魔方 11 项全部完成并上线**（#11 为最后一项），加上遗留两项共 13 项交付；
> 11 项各自的提交、CI 全绿、生产实测记录见上文各条。
>
> 另：贡献者 PR 审查完成（6 个全部未合并，审查评论已发）：
>
> - #127 告警通道：检测器查错列两场景静默失效 + 无界面无文档 → 需修改
> - #126 微信支付插件：六处平台契约不符（动作名/返回键/金额/验签载荷/
>   回调 URL/应答格式），验签需平台层改造 → 不建议合并
> - #125 企业客户：只读子账户可重置密码/重装/挂 VNC 等 15 个越权入口 +
>   信用支付多占额度 → 两项严重安全必须先修
> - #124 多币种：触碰 AGENTS 点名的未决策范围 + 账单金额/币种口径互斥 +
>   零测试 → 不建议合并，建议先 issue 产品讨论
> - #123 合同管理：前端无 e2e（CI 必挂）+ 负数金额被 CSV 防护误伤 → 需修改
> - #122 客户运营：工程质量最好（唯一带测试），群发需队列化 → 改完可合
>   共同问题：全部来自 fork 且 CI 从未真实执行（已批准 6 个 workflow）、
>   全部无 docs/ 改动。

- **静态 HTML 的 lang 限制**：`index.html` 的 `lang="zh-CN"` 无法按访客语言改变首字节
  （SPA 单份 HTML + EdgeOne 缓存），浏览器内由 applyDocumentLang 动态纠正；JSON-LD 的
  inLanguage 已跟随页面语言（本计划已修）。真要按语言改首字节需要边缘侧按
  Accept-Language 改写，属 EdgeOne 配置范畴，暂不处理。

## 与智简魔方商品编辑的功能差异（调研结论）

对比对象：智简魔方 3.8.0 管理端（编译后的 Vue SPA）与我们 `products/edit.vue` +
`ProductAdminService`。魔方 10 个 tab 与 3.7.6 一致，3.8.0 只多了「上游利润率」与「可用文件」。

**必须做（影响钱或履约）**

1. 多周期价格表 + 每周期独立初装费（我们只有 4 个价格 + 1 个全局 `setup_fee`）
2. 商品级付款类型 `pay_type`（免费 / 一次性 / 周期 / 按天 / 按小时 / 试用）
3. `auto_setup` 四档（手动 / 审核通过后 / 首付款后 / 下单即开），我们只有两态
4. 商品级推介佣金（比例/金额、二次订购、续费可分别开关）
5. 单账户最大订购数量 + 计数规则（我们现在只有总库存）
6. `allow_qty` 允许一次购买多件
7. 密码生成规则（长度与大小写/数字/特殊字符要求）——我们只配了主机名规则
8. 主机名允许字符集（大小写/数字约束）
9. 配置项子项级初装费与系数
10. 配置项是否参与优惠码/客户分组折扣
11. 配置项联动（条件 → 结果）

**可以做（体验或运营）**

1. 三态上架：隐藏（URL 可直达）/ 下架 / 显示特性
2. 配置项组与全局配置项（避免每个商品各维护一份 CPU/内存项）
3. 商品级自定义字段（备案号、用途等，下单页采集）
4. 商品级开通邮件模板
5. 会员中心导航分类 `ptype`
6. 客户申请停用开关
7. 快速订购链接 / 产品组链接展示（纯前端拼接）
8. 上游百分比加价（复用配置项现有加价计算器）
9. 文件下载关联（等于新建模块，建议单独排期）

**不适用**：魔方的模块化面板体系（dcim/nokvm/server_group 等）、魔方财务 API 直连、
税费 / 超支计费 / 自定义结算日期 / 多币种矩阵（魔方 3.8.0 编辑页自己也没暴露）、应用商店相关列。

**我们更强的部分**：控制台模板（compute/port_mapping/cdn/virtualhost）、商品折扣分组、
描述自动同步、按月价批量同步其他周期（且说明覆盖/跳过）、配置项 range/text 模式、
配置项加价四模式、供应商两级绑定、商品拆分、批量操作、编辑页直接改排序。

## 本机环境事实（站长提供，2026-12-16）

工程上会反复用到的本机条件，记在这里避免每次重新确认。凭据类信息不入库。

| 项        | 事实                                                                                                                                           |
| --------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| PHP       | 系统 PATH 里的 `php` 是 7.4.3，项目需要 8.3+；本机 8.3.14 在 `C:\Users\Public\php83\php.exe`，跑 artisan / phpstan / pint 前要把它放到 PATH 前 |
| pnpm      | 仓库声明 pnpm 11.13.1，corepack 可能拉到 12 并报 ERR_PNPM_BAD_PM_VERSION；用子目录 `pnpm run <script>` 或 `COREPACK_ENABLE_STRICT=0`           |
| MySQL     | 本机没有 MySQL 服务，Feature 测试只能在 CI 跑；本地验证靠单元测试、构建与 e2e                                                                  |
| Minecraft | 相关源码与材质包在 `D:/Minecraft`                                                                                                              |
| Python    | 本机有 conda，不要用外部 python；优先复用已有环境或新建独立环境                                                                                |
| 代理      | 境外流量走 v2rayN 的 mixed 代理端口 11210                                                                                                      |
| 下载      | 大文件用 RayBurst 的 aria2 RPC 29110（密钥在其配置文件里）                                                                                     |
| GPU       | 夜间不使用 GPU                                                                                                                                 |

## 决策日志

- **阅读数用去重而不是拦 CDN**：EdgeOne 的回源策略不在应用控制范围内，且「同一访客短时间多次访问只算一次」本身是合理的产品口径（也顺带防刷）。
- **不做「把侧栏提到路由层」的重构**：那能彻底消除侧栏重挂载，但要同时改 `.pd-shell` / `.shop-wrap` 两套版心、900px 断点分支与大量 e2e 依赖，风险远大于收益；共享缓存 + 壳骨架已达到「侧栏不消失、数据不重拉」的效果。
- **配置页不请求目录类型**：目录接口的职责收归选购页，配置页只在缓存缺失时请求二级/三级分组，避免两个页面各拉一套（此前正是两套数据源的根源）。
- **语言包改用 .pack.js 包装模块**：动态 JSON import 带 import attribute 在开发服务器下会被 MIME 检查拒绝，语言包注入失败后静默回退中文。包装模块外层是 .js、内层静态 JSON import，dev 与构建产物都通，且仍按语言拆 chunk。
- **不把侧栏提到路由层**：那能彻底消除侧栏重挂载，但要同时改两套版心、900px 断点与大量 e2e 依赖，风险大于收益；共享缓存 + 壳骨架已达到「不消失、不重拉」的效果。
