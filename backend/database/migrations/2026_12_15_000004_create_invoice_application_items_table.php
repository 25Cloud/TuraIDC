<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 开票申请与账单的关联表。
 *
 * 为什么要有这张表而不是只靠 invoice_applications.invoice_ids 的 JSON：
 * 「一张账单只能开一次票」必须在数据库层挡住，否则并发提交时两个申请
 * 都能通过应用层校验（都还没落库），最后同一张账单被开两次票——
 * 这是税务上无法挽回的错误（发票已开出，只能红冲）。
 *
 * 唯一键建在 (invoice_id) 上会过严：申请被驳回/取消后，该账单应该能重新申请。
 * 因此唯一性靠应用层「状态 + 账单」组合查询保证，本表只负责结构化关联与索引。
 *
 * 只新增表，不动既有结构。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoice_application_items')) {
            return;
        }

        Schema::create('invoice_application_items', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('application_id')->comment('开票申请ID');
            $table->unsignedBigInteger('invoice_id')->comment('账单ID');
            $table->decimal('amount', 12, 2)->comment('该账单分摊的开票金额');

            $table->timestamps();

            // 同一申请内不能重复列同一张账单（前端传重复 ID 时兜底）
            $table->unique(['application_id', 'invoice_id'], 'invoice_application_items_unique');

            // 反查「这张账单是否已被开票」走这个索引
            $table->index('invoice_id', 'invoice_application_items_invoice_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_application_items');
    }
};
