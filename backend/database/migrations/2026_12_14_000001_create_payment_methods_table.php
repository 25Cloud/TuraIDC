<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 支付方式展示目录：把「用户看到的支付方式」从「插件渠道名 + 上游支付类型」里解耦出来。
 *
 * 改造前用户端看到的是「易支付 - 微信」「GorixPay - 支付宝」这类拼出来的文案，
 * 因为展示名直接取插件清单的渠道名。这里单独存一张展示目录表：
 *
 * - `method_key` 既是展示行的唯一标识，也是传给上游的 `payment_type`（本期两者相等，
 *   受 `EpayClient::normalizePaymentType` 白名单约束，放开自定义 slug 属第二期）；
 * - `display_name` / `icon` / `description` 完全由管理员配置，用户端只读这一份；
 * - `enabled` / `sort_order` 决定某个方式是否上架、排在第几。
 *
 * 只影响展示：支付回调、退款、验签一律不看这张表。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_methods')) {
            return;
        }

        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            // 同时作为传给上游的 payment_type（本期二者相等，见执行计划的决策日志）
            $table->string('method_key', 50)->unique();
            $table->string('display_name', 50);
            // 令牌名（alipay / wxpay / unionpay / card）或 http(s) 图片地址，留空表示用前端默认图标
            $table->string('icon', 255)->nullable();
            // 用户端第二行文案；留空时用 display_name 兜底
            $table->string('description', 255)->nullable();
            $table->boolean('enabled')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['enabled', 'sort_order'], 'payment_methods_enabled_sort_index');
        });

        if (DB::table('payment_methods')->exists()) {
            return;
        }

        DB::table('payment_methods')->insert([
            [
                'method_key' => 'alipay',
                'display_name' => '支付宝',
                'icon' => 'alipay',
                'description' => null,
                'enabled' => true,
                'sort_order' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'method_key' => 'wxpay',
                'display_name' => '微信支付',
                'icon' => 'wxpay',
                'description' => null,
                'enabled' => true,
                'sort_order' => 20,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
