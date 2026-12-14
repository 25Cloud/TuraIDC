---
status: active
updated: 2026-12-14
owner: backend + frontend-admin-v3 + frontend-user-v4-console
---

# 支付方式展示改造（第一期：用户端不再泄漏渠道名）

## 背景

改造前用户端的支付方式文案是拼出来的：插件 `paymentOptions()` 里写 `'name' => '易支付 - '.$label`，
`PaymentGatewayManager::normalizeGatewayOption()` 再拿插件清单名兜底。结果是用户在收银台看到
「易支付 - 微信」「GorixPay - 支付宝」——支付服务商的名字直接摊给了最终用户，既不符合品牌口径，
也让「换一家上游」变成用户可见的变化。

同一条链路上还有三处会漏：

1. `ClientPaymentQueryService::gatewayLabel()` 与 `InvoiceService::resolvePaymentGatewayLabel()`
   把 `epay` / `gorixpay` 映射成插件名，账单与流水里照样出现服务商名；
2. 用户端图标靠 `payment_type` 猜，管理员改不了；
3. 展示名写死在代码里，想改只能改插件。

参照 `E:/new-api` 的 `PayMethods = [{name, icon, type}]`：展示目录独立成表，用户端只下发
`name / icon / type`，图标支持令牌名或 `http(s)` 地址。

关联计划：[易支付 / GorixPay 原路退款与支付渠道多实例](epay-refund-and-multi-instance-2026-12-09.md)
（渠道多实例解决「钱从哪家进来」，本计划解决「用户看到什么」，两者互不改写）。

## 范围与验收

### 第一期（本计划已交付）

- [x] 新增 `payment_methods` 表（`method_key` / `display_name` / `icon` / `description` / `enabled` / `sort_order`），
      迁移播种默认 `alipay → 支付宝`、`wxpay → 微信支付`，表为空时才播种。
- [x] `PaymentMethodCatalogService`：`forClient()` / `listForAdmin()` / `save()` / `delete()` / `ensureDefaults()`。
- [x] 管理端 `/v2/admin/payment-methods` 增删改查 + `POST /payment-methods/defaults`（只补缺失，不覆盖已改展示名）。
- [x] 管理端抽屉：表格（图标预览 / 展示名 / slug / 启用 / 排序 / 操作）+ 编辑弹窗 + 初始化默认两种方式。
- [x] 插件 `paymentOptions()` 不再拼渠道名：`name` 留空，新增 `upstream_label` 供管理端与日志使用。
- [x] `PaymentGatewayManager` 出口过目录：未登记或已禁用的方式不展示，`name` 取展示名、`label` 取说明。
- [x] 账单 / 流水的支付方式列改查目录，查不到回退「在线支付」（支付宝 / 微信有内置名兜底）。
- [x] 用户端支持令牌图标与 `http(s)` 图片地址，渲染只走 `<img>`，不拼 HTML。
- [x] 两个支付插件版本对齐到 `1.4.0`。
- [x] 回归：`PaymentMethodCatalogTest`（CRUD 权限、默认种子幂等、图标协议校验、禁用后消失、
      历史 payments 查询不受影响）；用户端 e2e 断言页面不出现「易支付」「GorixPay」；管理端 e2e 覆盖抽屉/编辑/禁用/删除。

### 第二期（不在本期，明确不做）

- [ ] 自定义 slug 真正生效：需要放开 `EpayClient::normalizePaymentType()` 白名单、两处 `Rule::in`
      与上游下单参数映射；本期自定义 slug 能建但不落单。
- [ ] 「渠道实例 × 支付方式」关联：把某个方式固定路由到某家上游（见决策日志）。
- [ ] 展示名 / 图标的多语言与按终端差异化。

## 实施步骤

1. 迁移建表并播种默认两条（`if (Schema::hasTable()) return;` 守卫，MySQL 5.7 兼容）。
2. 模型 `PaymentMethod` + 目录服务（含表不存在的退化分支：不改名、只保证 `name` 非空）。
3. 管理端控制器薄层 + 三个 Request（`method_key` 正则、图标白名单与 http(s) 校验）。
4. 路由挂到 `integration_plugin.view`（GET）与 `integration_plugin.manage`（写操作）。
5. 网关出口接目录；两个插件的 `paymentOptions()` 去渠道名；账单/流水标签改查目录。
6. 管理端抽屉与语言包；用户端类型、归一化透传 `icon`、两处图标渲染与第二行文案。
7. 测试与文档；四种语言文档同步（中文为源，繁体由 `trad` 生成，英文手工翻译后 `stamp`）。

## 风险与回滚

- **展示目录为空**：`forClient()` 过滤未登记项，表被清空会让用户端支付方式一起消失。
  迁移与 `ensureDefaults()` 都只补不删；管理端删除有二次确认，且删除只影响展示。
- **图标注入**：只放行四个令牌与 `http(s)`，`javascript:` / `data:` 在 Request 层拒绝，渲染层只用 `<img src>`。
- **历史账单**：`displayNameFor()` 在目录里查不到时对 `alipay` / `wxpay` 用内置名，
  其余回退「在线支付」，不改写任何 `payments` 行。
- **回滚**：`down()` 只 `dropIfExists('payment_methods')`；回滚后网关出口走退化分支，
  文案回到插件 `label`（已是「支付宝」「微信支付」这类干净值），不会退回渠道名。

## 进度

- [x] 后端目录表、服务、接口与路由。
- [x] 插件与网关出口去渠道名。
- [x] 账单 / 流水展示名收口。
- [x] 管理端抽屉与用户端图标 / 文案。
- [x] 测试、e2e 与四语文档。
- [ ] 第二期（自定义 slug 生效、渠道 × 方式关联）未排期。

## 决策日志

| 日期       | 决策                                                            | 原因                                                                                                                                                                                                                                                              |
| ---------- | --------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 2026-12-14 | 不建「渠道 × 支付方式」关联表，只建一张扁平的 `payment_methods` | 第一期要解决的是「用户端文案泄漏」，与「钱从哪家上游进来」正交。现有 `integration_plugin_bindings` 已经承担了渠道实例（同一插件多套上游），再叠一层关联表会把两个正交维度耦合成笛卡尔积，回滚成本变高；等第二期真要做「支付宝固定走某家上游」时再按路由需求建表。 |
| 2026-12-14 | `method_key` 直接等于上游 `payment_type`                        | 用户端选项要能回指到具体上游支付类型才能下单，两套编码需要一张映射表兜底，而第一期没有第二个来源。直接相等让「展示目录的一行 = 上游的一种支付类型」，`option_key` / `payment_type` 字段形状完全不变，旧前端不崩。                                                 |
| 2026-12-14 | 第一期不放开自定义 slug 生效                                    | 生效要改插件白名单（`normalizePaymentType`）、两处 `Rule::in` 与上游下单参数映射，属于支付链路改动；本期红线是「回调 / 退款 / 验签一行不动」。先让管理员能建、能排序（为第二期铺路），但不让一个未验证的 slug 走进真实下单。                                      |
| 2026-12-14 | 展示名兜底用「在线支付」，支付宝 / 微信另留内置名               | 账单与流水里的 `gateway_key` 是网关编码（`epay` / `gorixpay`），目录按支付方式登记，二者不重合。把编码原样打给用户正是要修的问题；而 `alipay` / `wxpay` 有确定的中文名，退化时不该丢。                                                                            |
