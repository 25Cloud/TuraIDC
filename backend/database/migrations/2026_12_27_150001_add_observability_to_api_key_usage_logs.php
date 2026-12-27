<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 开放接口调用审计的可观测字段：请求编号与业务状态码。
 *
 * 只新增可空列与一个辅助索引，存量行语义不变：
 *   - request_id 为 NULL 表示该行产生于上线前的旧版本；
 *   - business_code 为 NULL 表示未采集业务码（旧行或非 JSON 响应）；
 *   - 新增 (channel, created_at) 索引，供管理端监控按渠道 + 时间窗聚合时走索引范围扫描。
 *
 * 兼容 MySQL 5.7：仅使用普通列、普通索引与 information_schema 自带的 hasIndex 检查。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('api_key_usage_logs')) {
            return;
        }

        if (! Schema::hasColumn('api_key_usage_logs', 'request_id')) {
            Schema::table('api_key_usage_logs', function (Blueprint $table): void {
                $table->string('request_id', 64)
                    ->nullable()
                    ->after('duration_ms')
                    ->comment('请求编号，与响应头 X-Request-Id 一致；旧数据为 NULL');
            });
        }

        if (! Schema::hasColumn('api_key_usage_logs', 'business_code')) {
            Schema::table('api_key_usage_logs', function (Blueprint $table): void {
                $table->integer('business_code')
                    ->nullable()
                    ->after('request_id')
                    ->comment('业务状态码：0 成功，非 0 为错误码；旧数据为 NULL');
            });
        }

        if (! Schema::hasIndex('api_key_usage_logs', 'api_key_usage_logs_channel_created_idx')) {
            Schema::table('api_key_usage_logs', function (Blueprint $table): void {
                $table->index(['channel', 'created_at'], 'api_key_usage_logs_channel_created_idx');
            });
        }
    }

    public function down(): void
    {
        // 迁移只新增不回滚：保留可观测字段与索引，避免回滚时丢失审计数据。
    }
};
