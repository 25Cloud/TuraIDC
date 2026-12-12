---
status: completed
updated: 2026-12-12
owner: backend
---

# 客户组折扣：让非代理用户与未登录访客也能享受并看到折扣

## 背景

现有折扣体系只有**代理组**一层：`agent_groups` × `product_discount_groups` 矩阵（`agent_group_discounts`），
外加代理组 `default_discount_rate` 全局兜底。`AgentDiscountService::resolveForProduct()` 在
「用户没有代理组」或「未登录」时直接返回无折扣。

于是：普通客户（无代理组）与未登录访客**看不到任何折扣价**，`SiteProductCardResource`
对访客固定输出 `has_agent_discount=false`。用户的需求：加一个**客户组**配置，
让没有代理组的用户、甚至未登录访客也能享受并在商品页看到对应折扣。

## 方案

新增**客户组**折扣层，与代理组并列、复用同一套商品折扣组与解析链路：

- `customer_groups`（name/code/status/default_discount_rate/is_default/sort_order/remark）
- `customer_group_discounts`（customer_group_id × product_discount_group_id → discount_rate，唯一约束）
- `users.customer_group_id`（可空）

**默认客户组**：`is_default` 标记，至多一个。未登录访客、以及未指派客户组的用户
都按默认客户组解析折扣。没配默认组就保持现状（无折扣），不破坏既有站点。

**优先级（不叠加）**：用户有启用的代理组 → 只走代理折扣（现状不变）；
没有代理组 → 走客户组（自己被指派的组，否则默认组）。

### 为什么把客户解析放进 AgentDiscountService 而不是新开服务

四处动钱的调用点（CheckoutService 结算、ServiceRenewService 续费、
SiteProductQuoteService 询价、ResolvesSiteAgentDiscount 站点展示）全部经过
`AgentDiscountService::resolveForProduct()`。把「代理未命中 → 客户组回退」放进这个
唯一入口，四处调用点**零改动**即自动获得客户折扣——这是本需求风险最小、影响面最小的路径。
该服务的实际语义变为「用户层级折扣解析」，文档里写明。

## 范围

- [x] 迁移：三张增量表/列（可回滚）
- [x] 模型 CustomerGroup / CustomerGroupDiscount / User::customerGroup
- [x] AgentDiscountService：代理→客户回退，`discount_source` 增加 customer_matrix/customer_default，
      返回值增加 `discount_kind`（agent|customer）与 `customer_group_id/name` 供前端区分文案
- [x] SiteProductQuoteService::quote()：访客（无登录）询价也应用默认客户组折扣，
      保证询价数字与商品卡展示一致
- [x] 管理端 API：客户组 CRUD + 客户矩阵（沿用 agent_discount 权限，同一页面同一能力）
- [x] 管理端：StoreUserRequest/UpdateUserRequest 加 customer_group_id；agent-discounts 页加客户组 tab 与矩阵
- [x] 用户编辑页加客户组下拉（「跟随默认客户组」= 不指派）
- [x] WWW 端：折扣标签按 discount_kind 显示「客户折扣（组名）」而不是「代理折扣（组名）」
- [x] 控制台：续费弹层标签按 discount_kind 区分
- [x] 测试：CustomerGroupDiscountTest 10 条（解析优先级 / 访客默认组 / 矩阵与全局兜底 / 下限拒绝 / 默认组单选 / 访客询价）
- [x] lint / pint / phpstan / build（三端）

## 实现期间的非显然问题

1. **纯单元环境不能打库**：`AgentDiscountServiceTest` 是无 DB 的 PHPUnit 用例，
   客户回退在「未持久化的内存用户」上必须直接判无组返回，与代理层同口径——
   否则单元环境里一句 `CustomerGroup::query()` 就是 connection on null。
2. **本地库被 RefreshDatabase 清空过一次**：`AgentDiscountSchemaTest` 的 schema dump
   装载在本地失败（`${:LARAVEL_LOAD_*}` 环境缺省），失败时库已被 drop，靠 `artisan migrate`
   重新装载 dump + 补跑迁移恢复。该测试本地不可跑，CI 全量迁移覆盖。
3. **WWW 端领域层是 .js 不是 .ts**：`useWebsiteProductsPage` 等在
   `src/domains/products/*.js`，按 `*.ts` grep 会全部漏掉。

## 部署注意

- 迁移只新增（customer_groups / customer_group_discounts / users.customer_group_id），存量站点升级后**行为零变化**：
  没建默认客户组、没配矩阵时，解析结果与从前完全一致（回归测试 `without_default_customer_group_behaviour_is_unchanged` 锁死）。
- 启用路径：后台「折扣管理」→ 客户组 tab → 新增一个组并打开「默认组」开关 →
  在「客户折扣矩阵」里按商品折扣组填折扣率（或留空用组全局折扣率）。保存后访客与普通用户立即生效。
- 代理用户完全不受影响：代理折扣优先且不与客户折扣叠加（测试锁死）。

## 进度

- [x] 后端全链路（迁移/模型/解析回退/询价/结算/续费/管理端 API/用户指派）
- [x] 管理端前端（折扣页客户组 tab + 客户矩阵 + 用户编辑下拉）
- [x] WWW 端标签按层级区分
- [x] 控制台续费弹层标签按层级区分
- [x] 新增测试 10 条 + 折扣回归 22 条 + 结算回归 12 条全绿
- [x] lint（三端）/ pint / phpstan / build（三端）/ docs:check
- [ ] PR 合并、CI 全绿、生产部署后在后台配一个默认客户组验证访客折扣展示

## 硬约束

- **动钱安全**：客户折扣在结算（CheckoutService）与续费（ServiceRenewService）真实生效——
  只展示不生效就是虚假标价。cost_rate 成本地板沿用 assertAboveCost，客户折后同样不允许低于成本。
- **矩阵下限**：客户矩阵折扣率同样受商品折扣组 `min_discount_rate` 约束。
- **代理优先**：代理用户不受客户折扣影响，避免双重折扣。
- **未配置零影响**：不建默认客户组、不配矩阵时，行为与现在完全一致。

## 决策日志

| 日期       | 决策                                                   | 理由                                                                     |
| ---------- | ------------------------------------------------------ | ------------------------------------------------------------------------ |
| 2026-12-12 | 客户组解析放进 AgentDiscountService 而非新开服务       | 四处动钱调用点零改动即获得回退；新开服务要同时改四处且容易漏             |
| 2026-12-12 | 未指派用户与访客都落到默认客户组                       | 「给没有代理组的用户、访客提供折扣」的最小正确实现；没有默认组则行为不变 |
| 2026-12-12 | 代理折扣优先、不与客户折扣叠加                         | 客户折扣是普惠层，代理是特权层；叠加会造成不可控的深折                   |
| 2026-12-12 | WWW 字段沿用 agent_* 载荷，另加 discount_kind 区分文案 | 改字段名要动 www 三个页面十几个引用点，收益只是命名好看                  |
| 2026-12-12 | 管理端沿用 agent_discount 权限与同一页面               | 折扣管理是一个能力域，为它拆一套新权限纯属噪声                           |
