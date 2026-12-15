<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 站内信群发批次。
 *
 * 背景：此前只有单条测试发送，运营想给一批客户发通知只能手工逐个点。
 *
 * 为什么记录批次而不是只发完就算：
 * 群发是不可逆动作，必须能回答「谁在什么时候给多少人发了什么」。
 * 出问题时（发错人群、内容有误）要能立刻定位影响范围。
 *
 * 只新增表，不动既有结构。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('broadcast_batches')) {
            return;
        }

        Schema::create('broadcast_batches', function (Blueprint $table): void {
            $table->id();

            $table->string('title', 200)->comment('通知标题');
            $table->text('content')->comment('通知内容');

            // 人群筛选条件快照：事后要知道"当时发给了哪些人"，
            // 只存结果数量不够，得能复现筛选口径。
            $table->json('filters')->nullable()->comment('人群筛选条件快照');
            $table->json('target_user_ids')->nullable()->comment('目标用户ID列表（上限内全量存）');

            $table->unsignedInteger('target_count')->default(0)->comment('目标人数');
            $table->unsignedInteger('sent_count')->default(0)->comment('实际发送成功数');
            $table->unsignedInteger('failed_count')->default(0)->comment('失败数');

            $table->string('status', 20)->default('pending')
                ->comment('状态：pending（待发送）/ sending（发送中）/ done（已完成）/ failed（失败）');

            // 是否按营销消息发送：营销类受用户通知偏好约束
            $table->boolean('marketing')->default(false)->comment('是否营销类（受用户偏好约束）');

            $table->unsignedBigInteger('created_by')->nullable()->comment('发起的管理员ID');
            $table->timestamp('started_at')->nullable()->comment('开始发送时间');
            $table->timestamp('finished_at')->nullable()->comment('发送完成时间');
            $table->string('error_message', 500)->default('')->comment('失败原因');

            $table->timestamps();

            $table->index(['status', 'created_at'], 'broadcast_batches_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_batches');
    }
};
