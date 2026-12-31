---
status: completed
updated: 2026-12-31
owner: backend-platform
---

# fork 非前端功能差距深度回流

## 背景

前两轮只回流了低风险通用修复，并过度保守地把 `/v10`、`/local` 代理协议和资金安全功能归为“私有/不建议”。本轮对 fork `0f3c86700` 做八路专项审查后确认：这些是真实、可拆解的功能实现，应保留 main 的安全/审计/幂等基线后分阶段重写式回流。

## 审查结论

- `/v10` 是 17 条路由的入站供应商协议，含 84 个契约测试；但 fork 只做到新购/余额支付，尚未实现续费、主机控制、状态同步，真实 V10 整站验收也不完整。
- `/local` 是 39 条路由、约 4,452 行和 145 个专项测试的完整 `mf_cloud` 本地代理供应端协议；不是单独进程。依赖共享商品选配内核、预约预留、支付事务、MofangCloud 控制能力，必须分阶段重写。
- 自动续费存在 MySQL 5.7 pending 查询失效、部分已付重复扣款、扣款前缺授权/到期复核、已履约旧账单误退款、上游不可用假本地履约等真实资金问题。
- 退款守卫需覆盖账单/服务/订单所有入口、全关联实例、软删/缺失、在途资源；fork 自身也漏了服务入口，不能直接照搬。
- OpenAPI 剩余功能规模大：商品报价域可先独立做；批量任务/Webhook/文档/SDK/调试/权限域是后续垂直项目。
- 其他真实缺失：快快 `kuaikuai_ecs` 插件、本地续费锁价语义、BTR 短信、管理端手工状态/回收/批量关单、免费加时后端、迁移工具增强。AI 助手为 main 主动退役，不回流。

## 实施批次

- [x] 批次 A：`/v10` 只读接入——认证、余额、原生目录、选配/报价/试加购；保留旧协议和 main 安全加固，购买默认关闭。
- [x] 批次 B：自动续费 P0/P1——MySQL5.7 pending 补偿与幂等清理、按剩余应付额扣款、服务行锁内复核授权/到期/状态；保留旧 `payOrderByBalance` 与现有续费守卫。
- [x] 批次 C：魔方云通用控制/安全——写请求不重放/不跟重定向、默认 NAT 规则保护、不支持的模块动作不假成功、适配器控制/监控/救援/重装端口/空闲预检与凭据回写。
- [x] 批次 D：独立小模块——BTR 短信插件、管理端批量关单；之后评估手工状态、管理员回收、迁移工具。
- [x] 批次 E1：V10 Phase3 自动新购、余额支付、预约预留、取消释放、过期捕获、补偿队列、financeV10 回推——默认购买关闭且整套上线。
- [x] 批次 E2：OpenAPI 商品报价读 API——单件诊断、purchase-options、batch-purchase-options、reference-prices、batch-quotes、报价结果审计。
- [x] 批次 E3：管理端手工状态订正（持久人工覆盖 marker + 清除方式 + 所有同步/开通尊重）与魔方云管理员回收（只读重试、不重发写、确认删除后取消/推送）。
- [x] 批次 E4：`/local` 只读目录/报价切片与协议基础；退款资源守卫第一阶段；安全版免费加时后端与本地续费并发/锁价契约修正。
- [x] 批次 E5：`/local` Phase2A 真实新购/余额支付/预约补偿/只读主机；OpenAPI 批处理任务与签名 Webhook；魔方迁移器增强与实名迁移命令。
- [x] 批次 E6a：`/local` Phase2B 续费、暂停/恢复/退订申请、电源控制与防重、磁盘/real_data 只读；OpenAPI 调用报告/洞察/CSV 导出与开发者控制台自动化代理。
- [x] 批次 E6b：`/local` VNC/改密/保守单镜像重装/救援退出；退款独立上游删除证据与精准放行；OpenAPI 路由草稿/发布/回滚/SDK/只读 Debug 票据。
- [x] 批次 E7a：`/local` NAT ACL、VPC 逻辑网络/自动规划约束与保守拒绝、chart/flow/flow_data 只读；OpenAPI 动态 Debug 白名单、草稿清理与分类排序编辑。
- [x] 批次 E7b：`/local` 多镜像重装来源登记/严格公网抓取与一一映射；快快 `kuaikuai_ecs` Phase A 插件与核心生命周期（目录/托管导入/开通/控制/续费/到期映射）。
- [x] 批次 E8a：快快 Phase B1 规格升级/实例安全组/快照与自动策略/字符串 host 管理兼容；OpenAPI 自动化终态记录保留清理；清零已失效 PHPStan baseline。
- [x] 批次 E8b：退款 PENDING 持久 hold/串行锁/人工释放命令；OpenAPI 实例安全组与快照策略端点；固定 NAT `previous_nat` 自动可信备份。
- [x] 批次 E9a：快快升级人工对账 API、失败升级可退款判定、高级 `purchase_lines` 目录投影、绑定状态保护；`/local` VPC/固定 NAT 独立客户隔离链路在默认关闭的显式开关后实现。
- [ ] 批次 E9b：真实外部站点/主控实机验收后开启 local VPC 开关；前端管理页/文档门户/权限 UI（非本次后端主线）；真实供应商实单验收。
- [ ] 验证、文档、提交推送、生产增量部署。

## 风险与回滚

- fork 与 main 无共同祖先，所有改动按 main 当前代码手工适配，禁止整类覆盖。
- 保留 main 严格 JWT、逐请求审计、`PublicHttpUrl`/allowed hosts、2FA、现有续费采购保护与退款能力。
- 资金相关批次必须保留旧 API/回归并在真实 MySQL 测试库验证；不开启任何 `/v10` 或 `/local` 对外销售开关。
- 每次生产部署前备份数据库；迁移只新增表/可空列/索引，兼容 MySQL 5.7。

## 进度

- 已完成八路专项审查：V10、local、控制扩展、自动续费、退款守卫、OpenAPI、免费加时、其他插件模块。
- 批次 A `675e53d68`：V10 15 条只读路由、HKDF/凭据隔离、目录/选配/报价/试加购、标准价/代理价与结算折扣基数统一、只读边界测试完成；27 项 V10/Checkout 测试通过。
- 批次 B `03d3b478b`：MySQL5.7 pending 真值补偿、账单快照履约判定、新鲜状态早退、部分已付剩余额、扣款前服务行锁授权/到期复核、专用自动续费余额结算完成；旧 API/续费守卫回归通过。
- 批次 C `14970f080`：通用控制/救援/重装端口/空闲预检/凭据回写/NAT 默认保护/Push 严格失败/监控适配完成；写请求 401 不重放、全部写不跟重定向；相关回归通过。
- 批次 D `934e0aaa1`：BTR 短信插件（含真实限流、模板变量、密钥加密）和管理端批量关单（并发幂等）完成；新增及相关回归通过。
- 当前波次新增测试 134 项 / 1308 assertions 通过；V10/Zjmf、AutoRenew/Payment、Mofang/NAT/短信工单分组回归均通过；Pint 63 文件、PHPStan 全量 app 34 文件无错误，架构/严格文档通过。
- Round2 已完成 V10 Phase3 `cd2e5e45c`、OpenAPI 商品报价扩展 `60a8291ed`、管理端人工状态/回收 `0797214af`：
  - V10 17 条路由、购买开关默认关闭、HKDF/白名单/CIDR 会话、预约确认/释放/补偿、续费基准不含初装费、financeV10 terminate 回推全部落地；新增 49 项 V10 专项与支付/普通下单/Zjmf 回归通过。
  - OpenAPI 新增 5 类只读能力并统一单件/批量可见性，隐藏项/成本/上游信息不泄漏，批量报价真实 quote_token roundtrip 订单；OpenAPI 相关 93 项回归通过。
  - 管理端手工状态 marker 在本地刷新/异步同步/周期同步/pending复查/开通回写中均被尊重，可显式清除；管理员回收串行锁、最多1次DELETE、只读复查、pending不误取消；管理/同步/V10 回归通过。
  - Round2 新功能测试最终 98 项 / 1922 assertions 通过；管理端与 V10/Provision 联合回归 147 项通过；Pint 57 文件、PHPStan 全量 app 48 文件无错误。
- Round3 已完成：
  - 本地代理 `856b9d290`：`/local` 7 条只读/登录路由、HKDF 独立协议令牌、显式账号→商品授权、CIDR/策略逐请求复检、main逐请求审计、登录限流无密码缓存、只读目录/多区域固定套餐/自定义数据盘/同价双网络/固定 NAT 导出与成本配置；强制 hidden=1、无写路由，保留 V10 17 条和旧财务协议。新增两表迁移仅新增；默认购买/管理/控制开关全关。
  - 退款守卫 `52593a846`：资源守卫全关联/软删/缺失/多实例/在途/PENDING 资源检查，续费履约判定；账单/服务/订单入口默认执行期锁内校验；显式目标账单解决多账单选错；网关落账复核并防空退款记录；内部自动续费旧单固定上下文豁免，auto_refund 插件按既有策略显式豁免。
  - 安全免费加时 `bf33c3fb9`：仅 ACTIVE、auto_renew=0、本地自营计费且无在途；锁内 expected 到期校验、1–3650 天、2038 上限、只改 expires_at、强制审计、不产生账单/订单/上游调用；新增 `UsesLocalRenewalBilling` 与共享本地计费策略；本地续费锁内按最新到期顺延且只合并白名单续费字段，详情/周期同步以锁内 fresh 行为基础并仅对本地自营保留较晚到期；后端四语消息。
  - Round3 最终新功能测试 91 项 / 1315 assertions 通过；Pint 50 文件、PHPStan 全量改动 app 31 文件无错误，架构/严格文档通过。
- Round4 已完成：
  - 本地代理 Phase2A `6c64aa6df`：provider-only 魔方云绑定修复（不覆盖既有远端 SKU）、`/local` 真实查单/加购/结算/余额支付、`zjmf10:l` 身份与 V10 `zjmf10:n`/旧财务隔离、预约确认/释放/补偿、主控只读稳定 on 确认开通、host header/detail/status/remote_info/ip 不返回密码；local 全套 55 项、关联旧 V10/Zjmf/AutoRenew/Refund/Expiry/Mofang 回归通过。默认开关与空授权不变；尚无续费与控制写。
  - OpenAPI 自动化 `74a9954b4`：3 张新表迁移、19 条批处理/Webhook 路由与独立 granular scopes（旧 5 域兼容、旧 key 不扩权）、最多 10 实例/单未完成任务/确认幂等/逐台认领/不确定不重放/续费不扣款、HMAC 签名与一次明文密钥、PublicHttpUrl+DNS 固定+HTTPS/禁重定向/超时是否明确响应分类、unknown 终态不自动重发、暂停撤销并发出站前复检、4 类事件轮询与去重重试。
  - 迁移工具 `b13f541a9`：三级分组/ID偏移、上下架/发票明细/历史账户流水/已付金额/退款账单与退款支付状态/退款元数据、全量关系回填顺序、`payments-only`；实名命令强制隔离源库、只读会话、dry-run/json/幂等/加密/默认不覆盖冲突/日志无 PII，四语指南已同步。
  - Round4 最终新功能测试 74 项 / 2886 assertions、Python 迁移器 17 项通过；Pint 45 文件、PHPStan 全量改动 app 32 文件无错误，架构/严格文档/英文结构检查通过。
- Round5 已完成：
  - 本地代理 Phase2B `e47b058ed`：`/local` 共 27 条路由；新增带键/无键安全幂等续费、`zjmf-lr` 原单恢复与余额事务复核、before_due/到期窗口防双续费、网关拒绝；暂停/恢复/退订登记，suspend/unsuspend 出站前复核原单/当前主控绑定；五类电源命令+持久 claim/明确拒绝释放键/未知409不重放+90s过渡轮询/动作代次；disk 稳定 ID/real_data 只读不泄密。local 全套 92 项 / 4915 assertions 通过；旧回归 268+310 项通过。chart/flow 与敏感控制仍待后续。
  - 开发者报告/控制台 `5627cc3b5`：7 天报告、筛选分页、1000 行 CSV 防公式注入、安全字段投影；24h 有界样本 insights/P95/告警/缺失权限；新增 15 条登录态 console 自动化代理路由，activeOwnedKey + scope/IP/账号/审计与跨 key 隔离，signing_key 仅创建一次明文。新增 6 项/138 assertions、OpenAPI 全回归 114 项通过。
  - Round5 最终新功能测试 98 项 / 5053 assertions 全通过；Pint 35 文件、PHPStan 全量改动 app 26 文件无错误，架构通过。
- Round6 已完成：
  - 本地敏感控制 `06d904b19`：VNC relay-only/短 token/动态 origin/密码不回退；改密严格字段、持久 claim、202 延迟只读回查 HMAC 后才加密写连接；重装保守单镜像同版本、port 校验、120s 防重、Dcims 用受理请求密码、Legacy 无密码作废旧密码并只读回查恢复；救援/退出类型与临时密码不回显、固定回放/未知409、有限只读回查；未知敏感操作同意图窗口 120s、明确拒绝释放键。local 全套 103 项 / 5669 assertions；Mofang/V10/Refund 等回归 663 项通过。
  - 退款证据 `252aa7e30`：独立 `service_upstream_deletion_evidence` 表/模型/服务；只有真实财务详情/状态同步明确 deleted 且 provider/supplier/host/绑定身份一致才记录，非deleted/手工改绑/手工改非CANCELLED失效，不信任旧时间戳；守卫精准放行有证据 CANCELLED 账单，其余继续拦截；31 项守卫测试通过。开通中 hold 仍未落地。
  - 开发者文档平台 `aa36c695d`：4 张文档表；扫描 main 真实开放路由生成草稿、编辑标题/说明/可见性、乐观 revision、发布/回滚/版本快照；公开 OpenAPI/四语目录只读已发布快照、隐藏/missing 过滤、ETag/304；5 语言 SDK；DebugTicket 默认关闭/45s单次/只读GET/用户key路径IP版本scope绑定。新增文档/调试 6+2 项，OpenAPI 回归 122 项通过。
  - Round6 最终新功能测试 153 项 / 6247 assertions 全通过；Pint 48 文件、PHPStan 全量改动 app 37 文件无错误，架构检查通过。
- Round7 已完成：
  - 本地代理 Phase2D `61b4e2abb`：local 路由 39 条；NAT ACL GET/POST/DELETE 原生/legacy 适配、配额/默认/不可删 fail-closed、绑定漂移复核、写 claim；未知同意图 120s 阻断换新键重放、明确拒绝释放键、固定回执；VPC search 空列表、逻辑网络创建/claim/版本身份复核、固定 NAT 不传 vpc_name、固定客户/网络拒绝，实际 VPC/固定 NAT 开通因缺主控独立隔离显式拒绝并事务回滚；chart/flow/flow_data 只读、设备绑定、8 天限制、单位/时间兼容、脱敏不伪造。local 118 项 / 6530 assertions、旧回归 663 项通过。多镜像来源映射仍保守后置。
  - 文档安全增强 `e133122ef`：DebugTicket 从已发布 release 动态派生只读 GET 白名单；草稿 prune 仅清理超期 missing、不删发布历史并写结构化审计；分类多语 labels/enabled/sort 与 operation sort 编辑、乐观 revision/审计。文档/Debug 11 项、全 OpenAPI 125 项回归通过。
  - Round7 最终新功能测试 129 项 / 6892 assertions 全通过；Pint 27 文件、PHPStan 全量改动 app 18 文件无错误，架构通过。
- Round8 已完成：
  - local 多镜像 `a7bd648ca`：`ZJMF_UPSTREAM_LOCAL_IMAGE_SOURCES` 严格用户→HTTPS站点→本站商品→财务商品登记；独立严格公网 CIDR/DNS全解析/CURL pin/TLS/禁代理禁重定向/2s5s/2MB；核对产品/节点/版本/摘要/全镜像免费启用非市场/名称/唯一映射；固定 NAT 仅配置 `previous_nat` 与持久快照版本/hash精确匹配；未登记仍单镜像且无外呼。ImageMap 10 项/488 assertions、local全套 128 项/7018通过。固定 NAT 备份自动写仍未做。
  - 快快 Phase A `171a3bfec`：新增 `kuaikuai_ecs` 插件（固定官方 HTTPS、密钥加密、MD5/AES供应商限制、目录/选配/库存/托管批量导入/开通/控制/监控/续费）、新契约/字符串实例ID；托管商品防手工建/换绑/恢复重新校验；采购指纹与绑定锚定；直扣续费检查点未知不回落本地、人工复核路径；到期映射 EXPIRED；六周期仅显式长周期价/快快能力开放，V10/local/普通保持四周期；精确选配计价（系统盘+5、带宽+6、两年/三年价正确）；Kuaikuai 24 项/1362 assertions、local全套+Kuaikuai 最终 153 项/8448 assertions通过。Phase B升配/安全组/快照策略/高级选购目录未做；插件未安装未启用无真实外部请求。
  - Round8 最终 PHP tests 153 项 / 8448 assertions 通过；Pint 47 文件、PHPStan 改动 app 36 文件无错误，架构检查通过。
- Round9 已完成：
  - 快快 Phase B1 `65dbba7ad`：升级契约与同供应商同目录仅CPU/内存单向增、报价锁价禁优惠、支付后复核订单/发票/绑定/差价、提交前持久检查点未知不重放、成功一次切商品/金额/六周期锁价/配置/绑定，全部已付未履约续费阻止升级，失败/锁超时保留并发 marker/resources；实例安全组仅本站登记组可写、默认组只读、详情回查线路/非默认、应用需关机、使用中拒删、幂等与坏记录容错；快照/自动策略按实例磁盘归属、缺省 7 天/系统盘兼容当前控制台、创建后回查、幂等关联/删除重试清理；控制台策略动作/字符串 host 管理/运行时 actions；大规模专门测试后 Kuaikuai 41 项/2355 assertions、关键回归73项/2579通过。
  - OpenAPI清理 `c276c7fd0`：`openapi:prune-automation`默认/dry-run不删，仅超期终态批次/投递并在事务行锁复检；keeps active/recent/min-retention；结构化审计；5项/74 assertions，OpenAPI全回归130项通过。
  - PHPStan baseline 删除5条因修复失效的 ignore；本地完整 app 分析仅剩13条 lbuchs/WebAuthn 缺 dev vendor 依赖，无业务代码错误；改动 app 定向此前无错误。Pint 32文件、架构通过。
- Round10 已完成：
  - 退款 hold `639097d48`：`service_refund_holds` 独立表/模型/服务，invoice/order 主 hold 不依赖 PENDING 服务存在，仍逐 PENDING 服务建 hold；Payment 余额同事务、网关预检短事务提交后再出站，仅明确拒绝释放本次新 hold，超时/未知保留人工；与 Provision `lock:order-provision` 串行，processPaidOrder/最终出站/失败重试/管理员人工开通/队列/补偿命令统一拦截；retry 锁内重读并在 prepare 前断言；已退款/取消/非PAID账单不得开通；`refund:holds list/release --confirm --reason` 审计释放。守卫测试42项/254 assertions、退款95项、Provision36项回归通过。
  - OpenAPI 安全组/快照策略 `0c5d8f86e`：新增 granular additive scopes `security_groups:read`/`snapshot_policies:read` 与 `security_group_manage:write`/`snapshot_policy_manage:write`，旧 services:write 不扩权；7条安全组+6条快照策略路由，白名单DTO/固定安全错误/归属由主服务/confirm+confirm ids+idempotency/写锁；TTL300s手动轮询锁，明确可重试错误释放幂等键、未知保留；测试9项/180 assertions，OpenAPI全回归139项通过。
  - 本地固定 NAT 自动备份 `912a0da13`：固定NAT成功结算事务内从可信登记财务站严格抓取页面并核对原单版本/摘要/全镜像后，仅写 `payload.snapshot.previous_nat` 四字段最小备份；重放/已有不覆盖，抓取失败整体回滚；ImageMap 优先持久备份并与运维登记一致，否则拒绝；普通非固定NAT不抓取。新增4项/644 assertions，local全套133项/7242通过。
  - Round10 最终新功能关键测试71项/1091 assertions通过；Pint 25文件、架构通过；完整 app PHPStan 仅剩13条本地 vendor 缺 WebAuthn，其余基线与本轮类型问题已清理。
- Round11 已完成：
  - local VPC/固定 NAT `985d6db42`：新增 `local_vpc_enabled` 默认 false；隔离定义统一包含 VPC、local_vpc、任何固定 NAT 配额；关闭时结算/支付/入账/开通均拒且无外呼无扣款；开启需 purchase+vpc 双开关，Legacy 专用独立客户唯一名（非PII hash）、强制 `/user/check` 无同名、`POST /user` 后严格校验并保存本单最小客户标记、重试只复用本单同ID、买机未知不重放、固定NAT不传vpc_name、DCIMS/非Legacy隔离出站前拒绝、经典无固定NAT原共享路径不变。local全套145项/7856 assertions通过；真实主控未联调前生产保持关闭。
  - 快快升级对账/线路 `a71f792cb`：管理端 `GET upgrade-reconciliations` + confirm-success/confirm-failed 强制确认/原因/目标/金额权限审计；覆盖半成功崩溃收尾、成功不调用升级扣费、失败恢复PAID可重试/退款、真实退款守卫对已确认失败UPGRADE放行且成功/未知/ACTIVE仍拦、活动退款hold阻止success；自由文本基本脱敏。新增 `ProvidesDirectUpgradeReconciliation`、`SitePurchaseLineCatalog` 输出 `purchase_lines` 仅同二级全单一托管驱动且无直属普通商品；修复托管商品启停/恢复绑定状态不切绑定、普通/V10/local不动、direct_product_count。Kuaikuai 47项/3133 assertions；关键最终回归124项/35102 assertions通过；Pint25文件、架构通过、ProductAdminService单进程PHPStan无错误。

## 收口结论（2026-12-31）

- 11 个代码/文档波次全部提交、推送并增量部署生产；最终生产版本 `a49401585`（Round11 docs），代码最终 `a71f792cb`。
- 所有可验证的非前端后端功能均已完成并按批回归：V10 原生供应商 17 路由、`/local` 39 路由与默认关闭的隔离 VPC 链路、魔方云/自动续费/退款守卫与 hold/免费加时/OpenAPI 商品报价/自动化/文档 SDK Debug/控制台/安全组与策略/开发者报告、BTR、迁移工具、快快 `kuaikuai_ecs` PhaseA+B1+B2 后端、退款删除证据、人工状态/回收/批处理等。
- 默认安全边界：生产 local/V10 自动购买、管理、控制、VPC 开关全部关闭，local 商品授权与镜像来源为空，Debug false，快快插件未安装/未配置，均无真实外部扣款或请求。
- 仍需实机/真实账号验收，不属于本次可离线完成的编码范围：
  - 未修改的魔方财务 3.7.6/3.8.0 V10、3.8.x local 整站及其主控独立客户/VPC 隔离、真实扣款和回传；
  - 快快真实代理 API 验签/开通/续费/升级/安全组/快照及真实费用；
  - 退款 hold 的人工 UAT/跨进程 Redis 部署配置与线上观测；
  - 前端管理页面、权限 UI、官网文档展示与 Arco 视觉重构（本目标明确不属于后端同步范围）。
- 残余技术风险均在各自轮次记录：自动续费历史 pending 需运营核对、`auto_refund` 先退款后终止的既有产品流程、OpenAPI Webhook 最小信封、Alipay 未知退款保留 hold 人工对账、Kuaikuai PHPStan 不覆盖插件目录需实机测试补足等。

## 决策日志

| 日期       | 决策                                                   | 原因                                                     |
| ---------- | ------------------------------------------------------ | -------------------------------------------------------- |
| 2026-12-30 | 纠正“私有/不建议”的笼统结论，改为按依赖分阶段回流      | 代理协议及其他功能有真实代码、测试和用户价值             |
| 2026-12-30 | V10 先只读接入并保留旧协议，自动购买默认关闭           | 先验证协议与目录/报价，资金链路需整套安全验收            |
| 2026-12-30 | main 安全基线不回退，fork 旧 JWT/删路由/去 SSRF 实现不采用 | 不因 fork 测试存在就覆盖 main 更新更严的安全与财务修复   |
