---
status: active
updated: 2026-12-10
owner: backend + frontend-user-v4-console + frontend-admin-v3
---

# 第三方登录插件（彩虹聚合登录）与 GorixPay 说明提示

## 背景

两项独立需求：

1. **GorixPay 说明提示**：易支付插件已同时适配彩虹易支付与 GorixPay，但
   `plugins/gateways/epay/config.php` 的配置说明只写了「两者协议一致」，没告诉不了解的站长
   GorixPay 是什么。补一条带链接的提示，链接指向 <https://github.com/Wu-jiyan/GorixPay/>。
2. **第三方登录**：新增「彩虹聚合登录」第三方登录插件，支持 QQ / 微信 / 支付宝 / 微博 /
   抖音 / 华为 / 谷歌 / 微软 / 钉钉 / Gitee / GitHub 共 11 种渠道。

## 协议事实（据 <https://ju.zixiyun.cn/doc.php>）

彩虹聚合登录是 OAuth2.0 的**中转代理**，本站不直连各平台：

- 取跳转地址：`connect.php?act=login&appid=&appkey=&type=&redirect_uri=`
  → 返回 `{code:0, url, type}`（微信/支付宝另返回 `qrcode` 扫码地址）。
- 用户授权后回跳 `redirect_uri?type=xx&code=xxxx`。
- 换用户信息：`connect.php?act=callback&appid=&appkey=&type=&code=`
  → 返回 `{code:0, social_uid, access_token, nickname, faceimg, gender, location, ip}`。
  注意 **`code=2` 表示「未完成登录」**，不是失败也不是成功，必须单独处理。
- 复查：`connect.php?act=query&appid=&appkey=&type=&social_uid=`。

`social_uid` 是识别用户唯一性的字段（**不是** nickname 或 faceimg）。

## 关键约束与决策

### 决策 1：新增插件域 `social`，不复用现有域

现有 `PluginDomain` 是白名单（payment/verification/captcha/mail/sms/upstream/addons），
每个域有固定的 driver 抽象（`PaymentGatewayInterface`、`PluginCaptchaDriver` 等）。
第三方登录的抽象（`login()` / `callback()` / `bind()`）与既有六类都不同，
硬塞进某一域会让那个域的语义失真。新增 `social` 域，目录 `plugins/social/`。

### 决策 2：账号体系用独立绑定表，不给 users 加渠道列

11 个渠道 × (uid/token/nickname/avatar) 若平铺到 `users` 会加 40+ 列且不可扩展。
新建 `user_social_bindings`：`user_id` + `provider`（如 `rainbow`）+`channel`（如 `qq`）+`social_uid` + `nickname` + `avatar` + 时间戳，唯一键 `(provider, channel, social_uid)`。

**绝不允许只凭 social_uid 就直接登录已存在账号**：必须校验绑定关系。
否则彩虹登录服务泄露或被伪造时，任何人都能凭一个 social_uid 登入任意账号。

### 决策 3：新用户由第三方登录创建时，必须补可联系的身份信息

本系统 `users` 以 email/phone 为登录标识，第三方登录拿不到邮箱/手机号。
直接建无邮箱无手机的空账号会让用户之后无法用密码登录、也收不到任何通知。
因此首次通过第三方登录时要求补填邮箱或手机号并验证（复用现有 `VerificationCodeService`），
或仅允许已登录用户「绑定」而不开放「注册」。

### 决策 4：图标一律用图标库或官方 SVG，不手绘

- 首选 `simple-icons`（CC0-1.0，官方品牌 SVG，3477 个图标）。
  已核对可用：`qq`、`wechat`、`alipay`、`sinaweibo`、`tiktok`、`huawei`、`google`、`gitee`、`github`。
- `simple-icons` 缺微软与钉钉：微软用 `tdesign-icons-vue-next` 的 `logo-windows`；
  钉钉用官方 SVG（simple-icons 已移除该商标）。
- 微信在 simple-icons 是 `wechat`，TDesign 是 `logo-wechat-stroke`，二选一不混用。

## 范围与验收

### 第一批：GorixPay 说明提示（小）

- [ ] `plugins/gateways/epay/config.php` 的 `epay_notice` 补充 GorixPay 是什么、与易支付的关系，
      附 <https://github.com/Wu-jiyan/GorixPay/> 链接。
- [ ] 插件 `version` 提一位。配置项结构不变，不需要迁移。

### 第二批：彩虹聚合登录插件后端

- [ ] `PluginDomain` 新增 `SOCIAL`（目录 `social`），并明确它**不是**单启用域（允许多渠道共存）。
- [ ] `plugins/social/rainbow/`：`config.php` + `RainbowPlugin.php` + `lib/RainbowClient.php`。
      `RainbowClient` 封装 `act=login` / `act=callback` / `act=query`，含超时、错误码映射
      （`code=2` 单列为「未完成登录」）。
- [ ] `database/migrations/*_create_user_social_bindings.php`：只新增表，不动既有表。
- [ ] `app/Services/Auth/SocialLoginService.php`：取地址、换信息、绑定、解绑、按绑定登录。
      所有入口走 `SocialLoginService`，控制器保持薄层。
- [ ] 客户端路由（`routes/v2-client.php`）：
      `GET /auth/social/providers`（列出已启用渠道，供登录页渲染）、
      `GET /auth/social/{channel}/redirect`（拿跳转地址，带 state 防 CSRF）、
      `GET /auth/social/{channel}/callback`（回调，校验 state 后绑定或登录）。
      全部挂 throttle；`state` 一次性、存缓存、限定 TTL。
- [ ] 开放平台凭据（appid/appkey）走 `PluginConfigRepository`，`appkey` 标 `secret: true`，
      保存后不明文回显。**密钥缺省即拒绝**：appid 或 appkey 为空时拒绝发起登录。
- [ ] 后台：`integration-plugins` 列表能看到 social 域插件并按既有机制启用/配置。

### 第三批：前端

- [ ] `frontend-user-v4-console` 登录页加第三方登录区：按 `providers` 接口返回渲染按钮，
      图标按决策 4，未启用任何渠道时整块不渲染。
- [ ] 回调落点页：处理「首次登录需绑定已有账号 / 补身份信息」与新用户注册两条路径。
- [ ] 个人中心加「第三方账号」绑定/解绑页。
- [ ] 不混用 UI 框架（console 用 TDesign）。

### 第四批：测试与文档

- [ ] 后端：`RainbowClient` 的协议解析（含 `code=2`）、state 校验、绑定唯一性、
      「无绑定不得登录既有账号」的负向用例。
- [ ] 前端 e2e：登录页按 providers 渲染、未启用时不渲染、图标存在。
- [ ] 文档：`docs/develop/plugins/` 补 social 域说明；API 清单按生成脚本更新。

## 非目标

- 不做各平台直连 OAuth（一律走彩虹聚合登录中转）。
- 不引入 `laravel/socialite`（协议是彩虹自有中转，Socialite 的 driver 模型对不上）。
- 不改既有 `users` 表的登录字段语义。

## 进度

- [x] 勘察：确认后端无任何 OAuth/Socialite 代码，第三方登录是全新能力。
- [x] 勘察：确认插件域为白名单枚举，新增域需改 `PluginDomain`。
- [x] 勘察：核对图标可用性（simple-icons CC0-1.0 + TDesign logo 集）。
- [x] 第一批 GorixPay 提示
- [x] 第二批 后端插件
- [x] 第三批 前端
- [x] 第四批 测试与文档
- [x] 已合并 PR #106，已部署生产（migrate + pnpm install + 两端构建）

## 实现期间发现的三个非显然问题

1. **PHPStan 看不到插件类**：插件命名空间不在 composer autoload 里，控制器直接
   `use TuraIDC\Plugins\Social\Rainbow\RainbowPlugin` 会让 CI 静态分析报一片
   unknown class。正解是新增 `SocialLoginProvider` 契约 + `SocialLoginPluginResolver`，
   控制器只依赖接口、插件在运行时按 domain/slug 解析——与既有插件域做法一致。
2. **`db:audit-foreign-keys` 要求所有 `*_id` 字段被分类**：新增
   `user_social_bindings.user_id` 必须登记到
   `DatabaseEngineeringService::logicalForeignKeyTargets()`，否则
   `DatabaseEngineeringCommandTest` 会红。
3. **Pint 与 commitlint 两道门**：Pint 只管 PHP 风格（CI 有独立 step），
   commitlint 正文单行限 100 字符，中文描述容易超。

## 部署注意

- 需跑 `php artisan migrate`（新增 `user_social_bindings` 表，不改既有表）。
- 生产需 `pnpm install --frozen-lockfile`（新增依赖 `simple-icons`），
  否则 `vue-tsc` 报 `Cannot find module 'simple-icons'`。
- 插件字段：`integration_plugins` 的必填项是 `plugin_key` 而非 `slug`，
  测试里手动造登记行要带上它（或直接用 `PluginInstaller::install()`）。

## 决策日志

| 日期       | 决策                                                                  | 理由                                                                                |
| ---------- | --------------------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| 2026-12-10 | 新增插件域 `social`，不塞进既有域                                     | 登录/绑定抽象与既有六类驱动语义不同，硬塞会让域语义失真                             |
| 2026-12-10 | 独立 `user_social_bindings` 表，不给 users 加渠道列                   | 11 渠道 × 4 字段会加 40+ 列且每加渠道都要迁移                                       |
| 2026-12-10 | 只认 `(provider, channel, social_uid)` 绑定关系，不凭 social_uid 直登 | 否则彩虹服务泄露或伪造回调即可登入任意账号                                          |
| 2026-12-10 | 图标用 simple-icons（CC0-1.0）+ TDesign logo 集，缺的用官方 SVG       | 用户明确要求用图标库或官方 SVG，不手绘；CC0 与 AGPL 无冲突                          |
| 2026-12-10 | 不引入 laravel/socialite                                              | 彩虹是自有中转协议（act=login/callback/query），与 Socialite 的 provider 模型对不上 |
