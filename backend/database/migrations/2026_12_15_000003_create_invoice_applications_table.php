<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 开票申请单。
 *
 * 与 invoices（账单）的区别必须分清：**invoices 是账单，本表是开票申请**。
 * 账单记录"用户该付多少、付了多少"，开票申请记录"用户要求把这些账单开成一张票"。
 * 两者是多对多：一张申请可合并多张账单（企业月度合并开票），
 * 一张账单也只能开一次票（由 invoice_application_items 的唯一键保证）。
 *
 * title_snapshot 存抬头全量快照而不是只存 title_id：抬头后续被用户改掉或删掉，
 * 已提交申请的开票依据必须保持不变，否则财务对不上账。
 *
 * 只新增表，不动既有结构。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoice_applications')) {
            return;
        }

        Schema::create('invoice_applications', function (Blueprint $table): void {
            $table->id();

            $table->string('application_no', 32)->comment('申请单号，对外展示');
            $table->unsignedBigInteger('user_id')->comment('申请用户ID');

            // 保留来源抬头 ID 便于追溯，但开票依据以 title_snapshot 为准
            $table->unsignedBigInteger('invoice_title_id')->nullable()->comment('抬头来源ID（抬头可能被删，仅追溯用）');
            $table->json('title_snapshot')->comment('抬头全量快照 JSON');

            $table->string('invoice_kind', 20)->default('normal')
                ->comment('票种：normal（增值税普票）/ special（增值税专票）/ electronic（电子普票）');

            $table->decimal('amount', 12, 2)->comment('开票金额（所选账单实付合计，服务端重算）');
            $table->string('currency', 3)->default('CNY');

            // 账单 ID 列表冗余存一份便于展示；真正的唯一性约束在 invoice_application_items
            $table->json('invoice_ids')->comment('关联账单ID列表 JSON');

            $table->string('status', 20)->default('pending')
                ->comment('状态：pending/approved/issued/shipped/rejected/cancelled');

            $table->string('reject_reason', 255)->default('')->comment('驳回原因');

            // 纸质票的邮寄信息：电子票留空
            $table->string('express_company', 50)->default('')->comment('快递公司');
            $table->string('express_no', 100)->default('')->comment('快递单号');

            $table->unsignedBigInteger('reviewed_by')->nullable()->comment('审核管理员ID');
            $table->timestamp('reviewed_at')->nullable()->comment('审核时间');
            $table->timestamp('issued_at')->nullable()->comment('开具时间');

            $table->string('remark', 255)->default('')->comment('备注');
            $table->string('trace_id', 64)->default('')->comment('链路追踪号');

            $table->timestamps();

            $table->unique('application_no', 'invoice_applications_no_unique');
            $table->index(['user_id', 'status', 'id'], 'invoice_applications_user_status_idx');
            $table->index(['status', 'created_at'], 'invoice_applications_status_created_idx');
        });
    }

    /**
     * 回滚只删表：开票申请是业务事实，但本表尚未上线，
     * 回滚时没有存量数据需要保护。
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_applications');
    }
};
