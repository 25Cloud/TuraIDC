<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 开放接口调用审计的异常结果与告警事件字段。
 *
 * 只新增可空列与一个普通索引，存量行语义不变：
 *   - quote_items / quote_failed / quote_reason 留给报价结果诊断，历史请求为 NULL；
 *   - alert_event 记录触发或恢复的告警事件名，未产生告警的请求为 NULL；
 *   - 新增 (api_key_id, channel, created_at) 索引，供按密钥 + 渠道 + 时间窗查询命中。
 *
 * 与 main 分支的 2026_12_27_150001 可观测字段迁移互补，不重复添加 request_id /
 * business_code / (channel, created_at)。全程使用 hasTable / hasColumn / hasIndex
 * 检查保证重复执行幂等，仅使用 MySQL 5.7 兼容的普通列与普通索引。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('api_key_usage_logs')) {
            return;
        }

        $columns = [
            'quote_items' => fn (Blueprint $table) => $table->unsignedSmallInteger('quote_items')->nullable()->comment('报价总条数；旧数据为 NULL'),
            'quote_failed' => fn (Blueprint $table) => $table->unsignedSmallInteger('quote_failed')->nullable()->comment('报价失败条数；旧数据为 NULL'),
            'quote_reason' => fn (Blueprint $table) => $table->string('quote_reason', 32)->nullable()->comment('报价失败原因摘要；旧数据为 NULL'),
            'alert_event' => fn (Blueprint $table) => $table->string('alert_event', 32)->nullable()->comment('告警事件名，如 server / server_recovered；未触发为 NULL'),
        ];

        foreach ($columns as $column => $definition) {
            if (Schema::hasColumn('api_key_usage_logs', $column)) {
                continue;
            }

            Schema::table('api_key_usage_logs', function (Blueprint $table) use ($definition): void {
                $definition($table);
            });
        }

        if (! Schema::hasIndex('api_key_usage_logs', 'api_key_usage_logs_key_channel_idx')) {
            Schema::table('api_key_usage_logs', function (Blueprint $table): void {
                $table->index(['api_key_id', 'channel', 'created_at'], 'api_key_usage_logs_key_channel_idx');
            });
        }
    }

    public function down(): void
    {
        // 迁移只新增不回滚：保留诊断与告警字段及索引，避免回滚丢审计数据。
    }
};
