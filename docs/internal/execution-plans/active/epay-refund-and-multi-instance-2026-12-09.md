---
status: active
updated: 2026-12-09
owner: backend + frontend-admin-v3
---

# 易支付 / GorixPay 原路退款与支付渠道多实例

## 背景

GorixPay（`gorix.25y.cn`，源码在 `E:/GorixPay`）与易支付是同一套 epay 协议的两个部署：
V1 走 `submit.php` / `mapi.php` / `api.php`（MD5 签名），V2 走 `/api/{class}/{method}`（RSA-SHA256 双向签名）。

对照现有实现后确认三个事实：

1. `EpayClient` 已实现 V1 下单/查询/退款与 V2 签名规则，但**退款接口只做了 V1**，
   且 V1 退款成功码判断写错（文档 §3.3 成功为 `code=0`，代码判断 `code !== '1'` 即抛异常），
   **成功会被当成失败**。
2. V2 有独立的 `pay/refund` 与 `pay/refundquery`（带 `out_refund_no` 幂等），
   与 V1 的 `api.php?act=refund`（无幂等、只能申请不能查）不是同一个接口。
3. **真正的阻塞点在更上层**：`PaymentService::refundOrder()` 的分发是硬编码的，
   只有 `PaymentGatewayCode::ALIPAY` 走原路退款，其余一律
   `default => throw new BusinessException('当前支付方式不支持原路退款')`。
   易支付订单在后台点原路退款**必然失败**，与 GorixPay 无关，是存量缺口。

非目标：不改 epay 协议语义；不动 `payments.gateway_key` 存量值。

## 范围与验收

### 第一批：V1/V2 退款与网关泛化

- [x] 修 `EpayClient::refund()` 的 V1 成功码判断（`code=0` 为成功）。
- [x] V1 退款后用 `order` 查询交叉验证 `refundmoney`，查询不可用时保守返回「已受理」。
- [x] 新增 V2 `pay/refund`（含 `out_refund_no` 幂等、`timestamp`、RSA 签名、响应验签）。
- [x] 新增 V2 `pay/refundquery`，供退款状态回查。
- [x] 按 `sign_type` 自动选择：MD5 → V1 `api.php?act=refund`；RSA → V2 `pay/refund`。
- [x] `PaymentService::refundOrder()` 的分发改为按网关能力判断（新增 `supportsRefund()`），
      不再硬编码只有支付宝能原路退款。
- [x] `refundOrderByAlipay()` 泛化为 `refundOrderByGateway()`：
      渠道名、文案、支付单筛选都按传入网关走，不再写死 `'alipay'`。
- [x] 插件改名「易支付 / GorixPay」，`api_endpoint` 说明覆盖两家。

### 第二批：支付渠道多实例

表结构 `integration_plugin_bindings` 早已预留 `binding_type=payment` 与
`binding_key`（唯一键内）+ `config_json` + `secret_json`，但**从未接线**：
当前 `PluginRuntimeRegistry` 只按插件记录取配置（1 插件 = 1 套配置）。

- [x] `PaymentChannelService` 按 binding 解析配置，插件记录配置作为默认值与兜底。
- [x] `PluginRuntimeRegistry::execute()` 支持 `channel_key`，据此选择配置与密钥。
- [x] 新增 `PaymentChannelService` 管理「1 个 gateway_key → 多个实例」，按 priority 选默认。
- [x] 管理端支付渠道抽屉支持多实例增删改（同一插件下多个 `binding_key`）。
- [x] 存量数据：`channels/backfills` 接口把插件记录现有配置回填为一条默认 binding。

## 实施步骤

1. 写 V2 签名的响应验签工具（复用现有 `verifyRsaSignature`，需支持裸 JSON 响应体）。
2. `EpayClient` 增加 `refundV2()` / `refundQuery()`，`refund()` 按 `sign_type` 分派。
3. `PaymentService` 拆分：`refundOrder()` 分发 → `refundOrderByGateway($gateway)`。
4. 支付域 binding 解析：新增 `PaymentChannelResolver`，统一「取某个 gateway_key 下可用实例」。
5. 管理端：支付渠道多实例 CRUD（列表 / 新增 / 编辑 / 启停 / 设默认）。
6. 测试：V1/V2 退款签名与成功码、幂等、原路退款分发、多实例选择。

## 风险与回滚

- 风险：原路退款是写钱的操作。泛化分发时**必须保留**现有的账单级锁、
  剩余可退额校验、混付（余额+网关）拒绝、已转余额拒绝等既有防线，只换网关名。
- 风险：V2 响应验签若失败，不能当成退款失败重试——钱可能已经退了。
  处理：验签失败只记日志并按「未知结果」处理，交给 `refundquery` 对账。
- 风险：多实例改造触及支付主链路。回滚：binding 未启用时行为与现状完全一致
  （回退到插件记录配置），因此只需还原代码即可。
- 回滚条件：原路退款出现「网关已退但本地未落账」或反之时立即回滚。

## 进度

- [x] V1 退款成功码修复
- [x] V2 pay/refund + refundquery
- [x] 网关泛化分发
- [x] 多实例配置解析
- [x] 多实例管理界面
- [x] 测试与构建

## 决策日志

| 日期       | 决策                                        | 原因                                                                                                         |
| ---------- | ------------------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| 2026-12-09 | 插件改名而非新增 gorix_pay 插件             | 同一协议两个部署，新增插件会得到两份 95% 相同的代码，协议改动要改两处                                        |
| 2026-12-09 | V1/V2 按 `sign_type` 自动选择               | MD5 只可能是 V1、RSA 只可能是 V2，协议上不存在交叉，不需要额外配置项                                         |
| 2026-12-09 | 多实例复用 `integration_plugin_bindings` 表 | 该表已预留 `binding_type=payment`、`binding_key`、配置与密钥列，不必新建表                                   |
| 2026-12-09 | 先泛化 `refundOrder()` 再做退款实现         | 不修这个分发点，易支付订单永远走不到网关退款，退款代码写了也用不上                                           |
| 2026-12-09 | V1 退款成功码按 `code=0` 判定               | GorixPay `internal/compat/epay/payment/api.go` 的 refund() 明确 writeAPIReply code:0，旧代码与旧测试都写错了 |
