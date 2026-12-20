# SEO 收录加速插件（IndexNow）

把「内容变了」直接告诉 Bing、Yandex、Seznam 等 IndexNow 参与引擎，不必等它们按
sitemap 轮询。**只加速发现，不保证收录，对 Google 无效**（Google 不支持 IndexNow）。

## 职责边界

| 谁                               | 管什么                                                                     |
| -------------------------------- | -------------------------------------------------------------------------- |
| 核心 `SeoRenderService`          | 哪些地址可索引（`indexableUrls()`）、哪些刚变过（`recentlyChangedUrls()`） |
| 本插件                           | 什么时候推、推多少、怎么写请求、状态码怎么读                               |
| 核心 `GET /seo/indexnow-key.txt` | 钥匙文件出口，内容取自本插件配置                                           |

sitemap 与主动提交共用同一个地址真源，插件停用后 sitemap 依旧自洽。

## 目录

```text
backend/plugins/addons/seo/
├── SeoPlugin.php                  # 入口，平台只认 execute()
├── config.php                     # 元信息 + 后台配置表单 + 定时任务声明
├── lib/
│   ├── IndexNowClient.php         # 批次、同域过滤、状态码语义
│   └── SeoIndexNowScheduledTask.php  # 每小时增量提交
└── logic/
    └── SeoManager.php             # 动作分派：submit / status / key
```

## 动作

| 动作                  | 入参                                              | 说明                                                                        |
| --------------------- | ------------------------------------------------- | --------------------------------------------------------------------------- |
| `seo.indexnow.submit` | `mode=recent`（默认）/`all`，或 `urls[]`、`since` | recent 从上次提交时间起算（无记录回退 24 小时），按 `max_urls_per_run` 截断 |
| `seo.indexnow.status` | -                                                 | 是否就绪、钥匙文件地址、上次提交结果                                        |
| `seo.indexnow.key`    | -                                                 | 返回密钥与钥匙文件地址，供核心钥匙文件出口调用                              |

## 上线步骤

1. 管理端「插件管理」里扫描 → 安装 `seo`。
2. 打开插件配置，填 IndexNow 密钥（8-128 位字母数字串），保存；保持「启用主动提交」。
3. 启用插件。
4. 确认 `https://{官网域名}/indexnow-key.txt` 返回密钥本身（Nginx 需把该路径转发到
   后端 `/seo/indexnow-key.txt`，配置见 `deploy/nginx/idc.25y.cn.rewrite.conf`）。
5. 首次全量提交一次：通过管理端动作或 `PluginRuntimeRegistry::execute('addons','seo','seo.indexnow.submit', ['mode'=>'all'])`。
   之后由心跳任务每小时推增量。

## 常见状态码

| 状态      | 含义              | 处理                                                          |
| --------- | ----------------- | ------------------------------------------------------------- |
| 200 / 202 | 已接收            | 无需处理                                                      |
| 403       | 钥匙文件校验失败  | 检查密钥与 `/indexnow-key.txt` 内容是否一致、Nginx 是否已转发 |
| 422       | URL 不属于该 host | 检查 `idc.seo.site_url` 与提交地址是否同域                    |
| 429       | 提交过于频繁      | 调小 `max_urls_per_run`，或拉长提交间隔                       |

## 注意

- 提交量会计入搜索引擎的抓取配额，不要每个心跳都把全量推一遍。
- 改密钥等于换钥匙文件，旧提交记录不再关联，改完要重新全量提交一次。
