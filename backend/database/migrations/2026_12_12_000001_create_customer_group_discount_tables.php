<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 客户组折扣：让没有代理组的用户、乃至未登录访客也能享受并看到折扣。
 *
 * 结构与代理组矩阵（agent_groups × product_discount_groups）完全对称，
 * 复用同一批商品折扣组；区别在于多一个 is_default 标记——
 * 默认客户组兜底覆盖「未指派客户组的用户」和「未登录访客」两类人群。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50);
            $table->string('code', 30)->unique();
            // 组内用户购买/续费未命中矩阵的商品时的全局兜底折扣率；null 表示只按矩阵生效
            $table->decimal('default_discount_rate', 5, 2)->nullable();
            // 默认客户组：未指派客户组的用户与未登录访客都按这一组解析折扣
            $table->boolean('is_default')->default(false);
            $table->tinyInteger('status')->default(1);
            $table->integer('sort_order')->default(0);
            $table->string('remark')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_group_discounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_group_id')->constrained('customer_groups')->cascadeOnDelete();
            $table->foreignId('product_discount_group_id')->constrained('product_discount_groups')->cascadeOnDelete();
            $table->decimal('discount_rate', 5, 2);
            $table->timestamps();
            $table->unique(['customer_group_id', 'product_discount_group_id'], 'customer_group_discount_unique');
        });

        // 预置一个默认客户组：未指派客户组的用户与未登录访客都落到它上面。
        // 折扣率留空（null）= 不打折，与升级前的行为一致；管理员只需在矩阵里填折扣率，
        // 不必先手工建组，否则「默认组」这个必填前提会变成一个隐性上手门槛。
        DB::table('customer_groups')->insert([
            'name' => '默认客户组',
            'code' => 'default',
            'default_discount_rate' => null,
            'is_default' => true,
            'status' => 1,
            'sort_order' => 0,
            'remark' => '系统预置：未指派客户组的用户与未登录访客按此组解析折扣',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('customer_group_id')->nullable()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['customer_group_id']);
            $table->dropColumn('customer_group_id');
        });

        Schema::dropIfExists('customer_group_discounts');
        Schema::dropIfExists('customer_groups');
    }
};
