<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 第三方登录提供商（配置驱动）。
 *
 * 为什么单开一张表而不是继续走插件：插件是从 plugins/social 目录里装载的，
 * 站长想接一个自建 OIDC（或换一个没做成插件的服务商）就得写代码。这张表把
 * 「用哪家、走什么协议、客户端凭据」变成后台可配的数据，代码只留三个驱动：
 * github / oidc / oauth2。
 *
 * code 同时是 user_social_bindings.provider 的值，必须稳定不可改
 * （改 code 会让已绑定的账号变成孤儿）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('oauth_providers')) {
            return;
        }

        Schema::create('oauth_providers', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique()->comment('稳定标识，同时写进 user_social_bindings.provider');
            $table->string('name', 100)->comment('展示名');
            $table->string('driver', 20)->default('oauth2')->comment('github|oidc|oauth2');
            $table->boolean('enabled')->default(false);
            $table->string('client_id', 255)->default('');
            // 与 LegacyEncrypted cast 配对：密文长度可能到 300+ 字符，varchar(255) 会截断
            $table->string('client_secret_cipher', 512)->default('');
            $table->string('auth_url', 500)->default('');
            $table->string('token_url', 500)->default('');
            $table->string('userinfo_url', 500)->default('');
            $table->string('scopes', 255)->default('openid profile email');
            $table->string('issuer', 500)->default('')->comment('OIDC 发现文档基址，留空按 auth_url 推导');
            $table->boolean('auto_register')->default(true)->comment('第三方身份未绑定且无同邮箱账号时自动注册');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('icon', 100)->default('');
            $table->timestamps();

            $table->index(['enabled', 'sort_order'], 'oauth_providers_enabled_sort_idx');
        });
    }

    public function down(): void
    {
        // 只新增不回滚：删除配置表会让已绑定的第三方账号全部失去登录入口
    }
};
