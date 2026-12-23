<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 运维告警发送台账。
 *
 * 为什么要落库而不是只写日志：告警本身可能失败（webhook 地址错、对方服务挂了、
 * 网络不通），而这些失败恰恰是运维最需要知道的。只写文件日志的话，
 * 「告警没发出去」这件事本身不会被任何人看到——形成告警链路的静默失效。
 * 落库后管理端能查「最近有哪些告警发送失败」，运维可以据此发现通道本身坏了。
 *
 * 与 audit 表的区别：本表只服务告警通道自身的可观测性，不承担业务审计职责，
 * 因此允许按保留策略清理（见 alert:prune-logs 命令）。
 *
 * 只新增表，不动既有结构（MySQL 5.7.44 / 8.x 双兼容，无 8.0 专属语法）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('alert_logs')) {
            return;
        }

        Schema::create('alert_logs', function (Blueprint $table): void {
            $table->id();

            $table->string('scene', 50)->comment('告警场景标识，见 AlertScene 常量');
            $table->string('level', 20)->comment('级别：info / warning / critical');
            $table->string('title', 200)->comment('告警标题');

            // context 存触发告警时的业务上下文（供应商名、订单号、积压数等）。
            // 不放敏感字段：告警会发到外部群，凭据一律不进 context。
            $table->json('context')->nullable()->comment('触发上下文 JSON（不含凭据）');

            $table->string('channel', 30)->default('')->comment('发送通道：wecom / dingtalk / feishu');
            $table->boolean('success')->default(false)->comment('发送是否成功');
            $table->string('error_message', 500)->default('')->comment('失败原因');

            // 同一条告警可能发往多个通道，用 group_key 把一次告警的多条通道记录串起来。
            $table->string('group_key', 64)->default('')->comment('同一次告警的分组标识');

            $table->timestamps();

            $table->index(['scene', 'created_at'], 'alert_logs_scene_created_idx');
            $table->index(['level', 'created_at'], 'alert_logs_level_created_idx');
            $table->index(['success', 'created_at'], 'alert_logs_success_created_idx');
            $table->index('group_key', 'alert_logs_group_key_idx');
        });
    }

    /**
     * 回滚只删表：告警台账是可重建的运维观测数据，不承载资金或业务事实。
     */
    public function down(): void
    {
        Schema::dropIfExists('alert_logs');
    }
};
