<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 第三方登录绑定表。
 *
 * 为什么不给 users 加渠道列：11 个渠道 × (uid / nickname / avatar / token) 会加
 * 40 多列，且每接一个新渠道都要动 users 表。独立表可以无迁移地扩渠道。
 *
 * 唯一键 `(provider, channel, social_uid)` 是安全边界：登录时只认这一行的存在，
 * 绝不凭 social_uid 直接登入既有账号——否则聚合服务泄露或被伪造回调即可登入任意账号。
 *
 * 只新增表，不动既有表结构（MySQL 5.7.44 / 8.x 双兼容，无 8.0 专属语法）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_social_bindings')) {
            return;
        }

        Schema::create('user_social_bindings', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('user_id')->comment('本地用户 ID');
            $table->string('provider', 32)->comment('第三方登录插件标识，如 rainbow');
            $table->string('channel', 32)->comment('渠道，如 qq / wx / alipay');
            $table->string('social_uid', 191)->comment('第三方渠道内的用户唯一标识');

            $table->string('nickname', 120)->default('')->comment('第三方昵称，仅展示');
            $table->string('avatar', 512)->default('')->comment('第三方头像 URL，仅展示');
            $table->string('gender', 16)->default('')->comment('第三方性别，仅展示');
            $table->string('location', 120)->default('')->comment('第三方所在地，仅展示');

            $table->timestamps();

            // 同一第三方身份只能绑一个本地账号；同一本地账号同一渠道也只能绑一个。
            // 后者用唯一索引挡住「一个用户绑两个 QQ」这种容易把自己绕晕的状态。
            $table->unique(['provider', 'channel', 'social_uid'], 'user_social_bindings_identity_unique');
            $table->unique(['user_id', 'provider', 'channel'], 'user_social_bindings_user_channel_unique');

            $table->index('user_id', 'user_social_bindings_user_id_index');
        });
    }

    /**
     * 回滚只删表。绑定关系一旦删除无法恢复，但它是可重建的派生关系，
     * 不承载资金或台账，因此允许随回滚移除。
     */
    public function down(): void
    {
        Schema::dropIfExists('user_social_bindings');
    }
};
