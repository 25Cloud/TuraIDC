<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Support\SqlIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseEngineeringService
{
    /**
     * @return list<string>
     */
    public function baseTables(): array
    {
        return collect(DB::select("
            SELECT table_name AS table_name
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
              AND table_type = 'BASE TABLE'
            ORDER BY table_name
        "))
            ->map(fn (object $row) => (string) $row->table_name)
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function optimizableTables(int $minimumFreeBytes, float $minimumFreeRatio): array
    {
        return collect($this->optimizationCandidates($minimumFreeBytes, $minimumFreeRatio))
            ->pluck('table_name')
            ->all();
    }

    /**
     * @return list<array{table_name: string, reclaimable_bytes: int, reclaimable_mb: float, fragmentation_ratio: float}>
     */
    public function optimizationCandidates(int $minimumFreeBytes, float $minimumFreeRatio): array
    {
        return collect(DB::select("
            SELECT table_name AS table_name
                 , data_free AS reclaimable_bytes
                 , data_length + index_length AS total_bytes
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
              AND table_type = 'BASE TABLE'
              AND data_free >= ?
              AND (
                  data_length + index_length = 0
                  OR data_free / (data_length + index_length) >= ?
              )
            ORDER BY data_free DESC, table_name
        ", [$minimumFreeBytes, $minimumFreeRatio]))
            ->map(static function (object $row): array {
                $reclaimableBytes = max(0, (int) ($row->reclaimable_bytes ?? 0));
                $totalBytes = max(0, (int) ($row->total_bytes ?? 0));

                return [
                    'table_name' => (string) $row->table_name,
                    'reclaimable_bytes' => $reclaimableBytes,
                    'reclaimable_mb' => round($reclaimableBytes / 1024 / 1024, 2),
                    'fragmentation_ratio' => $totalBytes > 0 ? round($reclaimableBytes / $totalBytes, 4) : 1.0,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function auditCore(): array
    {
        $tables = $this->baseTables();

        return [
            'database' => (string) DB::getDatabaseName(),
            'table_count' => count($tables),
            'tables' => $tables,
            'foreign_keys' => $this->foreignKeys(),
            'zero_reference_metrics' => $this->zeroReferenceMetrics(),
            'orphan_metrics' => $this->orphanMetrics(),
            'trace_id_metrics' => $this->traceIdMetrics(),
            'table_size_metrics' => $this->tableSizeMetrics(),
            'index_metrics' => $this->indexMetrics(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function auditForeignKeyCoverage(): array
    {
        $existingForeignKeys = collect($this->foreignKeys())
            ->mapWithKeys(fn (array $fk): array => [
                $fk['table_name'].'.'.$fk['column_name'] => $fk,
            ]);
        $logicalReferences = $this->logicalForeignKeyTargets();

        $columns = collect(DB::select("
            SELECT
                table_name AS table_name,
                column_name AS column_name,
                is_nullable AS is_nullable,
                column_type AS column_type,
                column_comment AS column_comment
            FROM information_schema.columns
            WHERE table_schema = DATABASE()
              AND column_name LIKE '%\\_id' ESCAPE '\\\\'
            ORDER BY table_name, ordinal_position
        "));

        $groups = [
            'existing_fk' => [],
            'candidate_fk' => [],
            'polymorphic_or_snapshot' => [],
            'unclassified' => [],
        ];

        foreach ($columns as $column) {
            $tableName = (string) $column->table_name;
            $columnName = (string) $column->column_name;
            $key = $tableName.'.'.$columnName;

            if ($existingForeignKeys->has($key)) {
                $groups['existing_fk'][] = array_merge([
                    'table_name' => $tableName,
                    'column_name' => $columnName,
                    'is_nullable' => (string) $column->is_nullable,
                    'column_type' => (string) $column->column_type,
                    'column_comment' => (string) ($column->column_comment ?? ''),
                ], (array) $existingForeignKeys->get($key));

                continue;
            }

            $reference = $logicalReferences[$key] ?? null;
            if ($reference === null) {
                $groups['unclassified'][] = [
                    'table_name' => $tableName,
                    'column_name' => $columnName,
                    'is_nullable' => (string) $column->is_nullable,
                    'column_type' => (string) $column->column_type,
                    'column_comment' => (string) ($column->column_comment ?? ''),
                    'reason' => '未在逻辑外键映射中声明',
                ];

                continue;
            }

            if (($reference['category'] ?? '') !== 'candidate_fk') {
                $groups['polymorphic_or_snapshot'][] = [
                    'table_name' => $tableName,
                    'column_name' => $columnName,
                    'is_nullable' => (string) $column->is_nullable,
                    'column_type' => (string) $column->column_type,
                    'column_comment' => (string) ($column->column_comment ?? ''),
                    'category' => (string) ($reference['category'] ?? 'polymorphic_or_snapshot'),
                    'reason' => (string) ($reference['reason'] ?? ''),
                ];

                continue;
            }

            $referencedTable = (string) $reference['referenced_table'];
            $referencedColumn = (string) ($reference['referenced_column'] ?? 'id');
            $groups['candidate_fk'][] = [
                'table_name' => $tableName,
                'column_name' => $columnName,
                'is_nullable' => (string) $column->is_nullable,
                'column_type' => (string) $column->column_type,
                'column_comment' => (string) ($column->column_comment ?? ''),
                'referenced_table_name' => $referencedTable,
                'referenced_column_name' => $referencedColumn,
                'delete_rule' => (string) ($reference['delete_rule'] ?? 'RESTRICT'),
                'orphan_count' => $this->countOrphans($tableName, $columnName, $referencedTable, $referencedColumn),
                'reason' => (string) ($reference['reason'] ?? ''),
            ];
        }

        return [
            'database' => (string) DB::getDatabaseName(),
            'counts' => [
                'existing_fk' => count($groups['existing_fk']),
                'candidate_fk' => count($groups['candidate_fk']),
                'polymorphic_or_snapshot' => count($groups['polymorphic_or_snapshot']),
                'unclassified' => count($groups['unclassified']),
            ],
            'groups' => $groups,
        ];
    }

    /**
     * @return array<string, int>
     */
    public function normalizeCoreRelations(bool $execute = false): array
    {
        $summary = [
            'mode' => $execute ? 'execute' : 'dry_run',
            'services_order_id_zero_to_null' => 0,
            'services_invoice_id_zero_to_null' => 0,
            'payments_order_id_zero_to_null' => 0,
            'payments_invoice_id_zero_to_null' => 0,
            'invoices_order_id_zero_to_null' => 0,
            'invoice_items_deleted_orphans' => 0,
            'payment_callbacks_deleted_orphans' => 0,
            'user_accounts_deleted_orphans' => 0,
            'ticket_replies_deleted_orphans' => 0,
            'services_deleted_orphan_user_or_product' => 0,
            'services_cleared_orphan_invoice_id' => 0,
            'invoices_cleared_orphan_order_id' => 0,
            'invoices_deleted_orphan_user_or_product' => 0,
            'invoice_items_orphan_reported' => 0,
            'payment_callbacks_orphan_reported' => 0,
            'user_accounts_orphan_reported' => 0,
            'ticket_replies_orphan_reported' => 0,
            'services_orphan_user_or_product_reported' => 0,
            'invoices_orphan_user_or_product_reported' => 0,
            'payments_orphan_user_or_invoice_reported' => 0,
            'trace_ids_backfilled' => 0,
        ];

        // 结构调整（ALTER）只允许在执行模式发生，dry-run 绝不改库：
        // MySQL DDL 会隐式提交并锁定表，与 dry-run 只读承诺冲突。
        if ($execute) {
            $this->ensureNullableUnsignedBigInt('services', 'order_id');
        }

        DB::transaction(function () use (&$summary, $execute): void {
            $summary['services_order_id_zero_to_null'] = $execute
                ? $this->normalizeZeroReference('services', 'order_id')
                : $this->countZeroReference('services', 'order_id');
            $summary['services_invoice_id_zero_to_null'] = $execute
                ? $this->normalizeZeroReference('services', 'invoice_id')
                : $this->countZeroReference('services', 'invoice_id');
            $summary['payments_order_id_zero_to_null'] = $execute
                ? $this->normalizeZeroReference('payments', 'order_id')
                : $this->countZeroReference('payments', 'order_id');
            $summary['payments_invoice_id_zero_to_null'] = $execute
                ? $this->normalizeZeroReference('payments', 'invoice_id')
                : $this->countZeroReference('payments', 'invoice_id');
            $summary['invoices_order_id_zero_to_null'] = $execute
                ? $this->normalizeZeroReference('invoices', 'order_id')
                : $this->countZeroReference('invoices', 'order_id');

            $summary['invoice_items_orphan_reported'] = $this->countOrphans(
                'invoice_items',
                'invoice_id',
                'invoices',
                'id'
            );
            $summary['payment_callbacks_orphan_reported'] = $this->countOrphans(
                'payment_callbacks',
                'payment_id',
                'payments',
                'id'
            );
            $summary['user_accounts_orphan_reported'] = $this->countOrphans(
                'user_accounts',
                'user_id',
                'users',
                'id'
            );
            $summary['ticket_replies_orphan_reported'] = $this->countOrphans(
                'ticket_replies',
                'ticket_id',
                'tickets',
                'id'
            );

            $summary['services_orphan_user_or_product_reported'] =
                $this->countOrphans('services', 'user_id', 'users', 'id')
                + $this->countOrphans('services', 'product_id', 'products', 'id');
            $summary['services_cleared_orphan_invoice_id'] = $execute
                ? $this->clearOrphansToNull('services', 'invoice_id', 'invoices', 'id')
                : $this->countOrphans('services', 'invoice_id', 'invoices', 'id');
            $summary['invoices_cleared_orphan_order_id'] = $execute
                ? $this->clearOrphansToNull('invoices', 'order_id', 'orders', 'id')
                : $this->countOrphans('invoices', 'order_id', 'orders', 'id');
            $summary['invoices_orphan_user_or_product_reported'] =
                $this->countOrphans('invoices', 'user_id', 'users', 'id')
                + $this->countOrphans('invoices', 'product_id', 'products', 'id');
            $summary['payments_orphan_user_or_invoice_reported'] =
                $this->countOrphans('payments', 'user_id', 'users', 'id')
                + $this->countOrphans('payments', 'invoice_id', 'invoices', 'id');

            $summary['trace_ids_backfilled'] = $execute
                ? $this->backfillTraceIds('invoices')
                    + $this->backfillTraceIds('payments')
                    + $this->backfillTraceIds('services')
                    + $this->backfillTraceIds('account_transactions')
                : $this->countMissingTraceId('invoices')
                    + $this->countMissingTraceId('payments')
                    + $this->countMissingTraceId('services')
                    + $this->countMissingTraceId('account_transactions');
        });

        return $summary;
    }

    /**
     * @return array<string, int>
     */
    public function archiveLogs(int $retainDays, int $chunkSize, bool $dryRun = false): array
    {
        $retainDays = max($retainDays, 1);
        $chunkSize = max($chunkSize, 1);
        $cutoff = now()->subDays($retainDays);

        $targets = [
            'operation_logs' => 'created_at',
            'message_logs' => 'created_at',
            'automation_logs' => 'created_at',
        ];

        $summary = [];

        foreach ($targets as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                $summary[$table] = 0;

                continue;
            }

            if ($dryRun) {
                $summary[$table] = DB::table($table)->where($column, '<', $cutoff)->count();

                continue;
            }

            $deleted = 0;

            do {
                $ids = DB::table($table)
                    ->where($column, '<', $cutoff)
                    ->orderBy('id')
                    ->limit($chunkSize)
                    ->pluck('id');

                $count = $ids->count();
                if ($count === 0) {
                    break;
                }

                $deleted += DB::table($table)->whereIn('id', $ids->all())->delete();
            } while ($count === $chunkSize);

            $summary[$table] = $deleted;
        }

        return $summary;
    }

    /**
     * @return list<array<string, string>>
     */
    public function foreignKeys(): array
    {
        return collect(DB::select('
            SELECT
                table_name AS table_name,
                constraint_name AS constraint_name,
                column_name AS column_name,
                referenced_table_name AS referenced_table_name,
                referenced_column_name AS referenced_column_name
            FROM information_schema.key_column_usage
            WHERE table_schema = DATABASE()
              AND referenced_table_name IS NOT NULL
            ORDER BY table_name, constraint_name, ordinal_position
        '))
            ->map(fn (object $row) => [
                'table_name' => (string) $row->table_name,
                'constraint_name' => (string) $row->constraint_name,
                'column_name' => (string) $row->column_name,
                'referenced_table_name' => (string) $row->referenced_table_name,
                'referenced_column_name' => (string) $row->referenced_column_name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function logicalForeignKeyTargets(): array
    {
        $candidate = static fn (string $referencedTable, string $deleteRule, string $reason): array => [
            'category' => 'candidate_fk',
            'referenced_table' => $referencedTable,
            'delete_rule' => $deleteRule,
            'reason' => $reason,
        ];
        $snapshot = static fn (string $reason): array => [
            'category' => 'polymorphic_or_snapshot',
            'reason' => $reason,
        ];

        return [
            'account_transactions.user_id' => $candidate('users', 'RESTRICT', '账户流水必须保留用户审计归属'),
            'account_transactions.source_id' => $snapshot('source_type/source_id 是跨域来源快照'),
            'account_transactions.origin_id' => $snapshot('origin_type/origin_id 是跨域触发对象快照'),
            'account_transactions.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'ai_conversations.user_id' => $candidate('users', 'RESTRICT', 'AI 会话必须归属有效用户'),
            'ai_conversations.subject_id' => $snapshot('subject_type/subject_id 是多态业务主体'),
            'ai_messages.conversation_id' => $candidate('ai_conversations', 'CASCADE', '消息随会话删除清理'),
            'ai_messages.tool_call_id' => $snapshot('上游模型返回的工具调用标识，不是数据库引用'),
            'ai_tool_invocations.conversation_id' => $candidate('ai_conversations', 'CASCADE', '工具调用随会话删除清理'),
            'ai_tool_invocations.message_id' => $candidate('ai_messages', 'SET NULL', '工具调用保留，消息删除后清空引用'),
            'ai_tool_invocations.user_id' => $candidate('users', 'CASCADE', '工具调用随用户删除清理'),
            'ai_usage_daily.user_id' => $candidate('users', 'CASCADE', '用量随用户删除清理'),
            // 自助退款：台账里的本地关系按 candidate_fk 声明，上游标识按快照声明（外部系统，不是本站关系）
            'auto_refund_applications.user_id' => $candidate('users', 'RESTRICT', '退款台账必须保留用户审计归属'),
            'auto_refund_applications.service_id' => $candidate('services', 'RESTRICT', '退款针对具体实例，实例删除后台账仍需可追溯'),
            'auto_refund_applications.active_service_id' => $candidate('services', 'SET NULL', '幂等闸门复用的实例 ID，收口后置空'),
            'auto_refund_applications.order_id' => $candidate('orders', 'SET NULL', '订单删除后台账保留，清空引用'),
            'auto_refund_applications.invoice_id' => $candidate('invoices', 'SET NULL', '账单删除后台账保留，清空引用'),
            'auto_refund_applications.ticket_id' => $candidate('tickets', 'SET NULL', '工单删除后台账保留，清空引用'),
            'auto_refund_applications.operator_id' => $candidate('admin_users', 'SET NULL', '操作管理员删除后台账保留'),
            'auto_refund_applications.upstream_product_id' => $snapshot('上游 hostid 是外部供应商标识'),
            'auto_refund_applications.upstream_ticket_id' => $snapshot('上游工单号是外部供应商标识'),
            'auto_refund_applications.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'auto_refund_product_rules.product_id' => $candidate('products', 'CASCADE', '商品删除后其退款策略无意义'),
            'auto_refund_product_rules.operator_id' => $candidate('admin_users', 'SET NULL', '最后修改人删除后策略保留'),
            'activity_logs.actor_id' => $snapshot('actor_type/actor_id 是多操作者类型'),
            'activity_logs.subject_id' => $snapshot('subject_type/subject_id 是多业务对象类型'),
            'admin_user_roles.admin_user_id' => $candidate('admin_users', 'CASCADE', '管理员与角色桥表随管理员删除清理'),
            'admin_user_roles.role_id' => $candidate('roles', 'RESTRICT', '有管理员绑定时禁止删除角色'),
            'admin_users.role_id' => $candidate('roles', 'RESTRICT', '管理员必须绑定有效角色'),
            'api_key_usage_logs.api_key_id' => $candidate('api_keys', 'CASCADE', '用量日志随密钥删除清理'),
            'api_key_usage_logs.user_id' => $candidate('users', 'CASCADE', '用量日志随用户删除清理'),
            'api_key_usage_logs.request_id' => $snapshot('request_id 与响应头 X-Request-Id 对齐，不是数据库关系字段'),
            'api_keys.user_id' => $candidate('users', 'RESTRICT', 'API 密钥必须归属有效用户'),
            'archive_audit_logs.batch_id' => $snapshot('归档批次号是业务批次标识，不对应表主键'),
            'automation_logs.object_id' => $snapshot('automation_logs 记录调度/业务对象快照，不固定引用单表'),
            'content_articles.category_id' => $candidate('content_categories', 'SET NULL', '文章可在分类删除后保留'),
            'content_articles.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'customer_group_discounts.customer_group_id' => $candidate('customer_groups', 'CASCADE', '客户组折扣随客户组删除清理'),
            'customer_group_discounts.product_discount_group_id' => $candidate('product_discount_groups', 'CASCADE', '客户组折扣随商品折扣组删除清理'),
            'coupon_campaigns.last_coupon_id' => $candidate('coupons', 'SET NULL', '最近生成优惠券仅作执行游标'),
            'coupon_campaigns.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'coupons.coupon_campaign_id' => $candidate('coupon_campaigns', 'SET NULL', '优惠券保留，活动删除后清空来源活动'),
            'coupons.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'gateway_logs.plugin_id' => $candidate('integration_plugins', 'SET NULL', '网关审计日志保留，插件删除后仅清空插件引用'),
            'gateway_logs.invoice_id' => $candidate('invoices', 'SET NULL', '网关审计日志保留，账单删除后清空引用'),
            'gateway_logs.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'supplier_balance_logs.order_id' => $candidate('orders', 'SET NULL', '余额流水保留订单引用，订单删除后清空'),
            'supplier_balance_logs.supplier_id' => $candidate('suppliers', 'CASCADE', '供应商余额流水随供应商删除清理'),
            'supplier_balances.supplier_id' => $candidate('suppliers', 'CASCADE', '供应商余额随供应商删除清理'),
            'zjmf_upstream_bindings.downstream_id' => $snapshot('下游实体 ID 可能指向服务/账单等不同表'),
            'zjmf_upstream_bindings.invoice_id' => $candidate('invoices', 'SET NULL', '绑定保留，账单删除后清空引用'),
            'zjmf_upstream_bindings.service_id' => $candidate('services', 'SET NULL', '绑定保留，服务删除后清空引用'),
            'zjmf_upstream_bindings.user_id' => $candidate('users', 'CASCADE', '上游绑定随用户删除清理'),
            'integration_plugin_bindings.bindable_id' => $snapshot('bindable_type/bindable_id 是多态插件绑定对象'),
            'integration_plugin_bindings.backfill_batch_id' => $snapshot('回填批次号是迁移追踪标识，不对应表主键'),
            'integration_plugin_runtime_logs.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'integration_plugin_runtime_logs.binding_id' => $snapshot('运行日志里的绑定 ID 是历史执行快照，允许绑定已删除'),
            'integration_plugin_runtime_logs.bindable_id' => $snapshot('bindable_type/bindable_id 是多态插件绑定对象快照'),
            'integration_plugin_runtime_logs.actor_id' => $snapshot('actor_type/actor_id 是多操作者类型'),
            'invoices.service_id' => $candidate('services', 'SET NULL', '账单保留，服务删除后清空服务引用'),
            'invoices.coupon_id' => $candidate('coupons', 'SET NULL', '账单保留，优惠券模板删除后清空引用'),
            'invoices.refund_trace_id' => $snapshot('退款 trace_id 是链路追踪标识，不是关系字段'),
            'invoices.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'message_logs.plugin_id' => $candidate('integration_plugins', 'SET NULL', '消息日志保留，插件删除后仅清空插件引用'),
            'message_logs.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'message_logs.request_id' => $snapshot('request_id 是请求标识，不是关系字段'),
            'message_logs.origin_id' => $snapshot('origin_type/origin_id 是消息来源对象快照'),
            'notice_reads.user_id' => $candidate('users', 'CASCADE', '阅读记录随用户删除清理'),
            'notice_reads.article_id' => $candidate('content_articles', 'CASCADE', '阅读记录随文章删除清理'),
            'notification_templates.provider_template_id' => $snapshot('供应商模板 ID 是外部平台标识'),
            // 第三方登录配置：client_id 是服务商侧的 OAuth 客户端标识（字符串凭据），
            // 与数据库里的 *_id 关系字段无关，按快照声明避免被审计当成漏登记的关系列。
            'oauth_providers.client_id' => $snapshot('OAuth 客户端标识是服务商侧字符串凭据，不是本站关系字段'),
            'operation_logs.user_id' => $snapshot('user_type/user_id 是用户、管理员、系统等混合操作者'),
            'operation_logs.subject_id' => $snapshot('subject_type/subject_id 是多业务对象类型'),
            'orders.user_id' => $candidate('users', 'RESTRICT', '订单作为交易审计记录必须保留用户归属'),
            'orders.product_id' => $candidate('products', 'RESTRICT', '订单快照可保留，但产品引用不应脏写'),
            'orders.service_id' => $candidate('services', 'SET NULL', '订单保留，服务删除后清空引用'),
            'orders.coupon_id' => $candidate('coupons', 'SET NULL', '订单保留，优惠券模板删除后清空引用'),
            'orders.user_coupon_id' => $candidate('user_coupons', 'SET NULL', '订单保留，用户优惠券删除后清空引用'),
            'orders.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'payment_callbacks.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'payment_reconciliation_items.reconciliation_id' => $candidate('payment_reconciliations', 'CASCADE', '对账明细随批次删除清理'),
            'payment_reconciliations.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'payments.order_id' => $candidate('orders', 'SET NULL', '支付记录保留，内部订单删除后清空引用'),
            'payments.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            // 迁移里写的是 foreignId(...)->nullable()->nullOnDelete()，漏了 ->constrained()，
            // 实际没有建出外键约束，因此归为 candidate_fk 而非 existing_fk。
            'products.product_discount_group_id' => $candidate('product_discount_groups', 'SET NULL', '商品保留，折扣组删除后清空引用'),
            'personal_access_tokens.tokenable_id' => $snapshot('tokenable_type/tokenable_id 是 Sanctum 多态令牌关系'),
            'product_upstream_bindings.upstream_product_id' => $snapshot('上游商品 ID 是外部供应商标识'),
            'product_upstream_bindings.backfill_batch_id' => $snapshot('回填批次号是迁移追踪标识，不对应表主键'),
            'recharge_records.operator_id' => $snapshot('operator_type/operator_id 是多操作者类型快照'),
            'recharge_records.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'second_product_groups.first_product_group_id' => $candidate('first_product_groups', 'RESTRICT', '二级分组必须归属一个一级分组'),
            'referral_account_logs.user_id' => $candidate('users', 'RESTRICT', '返佣账户日志必须保留用户归属'),
            'referral_account_logs.reference_id' => $snapshot('reference_type/reference_id 是返佣来源对象快照'),
            'referral_account_logs.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'referral_rewards.user_id' => $candidate('users', 'RESTRICT', '返佣奖励必须保留用户归属'),
            'referral_rewards.referrer_user_id' => $candidate('users', 'RESTRICT', '返佣奖励必须保留推荐人归属'),
            'referral_rewards.referred_user_id' => $candidate('users', 'RESTRICT', '返佣奖励必须保留被推荐用户归属'),
            'referral_rewards.order_id' => $candidate('orders', 'RESTRICT', '返佣奖励必须保留来源订单归属'),
            'referral_rewards.invoice_id' => $candidate('invoices', 'SET NULL', '返佣奖励保留，账单删除后清空引用'),
            'referral_rewards.product_id' => $candidate('products', 'SET NULL', '返佣奖励保留，商品删除后清空引用'),
            'referral_rewards.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'referral_withdrawals.user_id' => $candidate('users', 'RESTRICT', '提现记录必须保留用户归属'),
            'referral_withdrawals.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'refunds.operator_id' => $snapshot('operator_type/operator_id 是多操作者类型快照'),
            'refunds.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'schedule_task_runs.parent_run_id' => $candidate('schedule_task_runs', 'SET NULL', '重试血缘自引用，父次运行归档后保留子次运行'),
            'service_connection_snapshots.backfill_batch_id' => $snapshot('回填批次号是迁移追踪标识，不对应表主键'),
            'service_provision_attempts.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'service_provision_attempts.backfill_batch_id' => $snapshot('回填批次号是迁移追踪标识，不对应表主键'),
            'service_runtime_snapshots.backfill_batch_id' => $snapshot('回填批次号是迁移追踪标识，不对应表主键'),
            'service_upstream_bindings.upstream_service_id' => $snapshot('上游服务 ID 是外部供应商标识'),
            'service_upstream_bindings.upstream_account_id' => $snapshot('上游账号 ID 是外部供应商标识'),
            'service_upstream_bindings.backfill_batch_id' => $snapshot('回填批次号是迁移追踪标识，不对应表主键'),
            'services.order_id' => $candidate('orders', 'SET NULL', '服务保留，内部订单删除后清空引用'),
            'services.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'sessions.user_id' => $candidate('users', 'CASCADE', '会话随用户删除清理'),
            'supplier_plugin_bindings.backfill_batch_id' => $snapshot('回填批次号是迁移追踪标识，不对应表主键'),
            'third_product_groups.second_product_group_id' => $candidate('second_product_groups', 'RESTRICT', '三级分组必须归属一个二级分组'),
            'tickets.service_id' => $candidate('services', 'SET NULL', '工单可在服务删除后保留历史记录'),
            'tickets.assignee_id' => $candidate('admin_users', 'SET NULL', '负责人删除后保留工单并清空负责人'),
            'ticket_replies.user_id' => $snapshot('is_staff 决定 user_id 指向用户或管理员'),
            'ticket_replies.quote_reply_id' => $candidate('ticket_replies', 'SET NULL', '引用回复被删除时保留当前回复'),
            'ticket_delivery_rules.upstream_department_id' => $snapshot('上游部门 ID 是外部供应商标识'),
            'ticket_reply_deliveries.remote_event_id' => $snapshot('远端事件 ID 是外部供应商标识，用于回调幂等'),
            'ticket_upstream_bindings.supplier_id' => $candidate('suppliers', 'SET NULL', '绑定保留，供应商删除后清空引用'),
            'ticket_upstream_bindings.upstream_department_id' => $snapshot('上游部门 ID 是外部供应商标识'),
            'ticket_upstream_bindings.upstream_service_id' => $snapshot('上游服务 ID 是外部供应商标识'),
            'ticket_upstream_bindings.upstream_ticket_id' => $snapshot('上游工单 ID 是外部供应商标识'),
            'ticket_upstream_delivery_logs.supplier_id' => $candidate('suppliers', 'SET NULL', '投递日志保留，供应商删除后清空引用'),
            'user_coupons.user_id' => $candidate('users', 'RESTRICT', '优惠券归属用户必须存在'),
            'user_coupons.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'user_notifications.user_id' => $candidate('users', 'CASCADE', '站内通知随用户删除清理'),
            // 第三方登录绑定：user_id 是本地账号归属，属本地关系；social_uid 是外部平台标识，
            // 不是本站关系，按快照声明。
            'user_social_bindings.user_id' => $candidate('users', 'CASCADE', '绑定关系随用户删除清理'),
            'user_social_bindings.social_uid' => $snapshot('第三方渠道内的用户标识，来自外部平台，不是本站关系字段'),
            // 两步验证：user_type 决定 user_id 指向 users 还是 admin_users，同一列跨两张表，
            // 无法建单一外键；删除账号时由服务层清理绑定。
            'user_two_factor_recovery_codes.user_id' => $snapshot('user_type/user_id 多态指向用户或管理员'),
            'user_two_factors.user_id' => $snapshot('user_type/user_id 多态指向用户或管理员'),
            'webauthn_credentials.user_id' => $snapshot('user_type/user_id 多态指向用户或管理员（Passkey 凭证）'),
            'webauthn_credentials.credential_id' => $snapshot('认证器侧凭证 ID（base64url），不是本站数据库引用'),
            // 同 products.product_discount_group_id：迁移漏了 ->constrained()，实际无外键约束。
            'users.agent_group_id' => $candidate('agent_groups', 'SET NULL', '用户保留，代理组删除后回到无代理组语义'),
            'users.customer_group_id' => $candidate('customer_groups', 'SET NULL', '用户保留，客户组删除后回到默认客户组语义'),
            'users.referrer_user_id' => $candidate('users', 'SET NULL', '推荐人删除后保留用户账号'),
            'users.member_level_id' => $candidate('member_levels', 'SET NULL', '会员等级删除后用户回到默认等级语义'),
            'users.verification_certify_id' => $snapshot('实名认证 certify_id 是外部平台标识'),
            'verification_histories.user_id' => $candidate('users', 'RESTRICT', '实名历史必须保留用户归属'),
            // 开放 API 文档/监控、退款 hold、上游删除证据与本地魔方控制/网络新表（2026-12-31）。
            'api_doc_catalogs.published_release_id' => $candidate('api_doc_releases', 'SET NULL', '已发布文档版本删除后目录保留，清空发布引用'),
            'api_doc_categories.catalog_id' => $candidate('api_doc_catalogs', 'CASCADE', '文档分类随目录删除清理'),
            'api_doc_operations.catalog_id' => $candidate('api_doc_catalogs', 'CASCADE', '接口文档条目随目录删除清理'),
            'api_doc_operations.category_id' => $candidate('api_doc_categories', 'SET NULL', '分类删除后接口文档条目保留'),
            'api_doc_operations.operation_id' => $snapshot('operation_id 是路由扫描生成的接口标识，不是数据库主键引用'),
            'api_doc_releases.catalog_id' => $candidate('api_doc_catalogs', 'CASCADE', '文档发布版本随目录删除清理'),
            'api_doc_releases.base_release_id' => $candidate('api_doc_releases', 'SET NULL', '基线发布版本删除后保留当前版本'),
            'open_api_batches.user_id' => $candidate('users', 'RESTRICT', '开放 API 批处理记录必须保留用户审计归属'),
            'open_api_batches.api_key_id' => $candidate('api_keys', 'SET NULL', 'API 密钥删除后保留批处理审计记录'),
            'open_api_webhooks.user_id' => $candidate('users', 'RESTRICT', '开放 API Webhook 必须保留用户审计归属'),
            'open_api_webhooks.api_key_id' => $candidate('api_keys', 'SET NULL', 'API 密钥删除后保留 Webhook 配置'),
            'open_api_deliveries.webhook_id' => $candidate('open_api_webhooks', 'CASCADE', 'Webhook 投递记录随 Webhook 删除清理'),
            'open_api_deliveries.event_id' => $snapshot('event_id 是 UUID 事件标识，不是数据库主键引用'),
            'open_api_deliveries.resource_id' => $snapshot('resource_id 按事件类型指向不同资源，是多态资源标识'),
            'service_refund_holds.service_id' => $snapshot('service_id=0 表示账单/订单级主 hold，不是无效实例引用'),
            'service_refund_holds.user_id' => $candidate('users', 'RESTRICT', '退款 hold 必须保留用户审计归属'),
            'service_refund_holds.order_id' => $candidate('orders', 'SET NULL', '订单删除后退款 hold 保留，清空引用'),
            'service_refund_holds.invoice_id' => $candidate('invoices', 'RESTRICT', '退款 hold 必须保留账单审计归属'),
            'service_refund_holds.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'service_upstream_deletion_evidence.service_id' => $candidate('services', 'RESTRICT', '上游删除证据必须保留实例审计归属'),
            'service_upstream_deletion_evidence.service_upstream_binding_id' => $candidate('service_upstream_bindings', 'RESTRICT', '上游删除证据必须保留绑定审计归属'),
            'service_upstream_deletion_evidence.supplier_id' => $candidate('suppliers', 'RESTRICT', '上游删除证据必须保留供应商审计归属'),
            'service_upstream_deletion_evidence.upstream_host_id' => $snapshot('upstream_host_id 是上游主机字符串标识'),
            'service_upstream_deletion_evidence.trace_id' => $snapshot('trace_id 是链路追踪标识，不是关系字段'),
            'zjmf_local_control_requests.service_id' => $candidate('services', 'RESTRICT', '本地魔方控制请求必须保留实例审计归属'),
            'zjmf_local_vpc_networks.user_id' => $candidate('users', 'RESTRICT', '本地 VPC 网络必须保留用户归属'),
            'zjmf_local_vpc_networks.product_id' => $candidate('products', 'RESTRICT', '本地 VPC 网络必须保留商品归属'),
            'zjmf_local_vpc_networks.data_center_id' => $snapshot('data_center_id 是魔方财务上游数据中心编号，不是本站表主键'),
            'verification_histories.verification_certify_id' => $snapshot('实名认证 certify_id 是外部平台标识'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function zeroReferenceMetrics(): array
    {
        return [
            'services.order_id' => $this->countEquals('services', 'order_id', 0),
            'services.invoice_id' => $this->countEquals('services', 'invoice_id', 0),
            'payments.order_id' => $this->countEquals('payments', 'order_id', 0),
            'payments.invoice_id' => $this->countEquals('payments', 'invoice_id', 0),
            'invoices.order_id' => $this->countEquals('invoices', 'order_id', 0),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function orphanMetrics(): array
    {
        return [
            'invoice_items.invoice_id->invoices.id' => $this->countOrphans('invoice_items', 'invoice_id', 'invoices', 'id'),
            'payment_callbacks.payment_id->payments.id' => $this->countOrphans('payment_callbacks', 'payment_id', 'payments', 'id'),
            'user_accounts.user_id->users.id' => $this->countOrphans('user_accounts', 'user_id', 'users', 'id'),
            'ticket_replies.ticket_id->tickets.id' => $this->countOrphans('ticket_replies', 'ticket_id', 'tickets', 'id'),
            'services.user_id->users.id' => $this->countOrphans('services', 'user_id', 'users', 'id'),
            'services.product_id->products.id' => $this->countOrphans('services', 'product_id', 'products', 'id'),
            'services.invoice_id->invoices.id' => $this->countOrphans('services', 'invoice_id', 'invoices', 'id'),
            'invoices.order_id->orders.id' => $this->countOrphans('invoices', 'order_id', 'orders', 'id'),
            'invoices.user_id->users.id' => $this->countOrphans('invoices', 'user_id', 'users', 'id'),
            'invoices.product_id->products.id' => $this->countOrphans('invoices', 'product_id', 'products', 'id'),
            'payments.user_id->users.id' => $this->countOrphans('payments', 'user_id', 'users', 'id'),
            'payments.invoice_id->invoices.id' => $this->countOrphans('payments', 'invoice_id', 'invoices', 'id'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function traceIdMetrics(): array
    {
        return [
            'invoices.trace_id_missing' => $this->countMissingTraceId('invoices'),
            'payments.trace_id_missing' => $this->countMissingTraceId('payments'),
            'services.trace_id_missing' => $this->countMissingTraceId('services'),
            'account_transactions.trace_id_missing' => $this->countMissingTraceId('account_transactions'),
        ];
    }

    /**
     * @return list<array{table_name: string, table_rows: int, size_mb: float, update_time: ?string}>
     */
    public function tableSizeMetrics(): array
    {
        return collect(DB::select("
            SELECT
                table_name AS table_name,
                table_rows AS table_rows,
                ROUND((data_length + index_length) / 1024 / 1024, 2) AS size_mb,
                update_time AS update_time
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
              AND table_type = 'BASE TABLE'
            ORDER BY (data_length + index_length) DESC, table_name
        "))
            ->map(fn (object $row) => [
                'table_name' => (string) $row->table_name,
                'table_rows' => (int) ($row->table_rows ?? 0),
                'size_mb' => (float) ($row->size_mb ?? 0),
                'update_time' => $row->update_time ? (string) $row->update_time : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, list<string>>
     */
    private function indexMetrics(): array
    {
        $targets = [
            'services',
            'invoices',
            'payments',
            'invoice_items',
            'payment_callbacks',
            'user_accounts',
            'ticket_replies',
            'operation_logs',
            'message_logs',
        ];

        $rows = collect(DB::select("
            SELECT DISTINCT
                table_name AS table_name,
                index_name AS index_name
            FROM information_schema.statistics
            WHERE table_schema = DATABASE()
              AND table_name IN ('services','invoices','payments','invoice_items','payment_callbacks','user_accounts','ticket_replies','operation_logs','message_logs')
            ORDER BY table_name, index_name
        "));

        $result = [];

        foreach ($targets as $table) {
            $result[$table] = $rows
                ->where('table_name', $table)
                ->map(fn (object $row) => (string) $row->index_name)
                ->values()
                ->all();
        }

        return $result;
    }

    private function normalizeZeroReference(string $table, string $column): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        return DB::table($table)->where($column, 0)->update([$column => null]);
    }

    private function countZeroReference(string $table, string $column): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        return DB::table($table)->where($column, 0)->count();
    }

    private function deleteOrphans(string $table, string $column, string $parentTable, string $parentColumn, string $primaryColumn = 'id'): int
    {
        $this->assertSafeIdentifier($table, 'table');
        $this->assertSafeIdentifier($column, 'column');
        $this->assertSafeIdentifier($parentTable, 'parentTable');
        $this->assertSafeIdentifier($parentColumn, 'parentColumn');
        $this->assertSafeIdentifier($primaryColumn, 'primaryColumn');

        if (! Schema::hasTable($table) || ! Schema::hasTable($parentTable) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        $ids = DB::table($table)
            ->leftJoin($parentTable.' as parent', "{$table}.{$column}", '=', "parent.{$parentColumn}")
            ->whereNotNull("{$table}.{$column}")
            ->whereNull("parent.{$parentColumn}")
            ->pluck("{$table}.{$primaryColumn}");

        if ($ids->isEmpty()) {
            return 0;
        }

        return DB::table($table)->whereIn($primaryColumn, $ids->all())->delete();
    }

    private function clearOrphansToNull(string $table, string $column, string $parentTable, string $parentColumn): int
    {
        $this->assertSafeIdentifier($table, 'table');
        $this->assertSafeIdentifier($column, 'column');
        $this->assertSafeIdentifier($parentTable, 'parentTable');
        $this->assertSafeIdentifier($parentColumn, 'parentColumn');

        if (! Schema::hasTable($table) || ! Schema::hasTable($parentTable) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        $ids = DB::table($table)
            ->leftJoin($parentTable.' as parent', "{$table}.{$column}", '=', "parent.{$parentColumn}")
            ->whereNotNull("{$table}.{$column}")
            ->whereNull("parent.{$parentColumn}")
            ->pluck("{$table}.id");

        if ($ids->isEmpty()) {
            return 0;
        }

        return DB::table($table)->whereIn('id', $ids->all())->update([$column => null]);
    }

    private function countEquals(string $table, string $column, int $value): int
    {
        $this->assertSafeIdentifier($table, 'table');
        $this->assertSafeIdentifier($column, 'column');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        return DB::table($table)->where($column, $value)->count();
    }

    private function ensureNullableUnsignedBigInt(string $table, string $column): void
    {
        $this->assertSafeIdentifier($table, 'table');
        $this->assertSafeIdentifier($column, 'column');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        $columnInfo = DB::table('information_schema.columns')
            ->select('is_nullable', 'column_type')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('column_name', $column)
            ->first();

        if (! $columnInfo) {
            return;
        }

        if ((string) ($columnInfo->is_nullable ?? 'YES') === 'YES') {
            return;
        }

        $columnType = (string) ($columnInfo->column_type ?? 'bigint unsigned');
        $this->assertSafeColumnType($columnType);
        DB::statement(sprintf(
            'ALTER TABLE %s MODIFY %s %s NULL',
            $this->quoteIdentifier($table),
            $this->quoteIdentifier($column),
            $columnType
        ));
    }

    /**
     * 校验标识符是否安全（字母/数字/下划线，最长 64 字符，符合 MySQL 限制）。
     */
    private function assertSafeIdentifier(string $name, string $label = 'identifier'): void
    {
        // 校验逻辑已收口到 SqlIdentifier；此处保留本服务的异常类型与消息话术。
        try {
            SqlIdentifier::assertSafe($name, "数据库标识符({$label})");
        } catch (\InvalidArgumentException $exception) {
            throw new \RuntimeException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * 校验列类型是否安全（仅允许 MySQL 标准类型字符）。
     */
    private function assertSafeColumnType(string $type): void
    {
        // 允许字母、数字、空格、括号、下划线、逗号
        if ($type === '' || strlen($type) > 128 || preg_match('/^[A-Za-z0-9\s(),_]+$/', $type) !== 1) {
            throw new \RuntimeException("非法列类型: {$type}");
        }
    }

    /**
     * 反引号包裹已校验的标识符。
     */
    private function quoteIdentifier(string $name): string
    {
        $this->assertSafeIdentifier($name);

        return '`'.$name.'`';
    }

    private function countOrphans(string $table, string $column, string $parentTable, string $parentColumn): int
    {
        $this->assertSafeIdentifier($table, 'table');
        $this->assertSafeIdentifier($column, 'column');
        $this->assertSafeIdentifier($parentTable, 'parentTable');
        $this->assertSafeIdentifier($parentColumn, 'parentColumn');

        if (! Schema::hasTable($table) || ! Schema::hasTable($parentTable) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        return DB::table($table)
            ->leftJoin($parentTable.' as parent', "{$table}.{$column}", '=', "parent.{$parentColumn}")
            ->whereNotNull("{$table}.{$column}")
            ->whereNull("parent.{$parentColumn}")
            ->count();
    }

    private function countMissingTraceId(string $table): int
    {
        $this->assertSafeIdentifier($table, 'table');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'trace_id')) {
            return 0;
        }

        return DB::table($table)
            ->where(function ($query) {
                $query->whereNull('trace_id')
                    ->orWhere('trace_id', '');
            })
            ->count();
    }

    private function backfillTraceIds(string $table): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'trace_id')) {
            return 0;
        }

        $rows = DB::table($table)
            ->select('id')
            ->where(function ($query) {
                $query->whereNull('trace_id')
                    ->orWhere('trace_id', '');
            })
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            DB::table($table)
                ->where('id', $row->id)
                ->update(['trace_id' => "legacy-{$table}-{$row->id}"]);
        }

        return $rows->count();
    }
}
