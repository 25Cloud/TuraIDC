---
status: completed
updated: 2027-01-01
owner: backend-platform
---

# v0.6.0 CI 基线修复与 Hitmux 第二批回流

## 背景

PR #137 合并后暴露出 v0.6.0 长期只跑文档类 CI 留下的基线债务（后端失败测试、过期断言、bundle budget、www narrow E2E），以及下游 Hitmux 贡献包剩余的公开低风险补丁。本计划记录两件事的落地结果。

## 一、CI 基线修复（PR #138，merge `7f85dfa6f`）

- **真实产品回归修复**：`ProductGroupV2QueryService::directProductCountSubquery()` 恢复「仅三级分组统计直属商品」的层级守卫。`products.product_group_id` 物理只指向 `third_product_groups.id`，一/二级分组表各自自增导致 ID 碰撞时会把普通三级商品误算成二级分组直属商品，让 `SitePurchaseLineCatalog` 误跳过 `purchase_lines`（下游快快线路随机缺失）。同步把 Kuaikuai 混合来源夹具改成合法的「普通三级分组 + 普通商品」。
- **网关可测性**：`SiteProductQuoteService` 的 `ProviderResolver` 改为可选构造注入，无 Laravel 容器的纯单测不再因 `app()` 崩溃；应用内仍由容器注入，托管商品指纹校验保留。
- **过期测试/夹具**：`HeartbeatSchedulerTest`（新增 `open-api:automation`，计数 5→6）；`ProvisionServiceHostnameTest`（匿名模型显式表名、Supplier 夹具隔离 `pluginBindings`）；`SiteProductReadServiceTest`（补 `upstream_purchase_fingerprint` 上下文）；VNC/重装/Rainyun 测试 mock 补 `supportsConsoleAction` 桩；`TicketServiceRegressionTest` 工单分桶关键词改用带前缀 suffix，避免纯数字 hex 与共享库旧工单 ID 碰撞。
- **审计映射**：`DatabaseEngineeringService::logicalForeignKeyTargets()` 补登记新表 28 个 `*_id` 列（candidate_fk / polymorphic_or_snapshot 分类）。
- **前端 E2E 与预算**：`check-bundle-budget.mjs` 按 v0.6.0 实测更新 admin/console 预算并注明真实功能增长；www 数据盘摘要 E2E 适配移动端 `MobileRangePicker`；console 登录回跳 E2E 使用 TDesign `.t-input__wrap` 内的原生 input；admin service header mock 补 `/connection` 接口；admin 代客下单 E2E 轮询等待 route handler 落值；站点设置 E2E 等待异步回填后再输入。
- **CI 结果**：PR #138 全部 job 通过（Backend tests、3 个 feature 分片、Backend Laravel、Architecture、Frontend Vue、admin/console/www E2E，Docs 跳过）。

## 二、Hitmux 第二批公开补丁（PR #139，merge `7cb5d95cd`）

- `batch-4/public/0001`：`/api/ready` 文件锁限流（每 IP 30 次/分钟；超限 429，锁不可用 fail-closed 503）、安装期 `.env` 0600 原子写入。
- `batch-4/public/0002`：仅新增 Open API 写端点账户策略边界回归测试。
- `batch-4/public/0006`：静态安全架构规则、`app:doctor --security` 运行时基线、安全不变量与 Sanitizer 语料测试；DemoPay 空密钥 fail-closed。
- `batch-4/public/0007`：fail-closed `SecretSigner` HMAC 原语与单测（尚未业务接线）。
- `batch-4/public/0008`：CodeQL（Actions 固定 40 位 SHA，JS/TS、Python、actions 三语言）与 Dependabot（5 生态）。
- `batch-1/0009`：pnpm overrides 钉安全版本（cross-spawn 7.1.2、follow-redirects 1.16.2、source-map-js 1.2.2、decode-uri-component 0.5.1、brace-expansion@1.1.18→1.1.21、probe-image-size 7.5.0、@babel/runtime-corejs3 7.29.7）。
- 另修正：health.php / api.php 的 opening tag 空行（Pint）；工单分桶 keyword suffix 前缀防纯数字碰撞。

## 验证

- PR #139 CI **全部 job 通过**（Backend tests、3 个 feature 分片、Backend Laravel + Pint/PHPStan、Architecture、Frontend Vue lint/typecheck/全模板 build、admin/console/www E2E）；CodeQL 三语言全通过。
- 本地复核：新增 PHP 测试 50 项中 48 项通过（限流/私有文件 2 项依赖 Linux POSIX 权限语义，CI 上通过）；架构规则自测与实时检查通过；PHPStan `[OK] No errors`；`pnpm install --frozen-lockfile` 通过、各端 lint/typecheck 通过。
- 生产部署：`7cb5d95c`，Composer 正常、四域名 200、`/api/ready` 200、`app:doctor` 通过。

## 未纳入本批 / 后续

- 私密披露 `batch-4/private/*`（含依赖 `OutboundEndpointPolicy`/`SecretLogData` 的 0005）：必须走私密协调披露通道成组处理。
- `batch-4/public/0004`（自实现 SLH-DSA）、`batch-4/public/0005`（邮件预览/HTML 净化，与 private 系列重叠）：需独立密码学/安全评审。
- `batch-3/0004`（HTTP 延迟日志/路由与多级缓存）、`batch-5/0004`（遗留对账钩子）、`batch-5/0005`（MySQL 5.7 索引/约束迁移）、`batch-5/0006/0007`（原生 Nginx/WAF 模板）、`batch-6/0001`（双 Money 类型待定）、`batch-6/0002-0008`（大规模 strict types/PHPStan 重构）、`batch-7` 全部（Redis 默认队列/HttpOnly 会话/Go edge/PHP 8.6 + Laravel 13）：延后或单独 RFC。
- 财务/支付一致性冲突补丁（`batch-1/0001/0004/0007`、`batch-2/0001/0002`）与其余冲突项按主题单独 rebase。

## 进度

- [x] 排查 v0.6.0 CI 基线失败并分类（真实回归 / 过期测试 / 治理映射 / 环境与预算）。
- [x] PR #138 修复并全部 CI 通过、合并、部署生产。
- [x] 审查剩余 44 个补丁，选定第二批 6 个公开低风险补丁。
- [x] PR #139 应用、修复格式与测试碰撞、全部 CI 与 CodeQL 通过、合并、部署生产。
- [ ] 私密披露系列按私密通道评估；其余冲突/大改项按主题单独处理。

## 决策日志

| 日期       | 决策                                                       | 原因                                                                         |
| ---------- | ---------------------------------------------------------- | ---------------------------------------------------------------------------- |
| 2027-01-01 | 先独立发 PR #138 修复 CI 基线，不与第二批补丁混在一起     | 基线修复面广且含产品回归修复，独立 PR 便于 CI 全绿验证与回滚。             |
| 2027-01-01 | 第二批只合入 6 个公开低风险补丁，不含 private/迁移/大改    | 私密披露须走私下通道；迁移需备份和窗口；大改需独立 RFC。                  |
| 2027-01-01 | 保留 Hitmux 原作者提交与版权头，修复另起提交               | Entity CLA 已签、贡献者仍是著作权人；修复差异可追溯。                     |
