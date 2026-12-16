<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 商品级推介佣金率（对齐魔方商品编辑的「推介佣金」）。
 *
 * 语义：null = 跟随会员等级/全局费率（存量商品行为完全不变）；
 * 填了 > 0 的值 = 该商品成交时按此费率给推荐人计佣，覆盖等级费率。
 *
 * 只影响佣金结算，不影响买家看到的价格；因此站点资源不下发该字段
 * （佣金率是商家成本信息，不应暴露给前台）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'referral_reward_rate')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->decimal('referral_reward_rate', 5, 2)
                    ->nullable()
                    ->after('pay_type')
                    ->comment('商品级推介佣金率（百分比）；NULL = 跟随会员等级/全局费率');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'referral_reward_rate')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('referral_reward_rate');
            });
        }
    }
};
