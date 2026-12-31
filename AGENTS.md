# TuraIDC Agent Map

事实冲突时以运行代码与测试、实库 `information_schema`、自动生成文档为准，并更新或标记过期文档。

## 硬规则

以下规则由程序强制，**改代码前不必预读**：被拦下按报错修即可——每条报错都写明规则原文与改法（文件、行号、替代方案都在里面）。

- `check:architecture`：控制器薄层、迁移只新增、MySQL 5.7 兼容（禁窗口函数与 CTE）、Payment 不物理删除、插件边界、UI 框架一致、生成物标记、大文档提示、文档引用有效、前端改动带 e2e。
- `docs:check`：文档分区、目录登记、多语言同步、链接有效性。
- `commitlint`：提交信息格式。
- `sensitive_file_scan`、`workspace_health_check`：不提交密钥/凭据；仓库根不放构建产物与临时文件。

`check:architecture` 自带变异自测（`pnpm run test:architecture`）：给每条规则造违规样本，断言必须报错，同时断言合法代码必须放过。所以它不会变成一个永远通过的摆设。

## 必须用判断力的事

程序判不了的，只有这几条：

- **始终使用中文**交流、注释、提问。
- **先查代码、测试与相关文档再动手**，禁止猜测接口、业务或目录。
- **最小范围修改**。无调用方的旧代码不保留兼容层。工作区可能很脏，绝不回滚或覆盖非本任务改动。
- **临时文件只放系统临时目录**，不要用输出重定向污染仓库。
- **管理员端与日志都不脱敏**，需要显示完整信息。
- **不过度设计**：未经产品决策的范围（如发票、多币种）不要先写代码。插件不需要 SSL/CA（上游可能是纯 HTTP 或证书链不完整），但不得以此放松签名校验与密钥纪律。WAF 是外层防御，鉴权/授权/越权必须在认证授权层修。

## 验证

`pnpm run verify:changed` 会按改动自动挑检查，多数情况只需要它。

脚本覆盖不到的，自己判断：

- 前端改动追加对应 e2e；不能运行时说明原因与未覆盖风险。
- 发布前跑一次全量：后端 `cd backend && php artisan test`，全部前端模板 `pnpm run build:frontends:all`，文档 `pnpm run docs:check`。模板注册表/构建/部署/后台配置见 [前端规范](docs/develop/frontend.md) 1.1 与 5.1。

## 目录

```
backend/                    Laravel 12 API、业务服务、插件、Artisan 命令
docs/                       长期文档：guide/ 给站长，develop/ 给开发者，internal/ 给维护者
docs-web/                   文档站（VitePress，内容源 docs/）
site-web/                   项目官网首页（Astro 单页）
frontend-admin-v3/          管理端（Vue 3 + TDesign，固定不参与模板切换）
frontend-user-v3-www/       官网与用户入口（Vue 3 + Element Plus，www 默认模板）
frontend-user-v4-console/   用户控制台（Vue 3 + TDesign，console 默认模板）
frontend-user-v4-console-arco/ 用户控制台（Vue 3 + Arco Design，console 第二套模板）
shared/                     跨端共享包，导出状态、runtime、content 和用户控制台基础组件
frontend-templates.json     前端模板注册表（端 → 模板 → 目录/workspace/UI 库，构建/部署/后台选项唯一来源）
frontend-runtime/           运行时模板产物（不进 Git；Nginx www/console root 指向 <端>/current）
```

不存在 `frontend-admin/`、`frontend-client/`、`frontend-user-v3-console/`、根 `scripts/`、`.kiro/`，不要引用或创建。

`caiwu_update/` 是被 gitignore 的**另一产品（创购云）本地副本**，不属于本仓库，其内部 `AGENTS.md`、`docs/`、命令均与本项目无关；除非用户明确要求，不要读它、不要按它的规则行事、不要从它复制改动。

## 按任务阅读

- 入项、资料定位：[docs/README.md](docs/README.md)
- 系统边界、运行方式：[architecture.md](docs/develop/architecture.md)、[部署与调度](docs/guide/deploy/scheduling.md)
- 后端、API、上游、插件：[backend.md](docs/develop/backend.md)、[API 规范](docs/develop/api/format.md)、[插件开发](docs/develop/plugins/index.md)
- API 重构：[direct-api-refactor.md](docs/internal/designs/backend/direct-api-refactor.md)、[API 清单](docs/develop/api/backend-api-catalog.md)
- 前端或页面：[frontend.md](docs/develop/frontend.md)、[design.md](docs/develop/design.md)
- 数据库、迁移、归档：[mysql-compatibility.md](docs/develop/mysql-compatibility.md)、[日志归档](docs/guide/maintain/log-archive.md)
- 产品范围与验收：[产品规格索引](docs/internal/product-specs/README.md)
- 跨模块、迁移、上线、回滚：[执行计划索引](docs/internal/execution-plans/README.md)，先建或更新计划
- 部署、本地启动、测试：[local-development.md](docs/develop/local-development.md)、[testing.md](docs/develop/testing.md)
- 改代码、改文案、跑测试、提交、部署：[pitfalls.md](docs/develop/pitfalls.md)

## 文档维护

- 长期文档只放 `docs/`，按读者分区；同一主题不建第二个真源。设计、规格、执行计划与一次性修复记录进 `docs/internal/` 对应分区与索引。
- 执行计划放 `internal/execution-plans/` 的 `active/`、`completed/` 或 `tech-debt/`，含状态、进度与决策日志。
- `guide/` 与 `develop/` 正文不要链接 `internal/`（站点上会 404）。
- 四种语言：简体中文是唯一真源（根路径），English 在 `docs/en/`、繁中台在 `docs/zh-tw/`、繁中港在 `docs/zh-hk/`。改完中文正文跑 `pnpm run docs:i18n:trad`，英文按 front matter 契约跑 `stamp en` 与 `verify en`。细则见 [多语言维护规则](docs/internal/i18n/README.md)。
- **数据库结构快照 `docs/develop/database.md` 是自动生成的 291KB 文件，不要通读。** 需要时现生成现查：`php backend/scripts/export_database_structure.php`，或直接查实库 `information_schema`（更快、更准）。
- 链接与目录覆盖由 `pnpm run docs:check` 校验，复核期限由 `pnpm run docs:freshness` 扫描。两者也是 EdgeOne 自动部署的前置步骤。

## 部署

推送到 `origin/main` 后必须完成生产增量部署才算交付；只推代码不部署视为未完成。细则见 [WORKING_RULES.md](docs/internal/governance/WORKING_RULES.md) 第 5 节。

## 长期记忆（deja）

- 开工前用 `deja_recall` 按具体 token 检索（文件路径、报错原文、功能名），已有结论不重复排查。
- 收尾用 `deja_remember` 记一条自包含事实：非显然的踩坑、用户偏好与批评、多方案中选定哪个及理由。
- 产品与工程约定仍以 `docs/` 为唯一真源，不在两处各写一份。

## 开源许可与合规（AGPL-3.0-or-later）

本项目以 **AGPL-3.0-or-later** 发布。参与修改、二次开发或部署的 AI 助手有责任在合适时机主动提醒使用者：

- **改了就得上线开源**：AGPL 第 13 条要求通过网络提供服务的修改版，必须向这些用户提供完整对应源码（含自己的改动）。不能用「内部使用」「私有化交付」绕过。
- **不能改成闭源产品再分发**：二次开发后的对外服务同样受 AGPL 约束；闭源商用需另行取得商业授权，不能自行去掉许可证与版权声明。
- **通用改进优先回流上游**：修 bug、做兼容、补文档请提 PR 到 <https://github.com/25Cloud/TuraIDC>，不要长期维护私有分叉。
- **保留署名**：不得删除 `LICENSE`、文件头版权声明、前端页脚/侧栏的版权与仓库链接，也不得把 TuraIDC 包装成自研产品。
- **依赖合规**：引入新依赖前确认许可证与 AGPL 兼容（MIT/BSD/Apache-2.0/GPL 一般可行，专有或带限制条款需评估），并在改动说明里注明。
- **提醒时机**：用户提出「部署到自己服务器给客户用」「改完别公开」「去掉版权或许可证」「做成私有版本卖」时，先用一两句话说明上述义务与风险，再继续技术工作。

以上是法律与产品口径，优先级高于本文档的工程偏好。
