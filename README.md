<p align="center">
  <img src="./logo.png" alt="TuraIDC Logo" width="360">
</p>

<h1 align="center">图拉云 TuraIDC 业务/财务系统</h1>

<p align="center">
  <strong>新一代 IDC / 云服务经营系统</strong> · 商品 · 订单 · 计费 · 自动开通 · 财务 · 工单 · 分销 全业务闭环
</p>

<p align="center">
  <a href="https://github.com/25Cloud/TuraIDC/releases"><img src="https://img.shields.io/github/v/release/25Cloud/TuraIDC?style=flat-square&label=Release" alt="Release"></a>
  <a href="https://github.com/25Cloud/TuraIDC/stargazers"><img src="https://img.shields.io/github/stars/25Cloud/TuraIDC?style=flat-square&label=Stars" alt="Stars"></a>
  <a href="https://github.com/25Cloud/TuraIDC/network"><img src="https://img.shields.io/github/forks/25Cloud/TuraIDC?style=flat-square&label=Forks" alt="Forks"></a>
  <a href="https://github.com/25Cloud/TuraIDC/graphs/contributors"><img src="https://img.shields.io/github/contributors/25Cloud/TuraIDC?style=flat-square&label=Contributors" alt="Contributors"></a>
  <a href="https://github.com/25Cloud/TuraIDC/issues"><img src="https://img.shields.io/github/issues/25Cloud/TuraIDC?style=flat-square&label=Issues" alt="Issues"></a>
  <a href="https://github.com/25Cloud/TuraIDC/actions/workflows/ci.yml"><img src="https://github.com/25Cloud/TuraIDC/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <br>
  <a href="./LICENSE"><img src="https://img.shields.io/badge/license-AGPL--3.0--or--later-blue?style=flat-square" alt="License"></a>
  <img src="https://img.shields.io/badge/PHP-%3E%3D8.3-777BB4?style=flat-square" alt="PHP">
  <img src="https://img.shields.io/badge/Laravel-12-FF2D20?style=flat-square" alt="Laravel">
  <img src="https://img.shields.io/badge/Vue-3-4FC08D?style=flat-square" alt="Vue">
  <a href="https://github.com/25Cloud/TuraIDC/commits/main"><img src="https://img.shields.io/github/last-commit/25Cloud/TuraIDC?style=flat-square&label=Last%20Commit" alt="Last Commit"></a>
</p>

<p align="center">
  <b>English</b> · <a href="https://docs.turaidc.com/">文档</a> · <a href="https://docs.turaidc.com/DESIGN">设计</a> · <a href="https://docs.turaidc.com/ARCHITECTURE">架构</a>
</p>

---

面向 IDC / 云服务商的业务与财务经营系统。覆盖商品管理、订单计费、自动开通、发票、充值、分销返佣、工单、通知等完整业务闭环，提供管理后台、官网门户与用户控制台三端前端，并通过可扩展插件机制对接上游供应商与第三方服务。

## ✨ 核心能力

| 领域          | 能力                                                                   |
| ------------- | ---------------------------------------------------------------------- |
| 🛒 商品与计费 | 产品分组、产品配置项、多计费周期（月付/季付/年付）、自动续费、库存管理 |
| 📦 订单与开通 | 下单、支付回调、自动开通（对接上游供应商）、失败重试、自动挂起/释放    |
| 💰 财务       | 余额账户、充值、发票、退款、对账、账务流水与明细                       |
| 👤 用户体系   | 注册登录、实名认证（可选）、会员等级、分销与返佣、推广提现             |
| 🎫 工单系统   | 部门分配、工单回复、超时自动关闭                                       |
| 🔔 通知       | 站内信、邮件、短信（模板可配置）                                       |
| ⚙️ 自动化     | 调度任务、心跳监控、定时对账、日志归档                                 |
| 🔌 插件机制   | 供应商适配、支付网关、短信、验证码、邮件均以插件形式接入               |

## 🔗 智简魔方财务（ZJMF Finance）双向兼容

- **对接智简魔方财务系统**：作为上游供应商接入，商品目录、库存、开通、续费、网络/安全操作等通过官方 API 完整适配。
- **支持被智简魔方财务系统原生对接（实验）**：通过内置 ZJMF Bridge 插件，为存量智简魔方财务系统提供兼容 API 与签名校验，让旧生态无缝迁移，降低替换成本。
- **从智简魔方财务系统迁移**：老站业务数据（产品/用户/订单/上游/实名）完整迁移教程见 [从智简魔方财务系统迁移](https://docs.turaidc.com/references/database/migrate-from-zjmf-finance)。

## ❌ 我们没有

部分同类商业系统的常见问题，在本项目中刻意避免：

- **没有零元购金额篡改漏洞**：订单、续费金额一律由服务端按规则重算，客户端参数（如计费乘数）无法将应付金额改为零或负值。
- **没有对接上游不鉴权漏洞**：上游凭据仅由服务端持有，客户端与匿名请求无法获得原始上游令牌（JWT），所有上游调用经过鉴权与代理。
- **没有文件任意上传**：上传接口强制认证，并校验类型、大小与配额，拒绝匿名大文件上传与内存放大。
- **没有功能锁定也没有后门**：完整开源（AGPL-3.0-or-later），无授权校验、无功能阉割、无隐藏远程控制，代码可审计、可自行部署；闭源场景的商业许可是可选的合规授权，不解锁任何功能。
- **没有跨租户越权**：资源查询与操作一律绑定当前用户所有权，越权访问统一返回 403/404。
- **没有支付回调重放**：网关回调幂等 + 交易号唯一约束，同一笔交易只入账、只履约一次。
- **没有常见注入与伪造**：SQL 参数化查询、不可信代理头不参与 IP 判定、Cookie 带安全属性并启用 CSRF 防护。

## ✅ 我们有

- **服务端权威计算**：金额、库存、优惠券、续费全部服务端重算并加锁，防止并发与篡改。
- **完整审计日志**：关键资金、订单、后台操作留痕，支持导出与归档。
- **登录风控**：账号 + IP 级软锁定、验证码目标维度限流、多入口统一校验。
- **插件化架构**：供应商、支付、短信、验证码、实名、邮件均以插件接入，边界清晰、可替换。
- **自动化兜底**：调度任务、心跳监控、定时对账、失败重试与自动挂起/释放。
- **开源可审计**：AGPL-3.0-or-later 免费使用，社区可自行审查、修复与二次开发；不愿承担 AGPL 义务的组织可选商业授权（200 元/年）。

## 🏗️ 架构总览

```mermaid
flowchart TB
    subgraph Frontend["前端三端（Vue 3 + Vite）"]
        A[管理后台<br/>admin-v3]
        B[官网门户<br/>user-v3-www]
        C[用户控制台<br/>user-v4-console]
    end

    subgraph Backend["Laravel 12 后端（REST API）"]
        D[API 层<br/>V1 / V2]
        E[业务服务层<br/>订单 / 财务 / 开通 / 工单]
        F[插件引擎<br/>供应商 / 支付 / 短信 / 验证码 / 邮件]
        G[调度与队列<br/>Queue / Schedule]
    end

    subgraph Data["数据层"]
        H[(MySQL 8)]
        I[(Redis 6+)]
    end

    Frontend -->|HTTPS| D
    D --> E
    E --> F
    E --> G
    E --> H
    G --> H
    F --> H
    F --> I
    G --> I

    subgraph Upstream["上游生态（插件）"]
        J[智简魔方]
        K[KangHostx]
        L[易支付]
        M[……]
    end

    F <--> Upstream
```

## 🧩 技术栈

| 端         | 技术                                                                 |
| ---------- | -------------------------------------------------------------------- |
| 后端       | Laravel 12（PHP 8.3+）、Sanctum、MySQL 8.0+（最低兼容 5.7.8）、Redis |
| 管理后台   | Vue 3 + TypeScript + TDesign Vue Next + Vite                         |
| 官网门户   | Vue 3 + JavaScript + Element Plus + Vite                             |
| 用户控制台 | Vue 3 + TypeScript + TDesign Vue Next + Vite                         |
| 共享包     | shared（跨端会话、HTTP、状态、组件）                                 |

## 🤝 生态与合作伙伴

系统通过插件机制对接的成熟服务商生态：

| 类别       | 已适配                                         |
| ---------- | ---------------------------------------------- |
| 上游供应商 | 智简魔方财务（ZJMF）、KangHostx                |
| 支付网关   | 支付宝（AliPay）、易支付（EPay）               |
| 短信服务   | 阿里云短信（Aliyun）、Stay33                   |
| 验证码     | 极验（Geetest）、Vaptcha、Corptcha             |
| 实名认证   | 百度人脸（BaiduFace）、LeafFace、Smapi、Stay33 |
| 邮件       | SMTP、多 SMTP 轮询（MultiSmtpRoundRobin）      |
| 桥接扩展   | ZJMF Bridge（存量智简魔方数据兼容）            |

## 🤝 Trusted Partners

<p align="center">
  <em>No particular order</em>
</p>

<p align="center">
  <a href="https://www.7inet.moe/" target="_blank">
    <img src="./docs/images/7inet.svg" alt="7iNet" height="80" />
  </a><!--
  --><a href="https://www.starvm.cn/" target="_blank">
    <img src="./docs/images/starvm.png" alt="StarVM 星空云" height="80" />
  </a><!--
  --><a href="https://idc.25y.cn/" target="_blank">
    <img src="./docs/images/turaidc.png" alt="二五云" height="80" />
  </a><!--
  --><a href="https://www.idcxl.cn/" target="_blank">
    <img src="https://image.mefrp-tpca.yealqp.cn/images/new_logo.webp" alt="仙林云" height="80" />
  </a><!--
  --><a href="https://cloud.shanshui.site/" target="_blank">
    <img src="./docs/images/shanshui.png" alt="山水画路" height="80" />
  </a>
</p>

## 💬 开发交流

欢迎加入 TuraIDC 开发交流 QQ 群 **1105174267**，讨论产品、架构、插件开发与部署运维。

<p align="center">
  <a href="https://qm.qq.com/q/Doa31p5M30" target="_blank">点击链接加入群聊【TuraIDC 业务财务系统】</a>
  <br>
  <img src="./docs/images/qrcode_1787147945469.jpg" alt="TuraIDC 开发交流 QQ 群二维码" width="220">
</p>

## 🗺️ Roadmap

当前版本进行中的工作（详见 `docs/internal/execution-plans/active/`）：

- 后端专家团审查修复计划（认证、财务、并发安全域）收尾
- 定时任务体系重构方案
- 日志归档系统可靠性重构方案
- 数据库专家团审查修复计划
- 调度 VNC 上游开通续费插件审查修复
- 报表中心方案
- 日志检索与归档协同
- 短信验证码链路完善
- 告警通道接入（待产品/运维确认渠道）

## 📊 项目热度

<a href="https://www.star-history.com/?repos=25Cloud%2FTuraIDC&type=date&legend=top-left">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/chart?repos=25Cloud/TuraIDC&type=date&theme=dark&legend=top-left&sealed_token=DLZeeKcw05mIrh2HqJHHcah_CJlwXqq0_AW-LpSPtWsFoVE6Px46XG3BoaMrvOmP-N-Pcp22-B-fQna7PXyJum3iYhdzpsJD0xsfA7tCvxXDdFS3-MSOeg" />
    <source media="(prefers-color-scheme: light)" srcset="https://api.star-history.com/chart?repos=25Cloud/TuraIDC&type=date&legend=top-left&sealed_token=DLZeeKcw05mIrh2HqJHHcah_CJlwXqq0_AW-LpSPtWsFoVE6Px46XG3BoaMrvOmP-N-Pcp22-B-fQna7PXyJum3iYhdzpsJD0xsfA7tCvxXDdFS3-MSOeg" />
    <img alt="Star History Chart" src="https://api.star-history.com/chart?repos=25Cloud/TuraIDC&type=date&legend=top-left&sealed_token=DLZeeKcw05mIrh2HqJHHcah_CJlwXqq0_AW-LpSPtWsFoVE6Px46XG3BoaMrvOmP-N-Pcp22-B-fQna7PXyJum3iYhdzpsJD0xsfA7tCvxXDdFS3-MSOeg" />
  </picture>
</a>

## 🧑‍💻 贡献者

[![Contributors](https://contrib.rocks/image?repo=25Cloud/TuraIDC)](https://github.com/25Cloud/TuraIDC/graphs/contributors)

## 📚 文档

- [部署指南](docs/guide/deploy/generic.md) · [运维与调度](docs/guide/deploy/scheduling.md)
- [开源与商业许可](docs/guide/licensing.md)：AGPL 强制义务、商业授权适用场景与获取方式
- [贡献指南](docs/develop/contributing.md) · [贡献者许可协议（CLA）](CLA.md)
- [商业许可（草案）](LICENSE-COMMERCIAL.md)
- [安全政策](SECURITY.md) · [行为准则](CODE_OF_CONDUCT.md)
- [文档官网维护指南](docs/internal/governance/docs-web-maintenance.md) · [变更记录](docs/internal/changelog.md)

## 📄 开源许可（双许可）

本项目采用 **AGPL-3.0-or-later + 商业许可** 的双许可模式，仓库地址：<https://github.com/25Cloud/TuraIDC>。

### 免费使用：AGPL-3.0-or-later

任何个人、组织、小企业可根据 [GNU Affero General Public License v3.0 或更高版本（AGPL-3.0-or-later）](LICENSE) **免费使用**本项目（含商业经营），但需承担 AGPL 强制开源义务：

- **修改需上线开源**：修改版通过网络向用户提供服务时，必须向这些用户提供完整源码（AGPL 第 13 条，包含自己的改动）；禁止「只部署不开源」、「内部使用」、「私有化交付」等行为。
- **不得闭源再分发**：二开后的对外服务同样受 AGPL 约束；需要闭源商用需取得[商业授权](LICENSE-COMMERCIAL.md)，您不得自行删除许可证与版权声明。
- **保留署名与许可**：不得删除 `LICENSE`、文件头版权声明、前端页脚/侧栏的版权与仓库链接，也不得把 TuraIDC 品牌包装成自研产品对外宣传。
- **依赖文件需合规**：引入新依赖前确认其许可证与 AGPL 兼容，并在改动说明里注明引入的依赖文件。
- **通用改进优先回流上游**：修 bug、做兼容、补文档请 Pull Request 到本仓库，而非长期维护私有分支。
- 获取源码：使用 `git clone https://github.com/25Cloud/TuraIDC.git`、下载 [Release 源码包](https://github.com/25Cloud/TuraIDC/releases)，或见[开源与商业许可](https://docs.turaidc.com/guide/licensing)。未修改的部署只需在站点保留官方仓库的入口（官网页脚「开源仓库」与 `/open-source` 页面即为此提供）。

### 商业使用：闭源使用的可选授权

面向不能公开源码的**敏感企业**（政企、金融、医疗等）、私有化交付与闭源二次开发场景，可购买[商业许可证（草案）](LICENSE-COMMERCIAL.md)：

- **200 元/年**，按「每个组织每个生产部署」计（多部署、OEM、白牌等可协商，具体以订单为准）；
- 授权范围内**可闭源使用、修改后不公开**，**免除 AGPL 第 13 条**网络源码提供义务；
- **不含商标授权**，不得转售、白牌或再分发源码；
- **不提供额外功能**：商业版与开源版源码相同，付费只会解决闭源使用的许可问题；
- 取得方式：在 [Issues](https://github.com/25Cloud/TuraIDC/issues) 提交「商业授权申请」，或邮件 `contact@turaidc.com`。

> ⚠️ 商业许可与 CLA 均为工程侧草案，正式对外签署前需经法务或专业律师复核。

### 贡献与规范

- 提交贡献前请签署[贡献者许可协议（CLA）](CLA.md)：个人在 PR 评论声明、组织邮件签署。CLA 明确授予项目方版权与专利许可，并**允许项目方以 AGPL-3.0-or-later 与商业许可双许可分发**——没有这条再许可授权，商业许可模式不成立。
- 参与社区请遵守[行为准则](CODE_OF_CONDUCT.md)；发现安全漏洞请按[安全政策](SECURITY.md)私下报告，**不要公开提交细节**。
- 本站官网提供「开源仓库」与「开源版本」入口，任何用户都能获取完整源码与部署文档。

> 说明：本项目管理后台与控制台基于 [TDesign Vue Next Starter](https://github.com/Tencent/tdesign-vue-next-starter) 构建；TuraIDC 自有代码采用 AGPL-3.0-or-later，TDesign 原始代码及其许可声明继续采用 MIT，详见各子目录的 `LICENSE`。
