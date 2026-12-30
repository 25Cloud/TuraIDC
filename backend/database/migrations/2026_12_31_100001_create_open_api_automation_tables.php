<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 开放接口批处理任务与 Webhook 订阅的持久化表。
 *
 * 只新增三张独立表，不修改既有账单/服务/通知表；MySQL 5.7 兼容，
 * 使用普通 JSON/整数/字符串列和显式索引，不引入外键级联删除。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('open_api_batches')) {
            Schema::create('open_api_batches', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('api_key_id');
                $table->string('action', 32);
                $table->string('argument', 30);
                $table->string('ip_address', 45);
                $table->string('status', 20);
                $table->json('items');
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();
                $table->index(['api_key_id', 'user_id', 'id'], 'open_api_batches_key_user_id_idx');
                $table->index(['status', 'updated_at'], 'open_api_batches_status_updated_idx');
                $table->index(['api_key_id', 'finished_at', 'id'], 'open_api_batches_key_finished_idx');
            });
        }

        if (! Schema::hasTable('open_api_webhooks')) {
            Schema::create('open_api_webhooks', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('api_key_id');
                $table->string('endpoint', 512);
                $table->text('signing_key')->nullable();
                $table->json('events');
                $table->string('status', 20);
                $table->dateTime('enabled_at')->nullable();
                $table->dateTime('checked_at')->nullable();
                $table->json('cursors')->nullable();
                $table->timestamps();
                $table->index(['api_key_id', 'user_id', 'id'], 'open_api_webhooks_key_user_id_idx');
                $table->index(['status', 'checked_at'], 'open_api_webhooks_status_checked_idx');
            });
        }

        if (! Schema::hasTable('open_api_deliveries')) {
            Schema::create('open_api_deliveries', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('webhook_id');
                $table->string('event_id', 36)->unique();
                $table->string('event', 40);
                $table->unsignedBigInteger('resource_id')->nullable();
                $table->dateTime('occurred_at');
                $table->string('status', 20);
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->dateTime('next_attempt_at')->nullable();
                $table->timestamps();
                $table->unique(['webhook_id', 'event', 'resource_id'], 'open_delivery_unique_resource');
                $table->index(['status', 'next_attempt_at'], 'open_api_deliveries_status_next_idx');
                $table->index(['webhook_id', 'id'], 'open_api_deliveries_hook_id_idx');
            });
        }
    }

    public function down(): void
    {
        // 迁移只新增不回滚：删除自动化表会丢失任务、订阅与投递审计记录。
    }
};
