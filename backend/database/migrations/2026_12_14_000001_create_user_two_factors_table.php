<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 两步验证（TOTP）主表。
 *
 * 为什么用 user_type + user_id 而不是两张表：管理端与客户端共用同一套验证逻辑，
 * 拆表会让服务层到处写 if ($type === 'admin') 的分支；单表 + 唯一键
 * (user_type, user_id) 就能把「一个身份只能有一套密钥」约束在数据库里。
 *
 * secret_cipher 用 App\Casts\LegacyEncrypted 落库，列必须够宽（512），
 * 否则 cast 会直接抛异常拒绝回退明文。
 *
 * 只新增表，不动既有表结构（MySQL 5.7.44 / 8.x 双兼容，无 8.0 专属语法）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_two_factors')) {
            return;
        }

        Schema::create('user_two_factors', function (Blueprint $table): void {
            $table->id();

            $table->string('user_type', 8)->comment('身份类型：client（客户）/ admin（管理员）');
            $table->unsignedBigInteger('user_id')->comment('对应 users.id 或 admin_users.id');

            $table->string('secret_cipher', 512)->comment('TOTP 密钥密文（LegacyEncrypted cast 解密）');

            // enabled_at 为空表示「已生成密钥但用户还没用验证码确认」，此状态下不拦登录。
            $table->timestamp('enabled_at')->nullable()->comment('确认启用时间，空值=待确认');
            $table->timestamp('last_used_at')->nullable()->comment('最近一次通过验证的时间');

            // 失败锁定放在主表而不是缓存：缓存过期/清空即可绕过锁定，而验证码是最后一道门。
            $table->unsignedTinyInteger('failed_attempts')->default(0)->comment('连续验证失败次数');
            $table->timestamp('locked_until')->nullable()->comment('失败锁定截止时间');

            $table->timestamps();

            $table->unique(['user_type', 'user_id'], 'user_two_factors_identity_unique');
        });
    }

    /**
     * 回滚只删表：密钥与恢复码都是可重建的派生凭据，
     * 不承载资金或台账，删掉后用户重新绑定即可。
     */
    public function down(): void
    {
        Schema::dropIfExists('user_two_factors');
    }
};
