<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 子账户（团队成员）。
 *
 * 企业客户诉求：主账号采购，运维/财务/开发分别用各自账号登录，看到同一批资源。
 * 官网默认文案已在宣传「子账号协作」，此前代码零实现。
 *
 * 关键设计：成员必须是**已注册用户**，不支持影子账号。
 * 理由：鉴权、日志、实名、二次验证全部复用既有链路；
 * 影子账号会凭空造出一套没有实名、没有 2FA 的登录入口，是安全漏洞。
 *
 * 只新增表，不动既有结构（MySQL 5.7.44 / 8.x 双兼容）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('team_members')) {
            return;
        }

        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('owner_user_id')->comment('主账号用户ID');
            $table->unsignedBigInteger('member_user_id')->comment('成员用户ID');

            $table->string('role', 20)->default('viewer')
                ->comment('角色：admin（可管理成员）/ operator（可操作资源）/ viewer（只读）');

            // 细粒度权限覆盖：为空表示完全按 role 的默认权限。
            // 预留给后续「只允许看账单不允许看服务」这类定制，第一阶段不消费。
            $table->json('permissions')->nullable()->comment('细粒度权限覆盖 JSON');

            $table->string('status', 20)->default('pending')
                ->comment('状态：pending（待接受）/ active（已激活）/ disabled（已停用）');

            // 邀请凭证：只存哈希。明文 token 只在创建时返回一次，
            // 与 api_keys 的密钥纪律一致——库泄露不等于可冒用。
            $table->string('invite_token_hash', 64)->default('')->comment('邀请令牌哈希');
            $table->timestamp('invited_at')->nullable()->comment('邀请时间');
            $table->timestamp('accepted_at')->nullable()->comment('接受时间');
            $table->timestamp('expires_at')->nullable()->comment('邀请过期时间');

            $table->timestamps();

            // 同一主账号下同一成员只能有一条记录（含 pending），
            // 否则重复邀请会产生多条待接受记录，接受时不知道激活哪条。
            $table->unique(['owner_user_id', 'member_user_id'], 'team_members_pair_unique');

            // 反查「我作为成员加入了哪些主账号」走这个索引
            $table->index(['member_user_id', 'status'], 'team_members_member_status_idx');
            $table->index(['owner_user_id', 'status'], 'team_members_owner_status_idx');
        });
    }

    /**
     * 回滚只删表：成员关系是可重建的授权配置，不承载资金。
     */
    public function down(): void
    {
        Schema::dropIfExists('team_members');
    }
};
