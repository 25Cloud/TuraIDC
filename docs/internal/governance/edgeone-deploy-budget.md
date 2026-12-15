# EdgeOne 部署时长控制

> EdgeOne Pages 的构建时长有配额，用超了会触发限流（表现是「要一段时间才能恢复部署」，本次实测约一周）。本文记录各项目的构建成本与**只有发布才构建**的新策略。

## 当前策略：发布触发，兜底一次三项目

| 站点                      | 构建配置                | 输出                       | 触发               |
| ------------------------- | ----------------------- | -------------------------- | ------------------ |
| 文档站 `docs.turaidc.com` | 仓库根 `edgeone.json`   | `docs-web/.vitepress/dist` | `release` 分支变化 |
| 官网 `www.turaidc.com`    | `site-web/edgeone.json` | `site-web/dist`            | 同上               |
| 演示站 `demo.turaidc.com` | `demo/edgeone.json`     | `demo/dist`                | 同上               |

规则：**平时提交只推 `main`，不构建；打版本 tag 时由 CI（`.github/workflows/edgeone-release.yml`）把 tag 指向的提交同步到 `release` 分支，三个项目各构建一次。** 一个版本 3 次构建，而不是一整天几十次。

这样做的直接原因：三个项目此前监听同一个默认分支，**每一次 push 都各自全量构建一次**，粗算一次 push 约 4 分钟部署时长，连续推 6 个提交就是 24 分钟，足以把配额打光（v0.5.1 → v0.5.2 期间就被打光过一次）。

## 控制台要做的一次性配置

三个 EdgeOne Pages 项目各自进入 **设置 → 构建与部署**：

1. **生产分支**（自动部署的分支）从 `main` 改成 `release`；
2. 若面板提供「仅生产分支自动部署 / 关闭预览部署」，一并关掉预览分支的自动构建——预览构建同样吃配额；
3. 确认项目根目录没设错（官网项目根目录应为 `site-web/`，否则会去读仓库根那份 `edgeone.json` 而实际构建文档站，见 [官网维护指南](site-web-maintenance.md) 第 2 节）。

`release` 分支由 CI 维护，**不要手动在它上面提交**：它是 tag 的快照，`workflow_dispatch` 手动跑一次本 workflow 就会重新对齐到最新 `main`。

## 发版流程（与 release 流程合一）

```bash
# 1. 打 tag（触发 edgeone-release workflow → 推 release 分支 → 三项目构建）
git tag -a v0.5.3 -m "v0.5.3 ..." && git push origin v0.5.3
# 2. 官网 release 快照（tag 后抓取 GitHub 数据并提交）
node site-web/scripts/fetch-github.mjs && git add site-web/src/data/github.json && git commit -m "Chore: 官网同步 v0.5.3 发布数据" && git push
```

注意顺序：`fetch-github.mjs` 的提交发生在 tag 之后，**不会**进入 `release` 分支；它只影响下次发版时的官网内容——这是有意的，避免「发版后又推一次 main 触发构建」。若必须让官网快照立刻上线，跑一次 `workflow_dispatch` 把 `release` 对齐到最新 `main`（会再花 3 次构建）。

## 实测成本（本地，依赖已装）

| 项目   | 构建              | 说明                                                         |
| ------ | ----------------- | ------------------------------------------------------------ |
| 文档站 | 40 秒             | VitePress 构建四语言页面；`check_docs` 只占 0.7 秒，不是瓶颈 |
| 官网   | ~8 秒 + 自检 2 秒 | Astro 四页                                                   |
| 演示站 | 67 秒             | 三端 Vite 全量构建（默认不含 site-web）                      |

EdgeOne 侧还要叠上冷启动的依赖安装，一个版本约 4 分钟部署时长（3 个项目合计）。

## 已做的降本

- **演示站排除文档站依赖**：`demo/edgeone.json` 的安装命令加了 `--filter "!turaidc-docs-web"`。演示站根本不构建文档站，此前却把 VitePress / shiki 一整套依赖也装了一遍。已验证该 filter 只保留根与三个前端 + shared，排除 `turaidc-docs-web`。
- **触发方式从「每次 push」改为「发布触发」**：见上，这是数量级的降本，其余优化都是零头。

## 被限流时怎么办

1. **不要在限流期间反复重试构建**——重试同样计入尝试次数，恢复只会更慢；
2. 限流期间照常推 `main`（CI 与生产部署不受影响，只有官网 / 文档站 / 演示站的静态产物延后）；
3. 恢复后按发版流程跑一次 `workflow_dispatch`（或下一次打 tag）把三个项目追平；
4. 追平前改 `edgeone.json` 这类构建配置要攒批，因为配置变更本身也会触发构建（在 release 分支上则不会——配置只在推 release 时生效）。

## 怎么核对效果

看 EdgeOne 部署记录里「同一个提交被部署了几次」：新策略下每个版本提交恰好 3 次（三个项目各一次），且都发生在 `release` 分支更新之后。若 `main` 上还有构建记录，说明控制台的分支配置没改完。
