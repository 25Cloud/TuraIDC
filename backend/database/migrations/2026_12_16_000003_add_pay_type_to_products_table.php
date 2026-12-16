<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 商品付款类型（对齐魔方 pay_type）。
 *
 * 决定商品的可售形态与购买页周期按钮：
 *   - recurring（默认）：周期订阅，沿用现有 RENEWABLE 周期与续费巡检；
 *   - free：免费领取，单一 free 周期、0 元，走既有零元账单直接收口链路；
 *   - onetime：一次性买断，单一 one_time 周期，价格取 pricing.one_time；
 *   - day / hour：按天 / 按小时——枚举与校验先就绪，计价与续费语义
 *     （到期推进、续费按钮、巡检口径）待产品确认后开放。
 *
 * 运行时保证：free/onetime 之外的未知值一律按 recurring 处理（安全默认，
 * 不改变存量商品行为）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'pay_type')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->string('pay_type', 20)
                    ->default('recurring')
                    ->after('allow_qty')
                    ->comment('付款类型：recurring/free/onetime/day/hour（对齐魔方 pay_type）');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'pay_type')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('pay_type');
            });
        }
    }
};
