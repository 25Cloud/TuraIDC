---
status: completed
updated: 2026-12-04
owner: frontend
---

# 三端质量深化批次（无障碍 / 性能 / 构建 / 备份）

## 背景

官网 20 轮修复战役（39 项发现收敛、axe 归零、a11y 满分）完成后，继续对**管理端（admin.25y.cn）与控制台（dash.25y.cn）**补做此前从未覆盖的质量面：无障碍工具化审计、构建配置重复维护、移动端性能主导项、生产备份可恢复性、以及 CI 稳定性与回归守卫。

## 进度

全部条目已完成（2026-11-30 ~ 2026-12-04），验证证据见各章节与 docs/develop/pitfalls.md 4.4–4.7。

## 范围与验收

- [x] **console 全站三端走查**：93 页次渲染、5 项缺陷修复（768px 断点口径对齐、监控 tab 标题破版、二维码裂图兜底、VNC 能力禁用、面包屑文案），0 残留测试账号。
- [x] **admin 全站三端走查**：65 路由 × 三端 195 次渲染，5 项修复（媒体库缺失占位、工单历史 HTML 转义解码、标签页标题、面包屑首项、窄屏表格策略）。
- [x] **无障碍两轮审计与修复**：console/admin 共 30+ 页 × 双视口 + 78 个含交互态用例；品牌色/对比度/placeholder 三层令牌修复，color-contrast 200+ → 0（生产复扫 20 次全 0）；TDesign 内部结构问题登记偏差并提上游 issue（#7135 Table、#7136 Menu、#7137 InputNumber/Textarea）。
- [x] **性能**：官网移动端 Lighthouse 50 → 69（语言包按需 -52KB gzip，FCP/LCP 3.7s→2.0s）、桌面 93；nginx 静态资源 TTL 12h → 30d；TTFB 根因定位为 HTML 每次回源泉州（no-cache + Set-Cookie），优化建议已交付（LeCDN 控制台侧待决策）。
- [x] **admin/console 首屏瘦身（第二批，2026-12-05）**：移动端 Lighthouse admin 61-63 → **91**、console 65-71 → **94**，FCP 5.6s → 2.6s / 4.7s → 2.3s。四组动作：语言包按需（admin -200KB / console -87KB gzip，同 www 手法）、TDesign 图标本地化（去掉 `tdesign.gtimg.com` 202KB 第三方脚本与 CSP 白名单项）、自写色阶替换 tvision-color（`shared/color/gradation.ts`，HCT + CIEDE2000，920 样本 0 差异，甩掉 core-js-pure 358 模块）、console 公告 markdown 渲染后移（-56KB）。首屏 gzip：admin 848 → **515KB**、console 679 → **445KB**。视觉回归由 `shared/scripts/visual-diff.mjs` 守住（58 张基线，改动前后逐页对比）。
- [x] **键盘与深色模式审计**：K1 关闭态设置抽屉抢焦点、K2 Esc 后焦点丢失（0/12 → 12/12）、K3 表格焦点不可见；深色模式 5 类对比度（白字压实底品牌色 3.10、状态标签 4.21 等）全修，12 页深色 color-contrast 归零。
- [x] **构建**：三端静态资源分类与预压缩统一到 `shared/vite/buildAssets.mjs`（采纳 PR #81 内容，-317/+64 行），清理三个确认无引用的遗留文件；体积预算守卫入 CI（`shared/scripts/check-bundle-budget.mjs`）。
- [x] **备份**：恢复演练 dry-run 成功（最新 .sql.gz 导入隔离库 39 秒 / 89 表 / 业务抽样一致）；异地副本拉回本机；数据库保留期 96 → 672 份（48h → 14 天）；新增 media/uploads 每日备份任务（14 份滚动）。
- [x] **CI 稳定性**：三类假红根治（多 worker 抢时序 → admin 降 1 worker + 等待放宽；Node `navigator.language` 导致单测基线漂移 → 显式切语言；lock 与 package.json 不同步 → 加依赖必带 lock），踩坑写入 `docs/develop/pitfalls.md` 4.4–4.7。

## 实施步骤

1. 走查取证（子代理舰队，三端独立）→ 缺陷清单按「阻断/显著/轻微」排序。
2. 每批修复后在本地跑构建 + 三端 e2e + 截图复验，CI 双绿后部署生产。
3. 无障碍采取「令牌层优先」策略：先修 3 个共享令牌（品牌色阶、placeholder 承载正文、浅色状态标签），再修页面写法，最后才动组件结构。
4. 备份改动先在隔离库演练，确认可恢复后再调整生产保留策略。

## 风险与回滚

- 品牌色/状态色加深一档属全站视觉变化（浅底彩字风格保留），已逐页截图确认无布局破坏；如需回退，改 `frontend-{admin-v3,user-v4-console}/src/utils/color.ts` 与 `theme.css` 的令牌即可。
- 数据库保留期调整只改备份份数（`crontab` 表 `save` 字段），原值 96 已备份至 `/root/crontab.db.bak-20261204-0015`。
- media 备份为纯新增（独立脚本 + 系统 cron），不影响现有备份链路。

## 决策日志

1. 无障碍修「令牌层优先」而不是逐页改 CSS：console/admin 的违规主体是品牌色阶、placeholder 色与浅色状态标签三个共享令牌，改令牌一次清 200+ 节点；逐页修则是几百处。
2. 构建模块采纳 PR #81 的思路但以 main 为基线手工合并（而非 rebase 旧分支）：main 期间已推进语言包按需与 define 摇除等改动，rebase 会把旧基线带回来。
3. admin e2e 降到 1 worker：4 核 runner 上多 worker 抢时序导致「本地 1 秒过、CI 三次重试全红」，稳定性优先于那 1~2 分钟墙钟。
4. 备份保留期 96 → 672 份（14 天）：磁盘余量 65G，14 天约 15G，可接受；原配置留档待回滚。

## 待站长决策

- HTML 短 TTL 缓存（30–60s）：需同时改 LeCDN 缓存规则与 Laravel 游客页 Set-Cookie 策略，是移动端 TTFB 的最大杠杆。
- 异地/云备份：当前所有备份仍在同一台服务器同一块盘，建议接对象存储（宝塔云存储插件或 rclone）。
