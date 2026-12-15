<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 信用额度流水。
 *
 * 背景：user_accounts.credit_limit（授信额度）字段早已存在，但全仓零业务逻辑——
 * 不参与下单、不参与账单抵扣、无账期概念。企业客户「先用后付」的诉求无法满足。
 *
 * 设计取舍：**不新增 credit_used 字段**，已用额度由本表聚合得出。
 * 理由：余额类字段用「存字段 + 每次增减」的写法，一旦某条路径漏更新就永久错账，
 * 且无法追溯是哪一笔造成的。流水表天然可对账、可审计、可回溯，
 * 与项目既有的 balance_logs 纪律一致。
 *
 * 金额符号约定：consume 为正（占用额度），repay 为负（归还额度），
 * adjust 可正可负（管理员调账）。因此「已用额度 = SUM(amount)」。
 *
 * 只新增表，不动既有结构（MySQL 5.7.44 / 8.x 双兼容）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('credit_records')) {
            return;
        }

        Schema::create('credit_records', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('user_id')->comment('用户ID');

            $table->string('type', 20)->comment('类型：consume（信用消费）/ repay（还款）/ adjust（管理员调账）');

            // 金额用 decimal(12,2) 与 user_accounts 一致，禁止 float。
            // consume 为正、repay 为负，已用额度即本列求和。
            $table->decimal('amount', 12, 2)->comment('变动金额（消费为正，还款为负）');

            $table->decimal('used_after', 12, 2)->comment('本次变动后的已用额度快照');

            // 关联账单：信用消费必须能追溯到是哪张账单占的额度，
            // 否则对账时无法判断某笔已用额度该由哪张账单归还。
            $table->unsignedBigInteger('invoice_id')->nullable()->comment('关联账单ID');

            $table->string('remark', 255)->default('')->comment('备注');
            $table->string('trace_id', 64)->default('')->comment('链路追踪号');
            $table->string('operator', 50)->default('')->comment('操作人（管理员调账时有值）');

            $table->timestamps();

            $table->index(['user_id', 'created_at'], 'credit_records_user_created_idx');
            $table->index('invoice_id', 'credit_records_invoice_idx');
        });
    }

    /**
     * 回滚只删表：信用流水属业务事实，但本表尚未上线，无存量数据需保护。
     */
    public function down(): void
    {
        Schema::dropIfExists('credit_records');
    }
};
