<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 企业实名认证。
 *
 * 为什么单独建表而不复用 verification_histories：
 * 企业认证的字段（信用代码、法人、执照）与个人认证（姓名、身份证）差异很大，
 * 混表会产生大量 NULL 列；且企业认证有「同一信用代码只能被一个账号认证」的
 * 全局唯一约束，个人表没有对应语义。
 *
 * 与 users 表的关系：认证通过后仍写 users.verification_status（复用既有字段），
 * 不改 users 结构。查询时联合本表判断是企业还是个人认证。
 *
 * 只新增表，不动既有结构（MySQL 5.7.44 / 8.x 双兼容，无 8.0 专属语法）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enterprise_verifications')) {
            return;
        }

        Schema::create('enterprise_verifications', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('user_id')->comment('提交用户ID');

            $table->string('company_name', 150)->comment('企业名称');
            // 统一社会信用代码 18 位。全局唯一：同一个企业不能挂在两个账号下，
            // 否则「企业客户」的账期与发票抬头会分散，财务无法归集。
            $table->string('credit_code', 50)->comment('统一社会信用代码');

            $table->string('legal_person', 50)->comment('法定代表人姓名');
            // 法人身份证号属敏感信息，走 LegacyEncrypted cast 加密存储。
            // 列宽 512 是 cast 的硬要求：密文比明文长很多，窄列会直接抛异常。
            $table->string('legal_person_id_cipher', 512)->comment('法人身份证号密文');

            $table->string('contact_name', 50)->default('')->comment('联系人姓名');
            $table->string('contact_phone', 30)->default('')->comment('联系电话');
            $table->string('license_path', 255)->default('')->comment('营业执照图片路径');

            $table->string('status', 20)->default('pending')
                ->comment('状态：pending（待审核）/ approved（已通过）/ rejected（已驳回）');
            $table->string('reject_reason', 255)->default('')->comment('驳回原因');

            // 第一阶段走人工审核，不接第三方核验。provider_key 预留给后续接入
            // （企业三要素核验接口覆盖不一，人工审核可立即上线不阻塞注册）。
            $table->string('provider_key', 50)->default('')->comment('核验渠道标识（人工审核时为空）');
            $table->json('provider_response')->nullable()->comment('渠道原始响应（脱敏后）');

            $table->unsignedBigInteger('reviewed_by')->nullable()->comment('审核管理员ID');
            $table->timestamp('reviewed_at')->nullable()->comment('审核时间');
            $table->timestamp('verified_at')->nullable()->comment('认证通过时间');

            $table->timestamps();

            $table->index(['user_id', 'status'], 'enterprise_verifications_user_status_idx');
            $table->index(['status', 'created_at'], 'enterprise_verifications_status_created_idx');
            // 唯一键建在 credit_code 上：数据库层挡住重复认证。
            // 注意被驳回的记录同样占着这个键，因此驳回后重新提交要复用原记录
            // （服务层按 user_id 找最新记录做 update，不插新行）。
            $table->unique('credit_code', 'enterprise_verifications_credit_code_unique');
        });
    }

    /**
     * 回滚只删表：企业认证是用户可重新提交的资料，不承载资金。
     */
    public function down(): void
    {
        Schema::dropIfExists('enterprise_verifications');
    }
};
