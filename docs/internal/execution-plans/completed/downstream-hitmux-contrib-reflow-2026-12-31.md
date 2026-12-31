---
status: completed
updated: 2026-12-31
owner: backend-platform
---

# 下游 Hitmux 贡献包审查与回流

## 背景

Hitmux LLC（指定贡献者 `caokai674`）交付了基于 v0.5.4 的 54 个 `.patch` 预演包（`INDEX.md` + batch-1..batch-7）。`CLA.md` 生效前没有该组织签署记录；2026-12-26 双方已签署 Entity CLA（协议编号 TURACLA-2026-1226-HITMUX-01，覆盖指定贡献者与签署日前已提交并标识为贡献的存量、签署日后实际提交的通用核心回馈），原始签署件与商业协议保存在项目方私有记录，不在仓库公开。贡献合作附件明确：项目方仍按正常质量、安全、架构评审决定是否合并，不因回馈义务必须全收。

当前离线基线为 v0.6.0（`ce503c0b0`），较早的 v0.5.4 补丁包大部分需要 rebase。

## 范围与验收

- [x] 归档完整性、补丁范围、版权/许可头与可疑代码模式初审。
- [x] 在当前 main 上逐补丁 `git apply --check`：24/54 可干净应用、30 冲突，冲突主要来自 v0.5.4 后已继续演进的财务/续费/退款/队列/路由文件。
- [x] 第一批吸收 10 个高价值、可验证补丁（保留原作者 Hitmux 提交，项目方另加本计划与发布记录）。
- [ ] 第二批：其余可干净应用项（依赖供应链覆盖、资金退款剩余项、调度性能、SecretSigner 等）逐项复核后另开 PR。
- [ ] 冲突项基于最新 main 逐批 rebase；batch-6 重构、batch-7 PHP 8.6/Laravel 13/Go edge 暂缓。

## 第一批（已合入）

1. `batch-1/0002` 人工混合支付记录剩余金额。
2. `batch-1/0003` 财务流水发票上下文批量加载，去掉逐行查询。
3. `batch-1/0005` 余额幂等绑定调账方向。
4. `batch-1/0006` 支付入账前要求交易参考号。
5. `batch-1/0008` 六个运行时 bug：工单 user id 类型转换与 quote id、管理端日志 id 脱敏、空集合类型、DatabaseStatus env() 缓存安全、ProductionReadiness Redis 队列就绪、AliPay 回调入口调用。
6. `batch-2/0003` 财务票据防串单并跳过已入账支付。
7. `batch-2/0004` 代理折扣默认回退执行底价与成本率保护。
8. `batch-2/0005` 渠道对账分块并避免 dry-run 回填费用。
9. `batch-4/public/0003` Laravel 框架安全升级 `v12.66.0 → v12.77.0`（补丁自述 CVE-2026-142612，composer install 实测可安装）。
10. `batch-4/public/0009` SEO 商品分类过滤空/隐藏分类与孤儿商品。

未纳入第一批：`batch-4/private/*` 私密安全披露（需先与已有修复对照、走私密协调流程）；`batch-4/public/0004` 自实现 SLH-DSA（密码学复杂度高且冲突）；`batch-5` 索引/模型守卫（需生产数据与迁移窗口）；`batch-6`/`batch-7` 大规模重构与运行时替换。

## 验证

- `git am --3way` 保留 Hitmux 原作者身份应用 10 个补丁，无冲突。
- `composer install` 实际更新 `laravel/framework` 至 `v12.77.0`，`Application::VERSION` 确认。
- 受影响的 12 个测试文件：95 tests / 1196 assertions，94 通过；唯一失败 `SeoRenderServiceTest::test_sitemap_omits_lastmod_when_no_source_date` 已在未应用补丁的 v0.6.0 main 上复跑同样失败，属既有共享测试库/测试数据状态问题，非本批引入。
- 代码含原作者添加的 `Portions Copyright © 2026 Hitmux LLC.` 头，保留；Entity CLA 授权可用于 AGPL 与商业双许可分发。

## 风险与回滚

- 第一批仅覆盖已验证的可干净应用补丁；其余 44 个不随本批合入，不改变 V10/local 默认关闭与已有生产开关。
- Laravel 升级后需在本地/生产执行 `composer install`；生产上线后再做健康检查。
- 回滚：按第一批提交逆序 revert 或关闭相关功能开关；本批未新增数据库迁移或数据订正。

## 进度

- [x] 完成 54 补丁可应用性与内容初审。
- [x] 第一批 10 个补丁应用、依赖安装与定向回归。
- [x] 文档：CLA 登记与 `[未发布]` 变更日志。
- [x] 推送、开 PR #137、记录 CI 归因并合并 main；部署生产（composer 升级 Laravel 12.77、缓存重建、健康检查）。

## 合并与部署记录（2026-12-31）

- PR：[25Cloud/TuraIDC#137](https://github.com/25Cloud/TuraIDC/pull/137)，合并提交 `1d1b8e937`；分支 `fix/downstream-contrib-reflow`。
- 本 PR 自身门禁：Architecture rules、Backend (Laravel)（Pint + PHPStan，清理 2 条过期 baseline 后全绿）、Frontend (Vue 3)（lint/typecheck/全模板 build）均通过；影响测试 95 项 94 通过（唯一失败已在未应用补丁的 main 上复现为既有问题）。
- CI 其余红色项（Backend feature/plugin 测试、bundle budget、www narrow E2E）为 v0.6.0 既有基线债务：抽检失败测试在未应用本 PR 的 main + Laravel 12.66 上同样失败；bundle 超限来自 v0.6.0 既有体积。已在 PR 评论留证，不在本 PR 混入无关修复。
- 保留 Hitmux 原作者提交身份与版权头；Entity CLA 与 0 元商业许可/贡献合作附件原件留档在项目方私有记录，公开仓库只登记协议编号与公开安全的授权摘要。
- 第一批 10 个补丁之外的 44 个补丁未合入：batch-4/private 私密披露走私下流程；其余按计划逐批 rebase/评估。

## 决策日志

| 日期       | 决策                                                       | 原因                                                                         |
| ---------- | ---------------------------------------------------------- | ---------------------------------------------------------------------------- |
| 2026-12-31 | 不全量合入 54 个补丁，先吸收 10 个低风险高价值补丁         | 包基于 v0.5.4，30 个已冲突；Token/运行时/大规模重构需独立评审与窗口。        |
| 2026-12-31 | 保留 Hitmux 原作者提交与版权头                             | Entity CLA 已签、贡献者仍是著作权人；保留归属便于审计与后续商业授权交付。 |
