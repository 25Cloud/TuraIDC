# backend/scripts

仓库内允许长期存在的脚本，必须满足**三条**：

1. 有明确的调用方——`package.json` 的 script、CI、部署文档，或本文件登记的手工运维流程；
2. 不依赖任何开发者本机的私有配置、不硬编码某个环境的具体 ID / 路径 / dump 文件名；
3. 涉及写库的，必须做到：批量写入包在事务里、有批量大小控制（不得一次性载入或提交全表）、重复执行结果一致（幂等）；数据迁移类脚本还必须支持 `--dry-run` 预演，且目标表走显式白名单，杜绝误清空。

**不要**把下面这些放进来（写完即删，或放到临时目录）：

- 只为看一眼数据而写的 `var_dump` / `echo` 排查脚本——用 `php artisan tinker`；
- 一次性数据订正——写成 migration 或 `artisan` 命令，跑完留痕；
- 造测试数据——正规位置是 `backend/database/seeders/` 与 `backend/database/factories/`；
- 结构快照 SQL——`backend/database/migrations/` 才是唯一真相，快照一定会漂移。

---

## 构建与文档（`package.json` 调用）

| 脚本 | 用途 | 调用 |
| --- | --- | --- |
| `frontend_templates.mjs` | 前端模板注册表的唯一解析入口（端 → 模板 → 目录/workspace/UI） | `build_frontends.mjs`、`check_architecture.mjs`、`verify_changed.mjs`、`check_frontend_dist.mjs` |
| `build_frontends.mjs` | 按注册表构建各端模板，保持各模板独立 dist；`--runtime-dir` 发布到 `frontend-runtime/<端>/<模板>/`，`--all-templates` 构建全部模板 | `pnpm build:frontends` / `build:frontends:all` / `build:user-v4-console-arco` / `bash deploy/build-frontends.sh` |
| `build_frontends.test.mjs` / `frontend_templates.test.mjs` | 构建参数与模板选择单测 | `pnpm run test:frontend-templates` |
| `check_docs.mjs` | 文档链接与新鲜度检查 | `pnpm docs:check` / `pnpm docs:freshness` |

## 运维

| 脚本 | 用途 | 调用 |
| --- | --- | --- |
| `backup_mysql.sh` | 每日备份 MySQL、保留 14 天 | 见 `docs/guide/deploy/generic.md`「数据库备份」 |
| `install_db.py` / `install_db.sh` | 初始化项目数据库 | 见 `backend/database/README.md` |

## 质量门禁（当前未接入 `package.json`，手工执行）

| 脚本 | 用途 | 调用 |
| --- | --- | --- |
| `production_preflight.mjs` | 上线前检查 | `node backend/scripts/production_preflight.mjs` |
| `production_preflight.test.mjs` | 上一条的单测 | `node --test backend/scripts/production_preflight.test.mjs` |
| `sensitive_file_scan.mjs` | 扫描仓库内的敏感文件 | `node backend/scripts/sensitive_file_scan.mjs` |
| `sensitive_file_scan.test.mjs` | 上一条的单测 | `node --test backend/scripts/sensitive_file_scan.test.mjs` |
| `workspace_health_check.mjs` | 工作区健康检查 | `node backend/scripts/workspace_health_check.mjs` |

## 结构 / 接口导出

| 脚本 | 用途 |
| --- | --- |
| `export_api_inventory.php` | 导出路由与中间件清单 |
| `export_database_structure.php` | 导出当前库结构 |
| `export_schema_baseline.php` | 导出结构基线，供跨版本比对 |
| `generate_frontend_api_catalog.php` | 生成前端可用接口目录 |

## 魔方财务 / 异构 IDC 数据搬迁

整条链路的入口是 `mofang_to_turaidc_migrator.py`（零参数时读 `mofang_migrate.conf`，模板见
`mofang_migrate.conf.example`）。其余为其各阶段的工具，**搬迁完成前不要删**：

| 脚本 | 阶段 |
| --- | --- |
| `normalize_mofang_dump.py` | 标准化 dump：去表前缀、修正表名 |
| `extract_mofang_core_tables.py` | 提取核心表 `CREATE TABLE` 供映射参考 |
| `count_mofang_rows.py` | 流式统计各表 INSERT 行数 |
| `peek_mofang_rows.py` | 抽样关键表数据，验证映射前提 |
| `dryrun_migration_analysis.py` | 源 dump ↔ 目标库 dry-run 匹配分析 |
| `mofang_config_options_migrator.py` | 组装 `products.config_options` |
| `strip_dump_super_lines.py` | 过滤 dump 中的 SUPER 权限行（不连库） |
| `migrate_dump_strip.py` | 过滤 SUPER 权限行并直接导入 |
| `migrate_legacy_dump.py` | 旧版 dump 数据迁移 |
| `migrate_heterogeneous_idc_dump.py` | 异构 IDC 系统 dump 迁移 |
| `reset_init_and_migrate_idc_dump.py` | 重置本地库 → 初始化结构 → 导入 dump |

## 待归位

| 脚本 | 说明 |
| --- | --- |
| `seed_mock_data.php` | 演示数据灌入，应改写为 `database/seeders/` 下的 Seeder 类；在此之前**严禁在生产库执行** |
