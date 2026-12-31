---
status: 进行中
updated: 2026-12-31
owner: frontend-platform
---

# 前端 UI 模板化与 Arco 控制台上线

## 背景

官网、用户控制台、管理端原先各绑定一个前端目录和一个 UI 框架；控制台若要提供第二套界面只能换域名或手工覆盖 dist，URL、SEO、回滚都没有保障。本计划把前端模板变成可配置、可扩展的注册表：后台全局配置决定 www / console 的激活模板，普通用户无权切换，管理端固定 TDesign；每套模板独立构建、独立产物、运行时按端切换，对外 URL 与 SEO 不变。

## 范围与验收

- [x] 根 `frontend-templates.json` 登记 `端 → 模板 → 源码目录 / workspace / UI 库`，构建、部署、架构检查、后台选项均从这里读取。
- [x] 后台站点设置新增官网模板、用户控制台模板两个全局选项；普通用户接口不提供写入口；管理端不参与切换。
- [x] 每套模板独立构建与独立产物目录；同一端切换时原子更新 `frontend-runtime/<端>/current` 软链，旧模板保留可随时切回。
- [x] `frontend-user-v4-console-arco` 作为控制台第二套模板，对齐 main 的登录/Passkey/2FA/社交绑定、个人中心概览、多 IP 服务列表、财务/工单/API 监控等能力，移除 fork 私有 AI 功能。
- [x] 官网预留模板机制：当前仅 Element Plus 默认模板，第二套只需登记注册表并按约定构建发布。
- [x] 构建脚本、后台设置、运行时切换、站点配置输出的自动化测试；Arco 模板 lint/typecheck/build/verify:refactor 通过。
- [ ] 推送 origin/main，增量部署生产（Nginx www/console root 指向 `frontend-runtime/<端>/current`），验证同一 URL 切换 TDesign ↔ Arco 并可回滚。
- [ ] 全量校验与生产健康检查记录。

## 实施步骤

1. 注册表与构建：`frontend-templates.json`、`backend/scripts/frontend_templates.mjs`、`backend/scripts/build_frontends.mjs`；`--all-templates --runtime-dir frontend-runtime` 把每套模板复制到 `frontend-runtime/<端>/<模板>/`。
2. 后端配置：`FrontendTemplateRegistry` 读注册表并校验；`SettingService` 在 `basic` 分组校验 `frontend_template_www` / `frontend_template_console`；`FrontendTemplateRuntimeService` 保存后原子切换 `current`，并支持 `php artisan frontend:templates:sync`。
3. 后台：`GET /api/v2/admin/frontend-templates` 返回可切换端与模板清单；站点设置页动态加载选项并保存到 `basic` 分组。
4. 部署：`deploy/build-frontends.sh` 构建全部模板、发布运行时、调用同步命令；生产 Nginx 的 www / console root 改为稳定 `current` 路径，admin 保持 `frontend-admin-v3/dist`。
5. 文档与验证：更新前端规范、脚本说明、变更日志；跑后端功能测试、构建脚本测试、架构自测、lint/typecheck/build 与生产同 URL 验收。

## 风险与回滚

- 构建失败不会替换已发布模板目录；`current` 软链切换失败会保留旧链接。
- 后台保存模板切换时，如目标模板尚未发布到运行时，设置落库但不会破坏当前生效模板；执行 `bash deploy/build-frontends.sh` 后可恢复一致。
- 回滚：后台把模板选回原值（TDesign / Element Plus），或执行 `php artisan frontend:templates:sync`；无需改 URL、无需重新构建。
- 生产 Nginx root 变更前备份原配置；admin root 不变，降低影响面。
- 新模板必须独立 workspace，禁止在同一模板内引入另一套 UI 库；`verifyDist` 会校验产物不含其它模板 UI 依赖。

## 进度

- [x] 模板注册表、构建脚本重构与测试。
- [x] 后端注册表/运行时服务/设置校验/公开配置输出及功能测试。
- [x] 后台模板选项接口与设置页字段。
- [x] Arco 控制台模板合并、功能补齐、lint/typecheck/build/verify:refactor。
- [x] 根脚本、Docker/CI、校验脚本去除前端目录硬编码。
- [ ] 全量验证、文档同步、提交推送。
- [ ] 生产备份、增量部署、同 URL 切换与回滚验收。

## 决策日志

| 日期       | 决策                                                                 | 原因                                                                                             |
| ---------- | -------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| 2026-12-31 | 用运行时软链 `frontend-runtime/<端>/current` 而不是让后台改 Nginx     | Nginx 不读数据库；软链切换原子、零构建、可回滚，对外 URL 不变。                                   |
| 2026-12-31 | 后台选项由后端读取 `frontend-templates.json` 动态返回               | 避免管理端再硬编码一份模板清单，新增模板只改注册表与源码目录。                                   |
| 2026-12-31 | Windows 无 symlink 权限时退化为目录原子替换，Linux 生产仍走软链     | 开发/测试机可验证同一行为，生产保持 POSIX 原子软链。                                              |
