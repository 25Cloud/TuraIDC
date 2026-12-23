<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 第三方登录「按邮箱认领本地账号」的可信开关（默认关闭）。
 *
 * 只有上游明确声明 email_verified=true 才能按邮箱认领同邮箱的本地账号 / 自动注册。
 * 但并不是所有服务商都可靠地给出这个声明：GitHub 只允许把已验证邮箱设为公开邮箱，
 * 这一条是 GitHub 的行为约定而不是响应里的字段；部分自建 OIDC 会漏填、填错，
 * 或者管理员接了不强制验证邮箱的通用 OAuth2。站长需要能显式控制：
 *   - 关闭（默认）：不按邮箱认领、不按邮箱自动注册，未绑定的身份一律走注册表单；
 *   - 开启：信任驱动给出的 email_verified 声明，允许按已验证邮箱认领本地账号。
 * 关闭时已有绑定仍可登录（绑定的 social_uid 才是身份依据），不受影响。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('oauth_providers', 'email_claim_enabled')) {
            Schema::table('oauth_providers', function (Blueprint $table): void {
                $table->boolean('email_claim_enabled')
                    ->default(false)
                    ->after('auto_register')
                    ->comment('信任上游 email_verified 并按邮箱认领本地账号 / 自动注册');
            });
        }
    }

    public function down(): void
    {
        // 只新增不回滚
    }
};
