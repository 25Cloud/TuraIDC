<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\UserTwoFactor;
use App\Models\WebAuthnCredential;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 管理端 Passkey（WebAuthn）接口。
 *
 * 覆盖「不需要真实认证器」的那部分：挑战下发、凭证归属、一次性 challenge、
 * 未绑定账号的错误口径、删除与数量上限。真正的 attestation / assertion
 * 密码学校验由前端 e2e（stub 认证器 + 字段断言）与真实设备验证负责。
 */
class AdminPasskeyTest extends TestCase
{
    private const PASSWORD = 'Temp@123456';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('webauthn_credentials')) {
            $this->markTestSkipped('webauthn_credentials 表不存在，请先在测试库执行 migrate');
        }

        Cache::flush();
    }

    public function test_guest_cannot_list_passkeys(): void
    {
        $this->getJson('/api/v2/admin/auth/passkey')->assertUnauthorized();
    }

    public function test_authenticated_admin_sees_empty_list_before_binding(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v2/admin/auth/passkey')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.items', []);
    }

    /**
     * rpId 必须取「发起认证的页面域名」（Origin 头），不能取 API 域名：
     * 管理端 admin.25y.cn 与 API api.25y.cn 不同域，按 API 域名下发 rp.id
     * 会被浏览器拒绝（rp.id 不是页面 origin 的注册域）。
     */
    public function test_register_options_uses_page_origin_as_rp_id(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $this->withHeader('Origin', 'https://admin.example.com')
            ->postJson('/api/v2/admin/auth/passkey/register/options')
            ->assertOk()
            ->assertJsonPath('data.publicKey.rp.id', 'admin.example.com');

        // 没有 Origin（同域部署 / 命令行）时退回请求 host：这里只断言不再沿用
        // 上一个 Origin，host 的具体值取决于测试客户端（symfony 默认 localhost）
        $this->flushHeaders();
        $this->postJson('/api/v2/admin/auth/passkey/register/options')
            ->assertOk()
            ->assertJsonMissingPath('error')
            ->assertJsonPath('data.publicKey.rp.id', fn (mixed $value): bool => is_string($value) && $value !== 'admin.example.com');
    }

    public function test_register_options_returns_challenge_and_stores_one_time_token(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v2/admin/auth/passkey/register/options')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonStructure([
                'data' => [
                    'publicKey' => ['challenge', 'rp', 'user', 'pubKeyCredParams'],
                    'challenge_token',
                ],
            ]);

        $token = (string) $response->json('data.challenge_token');
        $this->assertNotSame('', $token);

        // challenge 一次性：把缓存里的值取走后重放，第二次必须过期
        $key = 'webauthn:challenge:'.hash('sha256', $token);
        $this->assertNotNull(Cache::get($key));
        Cache::forget($key);

        $this->postJson('/api/v2/admin/auth/passkey/register', [
            'challenge_token' => $token,
            'client_data_json' => 'AAAA',
            'attestation_object' => 'AAAA',
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_login_options_rejects_account_without_passkey(): void
    {
        $admin = $this->createAdmin();

        // 未绑定 Passkey 的账号与不存在的账号返回同一个错误，避免账号探测
        $this->postJson('/api/v2/admin/auth/passkey/login/options', [
            'username' => $admin->username,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '该账号未绑定 Passkey');

        $this->postJson('/api/v2/admin/auth/passkey/login/options', [
            'username' => 'no-such-admin-'.bin2hex(random_bytes(4)),
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', '该账号未绑定 Passkey');
    }

    public function test_login_options_returns_allow_credentials_for_bound_admin(): void
    {
        $admin = $this->createAdmin();
        $this->bindPasskey($admin, 'Y3JlZGVudGlhbC1pZA');

        $response = $this->postJson('/api/v2/admin/auth/passkey/login/options', [
            'username' => $admin->username,
        ])->assertOk()->assertJsonPath('code', 0);

        $this->assertSame((int) $admin->id, (int) $response->json('data.user_id'));
        $this->assertNotEmpty($response->json('data.publicKey.allowCredentials'));
        $this->assertNotSame('', (string) $response->json('data.challenge_token'));
    }

    public function test_login_rejects_credential_of_another_admin(): void
    {
        $owner = $this->createAdmin();
        $this->bindPasskey($owner, 'b3duZXItY3JlZGVudGlhbA');
        $other = $this->createAdmin();

        $this->postJson('/api/v2/admin/auth/passkey/login', [
            'challenge_token' => 'any-token',
            'user_id' => (int) $other->id,
            'credential_id' => 'b3duZXItY3JlZGVudGlhbA',
            'client_data_json' => 'AAAA',
            'authenticator_data' => 'AAAA',
            'signature' => 'AAAA',
        ])->assertStatus(410); // challenge 不存在 → 先过期，不会泄漏凭证归属
    }

    public function test_delete_removes_only_own_credential(): void
    {
        $owner = $this->createAdmin();
        $credential = $this->bindPasskey($owner, 'ZGVsZXRlLW1l');
        $other = $this->createAdmin();
        Sanctum::actingAs($other);

        // 别人的凭证：按 404 处理（不暴露存在性）
        $this->deleteJson('/api/v2/admin/auth/passkey/'.$credential->id)->assertStatus(404);

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/v2/admin/auth/passkey/'.$credential->id)
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertFalse(
            WebAuthnCredential::query()
                ->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $owner->id)
                ->exists()
        );
    }

    public function test_credential_quota_blocks_register_options(): void
    {
        $admin = $this->createAdmin();
        for ($index = 0; $index < 10; $index += 1) {
            $this->bindPasskey($admin, 'cXVvdGEtY3JlZC0'.$index);
        }

        Sanctum::actingAs($admin);

        $this->postJson('/api/v2/admin/auth/passkey/register/options')
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    private function bindPasskey(AdminUser $admin, string $credentialId): WebAuthnCredential
    {
        return WebAuthnCredential::query()->create([
            'user_type' => UserTwoFactor::TYPE_ADMIN,
            'user_id' => (int) $admin->id,
            'credential_id' => $credentialId,
            'credential_hash' => hash('sha256', $credentialId),
            'public_key' => "-----BEGIN PUBLIC KEY-----\nZmFrZQ==\n-----END PUBLIC KEY-----\n",
            'sign_count' => 0,
            'label' => 'test device',
            'transports' => ['internal'],
        ]);
    }

    private function createAdmin(): AdminUser
    {
        $role = Role::query()->create([
            'name' => 'passkey-role-'.bin2hex(random_bytes(4)),
            'label' => 'Passkey Role',
            'permissions' => [AdminPermissions::ALL],
        ]);

        return AdminUser::query()->create([
            'username' => 'passkey-admin-'.bin2hex(random_bytes(4)),
            'password' => self::PASSWORD,
            'nickname' => 'Passkey Admin',
            'email' => 'passkey-'.bin2hex(random_bytes(4)).'@example.com',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }
}
