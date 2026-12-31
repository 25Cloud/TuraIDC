<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_refund_holds', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->bigIncrements('id');
            // 0 表示账单/订单级主 hold（尚无关联 service 或覆盖同单多实例）；
            // 真实 service_id 行用于精确标记本次退款关联的 PENDING 实例。
            $table->unsignedBigInteger('service_id')->default(0);
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('invoice_id');
            $table->string('reason', 120);
            $table->string('trace_id', 64)->nullable();
            $table->string('created_by', 100)->nullable();
            // active_flag=1 表示有效 hold；释放时置 NULL，利用 MySQL 唯一索引允许多个 NULL
            // 保留历史审计行。MySQL 5.7 不支持带 WHERE 的部分唯一索引。
            $table->unsignedTinyInteger('active_flag')->nullable()->default(1);
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 120)->nullable();
            $table->timestamps();

            $table->unique(['invoice_id', 'service_id', 'active_flag'], 'srh_invoice_service_active_uniq');
            $table->index(['service_id', 'active_flag'], 'srh_service_active_idx');
            $table->index(['order_id', 'active_flag'], 'srh_order_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_refund_holds');
    }
};
