<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 支付渠道对账批次。
 *
 * 每次导入一份渠道结算单就是一批，记录区间、来源、匹配统计与差异金额，
 * 差异明细落 payment_reconciliation_items。
 *
 * 金额列一律 decimal(14,2)：与 payments/invoices 口径一致，避免浮点误差。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_reconciliations')) {
            return;
        }

        Schema::create('payment_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->string('gateway_key', 50)->comment('渠道标识，与 payments.gateway_key 同口径');
            $table->dateTime('period_start')->comment('对账区间起');
            $table->dateTime('period_end')->comment('对账区间止');
            $table->string('source', 20)->default('file')->comment('数据来源：file=导入结算单');
            $table->string('file_name', 255)->nullable();
            $table->string('file_sha256', 64)->nullable()->comment('结算单指纹，用于识别重复导入');
            $table->string('format', 30)->default('generic')->comment('解析器标识');

            $table->unsignedInteger('channel_rows')->default(0)->comment('账单行数');
            $table->unsignedInteger('local_rows')->default(0)->comment('我方同期成功支付笔数');
            $table->unsignedInteger('matched_rows')->default(0);
            $table->unsignedInteger('amount_mismatch_rows')->default(0);
            $table->unsignedInteger('channel_only_rows')->default(0)->comment('渠道有我方无：掉单/漏记');
            $table->unsignedInteger('local_only_rows')->default(0)->comment('我方有渠道无：虚记/退款未同步');

            $table->decimal('channel_total_amount', 14, 2)->default(0);
            $table->decimal('local_total_amount', 14, 2)->default(0);
            $table->decimal('diff_total_amount', 14, 2)->default(0)->comment('渠道合计 − 我方合计');

            $table->string('status', 20)->default('completed')->comment('completed=比对完成');
            $table->string('operator', 100)->nullable();
            $table->string('trace_id', 64)->nullable();
            $table->string('remark', 500)->nullable();
            $table->timestamps();

            $table->index(['gateway_key', 'period_start', 'period_end'], 'payment_reconciliations_gateway_period_index');
            $table->index('file_sha256', 'payment_reconciliations_file_sha256_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliations');
    }
};
