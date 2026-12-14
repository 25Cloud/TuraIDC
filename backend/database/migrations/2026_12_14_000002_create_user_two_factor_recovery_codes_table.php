<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 两步验证恢复码。
 *
 * 恢复码是「手机丢了」时唯一的自救通道，因此：
 * - 只存 bcrypt 哈希（code_hash），明文只在生成时返回一次；
 * - 一次性消费靠 used_at 的 CAS 更新，RowsAffected == 1 才算用掉；
 * - 重新生成整批替换（旧码全部作废），不做增量。
 *
 * 索引 (user_type, user_id, used_at)：验证时按身份取未使用的码逐条 Hash::check，
 * 状态查询只 count 未使用条数，两者都走这条索引。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_two_factor_recovery_codes')) {
            return;
        }

        Schema::create('user_two_factor_recovery_codes', function (Blueprint $table): void {
            $table->id();

            $table->string('user_type', 8)->comment('身份类型：client（客户）/ admin（管理员）');
            $table->unsignedBigInteger('user_id')->comment('对应 users.id 或 admin_users.id');

            $table->string('code_hash', 255)->comment('恢复码 bcrypt 哈希');
            $table->timestamp('used_at')->nullable()->comment('使用时间，非空即已作废');

            // 恢复码只有 created_at，没有 updated_at 语义（写入后只可能被置 used_at）。
            $table->timestamp('created_at')->nullable();

            $table->index(['user_type', 'user_id', 'used_at'], 'user_two_factor_recovery_codes_identity_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_two_factor_recovery_codes');
    }
};
