<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 支付渠道对账差异明细。
 *
 * 只为「对不上」的行建记录：金额不符、渠道单边、我方单边。
 * 对上的行不落表——同一区间正常匹配占绝大多数，全量落库没有查询价值。
 *
 * mismatch_type 语义（对账的核心结论，改动前先读 ChannelReconciliationService）：
 *  - amount_mismatch：双方都有该笔，但金额不一致（含手续费口径差异）
 *  - channel_only：渠道有、我方无 —— 掉单/回调丢失，需补记
 *  - local_only：我方有、渠道无 —— 虚记或已退款未同步，需核实
 *  - duplicate：同一单号在账单里出现多次 —— 渠道导出重复，需人工确认后再处理
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_reconciliation_items')) {
            return;
        }

        Schema::create('payment_reconciliation_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reconciliation_id');
            $table->string('mismatch_type', 30);
            $table->string('payment_no', 64)->nullable()->comment('我方支付单号，渠道单边时可能为空');
            $table->string('trade_no', 128)->nullable()->comment('渠道交易号');
            $table->decimal('channel_amount', 14, 2)->nullable();
            $table->decimal('local_amount', 14, 2)->nullable();
            $table->decimal('diff_amount', 14, 2)->default(0)->comment('渠道 − 我方');
            $table->dateTime('paid_at')->nullable();
            $table->string('detail', 500)->nullable()->comment('原始异常说明，如重复单号、脏数据');

            $table->dateTime('resolved_at')->nullable();
            $table->string('resolved_by', 100)->nullable();
            $table->string('resolve_note', 500)->nullable();

            $table->timestamps();

            $table->index(['reconciliation_id', 'mismatch_type'], 'payment_reconciliation_items_batch_type_index');
            $table->index('payment_no', 'payment_reconciliation_items_payment_no_index');
            $table->index('resolved_at', 'payment_reconciliation_items_resolved_at_index');

            // 明细属于批次：批次删掉时明细一并清理，不留孤儿行。
            // 复合索引已以 reconciliation_id 打头，可满足外键所需的索引。
            $table->foreign('reconciliation_id')
                ->references('id')
                ->on('payment_reconciliations')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliation_items');
    }
};
