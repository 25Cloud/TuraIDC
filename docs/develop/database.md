# 当前数据库结构说明

> **AI 不要通读本文件**：这是实库结构的全量快照（约 290KB / 3600+ 行），通读会把上下文窗口吃掉大半，
> 而其中真正与当前任务相关的通常只有一两张表。
>
> 需要表结构时，按性价比从高到低选：
>
> 1. 直接查实库 `information_schema` 取那几张表（最快、最准，永远是当前状态）；
> 2. 读下方「1.1 表清单」定位表名，再按 `grep` 或编辑器跳转到对应小节；
> 3. 现生成现查：`php backend/scripts/export_database_structure.php`（会重刷本文件）。
>
> 只有需要「整体评估结构规模 / 约束总量」时才值得看汇总数字。

- 文档性质：参考资料 / 实库结构快照
- 生成时间：`2026-12-27 18:10:24 +08:00`
- 数据来源：Laravel 默认连接 `mysql` 直连 MySQL `information_schema` 与业务库 `idc_test`
- 数据库：`idc_test`
- MySQL 版本：`5.7.26`
- 当前表数量：`91`
- 字段数量：`1285`
- 索引数量：`411`
- 外键约束数量：`103`
- CHECK 约束数量：`0`
- 说明：
  - 本文只导出表结构元数据，不包含任何业务行数据。
  - 行数来自 `information_schema.TABLES.TABLE_ROWS`，InnoDB 下仅作估算。
  - 字段、索引、外键与约束均来自当前实库，不以迁移文件或历史快照推断。
  - 需要更新时在项目根目录执行：`php backend/scripts/export_database_structure.php`。

> **自动生成**：请优先通过脚本重刷本文档，避免手工维护结构信息产生漂移。

## 1. 结构概览

### 1.1 表清单

| 表名                              | 类型       | 引擎   | 估算行数 | 数据大小 | 索引大小 |    自增值 | 排序规则           | 表注释                                                                       |
| --------------------------------- | ---------- | ------ | -------: | -------: | -------: | --------: | ------------------ | ---------------------------------------------------------------------------- |
| `account_transactions`            | BASE TABLE | InnoDB |       52 |    16 KB |    96 KB |     1,883 | utf8mb4_unicode_ci | 账户流水表，记录现金账户、授信账户、推荐奖励账户的每一次余额变化             |
| `activity_logs`                   | BASE TABLE | InnoDB |      912 |   496 KB |   208 KB | 1,039,321 | utf8mb4_unicode_ci | —                                                                            |
| `admin_users`                     | BASE TABLE | InnoDB |      416 |   112 KB |   112 KB |       900 | utf8mb4_unicode_ci | —                                                                            |
| `admin_user_roles`                | BASE TABLE | InnoDB |       14 |    16 KB |    32 KB |       224 | utf8mb4_unicode_ci | —                                                                            |
| `agent_applications`              | BASE TABLE | InnoDB |        0 |    16 KB |    32 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `agent_groups`                    | BASE TABLE | InnoDB |        0 |    16 KB |    16 KB |        22 | utf8mb4_unicode_ci | —                                                                            |
| `agent_group_discounts`           | BASE TABLE | InnoDB |        0 |    16 KB |    32 KB |         3 | utf8mb4_unicode_ci | —                                                                            |
| `ai_conversations`                | BASE TABLE | MyISAM |        0 |      0 B |     1 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `ai_messages`                     | BASE TABLE | MyISAM |        0 |      0 B |     1 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `ai_tool_invocations`             | BASE TABLE | MyISAM |        0 |      0 B |     2 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `ai_usage_daily`                  | BASE TABLE | MyISAM |        0 |      0 B |     1 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `api_keys`                        | BASE TABLE | InnoDB |        0 |    16 KB |    48 KB |       306 | utf8mb4_unicode_ci | —                                                                            |
| `api_key_usage_logs`              | BASE TABLE | InnoDB |        0 |    16 KB |    64 KB |    15,890 | utf8mb4_unicode_ci | —                                                                            |
| `archive_audit_logs`              | BASE TABLE | InnoDB |        0 |    16 KB |    32 KB |         3 | utf8mb4_unicode_ci | —                                                                            |
| `automation_logs`                 | BASE TABLE | InnoDB |      282 |    96 KB |    80 KB |       296 | utf8mb4_unicode_ci | —                                                                            |
| `auto_refund_applications`        | BASE TABLE | InnoDB |        0 |    16 KB |   112 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `auto_refund_product_rules`       | BASE TABLE | InnoDB |        0 |    16 KB |    32 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `content_articles`                | BASE TABLE | InnoDB |        8 |    16 KB |    96 KB |        55 | utf8mb4_unicode_ci | —                                                                            |
| `content_categories`              | BASE TABLE | InnoDB |        6 |    16 KB |    48 KB |        22 | utf8mb4_unicode_ci | —                                                                            |
| `coupons`                         | BASE TABLE | InnoDB |       74 |    16 KB |    48 KB |       213 | utf8mb4_unicode_ci | —                                                                            |
| `coupon_campaigns`                | BASE TABLE | InnoDB |        9 |    16 KB |    48 KB |        26 | utf8mb4_unicode_ci | —                                                                            |
| `customer_groups`                 | BASE TABLE | MyISAM |       15 |    984 B |     3 KB |        16 | utf8mb4_unicode_ci | —                                                                            |
| `customer_group_discounts`        | BASE TABLE | MyISAM |        1 |     36 B |     4 KB |         2 | utf8mb4_unicode_ci | —                                                                            |
| `failed_jobs`                     | BASE TABLE | InnoDB |        0 |    16 KB |    16 KB |         9 | utf8mb4_unicode_ci | —                                                                            |
| `first_product_groups`            | BASE TABLE | InnoDB |       53 |    16 KB |    32 KB |       190 | utf8mb4_unicode_ci | —                                                                            |
| `gateway_logs`                    | BASE TABLE | InnoDB |        4 |    16 KB |   112 KB |         5 | utf8mb4_unicode_ci | —                                                                            |
| `integration_plugins`             | BASE TABLE | InnoDB |        0 |    16 KB |    48 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `integration_plugin_bindings`     | BASE TABLE | InnoDB |        0 |    16 KB |    80 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `integration_plugin_configs`      | BASE TABLE | InnoDB |        0 |    16 KB |    16 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `integration_plugin_runtime_logs` | BASE TABLE | InnoDB |        7 |    16 KB |    80 KB | 1,014,073 | utf8mb4_unicode_ci | —                                                                            |
| `invoices`                        | BASE TABLE | InnoDB |      330 |   176 KB |   240 KB |     3,772 | utf8mb4_unicode_ci | 账单主表，所有购买、续费、充值、扣款和退款流程以账单为财务入口               |
| `invoice_items`                   | BASE TABLE | InnoDB |       71 |    16 KB |    16 KB |     3,125 | utf8mb4_unicode_ci | 账单明细表，记录账单内每个收费项目和快照信息                                 |
| `jobs`                            | BASE TABLE | InnoDB |        0 |    16 KB |    16 KB |         5 | utf8mb4_unicode_ci | —                                                                            |
| `media_files`                     | BASE TABLE | InnoDB |        0 |    16 KB |    48 KB |        57 | utf8mb4_unicode_ci | —                                                                            |
| `member_levels`                   | BASE TABLE | InnoDB |        1 |    16 KB |    48 KB |         5 | utf8mb4_unicode_ci | —                                                                            |
| `message_logs`                    | BASE TABLE | InnoDB |        6 |    16 KB |   112 KB |     2,622 | utf8mb4_unicode_ci | —                                                                            |
| `migrations`                      | BASE TABLE | InnoDB |      224 |    48 KB |      0 B |       245 | utf8mb4_unicode_ci | —                                                                            |
| `notice_reads`                    | BASE TABLE | InnoDB |        2 |    16 KB |    32 KB |       175 | utf8mb4_unicode_ci | —                                                                            |
| `notification_templates`          | BASE TABLE | InnoDB |        0 |    16 KB |    32 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `oauth_providers`                 | BASE TABLE | MyISAM |        0 |      0 B |     1 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `operation_logs`                  | BASE TABLE | InnoDB |      859 |   416 KB |   224 KB |   168,984 | utf8mb4_unicode_ci | —                                                                            |
| `orders`                          | BASE TABLE | InnoDB |      194 |   144 KB |   176 KB |     3,625 | utf8mb4_unicode_ci | —                                                                            |
| `password_reset_tokens`           | BASE TABLE | InnoDB |        0 |    16 KB |      0 B |         — | utf8mb4_unicode_ci | —                                                                            |
| `payments`                        | BASE TABLE | InnoDB |       75 |    48 KB |   160 KB |       443 | utf8mb4_unicode_ci | 第三方支付记录表，仅记录真实外部资金流入和退款状态，不记录余额/免费/手工开服 |
| `payment_callbacks`               | BASE TABLE | InnoDB |       24 |    16 KB |    96 KB |       514 | utf8mb4_unicode_ci | 支付回调审计表，保存第三方通知、查询、退款等回调验签结果                     |
| `payment_methods`                 | BASE TABLE | MyISAM |        2 |    104 B |     4 KB |         3 | utf8mb4_unicode_ci | —                                                                            |
| `payment_reconciliations`         | BASE TABLE | MyISAM |        0 |      0 B |     2 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `payment_reconciliation_items`    | BASE TABLE | MyISAM |        0 |      0 B |     2 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `personal_access_tokens`          | BASE TABLE | InnoDB |       48 |    16 KB |    48 KB |       245 | utf8mb4_unicode_ci | —                                                                            |
| `products`                        | BASE TABLE | InnoDB |      440 |    96 KB |    64 KB |     2,046 | utf8mb4_unicode_ci | 商品表，记录可售卖产品的分类、定价、库存、上游绑定和开通策略                 |
| `product_discount_groups`         | BASE TABLE | InnoDB |        0 |    16 KB |    16 KB |         7 | utf8mb4_unicode_ci | —                                                                            |
| `product_upstream_bindings`       | BASE TABLE | InnoDB |       15 |    16 KB |    96 KB |       559 | utf8mb4_unicode_ci | —                                                                            |
| `recharge_records`                | BASE TABLE | InnoDB |        9 |    16 KB |   144 KB |        25 | utf8mb4_unicode_ci | —                                                                            |
| `referral_account_logs`           | BASE TABLE | InnoDB |        0 |    16 KB |    64 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `referral_rewards`                | BASE TABLE | InnoDB |        1 |    16 KB |    96 KB |         3 | utf8mb4_unicode_ci | —                                                                            |
| `referral_withdrawals`            | BASE TABLE | InnoDB |        3 |    16 KB |    48 KB |         9 | utf8mb4_unicode_ci | —                                                                            |
| `refunds`                         | BASE TABLE | InnoDB |        5 |    16 KB |    96 KB |         6 | utf8mb4_unicode_ci | —                                                                            |
| `roles`                           | BASE TABLE | InnoDB |      435 |    80 KB |    48 KB |     1,088 | utf8mb4_unicode_ci | —                                                                            |
| `schedule_run_logs`               | BASE TABLE | InnoDB |        8 |    16 KB |    80 KB |   151,576 | utf8mb4_unicode_ci | —                                                                            |
| `schedule_task_runs`              | BASE TABLE | InnoDB |        0 |    16 KB |    96 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `schedule_ticks`                  | BASE TABLE | InnoDB |        0 |    16 KB |    64 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `second_product_groups`           | BASE TABLE | InnoDB |      149 |    16 KB |    32 KB |       325 | utf8mb4_unicode_ci | —                                                                            |
| `services`                        | BASE TABLE | InnoDB |      271 |   160 KB |   128 KB |     1,540 | utf8mb4_unicode_ci | 服务实例表，记录用户已购买产品的生命周期、计费、上游和续费状态               |
| `service_connection_snapshots`    | BASE TABLE | InnoDB |       30 |    64 KB |    80 KB |       315 | utf8mb4_unicode_ci | —                                                                            |
| `service_provision_attempts`      | BASE TABLE | InnoDB |       65 |    64 KB |    80 KB |       614 | utf8mb4_unicode_ci | —                                                                            |
| `service_runtime_snapshots`       | BASE TABLE | InnoDB |       29 |    16 KB |    80 KB |       315 | utf8mb4_unicode_ci | —                                                                            |
| `service_upstream_bindings`       | BASE TABLE | InnoDB |       12 |    16 KB |   112 KB |       588 | utf8mb4_unicode_ci | —                                                                            |
| `sessions`                        | BASE TABLE | InnoDB |        0 |    16 KB |    32 KB |         — | utf8mb4_unicode_ci | —                                                                            |
| `settings`                        | BASE TABLE | InnoDB |       13 |    16 KB |    16 KB |     1,114 | utf8mb4_unicode_ci | —                                                                            |
| `suppliers`                       | BASE TABLE | InnoDB |       66 |    16 KB |    32 KB |       504 | utf8mb4_unicode_ci | —                                                                            |
| `supplier_balances`               | BASE TABLE | MyISAM |       30 |  2.73 KB |     4 KB |        46 | utf8mb4_unicode_ci | —                                                                            |
| `supplier_balance_logs`           | BASE TABLE | MyISAM |        0 |      0 B |     1 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `supplier_plugin_bindings`        | BASE TABLE | InnoDB |       27 |    16 KB |    80 KB |       426 | utf8mb4_unicode_ci | —                                                                            |
| `third_product_groups`            | BASE TABLE | InnoDB |      154 |    48 KB |    32 KB |       407 | utf8mb4_unicode_ci | —                                                                            |
| `tickets`                         | BASE TABLE | InnoDB |       59 |    16 KB |    80 KB |       180 | utf8mb4_unicode_ci | —                                                                            |
| `ticket_delivery_rules`           | BASE TABLE | InnoDB |        0 |    16 KB |    48 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `ticket_delivery_rule_products`   | BASE TABLE | InnoDB |        0 |    16 KB |    32 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `ticket_replies`                  | BASE TABLE | InnoDB |       62 |    16 KB |    32 KB |       277 | utf8mb4_unicode_ci | —                                                                            |
| `ticket_reply_deliveries`         | BASE TABLE | InnoDB |        3 |    16 KB |    48 KB |         4 | utf8mb4_unicode_ci | —                                                                            |
| `ticket_upstream_bindings`        | BASE TABLE | InnoDB |        4 |    16 KB |    48 KB |         6 | utf8mb4_unicode_ci | —                                                                            |
| `ticket_upstream_delivery_logs`   | BASE TABLE | InnoDB |      223 |    64 KB |    80 KB |       236 | utf8mb4_unicode_ci | —                                                                            |
| `users`                           | BASE TABLE | InnoDB |      550 |   144 KB |   224 KB |   990,223 | utf8mb4_unicode_ci | —                                                                            |
| `user_accounts`                   | BASE TABLE | InnoDB |       68 |    16 KB |      0 B |         — | utf8mb4_unicode_ci | 用户账户余额源表，集中承载现金余额、授信和推荐奖励余额                       |
| `user_coupons`                    | BASE TABLE | InnoDB |       61 |    16 KB |    64 KB |       172 | utf8mb4_unicode_ci | —                                                                            |
| `user_notifications`              | BASE TABLE | InnoDB |       18 |    16 KB |    48 KB |       224 | utf8mb4_unicode_ci | —                                                                            |
| `user_social_bindings`            | BASE TABLE | MyISAM |        0 |      0 B |     1 KB |         1 | utf8mb4_unicode_ci | —                                                                            |
| `user_two_factors`                | BASE TABLE | MyISAM |       20 |  6.02 KB |     3 KB |        26 | utf8mb4_unicode_ci | —                                                                            |
| `user_two_factor_recovery_codes`  | BASE TABLE | MyISAM |      200 | 19.62 KB |     6 KB |       251 | utf8mb4_unicode_ci | —                                                                            |
| `verification_histories`          | BASE TABLE | InnoDB |       10 |    16 KB |    48 KB |       111 | utf8mb4_unicode_ci | —                                                                            |
| `webauthn_credentials`            | BASE TABLE | MyISAM |       14 |  3.19 KB |     6 KB |        19 | utf8mb4_unicode_ci | —                                                                            |
| `zjmf_upstream_bindings`          | BASE TABLE | MyISAM |        0 |  4.97 KB |     5 KB |       209 | utf8mb4_unicode_ci | —                                                                            |

### 1.2 字段类型分布

| 类型         | 字段数 |
| ------------ | -----: |
| `bigint`     |    264 |
| `char`       |      2 |
| `date`       |      2 |
| `datetime`   |      4 |
| `decimal`    |     65 |
| `int`        |     69 |
| `json`       |     63 |
| `longtext`   |     12 |
| `mediumtext` |      1 |
| `smallint`   |      4 |
| `text`       |     28 |
| `timestamp`  |    249 |
| `tinyint`    |     74 |
| `varchar`    |    448 |

### 1.3 JSON 字段

- `activity_logs.context`
- `api_keys.scopes`
- `api_keys.ip_allowlist`
- `automation_logs.meta`
- `coupons.billing_cycles`
- `coupons.product_ids`
- `coupon_campaigns.weekdays`
- `coupon_campaigns.billing_cycles`
- `coupon_campaigns.product_ids`
- `gateway_logs.request_data`
- `gateway_logs.response_data`
- `integration_plugins.capabilities_json`
- `integration_plugins.config_schema_json`
- `integration_plugin_bindings.config_json`
- `integration_plugin_bindings.has_secret_json`
- `integration_plugin_bindings.runtime_policy_json`
- `integration_plugin_configs.config_json`
- `integration_plugin_configs.has_secret_json`
- `integration_plugin_runtime_logs.request_meta_json`
- `integration_plugin_runtime_logs.response_meta_json`
- `invoices.config_snapshot`
- `invoices.config_pricing_snapshot`
- `invoices.coupon_snapshot`
- `invoice_items.meta_json`
- `message_logs.params_json`
- `notification_templates.variables_json`
- `notification_templates.provider_variables_json`
- `operation_logs.context`
- `orders.config_snapshot`
- `orders.config_pricing_snapshot`
- `orders.coupon_snapshot`
- `orders.service_snapshot`
- `payments.callback_raw`
- `payment_callbacks.payload_json`
- `products.pricing`
- `products.setup_fees`
- `products.config_options`
- `products.purchase_requires`
- `products.trial_conditions`
- `product_upstream_bindings.upstream_product_snapshot_json`
- `product_upstream_bindings.option_schema_json`
- `product_upstream_bindings.provision_policy_json`
- `roles.permissions`
- `schedule_run_logs.summary`
- `schedule_task_runs.summary`
- `services.locked_pricing`
- `services.provision_data`
- `service_connection_snapshots.connection_json`
- `service_connection_snapshots.has_secret_json`
- `service_provision_attempts.request_meta_json`
- `service_provision_attempts.response_meta_json`
- `service_runtime_snapshots.resource_json`
- `service_runtime_snapshots.metrics_json`
- `service_runtime_snapshots.snapshot_json`
- `service_upstream_bindings.runtime_snapshot_json`
- `service_upstream_bindings.connection_snapshot_json`
- `supplier_plugin_bindings.config_json`
- `supplier_plugin_bindings.has_secret_json`
- `ticket_replies.attachments`
- `users.api_ip_allowlist`
- `user_notifications.data`
- `webauthn_credentials.transports`
- `zjmf_upstream_bindings.payload`

## 2. 表结构明细

### 2.1 `account_transactions`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`52`
- 数据大小：`16 KB`
- 索引大小：`96 KB`
- 自增值：`1883`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：账户流水表，记录现金账户、授信账户、推荐奖励账户的每一次余额变化

#### 字段

| 序号 | 字段            | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                                                                          |
| ---: | --------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ----------------------------------------------------------------------------- |
|    1 | `id`            | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | 账户流水自增主键                                                              |
|    2 | `user_id`       | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | 所属用户ID                                                                    |
|    3 | `account_type`  | `varchar(30)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 账户类型：cash/credit/referral 等                                             |
|    4 | `event_type`    | `varchar(30)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 流水事件类型：recharge/consume/refund/adjust/reward_frozen/reward_released 等 |
|    5 | `change_amount` | `decimal(12,2)`       | 否   | `0.00` | —   | —              | —       | —                  | 本次变动金额，收入为正、支出为负                                              |
|    6 | `currency`      | `varchar(3)`          | 否   | `CNY`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                             |
|    7 | `balance_after` | `decimal(12,2)`       | 否   | `0.00` | —   | —              | —       | —                  | 本次变动后的账户余额                                                          |
|    8 | `source_type`   | `varchar(30)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 业务来源类型，如 invoice/payment/referral_withdrawal                          |
|    9 | `source_id`     | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | 业务来源ID                                                                    |
|   10 | `origin_type`   | `varchar(30)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 原始触发对象类型，用于跨域追踪                                                |
|   11 | `origin_id`     | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | 原始触发对象ID                                                                |
|   12 | `remark`        | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 流水备注                                                                      |
|   13 | `operator`      | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作人快照                                                                    |
|   14 | `trace_id`      | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 链路追踪号                                                                    |
|   15 | `created_at`    | `timestamp`           | 是   | `NULL` | MUL | —              | —       | —                  | 创建时间                                                                      |
|   16 | `updated_at`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 更新时间                                                                      |

#### 索引

| 索引名                                          | 唯一 | 类型    | 字段                                          | 基数 | 注释 |
| ----------------------------------------------- | ---- | ------- | --------------------------------------------- | ---: | ---- |
| `account_transactions_created_at_idx`           | 否   | `BTREE` | `created_at`                                  |   34 | —    |
| `account_transactions_origin_idx`               | 否   | `BTREE` | `origin_type`, `origin_id`                    |   36 | —    |
| `account_transactions_source_idx`               | 否   | `BTREE` | `source_type`, `source_id`                    |   36 | —    |
| `account_transactions_trace_id_idx`             | 否   | `BTREE` | `trace_id`                                    |   47 | —    |
| `account_transactions_user_account_created_idx` | 否   | `BTREE` | `user_id`, `account_type`, `created_at`, `id` |   51 | —    |
| `account_transactions_user_event_created_idx`   | 否   | `BTREE` | `user_id`, `event_type`, `created_at`         |   50 | —    |
| `PRIMARY`                                       | 是   | `BTREE` | `id`                                          |   51 | —    |

#### 外键约束

| 约束名                                   | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则   |
| ---------------------------------------- | --------- | ------- | -------- | ---------- | ---------- |
| `fk_stage2_account_transactions_user_id` | `user_id` | `users` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.2 `activity_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`912`
- 数据大小：`496 KB`
- 索引大小：`208 KB`
- 自增值：`1039321`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                                                                 |
| ---: | -------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | -------------------------------------------------------------------- |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —                                                                    |
|    2 | `actor_type`   | `varchar(20)`         | 否   | `system` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作者类型: admin, client, system, sub_account                       |
|    3 | `actor_id`     | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | 操作者ID                                                             |
|    4 | `actor_name`   | `varchar(100)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作者名称快照                                                       |
|    5 | `module`       | `varchar(50)`         | 否   | —        | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 模块: invoice, order, service, user, product, ticket, coupon, system |
|    6 | `action`       | `varchar(100)`        | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 动作描述: create, pay, refund, suspend, terminate 等                 |
|    7 | `description`  | `text`                | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 可读描述                                                             |
|    8 | `subject_type` | `varchar(50)`         | 是   | `NULL`   | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 关联对象类型: invoice, service, order, user, ticket                  |
|    9 | `subject_id`   | `bigint(20) unsigned` | 是   | `NULL`   | —   | —              | —       | —                  | 关联对象ID                                                           |
|   10 | `context`      | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | 附加结构化上下文                                                     |
|   11 | `ip_address`   | `varchar(45)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                    |
|   12 | `created_at`   | `timestamp`           | 是   | `NULL`   | MUL | —              | —       | —                  | —                                                                    |
|   13 | `updated_at`   | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                                                    |

#### 索引

| 索引名                                        | 唯一 | 类型    | 字段                         | 基数 | 注释 |
| --------------------------------------------- | ---- | ------- | ---------------------------- | ---: | ---- |
| `activity_logs_actor_id_index`                | 否   | `BTREE` | `actor_id`                   |  395 | —    |
| `activity_logs_created_at_index`              | 否   | `BTREE` | `created_at`                 |  264 | —    |
| `activity_logs_module_action_index`           | 否   | `BTREE` | `module`, `action`           |  324 | —    |
| `activity_logs_subject_type_subject_id_index` | 否   | `BTREE` | `subject_type`, `subject_id` |  197 | —    |
| `PRIMARY`                                     | 是   | `BTREE` | `id`                         |  853 | —    |

#### 外键约束

无数据库级外键约束。

### 2.3 `admin_users`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`416`
- 数据大小：`112 KB`
- 索引大小：`112 KB`
- 自增值：`900`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段            | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释          |
| ---: | --------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ------------- |
|    1 | `id`            | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —             |
|    2 | `username`      | `varchar(50)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    3 | `password`      | `varchar(255)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    4 | `role_id`       | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —             |
|    5 | `nickname`      | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    6 | `status`        | `tinyint(4)`          | 否   | `1`    | —   | —              | —       | —                  | 0=禁用 1=正常 |
|    7 | `last_login_at` | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —             |
|    8 | `last_login_ip` | `varchar(45)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    9 | `created_at`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —             |
|   10 | `updated_at`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —             |
|   11 | `email`         | `varchar(100)`        | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —             |

#### 索引

| 索引名                        | 唯一 | 类型    | 字段       | 基数 | 注释 |
| ----------------------------- | ---- | ------- | ---------- | ---: | ---- |
| `admin_users_email_index`     | 否   | `BTREE` | `email`    |  369 | —    |
| `admin_users_role_id_index`   | 否   | `BTREE` | `role_id`  |  407 | —    |
| `admin_users_username_unique` | 是   | `BTREE` | `username` |  410 | —    |
| `PRIMARY`                     | 是   | `BTREE` | `id`       |  410 | —    |

#### 外键约束

| 约束名                          | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------- | --------- | ------- | -------- | ---------- | ---------- |
| `fk_stage2_admin_users_role_id` | `role_id` | `roles` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.4 `admin_user_roles`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`14`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`224`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段            | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集 | 排序规则 | 注释 |
| ---: | --------------- | --------------------- | ---- | ------ | --- | -------------- | ------ | -------- | ---- |
|    1 | `id`            | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —      | —        | —    |
|    2 | `admin_user_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —      | —        | —    |
|    3 | `role_id`       | `bigint(20) unsigned` | 否   | —      | MUL | —              | —      | —        | —    |

#### 索引

| 索引名                               | 唯一 | 类型    | 字段                       | 基数 | 注释 |
| ------------------------------------ | ---- | ------- | -------------------------- | ---: | ---- |
| `admin_user_roles_admin_role_unique` | 是   | `BTREE` | `admin_user_id`, `role_id` |   14 | —    |
| `admin_user_roles_role_id_idx`       | 否   | `BTREE` | `role_id`                  |   14 | —    |
| `PRIMARY`                            | 是   | `BTREE` | `id`                       |   14 | —    |

#### 外键约束

| 约束名                                     | 字段            | 引用表        | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------------------ | --------------- | ------------- | -------- | ---------- | ---------- |
| `fk_stage2_admin_user_roles_admin_user_id` | `admin_user_id` | `admin_users` | `id`     | `RESTRICT` | `CASCADE`  |
| `fk_stage2_admin_user_roles_role_id`       | `role_id`       | `roles`       | `id`     | `RESTRICT` | `RESTRICT` |

### 2.5 `agent_applications`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段            | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                            |
| ---: | --------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ------------------------------- |
|    1 | `id`            | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                               |
|    2 | `user_id`       | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —                               |
|    3 | `contact_name`  | `varchar(50)`         | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 联系人                          |
|    4 | `contact_phone` | `varchar(30)`         | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 联系手机                        |
|    5 | `contact_qq`    | `varchar(30)`         | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | QQ号                            |
|    6 | `company_name`  | `varchar(120)`        | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 公司名称                        |
|    7 | `reason`        | `varchar(500)`        | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 申请说明                        |
|    8 | `status`        | `varchar(20)`         | 否   | `pending` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 状态: pending/approved/rejected |
|    9 | `api_key`       | `varchar(64)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | API密钥                         |
|   10 | `admin_note`    | `varchar(500)`        | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 管理员备注                      |
|   11 | `created_at`    | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                               |
|   12 | `updated_at`    | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                               |

#### 索引

| 索引名                               | 唯一 | 类型    | 字段      | 基数 | 注释 |
| ------------------------------------ | ---- | ------- | --------- | ---: | ---- |
| `agent_applications_status_index`    | 否   | `BTREE` | `status`  |    0 | —    |
| `agent_applications_user_id_foreign` | 否   | `BTREE` | `user_id` |    0 | —    |
| `PRIMARY`                            | 是   | `BTREE` | `id`      |    0 | —    |

#### 外键约束

| 约束名                               | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则  |
| ------------------------------------ | --------- | ------- | -------- | ---------- | --------- |
| `agent_applications_user_id_foreign` | `user_id` | `users` | `id`     | `RESTRICT` | `CASCADE` |

### 2.6 `agent_groups`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`16 KB`
- 自增值：`22`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                    | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                    | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `name`                  | `varchar(50)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `code`                  | `varchar(30)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `status`                | `tinyint(4)`          | 否   | `1`    | —   | —              | —       | —                  | —    |
|    5 | `default_discount_rate` | `decimal(5,2)`        | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    6 | `sort_order`            | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | —    |
|    7 | `remark`                | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `created_at`            | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    9 | `updated_at`            | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                     | 唯一 | 类型    | 字段   | 基数 | 注释 |
| -------------------------- | ---- | ------- | ------ | ---: | ---- |
| `agent_groups_code_unique` | 是   | `BTREE` | `code` |    0 | —    |
| `PRIMARY`                  | 是   | `BTREE` | `id`   |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.7 `agent_group_discounts`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`3`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                        | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集 | 排序规则 | 注释 |
| ---: | --------------------------- | --------------------- | ---- | ------ | --- | -------------- | ------ | -------- | ---- |
|    1 | `id`                        | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —      | —        | —    |
|    2 | `agent_group_id`            | `bigint(20) unsigned` | 否   | —      | MUL | —              | —      | —        | —    |
|    3 | `product_discount_group_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —      | —        | —    |
|    4 | `discount_rate`             | `decimal(5,2)`        | 否   | —      | —   | —              | —      | —        | —    |
|    5 | `created_at`                | `timestamp`           | 是   | `NULL` | —   | —              | —      | —        | —    |
|    6 | `updated_at`                | `timestamp`           | 是   | `NULL` | —   | —              | —      | —        | —    |

#### 索引

| 索引名                                                    | 唯一 | 类型    | 字段                                          | 基数 | 注释 |
| --------------------------------------------------------- | ---- | ------- | --------------------------------------------- | ---: | ---- |
| `agent_group_discounts_product_discount_group_id_foreign` | 否   | `BTREE` | `product_discount_group_id`                   |    0 | —    |
| `agent_group_discount_unique`                             | 是   | `BTREE` | `agent_group_id`, `product_discount_group_id` |    0 | —    |
| `PRIMARY`                                                 | 是   | `BTREE` | `id`                                          |    0 | —    |

#### 外键约束

| 约束名                                                    | 字段                        | 引用表                    | 引用字段 | 更新规则   | 删除规则  |
| --------------------------------------------------------- | --------------------------- | ------------------------- | -------- | ---------- | --------- |
| `agent_group_discounts_agent_group_id_foreign`            | `agent_group_id`            | `agent_groups`            | `id`     | `RESTRICT` | `CASCADE` |
| `agent_group_discounts_product_discount_group_id_foreign` | `product_discount_group_id` | `product_discount_groups` | `id`     | `RESTRICT` | `CASCADE` |

### 2.8 `ai_conversations`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`1 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                                         |
| ---: | ------------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | -------------------------------------------- |
|    1 | `id`                | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                                            |
|    2 | `user_id`           | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —                                            |
|    3 | `channel`           | `varchar(16)`         | 否   | `console` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | console / site / admin                       |
|    4 | `subject_type`      | `varchar(32)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 当前主体类型：product/service/invoice/ticket |
|    5 | `subject_id`        | `bigint(20) unsigned` | 是   | `NULL`    | —   | —              | —       | —                  | —                                            |
|    6 | `title`             | `varchar(120)`        | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 首条用户消息摘要                             |
|    7 | `permission_mode`   | `varchar(16)`         | 否   | `confirm` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | read_only / confirm / auto_approve           |
|    8 | `message_count`     | `int(10) unsigned`    | 否   | `0`       | —   | —              | —       | —                  | —                                            |
|    9 | `prompt_tokens`     | `int(10) unsigned`    | 否   | `0`       | —   | —              | —       | —                  | —                                            |
|   10 | `completion_tokens` | `int(10) unsigned`    | 否   | `0`       | —   | —              | —       | —                  | —                                            |
|   11 | `cost_cents`        | `int(10) unsigned`    | 否   | `0`       | —   | —              | —       | —                  | —                                            |
|   12 | `last_message_at`   | `timestamp`           | 是   | `NULL`    | MUL | —              | —       | —                  | —                                            |
|   13 | `status`            | `tinyint(4)`          | 否   | `1`       | —   | —              | —       | —                  | 1 正常 / 0 用户删除                          |
|   14 | `created_at`        | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                            |
|   15 | `updated_at`        | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                            |

#### 索引

| 索引名                                | 唯一 | 类型    | 字段                | 基数 | 注释 |
| ------------------------------------- | ---- | ------- | ------------------- | ---: | ---- |
| `ai_conversations_last_message_index` | 否   | `BTREE` | `last_message_at`   |    0 | —    |
| `ai_conversations_user_status_index`  | 否   | `BTREE` | `user_id`, `status` |    0 | —    |
| `PRIMARY`                             | 是   | `BTREE` | `id`                |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.9 `ai_messages`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`1 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                             |
| ---: | ------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | -------------------------------- |
|    1 | `id`                | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                                |
|    2 | `conversation_id`   | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —                                |
|    3 | `role`              | `varchar(16)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | user / assistant / tool / system |
|    4 | `content`           | `longtext`            | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                |
|    5 | `reasoning`         | `longtext`            | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 模型返回的思考过程，仅展示用     |
|    6 | `tool_calls`        | `text`                | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | JSON：工具调用与结果摘要         |
|    7 | `tool_call_id`      | `varchar(64)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                |
|    8 | `prompt_tokens`     | `int(10) unsigned`    | 否   | `0`    | —   | —              | —       | —                  | —                                |
|    9 | `completion_tokens` | `int(10) unsigned`    | 否   | `0`    | —   | —              | —       | —                  | —                                |
|   10 | `created_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                |
|   11 | `updated_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                |

#### 索引

| 索引名                           | 唯一 | 类型    | 字段              | 基数 | 注释 |
| -------------------------------- | ---- | ------- | ----------------- | ---: | ---- |
| `ai_messages_conversation_index` | 否   | `BTREE` | `conversation_id` |    0 | —    |
| `PRIMARY`                        | 是   | `BTREE` | `id`              |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.10 `ai_tool_invocations`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`2 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                 | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                                   |
| ---: | -------------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | -------------------------------------- |
|    1 | `id`                 | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                                      |
|    2 | `conversation_id`    | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —                                      |
|    3 | `message_id`         | `bigint(20) unsigned` | 是   | `NULL`    | —   | —              | —       | —                  | —                                      |
|    4 | `user_id`            | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —                                      |
|    5 | `tool_name`          | `varchar(64)`         | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                      |
|    6 | `risk`               | `varchar(16)`         | 否   | `read`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | read / write / dangerous               |
|    7 | `arguments`          | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | JSON：模型给出的参数                   |
|    8 | `result`             | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | JSON：执行结果摘要                     |
|    9 | `status`             | `varchar(16)`         | 否   | `pending` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | pending/confirmed/rejected/failed/done |
|   10 | `confirm_token_hash` | `varchar(64)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                      |
|   11 | `idempotency_key`    | `varchar(64)`         | 否   | —         | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                                      |
|   12 | `error_code`         | `varchar(32)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                      |
|   13 | `duration_ms`        | `int(10) unsigned`    | 是   | `NULL`    | —   | —              | —       | —                  | —                                      |
|   14 | `confirmed_at`       | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                      |
|   15 | `created_at`         | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                      |
|   16 | `updated_at`         | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                      |

#### 索引

| 索引名                                          | 唯一 | 类型    | 字段                        | 基数 | 注释 |
| ----------------------------------------------- | ---- | ------- | --------------------------- | ---: | ---- |
| `ai_tool_invocations_conversation_status_index` | 否   | `BTREE` | `conversation_id`, `status` |    0 | —    |
| `ai_tool_invocations_idempotency_unique`        | 是   | `BTREE` | `idempotency_key`           |    0 | —    |
| `ai_tool_invocations_user_time_index`           | 否   | `BTREE` | `user_id`, `created_at`     |    0 | —    |
| `PRIMARY`                                       | 是   | `BTREE` | `id`                        |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.11 `ai_usage_daily`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`1 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集 | 排序规则 | 注释 |
| ---: | ------------------- | --------------------- | ---- | ------ | --- | -------------- | ------ | -------- | ---- |
|    1 | `id`                | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —      | —        | —    |
|    2 | `day`               | `date`                | 否   | —      | MUL | —              | —      | —        | —    |
|    3 | `user_id`           | `bigint(20) unsigned` | 否   | —      | —   | —              | —      | —        | —    |
|    4 | `messages`          | `int(10) unsigned`    | 否   | `0`    | —   | —              | —      | —        | —    |
|    5 | `prompt_tokens`     | `int(10) unsigned`    | 否   | `0`    | —   | —              | —      | —        | —    |
|    6 | `completion_tokens` | `int(10) unsigned`    | 否   | `0`    | —   | —              | —      | —        | —    |
|    7 | `cost_cents`        | `int(10) unsigned`    | 否   | `0`    | —   | —              | —      | —        | —    |
|    8 | `created_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —      | —        | —    |
|    9 | `updated_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —      | —        | —    |

#### 索引

| 索引名                           | 唯一 | 类型    | 字段             | 基数 | 注释 |
| -------------------------------- | ---- | ------- | ---------------- | ---: | ---- |
| `ai_usage_daily_day_user_unique` | 是   | `BTREE` | `day`, `user_id` |    0 | —    |
| `PRIMARY`                        | 是   | `BTREE` | `id`             |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.12 `api_keys`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`306`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | -------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —    |
|    2 | `user_id`      | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —    |
|    3 | `name`         | `varchar(64)`         | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `key_prefix`   | `varchar(32)`         | 否   | —         | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `secret_hash`  | `varchar(64)`         | 否   | —         | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `secret_last4` | `varchar(4)`          | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `scopes`       | `json`                | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|    8 | `expires_at`   | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|    9 | `ip_allowlist` | `json`                | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   10 | `status`       | `varchar(16)`         | 否   | `enabled` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   11 | `last_used_at` | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   12 | `created_at`   | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   13 | `updated_at`   | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   14 | `deleted_at`   | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                       | 唯一 | 类型    | 字段          | 基数 | 注释 |
| ---------------------------- | ---- | ------- | ------------- | ---: | ---- |
| `api_keys_key_prefix_unique` | 是   | `BTREE` | `key_prefix`  |    0 | —    |
| `api_keys_secret_hash_index` | 否   | `BTREE` | `secret_hash` |    0 | —    |
| `api_keys_user_id_index`     | 否   | `BTREE` | `user_id`     |    0 | —    |
| `PRIMARY`                    | 是   | `BTREE` | `id`          |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.13 `api_key_usage_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`64 KB`
- 自增值：`15890`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段            | 类型                   | 可空 | 默认值              | 键  | 额外                        | 字符集  | 排序规则           | 注释                                                |
| ---: | --------------- | ---------------------- | ---- | ------------------- | --- | --------------------------- | ------- | ------------------ | --------------------------------------------------- |
|    1 | `id`            | `bigint(20) unsigned`  | 否   | —                   | PRI | auto_increment              | —       | —                  | —                                                   |
|    2 | `api_key_id`    | `bigint(20) unsigned`  | 否   | —                   | MUL | —                           | —       | —                  | —                                                   |
|    3 | `user_id`       | `bigint(20) unsigned`  | 否   | —                   | MUL | —                           | —       | —                  | —                                                   |
|    4 | `channel`       | `varchar(20)`          | 否   | `open_api`          | MUL | —                           | utf8mb4 | utf8mb4_unicode_ci | —                                                   |
|    5 | `method`        | `varchar(8)`           | 否   | 空字符串            | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —                                                   |
|    6 | `path`          | `varchar(255)`         | 否   | 空字符串            | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —                                                   |
|    7 | `status_code`   | `smallint(5) unsigned` | 否   | `0`                 | —   | —                           | —       | —                  | —                                                   |
|    8 | `ip`            | `varchar(45)`          | 否   | 空字符串            | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —                                                   |
|    9 | `duration_ms`   | `int(10) unsigned`     | 否   | `0`                 | —   | —                           | —       | —                  | —                                                   |
|   10 | `request_id`    | `varchar(64)`          | 是   | `NULL`              | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | 请求编号，与响应头 X-Request-Id 一致；旧数据为 NULL |
|   11 | `business_code` | `int(11)`              | 是   | `NULL`              | —   | —                           | —       | —                  | 业务状态码：0 成功，非 0 为错误码；旧数据为 NULL    |
|   12 | `created_at`    | `timestamp`            | 否   | `CURRENT_TIMESTAMP` | MUL | on update CURRENT_TIMESTAMP | —       | —                  | —                                                   |

#### 索引

| 索引名                                   | 唯一 | 类型    | 字段                               | 基数 | 注释 |
| ---------------------------------------- | ---- | ------- | ---------------------------------- | ---: | ---- |
| `api_key_usage_logs_api_key_id_index`    | 否   | `BTREE` | `api_key_id`                       |    0 | —    |
| `api_key_usage_logs_channel_created_idx` | 否   | `BTREE` | `channel`, `created_at`            |    0 | —    |
| `api_key_usage_logs_created_at_index`    | 否   | `BTREE` | `created_at`                       |    0 | —    |
| `api_key_usage_logs_user_channel_idx`    | 否   | `BTREE` | `user_id`, `channel`, `created_at` |    0 | —    |
| `PRIMARY`                                | 是   | `BTREE` | `id`                               |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.14 `archive_audit_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`3`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段              | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`              | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `batch_id`        | `varchar(64)`         | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `table_name`      | `varchar(64)`         | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `mode`            | `varchar(30)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `row_count`       | `int(10) unsigned`    | 否   | `0`    | —   | —              | —       | —                  | —    |
|    6 | `file_path`       | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `file_size`       | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    8 | `checksum_sha256` | `char(64)`            | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `status`          | `varchar(30)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   10 | `error_message`   | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   11 | `started_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   12 | `finished_at`     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   13 | `created_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                     | 唯一 | 类型    | 字段                                 | 基数 | 注释 |
| -------------------------- | ---- | ------- | ------------------------------------ | ---: | ---- |
| `archive_batch_idx`        | 否   | `BTREE` | `batch_id`                           |    0 | —    |
| `archive_table_status_idx` | 否   | `BTREE` | `table_name`, `status`, `created_at` |    0 | —    |
| `PRIMARY`                  | 是   | `BTREE` | `id`                                 |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.15 `automation_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`282`
- 数据大小：`96 KB`
- 索引大小：`80 KB`
- 自增值：`296`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段          | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`          | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —    |
|    2 | `task_key`    | `varchar(80)`         | 否   | —        | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `action`      | `varchar(80)`         | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `object_type` | `varchar(40)`         | 否   | —        | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `object_id`   | `bigint(20) unsigned` | 否   | —        | —   | —              | —       | —                  | —    |
|    6 | `rule_key`    | `varchar(191)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `meta`        | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|    8 | `executed_at` | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|    9 | `created_at`  | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|   10 | `updated_at`  | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                           | 唯一 | 类型    | 字段                                                         | 基数 | 注释 |
| -------------------------------- | ---- | ------- | ------------------------------------------------------------ | ---: | ---- |
| `automation_logs_object_idx`     | 否   | `BTREE` | `object_type`, `object_id`                                   |   16 | —    |
| `automation_logs_task_key_index` | 否   | `BTREE` | `task_key`                                                   |    8 | —    |
| `automation_logs_unique_rule`    | 是   | `BTREE` | `task_key`, `action`, `object_type`, `object_id`, `rule_key` |  276 | —    |
| `PRIMARY`                        | 是   | `BTREE` | `id`                                                         |  276 | —    |

#### 外键约束

无数据库级外键约束。

### 2.16 `auto_refund_applications`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`112 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                  | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                                                 |
| ---: | --------------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ---------------------------------------------------- |
|    1 | `id`                  | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                                                    |
|    2 | `application_no`      | `varchar(32)`         | 否   | —         | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | 申请单号，形如 AR20261101A1B2，便于工单引用          |
|    3 | `user_id`             | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | 申请用户                                             |
|    4 | `service_id`          | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | 本地服务实例                                         |
|    5 | `order_id`            | `bigint(20) unsigned` | 是   | `NULL`    | —   | —              | —       | —                  | 本地订单                                             |
|    6 | `invoice_id`          | `bigint(20) unsigned` | 是   | `NULL`    | —   | —              | —       | —                  | 本地账单                                             |
|    7 | `upstream_product_id` | `varchar(120)`        | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 上游 hostid                                          |
|    8 | `status`              | `varchar(20)`         | 否   | `created` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 见 AutoRefundApplication 状态常量                    |
|    9 | `refund_type`         | `varchar(16)`         | 否   | `manual`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 提交时的商品退款类型快照                             |
|   10 | `channel`             | `varchar(16)`         | 否   | `bridge`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | bridge 上游接口 / api_ticket 上游工单 / local 仅本站 |
|   11 | `ticket_id`           | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | api_ticket 通道生成的本站工单                        |
|   12 | `upstream_ticket_id`  | `varchar(64)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 上游工单号                                           |
|   13 | `policy_snapshot`     | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 提交时的商品策略快照，JSON 字符串                    |
|   14 | `active_service_id`   | `bigint(20) unsigned` | 是   | `NULL`    | UNI | —              | —       | —                  | 幂等闸门：在途时为 service_id，收口后置 NULL         |
|   15 | `reason`              | `varchar(500)`        | 否   | 空字符串  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 用户填写的退款原因                                   |
|   16 | `estimated_amount`    | `decimal(12,2)`       | 否   | `0.00`    | —   | —              | —       | —                  | 提交时的本地预估金额                                 |
|   17 | `settled_amount`      | `decimal(12,2)`       | 是   | `NULL`    | —   | —              | —       | —                  | 实际结算金额                                         |
|   18 | `upstream_code`       | `int(11)`             | 是   | `NULL`    | —   | —              | —       | —                  | 最近一次上游 code，只做记录，不参与本地判定          |
|   19 | `upstream_msg`        | `varchar(255)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 上游 msg 原文，仅供人看                              |
|   20 | `trace_id`            | `varchar(64)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 上游返回的 trace_id，没返回就是空                    |
|   21 | `response_meta`       | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 脱敏后的请求/响应摘要，JSON 字符串                   |
|   22 | `submitted_at`        | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                                    |
|   23 | `cancelled_at`        | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                                    |
|   24 | `settled_at`          | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                                    |
|   25 | `operator_id`         | `bigint(20) unsigned` | 是   | `NULL`    | —   | —              | —       | —                  | 结算/驳回/作废的管理员                               |
|   26 | `settle_remark`       | `varchar(255)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                    |
|   27 | `created_at`          | `timestamp`           | 是   | `NULL`    | MUL | —              | —       | —                  | —                                                    |
|   28 | `updated_at`          | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                                    |

#### 索引

| 索引名                                           | 唯一 | 类型    | 字段                | 基数 | 注释 |
| ------------------------------------------------ | ---- | ------- | ------------------- | ---: | ---- |
| `auto_refund_applications_active_service_unique` | 是   | `BTREE` | `active_service_id` |    0 | —    |
| `auto_refund_applications_created_index`         | 否   | `BTREE` | `created_at`        |    0 | —    |
| `auto_refund_applications_no_unique`             | 是   | `BTREE` | `application_no`    |    0 | —    |
| `auto_refund_applications_service_index`         | 否   | `BTREE` | `service_id`        |    0 | —    |
| `auto_refund_applications_status_index`          | 否   | `BTREE` | `status`            |    0 | —    |
| `auto_refund_applications_ticket_index`          | 否   | `BTREE` | `ticket_id`         |    0 | —    |
| `auto_refund_applications_user_index`            | 否   | `BTREE` | `user_id`           |    0 | —    |
| `PRIMARY`                                        | 是   | `BTREE` | `id`                |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.17 `auto_refund_product_rules`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值          | 键  | 额外           | 字符集  | 排序规则           | 注释                                                                           |
| ---: | -------------- | --------------------- | ---- | --------------- | --- | -------------- | ------- | ------------------ | ------------------------------------------------------------------------------ |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —               | PRI | auto_increment | —       | —                  | —                                                                              |
|    2 | `product_id`   | `bigint(20) unsigned` | 否   | —               | UNI | —              | —       | —                  | 本站商品 ID                                                                    |
|    3 | `refund_type`  | `varchar(16)`         | 否   | `manual`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | manual 人工审核 / auto 自动退款 / api_ticket API 工单退款 / bridge 插件间对接  |
|    4 | `refund_rule`  | `varchar(16)`         | 否   | `duration`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | duration 按时长 / month 按月 / full 全额                                       |
|    5 | `requirement`  | `varchar(24)`         | 否   | `product_first` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | product_first 产品首次 / category_first 同类产品首次 / within_hours 指定时间内 |
|    6 | `window_hours` | `int(10) unsigned`    | 否   | `0`             | —   | —              | —       | —                  | 开通后 N 小时内可申请（requirement=within_hours 时生效），0 表示不限           |
|    7 | `enabled`      | `tinyint(4)`          | 否   | `1`             | MUL | —              | —       | —                  | 1 启用 / 0 停用                                                                |
|    8 | `operator_id`  | `bigint(20) unsigned` | 是   | `NULL`          | —   | —              | —       | —                  | 最后修改的管理员                                                               |
|    9 | `created_at`   | `timestamp`           | 是   | `NULL`          | —   | —              | —       | —                  | —                                                                              |
|   10 | `updated_at`   | `timestamp`           | 是   | `NULL`          | —   | —              | —       | —                  | —                                                                              |

#### 索引

| 索引名                                         | 唯一 | 类型    | 字段                     | 基数 | 注释 |
| ---------------------------------------------- | ---- | ------- | ------------------------ | ---: | ---- |
| `auto_refund_product_rules_enabled_type_index` | 否   | `BTREE` | `enabled`, `refund_type` |    0 | —    |
| `auto_refund_product_rules_product_unique`     | 是   | `BTREE` | `product_id`             |    0 | —    |
| `PRIMARY`                                      | 是   | `BTREE` | `id`                     |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.18 `content_articles`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`8`
- 数据大小：`16 KB`
- 索引大小：`96 KB`
- 自增值：`55`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                     |
| ---: | ------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ------------------------ |
|    1 | `id`                | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                        |
|    2 | `content_type`      | `varchar(20)`         | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | notice&#124;help         |
|    3 | `category_id`       | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                        |
|    4 | `title`             | `varchar(200)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|    5 | `slug`              | `varchar(220)`        | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|    6 | `summary`           | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|    7 | `content`           | `longtext`            | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|    8 | `category_name`     | `varchar(60)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|    9 | `keywords`          | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|   10 | `cover_image`       | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|   11 | `status`            | `tinyint(4)`          | 否   | `0`    | —   | —              | —       | —                  | 0=草稿 1=已发布 2=已下线 |
|   12 | `is_pinned`         | `tinyint(4)`          | 否   | `0`    | —   | —              | —       | —                  | —                        |
|   13 | `is_recommended`    | `tinyint(4)`          | 否   | `0`    | —   | —              | —       | —                  | —                        |
|   14 | `sort_order`        | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | —                        |
|   15 | `view_count`        | `int(10) unsigned`    | 否   | `0`    | —   | —              | —       | —                  | —                        |
|   16 | `require_reread_at` | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                        |
|   17 | `publish_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                        |
|   18 | `last_published_at` | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                        |
|   19 | `created_by`        | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —                        |
|   20 | `updated_by`        | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —                        |
|   21 | `operator`          | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|   22 | `remark`            | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|   23 | `trace_id`          | `varchar(64)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                        |
|   24 | `created_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                        |
|   25 | `updated_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                        |
|   26 | `deleted_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                        |

#### 索引

| 索引名                              | 唯一 | 类型    | 字段                                            | 基数 | 注释 |
| ----------------------------------- | ---- | ------- | ----------------------------------------------- | ---: | ---- |
| `content_articles_slug_unique`      | 是   | `BTREE` | `slug`                                          |    8 | —    |
| `idx_article_category_published`    | 否   | `BTREE` | `category_id`, `status`, `publish_at`           |    7 | —    |
| `idx_content_article_type_category` | 否   | `BTREE` | `content_type`, `category_id`                   |    8 | —    |
| `idx_content_type_pin_sort`         | 否   | `BTREE` | `content_type`, `is_pinned`, `sort_order`, `id` |    8 | —    |
| `idx_content_type_recommend`        | 否   | `BTREE` | `content_type`, `is_recommended`, `publish_at`  |    4 | —    |
| `idx_content_type_status_publish`   | 否   | `BTREE` | `content_type`, `status`, `publish_at`          |    4 | —    |
| `PRIMARY`                           | 是   | `BTREE` | `id`                                            |    8 | —    |

#### 外键约束

| 约束名                                   | 字段          | 引用表               | 引用字段 | 更新规则   | 删除规则   |
| ---------------------------------------- | ------------- | -------------------- | -------- | ---------- | ---------- |
| `fk_stage2_content_articles_category_id` | `category_id` | `content_categories` | `id`     | `RESTRICT` | `SET NULL` |

### 2.19 `content_categories`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`6`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`22`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释             |
| ---: | -------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---------------- |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                |
|    2 | `content_type` | `varchar(20)`         | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | notice&#124;help |
|    3 | `name`         | `varchar(80)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                |
|    4 | `slug`         | `varchar(120)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                |
|    5 | `description`  | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                |
|    6 | `status`       | `tinyint(4)`          | 否   | `1`    | —   | —              | —       | —                  | 0=禁用 1=启用    |
|    7 | `sort_order`   | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | —                |
|    8 | `created_by`   | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —                |
|    9 | `updated_by`   | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —                |
|   10 | `created_at`   | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                |
|   11 | `updated_at`   | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                |

#### 索引

| 索引名                                  | 唯一 | 类型    | 字段                                   | 基数 | 注释 |
| --------------------------------------- | ---- | ------- | -------------------------------------- | ---: | ---- |
| `idx_content_category_type_status_sort` | 否   | `BTREE` | `content_type`, `status`, `sort_order` |    2 | —    |
| `PRIMARY`                               | 是   | `BTREE` | `id`                                   |    6 | —    |
| `uniq_content_category_type_name`       | 是   | `BTREE` | `content_type`, `name`                 |    6 | —    |
| `uniq_content_category_type_slug`       | 是   | `BTREE` | `content_type`, `slug`                 |    6 | —    |

#### 外键约束

无数据库级外键约束。

### 2.20 `coupons`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`74`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`213`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                  | 类型                  | 可空 | 默认值        | 键  | 额外           | 字符集  | 排序规则           | 注释                |
| ---: | --------------------- | --------------------- | ---- | ------------- | --- | -------------- | ------- | ------------------ | ------------------- |
|    1 | `id`                  | `bigint(20) unsigned` | 否   | —             | PRI | auto_increment | —       | —                  | —                   |
|    2 | `coupon_campaign_id`  | `bigint(20) unsigned` | 是   | `NULL`        | MUL | —              | —       | —                  | —                   |
|    3 | `name`                | `varchar(120)`        | 否   | —             | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    4 | `code`                | `varchar(50)`         | 否   | —             | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    5 | `description`         | `varchar(255)`        | 是   | `NULL`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    6 | `distribution_type`   | `varchar(20)`         | 否   | `public`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    7 | `discount_scope`      | `varchar(20)`         | 否   | `first_month` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    8 | `discount_type`       | `varchar(20)`         | 否   | —             | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    9 | `discount_value`      | `decimal(12,2)`       | 否   | `0.00`        | —   | —              | —       | —                  | —                   |
|   10 | `min_amount`          | `decimal(12,2)`       | 否   | `0.00`        | —   | —              | —       | —                  | —                   |
|   11 | `max_discount_amount` | `decimal(12,2)`       | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   12 | `billing_cycles`      | `json`                | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   13 | `product_ids`         | `json`                | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   14 | `first_order_only`    | `tinyint(1)`          | 否   | `0`           | —   | —              | —       | —                  | —                   |
|   15 | `total_usage_limit`   | `int(10) unsigned`    | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   16 | `per_user_limit`      | `int(10) unsigned`    | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   17 | `used_count`          | `int(10) unsigned`    | 否   | `0`           | —   | —              | —       | —                  | —                   |
|   18 | `status`              | `tinyint(4)`          | 否   | `1`           | MUL | —              | —       | —                  | 状态：0=禁用 1=启用 |
|   19 | `sort_order`          | `int(10) unsigned`    | 否   | `0`           | —   | —              | —       | —                  | —                   |
|   20 | `starts_at`           | `timestamp`           | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   21 | `expires_at`          | `timestamp`           | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   22 | `remark`              | `varchar(255)`        | 是   | `NULL`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|   23 | `operator`            | `varchar(100)`        | 是   | `NULL`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|   24 | `trace_id`            | `varchar(100)`        | 是   | `NULL`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|   25 | `created_at`          | `timestamp`           | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   26 | `updated_at`          | `timestamp`           | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   27 | `allow_agent`         | `tinyint(1)`          | 否   | `1`           | —   | —              | —       | —                  | —                   |

#### 索引

| 索引名                        | 唯一 | 类型    | 字段                           | 基数 | 注释 |
| ----------------------------- | ---- | ------- | ------------------------------ | ---: | ---- |
| `coupons_campaign_status_idx` | 否   | `BTREE` | `coupon_campaign_id`, `status` |    9 | —    |
| `coupons_code_unique`         | 是   | `BTREE` | `code`                         |   74 | —    |
| `coupons_status_sort_idx`     | 否   | `BTREE` | `status`, `sort_order`         |    2 | —    |
| `PRIMARY`                     | 是   | `BTREE` | `id`                           |   74 | —    |

#### 外键约束

| 约束名                                 | 字段                 | 引用表             | 引用字段 | 更新规则   | 删除规则   |
| -------------------------------------- | -------------------- | ------------------ | -------- | ---------- | ---------- |
| `fk_stage2_coupons_coupon_campaign_id` | `coupon_campaign_id` | `coupon_campaigns` | `id`     | `RESTRICT` | `SET NULL` |

### 2.21 `coupon_campaigns`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`9`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`26`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                   | 类型                  | 可空 | 默认值        | 键  | 额外           | 字符集  | 排序规则           | 注释                |
| ---: | ---------------------- | --------------------- | ---- | ------------- | --- | -------------- | ------- | ------------------ | ------------------- |
|    1 | `id`                   | `bigint(20) unsigned` | 否   | —             | PRI | auto_increment | —       | —                  | —                   |
|    2 | `name`                 | `varchar(120)`        | 否   | —             | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    3 | `description`          | `varchar(255)`        | 是   | `NULL`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    4 | `weekdays`             | `json`                | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|    5 | `trigger_time`         | `varchar(8)`          | 否   | —             | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    6 | `issue_quantity`       | `int(10) unsigned`    | 否   | `1`           | —   | —              | —       | —                  | —                   |
|    7 | `valid_duration_hours` | `int(10) unsigned`    | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|    8 | `discount_scope`       | `varchar(20)`         | 否   | `first_month` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|    9 | `discount_type`        | `varchar(20)`         | 否   | —             | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|   10 | `discount_value`       | `decimal(12,2)`       | 否   | `0.00`        | —   | —              | —       | —                  | —                   |
|   11 | `min_amount`           | `decimal(12,2)`       | 否   | `0.00`        | —   | —              | —       | —                  | —                   |
|   12 | `max_discount_amount`  | `decimal(12,2)`       | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   13 | `billing_cycles`       | `json`                | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   14 | `product_ids`          | `json`                | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   15 | `first_order_only`     | `tinyint(1)`          | 否   | `0`           | —   | —              | —       | —                  | —                   |
|   16 | `per_user_limit`       | `int(10) unsigned`    | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   17 | `status`               | `tinyint(4)`          | 否   | `1`           | MUL | —              | —       | —                  | 状态：0=禁用 1=启用 |
|   18 | `sort_order`           | `int(10) unsigned`    | 否   | `0`           | —   | —              | —       | —                  | —                   |
|   19 | `last_dispatched_at`   | `timestamp`           | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   20 | `last_coupon_id`       | `bigint(20) unsigned` | 是   | `NULL`        | MUL | —              | —       | —                  | —                   |
|   21 | `remark`               | `varchar(255)`        | 是   | `NULL`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|   22 | `operator`             | `varchar(100)`        | 是   | `NULL`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|   23 | `trace_id`             | `varchar(100)`        | 是   | `NULL`        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                   |
|   24 | `created_at`           | `timestamp`           | 是   | `NULL`        | —   | —              | —       | —                  | —                   |
|   25 | `updated_at`           | `timestamp`           | 是   | `NULL`        | —   | —              | —       | —                  | —                   |

#### 索引

| 索引名                                       | 唯一 | 类型    | 字段                     | 基数 | 注释 |
| -------------------------------------------- | ---- | ------- | ------------------------ | ---: | ---- |
| `coupon_campaigns_status_sort_idx`           | 否   | `BTREE` | `status`, `sort_order`   |    1 | —    |
| `coupon_campaigns_trigger_status_idx`        | 否   | `BTREE` | `trigger_time`, `status` |    2 | —    |
| `idx_stage2_coupon_campaigns_last_coupon_id` | 否   | `BTREE` | `last_coupon_id`         |    6 | —    |
| `PRIMARY`                                    | 是   | `BTREE` | `id`                     |    9 | —    |

#### 外键约束

| 约束名                                      | 字段             | 引用表    | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------------------- | ---------------- | --------- | -------- | ---------- | ---------- |
| `fk_stage2_coupon_campaigns_last_coupon_id` | `last_coupon_id` | `coupons` | `id`     | `RESTRICT` | `SET NULL` |

### 2.22 `customer_groups`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`15`
- 数据大小：`984 B`
- 索引大小：`3 KB`
- 自增值：`16`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                    | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                    | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `name`                  | `varchar(50)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `code`                  | `varchar(30)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `default_discount_rate` | `decimal(5,2)`        | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    5 | `is_default`            | `tinyint(1)`          | 否   | `0`    | —   | —              | —       | —                  | —    |
|    6 | `status`                | `tinyint(4)`          | 否   | `1`    | —   | —              | —       | —                  | —    |
|    7 | `sort_order`            | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | —    |
|    8 | `remark`                | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `created_at`            | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   10 | `updated_at`            | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                        | 唯一 | 类型    | 字段   | 基数 | 注释 |
| ----------------------------- | ---- | ------- | ------ | ---: | ---- |
| `customer_groups_code_unique` | 是   | `BTREE` | `code` |   15 | —    |
| `PRIMARY`                     | 是   | `BTREE` | `id`   |   15 | —    |

#### 外键约束

无数据库级外键约束。

### 2.23 `customer_group_discounts`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`1`
- 数据大小：`36 B`
- 索引大小：`4 KB`
- 自增值：`2`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                        | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集 | 排序规则 | 注释 |
| ---: | --------------------------- | --------------------- | ---- | ------ | --- | -------------- | ------ | -------- | ---- |
|    1 | `id`                        | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —      | —        | —    |
|    2 | `customer_group_id`         | `bigint(20) unsigned` | 否   | —      | MUL | —              | —      | —        | —    |
|    3 | `product_discount_group_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —      | —        | —    |
|    4 | `discount_rate`             | `decimal(5,2)`        | 否   | —      | —   | —              | —      | —        | —    |
|    5 | `created_at`                | `timestamp`           | 是   | `NULL` | —   | —              | —      | —        | —    |
|    6 | `updated_at`                | `timestamp`           | 是   | `NULL` | —   | —              | —      | —        | —    |

#### 索引

| 索引名                                                       | 唯一 | 类型    | 字段                                             | 基数 | 注释 |
| ------------------------------------------------------------ | ---- | ------- | ------------------------------------------------ | ---: | ---- |
| `customer_group_discounts_product_discount_group_id_foreign` | 否   | `BTREE` | `product_discount_group_id`                      |    0 | —    |
| `customer_group_discount_unique`                             | 是   | `BTREE` | `customer_group_id`, `product_discount_group_id` |    1 | —    |
| `PRIMARY`                                                    | 是   | `BTREE` | `id`                                             |    1 | —    |

#### 外键约束

无数据库级外键约束。

### 2.24 `failed_jobs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`16 KB`
- 自增值：`9`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型                  | 可空 | 默认值              | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------ | --------------------- | ---- | ------------------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`         | `bigint(20) unsigned` | 否   | —                   | PRI | auto_increment | —       | —                  | —    |
|    2 | `uuid`       | `varchar(255)`        | 否   | —                   | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `connection` | `text`                | 否   | —                   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `queue`      | `text`                | 否   | —                   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `payload`    | `longtext`            | 否   | —                   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `exception`  | `longtext`            | 否   | —                   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `failed_at`  | `timestamp`           | 否   | `CURRENT_TIMESTAMP` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                    | 唯一 | 类型    | 字段   | 基数 | 注释 |
| ------------------------- | ---- | ------- | ------ | ---: | ---- |
| `failed_jobs_uuid_unique` | 是   | `BTREE` | `uuid` |    0 | —    |
| `PRIMARY`                 | 是   | `BTREE` | `id`   |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.25 `first_product_groups`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`53`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`190`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                                                                 |
| ---: | -------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | -------------------------------------------------------------------- |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                                                                    |
|    2 | `code`         | `varchar(50)`         | 是   | `NULL` | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | 业务编码：vps/dedicated/domain/…                                     |
|    3 | `product_type` | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 商品类型：cloud_server/game_cloud/…                                  |
|    4 | `name`         | `varchar(100)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 名称                                                                 |
|    5 | `slug`         | `varchar(100)`        | 是   | `NULL` | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | URL标识                                                              |
|    6 | `description`  | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 分组说明                                                             |
|    7 | `icon`         | `varchar(100)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 图标                                                                 |
|    8 | `icon_text`    | `varchar(16)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 文字图标：如「轻量」「游戏」，留空时按优先级回退到 icon 或分组名缩写 |
|    9 | `icon_image`   | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 图片图标地址：存站内相对路径 /media/xxx.png，出参时解析为绝对地址    |
|   10 | `banner_image` | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 横幅图                                                               |
|   11 | `sort_order`   | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | 排序                                                                 |
|   12 | `is_visible`   | `tinyint(3) unsigned` | 否   | `1`    | —   | —              | —       | —                  | 前台可见                                                             |
|   13 | `is_system`    | `tinyint(3) unsigned` | 否   | `0`    | —   | —              | —       | —                  | 系统内置                                                             |
|   14 | `created_at`   | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                                                    |
|   15 | `updated_at`   | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                                                    |

#### 索引

| 索引名                             | 唯一 | 类型    | 字段   | 基数 | 注释 |
| ---------------------------------- | ---- | ------- | ------ | ---: | ---- |
| `first_product_groups_code_unique` | 是   | `BTREE` | `code` |   50 | —    |
| `first_product_groups_slug_unique` | 是   | `BTREE` | `slug` |   50 | —    |
| `PRIMARY`                          | 是   | `BTREE` | `id`   |   50 | —    |

#### 外键约束

无数据库级外键约束。

### 2.26 `gateway_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`4`
- 数据大小：`16 KB`
- 索引大小：`112 KB`
- 自增值：`5`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段            | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                                    |
| ---: | --------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | --------------------------------------- |
|    1 | `id`            | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                                       |
|    2 | `plugin_id`     | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | —                                       |
|    3 | `gateway_key`   | `varchar(120)`        | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                                       |
|    4 | `gateway`       | `varchar(50)`         | 否   | —         | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 网关标识: alipay_f2f, wechat_native 等  |
|    5 | `action`        | `varchar(50)`         | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作: precreate, notify, query, refund  |
|    6 | `out_trade_no`  | `varchar(128)`        | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 商户订单号                              |
|    7 | `trade_no`      | `varchar(128)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方交易号                            |
|    8 | `invoice_id`    | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | 关联账单ID                              |
|    9 | `trace_id`      | `varchar(64)`         | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                                       |
|   10 | `request_data`  | `json`                | 是   | `NULL`    | —   | —              | —       | —                  | 请求数据(脱敏后)                        |
|   11 | `response_data` | `json`                | 是   | `NULL`    | —   | —              | —       | —                  | 响应数据                                |
|   12 | `result_status` | `varchar(20)`         | 否   | `unknown` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 结果: success, failed, pending, unknown |
|   13 | `error_msg`     | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 错误信息                                |
|   14 | `ip_address`    | `varchar(45)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                       |
|   15 | `created_at`    | `timestamp`           | 是   | `NULL`    | MUL | —              | —       | —                  | —                                       |
|   16 | `updated_at`    | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                       |

#### 索引

| 索引名                              | 唯一 | 类型    | 字段                        | 基数 | 注释 |
| ----------------------------------- | ---- | ------- | --------------------------- | ---: | ---- |
| `gateway_logs_created_at_index`     | 否   | `BTREE` | `created_at`                |    2 | —    |
| `gateway_logs_gateway_action_index` | 否   | `BTREE` | `gateway`, `action`         |    2 | —    |
| `gateway_logs_gateway_key_idx`      | 否   | `BTREE` | `gateway_key`, `created_at` |    4 | —    |
| `gateway_logs_invoice_id_index`     | 否   | `BTREE` | `invoice_id`                |    1 | —    |
| `gateway_logs_out_trade_no_index`   | 否   | `BTREE` | `out_trade_no`              |    4 | —    |
| `gateway_logs_plugin_created_idx`   | 否   | `BTREE` | `plugin_id`, `created_at`   |    3 | —    |
| `gateway_logs_trace_idx`            | 否   | `BTREE` | `trace_id`                  |    4 | —    |
| `PRIMARY`                           | 是   | `BTREE` | `id`                        |    4 | —    |

#### 外键约束

| 约束名                              | 字段         | 引用表                | 引用字段 | 更新规则   | 删除规则   |
| ----------------------------------- | ------------ | --------------------- | -------- | ---------- | ---------- |
| `fk_stage2_gateway_logs_invoice_id` | `invoice_id` | `invoices`            | `id`     | `RESTRICT` | `SET NULL` |
| `gateway_logs_plugin_fk`            | `plugin_id`  | `integration_plugins` | `id`     | `RESTRICT` | `SET NULL` |

### 2.27 `integration_plugins`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                 | 类型                  | 可空 | 默认值  | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | -------------------- | --------------------- | ---- | ------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                 | `bigint(20) unsigned` | 否   | —       | PRI | auto_increment | —       | —                  | —    |
|    2 | `domain`             | `varchar(32)`         | 否   | —       | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `slug`               | `varchar(120)`        | 否   | —       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `plugin_key`         | `varchar(120)`        | 否   | —       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `name`               | `varchar(120)`        | 否   | —       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `version`            | `varchar(32)`         | 否   | `1.0.0` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `manifest_hash`      | `varchar(64)`         | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `provider_class`     | `varchar(255)`        | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `entry_class`        | `varchar(255)`        | 否   | —       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   10 | `capabilities_json`  | `json`                | 是   | `NULL`  | —   | —              | —       | —                  | —    |
|   11 | `config_schema_json` | `json`                | 是   | `NULL`  | —   | —              | —       | —                  | —    |
|   12 | `status`             | `tinyint(3) unsigned` | 否   | `0`     | —   | —              | —       | —                  | —    |
|   13 | `installed_at`       | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —    |
|   14 | `enabled_at`         | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —    |
|   15 | `disabled_at`        | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —    |
|   16 | `installed_by`       | `bigint(20) unsigned` | 是   | `NULL`  | —   | —              | —       | —                  | —    |
|   17 | `enabled_by`         | `bigint(20) unsigned` | 是   | `NULL`  | —   | —              | —       | —                  | —    |
|   18 | `source_hash`        | `varchar(128)`        | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   19 | `created_at`         | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —    |
|   20 | `updated_at`         | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                    | 唯一 | 类型    | 字段                   | 基数 | 注释 |
| ----------------------------------------- | ---- | ------- | ---------------------- | ---: | ---- |
| `integration_plugins_domain_key_unique`   | 是   | `BTREE` | `domain`, `plugin_key` |    0 | —    |
| `integration_plugins_domain_slug_unique`  | 是   | `BTREE` | `domain`, `slug`       |    0 | —    |
| `integration_plugins_domain_status_index` | 否   | `BTREE` | `domain`, `status`     |    0 | —    |
| `PRIMARY`                                 | 是   | `BTREE` | `id`                   |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.28 `integration_plugin_bindings`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`80 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                  | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                                                        |
| ---: | --------------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ----------------------------------------------------------- |
|    1 | `id`                  | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —                                                           |
|    2 | `domain`              | `varchar(32)`         | 否   | —        | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                           |
|    3 | `plugin_id`           | `bigint(20) unsigned` | 否   | —        | MUL | —              | —       | —                  | —                                                           |
|    4 | `binding_type`        | `varchar(50)`         | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | global/supplier/product/service/payment/notification/custom |
|    5 | `bindable_type`       | `varchar(120)`        | 否   | `global` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                           |
|    6 | `bindable_id`         | `bigint(20) unsigned` | 否   | `0`      | —   | —              | —       | —                  | —                                                           |
|    7 | `binding_key`         | `varchar(120)`        | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 同一对象下的绑定名                                          |
|    8 | `provider_key`        | `varchar(120)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 外部协议标识快照                                            |
|    9 | `priority`            | `int(11)`             | 否   | `0`      | —   | —              | —       | —                  | —                                                           |
|   10 | `status`              | `tinyint(3) unsigned` | 否   | `1`      | —   | —              | —       | —                  | —                                                           |
|   11 | `config_json`         | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | —                                                           |
|   12 | `secret_json`         | `longtext`            | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                           |
|   13 | `has_secret_json`     | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | —                                                           |
|   14 | `runtime_policy_json` | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | —                                                           |
|   15 | `created_by`          | `bigint(20) unsigned` | 是   | `NULL`   | —   | —              | —       | —                  | —                                                           |
|   16 | `updated_by`          | `bigint(20) unsigned` | 是   | `NULL`   | —   | —              | —       | —                  | —                                                           |
|   17 | `backfill_batch_id`   | `varchar(64)`         | 是   | `NULL`   | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                           |
|   18 | `created_at`          | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                                           |
|   19 | `updated_at`          | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                                           |

#### 索引

| 索引名                                       | 唯一 | 类型    | 字段                                                                    | 基数 | 注释 |
| -------------------------------------------- | ---- | ------- | ----------------------------------------------------------------------- | ---: | ---- |
| `plugin_bindings_backfill_batch_idx`         | 否   | `BTREE` | `backfill_batch_id`                                                     |    0 | —    |
| `plugin_bindings_bindable_idx`               | 否   | `BTREE` | `bindable_type`, `bindable_id`, `domain`                                |    0 | —    |
| `plugin_bindings_domain_provider_status_idx` | 否   | `BTREE` | `domain`, `provider_key`, `status`                                      |    0 | —    |
| `plugin_bindings_plugin_status_idx`          | 否   | `BTREE` | `plugin_id`, `status`                                                   |    0 | —    |
| `plugin_bindings_unique`                     | 是   | `BTREE` | `domain`, `binding_type`, `bindable_type`, `bindable_id`, `binding_key` |    0 | —    |
| `PRIMARY`                                    | 是   | `BTREE` | `id`                                                                    |    0 | —    |

#### 外键约束

| 约束名                                          | 字段        | 引用表                | 引用字段 | 更新规则   | 删除规则   |
| ----------------------------------------------- | ----------- | --------------------- | -------- | ---------- | ---------- |
| `integration_plugin_bindings_plugin_id_foreign` | `plugin_id` | `integration_plugins` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.29 `integration_plugin_configs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`16 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段              | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`              | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `plugin_id`       | `bigint(20) unsigned` | 否   | —      | UNI | —              | —       | —                  | —    |
|    3 | `config_json`     | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    4 | `secret_json`     | `longtext`            | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `has_secret_json` | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    6 | `updated_by`      | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    7 | `created_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    8 | `updated_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                     | 唯一 | 类型    | 字段        | 基数 | 注释 |
| ------------------------------------------ | ---- | ------- | ----------- | ---: | ---- |
| `integration_plugin_configs_plugin_unique` | 是   | `BTREE` | `plugin_id` |    0 | —    |
| `PRIMARY`                                  | 是   | `BTREE` | `id`        |    0 | —    |

#### 外键约束

| 约束名                                         | 字段        | 引用表                | 引用字段 | 更新规则   | 删除规则  |
| ---------------------------------------------- | ----------- | --------------------- | -------- | ---------- | --------- |
| `integration_plugin_configs_plugin_id_foreign` | `plugin_id` | `integration_plugins` | `id`     | `RESTRICT` | `CASCADE` |

### 2.30 `integration_plugin_runtime_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`7`
- 数据大小：`16 KB`
- 索引大小：`80 KB`
- 自增值：`1014073`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                 | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | -------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                 | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `trace_id`           | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `domain`             | `varchar(32)`         | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `plugin_id`          | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    5 | `plugin_key`         | `varchar(120)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `slug`               | `varchar(120)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `action`             | `varchar(120)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `binding_id`         | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    9 | `bindable_type`      | `varchar(120)`        | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   10 | `bindable_id`        | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   11 | `actor_type`         | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   12 | `actor_id`           | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   13 | `status`             | `varchar(30)`         | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   14 | `duration_ms`        | `int(10) unsigned`    | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   15 | `error_code`         | `varchar(80)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   16 | `error_message`      | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   17 | `request_meta_json`  | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   18 | `response_meta_json` | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   19 | `created_at`         | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                     | 唯一 | 类型    | 字段                                         | 基数 | 注释 |
| ------------------------------------------ | ---- | ------- | -------------------------------------------- | ---: | ---- |
| `plugin_runtime_bindable_idx`              | 否   | `BTREE` | `bindable_type`, `bindable_id`, `created_at` |    4 | —    |
| `plugin_runtime_domain_action_created_idx` | 否   | `BTREE` | `domain`, `action`, `created_at`             |    5 | —    |
| `plugin_runtime_plugin_created_idx`        | 否   | `BTREE` | `plugin_id`, `created_at`                    |    6 | —    |
| `plugin_runtime_status_created_idx`        | 否   | `BTREE` | `status`, `created_at`                       |    6 | —    |
| `plugin_runtime_trace_idx`                 | 否   | `BTREE` | `trace_id`                                   |    7 | —    |
| `PRIMARY`                                  | 是   | `BTREE` | `id`                                         |    7 | —    |

#### 外键约束

| 约束名                                              | 字段        | 引用表                | 引用字段 | 更新规则   | 删除规则   |
| --------------------------------------------------- | ----------- | --------------------- | -------- | ---------- | ---------- |
| `integration_plugin_runtime_logs_plugin_id_foreign` | `plugin_id` | `integration_plugins` | `id`     | `RESTRICT` | `SET NULL` |

### 2.31 `invoices`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`330`
- 数据大小：`176 KB`
- 索引大小：`240 KB`
- 自增值：`3772`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：账单主表，所有购买、续费、充值、扣款和退款流程以账单为财务入口

#### 字段

| 序号 | 字段                      | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                                                                         |
| ---: | ------------------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ---------------------------------------------------------------------------- |
|    1 | `id`                      | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | 账单自增主键                                                                 |
|    2 | `invoice_no`              | `varchar(32)`         | 否   | —        | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | 业务账单号，对外展示和支付关联使用                                           |
|    3 | `user_id`                 | `bigint(20) unsigned` | 否   | —        | MUL | —              | —       | —                  | 所属用户ID                                                                   |
|    4 | `order_id`                | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | 内部订单/开通投影ID，仅用于流程追踪                                          |
|    5 | `origin_invoice_id`       | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | —                                                                            |
|    6 | `product_id`              | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | 关联商品ID，手工账单可为空                                                   |
|    7 | `product_spec_snapshot`   | `varchar(255)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 账单生成时的商品规格展示快照                                                 |
|    8 | `product_type_snapshot`   | `varchar(100)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 账单生成时的商品类型快照                                                     |
|    9 | `service_id`              | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | 关联服务实例ID                                                               |
|   10 | `coupon_id`               | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | 使用的优惠券模板ID                                                           |
|   11 | `user_coupon_id`          | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | 使用的用户优惠券ID                                                           |
|   12 | `coupon_code`             | `varchar(100)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 使用的优惠码快照                                                             |
|   13 | `type`                    | `varchar(20)`         | 否   | `normal` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 账单类型：normal/new/renew/recharge/deduction/referral_credit/manual/upgrade |
|   14 | `amount`                  | `decimal(12,2)`       | 否   | —        | —   | —              | —       | —                  | 账单应收金额                                                                 |
|   15 | `currency`                | `varchar(3)`          | 否   | `CNY`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                            |
|   16 | `discount`                | `decimal(12,2)`       | 否   | `0.00`   | —   | —              | —       | —                  | 账单优惠抵扣金额                                                             |
|   17 | `billing_cycle`           | `varchar(30)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 计费周期：monthly/quarterly/annually/onetime 等                              |
|   18 | `quantity`                | `int(10) unsigned`    | 否   | `1`      | —   | —              | —       | —                  | 购买数量或计费数量                                                           |
|   19 | `config_snapshot`         | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | 下单配置快照 JSON                                                            |
|   20 | `config_pricing_snapshot` | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | 配置项计价快照 JSON                                                          |
|   21 | `coupon_snapshot`         | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | 优惠券使用快照 JSON                                                          |
|   22 | `paid_amount`             | `decimal(12,2)`       | 否   | `0.00`   | —   | —              | —       | —                  | 已支付入账金额                                                               |
|   23 | `status`                  | `tinyint(4)`          | 否   | `0`      | MUL | —              | —       | —                  | 账单状态：0未付 1已付 2已取消 3逾期 5已退款 6部分退款                        |
|   24 | `due_date`                | `date`                | 是   | `NULL`   | —   | —              | —       | —                  | —                                                                            |
|   25 | `paid_at`                 | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 账单支付完成时间                                                             |
|   26 | `deleted_at`              | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                                                            |
|   27 | `refund_trace_id`         | `varchar(64)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 退款链路追踪号                                                               |
|   28 | `refund_method`           | `varchar(32)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 退款方式                                                                     |
|   29 | `refund_amount`           | `decimal(12,2)`       | 是   | `NULL`   | —   | —              | —       | —                  | 退款金额                                                                     |
|   30 | `refunded_at`             | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 退款完成时间                                                                 |
|   31 | `created_at`              | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 创建时间                                                                     |
|   32 | `updated_at`              | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 更新时间                                                                     |
|   33 | `remark`                  | `varchar(255)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 账单备注                                                                     |
|   34 | `operator`                | `varchar(50)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作人快照                                                                   |
|   35 | `trace_id`                | `varchar(64)`         | 是   | `NULL`   | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 链路追踪号                                                                   |
|   36 | `idempotency_key`         | `varchar(64)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 开放 API 下单幂等键，同一用户内唯一；站内下单为 NULL                         |

#### 索引

| 索引名                                 | 唯一 | 类型    | 字段                              | 基数 | 注释 |
| -------------------------------------- | ---- | ------- | --------------------------------- | ---: | ---- |
| `fk_invoices_user_coupon_id`           | 否   | `BTREE` | `user_coupon_id`                  |   28 | —    |
| `idx_stage2_invoices_coupon_id`        | 否   | `BTREE` | `coupon_id`                       |   30 | —    |
| `invoices_invoice_no_unique`           | 是   | `BTREE` | `invoice_no`                      |  326 | —    |
| `invoices_order_id_idx`                | 否   | `BTREE` | `order_id`                        |  158 | —    |
| `invoices_origin_invoice_id_foreign`   | 否   | `BTREE` | `origin_invoice_id`               |    6 | —    |
| `invoices_product_id_idx`              | 否   | `BTREE` | `product_id`                      |  201 | —    |
| `invoices_service_id_idx`              | 否   | `BTREE` | `service_id`                      |  162 | —    |
| `invoices_status_due_date_index`       | 否   | `BTREE` | `status`, `due_date`              |   15 | —    |
| `invoices_status_paid_at_idx`          | 否   | `BTREE` | `status`, `paid_at`               |  148 | —    |
| `invoices_trace_id_idx`                | 否   | `BTREE` | `trace_id`                        |  324 | —    |
| `invoices_user_idempotency_key_unique` | 是   | `BTREE` | `user_id`, `idempotency_key`      |  250 | —    |
| `invoices_user_status_created_idx`     | 否   | `BTREE` | `user_id`, `status`, `created_at` |  289 | —    |
| `invoices_user_status_id_idx`          | 否   | `BTREE` | `user_id`, `status`, `id`         |  326 | —    |
| `PRIMARY`                              | 是   | `BTREE` | `id`                              |  326 | —    |

#### 外键约束

| 约束名                               | 字段                | 引用表         | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------------ | ------------------- | -------------- | -------- | ---------- | ---------- |
| `fk_invoices_order_id`               | `order_id`          | `orders`       | `id`     | `RESTRICT` | `SET NULL` |
| `fk_invoices_product_id`             | `product_id`        | `products`     | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_invoices_user_coupon_id`         | `user_coupon_id`    | `user_coupons` | `id`     | `RESTRICT` | `SET NULL` |
| `fk_invoices_user_id`                | `user_id`           | `users`        | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_stage2_invoices_coupon_id`       | `coupon_id`         | `coupons`      | `id`     | `RESTRICT` | `SET NULL` |
| `fk_stage2_invoices_service_id`      | `service_id`        | `services`     | `id`     | `RESTRICT` | `SET NULL` |
| `invoices_origin_invoice_id_foreign` | `origin_invoice_id` | `invoices`     | `id`     | `RESTRICT` | `SET NULL` |

### 2.32 `invoice_items`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`71`
- 数据大小：`16 KB`
- 索引大小：`16 KB`
- 自增值：`3125`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：账单明细表，记录账单内每个收费项目和快照信息

#### 字段

| 序号 | 字段              | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                                             |
| ---: | ----------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ------------------------------------------------ |
|    1 | `id`              | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | 账单明细自增主键                                 |
|    2 | `invoice_id`      | `bigint(20) unsigned` | 否   | —        | MUL | —              | —       | —                  | 所属账单ID                                       |
|    3 | `item_name`       | `varchar(200)`        | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 明细名称                                         |
|    4 | `item_type`       | `varchar(30)`         | 否   | `normal` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 明细类型：normal/config/addon/discount/refund 等 |
|    5 | `quantity`        | `int(10) unsigned`    | 否   | `1`      | —   | —              | —       | —                  | 明细数量                                         |
|    6 | `unit_price`      | `decimal(12,2)`       | 否   | `0.00`   | —   | —              | —       | —                  | 明细单价                                         |
|    7 | `discount_amount` | `decimal(12,2)`       | 否   | `0.00`   | —   | —              | —       | —                  | 明细优惠金额                                     |
|    8 | `line_amount`     | `decimal(12,2)`       | 否   | `0.00`   | —   | —              | —       | —                  | 明细小计金额                                     |
|    9 | `meta_json`       | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | 明细扩展快照 JSON                                |
|   10 | `created_at`      | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 创建时间                                         |
|   11 | `updated_at`      | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 更新时间                                         |

#### 索引

| 索引名                           | 唯一 | 类型    | 字段         | 基数 | 注释 |
| -------------------------------- | ---- | ------- | ------------ | ---: | ---- |
| `invoice_items_invoice_id_index` | 否   | `BTREE` | `invoice_id` |   69 | —    |
| `PRIMARY`                        | 是   | `BTREE` | `id`         |   69 | —    |

#### 外键约束

| 约束名                        | 字段         | 引用表     | 引用字段 | 更新规则   | 删除规则  |
| ----------------------------- | ------------ | ---------- | -------- | ---------- | --------- |
| `fk_invoice_items_invoice_id` | `invoice_id` | `invoices` | `id`     | `RESTRICT` | `CASCADE` |

### 2.33 `jobs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`16 KB`
- 自增值：`5`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | -------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `queue`        | `varchar(255)`        | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `payload`      | `longtext`            | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `attempts`     | `tinyint(3) unsigned` | 否   | —      | —   | —              | —       | —                  | —    |
|    5 | `reserved_at`  | `int(10) unsigned`    | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    6 | `available_at` | `int(10) unsigned`    | 否   | —      | —   | —              | —       | —                  | —    |
|    7 | `created_at`   | `int(10) unsigned`    | 否   | —      | —   | —              | —       | —                  | —    |

#### 索引

| 索引名             | 唯一 | 类型    | 字段    | 基数 | 注释 |
| ------------------ | ---- | ------- | ------- | ---: | ---- |
| `jobs_queue_index` | 否   | `BTREE` | `queue` |    0 | —    |
| `PRIMARY`          | 是   | `BTREE` | `id`    |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.34 `media_files`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`57`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段          | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                                                 |
| ---: | ------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ---------------------------------------------------- |
|    1 | `id`          | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                                                    |
|    2 | `filename`    | `varchar(255)`        | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                    |
|    3 | `path`        | `varchar(500)`        | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 相对路径，如 /uploads/content/20260419/cover_xxx.jpg |
|    4 | `url`         | `varchar(500)`        | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 完整访问 URL                                         |
|    5 | `mime_type`   | `varchar(100)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                    |
|    6 | `size`        | `bigint(20) unsigned` | 否   | `0`       | —   | —              | —       | —                  | 文件大小(字节)                                       |
|    7 | `width`       | `int(10) unsigned`    | 是   | `NULL`    | —   | —              | —       | —                  | 图片宽度                                             |
|    8 | `height`      | `int(10) unsigned`    | 是   | `NULL`    | —   | —              | —       | —                  | 图片高度                                             |
|    9 | `group`       | `varchar(50)`         | 否   | `content` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 分组: content, avatar, brand 等                      |
|   10 | `uploaded_by` | `bigint(20) unsigned` | 否   | `0`       | MUL | —              | —       | —                  | 上传管理员ID                                         |
|   11 | `created_at`  | `timestamp`           | 是   | `NULL`    | MUL | —              | —       | —                  | —                                                    |
|   12 | `updated_at`  | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                                    |

#### 索引

| 索引名                          | 唯一 | 类型    | 字段          | 基数 | 注释 |
| ------------------------------- | ---- | ------- | ------------- | ---: | ---- |
| `media_files_created_at_index`  | 否   | `BTREE` | `created_at`  |    0 | —    |
| `media_files_group_index`       | 否   | `BTREE` | `group`       |    0 | —    |
| `media_files_uploaded_by_index` | 否   | `BTREE` | `uploaded_by` |    0 | —    |
| `PRIMARY`                       | 是   | `BTREE` | `id`          |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.35 `member_levels`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`1`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`5`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段               | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释          |
| ---: | ------------------ | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ------------- |
|    1 | `id`               | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —             |
|    2 | `name`             | `varchar(50)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    3 | `code`             | `varchar(30)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    4 | `sales_amount_min` | `decimal(12,2)`       | 否   | `0.00` | MUL | —              | —       | —                  | —             |
|    5 | `sales_amount_max` | `decimal(12,2)`       | 是   | `NULL` | —   | —              | —       | —                  | —             |
|    6 | `reward_rate`      | `decimal(5,2)`        | 否   | `0.00` | —   | —              | —       | —                  | —             |
|    7 | `status`           | `tinyint(4)`          | 否   | `1`    | MUL | —              | —       | —                  | 0=禁用 1=启用 |
|    8 | `sort_order`       | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | —             |
|    9 | `remark`           | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|   10 | `created_at`       | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —             |
|   11 | `updated_at`       | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —             |

#### 索引

| 索引名                         | 唯一 | 类型    | 字段                                   | 基数 | 注释 |
| ------------------------------ | ---- | ------- | -------------------------------------- | ---: | ---- |
| `idx_member_level_sales_range` | 否   | `BTREE` | `sales_amount_min`, `sales_amount_max` |    1 | —    |
| `idx_member_level_status_sort` | 否   | `BTREE` | `status`, `sort_order`                 |    1 | —    |
| `member_levels_code_unique`    | 是   | `BTREE` | `code`                                 |    1 | —    |
| `PRIMARY`                      | 是   | `BTREE` | `id`                                   |    1 | —    |

#### 外键约束

无数据库级外键约束。

### 2.36 `message_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`6`
- 数据大小：`16 KB`
- 索引大小：`112 KB`
- 自增值：`2622`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段            | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                       |
| ---: | --------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | -------------------------- |
|    1 | `id`            | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | 消息日志ID                 |
|    2 | `plugin_id`     | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | 插件ID                     |
|    3 | `driver_key`    | `varchar(120)`        | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 驱动标识                   |
|    4 | `trace_id`      | `varchar(64)`         | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 链路追踪ID                 |
|    5 | `channel`       | `varchar(20)`         | 否   | —         | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 消息渠道：email/sms        |
|    6 | `recipient`     | `varchar(255)`        | 否   | —         | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 接收人邮箱或手机号         |
|    7 | `template_code` | `varchar(120)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 业务模板编码或供应商模板ID |
|    8 | `subject`       | `varchar(255)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 邮件主题                   |
|    9 | `content`       | `mediumtext`          | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 发送内容快照               |
|   10 | `params_json`   | `json`                | 是   | `NULL`    | —   | —              | —       | —                  | 渲染参数快照               |
|   11 | `provider`      | `varchar(120)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 供应商或驱动               |
|   12 | `request_id`    | `varchar(100)`        | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 供应商请求ID               |
|   13 | `status`        | `varchar(20)`         | 否   | `pending` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 发送状态                   |
|   14 | `error_msg`     | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 失败原因                   |
|   15 | `sent_at`       | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | 发送完成时间               |
|   16 | `origin_type`   | `varchar(50)`         | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 来源类型快照               |
|   17 | `origin_id`     | `bigint(20) unsigned` | 是   | `NULL`    | —   | —              | —       | —                  | 来源ID快照                 |
|   18 | `created_at`    | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                          |
|   19 | `updated_at`    | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                          |

#### 索引

| 索引名                                  | 唯一 | 类型    | 字段                                  | 基数 | 注释 |
| --------------------------------------- | ---- | ------- | ------------------------------------- | ---: | ---- |
| `message_logs_channel_driver_idx`       | 否   | `BTREE` | `channel`, `driver_key`, `created_at` |    6 | —    |
| `message_logs_driver_created_idx`       | 否   | `BTREE` | `driver_key`, `created_at`            |    6 | —    |
| `message_logs_origin_idx`               | 否   | `BTREE` | `origin_type`, `origin_id`            |    2 | —    |
| `message_logs_plugin_created_idx`       | 否   | `BTREE` | `plugin_id`, `created_at`             |    5 | —    |
| `message_logs_recipient_created_at_idx` | 否   | `BTREE` | `recipient`, `created_at`             |    6 | —    |
| `message_logs_request_id_idx`           | 否   | `BTREE` | `request_id`                          |    6 | —    |
| `message_logs_trace_idx`                | 否   | `BTREE` | `trace_id`                            |    6 | —    |
| `PRIMARY`                               | 是   | `BTREE` | `id`                                  |    6 | —    |

#### 外键约束

| 约束名                   | 字段        | 引用表                | 引用字段 | 更新规则   | 删除规则   |
| ------------------------ | ----------- | --------------------- | -------- | ---------- | ---------- |
| `message_logs_plugin_fk` | `plugin_id` | `integration_plugins` | `id`     | `RESTRICT` | `SET NULL` |

### 2.37 `migrations`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`224`
- 数据大小：`48 KB`
- 索引大小：`0 B`
- 自增值：`245`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段        | 类型               | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------- | ------------------ | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`        | `int(10) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `migration` | `varchar(255)`     | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `batch`     | `int(11)`          | 否   | —      | —   | —              | —       | —                  | —    |

#### 索引

| 索引名    | 唯一 | 类型    | 字段 | 基数 | 注释 |
| --------- | ---- | ------- | ---- | ---: | ---- |
| `PRIMARY` | 是   | `BTREE` | `id` |  224 | —    |

#### 外键约束

无数据库级外键约束。

### 2.38 `notice_reads`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`2`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`175`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型                  | 可空 | 默认值              | 键  | 额外                        | 字符集 | 排序规则 | 注释 |
| ---: | ------------ | --------------------- | ---- | ------------------- | --- | --------------------------- | ------ | -------- | ---- |
|    1 | `id`         | `bigint(20) unsigned` | 否   | —                   | PRI | auto_increment              | —      | —        | —    |
|    2 | `user_id`    | `bigint(20) unsigned` | 否   | —                   | MUL | —                           | —      | —        | —    |
|    3 | `article_id` | `bigint(20) unsigned` | 否   | —                   | MUL | —                           | —      | —        | —    |
|    4 | `read_at`    | `timestamp`           | 否   | `CURRENT_TIMESTAMP` | —   | on update CURRENT_TIMESTAMP | —      | —        | —    |
|    5 | `created_at` | `timestamp`           | 否   | `CURRENT_TIMESTAMP` | —   | —                           | —      | —        | —    |

#### 索引

| 索引名                                   | 唯一 | 类型    | 字段                    | 基数 | 注释 |
| ---------------------------------------- | ---- | ------- | ----------------------- | ---: | ---- |
| `notice_reads_article_id_index`          | 否   | `BTREE` | `article_id`            |    2 | —    |
| `notice_reads_user_id_article_id_unique` | 是   | `BTREE` | `user_id`, `article_id` |    2 | —    |
| `PRIMARY`                                | 是   | `BTREE` | `id`                    |    2 | —    |

#### 外键约束

| 约束名                              | 字段         | 引用表             | 引用字段 | 更新规则   | 删除规则  |
| ----------------------------------- | ------------ | ------------------ | -------- | ---------- | --------- |
| `fk_stage2_notice_reads_article_id` | `article_id` | `content_articles` | `id`     | `RESTRICT` | `CASCADE` |
| `fk_stage2_notice_reads_user_id`    | `user_id`    | `users`            | `id`     | `RESTRICT` | `CASCADE` |

### 2.39 `notification_templates`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                      | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                      | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —    |
|    2 | `channel`                 | `varchar(20)`         | 否   | —        | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `code`                    | `varchar(64)`         | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `name`                    | `varchar(120)`        | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `description`             | `varchar(500)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `audience`                | `varchar(20)`         | 否   | `user`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `subject`                 | `varchar(255)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `content`                 | `longtext`            | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `variables_json`          | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|   10 | `provider_variables_json` | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|   11 | `provider_template_id`    | `varchar(120)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   12 | `is_enabled`              | `tinyint(1)`          | 否   | `1`      | —   | —              | —       | —                  | —    |
|   13 | `is_custom`               | `tinyint(1)`          | 否   | `0`      | —   | —              | —       | —                  | —    |
|   14 | `sort_order`              | `int(10) unsigned`    | 否   | `0`      | —   | —              | —       | —                  | —    |
|   15 | `created_at`              | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|   16 | `updated_at`              | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                  | 唯一 | 类型    | 字段                                | 基数 | 注释 |
| ------------------------------------------------------- | ---- | ------- | ----------------------------------- | ---: | ---- |
| `notification_templates_channel_audience_enabled_index` | 否   | `BTREE` | `channel`, `audience`, `is_enabled` |    0 | —    |
| `notification_templates_channel_code_unique`            | 是   | `BTREE` | `channel`, `code`                   |    0 | —    |
| `PRIMARY`                                               | 是   | `BTREE` | `id`                                |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.40 `oauth_providers`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`1 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                   | 类型                   | 可空 | 默认值                 | 键  | 额外           | 字符集  | 排序规则           | 注释                                                    |
| ---: | ---------------------- | ---------------------- | ---- | ---------------------- | --- | -------------- | ------- | ------------------ | ------------------------------------------------------- |
|    1 | `id`                   | `bigint(20) unsigned`  | 否   | —                      | PRI | auto_increment | —       | —                  | —                                                       |
|    2 | `code`                 | `varchar(50)`          | 否   | —                      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | 稳定标识，同时写进 user_social_bindings.provider        |
|    3 | `name`                 | `varchar(100)`         | 否   | —                      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 展示名                                                  |
|    4 | `driver`               | `varchar(20)`          | 否   | `oauth2`               | —   | —              | utf8mb4 | utf8mb4_unicode_ci | github&#124;oidc&#124;oauth2                            |
|    5 | `enabled`              | `tinyint(1)`           | 否   | `0`                    | MUL | —              | —       | —                  | —                                                       |
|    6 | `client_id`            | `varchar(255)`         | 否   | 空字符串               | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                       |
|    7 | `client_secret_cipher` | `varchar(512)`         | 否   | 空字符串               | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                       |
|    8 | `auth_url`             | `varchar(500)`         | 否   | 空字符串               | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                       |
|    9 | `token_url`            | `varchar(500)`         | 否   | 空字符串               | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                       |
|   10 | `userinfo_url`         | `varchar(500)`         | 否   | 空字符串               | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                       |
|   11 | `scopes`               | `varchar(255)`         | 否   | `openid profile email` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                       |
|   12 | `issuer`               | `varchar(500)`         | 否   | 空字符串               | —   | —              | utf8mb4 | utf8mb4_unicode_ci | OIDC 发现文档基址，留空按 auth_url 推导                 |
|   13 | `auto_register`        | `tinyint(1)`           | 否   | `1`                    | —   | —              | —       | —                  | 第三方身份未绑定且无同邮箱账号时自动注册                |
|   14 | `email_claim_enabled`  | `tinyint(1)`           | 否   | `0`                    | —   | —              | —       | —                  | 信任上游 email_verified 并按邮箱认领本地账号 / 自动注册 |
|   15 | `sort_order`           | `smallint(5) unsigned` | 否   | `0`                    | —   | —              | —       | —                  | —                                                       |
|   16 | `icon`                 | `varchar(100)`         | 否   | 空字符串               | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                       |
|   17 | `created_at`           | `timestamp`            | 是   | `NULL`                 | —   | —              | —       | —                  | —                                                       |
|   18 | `updated_at`           | `timestamp`            | 是   | `NULL`                 | —   | —              | —       | —                  | —                                                       |

#### 索引

| 索引名                             | 唯一 | 类型    | 字段                    | 基数 | 注释 |
| ---------------------------------- | ---- | ------- | ----------------------- | ---: | ---- |
| `oauth_providers_code_unique`      | 是   | `BTREE` | `code`                  |    0 | —    |
| `oauth_providers_enabled_sort_idx` | 否   | `BTREE` | `enabled`, `sort_order` |    0 | —    |
| `PRIMARY`                          | 是   | `BTREE` | `id`                    |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.41 `operation_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`859`
- 数据大小：`416 KB`
- 索引大小：`224 KB`
- 自增值：`168984`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型                  | 可空 | 默认值              | 键  | 额外           | 字符集  | 排序规则           | 注释              |
| ---: | ------------ | --------------------- | ---- | ------------------- | --- | -------------- | ------- | ------------------ | ----------------- |
|    1 | `id`         | `bigint(20) unsigned` | 否   | —                   | PRI | auto_increment | —       | —                  | —                 |
|    2 | `user_id`    | `bigint(20) unsigned` | 是   | `NULL`              | MUL | —              | —       | —                  | —                 |
|    3 | `user_type`  | `varchar(10)`         | 是   | `NULL`              | —   | —              | utf8mb4 | utf8mb4_unicode_ci | admin&#124;client |
|    4 | `action`     | `varchar(100)`        | 否   | —                   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                 |
|    5 | `module`     | `varchar(50)`         | 是   | `NULL`              | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                 |
|    6 | `subject_id` | `bigint(20) unsigned` | 是   | `NULL`              | —   | —              | —       | —                  | —                 |
|    7 | `context`    | `json`                | 是   | `NULL`              | —   | —              | —       | —                  | —                 |
|    8 | `ip_address` | `varchar(45)`         | 是   | `NULL`              | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                 |
|    9 | `created_at` | `timestamp`           | 否   | `CURRENT_TIMESTAMP` | MUL | —              | —       | —                  | —                 |

#### 索引

| 索引名                                      | 唯一 | 类型    | 字段                                       | 基数 | 注释 |
| ------------------------------------------- | ---- | ------- | ------------------------------------------ | ---: | ---- |
| `operation_logs_created_at_idx`             | 否   | `BTREE` | `created_at`                               |  261 | —    |
| `operation_logs_module_created_at_index`    | 否   | `BTREE` | `module`, `created_at`                     |  361 | —    |
| `operation_logs_module_subject_created_idx` | 否   | `BTREE` | `module`, `subject_id`, `created_at`, `id` |  859 | —    |
| `operation_logs_user_created_at_idx`        | 否   | `BTREE` | `user_id`, `created_at`                    |  470 | —    |
| `operation_logs_user_type_created_at_idx`   | 否   | `BTREE` | `user_id`, `user_type`, `created_at`       |  470 | —    |
| `PRIMARY`                                   | 是   | `BTREE` | `id`                                       |  832 | —    |

#### 外键约束

无数据库级外键约束。

### 2.42 `orders`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`194`
- 数据大小：`144 KB`
- 索引大小：`176 KB`
- 自增值：`3625`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                      | 类型                  | 可空 | 默认值         | 键  | 额外           | 字符集  | 排序规则           | 注释                                                  |
| ---: | ------------------------- | --------------------- | ---- | -------------- | --- | -------------- | ------- | ------------------ | ----------------------------------------------------- |
|    1 | `id`                      | `bigint(20) unsigned` | 否   | —              | PRI | auto_increment | —       | —                  | —                                                     |
|    2 | `order_no`                | `varchar(32)`         | 否   | —              | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                     |
|    3 | `user_id`                 | `bigint(20) unsigned` | 否   | —              | MUL | —              | —       | —                  | —                                                     |
|    4 | `product_id`              | `bigint(20) unsigned` | 是   | `NULL`         | MUL | —              | —       | —                  | —                                                     |
|    5 | `product_spec_snapshot`   | `varchar(200)`        | 是   | `NULL`         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                     |
|    6 | `product_type_snapshot`   | `varchar(50)`         | 是   | `NULL`         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                     |
|    7 | `service_id`              | `bigint(20) unsigned` | 是   | `NULL`         | MUL | —              | —       | —                  | —                                                     |
|    8 | `type`                    | `varchar(20)`         | 否   | —              | —   | —              | utf8mb4 | utf8mb4_unicode_ci | new&#124;renew&#124;upgrade&#124;downgrade            |
|    9 | `coupon_id`               | `bigint(20) unsigned` | 是   | `NULL`         | MUL | —              | —       | —                  | —                                                     |
|   10 | `user_coupon_id`          | `bigint(20) unsigned` | 是   | `NULL`         | MUL | —              | —       | —                  | —                                                     |
|   11 | `coupon_code`             | `varchar(50)`         | 是   | `NULL`         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                     |
|   12 | `amount`                  | `decimal(12,2)`       | 否   | —              | —   | —              | —       | —                  | —                                                     |
|   13 | `currency`                | `varchar(3)`          | 否   | `CNY`          | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                     |
|   14 | `discount`                | `decimal(12,2)`       | 否   | `0.00`         | —   | —              | —       | —                  | —                                                     |
|   15 | `paid_amount`             | `decimal(12,2)`       | 否   | `0.00`         | —   | —              | —       | —                  | —                                                     |
|   16 | `billing_cycle`           | `varchar(20)`         | 是   | `NULL`         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                     |
|   17 | `quantity`                | `int(10) unsigned`    | 否   | `1`            | —   | —              | —       | —                  | —                                                     |
|   18 | `config_snapshot`         | `json`                | 是   | `NULL`         | —   | —              | —       | —                  | —                                                     |
|   19 | `config_pricing_snapshot` | `json`                | 是   | `NULL`         | —   | —              | —       | —                  | —                                                     |
|   20 | `coupon_snapshot`         | `json`                | 是   | `NULL`         | —   | —              | —       | —                  | —                                                     |
|   21 | `service_snapshot`        | `json`                | 是   | `NULL`         | —   | —              | —       | —                  | 服务实例快照：{instance_id, hostname}                 |
|   22 | `status`                  | `tinyint(4)`          | 否   | `0`            | MUL | —              | —       | —                  | 0=待付款 1=已付款 2=开通中 3=已完成 4=已取消 5=已退款 |
|   23 | `paid_at`                 | `timestamp`           | 是   | `NULL`         | —   | —              | —       | —                  | —                                                     |
|   24 | `deleted_at`              | `timestamp`           | 是   | `NULL`         | —   | —              | —       | —                  | —                                                     |
|   25 | `created_at`              | `timestamp`           | 是   | `NULL`         | MUL | —              | —       | —                  | —                                                     |
|   26 | `updated_at`              | `timestamp`           | 是   | `NULL`         | —   | —              | —       | —                  | —                                                     |
|   27 | `remark`                  | `varchar(255)`        | 是   | `NULL`         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 备注                                                  |
|   28 | `operator`                | `varchar(50)`         | 是   | `NULL`         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作人                                                |
|   29 | `trace_id`                | `varchar(64)`         | 是   | `NULL`         | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 链路追踪号                                            |
|   30 | `projection_type`         | `varchar(32)`         | 否   | `provisioning` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 内部投影类型：provisioning=开通投影                   |

#### 索引

| 索引名                              | 唯一 | 类型    | 字段                                 | 基数 | 注释 |
| ----------------------------------- | ---- | ------- | ------------------------------------ | ---: | ---- |
| `orders_coupon_id_idx`              | 否   | `BTREE` | `coupon_id`                          |   27 | —    |
| `orders_created_at_idx`             | 否   | `BTREE` | `created_at`                         |  132 | —    |
| `orders_order_no_unique`            | 是   | `BTREE` | `order_no`                           |  194 | —    |
| `orders_product_id_idx`             | 否   | `BTREE` | `product_id`                         |  139 | —    |
| `orders_projection_type_idx`        | 否   | `BTREE` | `projection_type`                    |    1 | —    |
| `orders_service_status_id_idx`      | 否   | `BTREE` | `service_id`, `status`, `id`         |  194 | —    |
| `orders_status_type_created_at_idx` | 否   | `BTREE` | `status`, `type`, `created_at`, `id` |  194 | —    |
| `orders_trace_id_idx`               | 否   | `BTREE` | `trace_id`                           |   43 | —    |
| `orders_user_coupon_id_idx`         | 否   | `BTREE` | `user_coupon_id`                     |   27 | —    |
| `orders_user_id_index`              | 否   | `BTREE` | `user_id`                            |  173 | —    |
| `orders_user_status_id_idx`         | 否   | `BTREE` | `user_id`, `status`, `id`            |  194 | —    |
| `PRIMARY`                           | 是   | `BTREE` | `id`                                 |  194 | —    |

#### 外键约束

| 约束名                            | 字段             | 引用表         | 引用字段 | 更新规则   | 删除规则   |
| --------------------------------- | ---------------- | -------------- | -------- | ---------- | ---------- |
| `fk_stage2_orders_coupon_id`      | `coupon_id`      | `coupons`      | `id`     | `RESTRICT` | `SET NULL` |
| `fk_stage2_orders_product_id`     | `product_id`     | `products`     | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_stage2_orders_service_id`     | `service_id`     | `services`     | `id`     | `RESTRICT` | `SET NULL` |
| `fk_stage2_orders_user_coupon_id` | `user_coupon_id` | `user_coupons` | `id`     | `RESTRICT` | `SET NULL` |
| `fk_stage2_orders_user_id`        | `user_id`        | `users`        | `id`     | `RESTRICT` | `RESTRICT` |

### 2.43 `password_reset_tokens`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`0 B`
- 自增值：—
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型           | 可空 | 默认值 | 键  | 额外 | 字符集  | 排序规则           | 注释 |
| ---: | ------------ | -------------- | ---- | ------ | --- | ---- | ------- | ------------------ | ---- |
|    1 | `email`      | `varchar(255)` | 否   | —      | PRI | —    | utf8mb4 | utf8mb4_unicode_ci | —    |
|    2 | `token`      | `varchar(255)` | 否   | —      | —   | —    | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `created_at` | `timestamp`    | 是   | `NULL` | —   | —    | —       | —                  | —    |

#### 索引

| 索引名    | 唯一 | 类型    | 字段    | 基数 | 注释 |
| --------- | ---- | ------- | ------- | ---: | ---- |
| `PRIMARY` | 是   | `BTREE` | `email` |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.44 `payments`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`75`
- 数据大小：`48 KB`
- 索引大小：`160 KB`
- 自增值：`443`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：第三方支付记录表，仅记录真实外部资金流入和退款状态，不记录余额/免费/手工开服

#### 字段

| 序号 | 字段             | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                                          |
| ---: | ---------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | --------------------------------------------- |
|    1 | `id`             | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | 支付记录自增主键                              |
|    2 | `payment_no`     | `varchar(32)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | 内部支付单号                                  |
|    3 | `user_id`        | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | 支付用户ID                                    |
|    4 | `order_id`       | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | 内部订单/开通投影ID，仅用于流程追踪           |
|    5 | `invoice_id`     | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | 关联账单ID                                    |
|    6 | `plugin_id`      | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                                             |
|    7 | `gateway_key`    | `varchar(120)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                             |
|    8 | `trade_no`       | `varchar(100)`        | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方交易号                                  |
|    9 | `amount`         | `decimal(12,2)`       | 否   | —      | —   | —              | —       | —                  | 第三方支付金额                                |
|   10 | `fee_amount`     | `decimal(14,2)`       | 是   | `NULL` | —   | —              | —       | —                  | 渠道手续费，NULL=渠道未回传                   |
|   11 | `settled_amount` | `decimal(14,2)`       | 是   | `NULL` | —   | —              | —       | —                  | 渠道实际结算金额，NULL=渠道未回传             |
|   12 | `currency`       | `varchar(3)`          | 否   | `CNY`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                             |
|   13 | `status`         | `tinyint(4)`          | 否   | `0`    | MUL | —              | —       | —                  | 支付状态：0待支付 1成功 2失败 3已退款 4已取消 |
|   14 | `callback_raw`   | `json`                | 是   | `NULL` | —   | —              | —       | —                  | 最近一次回调原始载荷 JSON                     |
|   15 | `paid_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 第三方确认支付时间                            |
|   16 | `deleted_at`     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                             |
|   17 | `created_at`     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 创建时间                                      |
|   18 | `updated_at`     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 更新时间                                      |
|   19 | `remark`         | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 支付备注                                      |
|   20 | `operator`       | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作人快照                                    |
|   21 | `trace_id`       | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 链路追踪号                                    |

#### 索引

| 索引名                                   | 唯一 | 类型    | 字段                                       | 基数 | 注释 |
| ---------------------------------------- | ---- | ------- | ------------------------------------------ | ---: | ---- |
| `payments_invoice_gateway_status_id_idx` | 否   | `BTREE` | `invoice_id`, `status`, `id`               |   65 | —    |
| `payments_invoice_status_created_at_idx` | 否   | `BTREE` | `invoice_id`, `status`, `created_at`, `id` |   65 | —    |
| `payments_order_status_idx`              | 否   | `BTREE` | `order_id`, `status`                       |   45 | —    |
| `payments_payment_no_unique`             | 是   | `BTREE` | `payment_no`                               |   65 | —    |
| `payments_plugin_status_paid_idx`        | 否   | `BTREE` | `plugin_id`, `status`, `paid_at`           |   26 | —    |
| `payments_plugin_trade_unique`           | 是   | `BTREE` | `plugin_id`, `gateway_key`, `trade_no`     |   43 | —    |
| `payments_status_paid_at_idx`            | 否   | `BTREE` | `status`, `paid_at`                        |   26 | —    |
| `payments_trace_id_idx`                  | 否   | `BTREE` | `trace_id`                                 |   65 | —    |
| `payments_trade_no_index`                | 否   | `BTREE` | `trade_no`                                 |   40 | —    |
| `payments_user_status_created_idx`       | 否   | `BTREE` | `user_id`, `status`, `created_at`          |   62 | —    |
| `PRIMARY`                                | 是   | `BTREE` | `id`                                       |   65 | —    |

#### 外键约束

| 约束名                        | 字段         | 引用表                | 引用字段 | 更新规则   | 删除规则   |
| ----------------------------- | ------------ | --------------------- | -------- | ---------- | ---------- |
| `fk_payments_invoice_id`      | `invoice_id` | `invoices`            | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_payments_user_id`         | `user_id`    | `users`               | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_stage2_payments_order_id` | `order_id`   | `orders`              | `id`     | `RESTRICT` | `SET NULL` |
| `payments_plugin_fk`          | `plugin_id`  | `integration_plugins` | `id`     | `RESTRICT` | `SET NULL` |

### 2.45 `payment_callbacks`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`24`
- 数据大小：`16 KB`
- 索引大小：`96 KB`
- 自增值：`514`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：支付回调审计表，保存第三方通知、查询、退款等回调验签结果

#### 字段

| 序号 | 字段               | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                             |
| ---: | ------------------ | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | -------------------------------- |
|    1 | `id`               | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | 支付回调自增主键                 |
|    2 | `payment_id`       | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | 关联支付记录ID                   |
|    3 | `plugin_id`        | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                                |
|    4 | `gateway_key`      | `varchar(120)`        | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                                |
|    5 | `callback_type`    | `varchar(20)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 回调类型：notify/query/refund 等 |
|    6 | `gateway_trade_no` | `varchar(100)`        | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方交易号                     |
|    7 | `payload_json`     | `json`                | 是   | `NULL` | —   | —              | —       | —                  | 回调载荷 JSON                    |
|    8 | `is_verified`      | `tinyint(4)`          | 否   | `0`    | MUL | —              | —       | —                  | 验签结果：0未通过/未验签 1已通过 |
|    9 | `received_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 收到回调时间                     |
|   10 | `remark`           | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 回调备注或处理说明               |
|   11 | `operator`         | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作人快照                       |
|   12 | `trace_id`         | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 链路追踪号                       |
|   13 | `created_at`       | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 创建时间                         |
|   14 | `updated_at`       | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 更新时间                         |

#### 索引

| 索引名                                    | 唯一 | 类型    | 字段                          | 基数 | 注释 |
| ----------------------------------------- | ---- | ------- | ----------------------------- | ---: | ---- |
| `payment_callbacks_gateway_key_idx`       | 否   | `BTREE` | `gateway_key`, `received_at`  |    7 | —    |
| `payment_callbacks_gateway_trade_no_idx`  | 否   | `BTREE` | `gateway_trade_no`            |   13 | —    |
| `payment_callbacks_payment_type_unique`   | 是   | `BTREE` | `payment_id`, `callback_type` |   24 | —    |
| `payment_callbacks_plugin_received_idx`   | 否   | `BTREE` | `plugin_id`, `received_at`    |    6 | —    |
| `payment_callbacks_trace_id_idx`          | 否   | `BTREE` | `trace_id`                    |   10 | —    |
| `payment_callbacks_verified_received_idx` | 否   | `BTREE` | `is_verified`, `received_at`  |    8 | —    |
| `PRIMARY`                                 | 是   | `BTREE` | `id`                          |   24 | —    |

#### 外键约束

| 约束名                            | 字段         | 引用表                | 引用字段 | 更新规则   | 删除规则   |
| --------------------------------- | ------------ | --------------------- | -------- | ---------- | ---------- |
| `fk_payment_callbacks_payment_id` | `payment_id` | `payments`            | `id`     | `RESTRICT` | `CASCADE`  |
| `payment_callbacks_plugin_fk`     | `plugin_id`  | `integration_plugins` | `id`     | `RESTRICT` | `SET NULL` |

### 2.46 `payment_methods`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`2`
- 数据大小：`104 B`
- 索引大小：`4 KB`
- 自增值：`3`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | -------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `method_key`   | `varchar(50)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `display_name` | `varchar(50)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `icon`         | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `description`  | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `enabled`      | `tinyint(1)`          | 否   | `1`    | MUL | —              | —       | —                  | —    |
|    7 | `sort_order`   | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | —    |
|    8 | `created_at`   | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    9 | `updated_at`   | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                               | 唯一 | 类型    | 字段                    | 基数 | 注释 |
| ------------------------------------ | ---- | ------- | ----------------------- | ---: | ---- |
| `payment_methods_enabled_sort_index` | 否   | `BTREE` | `enabled`, `sort_order` |    0 | —    |
| `payment_methods_method_key_unique`  | 是   | `BTREE` | `method_key`            |    2 | —    |
| `PRIMARY`                            | 是   | `BTREE` | `id`                    |    2 | —    |

#### 外键约束

无数据库级外键约束。

### 2.47 `payment_reconciliations`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`2 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                   | 类型                  | 可空 | 默认值      | 键  | 额外           | 字符集  | 排序规则           | 注释                                     |
| ---: | ---------------------- | --------------------- | ---- | ----------- | --- | -------------- | ------- | ------------------ | ---------------------------------------- |
|    1 | `id`                   | `bigint(20) unsigned` | 否   | —           | PRI | auto_increment | —       | —                  | —                                        |
|    2 | `gateway_key`          | `varchar(50)`         | 否   | —           | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 渠道标识，与 payments.gateway_key 同口径 |
|    3 | `period_start`         | `datetime`            | 否   | —           | —   | —              | —       | —                  | 对账区间起                               |
|    4 | `period_end`           | `datetime`            | 否   | —           | —   | —              | —       | —                  | 对账区间止                               |
|    5 | `source`               | `varchar(20)`         | 否   | `file`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 数据来源：file=导入结算单                |
|    6 | `file_name`            | `varchar(255)`        | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                        |
|    7 | `file_sha256`          | `varchar(64)`         | 是   | `NULL`      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 结算单指纹，用于识别重复导入             |
|    8 | `format`               | `varchar(30)`         | 否   | `generic`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 解析器标识                               |
|    9 | `channel_rows`         | `int(10) unsigned`    | 否   | `0`         | —   | —              | —       | —                  | 账单行数                                 |
|   10 | `local_rows`           | `int(10) unsigned`    | 否   | `0`         | —   | —              | —       | —                  | 我方同期成功支付笔数                     |
|   11 | `matched_rows`         | `int(10) unsigned`    | 否   | `0`         | —   | —              | —       | —                  | —                                        |
|   12 | `amount_mismatch_rows` | `int(10) unsigned`    | 否   | `0`         | —   | —              | —       | —                  | —                                        |
|   13 | `channel_only_rows`    | `int(10) unsigned`    | 否   | `0`         | —   | —              | —       | —                  | 渠道有我方无：掉单/漏记                  |
|   14 | `local_only_rows`      | `int(10) unsigned`    | 否   | `0`         | —   | —              | —       | —                  | 我方有渠道无：虚记/退款未同步            |
|   15 | `channel_total_amount` | `decimal(14,2)`       | 否   | `0.00`      | —   | —              | —       | —                  | —                                        |
|   16 | `local_total_amount`   | `decimal(14,2)`       | 否   | `0.00`      | —   | —              | —       | —                  | —                                        |
|   17 | `diff_total_amount`    | `decimal(14,2)`       | 否   | `0.00`      | —   | —              | —       | —                  | 渠道合计 − 我方合计                      |
|   18 | `status`               | `varchar(20)`         | 否   | `completed` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | completed=比对完成                       |
|   19 | `operator`             | `varchar(100)`        | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                        |
|   20 | `trace_id`             | `varchar(64)`         | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                        |
|   21 | `remark`               | `varchar(500)`        | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                        |
|   22 | `created_at`           | `timestamp`           | 是   | `NULL`      | —   | —              | —       | —                  | —                                        |
|   23 | `updated_at`           | `timestamp`           | 是   | `NULL`      | —   | —              | —       | —                  | —                                        |

#### 索引

| 索引名                                         | 唯一 | 类型    | 字段                                        | 基数 | 注释 |
| ---------------------------------------------- | ---- | ------- | ------------------------------------------- | ---: | ---- |
| `payment_reconciliations_file_sha256_index`    | 否   | `BTREE` | `file_sha256`                               |    0 | —    |
| `payment_reconciliations_gateway_period_index` | 否   | `BTREE` | `gateway_key`, `period_start`, `period_end` |    0 | —    |
| `PRIMARY`                                      | 是   | `BTREE` | `id`                                        |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.48 `payment_reconciliation_items`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`2 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                             |
| ---: | ------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | -------------------------------- |
|    1 | `id`                | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                                |
|    2 | `reconciliation_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —                                |
|    3 | `mismatch_type`     | `varchar(30)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                |
|    4 | `payment_no`        | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 我方支付单号，渠道单边时可能为空 |
|    5 | `trade_no`          | `varchar(128)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 渠道交易号                       |
|    6 | `channel_amount`    | `decimal(14,2)`       | 是   | `NULL` | —   | —              | —       | —                  | —                                |
|    7 | `local_amount`      | `decimal(14,2)`       | 是   | `NULL` | —   | —              | —       | —                  | —                                |
|    8 | `diff_amount`       | `decimal(14,2)`       | 否   | `0.00` | —   | —              | —       | —                  | 渠道 − 我方                      |
|    9 | `paid_at`           | `datetime`            | 是   | `NULL` | —   | —              | —       | —                  | —                                |
|   10 | `detail`            | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 原始异常说明，如重复单号、脏数据 |
|   11 | `resolved_at`       | `datetime`            | 是   | `NULL` | MUL | —              | —       | —                  | —                                |
|   12 | `resolved_by`       | `varchar(100)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                |
|   13 | `resolve_note`      | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                |
|   14 | `created_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                |
|   15 | `updated_at`        | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                |

#### 索引

| 索引名                                           | 唯一 | 类型    | 字段                                 | 基数 | 注释 |
| ------------------------------------------------ | ---- | ------- | ------------------------------------ | ---: | ---- |
| `payment_reconciliation_items_batch_type_index`  | 否   | `BTREE` | `reconciliation_id`, `mismatch_type` |    0 | —    |
| `payment_reconciliation_items_payment_no_index`  | 否   | `BTREE` | `payment_no`                         |    0 | —    |
| `payment_reconciliation_items_resolved_at_index` | 否   | `BTREE` | `resolved_at`                        |    0 | —    |
| `PRIMARY`                                        | 是   | `BTREE` | `id`                                 |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.49 `personal_access_tokens`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`48`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`245`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段             | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ---------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`             | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `tokenable_type` | `varchar(255)`        | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `tokenable_id`   | `bigint(20) unsigned` | 否   | —      | —   | —              | —       | —                  | —    |
|    4 | `name`           | `text`                | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `token`          | `varchar(64)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `abilities`      | `text`                | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `last_used_at`   | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    8 | `expires_at`     | `timestamp`           | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    9 | `created_at`     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   10 | `updated_at`     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                     | 唯一 | 类型    | 字段                             | 基数 | 注释 |
| ---------------------------------------------------------- | ---- | ------- | -------------------------------- | ---: | ---- |
| `personal_access_tokens_expires_at_index`                  | 否   | `BTREE` | `expires_at`                     |    3 | —    |
| `personal_access_tokens_tokenable_type_tokenable_id_index` | 否   | `BTREE` | `tokenable_type`, `tokenable_id` |   44 | —    |
| `personal_access_tokens_token_unique`                      | 是   | `BTREE` | `token`                          |   45 | —    |
| `PRIMARY`                                                  | 是   | `BTREE` | `id`                             |   45 | —    |

#### 外键约束

无数据库级外键约束。

### 2.50 `products`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`440`
- 数据大小：`96 KB`
- 索引大小：`64 KB`
- 自增值：`2046`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：商品表，记录可售卖产品的分类、定价、库存、上游绑定和开通策略

#### 字段

| 序号 | 字段                        | 类型                  | 可空 | 默认值      | 键  | 额外           | 字符集  | 排序规则           | 注释                                                              |
| ---: | --------------------------- | --------------------- | ---- | ----------- | --- | -------------- | ------- | ------------------ | ----------------------------------------------------------------- |
|    1 | `id`                        | `bigint(20) unsigned` | 否   | —           | PRI | auto_increment | —       | —                  | 商品自增主键                                                      |
|    2 | `product_group_id`          | `bigint(20) unsigned` | 是   | `NULL`      | MUL | —              | —       | —                  | 当前所属商品分组ID                                                |
|    3 | `service_type_code`         | `varchar(50)`         | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 服务类型代码，用于前后端能力分流                                  |
|    4 | `product_type`              | `varchar(30)`         | 否   | —           | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 商品类型：vps/dedicated/hosting/domain/other                      |
|    5 | `console_template`          | `varchar(32)`         | 否   | `compute`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 用户控制台模板：compute / port_mapping / cdn                      |
|    6 | `custom_display_name`       | `varchar(190)`        | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 自定义展示名称                                                    |
|    7 | `remark`                    | `varchar(255)`        | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 商品备注                                                          |
|    8 | `description`               | `text`                | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 商品描述 HTML：卡片式前台展示用，留空时按规格维度自动生成         |
|    9 | `description_sync_enabled`  | `tinyint(4)`          | 否   | `0`         | MUL | —              | —       | —                  | 商品描述自动同步上游开关：1=参与定时同步                          |
|   10 | `description_synced_at`     | `timestamp`           | 是   | `NULL`      | —   | —              | —       | —                  | 上游商品描述最近同步时间，为空表示从未同步                        |
|   11 | `pricing`                   | `json`                | 否   | —           | —   | —              | —       | —                  | 周期价格 JSON，如 monthly/quarterly/annually                      |
|   12 | `cpu_model`                 | `varchar(120)`        | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | CPU 型号（分组批量设置，展示优先级高于目录绑定）                  |
|   13 | `cpu_turbo`                 | `varchar(40)`         | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | CPU 睿频（如 3.8GHz）                                             |
|   14 | `setup_fee`                 | `decimal(12,2)`       | 否   | `0.00`      | —   | —              | —       | —                  | 初装费                                                            |
|   15 | `setup_fees`                | `json`                | 是   | `NULL`      | —   | —              | —       | —                  | 每周期独立初装费 {"monthly":"10.00"}；未配置周期回落 setup_fee 列 |
|   16 | `config_options`            | `json`                | 是   | `NULL`      | —   | —              | —       | —                  | 可选配置项 JSON                                                   |
|   17 | `purchase_requires`         | `json`                | 是   | `NULL`      | —   | —              | —       | —                  | 购买限制 JSON，如实名认证、手机号要求                             |
|   18 | `stock`                     | `int(11)`             | 否   | `-1`        | —   | —              | —       | —                  | 库存数量，-1 表示不限                                             |
|   19 | `allow_qty`                 | `tinyint(4)`          | 否   | `0`         | —   | —              | —       | —                  | 是否允许一次购买多件：0 否 1 是                                   |
|   20 | `pay_type`                  | `varchar(20)`         | 否   | `recurring` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 付款类型：recurring/free/onetime/day/hour（对齐魔方 pay_type）    |
|   21 | `referral_reward_rate`      | `decimal(5,2)`        | 是   | `NULL`      | —   | —              | —       | —                  | 商品级推介佣金率（百分比）；NULL = 跟随会员等级/全局费率          |
|   22 | `stock_synced_at`           | `timestamp`           | 是   | `NULL`      | MUL | —              | —       | —                  | 上游库存最近同步时间，为空表示从未同步                            |
|   23 | `status`                    | `tinyint(4)`          | 否   | `1`         | —   | —              | —       | —                  | 商品状态：0下架 1上架                                             |
|   24 | `sort_order`                | `int(11)`             | 否   | `0`         | —   | —              | —       | —                  | 排序值，越小越靠前                                                |
|   25 | `auto_setup`                | `tinyint(4)`          | 否   | `0`         | —   | —              | —       | —                  | 是否自动开通：0手动 1自动                                         |
|   26 | `created_at`                | `timestamp`           | 是   | `NULL`      | —   | —              | —       | —                  | 创建时间                                                          |
|   27 | `updated_at`                | `timestamp`           | 是   | `NULL`      | —   | —              | —       | —                  | 更新时间                                                          |
|   28 | `deleted_at`                | `timestamp`           | 是   | `NULL`      | —   | —              | —       | —                  | 软删除时间                                                        |
|   29 | `product_discount_group_id` | `bigint(20) unsigned` | 是   | `NULL`      | —   | —              | —       | —                  | —                                                                 |
|   30 | `trial_enabled`             | `tinyint(4)`          | 否   | `0`         | —   | —              | —       | —                  | 是否提供试用 1=是                                                 |
|   31 | `trial_days`                | `int(11)`             | 否   | `0`         | —   | —              | —       | —                  | 试用时长（天），<=0 视为不提供                                    |
|   32 | `trial_price`               | `decimal(10,2)`       | 否   | `0.00`      | —   | —              | —       | —                  | 试用价，0=免费试用                                                |
|   33 | `trial_once_per_user`       | `tinyint(4)`          | 否   | `1`         | —   | —              | —       | —                  | 每用户仅可试用一次 1=是                                           |
|   34 | `trial_cycle_type`          | `varchar(8)`          | 否   | `day`       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 试用时长单位：day / hour                                          |
|   35 | `trial_max_per_user`        | `int(11)`             | 否   | `1`         | —   | —              | —       | —                  | 每人最多试用台数，0=不允许试用，-1=不限                           |
|   36 | `trial_num_rule`            | `tinyint(4)`          | 否   | `0`         | —   | —              | —       | —                  | 试用台数统计口径 1=只统计已开通服务 0=统计全部                    |
|   37 | `trial_conditions`          | `json`                | 是   | `NULL`      | —   | —              | —       | —                  | 试用资格：email/phone/wechat/realname 的数组子集                  |

#### 索引

| 索引名                                    | 唯一 | 类型    | 字段                                             | 基数 | 注释 |
| ----------------------------------------- | ---- | ------- | ------------------------------------------------ | ---: | ---- |
| `PRIMARY`                                 | 是   | `BTREE` | `id`                                             |  428 | —    |
| `products_description_sync_enabled_index` | 否   | `BTREE` | `description_sync_enabled`                       |    1 | —    |
| `products_group_status_sort_id_idx`       | 否   | `BTREE` | `product_group_id`, `status`, `sort_order`, `id` |  428 | —    |
| `products_stock_synced_at_index`          | 否   | `BTREE` | `stock_synced_at`                                |    3 | —    |
| `products_type_status_index`              | 否   | `BTREE` | `product_type`, `status`                         |   11 | —    |

#### 外键约束

| 约束名                      | 字段               | 引用表                 | 引用字段 | 更新规则   | 删除规则   |
| --------------------------- | ------------------ | ---------------------- | -------- | ---------- | ---------- |
| `products_product_group_fk` | `product_group_id` | `third_product_groups` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.51 `product_discount_groups`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`16 KB`
- 自增值：`7`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —    |
|    2 | `name`              | `varchar(50)`         | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `code`              | `varchar(30)`         | 否   | —        | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `min_discount_rate` | `decimal(5,2)`        | 否   | `100.00` | —   | —              | —       | —                  | —    |
|    5 | `cost_rate`         | `decimal(5,2)`        | 否   | `0.00`   | —   | —              | —       | —                  | —    |
|    6 | `status`            | `tinyint(4)`          | 否   | `1`      | —   | —              | —       | —                  | —    |
|    7 | `sort_order`        | `int(11)`             | 否   | `0`      | —   | —              | —       | —                  | —    |
|    8 | `remark`            | `varchar(255)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `created_at`        | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|   10 | `updated_at`        | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                | 唯一 | 类型    | 字段   | 基数 | 注释 |
| ------------------------------------- | ---- | ------- | ------ | ---: | ---- |
| `PRIMARY`                             | 是   | `BTREE` | `id`   |    0 | —    |
| `product_discount_groups_code_unique` | 是   | `BTREE` | `code` |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.52 `product_upstream_bindings`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`15`
- 数据大小：`16 KB`
- 索引大小：`96 KB`
- 自增值：`559`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                             | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | -------------------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                             | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `product_id`                     | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —    |
|    3 | `supplier_plugin_binding_id`     | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —    |
|    4 | `plugin_id`                      | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —    |
|    5 | `provider_key`                   | `varchar(120)`        | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `upstream_product_id`            | `varchar(120)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `upstream_product_snapshot_json` | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    8 | `option_schema_json`             | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    9 | `provision_policy_json`          | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   10 | `auto_setup`                     | `tinyint(1)`          | 否   | `0`    | —   | —              | —       | —                  | —    |
|   11 | `status`                         | `tinyint(3) unsigned` | 否   | `1`    | —   | —              | —       | —                  | —    |
|   12 | `last_synced_at`                 | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   13 | `last_sync_error`                | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   14 | `backfill_batch_id`              | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   15 | `created_at`                     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   16 | `updated_at`                     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                         | 唯一 | 类型    | 字段                                                              | 基数 | 注释 |
| -------------------------------------------------------------- | ---- | ------- | ----------------------------------------------------------------- | ---: | ---- |
| `PRIMARY`                                                      | 是   | `BTREE` | `id`                                                              |   15 | —    |
| `product_upstream_backfill_batch_idx`                          | 否   | `BTREE` | `backfill_batch_id`                                               |    1 | —    |
| `product_upstream_bindings_supplier_plugin_binding_id_foreign` | 否   | `BTREE` | `supplier_plugin_binding_id`                                      |   15 | —    |
| `product_upstream_plugin_status_idx`                           | 否   | `BTREE` | `plugin_id`, `status`                                             |    3 | —    |
| `product_upstream_product_status_idx`                          | 否   | `BTREE` | `product_id`, `status`                                            |   15 | —    |
| `product_upstream_provider_status_idx`                         | 否   | `BTREE` | `provider_key`, `status`                                          |    2 | —    |
| `product_upstream_unique`                                      | 是   | `BTREE` | `product_id`, `supplier_plugin_binding_id`, `upstream_product_id` |   15 | —    |

#### 外键约束

| 约束名                                                         | 字段                         | 引用表                     | 引用字段 | 更新规则   | 删除规则   |
| -------------------------------------------------------------- | ---------------------------- | -------------------------- | -------- | ---------- | ---------- |
| `product_upstream_bindings_plugin_id_foreign`                  | `plugin_id`                  | `integration_plugins`      | `id`     | `RESTRICT` | `RESTRICT` |
| `product_upstream_bindings_product_id_foreign`                 | `product_id`                 | `products`                 | `id`     | `RESTRICT` | `RESTRICT` |
| `product_upstream_bindings_supplier_plugin_binding_id_foreign` | `supplier_plugin_binding_id` | `supplier_plugin_bindings` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.53 `recharge_records`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`9`
- 数据大小：`16 KB`
- 索引大小：`144 KB`
- 自增值：`25`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                        | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                                                                         |
| ---: | --------------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---------------------------------------------------------------------------- |
|    1 | `id`                        | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                                                                            |
|    2 | `record_no`                 | `varchar(32)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                            |
|    3 | `user_id`                   | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —                                                                            |
|    4 | `order_id`                  | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                                                                            |
|    5 | `invoice_id`                | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                                                                            |
|    6 | `payment_id`                | `bigint(20) unsigned` | 是   | `NULL` | UNI | —              | —       | —                  | —                                                                            |
|    7 | `account_transaction_id`    | `bigint(20) unsigned` | 是   | `NULL` | UNI | —              | —       | —                  | —                                                                            |
|    8 | `refund_id`                 | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                                                                            |
|    9 | `origin_recharge_record_id` | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                                                                            |
|   10 | `scene`                     | `varchar(30)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 业务场景：recharge=支付充值 admin_recharge=管理员充值 refund=退款 等         |
|   11 | `direction`                 | `varchar(8)`          | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 资金方向：in=入账 out=出账                                                   |
|   12 | `amount`                    | `decimal(12,2)`       | 否   | —      | —   | —              | —       | —                  | —                                                                            |
|   13 | `currency`                  | `varchar(3)`          | 否   | `CNY`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                            |
|   14 | `entry_type`                | `varchar(30)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 入账类型：third_party_payment/manual_recharge/account_recharge/refund_offset |
|   15 | `remark`                    | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                            |
|   16 | `operator_type`             | `varchar(30)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                            |
|   17 | `operator_id`               | `bigint(20) unsigned` | 是   | `NULL` | —   | —              | —       | —                  | —                                                                            |
|   18 | `operator_name`             | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                            |
|   19 | `trace_id`                  | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                            |
|   20 | `created_at`                | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                                                            |
|   21 | `updated_at`                | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                                                            |

#### 索引

| 索引名                                                | 唯一 | 类型    | 字段                              | 基数 | 注释 |
| ----------------------------------------------------- | ---- | ------- | --------------------------------- | ---: | ---- |
| `PRIMARY`                                             | 是   | `BTREE` | `id`                              |    9 | —    |
| `recharge_records_account_transaction_id_unique`      | 是   | `BTREE` | `account_transaction_id`          |    1 | —    |
| `recharge_records_invoice_id_id_index`                | 否   | `BTREE` | `invoice_id`, `id`                |    9 | —    |
| `recharge_records_order_id_id_index`                  | 否   | `BTREE` | `order_id`, `id`                  |    9 | —    |
| `recharge_records_origin_recharge_record_id_id_index` | 否   | `BTREE` | `origin_recharge_record_id`, `id` |    9 | —    |
| `recharge_records_payment_id_unique`                  | 是   | `BTREE` | `payment_id`                      |    9 | —    |
| `recharge_records_record_no_unique`                   | 是   | `BTREE` | `record_no`                       |    9 | —    |
| `recharge_records_refund_id_foreign`                  | 否   | `BTREE` | `refund_id`                       |    1 | —    |
| `recharge_records_trace_id_index`                     | 否   | `BTREE` | `trace_id`                        |    9 | —    |
| `recharge_records_user_id_created_at_index`           | 否   | `BTREE` | `user_id`, `created_at`           |    9 | —    |

#### 外键约束

| 约束名                                               | 字段                        | 引用表                 | 引用字段 | 更新规则   | 删除规则   |
| ---------------------------------------------------- | --------------------------- | ---------------------- | -------- | ---------- | ---------- |
| `recharge_records_account_transaction_id_foreign`    | `account_transaction_id`    | `account_transactions` | `id`     | `RESTRICT` | `SET NULL` |
| `recharge_records_invoice_id_foreign`                | `invoice_id`                | `invoices`             | `id`     | `RESTRICT` | `SET NULL` |
| `recharge_records_order_id_foreign`                  | `order_id`                  | `orders`               | `id`     | `RESTRICT` | `SET NULL` |
| `recharge_records_origin_recharge_record_id_foreign` | `origin_recharge_record_id` | `recharge_records`     | `id`     | `RESTRICT` | `SET NULL` |
| `recharge_records_payment_id_foreign`                | `payment_id`                | `payments`             | `id`     | `RESTRICT` | `SET NULL` |
| `recharge_records_refund_id_foreign`                 | `refund_id`                 | `refunds`              | `id`     | `RESTRICT` | `SET NULL` |
| `recharge_records_user_id_foreign`                   | `user_id`                   | `users`                | `id`     | `RESTRICT` | `RESTRICT` |

### 2.54 `referral_account_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`64 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                         | 类型                  | 可空 | 默认值              | 键  | 额外           | 字符集  | 排序规则           | 注释                                                                                                 |
| ---: | ---------------------------- | --------------------- | ---- | ------------------- | --- | -------------- | ------- | ------------------ | ---------------------------------------------------------------------------------------------------- |
|    1 | `id`                         | `bigint(20) unsigned` | 否   | —                   | PRI | auto_increment | —       | —                  | —                                                                                                    |
|    2 | `user_id`                    | `bigint(20) unsigned` | 否   | —                   | MUL | —              | —       | —                  | —                                                                                                    |
|    3 | `event_type`                 | `varchar(30)`         | 否   | —                   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | reward_frozen&#124;reward_released&#124;withdraw_apply&#124;withdraw_approved&#124;withdraw_rejected |
|    4 | `change_amount`              | `decimal(12,2)`       | 否   | —                   | —   | —              | —       | —                  | 正=增加 负=减少                                                                                      |
|    5 | `frozen_balance`             | `decimal(12,2)`       | 否   | `0.00`              | —   | —              | —       | —                  | —                                                                                                    |
|    6 | `available_balance`          | `decimal(12,2)`       | 否   | `0.00`              | —   | —              | —       | —                  | —                                                                                                    |
|    7 | `pending_withdrawal_balance` | `decimal(12,2)`       | 否   | `0.00`              | —   | —              | —       | —                  | —                                                                                                    |
|    8 | `withdrawn_balance`          | `decimal(12,2)`       | 否   | `0.00`              | —   | —              | —       | —                  | —                                                                                                    |
|    9 | `remark`                     | `varchar(255)`        | 否   | 空字符串            | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                                                    |
|   10 | `reference_id`               | `bigint(20) unsigned` | 是   | `NULL`              | —   | —              | —       | —                  | —                                                                                                    |
|   11 | `reference_type`             | `varchar(30)`         | 是   | `NULL`              | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                                                    |
|   12 | `operator`                   | `varchar(50)`         | 是   | `NULL`              | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                                                    |
|   13 | `trace_id`                   | `varchar(64)`         | 是   | `NULL`              | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                                                    |
|   14 | `created_at`                 | `timestamp`           | 否   | `CURRENT_TIMESTAMP` | MUL | —              | —       | —                  | —                                                                                                    |

#### 索引

| 索引名                                   | 唯一 | 类型    | 字段                             | 基数 | 注释 |
| ---------------------------------------- | ---- | ------- | -------------------------------- | ---: | ---- |
| `idx_referral_account_related`           | 否   | `BTREE` | `reference_type`, `reference_id` |    0 | —    |
| `idx_referral_account_user_created_idx`  | 否   | `BTREE` | `user_id`, `created_at`, `id`    |    0 | —    |
| `idx_referral_account_user_type`         | 否   | `BTREE` | `user_id`, `event_type`          |    0 | —    |
| `PRIMARY`                                | 是   | `BTREE` | `id`                             |    0 | —    |
| `referral_account_logs_created_at_index` | 否   | `BTREE` | `created_at`                     |    0 | —    |

#### 外键约束

| 约束名                                    | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则   |
| ----------------------------------------- | --------- | ------- | -------- | ---------- | ---------- |
| `fk_stage2_referral_account_logs_user_id` | `user_id` | `users` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.55 `referral_rewards`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`1`
- 数据大小：`16 KB`
- 索引大小：`96 KB`
- 自增值：`3`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段               | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                       |
| ---: | ------------------ | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | -------------------------- |
|    1 | `id`               | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                          |
|    2 | `referrer_user_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —                          |
|    3 | `referred_user_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —                          |
|    4 | `order_id`         | `bigint(20) unsigned` | 是   | `NULL` | UNI | —              | —       | —                  | —                          |
|    5 | `invoice_id`       | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                          |
|    6 | `product_id`       | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —                          |
|    7 | `order_amount`     | `decimal(12,2)`       | 否   | `0.00` | —   | —              | —       | —                  | —                          |
|    8 | `reward_rate`      | `decimal(5,2)`        | 否   | `0.00` | —   | —              | —       | —                  | —                          |
|    9 | `reward_amount`    | `decimal(12,2)`       | 否   | `0.00` | —   | —              | —       | —                  | —                          |
|   10 | `available_at`     | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                          |
|   11 | `released_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                          |
|   12 | `status`           | `tinyint(4)`          | 否   | `0`    | —   | —              | —       | —                  | 0=冻结中 1=已发放 2=已回退 |
|   13 | `operator`         | `varchar(50)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|   14 | `remark`           | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|   15 | `trace_id`         | `varchar(64)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|   16 | `rewarded_at`      | `timestamp`           | 是   | `NULL` | MUL | —              | —       | —                  | —                          |
|   17 | `created_at`       | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                          |
|   18 | `updated_at`       | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                          |

#### 索引

| 索引名                                | 唯一 | 类型    | 字段                         | 基数 | 注释 |
| ------------------------------------- | ---- | ------- | ---------------------------- | ---: | ---- |
| `idx_referral_reward_referred_status` | 否   | `BTREE` | `referred_user_id`, `status` |    1 | —    |
| `idx_referral_reward_referrer_status` | 否   | `BTREE` | `referrer_user_id`, `status` |    1 | —    |
| `PRIMARY`                             | 是   | `BTREE` | `id`                         |    1 | —    |
| `referral_rewards_invoice_id_idx`     | 否   | `BTREE` | `invoice_id`                 |    1 | —    |
| `referral_rewards_order_id_unique`    | 是   | `BTREE` | `order_id`                   |    1 | —    |
| `referral_rewards_product_id_index`   | 否   | `BTREE` | `product_id`                 |    1 | —    |
| `referral_rewards_rewarded_at_index`  | 否   | `BTREE` | `rewarded_at`                |    1 | —    |

#### 外键约束

| 约束名                                        | 字段               | 引用表     | 引用字段 | 更新规则   | 删除规则   |
| --------------------------------------------- | ------------------ | ---------- | -------- | ---------- | ---------- |
| `fk_stage2_referral_rewards_invoice_id`       | `invoice_id`       | `invoices` | `id`     | `RESTRICT` | `SET NULL` |
| `fk_stage2_referral_rewards_order_id`         | `order_id`         | `orders`   | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_stage2_referral_rewards_product_id`       | `product_id`       | `products` | `id`     | `RESTRICT` | `SET NULL` |
| `fk_stage2_referral_rewards_referred_user_id` | `referred_user_id` | `users`    | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_stage2_referral_rewards_referrer_user_id` | `referrer_user_id` | `users`    | `id`     | `RESTRICT` | `RESTRICT` |

### 2.56 `referral_withdrawals`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`3`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`9`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                       |
| ---: | -------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | -------------------------- |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —                          |
|    2 | `user_id`      | `bigint(20) unsigned` | 否   | —        | MUL | —              | —       | —                  | —                          |
|    3 | `amount`       | `decimal(12,2)`       | 否   | `0.00`   | —   | —              | —       | —                  | —                          |
|    4 | `method`       | `varchar(20)`         | 否   | `alipay` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | balance&#124;alipay        |
|    5 | `account_name` | `varchar(80)`         | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|    6 | `account_no`   | `varchar(120)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|    7 | `status`       | `tinyint(4)`          | 否   | `0`      | MUL | —              | —       | —                  | 0=待处理 1=已通过 2=已拒绝 |
|    8 | `payment_no`   | `varchar(120)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|    9 | `remark`       | `varchar(255)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|   10 | `operator`     | `varchar(50)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|   11 | `paid_at`      | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                          |
|   12 | `trace_id`     | `varchar(64)`         | 否   | —        | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                          |
|   13 | `processed_at` | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                          |
|   14 | `created_at`   | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                          |
|   15 | `updated_at`   | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                          |

#### 索引

| 索引名                                 | 唯一 | 类型    | 字段                   | 基数 | 注释 |
| -------------------------------------- | ---- | ------- | ---------------------- | ---: | ---- |
| `idx_referral_withdraw_status_created` | 否   | `BTREE` | `status`, `created_at` |    3 | —    |
| `idx_referral_withdraw_user_status`    | 否   | `BTREE` | `user_id`, `status`    |    3 | —    |
| `PRIMARY`                              | 是   | `BTREE` | `id`                   |    3 | —    |
| `referral_withdrawals_trace_id_unique` | 是   | `BTREE` | `trace_id`             |    3 | —    |

#### 外键约束

| 约束名                                   | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则   |
| ---------------------------------------- | --------- | ------- | -------- | ---------- | ---------- |
| `fk_stage2_referral_withdrawals_user_id` | `user_id` | `users` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.57 `refunds`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`5`
- 数据大小：`16 KB`
- 索引大小：`96 KB`
- 自增值：`6`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释               |
| ---: | ------------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ------------------ |
|    1 | `id`                | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                  |
|    2 | `refund_no`         | `varchar(32)`         | 否   | —         | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                  |
|    3 | `user_id`           | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —                  |
|    4 | `invoice_id`        | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —                  |
|    5 | `refund_invoice_id` | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | —                  |
|    6 | `payment_id`        | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | —                  |
|    7 | `amount`            | `decimal(12,2)`       | 否   | —         | —   | —              | —       | —                  | —                  |
|    8 | `status`            | `tinyint(3) unsigned` | 否   | `1`       | —   | —              | —       | —                  | 退款状态：1=已完成 |
|    9 | `refund_method`     | `varchar(32)`         | 否   | `balance` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                  |
|   10 | `currency`          | `varchar(3)`          | 否   | `CNY`     | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                  |
|   11 | `reason`            | `varchar(255)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                  |
|   12 | `gateway_refund_no` | `varchar(100)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                  |
|   13 | `operator_type`     | `varchar(30)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                  |
|   14 | `operator_id`       | `bigint(20) unsigned` | 是   | `NULL`    | —   | —              | —       | —                  | —                  |
|   15 | `operator_name`     | `varchar(50)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                  |
|   16 | `trace_id`          | `varchar(64)`         | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                  |
|   17 | `refunded_at`       | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                  |
|   18 | `created_at`        | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                  |
|   19 | `updated_at`        | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                  |

#### 索引

| 索引名                               | 唯一 | 类型    | 字段                         | 基数 | 注释 |
| ------------------------------------ | ---- | ------- | ---------------------------- | ---: | ---- |
| `PRIMARY`                            | 是   | `BTREE` | `id`                         |    5 | —    |
| `refunds_invoice_id_status_id_index` | 否   | `BTREE` | `invoice_id`, `status`, `id` |    5 | —    |
| `refunds_payment_id_foreign`         | 否   | `BTREE` | `payment_id`                 |    1 | —    |
| `refunds_refund_invoice_id_foreign`  | 否   | `BTREE` | `refund_invoice_id`          |    5 | —    |
| `refunds_refund_no_unique`           | 是   | `BTREE` | `refund_no`                  |    5 | —    |
| `refunds_trace_id_index`             | 否   | `BTREE` | `trace_id`                   |    5 | —    |
| `refunds_user_id_created_at_index`   | 否   | `BTREE` | `user_id`, `created_at`      |    5 | —    |

#### 外键约束

| 约束名                              | 字段                | 引用表     | 引用字段 | 更新规则   | 删除规则   |
| ----------------------------------- | ------------------- | ---------- | -------- | ---------- | ---------- |
| `refunds_invoice_id_foreign`        | `invoice_id`        | `invoices` | `id`     | `RESTRICT` | `RESTRICT` |
| `refunds_payment_id_foreign`        | `payment_id`        | `payments` | `id`     | `RESTRICT` | `SET NULL` |
| `refunds_refund_invoice_id_foreign` | `refund_invoice_id` | `invoices` | `id`     | `RESTRICT` | `SET NULL` |
| `refunds_user_id_foreign`           | `user_id`           | `users`    | `id`     | `RESTRICT` | `RESTRICT` |

### 2.58 `roles`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`435`
- 数据大小：`80 KB`
- 索引大小：`48 KB`
- 自增值：`1088`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段          | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释         |
| ---: | ------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ------------ |
|    1 | `id`          | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —            |
|    2 | `name`        | `varchar(50)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —            |
|    3 | `label`       | `varchar(100)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —            |
|    4 | `permissions` | `json`                | 否   | —      | —   | —              | —       | —                  | 权限标识数组 |
|    5 | `created_at`  | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —            |
|    6 | `updated_at`  | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —            |

#### 索引

| 索引名              | 唯一 | 类型    | 字段   | 基数 | 注释 |
| ------------------- | ---- | ------- | ------ | ---: | ---- |
| `PRIMARY`           | 是   | `BTREE` | `id`   |  422 | —    |
| `roles_name_unique` | 是   | `BTREE` | `name` |  422 | —    |

#### 外键约束

无数据库级外键约束。

### 2.59 `schedule_run_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`8`
- 数据大小：`16 KB`
- 索引大小：`80 KB`
- 自增值：`151576`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段          | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                                                          |
| ---: | ------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ------------------------------------------------------------- |
|    1 | `id`          | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                                                             |
|    2 | `task_name`   | `varchar(100)`        | 否   | —         | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 任务名称                                                      |
|    3 | `task_key`    | `varchar(120)`        | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 任务标识（心跳任务 key；历史行为空）                          |
|    4 | `fingerprint` | `varchar(64)`         | 是   | `NULL`    | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | 同任务同时间片指纹 sha1(task_key&#124;slot)，唯一索引用于去重 |
|    5 | `status`      | `varchar(20)`         | 否   | `success` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 执行状态: success, failed, skipped                            |
|    6 | `duration_ms` | `int(10) unsigned`    | 否   | `0`       | —   | —              | —       | —                  | 执行耗时(毫秒)                                                |
|    7 | `summary`     | `json`                | 是   | `NULL`    | —   | —              | —       | —                  | 执行摘要数据                                                  |
|    8 | `error_msg`   | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 错误信息                                                      |
|    9 | `started_at`  | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | 开始时间                                                      |
|   10 | `finished_at` | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | 结束时间                                                      |
|   11 | `created_at`  | `timestamp`           | 是   | `NULL`    | MUL | —              | —       | —                  | —                                                             |
|   12 | `updated_at`  | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                                             |

#### 索引

| 索引名                                         | 唯一 | 类型    | 字段                      | 基数 | 注释 |
| ---------------------------------------------- | ---- | ------- | ------------------------- | ---: | ---- |
| `PRIMARY`                                      | 是   | `BTREE` | `id`                      |    8 | —    |
| `schedule_run_logs_created_at_index`           | 否   | `BTREE` | `created_at`              |    5 | —    |
| `schedule_run_logs_fingerprint_unique`         | 是   | `BTREE` | `fingerprint`             |    5 | —    |
| `schedule_run_logs_status_created_at_index`    | 否   | `BTREE` | `status`, `created_at`    |    6 | —    |
| `schedule_run_logs_task_key_created_at_index`  | 否   | `BTREE` | `task_key`, `created_at`  |    8 | —    |
| `schedule_run_logs_task_name_created_at_index` | 否   | `BTREE` | `task_name`, `created_at` |    8 | —    |

#### 外键约束

无数据库级外键约束。

### 2.60 `schedule_task_runs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`96 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段               | 类型                   | 可空 | 默认值      | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------------ | ---------------------- | ---- | ----------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`               | `bigint(20) unsigned`  | 否   | —           | PRI | auto_increment | —       | —                  | —    |
|    2 | `parent_run_id`    | `bigint(20) unsigned`  | 是   | `NULL`      | MUL | —              | —       | —                  | —    |
|    3 | `schedule_tick_id` | `bigint(20) unsigned`  | 是   | `NULL`      | MUL | —              | —       | —                  | —    |
|    4 | `task_key`         | `varchar(120)`         | 否   | —           | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `task_name`        | `varchar(160)`         | 否   | —           | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `rule_description` | `varchar(160)`         | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `source`           | `varchar(40)`          | 否   | `heartbeat` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `queue`            | `varchar(80)`          | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `status`           | `varchar(30)`          | 否   | `queued`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   10 | `attempt`          | `smallint(5) unsigned` | 否   | `1`         | —   | —              | —       | —                  | —    |
|   11 | `duration_ms`      | `int(10) unsigned`     | 是   | `NULL`      | —   | —              | —       | —                  | —    |
|   12 | `summary`          | `json`                 | 是   | `NULL`      | —   | —              | —       | —                  | —    |
|   13 | `error_msg`        | `text`                 | 是   | `NULL`      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   14 | `queued_at`        | `timestamp`            | 是   | `NULL`      | —   | —              | —       | —                  | —    |
|   15 | `started_at`       | `timestamp`            | 是   | `NULL`      | —   | —              | —       | —                  | —    |
|   16 | `finished_at`      | `timestamp`            | 是   | `NULL`      | —   | —              | —       | —                  | —    |
|   17 | `manual_retry_at`  | `timestamp`            | 是   | `NULL`      | —   | —              | —       | —                  | —    |
|   18 | `manual_retry_by`  | `bigint(20) unsigned`  | 是   | `NULL`      | —   | —              | —       | —                  | —    |
|   19 | `created_at`       | `timestamp`            | 是   | `NULL`      | —   | —              | —       | —                  | —    |
|   20 | `updated_at`       | `timestamp`            | 是   | `NULL`      | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                         | 唯一 | 类型    | 字段                                     | 基数 | 注释 |
| ---------------------------------------------- | ---- | ------- | ---------------------------------------- | ---: | ---- |
| `PRIMARY`                                      | 是   | `BTREE` | `id`                                     |    0 | —    |
| `schedule_task_runs_active_lookup_index`       | 否   | `BTREE` | `task_key`, `status`, `queued_at`        |    0 | —    |
| `schedule_task_runs_parent_created_at_index`   | 否   | `BTREE` | `parent_run_id`, `created_at`            |    0 | —    |
| `schedule_task_runs_source_created_at_index`   | 否   | `BTREE` | `source`, `created_at`                   |    0 | —    |
| `schedule_task_runs_status_created_at_index`   | 否   | `BTREE` | `status`, `created_at`                   |    0 | —    |
| `schedule_task_runs_task_key_created_at_index` | 否   | `BTREE` | `task_key`, `created_at`                 |    0 | —    |
| `schedule_task_runs_tick_task_source_unique`   | 是   | `BTREE` | `schedule_tick_id`, `task_key`, `source` |    0 | —    |

#### 外键约束

| 约束名                                        | 字段               | 引用表           | 引用字段 | 更新规则   | 删除规则   |
| --------------------------------------------- | ------------------ | ---------------- | -------- | ---------- | ---------- |
| `schedule_task_runs_schedule_tick_id_foreign` | `schedule_tick_id` | `schedule_ticks` | `id`     | `RESTRICT` | `SET NULL` |

### 2.61 `schedule_ticks`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`64 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段              | 类型                  | 可空 | 默认值              | 键  | 额外                        | 字符集 | 排序规则 | 注释 |
| ---: | ----------------- | --------------------- | ---- | ------------------- | --- | --------------------------- | ------ | -------- | ---- |
|    1 | `id`              | `bigint(20) unsigned` | 否   | —                   | PRI | auto_increment              | —      | —        | —    |
|    2 | `slot_started_at` | `timestamp`           | 否   | `CURRENT_TIMESTAMP` | UNI | on update CURRENT_TIMESTAMP | —      | —        | —    |
|    3 | `global_number`   | `bigint(20) unsigned` | 否   | —                   | UNI | —                           | —      | —        | —    |
|    4 | `daily_index`     | `tinyint(3) unsigned` | 否   | —                   | MUL | —                           | —      | —        | —    |
|    5 | `triggered_at`    | `timestamp`           | 是   | `NULL`              | MUL | —                           | —      | —        | —    |
|    6 | `created_at`      | `timestamp`           | 是   | `NULL`              | —   | —                           | —      | —        | —    |
|    7 | `updated_at`      | `timestamp`           | 是   | `NULL`              | —   | —                           | —      | —        | —    |

#### 索引

| 索引名                                  | 唯一 | 类型    | 字段              | 基数 | 注释 |
| --------------------------------------- | ---- | ------- | ----------------- | ---: | ---- |
| `PRIMARY`                               | 是   | `BTREE` | `id`              |    0 | —    |
| `schedule_ticks_daily_index_index`      | 否   | `BTREE` | `daily_index`     |    0 | —    |
| `schedule_ticks_global_number_unique`   | 是   | `BTREE` | `global_number`   |    0 | —    |
| `schedule_ticks_slot_started_at_unique` | 是   | `BTREE` | `slot_started_at` |    0 | —    |
| `schedule_ticks_triggered_at_index`     | 否   | `BTREE` | `triggered_at`    |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.62 `second_product_groups`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`149`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`325`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                     | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                      |
| ---: | ------------------------ | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ------------------------- |
|    1 | `id`                     | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                         |
|    2 | `first_product_group_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | → first_product_groups.id |
|    3 | `name`                   | `varchar(100)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 名称                      |
|    4 | `slug`                   | `varchar(100)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | URL标识                   |
|    5 | `description`            | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 分组说明                  |
|    6 | `banner_image`           | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 横幅图                    |
|    7 | `sort_order`             | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | 排序                      |
|    8 | `is_visible`             | `tinyint(3) unsigned` | 否   | `1`    | —   | —              | —       | —                  | 前台可见                  |
|    9 | `created_at`             | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                         |
|   10 | `updated_at`             | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                         |

#### 索引

| 索引名                          | 唯一 | 类型    | 字段                                                 | 基数 | 注释 |
| ------------------------------- | ---- | ------- | ---------------------------------------------------- | ---: | ---- |
| `idx_second_first_visible_sort` | 否   | `BTREE` | `first_product_group_id`, `is_visible`, `sort_order` |  129 | —    |
| `PRIMARY`                       | 是   | `BTREE` | `id`                                                 |  146 | —    |
| `uq_second_first_slug`          | 是   | `BTREE` | `first_product_group_id`, `slug`                     |  146 | —    |

#### 外键约束

| 约束名                  | 字段                     | 引用表                 | 引用字段 | 更新规则   | 删除规则   |
| ----------------------- | ------------------------ | ---------------------- | -------- | ---------- | ---------- |
| `fk_second_first_group` | `first_product_group_id` | `first_product_groups` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.63 `services`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`271`
- 数据大小：`160 KB`
- 索引大小：`128 KB`
- 自增值：`1540`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：服务实例表，记录用户已购买产品的生命周期、计费、上游和续费状态

#### 字段

| 序号 | 字段               | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                                              |
| ---: | ------------------ | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ------------------------------------------------- |
|    1 | `id`               | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | 服务实例自增主键                                  |
|    2 | `user_id`          | `bigint(20) unsigned` | 否   | —        | MUL | —              | —       | —                  | 所属用户ID                                        |
|    3 | `product_id`       | `bigint(20) unsigned` | 否   | —        | MUL | —              | —       | —                  | 关联商品ID                                        |
|    4 | `order_id`         | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | 内部订单/开通投影ID，仅用于流程追踪               |
|    5 | `invoice_id`       | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | 最近一次关联账单ID                                |
|    6 | `name`             | `varchar(200)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 服务自定义名称                                    |
|    7 | `domain`           | `varchar(200)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 服务域名或主机名                                  |
|    8 | `billing_cycle`    | `varchar(20)`         | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 计费周期                                          |
|    9 | `amount`           | `decimal(12,2)`       | 否   | —        | —   | —              | —       | —                  | 服务续费/购买金额                                 |
|   10 | `locked_pricing`   | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | 锁定续费定价 JSON，null 表示跟随商品定价          |
|   11 | `status`           | `tinyint(4)`          | 否   | `0`      | MUL | —              | —       | —                  | 服务状态：0待开通 1运行中 2已暂停 3已到期 4已取消 |
|   12 | `provision_data`   | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | 开通和上游实例数据 JSON                           |
|   13 | `expires_at`       | `timestamp`           | 是   | `NULL`   | MUL | —              | —       | —                  | 服务到期时间                                      |
|   14 | `auto_renew`       | `tinyint(4)`          | 否   | `0`      | —   | —              | —       | —                  | 是否自动续费：0关闭 1开启                         |
|   15 | `suspended_reason` | `varchar(200)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 暂停原因                                          |
|   16 | `created_at`       | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 创建时间                                          |
|   17 | `updated_at`       | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 更新时间                                          |
|   18 | `deleted_at`       | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                                 |
|   19 | `remark`           | `varchar(255)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 服务备注                                          |
|   20 | `operator`         | `varchar(50)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 操作人快照                                        |
|   21 | `trace_id`         | `varchar(64)`         | 是   | `NULL`   | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 链路追踪号                                        |

#### 索引

| 索引名                              | 唯一 | 类型    | 字段                         | 基数 | 注释 |
| ----------------------------------- | ---- | ------- | ---------------------------- | ---: | ---- |
| `PRIMARY`                           | 是   | `BTREE` | `id`                         |  264 | —    |
| `services_expires_at_index`         | 否   | `BTREE` | `expires_at`                 |  134 | —    |
| `services_invoice_id_idx`           | 否   | `BTREE` | `invoice_id`                 |   54 | —    |
| `services_order_id_idx`             | 否   | `BTREE` | `order_id`                   |   41 | —    |
| `services_product_id_idx`           | 否   | `BTREE` | `product_id`                 |  263 | —    |
| `services_status_expires_at_id_idx` | 否   | `BTREE` | `status`, `expires_at`, `id` |  264 | —    |
| `services_trace_id_idx`             | 否   | `BTREE` | `trace_id`                   |  264 | —    |
| `services_user_id_index`            | 否   | `BTREE` | `user_id`                    |  263 | —    |
| `services_user_status_id_idx`       | 否   | `BTREE` | `user_id`, `status`, `id`    |  264 | —    |

#### 外键约束

| 约束名                        | 字段         | 引用表     | 引用字段 | 更新规则   | 删除规则   |
| ----------------------------- | ------------ | ---------- | -------- | ---------- | ---------- |
| `fk_services_invoice_id`      | `invoice_id` | `invoices` | `id`     | `RESTRICT` | `SET NULL` |
| `fk_services_product_id`      | `product_id` | `products` | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_services_user_id`         | `user_id`    | `users`    | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_stage2_services_order_id` | `order_id`   | `orders`   | `id`     | `RESTRICT` | `SET NULL` |

### 2.64 `service_connection_snapshots`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`30`
- 数据大小：`64 KB`
- 索引大小：`80 KB`
- 自增值：`315`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                          | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                          | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —    |
|    2 | `service_id`                  | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —    |
|    3 | `service_upstream_binding_id` | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | —    |
|    4 | `plugin_id`                   | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | —    |
|    5 | `provider_key`                | `varchar(120)`        | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `connection_type`             | `varchar(60)`         | 否   | `default` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `hostname`                    | `varchar(255)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `ip_address`                  | `varchar(120)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `port`                        | `int(10) unsigned`    | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   10 | `connection_json`             | `json`                | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   11 | `secret_json`                 | `longtext`            | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   12 | `has_secret_json`             | `json`                | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   13 | `checked_at`                  | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   14 | `backfill_batch_id`           | `varchar(64)`         | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   15 | `created_at`                  | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   16 | `updated_at`                  | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                             | 唯一 | 类型    | 字段                              | 基数 | 注释 |
| ------------------------------------------------------------------ | ---- | ------- | --------------------------------- | ---: | ---- |
| `PRIMARY`                                                          | 是   | `BTREE` | `id`                              |   30 | —    |
| `service_connection_backfill_batch_idx`                            | 否   | `BTREE` | `backfill_batch_id`               |    1 | —    |
| `service_connection_plugin_checked_idx`                            | 否   | `BTREE` | `plugin_id`, `checked_at`         |   22 | —    |
| `service_connection_provider_type_idx`                             | 否   | `BTREE` | `provider_key`, `connection_type` |    1 | —    |
| `service_connection_service_type_unique`                           | 是   | `BTREE` | `service_id`, `connection_type`   |   30 | —    |
| `service_connection_snapshots_service_upstream_binding_id_foreign` | 否   | `BTREE` | `service_upstream_binding_id`     |   13 | —    |

#### 外键约束

| 约束名                                                             | 字段                          | 引用表                      | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------------------------------------------ | ----------------------------- | --------------------------- | -------- | ---------- | ---------- |
| `service_connection_snapshots_plugin_id_foreign`                   | `plugin_id`                   | `integration_plugins`       | `id`     | `RESTRICT` | `SET NULL` |
| `service_connection_snapshots_service_id_foreign`                  | `service_id`                  | `services`                  | `id`     | `RESTRICT` | `CASCADE`  |
| `service_connection_snapshots_service_upstream_binding_id_foreign` | `service_upstream_binding_id` | `service_upstream_bindings` | `id`     | `RESTRICT` | `SET NULL` |

### 2.65 `service_provision_attempts`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`65`
- 数据大小：`64 KB`
- 索引大小：`80 KB`
- 自增值：`614`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                          | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                          | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `service_id`                  | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    3 | `service_upstream_binding_id` | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    4 | `plugin_id`                   | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    5 | `provider_key`                | `varchar(120)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `action`                      | `varchar(80)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `attempt_status`              | `varchar(30)`         | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `trace_id`                    | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `request_meta_json`           | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   10 | `response_meta_json`          | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   11 | `error_code`                  | `varchar(80)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   12 | `error_message`               | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   13 | `attempted_at`                | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   14 | `backfill_batch_id`           | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   15 | `created_at`                  | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   16 | `updated_at`                  | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                           | 唯一 | 类型    | 字段                                          | 基数 | 注释 |
| ---------------------------------------------------------------- | ---- | ------- | --------------------------------------------- | ---: | ---- |
| `PRIMARY`                                                        | 是   | `BTREE` | `id`                                          |   65 | —    |
| `service_attempt_backfill_batch_idx`                             | 否   | `BTREE` | `backfill_batch_id`                           |    1 | —    |
| `service_attempt_plugin_status_idx`                              | 否   | `BTREE` | `plugin_id`, `attempt_status`, `attempted_at` |   49 | —    |
| `service_attempt_service_action_idx`                             | 否   | `BTREE` | `service_id`, `action`, `attempted_at`        |   65 | —    |
| `service_attempt_trace_idx`                                      | 否   | `BTREE` | `trace_id`                                    |   57 | —    |
| `service_provision_attempts_service_upstream_binding_id_foreign` | 否   | `BTREE` | `service_upstream_binding_id`                 |    1 | —    |

#### 外键约束

| 约束名                                                           | 字段                          | 引用表                      | 引用字段 | 更新规则   | 删除规则   |
| ---------------------------------------------------------------- | ----------------------------- | --------------------------- | -------- | ---------- | ---------- |
| `service_provision_attempts_plugin_id_foreign`                   | `plugin_id`                   | `integration_plugins`       | `id`     | `RESTRICT` | `SET NULL` |
| `service_provision_attempts_service_id_foreign`                  | `service_id`                  | `services`                  | `id`     | `RESTRICT` | `SET NULL` |
| `service_provision_attempts_service_upstream_binding_id_foreign` | `service_upstream_binding_id` | `service_upstream_bindings` | `id`     | `RESTRICT` | `SET NULL` |

### 2.66 `service_runtime_snapshots`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`29`
- 数据大小：`16 KB`
- 索引大小：`80 KB`
- 自增值：`315`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                          | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                          | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `service_id`                  | `bigint(20) unsigned` | 否   | —      | UNI | —              | —       | —                  | —    |
|    3 | `service_upstream_binding_id` | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    4 | `plugin_id`                   | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    5 | `provider_key`                | `varchar(120)`        | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `status_key`                  | `varchar(60)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `status_text`                 | `varchar(120)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `resource_json`               | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|    9 | `metrics_json`                | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   10 | `snapshot_json`               | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   11 | `synced_at`                   | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   12 | `backfill_batch_id`           | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   13 | `created_at`                  | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   14 | `updated_at`                  | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                          | 唯一 | 类型    | 字段                          | 基数 | 注释 |
| --------------------------------------------------------------- | ---- | ------- | ----------------------------- | ---: | ---- |
| `PRIMARY`                                                       | 是   | `BTREE` | `id`                          |   29 | —    |
| `service_runtime_backfill_batch_idx`                            | 否   | `BTREE` | `backfill_batch_id`           |    1 | —    |
| `service_runtime_plugin_synced_idx`                             | 否   | `BTREE` | `plugin_id`, `synced_at`      |   22 | —    |
| `service_runtime_provider_status_idx`                           | 否   | `BTREE` | `provider_key`, `status_key`  |    4 | —    |
| `service_runtime_service_unique`                                | 是   | `BTREE` | `service_id`                  |   29 | —    |
| `service_runtime_snapshots_service_upstream_binding_id_foreign` | 否   | `BTREE` | `service_upstream_binding_id` |   12 | —    |

#### 外键约束

| 约束名                                                          | 字段                          | 引用表                      | 引用字段 | 更新规则   | 删除规则   |
| --------------------------------------------------------------- | ----------------------------- | --------------------------- | -------- | ---------- | ---------- |
| `service_runtime_snapshots_plugin_id_foreign`                   | `plugin_id`                   | `integration_plugins`       | `id`     | `RESTRICT` | `SET NULL` |
| `service_runtime_snapshots_service_id_foreign`                  | `service_id`                  | `services`                  | `id`     | `RESTRICT` | `CASCADE`  |
| `service_runtime_snapshots_service_upstream_binding_id_foreign` | `service_upstream_binding_id` | `service_upstream_bindings` | `id`     | `RESTRICT` | `SET NULL` |

### 2.67 `service_upstream_bindings`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`12`
- 数据大小：`16 KB`
- 索引大小：`112 KB`
- 自增值：`588`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                          | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                          | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `service_id`                  | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —    |
|    3 | `product_upstream_binding_id` | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    4 | `supplier_plugin_binding_id`  | `bigint(20) unsigned` | 是   | `NULL` | MUL | —              | —       | —                  | —    |
|    5 | `plugin_id`                   | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —    |
|    6 | `provider_key`                | `varchar(120)`        | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `upstream_service_id`         | `varchar(120)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `upstream_account_id`         | `varchar(120)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `runtime_snapshot_json`       | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   10 | `connection_snapshot_json`    | `json`                | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   11 | `status_snapshot`             | `varchar(60)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   12 | `last_synced_at`              | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   13 | `last_sync_error`             | `varchar(500)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   14 | `backfill_batch_id`           | `varchar(64)`         | 是   | `NULL` | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   15 | `created_at`                  | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |
|   16 | `updated_at`                  | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                          | 唯一 | 类型    | 字段                                             | 基数 | 注释 |
| --------------------------------------------------------------- | ---- | ------- | ------------------------------------------------ | ---: | ---- |
| `PRIMARY`                                                       | 是   | `BTREE` | `id`                                             |   12 | —    |
| `service_upstream_backfill_batch_idx`                           | 否   | `BTREE` | `backfill_batch_id`                              |    1 | —    |
| `service_upstream_bindings_product_upstream_binding_id_foreign` | 否   | `BTREE` | `product_upstream_binding_id`                    |   11 | —    |
| `service_upstream_bindings_supplier_plugin_binding_id_foreign`  | 否   | `BTREE` | `supplier_plugin_binding_id`                     |   12 | —    |
| `service_upstream_plugin_sync_idx`                              | 否   | `BTREE` | `plugin_id`, `last_synced_at`                    |    9 | —    |
| `service_upstream_provider_status_idx`                          | 否   | `BTREE` | `provider_key`, `status_snapshot`                |    2 | —    |
| `service_upstream_service_idx`                                  | 否   | `BTREE` | `service_id`                                     |   12 | —    |
| `service_upstream_unique`                                       | 是   | `BTREE` | `service_id`, `plugin_id`, `upstream_service_id` |   12 | —    |

#### 外键约束

| 约束名                                                          | 字段                          | 引用表                      | 引用字段 | 更新规则   | 删除规则   |
| --------------------------------------------------------------- | ----------------------------- | --------------------------- | -------- | ---------- | ---------- |
| `service_upstream_bindings_plugin_id_foreign`                   | `plugin_id`                   | `integration_plugins`       | `id`     | `RESTRICT` | `RESTRICT` |
| `service_upstream_bindings_product_upstream_binding_id_foreign` | `product_upstream_binding_id` | `product_upstream_bindings` | `id`     | `RESTRICT` | `SET NULL` |
| `service_upstream_bindings_service_id_foreign`                  | `service_id`                  | `services`                  | `id`     | `RESTRICT` | `RESTRICT` |
| `service_upstream_bindings_supplier_plugin_binding_id_foreign`  | `supplier_plugin_binding_id`  | `supplier_plugin_bindings`  | `id`     | `RESTRICT` | `SET NULL` |

### 2.68 `sessions`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：—
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段            | 类型                  | 可空 | 默认值 | 键  | 额外 | 字符集  | 排序规则           | 注释 |
| ---: | --------------- | --------------------- | ---- | ------ | --- | ---- | ------- | ------------------ | ---- |
|    1 | `id`            | `varchar(255)`        | 否   | —      | PRI | —    | utf8mb4 | utf8mb4_unicode_ci | —    |
|    2 | `user_id`       | `bigint(20) unsigned` | 是   | `NULL` | MUL | —    | —       | —                  | —    |
|    3 | `ip_address`    | `varchar(45)`         | 是   | `NULL` | —   | —    | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `user_agent`    | `text`                | 是   | `NULL` | —   | —    | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `payload`       | `longtext`            | 否   | —      | —   | —    | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `last_activity` | `int(11)`             | 否   | —      | MUL | —    | —       | —                  | —    |

#### 索引

| 索引名                         | 唯一 | 类型    | 字段            | 基数 | 注释 |
| ------------------------------ | ---- | ------- | --------------- | ---: | ---- |
| `PRIMARY`                      | 是   | `BTREE` | `id`            |    0 | —    |
| `sessions_last_activity_index` | 否   | `BTREE` | `last_activity` |    0 | —    |
| `sessions_user_id_index`       | 否   | `BTREE` | `user_id`       |    0 | —    |

#### 外键约束

| 约束名                       | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则  |
| ---------------------------- | --------- | ------- | -------- | ---------- | --------- |
| `fk_stage2_sessions_user_id` | `user_id` | `users` | `id`     | `RESTRICT` | `CASCADE` |

### 2.69 `settings`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`13`
- 数据大小：`16 KB`
- 索引大小：`16 KB`
- 自增值：`1114`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------ | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`         | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —    |
|    2 | `group_key`  | `varchar(50)`         | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `item_key`   | `varchar(100)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `item_value` | `text`                | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |

#### 索引

| 索引名                      | 唯一 | 类型    | 字段                    | 基数 | 注释 |
| --------------------------- | ---- | ------- | ----------------------- | ---: | ---- |
| `PRIMARY`                   | 是   | `BTREE` | `id`                    |   13 | —    |
| `settings_group_key_unique` | 是   | `BTREE` | `group_key`, `item_key` |   13 | —    |

#### 外键约束

无数据库级外键约束。

### 2.70 `suppliers`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`66`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`504`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段            | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释          |
| ---: | --------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ------------- |
|    1 | `id`            | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —             |
|    2 | `name`          | `varchar(120)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    3 | `code`          | `varchar(50)`         | 否   | —      | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    4 | `contact_name`  | `varchar(60)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    5 | `contact_phone` | `varchar(30)`         | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    6 | `contact_email` | `varchar(100)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    7 | `website`       | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|    8 | `status`        | `tinyint(4)`          | 否   | `1`    | MUL | —              | —       | —                  | 0=停用 1=启用 |
|    9 | `sort_order`    | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | —             |
|   10 | `notes`         | `text`                | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —             |
|   11 | `created_at`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —             |
|   12 | `updated_at`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —             |

#### 索引

| 索引名                              | 唯一 | 类型    | 字段                   | 基数 | 注释 |
| ----------------------------------- | ---- | ------- | ---------------------- | ---: | ---- |
| `PRIMARY`                           | 是   | `BTREE` | `id`                   |   66 | —    |
| `suppliers_code_unique`             | 是   | `BTREE` | `code`                 |   66 | —    |
| `suppliers_status_sort_order_index` | 否   | `BTREE` | `status`, `sort_order` |    3 | —    |

#### 外键约束

无数据库级外键约束。

### 2.71 `supplier_balances`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`30`
- 数据大小：`2.73 KB`
- 索引大小：`4 KB`
- 自增值：`46`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                        | 类型                  | 可空 | 默认值  | 键  | 额外           | 字符集  | 排序规则           | 注释                                       |
| ---: | --------------------------- | --------------------- | ---- | ------- | --- | -------------- | ------- | ------------------ | ------------------------------------------ |
|    1 | `id`                        | `bigint(20) unsigned` | 否   | —       | PRI | auto_increment | —       | —                  | —                                          |
|    2 | `supplier_id`               | `bigint(20) unsigned` | 否   | —       | UNI | —              | —       | —                  | 所属供应商                                 |
|    3 | `provider_key`              | `varchar(120)`        | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 同步时使用的上游标识                       |
|    4 | `balance`                   | `decimal(14,2)`       | 是   | `NULL`  | —   | —              | —       | —                  | 最近一次成功同步到的上游余额               |
|    5 | `currency`                  | `varchar(20)`         | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 币种，取上游返回值                         |
|    6 | `low_balance_threshold`     | `decimal(14,2)`       | 否   | `20.00` | —   | —              | —       | —                  | 余额不足告警阈值，默认 20                  |
|    7 | `low_balance_alert_enabled` | `tinyint(1)`          | 否   | `1`     | —   | —              | —       | —                  | 是否启用余额不足邮件提醒                   |
|    8 | `last_synced_at`            | `timestamp`           | 是   | `NULL`  | MUL | —              | —       | —                  | 最近一次成功同步时间                       |
|    9 | `last_attempted_at`         | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | 最近一次尝试同步时间，含失败               |
|   10 | `last_sync_status`          | `varchar(30)`         | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | success / failed                           |
|   11 | `last_sync_error`           | `varchar(500)`        | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 最近一次同步失败原因                       |
|   12 | `low_balance_notified_at`   | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | 最近一次余额不足告警时间，用于冷却与状态机 |
|   13 | `created_at`                | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                          |
|   14 | `updated_at`                | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                          |

#### 索引

| 索引名                                   | 唯一 | 类型    | 字段             | 基数 | 注释 |
| ---------------------------------------- | ---- | ------- | ---------------- | ---: | ---- |
| `PRIMARY`                                | 是   | `BTREE` | `id`             |   30 | —    |
| `supplier_balances_last_synced_at_index` | 否   | `BTREE` | `last_synced_at` |    0 | —    |
| `supplier_balances_supplier_id_unique`   | 是   | `BTREE` | `supplier_id`    |   30 | —    |

#### 外键约束

无数据库级外键约束。

### 2.72 `supplier_balance_logs`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`1 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段               | 类型                  | 可空 | 默认值     | 键  | 额外           | 字符集  | 排序规则           | 注释                                                   |
| ---: | ------------------ | --------------------- | ---- | ---------- | --- | -------------- | ------- | ------------------ | ------------------------------------------------------ |
|    1 | `id`               | `bigint(20) unsigned` | 否   | —          | PRI | auto_increment | —       | —                  | —                                                      |
|    2 | `supplier_id`      | `bigint(20) unsigned` | 否   | —          | MUL | —              | —       | —                  | 所属供应商                                             |
|    3 | `balance`          | `decimal(14,2)`       | 是   | `NULL`     | —   | —              | —       | —                  | 本次同步到的余额                                       |
|    4 | `previous_balance` | `decimal(14,2)`       | 是   | `NULL`     | —   | —              | —       | —                  | 变更前余额，首次同步为空                               |
|    5 | `delta`            | `decimal(14,2)`       | 是   | `NULL`     | —   | —              | —       | —                  | 增减值，负数表示消耗                                   |
|    6 | `currency`         | `varchar(20)`         | 是   | `NULL`     | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 币种                                                   |
|    7 | `source`           | `varchar(30)`         | 否   | `schedule` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | schedule=定时同步 provision=开通后触发 manual=手动查询 |
|    8 | `order_id`         | `bigint(20) unsigned` | 是   | `NULL`     | —   | —              | —       | —                  | 由开通触发时关联的订单                                 |
|    9 | `recorded_at`      | `timestamp`           | 是   | `NULL`     | MUL | —              | —       | —                  | 变更记录时间                                           |
|   10 | `created_at`       | `timestamp`           | 是   | `NULL`     | —   | —              | —       | —                  | —                                                      |
|   11 | `updated_at`       | `timestamp`           | 是   | `NULL`     | —   | —              | —       | —                  | —                                                      |

#### 索引

| 索引名                                          | 唯一 | 类型    | 字段                         | 基数 | 注释 |
| ----------------------------------------------- | ---- | ------- | ---------------------------- | ---: | ---- |
| `PRIMARY`                                       | 是   | `BTREE` | `id`                         |    0 | —    |
| `supplier_balance_logs_recorded_at_index`       | 否   | `BTREE` | `recorded_at`                |    0 | —    |
| `supplier_balance_logs_supplier_recorded_index` | 否   | `BTREE` | `supplier_id`, `recorded_at` |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.73 `supplier_plugin_bindings`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`27`
- 数据大小：`16 KB`
- 索引大小：`80 KB`
- 自增值：`426`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                      | 类型                  | 可空 | 默认值       | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------------------- | --------------------- | ---- | ------------ | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                      | `bigint(20) unsigned` | 否   | —            | PRI | auto_increment | —       | —                  | —    |
|    2 | `supplier_id`             | `bigint(20) unsigned` | 否   | —            | MUL | —              | —       | —                  | —    |
|    3 | `plugin_id`               | `bigint(20) unsigned` | 否   | —            | MUL | —              | —       | —                  | —    |
|    4 | `provider_key`            | `varchar(120)`        | 否   | —            | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `environment`             | `varchar(30)`         | 否   | `production` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `status`                  | `tinyint(3) unsigned` | 否   | `1`          | —   | —              | —       | —                  | —    |
|    7 | `ticket_delivery_enabled` | `tinyint(1)`          | 否   | `0`          | —   | —              | —       | —                  | —    |
|    8 | `priority`                | `int(11)`             | 否   | `0`          | —   | —              | —       | —                  | —    |
|    9 | `base_url`                | `varchar(255)`        | 是   | `NULL`       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   10 | `account_name`            | `varchar(120)`        | 是   | `NULL`       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   11 | `config_json`             | `json`                | 是   | `NULL`       | —   | —              | —       | —                  | —    |
|   12 | `secret_json`             | `longtext`            | 是   | `NULL`       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   13 | `has_secret_json`         | `json`                | 是   | `NULL`       | —   | —              | —       | —                  | —    |
|   14 | `last_checked_at`         | `timestamp`           | 是   | `NULL`       | —   | —              | —       | —                  | —    |
|   15 | `last_check_status`       | `varchar(30)`         | 是   | `NULL`       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   16 | `last_check_error`        | `varchar(500)`        | 是   | `NULL`       | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   17 | `created_by`              | `bigint(20) unsigned` | 是   | `NULL`       | —   | —              | —       | —                  | —    |
|   18 | `updated_by`              | `bigint(20) unsigned` | 是   | `NULL`       | —   | —              | —       | —                  | —    |
|   19 | `backfill_batch_id`       | `varchar(64)`         | 是   | `NULL`       | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   20 | `created_at`              | `timestamp`           | 是   | `NULL`       | —   | —              | —       | —                  | —    |
|   21 | `updated_at`              | `timestamp`           | 是   | `NULL`       | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                 | 唯一 | 类型    | 字段                                      | 基数 | 注释 |
| -------------------------------------- | ---- | ------- | ----------------------------------------- | ---: | ---- |
| `PRIMARY`                              | 是   | `BTREE` | `id`                                      |   27 | —    |
| `supplier_binding_ticket_delivery_idx` | 否   | `BTREE` | `provider_key`, `ticket_delivery_enabled` |    3 | —    |
| `supplier_plugin_backfill_batch_idx`   | 否   | `BTREE` | `backfill_batch_id`                       |    1 | —    |
| `supplier_plugin_plugin_status_idx`    | 否   | `BTREE` | `plugin_id`, `status`                     |    5 | —    |
| `supplier_plugin_provider_status_idx`  | 否   | `BTREE` | `provider_key`, `status`                  |    3 | —    |
| `supplier_plugin_unique`               | 是   | `BTREE` | `supplier_id`, `plugin_id`, `environment` |   27 | —    |

#### 外键约束

| 约束名                                         | 字段          | 引用表                | 引用字段 | 更新规则   | 删除规则   |
| ---------------------------------------------- | ------------- | --------------------- | -------- | ---------- | ---------- |
| `supplier_plugin_bindings_plugin_id_foreign`   | `plugin_id`   | `integration_plugins` | `id`     | `RESTRICT` | `RESTRICT` |
| `supplier_plugin_bindings_supplier_id_foreign` | `supplier_id` | `suppliers`           | `id`     | `RESTRICT` | `RESTRICT` |

### 2.74 `third_product_groups`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`154`
- 数据大小：`48 KB`
- 索引大小：`32 KB`
- 自增值：`407`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                      | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                       |
| ---: | ------------------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | -------------------------- |
|    1 | `id`                      | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                          |
|    2 | `second_product_group_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | → second_product_groups.id |
|    3 | `name`                    | `varchar(100)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 名称                       |
|    4 | `slug`                    | `varchar(100)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | URL标识                    |
|    5 | `description`             | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 分组说明                   |
|    6 | `sort_order`              | `int(11)`             | 否   | `0`    | —   | —              | —       | —                  | 排序                       |
|    7 | `is_visible`              | `tinyint(3) unsigned` | 否   | `1`    | —   | —              | —       | —                  | 前台可见                   |
|    8 | `created_at`              | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                          |
|    9 | `updated_at`              | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                          |

#### 索引

| 索引名                          | 唯一 | 类型    | 字段                                                  | 基数 | 注释 |
| ------------------------------- | ---- | ------- | ----------------------------------------------------- | ---: | ---- |
| `idx_third_second_visible_sort` | 否   | `BTREE` | `second_product_group_id`, `is_visible`, `sort_order` |  152 | —    |
| `PRIMARY`                       | 是   | `BTREE` | `id`                                                  |  153 | —    |
| `uq_third_second_slug`          | 是   | `BTREE` | `second_product_group_id`, `slug`                     |  153 | —    |

#### 外键约束

| 约束名                  | 字段                      | 引用表                  | 引用字段 | 更新规则   | 删除规则   |
| ----------------------- | ------------------------- | ----------------------- | -------- | ---------- | ---------- |
| `fk_third_second_group` | `second_product_group_id` | `second_product_groups` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.75 `tickets`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`59`
- 数据大小：`16 KB`
- 索引大小：`80 KB`
- 自增值：`180`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段           | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释                                  |
| ---: | -------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ------------------------------------- |
|    1 | `id`           | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —                                     |
|    2 | `user_id`      | `bigint(20) unsigned` | 否   | —         | MUL | —              | —       | —                  | —                                     |
|    3 | `department`   | `varchar(30)`         | 否   | `support` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    4 | `subject`      | `varchar(200)`        | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    5 | `priority`     | `tinyint(4)`          | 否   | `1`       | —   | —              | —       | —                  | 1=低 2=中 3=高 4=紧急                 |
|    6 | `status`       | `tinyint(4)`          | 否   | `0`       | MUL | —              | —       | —                  | 0=开启 1=客户回复 2=员工回复 3=已关闭 |
|    7 | `service_id`   | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | —                                     |
|    8 | `assignee_id`  | `bigint(20) unsigned` | 是   | `NULL`    | MUL | —              | —       | —                  | —                                     |
|    9 | `created_at`   | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                     |
|   10 | `updated_at`   | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —                                     |
|   11 | `close_reason` | `varchar(20)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | admin, client, auto                   |

#### 索引

| 索引名                               | 唯一 | 类型    | 字段                              | 基数 | 注释 |
| ------------------------------------ | ---- | ------- | --------------------------------- | ---: | ---- |
| `idx_stage2_tickets_assignee_id`     | 否   | `BTREE` | `assignee_id`                     |    2 | —    |
| `PRIMARY`                            | 是   | `BTREE` | `id`                              |   59 | —    |
| `tickets_service_id_idx`             | 否   | `BTREE` | `service_id`                      |   14 | —    |
| `tickets_status_updated_at_idx`      | 否   | `BTREE` | `status`, `updated_at`            |   28 | —    |
| `tickets_user_status_updated_at_idx` | 否   | `BTREE` | `user_id`, `status`, `updated_at` |   43 | —    |
| `tickets_user_updated_at_idx`        | 否   | `BTREE` | `user_id`, `updated_at`, `id`     |   59 | —    |

#### 外键约束

| 约束名                          | 字段          | 引用表        | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------- | ------------- | ------------- | -------- | ---------- | ---------- |
| `fk_stage2_tickets_assignee_id` | `assignee_id` | `admin_users` | `id`     | `RESTRICT` | `SET NULL` |
| `fk_stage2_tickets_service_id`  | `service_id`  | `services`    | `id`     | `RESTRICT` | `SET NULL` |
| `fk_tickets_user_id`            | `user_id`     | `users`       | `id`     | `RESTRICT` | `RESTRICT` |

### 2.76 `ticket_delivery_rules`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                     | 类型                  | 可空 | 默认值     | 键  | 额外                                                    | 字符集  | 排序规则           | 注释 |
| ---: | ------------------------ | --------------------- | ---- | ---------- | --- | ------------------------------------------------------- | ------- | ------------------ | ---- |
|    1 | `id`                     | `bigint(20) unsigned` | 否   | —          | PRI | auto_increment                                          | —       | —                  | —    |
|    2 | `name`                   | `varchar(120)`        | 否   | —          | —   | —                                                       | utf8mb4 | utf8mb4_unicode_ci | —    |
|    3 | `department`             | `varchar(32)`         | 否   | —          | —   | —                                                       | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `supplier_id`            | `bigint(20) unsigned` | 是   | `NULL`     | MUL | —                                                       | —       | —                  | —    |
|    5 | `provider_key`           | `varchar(64)`         | 否   | —          | —   | —                                                       | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `product_scope_mode`     | `varchar(16)`         | 否   | `selected` | —   | —                                                       | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `upstream_department_id` | `varchar(64)`         | 否   | —          | —   | —                                                       | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `enabled`                | `tinyint(1)`          | 否   | `1`        | —   | —                                                       | —       | —                  | —    |
|    9 | `sync_admin_replies`     | `tinyint(1)`          | 否   | `0`        | —   | —                                                       | —       | —                  | —    |
|   10 | `auto_reply_enabled`     | `tinyint(1)`          | 否   | `0`        | —   | —                                                       | —       | —                  | —    |
|   11 | `auto_reply_content`     | `text`                | 是   | `NULL`     | —   | —                                                       | utf8mb4 | utf8mb4_unicode_ci | —    |
|   12 | `mask_keywords`          | `text`                | 是   | `NULL`     | —   | —                                                       | utf8mb4 | utf8mb4_unicode_ci | —    |
|   13 | `created_at`             | `timestamp`           | 是   | `NULL`     | —   | —                                                       | —       | —                  | —    |
|   14 | `updated_at`             | `timestamp`           | 是   | `NULL`     | —   | —                                                       | —       | —                  | —    |
|   15 | `supplier_scope_key`     | `bigint(20) unsigned` | 是   | `NULL`     | MUL | VIRTUAL GENERATED; generated: coalesce(`supplier_id`,0) | —       | —                  | —    |

#### 索引

| 索引名                              | 唯一 | 类型    | 字段                                                                     | 基数 | 注释 |
| ----------------------------------- | ---- | ------- | ------------------------------------------------------------------------ | ---: | ---- |
| `PRIMARY`                           | 是   | `BTREE` | `id`                                                                     |    0 | —    |
| `ticket_delivery_rule_match_idx`    | 否   | `BTREE` | `supplier_id`, `department`, `provider_key`, `enabled`                   |    0 | —    |
| `ticket_delivery_rule_scope_unique` | 是   | `BTREE` | `supplier_scope_key`, `department`, `provider_key`, `product_scope_mode` |    0 | —    |
| `ticket_delivery_rule_settings_idx` | 否   | `BTREE` | `supplier_id`, `department`, `provider_key`, `enabled`                   |    0 | —    |

#### 外键约束

| 约束名                                      | 字段          | 引用表      | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------------------- | ------------- | ----------- | -------- | ---------- | ---------- |
| `ticket_delivery_rules_supplier_id_foreign` | `supplier_id` | `suppliers` | `id`     | `RESTRICT` | `SET NULL` |

### 2.77 `ticket_delivery_rule_products`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`0`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集 | 排序规则 | 注释 |
| ---: | ------------ | --------------------- | ---- | ------ | --- | -------------- | ------ | -------- | ---- |
|    1 | `id`         | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —      | —        | —    |
|    2 | `rule_id`    | `bigint(20) unsigned` | 否   | —      | MUL | —              | —      | —        | —    |
|    3 | `product_id` | `bigint(20) unsigned` | 否   | —      | MUL | —              | —      | —        | —    |

#### 索引

| 索引名                                                    | 唯一 | 类型    | 字段                    | 基数 | 注释 |
| --------------------------------------------------------- | ---- | ------- | ----------------------- | ---: | ---- |
| `PRIMARY`                                                 | 是   | `BTREE` | `id`                    |    0 | —    |
| `ticket_delivery_rule_products_product_id_foreign`        | 否   | `BTREE` | `product_id`            |    0 | —    |
| `ticket_delivery_rule_products_rule_id_product_id_unique` | 是   | `BTREE` | `rule_id`, `product_id` |    0 | —    |

#### 外键约束

| 约束名                                             | 字段         | 引用表                  | 引用字段 | 更新规则   | 删除规则  |
| -------------------------------------------------- | ------------ | ----------------------- | -------- | ---------- | --------- |
| `ticket_delivery_rule_products_product_id_foreign` | `product_id` | `products`              | `id`     | `RESTRICT` | `CASCADE` |
| `ticket_delivery_rule_products_rule_id_foreign`    | `rule_id`    | `ticket_delivery_rules` | `id`     | `RESTRICT` | `CASCADE` |

### 2.78 `ticket_replies`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`62`
- 数据大小：`16 KB`
- 索引大小：`32 KB`
- 自增值：`277`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段             | 类型                  | 可空 | 默认值              | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ---------------- | --------------------- | ---- | ------------------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`             | `bigint(20) unsigned` | 否   | —                   | PRI | auto_increment | —       | —                  | —    |
|    2 | `ticket_id`      | `bigint(20) unsigned` | 否   | —                   | MUL | —              | —       | —                  | —    |
|    3 | `user_id`        | `bigint(20) unsigned` | 否   | —                   | —   | —              | —       | —                  | —    |
|    4 | `content`        | `text`                | 否   | —                   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `is_staff`       | `tinyint(4)`          | 否   | `0`                 | —   | —              | —       | —                  | —    |
|    6 | `sender_type`    | `varchar(32)`         | 是   | `NULL`              | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `sender_name`    | `varchar(120)`        | 是   | `NULL`              | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `is_pre_reply`   | `tinyint(3) unsigned` | 否   | `0`                 | —   | —              | —       | —                  | —    |
|    9 | `attachments`    | `json`                | 是   | `NULL`              | —   | —              | —       | —                  | —    |
|   10 | `quote_reply_id` | `bigint(20) unsigned` | 是   | `NULL`              | MUL | —              | —       | —                  | —    |
|   11 | `recalled_at`    | `timestamp`           | 是   | `NULL`              | —   | —              | —       | —                  | —    |
|   12 | `created_at`     | `timestamp`           | 否   | `CURRENT_TIMESTAMP` | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                     | 唯一 | 类型    | 字段                            | 基数 | 注释 |
| ------------------------------------------ | ---- | ------- | ------------------------------- | ---: | ---- |
| `idx_stage2_ticket_replies_quote_reply_id` | 否   | `BTREE` | `quote_reply_id`                |    1 | —    |
| `PRIMARY`                                  | 是   | `BTREE` | `id`                            |   62 | —    |
| `ticket_replies_ticket_created_id_idx`     | 否   | `BTREE` | `ticket_id`, `created_at`, `id` |   62 | —    |

#### 外键约束

| 约束名                                    | 字段             | 引用表           | 引用字段 | 更新规则   | 删除规则   |
| ----------------------------------------- | ---------------- | ---------------- | -------- | ---------- | ---------- |
| `fk_stage2_ticket_replies_quote_reply_id` | `quote_reply_id` | `ticket_replies` | `id`     | `RESTRICT` | `SET NULL` |
| `fk_ticket_replies_ticket_id`             | `ticket_id`      | `tickets`        | `id`     | `RESTRICT` | `CASCADE`  |

### 2.79 `ticket_reply_deliveries`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`3`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`4`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段              | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ----------------- | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`              | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —    |
|    2 | `ticket_reply_id` | `bigint(20) unsigned` | 否   | —         | UNI | —              | —       | —                  | —    |
|    3 | `direction`       | `varchar(16)`         | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `content_prefix`  | `varchar(64)`         | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    5 | `status`          | `varchar(32)`         | 否   | `pending` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `idempotency_key` | `varchar(160)`        | 否   | —         | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `remote_event_id` | `varchar(160)`        | 是   | `NULL`    | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `attempts`        | `int(10) unsigned`    | 否   | `0`       | —   | —              | —       | —                  | —    |
|    9 | `last_attempt_at` | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   10 | `last_error`      | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   11 | `delivered_at`    | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   12 | `created_at`      | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   13 | `updated_at`      | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                     | 唯一 | 类型    | 字段                           | 基数 | 注释 |
| ---------------------------------------------------------- | ---- | ------- | ------------------------------ | ---: | ---- |
| `PRIMARY`                                                  | 是   | `BTREE` | `id`                           |    3 | —    |
| `ticket_reply_deliveries_idempotency_key_unique`           | 是   | `BTREE` | `idempotency_key`              |    3 | —    |
| `ticket_reply_deliveries_remote_event_id_direction_unique` | 是   | `BTREE` | `remote_event_id`, `direction` |    3 | —    |
| `ticket_reply_deliveries_ticket_reply_id_unique`           | 是   | `BTREE` | `ticket_reply_id`              |    3 | —    |

#### 外键约束

| 约束名                                            | 字段              | 引用表           | 引用字段 | 更新规则   | 删除规则  |
| ------------------------------------------------- | ----------------- | ---------------- | -------- | ---------- | --------- |
| `ticket_reply_deliveries_ticket_reply_id_foreign` | `ticket_reply_id` | `ticket_replies` | `id`     | `RESTRICT` | `CASCADE` |

### 2.80 `ticket_upstream_bindings`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`4`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`6`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                     | 类型                  | 可空 | 默认值    | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------------------ | --------------------- | ---- | --------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`                     | `bigint(20) unsigned` | 否   | —         | PRI | auto_increment | —       | —                  | —    |
|    2 | `ticket_id`              | `bigint(20) unsigned` | 否   | —         | UNI | —              | —       | —                  | —    |
|    3 | `provider_key`           | `varchar(64)`         | 否   | —         | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    4 | `supplier_id`            | `bigint(20) unsigned` | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|    5 | `upstream_department_id` | `varchar(64)`         | 否   | —         | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `upstream_service_id`    | `varchar(128)`        | 否   | —         | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `upstream_ticket_id`     | `varchar(128)`        | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `status`                 | `varchar(32)`         | 否   | `pending` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `attempts`               | `int(10) unsigned`    | 否   | `0`       | —   | —              | —       | —                  | —    |
|   10 | `last_error`             | `text`                | 是   | `NULL`    | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|   11 | `last_attempt_at`        | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   12 | `delivered_at`           | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   13 | `created_at`             | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |
|   14 | `updated_at`             | `timestamp`           | 是   | `NULL`    | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                                            | 唯一 | 类型    | 字段                                        | 基数 | 注释 |
| ----------------------------------------------------------------- | ---- | ------- | ------------------------------------------- | ---: | ---- |
| `PRIMARY`                                                         | 是   | `BTREE` | `id`                                        |    4 | —    |
| `ticket_upstream_bindings_provider_key_upstream_ticket_id_unique` | 是   | `BTREE` | `provider_key`, `upstream_ticket_id`        |    4 | —    |
| `ticket_upstream_bindings_ticket_id_unique`                       | 是   | `BTREE` | `ticket_id`                                 |    4 | —    |
| `ticket_upstream_lookup_idx`                                      | 否   | `BTREE` | `upstream_service_id`, `upstream_ticket_id` |    4 | —    |

#### 外键约束

| 约束名                                       | 字段        | 引用表    | 引用字段 | 更新规则   | 删除规则  |
| -------------------------------------------- | ----------- | --------- | -------- | ---------- | --------- |
| `ticket_upstream_bindings_ticket_id_foreign` | `ticket_id` | `tickets` | `id`     | `RESTRICT` | `CASCADE` |

### 2.81 `ticket_upstream_delivery_logs`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`223`
- 数据大小：`64 KB`
- 索引大小：`80 KB`
- 自增值：`236`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段              | 类型                   | 可空 | 默认值              | 键  | 额外                        | 字符集  | 排序规则           | 注释 |
| ---: | ----------------- | ---------------------- | ---- | ------------------- | --- | --------------------------- | ------- | ------------------ | ---- |
|    1 | `id`              | `bigint(20) unsigned`  | 否   | —                   | PRI | auto_increment              | —       | —                  | —    |
|    2 | `ticket_id`       | `bigint(20) unsigned`  | 否   | —                   | MUL | —                           | —       | —                  | —    |
|    3 | `ticket_reply_id` | `bigint(20) unsigned`  | 是   | `NULL`              | MUL | —                           | —       | —                  | —    |
|    4 | `binding_id`      | `bigint(20) unsigned`  | 是   | `NULL`              | MUL | —                           | —       | —                  | —    |
|    5 | `delivery_id`     | `bigint(20) unsigned`  | 是   | `NULL`              | MUL | —                           | —       | —                  | —    |
|    6 | `direction`       | `varchar(16)`          | 否   | `outbound`          | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `operation`       | `varchar(32)`          | 否   | —                   | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —    |
|    8 | `event`           | `varchar(32)`          | 否   | —                   | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `status`          | `varchar(32)`          | 否   | —                   | MUL | —                           | utf8mb4 | utf8mb4_unicode_ci | —    |
|   10 | `reason_code`     | `varchar(64)`          | 是   | `NULL`              | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —    |
|   11 | `provider_key`    | `varchar(64)`          | 是   | `NULL`              | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —    |
|   12 | `supplier_id`     | `bigint(20) unsigned`  | 是   | `NULL`              | —   | —                           | —       | —                  | —    |
|   13 | `attempt`         | `int(10) unsigned`     | 是   | `NULL`              | —   | —                           | —       | —                  | —    |
|   14 | `http_status`     | `smallint(5) unsigned` | 是   | `NULL`              | —   | —                           | —       | —                  | —    |
|   15 | `duration_ms`     | `int(10) unsigned`     | 是   | `NULL`              | —   | —                           | —       | —                  | —    |
|   16 | `message`         | `text`                 | 是   | `NULL`              | —   | —                           | utf8mb4 | utf8mb4_unicode_ci | —    |
|   17 | `occurred_at`     | `timestamp`            | 否   | `CURRENT_TIMESTAMP` | —   | on update CURRENT_TIMESTAMP | —       | —                  | —    |
|   18 | `created_at`      | `timestamp`            | 是   | `NULL`              | —   | —                           | —       | —                  | —    |
|   19 | `updated_at`      | `timestamp`            | 是   | `NULL`              | —   | —                           | —       | —                  | —    |

#### 索引

| 索引名                                              | 唯一 | 类型    | 字段                             | 基数 | 注释 |
| --------------------------------------------------- | ---- | ------- | -------------------------------- | ---: | ---- |
| `PRIMARY`                                           | 是   | `BTREE` | `id`                             |  223 | —    |
| `ticket_upstream_delivery_logs_delivery_id_foreign` | 否   | `BTREE` | `delivery_id`                    |    1 | —    |
| `ticket_upstream_log_binding_time_idx`              | 否   | `BTREE` | `binding_id`, `occurred_at`      |   32 | —    |
| `ticket_upstream_log_reply_time_idx`                | 否   | `BTREE` | `ticket_reply_id`, `occurred_at` |   33 | —    |
| `ticket_upstream_log_status_time_idx`               | 否   | `BTREE` | `status`, `occurred_at`          |   33 | —    |
| `ticket_upstream_log_ticket_time_idx`               | 否   | `BTREE` | `ticket_id`, `occurred_at`       |  215 | —    |

#### 外键约束

| 约束名                                                  | 字段              | 引用表                     | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------------------------------- | ----------------- | -------------------------- | -------- | ---------- | ---------- |
| `ticket_upstream_delivery_logs_binding_id_foreign`      | `binding_id`      | `ticket_upstream_bindings` | `id`     | `RESTRICT` | `SET NULL` |
| `ticket_upstream_delivery_logs_delivery_id_foreign`     | `delivery_id`     | `ticket_reply_deliveries`  | `id`     | `RESTRICT` | `SET NULL` |
| `ticket_upstream_delivery_logs_ticket_id_foreign`       | `ticket_id`       | `tickets`                  | `id`     | `RESTRICT` | `CASCADE`  |
| `ticket_upstream_delivery_logs_ticket_reply_id_foreign` | `ticket_reply_id` | `ticket_replies`           | `id`     | `RESTRICT` | `SET NULL` |

### 2.82 `users`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`550`
- 数据大小：`144 KB`
- 索引大小：`224 KB`
- 自增值：`990223`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                      | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                                  |
| ---: | ------------------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ------------------------------------- |
|    1 | `id`                      | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —                                     |
|    2 | `email`                   | `varchar(100)`        | 是   | `NULL`   | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    3 | `password`                | `varchar(255)`        | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    4 | `nickname`                | `varchar(50)`         | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    5 | `phone`                   | `varchar(20)`         | 是   | `NULL`   | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    6 | `company`                 | `varchar(100)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    7 | `qq`                      | `varchar(30)`         | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    8 | `alipay_real_name`        | `varchar(80)`         | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|    9 | `alipay_account`          | `varchar(20)`         | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|   10 | `referral_code`           | `varchar(24)`         | 是   | `NULL`   | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|   11 | `referrer_user_id`        | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | —                                     |
|   12 | `member_level_id`         | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | —                                     |
|   13 | `total_sales_amount`      | `decimal(12,2)`       | 否   | `0.00`   | —   | —              | —       | —                  | —                                     |
|   14 | `referred_at`             | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |
|   15 | `status`                  | `tinyint(4)`          | 否   | `1`      | MUL | —              | —       | —                  | 0=禁用 1=正常                         |
|   16 | `login_email_alert`       | `tinyint(4)`          | 否   | `1`      | —   | —              | —       | —                  | 登录邮件提醒 0关闭 1开启              |
|   17 | `login_notify`            | `tinyint(1)`          | 否   | `1`      | —   | —              | —       | —                  | 账号登录提醒 0关闭 1开启              |
|   18 | `login_location_alert`    | `tinyint(1)`          | 否   | `1`      | —   | —              | —       | —                  | 异地登录提醒 0关闭 1开启              |
|   19 | `password_change_alert`   | `tinyint(1)`          | 否   | `1`      | —   | —              | —       | —                  | 密码变更提醒 0关闭 1开启              |
|   20 | `phone_change_alert`      | `tinyint(1)`          | 否   | `1`      | —   | —              | —       | —                  | 手机号变更提醒 0关闭 1开启            |
|   21 | `email_change_alert`      | `tinyint(1)`          | 否   | `1`      | —   | —              | —       | —                  | 邮箱变更提醒 0关闭 1开启              |
|   22 | `marketing_alert`         | `tinyint(1)`          | 否   | `0`      | —   | —              | —       | —                  | 营销提醒接收 0关闭 1开启              |
|   23 | `is_verified`             | `tinyint(4)`          | 否   | `0`      | MUL | —              | —       | —                  | 0=未认证 1=已认证                     |
|   24 | `real_name`               | `varchar(50)`         | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 真实姓名                              |
|   25 | `id_card`                 | `varchar(512)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|   26 | `verification_status`     | `tinyint(4)`          | 否   | `0`      | MUL | —              | —       | —                  | 0=未认证 1=认证中 2=已认证 3=认证失败 |
|   27 | `verification_message`    | `varchar(255)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 实名认证状态描述                      |
|   28 | `verification_certify_id` | `varchar(100)`        | 是   | `NULL`   | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 实名认证平台 certify_id               |
|   29 | `verified_at`             | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 实名认证通过时间                      |
|   30 | `last_login_ip`           | `varchar(45)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|   31 | `last_login_at`           | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |
|   32 | `admin_note`              | `text`                | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|   33 | `created_at`              | `timestamp`           | 是   | `NULL`   | MUL | —              | —       | —                  | —                                     |
|   34 | `updated_at`              | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |
|   35 | `deleted_at`              | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |
|   36 | `agent_group_id`          | `bigint(20) unsigned` | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |
|   37 | `api_open`                | `tinyint(1)`          | 否   | `0`      | —   | —              | —       | —                  | —                                     |
|   38 | `api_username`            | `varchar(64)`         | 是   | `NULL`   | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|   39 | `api_password`            | `varchar(255)`        | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                     |
|   40 | `api_ip_allowlist`        | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |
|   41 | `api_expires_at`          | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |
|   42 | `api_last_used_at`        | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |
|   43 | `customer_group_id`       | `bigint(20) unsigned` | 是   | `NULL`   | —   | —              | —       | —                  | —                                     |

#### 索引

| 索引名                              | 唯一 | 类型    | 字段                                       | 基数 | 注释 |
| ----------------------------------- | ---- | ------- | ------------------------------------------ | ---: | ---- |
| `PRIMARY`                           | 是   | `BTREE` | `id`                                       |  542 | —    |
| `users_api_username_unique`         | 是   | `BTREE` | `api_username`                             |    1 | —    |
| `users_created_at_idx`              | 否   | `BTREE` | `created_at`                               |  285 | —    |
| `users_email_unique`                | 是   | `BTREE` | `email`                                    |  542 | —    |
| `users_member_level_id_index`       | 否   | `BTREE` | `member_level_id`                          |    1 | —    |
| `users_phone_unique`                | 是   | `BTREE` | `phone`                                    |  542 | —    |
| `users_referral_code_unique`        | 是   | `BTREE` | `referral_code`                            |  140 | —    |
| `users_referrer_user_id_index`      | 否   | `BTREE` | `referrer_user_id`                         |    1 | —    |
| `users_status_id_idx`               | 否   | `BTREE` | `status`, `id`                             |  542 | —    |
| `users_verification_certify_id_idx` | 否   | `BTREE` | `verification_certify_id`                  |   15 | —    |
| `users_verification_mix_idx`        | 否   | `BTREE` | `is_verified`, `verification_status`, `id` |  542 | —    |
| `users_verification_status_id_idx`  | 否   | `BTREE` | `verification_status`, `id`                |  542 | —    |

#### 外键约束

| 约束名                             | 字段               | 引用表          | 引用字段 | 更新规则   | 删除规则   |
| ---------------------------------- | ------------------ | --------------- | -------- | ---------- | ---------- |
| `fk_stage2_users_member_level_id`  | `member_level_id`  | `member_levels` | `id`     | `RESTRICT` | `SET NULL` |
| `fk_stage2_users_referrer_user_id` | `referrer_user_id` | `users`         | `id`     | `RESTRICT` | `SET NULL` |

### 2.83 `user_accounts`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`68`
- 数据大小：`16 KB`
- 索引大小：`0 B`
- 自增值：—
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：用户账户余额源表，集中承载现金余额、授信和推荐奖励余额

#### 字段

| 序号 | 字段                                  | 类型                  | 可空 | 默认值 | 键  | 额外 | 字符集 | 排序规则 | 注释                     |
| ---: | ------------------------------------- | --------------------- | ---- | ------ | --- | ---- | ------ | -------- | ------------------------ |
|    1 | `user_id`                             | `bigint(20) unsigned` | 否   | —      | PRI | —    | —      | —        | 用户ID，同时作为账户主键 |
|    2 | `cash_balance`                        | `decimal(12,2)`       | 否   | `0.00` | —   | —    | —      | —        | 现金余额                 |
|    3 | `credit_limit`                        | `decimal(12,2)`       | 否   | `0.00` | —   | —    | —      | —        | 授信额度                 |
|    4 | `referral_frozen_balance`             | `decimal(12,2)`       | 否   | `0.00` | —   | —    | —      | —        | 冻结中的推荐奖励余额     |
|    5 | `referral_available_balance`          | `decimal(12,2)`       | 否   | `0.00` | —   | —    | —      | —        | 可用推荐奖励余额         |
|    6 | `referral_pending_withdrawal_balance` | `decimal(12,2)`       | 否   | `0.00` | —   | —    | —      | —        | 提现审核中的推荐奖励余额 |
|    7 | `referral_withdrawn_balance`          | `decimal(12,2)`       | 否   | `0.00` | —   | —    | —      | —        | 已提现推荐奖励累计金额   |
|    8 | `version`                             | `int(10) unsigned`    | 否   | `0`    | —   | —    | —      | —        | 乐观锁版本号             |
|    9 | `created_at`                          | `timestamp`           | 是   | `NULL` | —   | —    | —      | —        | 创建时间                 |
|   10 | `updated_at`                          | `timestamp`           | 是   | `NULL` | —   | —    | —      | —        | 更新时间                 |

#### 索引

| 索引名    | 唯一 | 类型    | 字段      | 基数 | 注释 |
| --------- | ---- | ------- | --------- | ---: | ---- |
| `PRIMARY` | 是   | `BTREE` | `user_id` |   62 | —    |

#### 外键约束

| 约束名                     | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则   |
| -------------------------- | --------- | ------- | -------- | ---------- | ---------- |
| `fk_user_accounts_user_id` | `user_id` | `users` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.84 `user_coupons`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`61`
- 数据大小：`16 KB`
- 索引大小：`64 KB`
- 自增值：`172`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段             | 类型                  | 可空 | 默认值  | 键  | 额外           | 字符集  | 排序规则           | 注释                                 |
| ---: | ---------------- | --------------------- | ---- | ------- | --- | -------------- | ------- | ------------------ | ------------------------------------ |
|    1 | `id`             | `bigint(20) unsigned` | 否   | —       | PRI | auto_increment | —       | —                  | —                                    |
|    2 | `coupon_code`    | `varchar(32)`         | 是   | `NULL`  | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | —                                    |
|    3 | `coupon_id`      | `bigint(20) unsigned` | 否   | —       | MUL | —              | —       | —                  | —                                    |
|    4 | `user_id`        | `bigint(20) unsigned` | 否   | —       | MUL | —              | —       | —                  | —                                    |
|    5 | `receive_type`   | `varchar(20)`         | 否   | `claim` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                    |
|    6 | `status`         | `tinyint(4)`          | 否   | `1`     | —   | —              | —       | —                  | 优惠券状态：1=持有 2=已使用 3=已回收 |
|    7 | `claimed_at`     | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                    |
|    8 | `used_at`        | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                    |
|    9 | `revoked_at`     | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                    |
|   10 | `reserved_until` | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                    |
|   11 | `granted_at`     | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                    |
|   12 | `last_used_at`   | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                    |
|   13 | `remark`         | `varchar(255)`        | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                    |
|   14 | `operator`       | `varchar(100)`        | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                    |
|   15 | `trace_id`       | `varchar(100)`        | 是   | `NULL`  | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                    |
|   16 | `created_at`     | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                    |
|   17 | `updated_at`     | `timestamp`           | 是   | `NULL`  | —   | —              | —       | —                  | —                                    |

#### 索引

| 索引名                            | 唯一 | 类型    | 字段                   | 基数 | 注释 |
| --------------------------------- | ---- | ------- | ---------------------- | ---: | ---- |
| `PRIMARY`                         | 是   | `BTREE` | `id`                   |   61 | —    |
| `user_coupons_coupon_code_unique` | 是   | `BTREE` | `coupon_code`          |   61 | —    |
| `user_coupons_coupon_status_idx`  | 否   | `BTREE` | `coupon_id`, `status`  |   61 | —    |
| `user_coupons_coupon_user_unique` | 是   | `BTREE` | `coupon_id`, `user_id` |   61 | —    |
| `user_coupons_user_status_idx`    | 否   | `BTREE` | `user_id`, `status`    |   59 | —    |

#### 外键约束

| 约束名                           | 字段        | 引用表    | 引用字段 | 更新规则   | 删除规则   |
| -------------------------------- | ----------- | --------- | -------- | ---------- | ---------- |
| `fk_stage2_user_coupons_user_id` | `user_id`   | `users`   | `id`     | `RESTRICT` | `RESTRICT` |
| `fk_user_coupons_coupon_id`      | `coupon_id` | `coupons` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.85 `user_notifications`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`18`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`224`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                                                                   |
| ---: | ------------ | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ---------------------------------------------------------------------- |
|    1 | `id`         | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                                                                      |
|    2 | `user_id`    | `bigint(20) unsigned` | 否   | —      | MUL | —              | —       | —                  | —                                                                      |
|    3 | `type`       | `varchar(50)`         | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 消息类型：order_paid/service_renew_reminder/service_expire_reminder 等 |
|    4 | `title`      | `varchar(191)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                      |
|    5 | `content`    | `text`                | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                                                                      |
|    6 | `link`       | `varchar(255)`        | 是   | `NULL` | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 点击跳转的前端路由                                                     |
|    7 | `data`       | `json`                | 是   | `NULL` | —   | —              | —       | —                  | 附加业务数据                                                           |
|    8 | `read_at`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                                                      |
|    9 | `created_at` | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                                                      |
|   10 | `updated_at` | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                                                      |

#### 索引

| 索引名                                        | 唯一 | 类型    | 字段                    | 基数 | 注释 |
| --------------------------------------------- | ---- | ------- | ----------------------- | ---: | ---- |
| `PRIMARY`                                     | 是   | `BTREE` | `id`                    |   18 | —    |
| `user_notifications_type_index`               | 否   | `BTREE` | `type`                  |    5 | —    |
| `user_notifications_user_id_created_at_index` | 否   | `BTREE` | `user_id`, `created_at` |   18 | —    |
| `user_notifications_user_id_read_at_index`    | 否   | `BTREE` | `user_id`, `read_at`    |   18 | —    |

#### 外键约束

| 约束名                                 | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则  |
| -------------------------------------- | --------- | ------- | -------- | ---------- | --------- |
| `fk_stage2_user_notifications_user_id` | `user_id` | `users` | `id`     | `RESTRICT` | `CASCADE` |

### 2.86 `user_social_bindings`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`0 B`
- 索引大小：`1 KB`
- 自增值：`1`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                           |
| ---: | ------------ | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ------------------------------ |
|    1 | `id`         | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —                              |
|    2 | `user_id`    | `bigint(20) unsigned` | 否   | —        | —   | —              | —       | —                  | 本地用户 ID                    |
|    3 | `provider`   | `varchar(32)`         | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方登录插件标识，如 rainbow |
|    4 | `channel`    | `varchar(32)`         | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 渠道，如 qq / wx / alipay      |
|    5 | `social_uid` | `varchar(191)`        | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方渠道内的用户唯一标识     |
|    6 | `nickname`   | `varchar(120)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方昵称，仅展示             |
|    7 | `avatar`     | `varchar(512)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方头像 URL，仅展示         |
|    8 | `gender`     | `varchar(16)`         | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方性别，仅展示             |
|    9 | `location`   | `varchar(120)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 第三方所在地，仅展示           |
|   10 | `created_at` | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                              |
|   11 | `updated_at` | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                              |

#### 索引

| 索引名    | 唯一 | 类型    | 字段 | 基数 | 注释 |
| --------- | ---- | ------- | ---- | ---: | ---- |
| `PRIMARY` | 是   | `BTREE` | `id` |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.87 `user_two_factors`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`20`
- 数据大小：`6.02 KB`
- 索引大小：`3 KB`
- 自增值：`26`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段              | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                                       |
| ---: | ----------------- | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ------------------------------------------ |
|    1 | `id`              | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                                          |
|    2 | `user_type`       | `varchar(8)`          | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 身份类型：client（客户）/ admin（管理员）  |
|    3 | `user_id`         | `bigint(20) unsigned` | 否   | —      | —   | —              | —       | —                  | 对应 users.id 或 admin_users.id            |
|    4 | `secret_cipher`   | `varchar(512)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | TOTP 密钥密文（LegacyEncrypted cast 解密） |
|    5 | `enabled_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 确认启用时间，空值=待确认                  |
|    6 | `last_used_at`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 最近一次通过验证的时间                     |
|    7 | `failed_attempts` | `tinyint(3) unsigned` | 否   | `0`    | —   | —              | —       | —                  | 连续验证失败次数                           |
|    8 | `locked_until`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 失败锁定截止时间                           |
|    9 | `created_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                          |
|   10 | `updated_at`      | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                          |

#### 索引

| 索引名                             | 唯一 | 类型    | 字段                   | 基数 | 注释 |
| ---------------------------------- | ---- | ------- | ---------------------- | ---: | ---- |
| `PRIMARY`                          | 是   | `BTREE` | `id`                   |   20 | —    |
| `user_two_factors_identity_unique` | 是   | `BTREE` | `user_type`, `user_id` |   20 | —    |

#### 外键约束

无数据库级外键约束。

### 2.88 `user_two_factor_recovery_codes`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`200`
- 数据大小：`19.62 KB`
- 索引大小：`6 KB`
- 自增值：`251`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段         | 类型                  | 可空 | 默认值 | 键  | 额外           | 字符集  | 排序规则           | 注释                                      |
| ---: | ------------ | --------------------- | ---- | ------ | --- | -------------- | ------- | ------------------ | ----------------------------------------- |
|    1 | `id`         | `bigint(20) unsigned` | 否   | —      | PRI | auto_increment | —       | —                  | —                                         |
|    2 | `user_type`  | `varchar(8)`          | 否   | —      | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 身份类型：client（客户）/ admin（管理员） |
|    3 | `user_id`    | `bigint(20) unsigned` | 否   | —      | —   | —              | —       | —                  | 对应 users.id 或 admin_users.id           |
|    4 | `code_hash`  | `varchar(255)`        | 否   | —      | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 恢复码 bcrypt 哈希                        |
|    5 | `used_at`    | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | 使用时间，非空即已作废                    |
|    6 | `created_at` | `timestamp`           | 是   | `NULL` | —   | —              | —       | —                  | —                                         |

#### 索引

| 索引名                                          | 唯一 | 类型    | 字段                              | 基数 | 注释 |
| ----------------------------------------------- | ---- | ------- | --------------------------------- | ---: | ---- |
| `PRIMARY`                                       | 是   | `BTREE` | `id`                              |  200 | —    |
| `user_two_factor_recovery_codes_identity_index` | 否   | `BTREE` | `user_type`, `user_id`, `used_at` |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.89 `verification_histories`

- 类型：`BASE TABLE`
- 引擎：`InnoDB`
- 估算行数：`10`
- 数据大小：`16 KB`
- 索引大小：`48 KB`
- 自增值：`111`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段                      | 类型                  | 可空 | 默认值              | 键  | 额外           | 字符集  | 排序规则           | 注释                         |
| ---: | ------------------------- | --------------------- | ---- | ------------------- | --- | -------------- | ------- | ------------------ | ---------------------------- |
|    1 | `id`                      | `bigint(20) unsigned` | 否   | —                   | PRI | auto_increment | —       | —                  | —                            |
|    2 | `user_id`                 | `bigint(20) unsigned` | 否   | —                   | MUL | —              | —       | —                  | —                            |
|    3 | `real_name`               | `varchar(50)`         | 否   | 空字符串            | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                            |
|    4 | `id_card`                 | `varchar(512)`        | 否   | 空字符串            | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                            |
|    5 | `verification_status`     | `tinyint(4)`          | 否   | `1`                 | —   | —              | —       | —                  | 1=认证中 2=已认证 3=认证失败 |
|    6 | `verification_message`    | `varchar(255)`        | 否   | 空字符串            | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                            |
|    7 | `verification_certify_id` | `varchar(100)`        | 是   | `NULL`              | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | —                            |
|    8 | `verification_biz_code`   | `varchar(30)`         | 否   | `FACE`              | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                            |
|    9 | `verification_type`       | `varchar(20)`         | 否   | `personal`          | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —                            |
|   10 | `submitted_at`            | `timestamp`           | 否   | `CURRENT_TIMESTAMP` | —   | —              | —       | —                  | —                            |
|   11 | `completed_at`            | `timestamp`           | 是   | `NULL`              | —   | —              | —       | —                  | —                            |
|   12 | `created_at`              | `timestamp`           | 是   | `NULL`              | —   | —              | —       | —                  | —                            |
|   13 | `updated_at`              | `timestamp`           | 是   | `NULL`              | —   | —              | —       | —                  | —                            |

#### 索引

| 索引名                                                 | 唯一 | 类型    | 字段                      | 基数 | 注释 |
| ------------------------------------------------------ | ---- | ------- | ------------------------- | ---: | ---- |
| `PRIMARY`                                              | 是   | `BTREE` | `id`                      |   10 | —    |
| `verification_histories_user_id_id_idx`                | 否   | `BTREE` | `user_id`, `id`           |   10 | —    |
| `verification_histories_user_id_submitted_at_index`    | 否   | `BTREE` | `user_id`, `submitted_at` |    9 | —    |
| `verification_histories_verification_certify_id_index` | 否   | `BTREE` | `verification_certify_id` |    8 | —    |

#### 外键约束

| 约束名                                     | 字段      | 引用表  | 引用字段 | 更新规则   | 删除规则   |
| ------------------------------------------ | --------- | ------- | -------- | ---------- | ---------- |
| `fk_stage2_verification_histories_user_id` | `user_id` | `users` | `id`     | `RESTRICT` | `RESTRICT` |

### 2.90 `webauthn_credentials`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`14`
- 数据大小：`3.19 KB`
- 索引大小：`6 KB`
- 自增值：`19`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段              | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释                                      |
| ---: | ----------------- | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ----------------------------------------- |
|    1 | `id`              | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —                                         |
|    2 | `user_type`       | `varchar(8)`          | 否   | —        | MUL | —              | utf8mb4 | utf8mb4_unicode_ci | 身份类型：client（客户）/ admin（管理员） |
|    3 | `user_id`         | `bigint(20) unsigned` | 否   | —        | —   | —              | —       | —                  | 对应 users.id 或 admin_users.id           |
|    4 | `credential_id`   | `text`                | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 凭证 ID（base64url）                      |
|    5 | `credential_hash` | `char(64)`            | 否   | —        | UNI | —              | utf8mb4 | utf8mb4_unicode_ci | sha256(credential_id)，唯一索引           |
|    6 | `public_key`      | `text`                | 否   | —        | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 凭证公钥 PEM                              |
|    7 | `sign_count`      | `bigint(20) unsigned` | 否   | `0`      | —   | —              | —       | —                  | 认证器签名计数器                          |
|    8 | `aaguid`          | `varchar(64)`         | 是   | `NULL`   | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 认证器 AAGUID                             |
|    9 | `label`           | `varchar(100)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | 设备备注（如「MacBook 触控 ID」）         |
|   10 | `transports`      | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | 认证器传输方式                            |
|   11 | `last_used_at`    | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | 最近一次用于登录的时间                    |
|   12 | `created_at`      | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                         |
|   13 | `updated_at`      | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —                                         |

#### 索引

| 索引名                             | 唯一 | 类型    | 字段                   | 基数 | 注释 |
| ---------------------------------- | ---- | ------- | ---------------------- | ---: | ---- |
| `PRIMARY`                          | 是   | `BTREE` | `id`                   |   14 | —    |
| `webauthn_credentials_hash_unique` | 是   | `BTREE` | `credential_hash`      |   14 | —    |
| `webauthn_credentials_owner_index` | 否   | `BTREE` | `user_type`, `user_id` |    0 | —    |

#### 外键约束

无数据库级外键约束。

### 2.91 `zjmf_upstream_bindings`

- 类型：`BASE TABLE`
- 引擎：`MyISAM`
- 估算行数：`0`
- 数据大小：`4.97 KB`
- 索引大小：`5 KB`
- 自增值：`209`
- 排序规则：`utf8mb4_unicode_ci`
- 表注释：—

#### 字段

| 序号 | 字段               | 类型                  | 可空 | 默认值   | 键  | 额外           | 字符集  | 排序规则           | 注释 |
| ---: | ------------------ | --------------------- | ---- | -------- | --- | -------------- | ------- | ------------------ | ---- |
|    1 | `id`               | `bigint(20) unsigned` | 否   | —        | PRI | auto_increment | —       | —                  | —    |
|    2 | `user_id`          | `bigint(20) unsigned` | 否   | —        | MUL | —              | —       | —                  | —    |
|    3 | `invoice_id`       | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | —    |
|    4 | `service_id`       | `bigint(20) unsigned` | 是   | `NULL`   | MUL | —              | —       | —                  | —    |
|    5 | `downstream_url`   | `varchar(255)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    6 | `downstream_token` | `varchar(64)`         | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    7 | `downstream_id`    | `bigint(20) unsigned` | 否   | `0`      | —   | —              | —       | —                  | —    |
|    8 | `domain`           | `varchar(255)`        | 否   | 空字符串 | —   | —              | utf8mb4 | utf8mb4_unicode_ci | —    |
|    9 | `payload`          | `json`                | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|   10 | `created_at`       | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |
|   11 | `updated_at`       | `timestamp`           | 是   | `NULL`   | —   | —              | —       | —                  | —    |

#### 索引

| 索引名                                    | 唯一 | 类型    | 字段         | 基数 | 注释 |
| ----------------------------------------- | ---- | ------- | ------------ | ---: | ---- |
| `PRIMARY`                                 | 是   | `BTREE` | `id`         |    0 | —    |
| `zjmf_upstream_bindings_invoice_id_index` | 否   | `BTREE` | `invoice_id` |    0 | —    |
| `zjmf_upstream_bindings_service_id_index` | 否   | `BTREE` | `service_id` |    0 | —    |
| `zjmf_upstream_bindings_user_id_index`    | 否   | `BTREE` | `user_id`    |    0 | —    |

#### 外键约束

无数据库级外键约束。
