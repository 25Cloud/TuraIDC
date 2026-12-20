<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\WebAuthnCredential;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 客户端 Passkey（WebAuthn）接口。
 *
 * 与 AdminPasskeyTest 同构：只覆盖「不需要真实认证器」的部分——挑战下发、
 * 凭证归属隔离、一次性 challenge、未绑定账号的错误口径、删除。
 * 真正的 attestation / assertion 密码学校验由前端 e2e（stub 认证器）与真实设备负责。
 */
class ClientPasskeyTest extends TestCase
{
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
        $this->getJson('/api/v2/client/auth/passkey')->assertUnauthorized();
    }

    public function test_authenticated_client_sees_empty_list_before_binding(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user);

        $this->getJson('/api/v2/client/auth/passkey')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.items', []);
    }

    public function test_login_options_reject_account_without_passkey(): void
    {
        $user = $this->createUser();

        // 账号不存在与「没绑过 Passkey」必须给同一个口径，避免账号探测
        $this->postJson('/api/v2/client/auth/passkey/login/options', ['username' => (string) $user->email])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->postJson('/api/v2/client/auth/passkey/login/options', ['username' => 'nobody-'.bin2hex(random_bytes(4)).'@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_login_options_issue_challenge_with_rp_from_origin(): void
    {
        $user = $this->createUser();
        $this->bindCredential($user);

        $response = $this->postJson(
            '/api/v2/client/auth/passkey/login/options',
            ['username' => (string) $user->email],
            ['Origin' => 'https://console.example.com'],
        );

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.publicKey.rpId', 'console.example.com')
            ->assertJsonStructure([
                'data' => [
                    'publicKey' => ['challenge', 'allowCredentials'],
                    'challenge_token',
                    'user_id',
                ],
            ]);

        $this->assertSame((int) $user->id, (int) $response->json('data.user_id'));
    }

    public function test_register_options_requires_login(): void
    {
        $this->postJson('/api/v2/client/auth/passkey/register/options')->assertUnauthorized();
    }

    public function test_client_can_delete_own_credential_but_not_another_users(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $credential = $this->bindCredential($owner);

        Sanctum::actingAs($other);
        $this->deleteJson('/api/v2/client/auth/passkey/'.$credential->id)->assertStatus(404);

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/v2/client/auth/passkey/'.$credential->id)
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertSame(0, WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $owner->id)->count());
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create([
            'email' => 'passkey-user-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '133'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
    }

    private function bindCredential(User $user): WebAuthnCredential
    {
        return WebAuthnCredential::query()->create([
            'user_type' => UserTwoFactor::TYPE_CLIENT,
            'user_id' => (int) $user->id,
            'credential_id' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'credential_hash' => hash('sha256', bin2hex(random_bytes(8))),
            'public_key' => 'test-public-key',
            'sign_count' => 0,
            'label' => '测试设备',
            'transports' => ['internal'],
        ]);
    }
}
