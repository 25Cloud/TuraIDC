<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 发票抬头。
 *
 * 一个用户可以维护多个抬头（不同公司主体、个人/企业切换），这是企业客户的基本诉求：
 * 采购走公司主体、测试走个人，同一账号下两种都需要。
 *
 * 为什么单独建表而不是塞进 users：抬头是可枚举的实体（一个用户 N 个），
 * 且专票需要开户行、账号、注册地址、注册电话四项，塞进 users 会让用户表膨胀
 * 且大部分字段对多数用户恒为 NULL。
 *
 * 只新增表，不动既有结构（MySQL 5.7.44 / 8.x 双兼容，无 8.0 专属语法）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoice_titles')) {
            return;
        }

        Schema::create('invoice_titles', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('user_id')->comment('所属用户ID');

            $table->string('title_type', 20)->default('company')
                ->comment('抬头类型：personal（个人）/ company（企业）');

            $table->string('company_name', 150)->comment('单位名称或个人姓名');

            // 企业抬头必填、个人抬头可空。不在数据库层加 NOT NULL：
            // 个人抬头的税号本来就是空的，用应用层校验区分两种类型更清晰。
            $table->string('tax_no', 50)->default('')->comment('纳税人识别号（企业抬头必填）');

            // 专票四项：普票不需要，但允许提前填好，开票时按票种校验
            $table->string('bank_name', 100)->default('')->comment('开户银行（专票必填）');
            $table->string('bank_account', 50)->default('')->comment('银行账号（专票必填）');
            $table->string('registered_address', 200)->default('')->comment('注册地址（专票必填）');
            $table->string('registered_phone', 30)->default('')->comment('注册电话（专票必填）');

            // 电子发票收件邮箱：与账号邮箱分开，很多企业要求发到财务邮箱
            $table->string('receiver_email', 150)->default('')->comment('电子发票接收邮箱');

            $table->boolean('is_default')->default(false)->comment('是否默认抬头');

            $table->timestamps();
            $table->softDeletes();

            // 软删后同一用户可能有多个同名抬头，因此 (user_id, company_name) 不能做唯一键。
            // 只按「用户 + 默认标记」建索引，支撑列表查询与默认抬头查找。
            $table->index(['user_id', 'is_default'], 'invoice_titles_user_default_idx');
            $table->index(['user_id', 'deleted_at'], 'invoice_titles_user_deleted_idx');
        });
    }

    /**
     * 回滚只删表：抬头是用户可重建的输入数据，不承载资金或开票事实。
     * 已开具的发票在 tax_invoices 中保留抬头快照，不受本表删除影响。
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_titles');
    }
};
