---
status: completed
updated: 2026-12-12
owner: backend
---

# 服务列表多 IP 展示

## 背景

用户反馈「系统不支持多 IP 显示」。排查后确认**数据链是通的、展示链断在列表层**：

| 环节                                     | 状态                                                                                     |
| ---------------------------------------- | ---------------------------------------------------------------------------------------- |
| 上游同步 → `provision_data.assigned_ips` | ✅ 通（`HostSyncPushReceiver` / `ProvisionService` / `ServiceStatusSyncService` 都会写） |
| 详情接口 `connection.assigned_ips`       | ✅ 通，且详情页有「查看全部 IP」弹层                                                     |
| 后台服务列表 `host_ips`                  | ✅ 通，已用 `' / '` 拼接                                                                 |
| **控制台「我的服务」列表**               | ❌ **只下发并只显示 `dedicated_ip`**                                                     |

`ServiceTransformService::buildListItem()` 的 `upstream` 只给了 `dedicated_ip`，
既没有 `assigned_ips`，前端「我的服务」的卡片和表格也只能渲染一个地址。
多 IP 实例（IPv6 段、额外 IPv4）在列表里根本看不出还有别的 IP。

生产实据：服务 #3844 这类「襄阳IPV6云」是 1 个独立 IP + 9 个附加 IPv6，
但列表接口 `upstream` 只有 5 个键（`host_id/status/status_label/dedicated_ip/os`）。

## 改动

### 后端

- `ServiceTransformService::buildListItem()` 的 `upstream` 增加 `assigned_ips`。
- 新增 `resolveAssignedIps()` 收敛上游脏数据（都来自真实数据）：
  - `assigned_ips` 可能是**逗号拼串**而不是数组（上游 `assignedips` 历史契约就是分隔字符串）；
  - 可能把**独立 IP 重复塞进附加列表**，要在列表里去掉，否则同一地址出现两次；
  - 可能带**非 IP 备注**（如 `5.6.7.8(备用，线路2)`），串进界面会变成不可复制的假 IP。
    只保留通过 `FILTER_VALIDATE_IP` 且不等于独立 IP 的值，并去重。

### 前端（`frontend-user-v4-console`）

- 「我的服务」卡片：主 IP 旁显示 `+N` 入口（N = 附加 IP 数量）。
- 卡片与表格的 IP 列都接入同一套 `resolveListIps()`：主 IP 第一、去重、丢弃空值与 `--`。
- 新增 IP 弹层：逐条列出并单独复制，主 IP 带「主 IP」标签，底部「复制全部」一行一个便于贴进脚本。
- 新增 3 个文案键 × 4 语言（`moreIpsHint` / `ipPrimaryTag` / `close`）。

## 不做

- 不改详情页：详情早就有完整 IP 列表与弹层，重复改会造成两套实现。
- 不改上游同步链路：`assigned_ips` 已经能正确落库，问题不在那一层。
- 不给列表加「每个 IP 一个按钮」：IPv6 段常有 9 个以上，列表会爆版；用 `+N` + 弹层。

## 测试

- 后端 `ClientServiceListAssignedIpsTest`（3 条）：多 IP 下发、脏数据归一（拼串 / 重复独立 IP / 非 IP 备注）、单 IP 返回空数组。
- 前端 `services-multi-ip.spec.ts`（2 条）：多 IP 实例显示 `+3` 且弹层列出 4 个可复制项、主 IP 带标识；单 IP 实例不出现 `+N` 入口。

## 进度

- [x] 后端列表项下发 `assigned_ips` 并归一化脏数据
- [x] 后端测试 3 条
- [x] 控制台卡片 `+N` 入口
- [x] 控制台表格 IP 列 `+N` 入口
- [x] IP 弹层（逐条复制 + 主 IP 标识 + 复制全部）
- [x] 四语言文案
- [x] 前端 e2e 2 条
- [x] lint / tsc / build / pint / phpstan / docs:check
- [x] 生产部署后确认多 IP 实例列表下发 `assigned_ips`（#3844 实测 9 条，控制台产物 `index-BofTdEtn.js` 已上线 `dash.25y.cn`）

## 决策日志

| 日期       | 决策                           | 理由                                                                         |
| ---------- | ------------------------------ | ---------------------------------------------------------------------------- |
| 2026-12-12 | 只补列表层，不动详情与同步     | 详情已有完整 IP 展示；同步链路已能正确落库，改它就是扩大影响面               |
| 2026-12-12 | 归一化放后端而不是前端         | 前端各端（控制台卡片、表格、后台列表）都要这份数据，规则放一处才不会各写一遍 |
| 2026-12-12 | 界面用 `+N` + 弹层，不铺开列表 | IPv6 段实例常有 9+ 个地址，铺开会把卡片撑爆                                  |
