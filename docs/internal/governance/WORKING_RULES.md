# 工作规则

本文件只保留**跨领域的强制流程**。工程约束与硬规则见 [AGENTS.md](../../../AGENTS.md)（已尽量程序化），领域细节从各分区文档按需进入。

## 1. 事实与优先级

冲突时依次以运行代码与测试、实库 `information_schema`、自动生成文档、当前设计/规格、参考资料为准。视觉实现受 [DESIGN.md](../../develop/design.md) 约束。

## 2. 修改边界

- 后端控制器保持薄层；上游调用进入专用 Service、Driver 或插件。**由 `check:architecture` 强制**。
- 支付记录只改状态，不物理删除；迁移只新增，不补跑历史激进迁移。**迁移部分由 `check:architecture` 强制**，Payment 部分靠评审。
- 数据库绝不删表、删列、删索引：存量升级与魔方财务搬迁依赖表结构稳定，冗余只记录不动手。
- 数据库与 SQL 改动须同时兼容 MySQL 5.7.44 与 8.x；新增表首个 `timestamp` 列须给显式默认值或可空。细则见 [MySQL 版本兼容基线](../../develop/mysql-compatibility.md)。
- 插件特有逻辑、路由、调度、中间件与语言文件必须收敛在 `backend/plugins/{domain}/{slug}/`。
- 三端 UI 框架不可混用。**由 `check:architecture` 强制**。
- 管理端不加头部说明卡片；v4-console 财务页面不加指标卡片。**靠评审**。
- 自动生成 API 清单与数据库快照不得手工编辑。**由 `check:architecture` 与 `docs:check` 强制**。

## 3. 验证与提交

- 改了哪部分跑哪部分：`pnpm run verify:changed` 会按改动自动挑选检查。命令清单见 [AGENTS.md](../../../AGENTS.md#验证)。
- 前端改动追加对应 e2e。**由 `check:architecture --changed` 强制**。
- 提交信息格式由 commitlint 强制，无需记忆。
- 每个子任务先给改动与验证摘要。

## 4. 生产部署

改动推送到 `origin/main` 之后必须完成生产增量部署才算交付；只推代码不部署视为未完成。

- 生产机为宝塔面板 + 独立站点目录 `/www/wwwroot/TuraIDC`，站点域名：`idc.25y.cn`（官网）、`admin.25y.cn`（管理端）、`dash.25y.cn`（控制台）、`api.25y.cn`（API）。Nginx 的 www / console root 指向 `frontend-runtime/<端>/current`（按后台模板配置原子切换的稳定软链），管理端 root 指向 `frontend-admin-v3/dist`。
- 执行 PHP 命令必须显式用面板内版本路径（`/www/server/php/83/bin/php`）：系统默认 `php` 指向另一版本，会加载到不存在的扩展目录并刷启动告警。
- 部署顺序：数据库备份 → `git fetch && git pull --ff-only origin main` → `php artisan migrate --force` → `php artisan optimize:clear` 与 `config:cache` / `route:cache` → `bash deploy/build-frontends.sh`（全模板独立构建、发布到 `frontend-runtime/<端>/<模板>/`，再按后台模板配置同步 `frontend-runtime/<端>/current`）→ 重启面板 PHP-FPM → `php artisan app:doctor` 与四个域名健康检查。
- 前端构建产物三端各自落在应用目录的 `dist` 与 `frontend-runtime/`，不写入 `backend/public`；不要手工拷贝。Nginx 的 www / console root 指向 `frontend-runtime/<端>/current`，管理端 root 保持 `frontend-admin-v3/dist`；切换模板只改后台配置保存（自动原子替换软链），回滚即选回旧模板。`frontend-runtime/` 为运行时目录，不进 Git。
- 数据库凭据从运行时配置读取（`php artisan tinker` 里读 `config('database.connections.mysql')`），不要写进仓库、脚本或日志。
- 部署前后的数据订正一律先备份再改，并在订单/服务操作日志里留痕。

## 关联文档

- [文档治理策略](DOCUMENTATION_POLICY.md)：文档放置、结构与生命周期。
- [后端工程规范](../../develop/backend.md)、[前端项目规范](../../develop/frontend.md)：各领域工程约束。
- [使用者文档](../../guide/index.md) / [开发者文档](../../develop/index.md)：操作手册与工程文档入口。
