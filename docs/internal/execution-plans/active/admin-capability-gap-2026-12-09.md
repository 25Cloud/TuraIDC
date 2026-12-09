---
status: completed
updated: 2026-12-09
owner: frontend-admin-v3 + backend
---

# 管理端对照魔方财务的能力补齐

## 背景

以魔方财务 3.8.0 的后台菜单（`public/install/thinkcmf.sql` 里 `shd_auth_rule`，489 条权限、107 条菜单项）
逐项对照本系统管理端（86 条路由 + `routes/v2-admin.php` 298 条路由）后，确认缺的不是"页面数量"，
而是四类运营能力。其中一批属于**后端接口早已存在、只是前端没有入口**，投入产出比最高，本计划先做这批。

非目标：不照搬魔方那套商业模式的配套功能（应用商店、客户关怀、合同管理、多币种）；
不新增数据库表；不改已有接口契约。

## 范围与验收

### 第一批（本次）

- [ ] 财务台账页：`/admin/finance/ledger`，列表 + 汇总 + 详情抽屉。
      后端 `/v2/admin/finance/ledger`、`/summary`、`/{id}` 三个接口已存在（`FinanceLedgerController`），
      此前只有客户端控制台的"我的余额流水"在用，管理端零入口。
- [x] 产品收入报表页：`/admin/finance/product-income`，原先是 `hidden` 的重定向壳指向 `/admin/services`，
      后端 `/v2/admin/finance/product-income-summary` 已存在但无页面消费。
- [x] 侧栏挂载：财务 → 账单与充值 → 资金流水；财务 → 经营报表（产品收入 / 年度收入 / 收入排名三张页内 tab）。
- [ ] 权限沿用既有码：台账用 `invoice.list` / `invoice.detail`（与后端路由中间件一致），
      报表用 `finance.report`。不新增权限码，避免动存量角色授权。
- [x] 四语言键齐备（zh_CN / zh_TW / zh_HK / en_US）。
- [x] `pnpm run build` 通过；e2e 覆盖台账列表/汇总/详情与三张报表切换（桌面 + 移动 10 passed）。

### 第二批（本次一并完成）

- [x] 年度收入统计：`GET /v2/admin/finance/annual-revenue-summary?year=`，逐月补齐 12 行。
- [x] 收入排名：`GET /v2/admin/finance/revenue-ranking?month=|start_date=&end_date=&limit=`，按客户聚合、邮箱默认打码。
- [x] 三张报表收进 `/admin/finance/product-income` 的页内 tab（侧栏只留「经营报表」一个入口）。

### 第三批（本次一并完成）

- [x] 代客下单：`POST /v2/admin/orders/quote`（报价）与 `POST /v2/admin/orders`（建单）。
      复用前台的「报价 → 报价令牌 → 带令牌建单」链路，因此会员/代理折扣、优惠券、
      库存校验、幂等与下单通知全部沿用，不存在第二套算法。
- [x] 页面 `/admin/orders/create` 三步：选客户 → 选商品并配置 → 确认下单；
      支持「只生成账单」与「直接入账（线下已收款）」两种结算方式。
- [x] 权限独立为 `order.manage`，只有列表/详情权限的角色看不到入口也调不动接口。

### 后续批次（不在本次）

- 黑名单、二次验证、信用额度：需要新表与新中间件，单独出计划。
- 工单部门/类型/状态字典、优惠码（Voucher）、取消请求审批队列。

## 实施步骤

1. `src/api/admin/ledger.ts`：包装三个台账接口，导出 `ledgerApi`。
2. `src/api/admin/finance.ts`：补 `productIncomeSummary`。
3. `src/pages/finance/ledger/index.vue` + `index.less`：页内 tab（全部/账单/余额/充值/调账）、
   关键字与方向筛选、汇总条、表格 + 移动端卡片、详情抽屉（来源链 / 状态时间线 / 审计日志）。
4. 重写 `src/pages/finance/product-income/index.vue` + `index.less`：日期区间、三段汇总、按商品明细表。
5. `src/router/modules/admin/finance.ts`：`finance/product-income` 改为真实页面；新增 `finance/ledger`。
6. `src/store/modules/permission.ts`：财务分组补两个入口。
7. 四个语言包补 `finance.ledger.*` 与 `finance.productIncome.*`。
8. 新增 `tests/e2e/admin-finance-ledger.spec.ts`。

## 风险与回滚

- 风险：台账详情接口返回 `audit` 嵌套结构，字段缺失时前端必须降级为空列表而不是崩溃。
  所有区块用 `Array.isArray()` 兜底。
- 风险：台账列表按 `invoice.list` 授权，普通管理员默认有该权限，不会出现"菜单可见但接口 403"。
- 回滚：纯前端新增页面，回滚只需还原 dist 与路由文件；无数据迁移。

## 落地结果

三批均已合并并部署到生产（admin.25y.cn / api.25y.cn）：

- #98 资金流水台账 + 产品收入报表
- #99 年度收入 + 收入排名
- #100 代客下单

生产验证：5 个新接口均返回 200 与真实数据；代客报价正确应用代理折扣（原价 4.00 → 2.60，65%）。

## 剩余（另立计划）

- 黑名单管理（邮箱/手机/IP）——需要新表与拦截中间件
- 二次验证（2FA）——需要 TOTP 依赖与登录流程改造
- 客户信用额度——后端已有 credit_limit 字段，缺管理页
- 优惠码 Voucher、取消请求审批队列、工单部门/类型字典

## 进度

- [x] 台账页
- [x] 产品收入页
- [x] 年度收入页（新后端接口 `/finance/annual-revenue-summary`）
- [x] 收入排名页（新后端接口 `/finance/revenue-ranking`）
- [x] 菜单与路由
- [x] 四语言
- [x] 构建与 e2e

## 决策日志

| 日期       | 决策                                               | 原因                                                                 |
| ---------- | -------------------------------------------------- | -------------------------------------------------------------------- |
| 2026-12-09 | 先做"后端已就绪、前端缺入口"的两项，不先做代客下单 | 台账与报表只缺展示层，无需新表新接口；代客下单要动价格计算，风险更高 |
| 2026-12-09 | 台账沿用 `invoice.list` 权限，不新增权限码         | 后端路由已挂该中间件；新增码会让存量角色全部失效，需要迁移回填       |
