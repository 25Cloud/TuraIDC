<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\TwoFactor\TotpService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Auth\VerificationCodeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 客户侧两步验证登录链路。
 *
 * 核心不变量（每一条都对应一种真实的绕过路径）：
 * - 启用 2FA 后，密码/验证码/第三方登录都不得直接签发 token；
 * - challenge 由服务端解出身份，请求体里的任何账号标识都不起作用；
 * - 验证码连错 5 次锁定 5 分钟，恢复码一次性，challenge 一次性且绑定 UA；
 * - 关闭 2FA 必须密码 + 验证码 step-up，并吊销该账号全部 token。
 */
class ClientTwoFactorLoginTest extends TestCase
{
    private const PASSWORD = 'Temp@123456';

    private TotpService $totp;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('user_two_factors') || ! Schema::hasTable('user_two_factor_recovery_codes')) {
            $this->markTestSkipped('两步验证相关表不存在，请先在测试库执行 migrate');
        }

        $this->totp = app(TotpService::class);
        Cache::store('redis_volatile')->flush();
        RateLimiter::clear('client-2fa:127.0.0.1');
    }

    public function test_password_login_without_two_factor_issues_token_directly(): void
    {
        $user = $this->createClient();

        $this->postJson('/api/v2/client/login', [
            'account' => $user->email,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '')
            ->assertJsonMissingPath('data.requires_2fa')
            ->assertJsonPath('data.user.id', (int) $user->id);
    }

    public function test_password_login_with_two_factor_returns_challenge_without_token(): void
    {
        $user = $this->createClient();
        $this->enableTwoFactor($user);

        $response = $this->postJson('/api/v2/client/login', [
            'account' => $user->email,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonPath('data.token', '')
            ->assertJsonPath('data.methods', ['totp', 'recovery']);

        $challenge = (string) $response->json('data.challenge_token');
        $this->assertNotSame('', $challenge);

        // 最关键的断言：挑战阶段一个 token 都不许签发
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        // 也不算「登录成功」，不改 last_login
        $this->assertNull($user->fresh()->last_login_at);
    }

    public function test_totp_code_completes_login_and_issues_token(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);

        $challenge = $this->requestChallenge($user);

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.user.id', (int) $user->id)
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');

        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_wrong_code_counts_failures_and_locks_after_five_attempts(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $valid = $this->totp->codeForTimestamp($secret, time());
        $wrong = $valid === '000000' ? '111111' : '000000';

        $challenge = $this->requestChallenge($user);

        for ($attempt = 1; $attempt <= UserTwoFactor::MAX_FAILED_ATTEMPTS; $attempt++) {
            RateLimiter::clear('client-2fa:127.0.0.1');

            $this->postJson('/api/v2/client/login/2fa', [
                'challenge_token' => $challenge,
                'code' => $wrong,
            ])
                ->assertStatus(422)
                ->assertJsonPath('code', 42200);
        }

        $record = UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->firstOrFail();
        $this->assertNotNull($record->locked_until, '连续失败 5 次必须写入锁定时间');
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());

        // 锁定期间即便验证码正确也不放行
        RateLimiter::clear('client-2fa:127.0.0.1');
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 42900);
    }

    public function test_recovery_code_is_single_use(): void
    {
        $user = $this->createClient();
        // enableTwoFactor 只返回 secret 字符串，拿恢复码列表要走完整 capture
        $fixture = $this->enableAndCapture($user);
        $recoveryCode = (string) $fixture['recovery_codes'][0];

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $this->requestChallenge($user),
            'recovery_code' => $recoveryCode,
        ])
            ->assertOk()
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');

        // 同一个恢复码再换一次 token 必须失败（used_at 已置位）
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $this->requestChallenge($user),
            'recovery_code' => $recoveryCode,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 未用过的另一个码仍然有效（说明只作废了被消费的那一条）
        RateLimiter::clear('client-2fa:127.0.0.1');
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $this->requestChallenge($user),
            'recovery_code' => strtolower((string) $fixture['recovery_codes'][1]),
        ])
            ->assertOk()
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');
    }

    public function test_challenge_cannot_be_replayed(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $challenge = $this->requestChallenge($user);

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])->assertOk();

        RateLimiter::clear('client-2fa:127.0.0.1');

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_expired_challenge_is_rejected(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $challenge = $this->requestChallenge($user);

        // 模拟 TTL 到期（redis_volatile 在测试里是 array store，直接清空等效于全部过期）
        Cache::store('redis_volatile')->flush();

        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_challenge_bound_to_user_agent(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);

        $challenge = $this->withHeaders(['User-Agent' => 'browser-a'])
            ->postJson('/api/v2/client/login', ['account' => $user->email, 'password' => self::PASSWORD])
            ->json('data.challenge_token');

        $this->withHeaders(['User-Agent' => 'browser-b'])
            ->postJson('/api/v2/client/login/2fa', [
                'challenge_token' => (string) $challenge,
                'code' => $this->totp->codeForTimestamp($secret, time()),
            ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_request_body_cannot_choose_the_identity(): void
    {
        $user = $this->createClient();
        $this->enableTwoFactor($user);
        $victim = $this->createClient();
        $victimSecret = $this->enableTwoFactor($victim);

        $challenge = $this->requestChallenge($user);

        // 请求体里塞别人的 user_id / account 必须被忽略：身份只从 challenge 解出
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($victimSecret, time()),
            'user_id' => (int) $victim->id,
            'user_type' => UserTwoFactor::TYPE_ADMIN,
            'account' => $victim->email,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $victim->id)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_code_login_is_also_challenged(): void
    {
        $user = $this->createClient();
        $this->enableTwoFactor($user);

        app(VerificationCodeService::class)->storeEmailCode('guest', (string) $user->email, '123456');

        $this->postJson('/api/v2/client/auth/login-by-code', [
            'account' => $user->email,
            'code' => '123456',
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonPath('data.token', '');

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_disable_requires_password_step_up_and_revokes_every_token(): void
    {
        $user = $this->createClient();
        $secret = $this->enableTwoFactor($user);
        $user->createToken('client-token');
        $user->createToken('another-device');

        Sanctum::actingAs($user);

        // 密码错：直接拒绝，且 2FA 仍然有效
        $this->postJson('/api/v2/client/auth/2fa/disable', [
            'password' => 'wrong-password',
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])->assertStatus(422);

        $this->assertTrue(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists()
        );

        // 只有密码、没有验证码：422（step-up 两个因素都要）
        $this->postJson('/api/v2/client/auth/2fa/disable', [
            'password' => self::PASSWORD,
        ])->assertStatus(422);

        $this->postJson('/api/v2/client/auth/2fa/disable', [
            'password' => self::PASSWORD,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists()
        );
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_setup_returns_secret_once_with_recovery_codes(): void
    {
        $user = $this->createClient();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v2/client/auth/2fa/setup')
            ->assertOk()
            ->assertJsonPath('data.recovery_codes', fn (mixed $codes): bool => is_array($codes) && count($codes) === 10);

        $payload = (array) $response->json('data');
        $this->assertArrayHasKey('secret', $payload);
        $this->assertStringContainsString('otpauth://totp/', (string) $payload['otpauth_uri']);
        $this->assertNotSame('', (string) $payload['setup_token']);

        // 库里的密钥必须是密文，且不等于明文
        $record = UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->firstOrFail();
        $this->assertNull($record->enabled_at, '未确认前不得标记为已启用');
        $this->assertNotSame($payload['secret'], (string) DB::table('user_two_factors')->where('id', $record->id)->value('secret_cipher'));

        // 状态接口只暴露 enabled / 剩余恢复码数，绝不回显密钥
        $this->getJson('/api/v2/client/auth/2fa/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.pending_setup', true)
            ->assertJsonPath('data.recovery_codes_remaining', 10)
            ->assertJsonMissingPath('data.secret');
    }

    private function createClient(): User
    {
        return User::query()->create([
            'email' => 'client-2fa-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => self::PASSWORD,
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Client 2FA',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ]);
    }

    /**
     * 走真实的服务层完成绑定（与前端扫描二维码 + 输码同一条路径）。
     *
     * @return string 明文 secret，用于在测试里算当前验证码
     */
    private function enableTwoFactor(User $user): string
    {
        return $this->enableAndCapture($user)['secret'];
    }

    /**
     * @return array{secret: string, recovery_codes: list<string>}
     */
    private function enableAndCapture(User $user): array
    {
        $service = app(TwoFactorService::class);

        $setup = $service->setup(
            UserTwoFactor::TYPE_CLIENT,
            (int) $user->id,
            (string) $user->email,
            'TuraIDC Test',
            '127.0.0.1',
        );

        $service->enable(
            UserTwoFactor::TYPE_CLIENT,
            (int) $user->id,
            $setup['setup_token'],
            $this->totp->codeForTimestamp($setup['secret'], time()),
            '127.0.0.1',
        );

        return [
            'secret' => $setup['secret'],
            'recovery_codes' => $setup['recovery_codes'],
        ];
    }

    private function requestChallenge(User $user): string
    {
        RateLimiter::clear('client-auth-login:127.0.0.1');

        return (string) $this->postJson('/api/v2/client/login', [
            'account' => $user->email,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');
    }
}
