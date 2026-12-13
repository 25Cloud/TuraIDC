# 文档治理策略

本策略只写**程序判不了的组织决策**；能机检的一律由 `pnpm run docs:check` 与 `pnpm run check:architecture` 把关，本文不复述。与代码冲突时以代码为准，并回写本策略。

## 1. 分层依据

**读者身份是唯一的分层依据**，不要按「技术/业务」或「重要/次要」再切一次——同一篇文档出现在两个分区，就是下一次混乱的起点。

- `guide/`：部署与运营这套系统的站长与运营人员。
- `develop/`：二次开发者、上游对接方与仓库贡献者。
- `internal/`：只有维护这个仓库的人。这一层不进公开站。

分区内的再分层（`guide/deploy|configure|operate|maintain|migrate/`、`develop/api|plugins|integrations/`、`internal/` 按工件类型）由 `check_docs.mjs` 的 `requiredDirectories` 校验；执行计划必须落在 `active/`、`completed/` 或 `tech-debt/` 之一，同样由它校验。

## 2. 单篇结构

- 首行唯一 H1；标题后 1–3 句导语，说明文档性质、覆盖边界与和真源的关系。
- 正文含 3 个及以上 H2 时用阿拉伯编号 `## 1. 标题`，子级跟随父级（`### 2.1`）；概述类前言节不编号。
- 元信息放 YAML front matter（`status`、`updated`、`owner`），不在正文重复。**`status` 取值与 `updated` 必填由 `docs:check` 强制。**
- 结尾设不编号的「关联文档」节；索引页与执行计划豁免。
- 中文正文用全角标点；代码、命令、路径与标识符保持半角。**这条靠评审，不机检**（全角/半角混排误报率太高）。

## 3. 生命周期

新需求先补产品规格或设计，再建执行计划；实施中更新进度与决策日志；完成后记录验收与遗留风险并归档。

仍对当前决策有解释价值的历史资料标 `archived` 或 `needs-review`；已被当前真源替代、一次性且没有被现行计划引用的快照从 `docs/` 删除，靠 Git 历史回溯。

应用或插件源码旁的 `README.md`、`CHANGELOG.md`、`DEVELOPMENT.md` 只说明该模块的安装、接口或维护方式，可与代码同放；跨模块的方案、台账、验收记录和运行知识必须进 `docs/`。**`check_architecture` 的 `workspace_health_check` 会拦应用根目录里乱放的 markdown。**

一次性线上修复写进 `internal/fix-records/`，用 `YYYY-MM-DD-` + ASCII 词组命名并登记索引。

## 4. 公开站边界

- 站点内容源就是 `docs/`，`config.ts` 用 `srcExclude` 排除 `internal/**`；内部记录不上站但仍受 `docs:check` 校验。
- `guide/` 与 `develop/` 正文不要链接 `internal/`——站点读者点到 404。**`docs:check` 会拦。**
- 侧栏顺序由 `config.ts` 显式维护，不按目录名排序：阅读顺序是产品决策，不是文件系统属性。
- 四种语言：简体中文是唯一真源，`en/`、`zh-tw/`、`zh-hk/` 是镜像。译文 front matter 的 `source`/`sourceHash` 契约由 `docs:check` 强制；细则见 [多语言维护规则](../i18n/README.md)。

## 5. 生成物

生成物只能从源脚本更新，脚本内已固化「AI 不要通读」提示（见 `export_database_structure.php`、`export_api_inventory.php`）。**`check_architecture` 校验自动生成标记；`docs:check` 校验 `generated` 状态登记。**

涉及路由、数据库结构、部署方式、接口契约或用户流程的代码改动，必须同步复核相关记录；若无文档变更，在执行计划或 PR 中说明理由。

## 6. 新增分区

新增或改名顶层分区时，必须同步更新 `check_docs.mjs` 的 `requiredDirectories`／`requiredFiles`／`requiredGeneratedCatalogPaths` 与 VitePress 的 `sidebar`、`srcExclude`，否则校验会立刻失败——这是有意的：目录结构本身也是被校验的对象。
