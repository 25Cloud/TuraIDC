---
status: completed
updated: 2026-12-29
owner: backend-platform
---

# 实例主机名与连接地址分离修复

## 背景

生产服务 `3797` 的 `services.domain` 与 `provision_data.requested_host` 均为 `srv056469099`，但管理端主机名显示成 IP `202.189.15.67`，`provision_data.hostname` 也被写成该 IP。

根因是连接快照的 `hostname` 语义为「客户实际连接地址」，独立 IP 实例按设计取 `dedicated_ip`；`PluginBindingResolver::serviceProvisionProjection()` 把它当作通用 `hostname` 回灌，状态同步等「读投影再保存」路径又把 IP 写进 `provision_data.hostname`。上游 `domain` / `dedicatedip` 本身映射正确。

## 修复

- 连接快照的 `hostname` 不再进入通用投影，只保留 `connection_cached_hostname`、`requested_host`、`dedicated_ip` 等字段。
- 保存与投影路径增加历史脏值清理：仅当顶层 `hostname` 是 IP/等于 `dedicated_ip` 且与 `requested_host` 不同时移除；`requested_host` 本身为 IP 时不误删。
- 管理端头部与概览「主机名」改为展示 `detail.domain`，连接地址仍展示独立 IP/NAT 地址；补充主文件名与连接地址分离的 E2E。
- 一次性清理生产 `provision_data.hostname` 污染 282 条；保留 `domain`、`requested_host`、`dedicated_ip`、`connection_cached_hostname`。

## 进度

- [x] 定位连接快照 `hostname` 投影为通用主机名导致回灌。
- [x] 修复投影与保存路径，补后端回归测试。
- [x] 管理端主机名改读实例 `domain`，补 E2E。
- [x] 清理生产 282 条历史脏值，部署并验收。

## 验证与发布

- 后端定向回归 26 项 / 150 assertions 通过；Pint、PHPStan 通过。
- 生产 `vue-tsc --noEmit`、ESLint、管理端 Vite 生产构建通过；Playwright 因服务器缺少 headless shell 未实际执行。
- 代码提交 `4be37657`、`46e75dfc`，已推送并部署生产；四个业务域名 200，PHP-FPM 正常，部署后无新增相关错误。
- 变更前生产备份：`/root/turaidc-tura_25y-before-reenable-mw-20261229.sql.gz`，SHA-256 `69dadd38d15426fb9ca973626b29d6567f9e8dbe07ced0b7cf8f685173befc60`。

## 决策日志

| 日期       | 决策                                                         | 原因                                                         |
| ---------- | ------------------------------------------------------------ | ------------------------------------------------------------ |
| 2026-12-29 | 保留连接地址 IP 优先口径，只修复实例主机名数据字段和展示。   | 独立 IP 是客户实际 SSH 地址，不能改回实例号，避免连接信息回归。 |
| 2026-12-29 | 仅清理与 `requested_host` 不同的 IP `hostname`，不改 domain。 | 最小化历史数据风险，`requested_host` 本身允许是 IP。           |
