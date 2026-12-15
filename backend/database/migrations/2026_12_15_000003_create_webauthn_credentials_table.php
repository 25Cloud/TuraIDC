<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Passkey（WebAuthn）凭证表。
 *
 * 为什么按 user_type + user_id 而不是两张表：管理端与客户端共用同一套
 * 注册/认证逻辑（同 user_two_factors 的取舍），一个身份可有多条凭证
 * （手机、笔记本、安全密钥各一条）。
 *
 * credential_id 是 base64url 原文（上游可达 1KB），唯一索引建在哈希上：
 * credential_hash = sha256(credential_id)，64 字符定长，避开 MySQL 5.7
 * utf8mb4 索引长度上限（767 字节）。
 *
 * public_key 存 PEM（lbuchs/WebAuthn 的 credentialPublicKey 原样），
 * sign_count 用于检测认证器克隆（每次断言后回写）。
 *
 * 只新增表，不动既有表结构（MySQL 5.7 / 8.x 双兼容，无 8.0 专属语法）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('webauthn_credentials')) {
            return;
        }

        Schema::create('webauthn_credentials', function (Blueprint $table): void {
            $table->id();

            $table->string('user_type', 8)->comment('身份类型：client（客户）/ admin（管理员）');
            $table->unsignedBigInteger('user_id')->comment('对应 users.id 或 admin_users.id');

            $table->text('credential_id')->comment('凭证 ID（base64url）');
            $table->char('credential_hash', 64)->comment('sha256(credential_id)，唯一索引');
            $table->text('public_key')->comment('凭证公钥 PEM');
            $table->unsignedBigInteger('sign_count')->default(0)->comment('认证器签名计数器');

            $table->string('aaguid', 64)->nullable()->comment('认证器 AAGUID');
            $table->string('label', 100)->default('')->comment('设备备注（如「MacBook 触控 ID」）');
            $table->json('transports')->nullable()->comment('认证器传输方式');
            $table->timestamp('last_used_at')->nullable()->comment('最近一次用于登录的时间');
            $table->timestamps();

            $table->unique('credential_hash', 'webauthn_credentials_hash_unique');
            $table->index(['user_type', 'user_id'], 'webauthn_credentials_owner_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webauthn_credentials');
    }
};
