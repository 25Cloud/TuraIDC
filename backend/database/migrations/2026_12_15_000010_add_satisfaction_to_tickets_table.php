<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 工单满意度评分。
 *
 * 背景：工单关闭后系统没有任何反馈渠道，客服质量无从衡量。
 * 魔方财务有满意度评价，我们此前完全没有。
 *
 * 设计取舍：**不新增 ticket_ratings 表，直接在 tickets 上加列**。
 * 理由：一张工单最多一条评价（1:1），单独建表只是多一次 JOIN；
 * 且评价需要与工单状态一起查询（列表要显示"已评价"标记），
 * 同表读取更直接。
 *
 * 只新增列，不改既有列（MySQL 5.7.44 / 8.x 双兼容）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tickets')) {
            return;
        }

        if (Schema::hasColumn('tickets', 'satisfaction_rating')) {
            return;
        }

        Schema::table('tickets', function (Blueprint $table): void {
            // 1-5 星。NULL 表示未评价（而不是 0，0 无法区分"未评价"与"评价了0星"）
            $table->unsignedTinyInteger('satisfaction_rating')->nullable()
                ->comment('满意度评分 1-5，NULL=未评价');

            $table->string('satisfaction_comment', 500)->default('')
                ->comment('评价内容');

            $table->timestamp('rated_at')->nullable()->comment('评价时间');

            // 邀请评价的时间：用于判断"关闭后多久发的邀请"，
            // 也避免同一工单重复邀请。
            $table->timestamp('rating_invited_at')->nullable()->comment('邀请评价时间');

            $table->index(['satisfaction_rating', 'rated_at'], 'tickets_rating_idx');
        });
    }

    /**
     * 回滚删列：评价数据可重建（用户可重新评价），不承载资金。
     */
    public function down(): void
    {
        if (! Schema::hasTable('tickets') || ! Schema::hasColumn('tickets', 'satisfaction_rating')) {
            return;
        }

        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('tickets_rating_idx');
            $table->dropColumn(['satisfaction_rating', 'satisfaction_comment', 'rated_at', 'rating_invited_at']);
        });
    }
};
