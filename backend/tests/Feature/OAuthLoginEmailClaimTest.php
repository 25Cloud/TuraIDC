<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OAuthProvider;
use App\Models\User;
use App\Models\UserSocialBinding;
use App\Services\Auth\AuthService;
use App\Services\Auth\OAuth\GenericOAuth2Driver;
use App\Services\Auth\OAuth\GithubDriver;
use App\Services\Auth\OAuth\OAuthDriverFactory;
use App\Services\Auth\OAuth\OAuthLoginService;
use App\Services\Auth\SocialLoginService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 第三方登录（OAuth / OIDC）：只有上游声明「邮箱已验证」才能按邮箱认领本地账号。
 *
 * 不验证的话，站长接了不强制验证邮箱的服务商时，攻击者在那边用受害者邮箱注册，
 * 回调里按邮箱就能直接绑定并登录受害者账号；开了 auto_register 还能抢注他人邮箱。
 *
 * 签发会话（AuthService::issueClientSession）换成 mock：它的登录通知、两步验证等副作用
 * 不是本文件的关注点，这里只断言「有没有为该用户签发会话」。
 *
 * 不使用 RefreshDatabase（测试直连测试库），tearDown 物理清理本文件创建的行。
 */
class OAuthLoginEmailClaimTest extends TestCase
{
    private const IDP = 'https://idp.example.test';

    private const CLIENT_IP = '203.0.113.9';

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<string> */
    private array $emails = [];

    /** @var list<string> */
    private array $providerCodes = [];

    protected function tearDown(): void
    {
        if ($this->providerCodes !== []) {
            DB::table('user_social_bindings')->whereIn('provider', $this->providerCodes)->delete();
            DB::table('oauth_providers')->whereIn('code', $this->providerCodes)->delete();
        }

        if ($this->userIds !== []) {
            DB::table('user_social_bindings')->whereIn('user_id', $this->userIds)->delete();
            DB::table('users')->whereIn('id', $this->userIds)->delete();
        }

        // 自动注册路径创建的用户事先不知道 ID，按邮箱清理
        if ($this->emails !== []) {
            DB::table('users')->whereIn('email', $this->emails)->delete();
        }

        parent::tearDown();
    }

    public function test_unverified_email_does_not_claim_existing_local_account(): void
    {
        $email = $this->uniqueEmail('victim');
        $victim = $this->makeUser($email);
        $provider = $this->makeProvider(false, emailClaim: true);
        // 上游没有 email_verified：攻击者在上游用受害者邮箱注册即可走到这里
        $this->fakeIdp(['sub' => 'attacker-uid', 'email' => $email, 'name' => 'Attacker']);

        $authService = $this->createMock(AuthService::class);
        $authService->expects($this->never())->method('issueClientSession');

        $service = $this->makeService($authService);
        $result = $this->runLogin($service, $provider);

        $this->assertSame('register', $result['action']);
        $this->assertSame($email, $result['profile']['email']);
        $this->assertFalse($result['profile']['email_verified']);
        $this->assertSame('register', $service->exchange($result['code'])['action']);

        $this->assertSame(0, UserSocialBinding::query()->where('provider', (string) $provider->code)->count());
        $this->assertSame(0, UserSocialBinding::query()->where('user_id', (int) $victim->id)->count());
        $this->assertSame(0, $victim->tokens()->count(), '不得为受害者账号签发任何 token');
        $this->assertSame(1, User::query()->where('email', $email)->count());
    }

    public function test_verified_email_claims_existing_local_account_and_logs_in(): void
    {
        $email = $this->uniqueEmail('owner');
        $owner = $this->makeUser($email);
        $provider = $this->makeProvider(false, emailClaim: true);
        $this->fakeIdp(['sub' => 'owner-uid', 'email' => $email, 'email_verified' => true, 'name' => 'Owner']);

        $authService = $this->createMock(AuthService::class);
        $authService->expects($this->once())
            ->method('issueClientSession')
            ->with(
                $this->callback(fn (User $user): bool => (int) $user->id === (int) $owner->id),
                self::CLIENT_IP,
                'phpunit'
            )
            ->willReturn(['token' => 'issued-token', 'user' => ['id' => (int) $owner->id]]);

        $result = $this->runLogin($this->makeService($authService), $provider);

        $this->assertContains($result['action'], ['login', 'requires_2fa']);

        $binding = UserSocialBinding::query()->where('provider', (string) $provider->code)->first();
        $this->assertInstanceOf(UserSocialBinding::class, $binding);
        $this->assertSame((int) $owner->id, (int) $binding->user_id);
        $this->assertSame('owner-uid', (string) $binding->social_uid);
    }

    public function test_unverified_email_never_auto_registers_even_when_auto_register_is_on(): void
    {
        $email = $this->uniqueEmail('squat');
        $this->emails[] = $email;
        $provider = $this->makeProvider(true, emailClaim: true);
        // 本地没有该邮箱的账号，且站长开了自动注册：未验证邮箱不能直接建号（会抢注他人邮箱）
        $this->fakeIdp(['sub' => 'squatter-uid', 'email' => $email, 'name' => 'Squatter']);

        $authService = $this->createMock(AuthService::class);
        $authService->expects($this->never())->method('issueClientSession');

        $result = $this->runLogin($this->makeService($authService), $provider);

        $this->assertSame('register', $result['action']);
        $this->assertSame(0, User::query()->where('email', $email)->count(), '未验证邮箱不得自动建号');
        $this->assertSame(0, UserSocialBinding::query()->where('provider', (string) $provider->code)->count());
    }

    /** 对照：邮箱已验证且本地没有该账号时，auto_register 的既有行为不变。 */
    public function test_verified_email_still_auto_registers_when_auto_register_is_on(): void
    {
        $email = $this->uniqueEmail('newbie');
        $this->emails[] = $email;
        $provider = $this->makeProvider(true, emailClaim: true);
        $this->fakeIdp(['sub' => 'newbie-uid', 'email' => $email, 'email_verified' => 'true', 'name' => 'Newbie']);

        $authService = $this->createMock(AuthService::class);
        $authService->expects($this->once())
            ->method('issueClientSession')
            ->willReturn(['token' => 'issued-token', 'user' => []]);

        $result = $this->runLogin($this->makeService($authService), $provider);

        $this->assertContains($result['action'], ['login', 'requires_2fa']);

        $created = User::query()->where('email', $email)->first();
        $this->assertInstanceOf(User::class, $created);
        $this->assertSame(1, UserSocialBinding::query()
            ->where('provider', (string) $provider->code)
            ->where('user_id', (int) $created->id)
            ->count());
    }

    /** 已绑定的第三方身份直接登录，不看 email_verified。 */
    public function test_already_bound_identity_logs_in_without_email_check(): void
    {
        $user = $this->makeUser($this->uniqueEmail('bound'));
        $provider = $this->makeProvider(false);
        UserSocialBinding::query()->create([
            'user_id' => (int) $user->id,
            'provider' => (string) $provider->code,
            'channel' => (string) $provider->code,
            'social_uid' => 'bound-uid',
        ]);
        // 上游现在返回的是别的邮箱且未验证：不影响已绑定身份登录
        $this->fakeIdp(['sub' => 'bound-uid', 'email' => $this->uniqueEmail('other'), 'name' => 'Bound']);

        $authService = $this->createMock(AuthService::class);
        $authService->expects($this->once())
            ->method('issueClientSession')
            ->with(
                $this->callback(fn (User $candidate): bool => (int) $candidate->id === (int) $user->id),
                self::CLIENT_IP,
                'phpunit'
            )
            ->willReturn(['token' => 'issued-token', 'user' => ['id' => (int) $user->id]]);

        $result = $this->runLogin($this->makeService($authService), $provider);

        $this->assertContains($result['action'], ['login', 'requires_2fa']);
    }

    public function test_generic_driver_only_trusts_explicit_email_verified_values(): void
    {
        $userinfo = [];
        Http::fake(function () use (&$userinfo) {
            return Http::response($userinfo);
        });

        $driver = new GenericOAuth2Driver;
        $provider = new OAuthProvider([
            'driver' => OAuthProvider::DRIVER_OAUTH2,
            'userinfo_url' => self::IDP.'/userinfo',
        ]);
        $token = ['access_token' => 'access-token-1', 'raw' => []];

        $cases = [
            [true, true],
            [1, true],
            ['1', true],
            ['true', true],
            ['TRUE', true],
            ['True', true],
            [false, false],
            [0, false],
            ['0', false],
            ['false', false],
            ['yes', false],
            ['', false],
            [2, false],
            [null, false],
            [[], false],
        ];

        foreach ($cases as [$value, $expected]) {
            $userinfo = ['id' => 'u1', 'email' => 'Mixed@Example.com', 'email_verified' => $value];

            $profile = $driver->fetchProfile($provider, $token);

            $this->assertSame($expected, $profile['email_verified'], 'email_verified='.var_export($value, true));
            $this->assertSame('mixed@example.com', $profile['email']);
        }

        // 字段缺失一律按未验证处理
        $userinfo = ['id' => 'u1', 'email' => 'mixed@example.com'];
        $this->assertFalse($driver->fetchProfile($provider, $token)['email_verified']);
    }

    /**
     * 「邮箱可信」开关默认关闭：即使上游明确声明 email_verified=true，
     * 也不得按邮箱认领本地账号或自动注册。站长没显式信任该服务商时，
     * 只能走注册表单，避免声明不可靠的服务商被用来接管同邮箱账号。
     */
    public function test_verified_email_does_not_claim_by_default_when_trust_switch_is_off(): void
    {
        $email = $this->uniqueEmail('untrusted');
        $victim = $this->makeUser($email);
        $provider = $this->makeProvider(false);
        $this->fakeIdp(['sub' => 'attacker-uid', 'email' => $email, 'email_verified' => true, 'name' => 'Attacker']);

        $authService = $this->createMock(AuthService::class);
        $authService->expects($this->never())->method('issueClientSession');

        $result = $this->runLogin($this->makeService($authService), $provider);

        $this->assertSame('register', $result['action']);
        $this->assertSame(0, UserSocialBinding::query()->where('user_id', (int) $victim->id)->count());
        $this->assertSame(0, $victim->tokens()->count());
    }

    /** 开关关闭且 auto_register 开着：已验证邮箱同样不得自动建号。 */
    public function test_verified_email_does_not_auto_register_when_trust_switch_is_off(): void
    {
        $email = $this->uniqueEmail('untrusted-new');
        $this->emails[] = $email;
        $provider = $this->makeProvider(true);
        $this->fakeIdp(['sub' => 'new-uid', 'email' => $email, 'email_verified' => true, 'name' => 'New']);

        $authService = $this->createMock(AuthService::class);
        $authService->expects($this->never())->method('issueClientSession');

        $result = $this->runLogin($this->makeService($authService), $provider);

        $this->assertSame('register', $result['action']);
        $this->assertSame(0, User::query()->where('email', $email)->count());
    }

    public function test_github_driver_marks_email_verified_only_when_an_email_is_available(): void
    {
        $user = [];
        $emails = [];
        Http::fake(function (Request $request) use (&$user, &$emails) {
            return str_ends_with($request->url(), '/user/emails')
                ? Http::response($emails)
                : Http::response($user);
        });

        $driver = new GithubDriver;
        $provider = new OAuthProvider(['driver' => OAuthProvider::DRIVER_GITHUB, 'userinfo_url' => '']);
        $token = ['access_token' => 'access-token-1', 'raw' => []];

        // 公开邮箱（GitHub 只允许把已验证邮箱设为公开）
        $user = ['id' => 7, 'login' => 'octo', 'email' => 'Public@Example.com'];
        $profile = $driver->fetchProfile($provider, $token);
        $this->assertSame('public@example.com', $profile['email']);
        $this->assertTrue($profile['email_verified']);

        // 未公开邮箱：只取 /user/emails 里 primary + verified 的那条
        $user = ['id' => 7, 'login' => 'octo', 'email' => null];
        $emails = [
            ['email' => 'secondary@example.com', 'primary' => false, 'verified' => true],
            ['email' => 'Primary@Example.com', 'primary' => true, 'verified' => true],
        ];
        $profile = $driver->fetchProfile($provider, $token);
        $this->assertSame('primary@example.com', $profile['email']);
        $this->assertTrue($profile['email_verified']);

        // 只有未验证的主邮箱：拿不到邮箱，自然也不是已验证
        $emails = [
            ['email' => 'unverified@example.com', 'primary' => true, 'verified' => false],
        ];
        $profile = $driver->fetchProfile($provider, $token);
        $this->assertSame('', $profile['email']);
        $this->assertFalse($profile['email_verified']);
    }

    // ── 构造辅助 ──

    private function uniqueEmail(string $prefix): string
    {
        return 'oauth-'.$prefix.'-'.bin2hex(random_bytes(4)).'@example.com';
    }

    private function makeUser(string $email): User
    {
        $user = User::query()->create([
            'email' => $email,
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'oauth-claim',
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
        $this->userIds[] = (int) $user->id;

        return $user;
    }

    /**
     * 启用且配齐的 OIDC 提供商：显式填 auth / token / userinfo 三个地址，避免触发 discovery。
     */
    private function makeProvider(bool $autoRegister, bool $emailClaim = false): OAuthProvider
    {
        $provider = OAuthProvider::query()->create([
            'code' => 'oidc-t-'.bin2hex(random_bytes(4)),
            'name' => 'Test IdP',
            'driver' => OAuthProvider::DRIVER_OIDC,
            'enabled' => true,
            'client_id' => 'client-id',
            'client_secret_cipher' => 'client-secret',
            'auth_url' => self::IDP.'/authorize',
            'token_url' => self::IDP.'/token',
            'userinfo_url' => self::IDP.'/userinfo',
            'scopes' => 'openid profile email',
            'issuer' => '',
            'auto_register' => $autoRegister,
            'email_claim_enabled' => $emailClaim,
            'sort_order' => 0,
            'icon' => '',
        ]);
        $this->providerCodes[] = (string) $provider->code;

        return $provider;
    }

    /**
     * @param  array<string, mixed>  $userinfo
     */
    private function fakeIdp(array $userinfo): void
    {
        Http::fake([
            self::IDP.'/token' => Http::response(['access_token' => 'access-token-1', 'token_type' => 'Bearer']),
            self::IDP.'/userinfo' => Http::response($userinfo),
        ]);
    }

    private function makeService(AuthService $authService): OAuthLoginService
    {
        return new OAuthLoginService(
            app(SocialLoginService::class),
            $authService,
            app(OAuthDriverFactory::class),
        );
    }

    /**
     * 完整走一遍 start → handleCallback（state 由 start 签发，回调一次性消费）。
     *
     * @return array<string, mixed>
     */
    private function runLogin(OAuthLoginService $service, OAuthProvider $provider): array
    {
        $started = $service->start((string) $provider->code, ['intent' => 'login'], 'https://api.example.test/callback');

        return $service->handleCallback('auth-code', $started['state'], self::CLIENT_IP, 'phpunit');
    }
}
