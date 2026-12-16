<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 商品级「允许一次购买多件」（对齐魔方 allow_qty）。
 *
 * 购买链路的 quantity 参数与计价缩放本来就在（quote/buildConfigPricingSnapshot
 * 均按 quantity 缩放），此前被 CheckoutService 硬性拦在 quantity===1。
 * 该开关解锁既有链路：默认 0（关闭，行为与此前一致），站长按商品开启。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'allow_qty')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->tinyInteger('allow_qty')
                    ->default(0)
                    ->after('stock')
                    ->comment('是否允许一次购买多件：0 否 1 是');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'allow_qty')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('allow_qty');
            });
        }
    }
};
