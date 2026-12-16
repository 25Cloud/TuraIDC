<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 每周期独立初装费（对齐魔方定价表的「每周期两个数：初装费 + 价格」）。
 *
 * 存为独立 JSON 列而不是塞进 pricing：pricing 是纯价格（目录层 normalizePricing
 * 会丢弃嵌套与非正值），初装费是另一维计价数据，混进去会被归一器吃掉。
 *
 * 形状：{"monthly": "10.00", "annually": "50.00"}，键 = BillingCycle 值。
 * 未配置的周期回落到全局 setup_fee 列（保持既有语义），都没配置按 0 计。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'setup_fees')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->json('setup_fees')
                    ->nullable()
                    ->after('setup_fee')
                    ->comment('每周期独立初装费 {"monthly":"10.00"}；未配置周期回落 setup_fee 列');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'setup_fees')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('setup_fees');
            });
        }
    }
};
