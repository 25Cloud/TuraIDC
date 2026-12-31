# 执行计划

执行计划是版本控制的一等工件。任何跨模块、迁移、上线或存在回滚风险的工作，先在这里建立计划，再修改实现。

每个计划必须有 YAML 元数据（`status`、`updated`、`owner`）、`## 进度` 和 `## 决策日志`。完成后移入 `completed/`；未完成但不再排期的工作移入 `tech-debt/`，不要删除决策依据。

计划 frontmatter 的 `status` 可使用中文值 `进行中`；`docs/catalog.json` 继续使用机器状态 `active` 登记。

## 进行中（active/）

- [雨云 RCS 插件移植](active/rainyun-rcs-plugin-2026-10-21.md)：实现与安装包已交付，自动重装、官方终端直连已验证；真实收费联调等待套餐、销售价格与消费预算。

| 计划                                                                                                                   | 状态   | 简介                                                                                               |
| ---------------------------------------------------------------------------------------------------------------------- | ------ | -------------------------------------------------------------------------------------------------- |
| [下游 Hitmux 贡献包审查与回流](completed/downstream-hitmux-contrib-reflow-2026-12-31.md) | completed | 54 个预演补丁逐项可应用性/安全初审；第一批 10 个修复与 Laravel 安全升级已通过 PR #137 合入 main，其余分批处理。 |
| [v0.6.0 CI 基线修复与 Hitmux 第二批回流](completed/downstream-hitmux-batch2-and-ci-baseline-2026-12-31.md) | completed | PR #138 修复全部既有 CI 基线（含分组直属商品计数回归），PR #139 合入 Hitmux 第二批 6 个公开补丁；CI 全绿并已部署生产。 |
| [前端 UI 模板化与 Arco 控制台上线](completed/frontend-ui-templates-2026-12-31.md) | completed | 模板注册表、后台全局配置、运行时软链切换、Arco 第二套控制台模板与生产同 URL 切换/回滚验收。 |
| [fork 非前端功能差距深度回流](completed/fork-functional-gap-sync-2026-12-30.md)                                    | completed | 已完成 V10/local 代理协议、自动续费资金安全、退款守卫、OpenAPI 自动化/文档、控制扩展、快快插件及迁移工具等后端回流。 |
| [备案号字段补全与页脚合规链接](active/compliance-filing-links-2026-11-27.md)                                           | active | 公安备案号字段、ICP 与公安备案号官方查询链接及自定义覆盖。                                         |
| [www 内容页与选购页体验修复](active/www-experience-fixes-2026-12-16.md)                                                | active | 内容页宽屏容器与发布时间口径、阅读数去重、侧栏骨架按真实数量、卡片切换不重渲侧栏。                 |
| [代理折扣实施计划](active/2026-08-20-agent-discount.md)                                                                | active | 代理折扣体系落地：AgentDiscountService 与三张配置表、新购续费计价与三端展示。                      |
| [管理端与用户端体验整改](active/admin-console-and-user-experience-batch-2026-10-15.md)                                 | active | 补齐管理端可点击链接、登录验证码首屏、实例台预加载与遮罩、实例详情信息架构、上游跳转与语言自适应。 |
| [管理端设置信息架构与字段排版整改](active/admin-settings-ux-audit-2026-10-26.md)                                       | active | 设置页分组重组、死 tab 清理、命名自解释、字段「标签/说明/控件」三行排版与保存位置统一。            |
| [AI 助手与 AI 导购](active/ai-assistant-2026-10-26.md)                                                                 | active | 模型接入与工具调用、写操作确认协议、全局浮窗与控制台独立页。                                       |
| [系统性能与重复实现治理](active/system-performance-and-reuse-2026-12-13.md)                                            | active | 多端与后端性能基线、重复实现调用链审计、按行为契约分批优化与复测。                                 |
| [后端专家团审查修复计划](active/backend-expert-review-remediation-2026-08-13.md)                                       | active | 6 功能域 × 5 视角专家团审查结论的分批修复计划，P0 资金与账号安全优先。                             |
| [绑定表写入放大治理](active/binding-table-write-amplification-2026-09-16.md)                                           | active | 绑定表与快照表的无变化重写治理：改为变更感知写入，收敛生产 binlog 写入放大。                       |
| [工单上游 CodeRabbit 安全修复](active/coderabbit-security-remediation-ticket-upstream-2026-08-21.md)                   | active | 按 PR #20 CodeRabbit 审查修复工单上游传递安全与一致性问题，含上游 zjmfv376 配套改动。              |
| [数据库专家团审查修复计划](active/database-expert-review-remediation-2026-08-13.md)                                    | active | 数据库结构专家团审查发现的分组修复与回归计划。                                                     |
| [购物车展示方式与商品描述](active/product-cart-display-mode-and-description-2026-10-15.md)                             | active | 选购页列表式 / 卡片式切换与商品描述：描述复用规格维度识别自动生成，管理端双模式编辑。              |
| [商品描述同步上游](active/product-description-upstream-sync-2026-10-22.md)                                             | active | 商品描述同步上游：单商品同步、二级 / 三级分组批量同步与定时自动同步，含同步设置弹窗。              |
| [商品分类层级与登录注册导向修复](active/product-category-hierarchy-and-console-routing-fix-2026-10-05.md)              | active | 一级 / 二级 / 三级分类显式分层、同类型一级菜单不再并项、官网登录注册导向与按钮可见性修复。         |
| [专家团审查修复计划](active/expert-review-remediation-2026-08-12.md)                                                   | active | 换绑安全、密码策略、履约锁、升级锁、共享状态常量、回调 URL 与文档索引修复。                        |
| [日志归档系统可靠性重构方案](active/log-archive-reliability-refactor-2026-08-01.md)                                    | active | 日志写入、检索、归档、存储、运维与恢复实施计划。                                                   |
| [开放 API（Open API v2）实施计划](active/open-api-2026-08-24.md)                                                       | active | API Key 认证、open 网关中间件、Open 控制器与三端配置管理界面。                                     |
| [支付方式展示改造（用户端不再泄漏渠道名）](active/payment-method-rebrand-2026-12-14.md)                                | active | 支付方式展示目录表、管理端配置抽屉、插件去渠道名与账单展示名收口；自定义 slug 生效留第二期。       |
| [定时任务体系重构方案](active/scheduler-refactor-2026-08-09.md)                                                        | active | ZJMF 定时任务机制与 TuraIDC 心跳、队列、台账、Hook 和人工重跑能力的差距及分阶段重构计划。          |
| [调度、VNC 与插件链路审查修复](active/scheduler-vnc-provisioning-renewal-review-2026-08-13.md)                         | active | 定时任务、VNC、上游开通、续费与插件链路的专项审查与修复，P0 资金与并发安全优先。                   |
| [项目官网首页（site-web）](active/site-web-landing-2026-10-24.md)                                                      | active | 单页产品首页落地：骨架、九段内容、产物自检与 EdgeOne Pages 上线。                                  |
| [工单预回复](active/ticket-pre-reply-2026-08-23.md)                                                                    | active | 用户建单后以配置管理员名义自动回复，管理端预回复设置页与独立权限。                                 |
| [工单上游传递日志与自动转发排查](active/ticket-upstream-delivery-logs-and-auto-delivery-troubleshooting-2026-08-20.md) | active | 工单上游转发事件日志、管理端状态展示与自动转发未触发原因排查。                                     |
| [魔方财务对接链路打通](active/zjmf-upstream-integration-2026-09-15.md)                                                 | active | 上游 API 自助凭据入口、provision/default 全 func 分发、ZJMF 协议固定 200 兜底与剩余缺口。          |
| [自助退款插件](active/auto-refund-plugin-2026-11-01.md)                                                                | active | `addons/auto_refund`：控制台自助申请、上游 query/submit/cancel 串联、本地台账与管理端结算。        |
| [演示站（demo site）](active/demo-site-2026-11-09.md)                                                                  | active | 纯静态演示站：首页复用 site-web，/user /console /admin 三端 demo 构建，示例数据零后端。            |

## 已完成（completed/）

| 计划                                                                                                   | 状态      | 简介                                                                                                         |
| ------------------------------------------------------------------------------------------------------ | --------- | ------------------------------------------------------------------------------------------------------------ |
| [fork 第二次可同步修复回流](completed/fork-reflow-second-batch-2026-12-30.md)                          | completed | 开放 API 审计/监控、魔方云控制台修复、小额续费价联动、前端回跳与优惠券内存优化。                            |
| [实例主机名与连接地址分离修复](completed/hostname-connection-separation-2026-12-29.md)                  | completed | 修复连接快照 IP 回灌实例主机名，管理端主机名展示实例域名，清理历史脏值。                                     |
| [风尚云 fork 可复用修复回流](completed/fork-reflow-2026-12-27.md)                                      | completed | 回流通用缺陷与魔方系协议修复；私有化/旧基线及大型独立功能不纳入。                                            |
| [三端质量深化批次](completed/frontend-quality-round2-2026-12-04.md)                                    | completed | admin/console 走查修复、无障碍两轮审计归零、字包按需与静态缓存优化、构建模块统一、备份可恢复演练与保留策略。 |
| [管理员代登录可靠性修复](completed/admin-impersonation-reliability-fix-2026-08-01.md)                  | completed | 管理端代登录弹窗可靠性、消息交接与 E2E 契约修复。                                                            |
| [官网体验收口、术语统一与双许可落地](completed/brand-terms-skeleton-license-2026-10-20.md)             | completed | 同步信息 42200 解耦、商品/实例术语统一、官网骨架、侧栏动画、图标库收口、CLA 与双许可。                       |
| [文档路径英文化迁移](completed/documentation-path-migration-2026-08-20.md)                             | completed | 将 `docs/` 下中文目录和文件名迁移为英文路径，并同步 VitePress URL 与全仓引用。                               |
| [易支付网关标识统一为 epay](completed/epay-gateway-identifier-rename-2026-09-13.md)                    | completed | 易支付插件包/命名空间/网关编码全量改名 epay，存量落库值迁移与回调别名兼容。                                  |
| [财务账务一致性与回归修复](completed/financial-ledger-consistency-regression-fix-2026-08-04.md)        | completed | 账务金额、收入统计、单据投影与管理端财务回归修复。                                                           |
| [本地 IDC 异构数据映射迁移](completed/local-idc-heterogeneous-data-migration-20260722.md)              | completed | 异构数据中转恢复、受控 DML 导入与结构与数据验收。                                                            |
| [商品分类结构修复](completed/product-category-structure-fix-2026-08-01.md)                             | completed | 恢复三层商品分类实体表、重建外键并修复异常商品归属。                                                         |
| [生产备份本地恢复修复](completed/production-backup-local-restore-20260726.md)                          | completed | 生产备份已映射并完整恢复到本地 `idc`。                                                                       |
| [官网 SEO 可抓取性修复](completed/seo-crawlability-fix-2026-10-22.md)                                  | completed | 官网 SEO 链路修复：nginx 补齐 SEO 转发、源码部署前端壳走 file://、商品详情页纳入 sitemap。                   |
| [TuraIDC 开放接口上游驱动插件](completed/tura-open-api-driver-2026-09-12.md)                           | completed | tura_open_api 插件打通纯自有协议无限级转售链：目录/开通/续费/状态同步/余额。                                 |
| [上游绑定切换提速与状态同步降级](completed/upstream-binding-switch-and-sync-degradation-2026-10-21.md) | completed | 切换上游绑定改为本地写立即返回、回源提速、电源状态失败降级为仅同步实例详情。                                 |
| [上游开通去重与管理端一键开通](completed/upstream-provision-dedup-2026-10-27.md)                       | completed | 上游开通失败不再自动重试、按主机名回查复用，管理端一键开通取代手填上游实例 ID。                              |
| [上下游对接链路加固](completed/upstream-openapi-hardening-2026-09-12.md)                               | completed | 开放 API 写端点与审计加固、能力契约分层、开通失败退款标记、幂等 DB 兜底。                                    |
| [VNC 与业务调度隔离方案](completed/vnc-and-business-scheduling-isolation-2026-08-04.md)                | completed | VNC Relay、业务队列与定时队列隔离实施计划。                                                                  |
| [ZJMF 统一迁移方案](completed/zjmf-unified-migration.md)                                               | completed | ZJMF 实时绑定已切换、实例控制已验证，旧插件已卸载且历史已保留。                                              |

## 技术债（tech-debt/）

| 计划                                                                                   | 状态      | 简介                                                                           |
| -------------------------------------------------------------------------------------- | --------- | ------------------------------------------------------------------------------ |
| [日志归档系统可靠性重构方案](tech-debt/log-archive-reliability-refactor-2026-08-01.md) | tech-debt | 日志真源收敛、两阶段归档、冷热检索与上线验收；不在当前迭代排期，保留决策依据。 |
| [上游目录库存字段不可信](tech-debt/upstream-catalog-stock-unreliable-2026-08-26.md)    | tech-debt | 上游目录接口库存字段不可信的实测记录；属开源初始提交遗留，只记录未修复。       |

## 模板

新计划必须采用 [执行计划模板](../templates/exec-plan.md) 的最小结构。
