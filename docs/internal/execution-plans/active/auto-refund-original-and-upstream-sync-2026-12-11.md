---
status: completed
updated: 2026-12-11
owner: backend
---

# 自助退款插件：原路退款与上游状态回流

## 背景

评估 `plugins/addons/auto_refund`（依据插件源码、`PaymentService` 退款链路、插件 8 个测试文件）
确认两处缺口：

1. **不支持原路退款**。`AutoRefundService::settle()` 与 `settleImmediately()` 都把
   `refund_method => 'balance'` 写死，钱只回余额。而核心 `PaymentService::refundOrder()`
   支持 `'original'`（默认值），并按 `gatewaySupportsRefund()` 判定、不支持时抛
   「当前支付方式不支持原路退款」——**能力在核心齐备，插件没接**。
2. **上游状态不回流**。`bridge` / `api_ticket` 提交后没有任何回流通道：无 webhook 端点、
   `routes/console.php` 无调度、`app/` 无任何调用上游 `query`。台账会停在
   `pending_review` / `uncertain` 直到人工处理。

## 关于「上游状态」的硬约束（决定了 B 只能做到什么程度）

上游 `api.php` 的契约只有三个动作：`query`（返回上游可见机器列表 `data[].hostid`）、
`submit`、`cancel`。**没有按申请查状态的接口**；`zjfm` 工单协议连工单号都不回
（`upstream_ticket_id` 留空）。

因此无法做「同步上游审核结果」。唯一可用的信号是**推断**：上游退款成立后会销毁实例，
该 hostid 从 `query` 列表消失。

推断不得用于动钱——所以 B 的做法是：定期查一次可见列表，把「本地上游产品已不在列表里」
标记到台账并告警，交由人工确认后走既有结算。**绝不据此自动改变状态或退款。**

## 范围

### A. 原路退款

- [x] 核心新增公开方法 `PaymentService::supportsOriginalRefundForOrder(Order)`：
      包装既有的 `gatewaySupportsRefund(detectPrimaryPaymentGateway(order))`，
      避免插件复制主网关探测逻辑（那段逻辑要处理余额支付、重复支付转余额等情形）。
- [x] 插件配置新增 `settle_refund_method`：`auto`（默认，原路优先、网关不支持则回余额）
      / `original`（强制原路）/ `balance`（强制余额）。
- [x] 两条结算路径都改为按配置解析出的方式，并把结果记进 `response_meta.settle.refund_method`。
- [x] `original` 强制但网关不支持时，**在结算前抛出明确错误**，不留半成品。

### B. 上游状态回流

- [x] 核心接口 `App\Contracts\Addons\AutoRefundUpstreamSync`（核心只依赖接口，
      不依赖插件类——插件类不在 composer autoload 里，且 `PluginBoundaryTest` 明确禁止）。
- [x] 核心 `AutoRefundPluginResolver`（按 manifest 解析、`ensureLoaded`、断言接口），
      **受 `OptionalFeature::AUTO_REFUND` 门控**：插件停用/卸载后定时任务必须静默跳过。
- [x] 核心命令 `auto-refund:sync-upstream`，支持 `--older-than=`、`--limit=`、`--apply`（写入需显式）、
      `--dry-run`（与不加 `--apply` 等价，只是把只读写成显式）。
- [x] 插件实现：一次 `query()` 拿全量 hostid，逐条比对处于待处理态且已提交的 `bridge` 申请，
      写入 `response_meta.upstream_presence` / `upstream_absent_at`；**不改状态、不动钱**。
- [x] 后台申请详情展示「上游可见性」，让管理员能看到这条信号。

## 进度

- [x] 全部实现与测试
- [x] 插件套件 87 条全绿（新增 12 条：退款方式选择 6 + 上游可见性复查 6）
- [ ] 生产部署后在自助退款插件页确认新配置项出现

## 测试覆盖（新增）

`AutoRefundSettleRefundMethodTest`（6 条）：auto 回退余额、显式 balance、强制 original 在动账前拒绝、
Settings 默认与非法值归一到 auto、夹具确为网关支付的守护断言。

`AutoRefundUpstreamSyncTest`（6 条）：hostid 消失→标记 absent、dry-run 不写、
query 失败不写并计 skipped、提交过新的申请不复查、插件停用→resolver 返回 null、已启用→返回实例。

## 部署注意

- 本仓三个支付网关（`ali_pay` / `demo_pay` / `epay`）都声明了 `refund` 能力，
  生产当前只启用 `epay`（V1 MD5 / V2 RSA 幂等退款均已实现）。
  因此**默认 `auto` 上线后，自助退款的结算会真实走原路退款**，而不是退回余额。
  要维持旧行为，把「结算退款方式」改成「固定退回余额」。
- 建议先观察一笔小额结算确认渠道退款回执正常，再批量启用。
- `auto-refund:sync-upstream` 默认只读；写标记需要 `--apply`。可挂到低频调度（如每日一次），
  不要高频跑——每次都会打上游 query。

## 不做

- 不做「上游审核结果自动回流」：契约里没有该能力，编造接口没有意义。
- 不据推断自动结算或自动驳回：钱的判定必须有人或有权威回执。
- 不改 `api_ticket` 的工单协议，也不给上游加回调端点（那是改上游）。

## 决策日志

| 日期       | 决策                                            | 理由                                                                                                        |
| ---------- | ----------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| 2026-12-11 | 原路退款默认 `auto`（原路优先，不支持则回余额） | 直接改成强制原路会让没有退款能力的网关在结算时抛错、把已有站点搞挂；`auto` 既满足「原路退款」，行为又不劣化 |
| 2026-12-11 | 主网关判定放核心，插件只问「能不能原路」        | `detectPrimaryPaymentGateway` 处理了余额支付、重复支付转余额等边界，复制到插件必然走偏                      |
| 2026-12-11 | 上游状态用「hostid 消失」推断且只标记不动作     | 上游没有状态接口；推断用于提醒可以，用于动钱会出事故                                                        |
| 2026-12-11 | 同步能力经核心接口 + 命令驱动                   | 插件不得注册系统级调度；核心又不能直接引用插件类，只能走接口                                                |
| 2026-12-11 | resolver 受 `OptionalFeature` 门控              | 插件目录总在仓库里，仅靠 manifest 扫描分不出「未启用」；管理员停用/卸载后，命令必须静默跳过而不是每轮打上游 |

## 实现期间的两个非显然问题

1. **`payments` 表没有 `gateway` 列，只有 `gateway_key`**——`gateway` 是模型的映射属性。
   用 `value('gateway')` 查询直接 1054。做网关相关断言必须用 `gateway_key` 或模型访问器。
2. **插件 PHPStan 的 207 条告警与 CI 无关**：`phpstan.neon.dist` 只分析 `app/`，
   `plugins/` 不在范围。插件模型不在 autoload 上下文，逐属性 `property.notFound` 是必然产物。
   但其中有我新代码引入的一条真实问题（`AutoRefundApiResult::$data` 非 null 却 `?? []`），已修。
