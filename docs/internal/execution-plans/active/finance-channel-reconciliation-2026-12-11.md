---
status: completed
updated: 2026-12-11
owner: backend
---

# 支付渠道对账与手续费净收入

## 背景

财务域评估（2026-12-11，依据生产实库 schema + `app/Services/Finance/` + 测试清单）确认：
**交易一致性是成熟的**——`PaymentService::handleGatewayNotify()` 已有验签、网关归属、
商户号匹配、金额比对、成功态幂等、分布式锁 + `lockForUpdate` + 锁内二次校验；
收入确认口径正确（`salesIncomeInvoices()` 排除充值/扣款/推荐返利）；
账实校验也已存在（`ReconcileAccountBalanceCommand` 比对 `user_accounts` 与流水最新
`balance_after`，`AuditLedgerConsistencyCommand` 审计来源完整性）。

真正缺的是**外部对账**与**手续费核算**：

- `app/` 内「对账」零实现。只有内部一致性检查（`InvoiceOrderReconciliationService`
  账单↔订单、`PaymentBoundaryAuditService` 网关分布），**没有与支付渠道结算单核对**。
  后果：渠道掉单（用户付款但回调未达）、我方多记/少记、渠道手续费后到账金额不一致，
  全部无法发现。
- `payments` 表无手续费字段，`手续费/成本/毛利` 在 `app/` 零命中 —— 算不出净收入，
  也无法解释「应收 ≠ 渠道结算」的差额。

## 范围

### 一、支付渠道对账

- [ ] 新增 `payment_reconciliations`（批次）与 `payment_reconciliation_items`（差异行），只新增表。
- [ ] `ChannelReconciliationService`：导入渠道账单 → 与 `payments` 三向比对 →
      落批次与差异行。差异分三类：`amount_mismatch`（金额不符）、
      `channel_only`（渠道有我方无，掉单/漏记）、`local_only`（我方有渠道无，虚记/退款未同步）。
- [ ] `finance:reconcile-payment-channel` 命令，支持 `--dry-run`，输出匹配率与差异摘要。
- [ ] 后台 API + 页面：批次列表、批次详情（按差异类型筛选）、差异行标记已处理。

### 二、手续费与净收入

- [ ] `payments` 新增 `fee_amount`、`settled_amount`（只新增列）。
- [ ] 回调入库时尽力解析渠道手续费（`fee` / `poundage` / `settle_amount` 等键），
      解析不到就留空，不猜。
- [ ] `AdminFinanceQueryService` 报表补手续费合计与净收入（毛收入 − 手续费）。

### 三、流水防篡改

- [ ] `AccountTransaction` 增加 `updating` / `deleting` 拦截：资金流水是账本，
      不允许改金额或删除；纠正只能冲正记账。

## 不做

- 不做复式记账/会计科目迁移：需要科目体系与期初余额确认，属产品决策，不在本次范围。
- 不做增值税发票、多币种汇率、信用额度与坏账：同上，量大且涉及合规口径。
- 不做会计期间与关账。
- 不新增权限码：读写复用 `invoice.list` / `invoice.manage`，避免角色权限回填。

## 关键设计

**对账数据从哪来**：渠道结算单形态各异（易支付/支付宝/微信各有导出格式）。
因此导入做成**格式无关**：接受归一化后的行数组（`out_trade_no`、`trade_no`、`amount`、
`paid_at`），由命令的 `--format` 选择内置解析器（`generic-csv` / `epay-csv` / `alipay-csv`），
表单差异集中在解析层，比对逻辑只有一套。

**为什么不直接调渠道接口**：多数渠道没有「按日期拉流水」的开放接口，
结算单是人工从商户后台导出的 CSV。所以「导入文件」是主路径，接口拉取后续可加，
比对层不用改。

**比对口径**：

- 只比 `payments.status = SUCCESS` 且 `paid_at` 落在对账区间内的记录。
- 金额按 0.01 容差比较（与现有回调金额校验一致）。
- 同一 `payment_no` 在账单里重复出现视为脏数据，进差异行并标注，不静默取一条。

**手续费口径**：只记录渠道实际扣的费，不推算费率。解析不到就留空，
报表里「净收入」对这些记录等同毛收入，并在页面注明覆盖率。

## 进度

- [x] 迁移与模型（`payment_reconciliations` / `payment_reconciliation_items` / `payments.fee_amount,settled_amount`）
- [x] 对账服务与解析器（`ChannelReconciliationService` / `Support/PaymentStatementParser`）
- [x] 对账命令（`finance:reconcile-payment-channel`，含 `--dry-run`、`--force`、`--json`）
- [x] 后台 API 与路由（options / index / show / import / resolve / fee-summary）
- [x] 后台页面（财务 → 渠道对账：批次列表、导入对话框、差异抽屉、手续费与净收入）
- [x] 手续费解析与报表净收入（回调解析 + `feeSummary`）
- [x] 流水防篡改（`AccountTransaction` 禁止 update/delete）
- [x] 测试：服务 11 条 + API 8 条，共 19 条
- [x] 生产部署与真实数据核验

## 生产验证（2026-12-11 部署后实测）

- 三个迁移在生产执行成功；`payment_reconciliations` / `payment_reconciliation_items` 建表完成，
  `payments.fee_amount` / `settled_amount` 已加列。
- 命令 `finance:reconcile-payment-channel` 与 6 个后台路由均已注册。
- **用生产真实支付记录跑了一次 `--dry-run`**（不写库）：3 行账单 vs 4 笔同期支付 →
  2 条匹配、1 条渠道单边、2 条我方单边，金额合计与差额计算正确；
  执行后对账两表行数仍为 0，确认 dry-run 不落库。
- 后台前端产物 hash 与线上一致（`index-BzMw6jiV.js`）。

## 决策日志

| 日期       | 决策                                        | 理由                                                                                                                                             |
| ---------- | ------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| 2026-12-11 | 对账以「导入渠道账单」为主路径              | 多数支付渠道没有按日期拉流水的开放接口，结算单是人工导出的 CSV；比对层与数据来源解耦                                                             |
| 2026-12-11 | 不复用 `InvoiceOrderReconciliationService`  | 那个是账单↔订单的内部一致性检查，与「我方 vs 渠道」是两个维度，混在一起会让差异语义失真                                                          |
| 2026-12-11 | 手续费解析不到就留空，不按费率推算          | 推算值会污染净利润口径；宁可在页面标注覆盖率                                                                                                     |
| 2026-12-11 | 不新增权限码                                | 权限常量无统一清单，新增需回填各角色；读写复用 invoice.list / invoice.manage，手续费汇总用 finance.report                                        |
| 2026-12-11 | 差异类型加 `duplicate`（第四类）            | 账单内同号重复既不是金额不符也不是单边，硬塞进任一类会让财务按错误方向排查                                                                       |
| 2026-12-11 | 列表接口走 `ApiResponseBuilder::pagination` | 直接 `success()` 一个 paginator 会输出 Laravel 原生形状（`data/current_page`），与所有财务列表接口不一致，前端取 `list` 会静默空表               |
| 2026-12-11 | 流水守卫只拦 Eloquent 层                    | query builder 的批量 update/delete 绕得过去；真正的保证仍是 `ReconcileAccountBalanceCommand` 的账实校验 + 备份，这里是第一道也是最常被误触的一道 |

## 实现期间发现的两个非显然问题

1. **分页响应形状不一致会导致静默空表**。`FinanceLedgerQueryService::paginateForAdmin` 走
   `ApiResponseBuilder::pagination` 产出 `{list,total,page,page_size}`，而新接口最初直接
   `success($paginator)` 输出 Laravel 原生形状（`data/current_page`）。前端按 `list` 取值
   得不到数据且不报错。已改为统一走 `$this->paginate()`，并补断言形状的 API 测试。
2. **测试建用户会连带生成 `user_accounts`，且该表对 `users` 是 ON DELETE RESTRICT**。
   不清掉子表就删不掉用户，表现为 tearDown 抛 1451。`payments.user_id` 同样是 RESTRICT，
   造数据必须用真实用户 id。
