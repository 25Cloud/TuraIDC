<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 多币种：币种定义与汇率。
 *
 * 核心设计：**商品定价永远以站点本位币（base currency）为准**，不改动计价链路。
 * 多币种只影响「展示」与「结算时的换算 + 锁汇」。
 *
 * 为什么这样设计：
 * - 现有 `products.pricing` 是 JSON 存各周期价格，改成「每币种一行」会让
 *   HandlesOrderCalculation 的 1464 行计价逻辑全部要动，风险极高；
 * - 汇率本身是浮动的，商品定价不应该跟着汇率变；
 * - 账单必须锁汇（下单时定死汇率），否则用户看到的价格与实付不一致。
 *
 * 两张表：
 * - `currencies`：站点支持哪些币种，哪个是本位币；
 * - `exchange_rates`：汇率历史。**只新增不更新**，因为账单要按历史汇率回溯，
 *   覆盖旧汇率会让历史账单的换算依据消失。
 *
 * 只新增表，不动既有结构（MySQL 5.7.44 / 8.x 双兼容）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $table): void {
                $table->id();

                // ISO 4217 三字母代码，如 CNY / USD / HKD
                $table->string('code', 3)->comment('币种代码（ISO 4217）');
                $table->string('name', 50)->comment('币种名称，如「人民币」');
                $table->string('symbol', 10)->default('')->comment('货币符号，如 ¥ / $');

                // 小数位：JPY 是 0 位，多数币种 2 位。
                // 不做这个字段的话，日元金额会被多算两位。
                $table->unsignedTinyInteger('decimals')->default(2)->comment('小数位数');

                // 本位币：站点定价基准。全表只允许一条为 true（应用层保证）。
                // 本位币的汇率恒为 1，不参与换算。
                $table->boolean('is_base')->default(false)->comment('是否本位币（定价基准）');

                $table->boolean('enabled')->default(false)->comment('是否在前台可选');

                // 展示顺序：运营希望把常用币种排在前面
                $table->unsignedSmallInteger('sort_order')->default(0)->comment('排序权重');

                $table->timestamps();

                $table->unique('code', 'currencies_code_unique');
                $table->index(['enabled', 'sort_order'], 'currencies_enabled_sort_idx');
            });
        }

        if (! Schema::hasTable('exchange_rates')) {
            Schema::create('exchange_rates', function (Blueprint $table): void {
                $table->id();

                $table->string('base_code', 3)->comment('基准币种（通常是本位币）');
                $table->string('quote_code', 3)->comment('报价币种');

                // 汇率精度必须高于金额：6 位小数。
                // 只留 2 位会让小额币种（如 JPY→CNY 约 0.048）精度严重不足。
                $table->decimal('rate', 18, 6)->comment('1 单位 base 可兑换多少 quote');

                // 来源：api（自动拉取）/ manual（管理员手工录入）
                $table->string('source', 20)->default('api')->comment('来源：api / manual');

                // 拉取时间与生效时间分开：
                // API 可能返回「昨日收盘价」，那是 effective_at，不是 fetched_at。
                $table->timestamp('effective_at')->nullable()->comment('该汇率对应的行情时间');
                $table->timestamp('fetched_at')->nullable()->comment('写入时间');

                $table->timestamps();

                // 同一对币种允许多条历史记录，按时间倒序取最新。
                // 不加唯一键：账单锁汇依赖历史，覆盖旧记录会让历史账单失去依据。
                $table->index(['base_code', 'quote_code', 'fetched_at'], 'exchange_rates_pair_fetched_idx');
            });
        }
    }

    /**
     * 回滚只删表：汇率是外部行情数据，可重新拉取；
     * 但已锁汇的账单存了汇率快照，不依赖本表。
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('currencies');
    }
};
