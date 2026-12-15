<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 已开具的税务发票实体。
 *
 * 与 invoice_applications 的区别：申请是「用户想要票」，本表是「票已经开出来了」。
 * 一个申请正常对应一张票，但作废重开时会变成 1:N（旧票 voided + 新票 valid），
 * 所以用独立表而不是在申请上加几个字段。
 *
 * 作废不物理删除：发票一经开出就有税务编号，删记录会让账实不符，
 * 只能标记 voided 或 red_flushed 并保留原票号（与 payments 的审计边界纪律一致）。
 *
 * 只新增表，不动既有结构。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tax_invoices')) {
            return;
        }

        Schema::create('tax_invoices', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('application_id')->comment('来源申请单ID');
            $table->unsignedBigInteger('user_id')->comment('所属用户ID');

            $table->string('tax_invoice_no', 50)->comment('发票号码（税务系统）');
            $table->string('invoice_code', 50)->default('')->comment('发票代码（纸质票，电子票可空）');

            $table->decimal('amount', 12, 2)->comment('开票金额');
            $table->string('currency', 3)->default('CNY');

            $table->string('file_path', 255)->default('')->comment('电子发票文件路径');

            $table->string('status', 20)->default('valid')
                ->comment('状态：valid（有效）/ voided（已作废）/ red_flushed（已红冲）');

            $table->timestamp('voided_at')->nullable()->comment('作废时间');
            $table->string('void_reason', 255)->default('')->comment('作废原因');
            $table->unsignedBigInteger('voided_by')->nullable()->comment('作废操作管理员ID');

            $table->timestamps();

            // 发票号码全局唯一：这是税务系统的硬约束，重复号码意味着录入错误或重复开票
            $table->unique('tax_invoice_no', 'tax_invoices_no_unique');
            $table->index(['user_id', 'status'], 'tax_invoices_user_status_idx');
            $table->index('application_id', 'tax_invoices_application_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_invoices');
    }
};
