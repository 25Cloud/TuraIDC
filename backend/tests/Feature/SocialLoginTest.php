<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Models\UserSocialBinding;
use App\Services\Auth\SocialLoginPluginResolver;
use App\Services\Auth\SocialLoginService;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 第三方登录（彩虹聚合登录）的账号安全边界。
 *
 * 这组用例锁的是「不能凭第三方身份越权登入别人账号」，不是协议细节。
 * 协议解析另有 RainbowClientTest。
 */
class SocialLoginTest extends TestCase
{
    /**
     * 与 RainbowClient::PROVIDER 等值。
     *
     * 不直接引用插件的类常量：插件类由插件机制在运行时加载，
     * PHPUnit 构建测试套件时那个类还没注册，会在类加载期炸掉整个测试文件。
     */
    private const PROVIDER = 'rainbow';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('user_social_bindings')) {
            $this->markTestSkipped('user_social_bindings 表不存在，请先 migrate');
        }

        // 插件命名空间不在 composer autoload 里，由插件机制在运行时装载。
        // 测试里必须显式加载，否则 RainbowClient 类不可解析。
        $this->loadRainbowPlugin();
    }

    /**
     * 本文件的用例共用真实测试库（基类刻意不用 RefreshDatabase），
     * 因此必须自己清掉本文件创建的绑定行，否则固定数据会跨用例/跨 run 泄漏。
     */
    protected function tearDown(): void
    {
        UserSocialBinding::query()->delete();
        Cache::flush();

        parent::tearDown();
    }

    private function loadRainbowPlugin(): void
    {
        $scanner = app(PluginScanner::class);

        if ($scanner->find(PluginDomain::SOCIAL, 'rainbow') === null) {
            $this->markTestSkipped('plugins/social/rainbow 目录缺失');
        }

        app(PluginFileLoader::class)->ensureLoaded(
            $scanner->requireManifest(PluginDomain::SOCIAL, 'rainbow')
        );
    }

    public function test_unbound_social_identity_cannot_log_into_existing_account(): void
    {
        $user = $this->createClientUser();

        // 关键负向用例：social_uid 与任何绑定都无关，绝不能返回该用户的会话。
        $service = app(SocialLoginService::class);
        $found = $service->findBoundUser(self::PROVIDER, 'qq', 'unbound-social-uid-'.bin2hex(random_bytes(4)));

        $this->assertNull($found, '未绑定的第三方身份不得命中任何账号');
        $this->assertNotNull($user->id);
    }

    public function test_find_bound_user_returns_owner_only(): void
    {
        $owner = $this->createClientUser();
        $other = $this->createClientUser();

        $socialUid = 'qq-uid-'.bin2hex(random_bytes(4));

        UserSocialBinding::query()->create([
            'user_id' => (int) $owner->id,
            'provider' => self::PROVIDER,
            'channel' => 'qq',
            'social_uid' => $socialUid,
        ]);

        $service = app(SocialLoginService::class);
        $found = $service->findBoundUser(self::PROVIDER, 'qq', $socialUid);

        $this->assertNotNull($found);
        $this->assertSame((int) $owner->id, (int) $found->id);
        $this->assertNotSame((int) $other->id, (int) $found->id);
    }

    public function test_binding_same_identity_to_second_account_is_rejected(): void
    {
        $first = $this->createClientUser();
        $second = $this->createClientUser();
        $socialUid = 'qq-uid-'.bin2hex(random_bytes(4));

        $service = app(SocialLoginService::class);
        $service->bind($first, self::PROVIDER, 'qq', ['social_uid' => $socialUid, 'nickname' => '甲']);

        $this->expectExceptionMessage('该第三方账号已绑定其他用户');
        $service->bind($second, self::PROVIDER, 'qq', ['social_uid' => $socialUid, 'nickname' => '乙']);
    }

    public function test_binding_second_identity_on_same_channel_is_rejected(): void
    {
        $user = $this->createClientUser();

        $service = app(SocialLoginService::class);
        $service->bind($user, self::PROVIDER, 'qq', ['social_uid' => 'uid-a-'.bin2hex(random_bytes(4)), 'nickname' => '甲']);

        $this->expectExceptionMessage('该渠道已绑定其他第三方账号');
        $service->bind($user, self::PROVIDER, 'qq', ['social_uid' => 'uid-b-'.bin2hex(random_bytes(4)), 'nickname' => '乙']);
    }

    public function test_rebinding_same_identity_refreshes_profile(): void
    {
        $user = $this->createClientUser();

        $service = app(SocialLoginService::class);
        $socialUid = 'uid-same-'.bin2hex(random_bytes(4));
        $first = $service->bind($user, self::PROVIDER, 'qq', ['social_uid' => $socialUid, 'nickname' => '旧昵称']);
        $second = $service->bind($user, self::PROVIDER, 'qq', ['social_uid' => $socialUid, 'nickname' => '新昵称']);

        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame('新昵称', (string) $second->nickname);
        $this->assertSame(1, UserSocialBinding::query()->where('user_id', (int) $user->id)->count());
    }

    public function test_unbind_is_refused_when_account_has_no_usable_password(): void
    {
        $user = $this->createClientUser();
        // 模拟旧站迁移账号：密码是 `###+MD5` 一类非 bcrypt/argon2 格式。
        // 必须绕过 Eloquent 写库——User 的 password 有 hashed cast，走 save() 会被重新哈希成合法 bcrypt，
        // 那样这条用例就失去意义了。
        DB::table('users')
            ->where('id', (int) $user->id)
            ->update(['password' => '###'.md5('legacy')]);
        $user->refresh();

        $this->assertStringStartsWith('###', (string) $user->getRawOriginal('password'));

        $service = app(SocialLoginService::class);
        $service->bind($user, self::PROVIDER, 'qq', ['social_uid' => 'uid-legacy-'.bin2hex(random_bytes(4)), 'nickname' => '旧站']);

        $this->expectExceptionMessage('请先设置登录密码');
        $service->unbind($user, self::PROVIDER, 'qq');
    }

    public function test_unbind_succeeds_with_password_set(): void
    {
        $user = $this->createClientUser();

        $service = app(SocialLoginService::class);
        $service->bind($user, self::PROVIDER, 'qq', ['social_uid' => 'uid-ok-'.bin2hex(random_bytes(4)), 'nickname' => '可解绑']);

        $service->unbind($user, self::PROVIDER, 'qq');

        $this->assertSame(0, UserSocialBinding::query()->where('user_id', (int) $user->id)->count());
    }

    public function test_state_is_single_use(): void
    {
        $service = app(SocialLoginService::class);
        $state = $service->issueState(self::PROVIDER, 'qq', ['intent' => 'login']);

        $context = $service->consumeState($state);
        $this->assertSame('qq', $context['channel']);
        $this->assertSame('login', $context['intent']);

        // 第二次消费必须失败：state 一次性，重放不允许通过。
        $this->expectExceptionMessage('校验已过期');
        $service->consumeState($state);
    }

    public function test_state_carries_bind_intent_and_user_id(): void
    {
        $service = app(SocialLoginService::class);
        $user = $this->createClientUser();

        $state = $service->issueState(self::PROVIDER, 'wx', ['intent' => 'bind', 'user_id' => (int) $user->id]);
        $context = $service->consumeState($state);

        $this->assertSame('bind', $context['intent']);
        $this->assertSame((int) $user->id, $context['user_id']);
    }

    public function test_providers_endpoint_returns_empty_when_plugin_disabled(): void
    {
        Cache::flush();

        $response = $this->getJson('/api/v2/client/auth/social/providers')->assertOk();

        // 未启用时整块不渲染，而不是抛错让前端显示坏按钮。
        $this->assertSame([], $response->json('data.providers'));
    }

    public function test_redirect_is_refused_when_credentials_missing(): void
    {
        Cache::flush();

        $this->postJson('/api/v2/client/auth/social/qq/redirect', [
            'redirect_uri' => 'https://example.com/client/login',
        ])->assertStatus(422);
    }

    public function test_callback_rejects_unknown_state(): void
    {
        Cache::flush();

        $this->postJson('/api/v2/client/auth/social/qq/callback', [
            'code' => 'fake-code',
            'state' => 'not-a-real-state',
        ])->assertStatus(422);
    }

    public function test_rainbow_client_rejects_empty_credentials_instead_of_degrading(): void
    {
        Cache::flush();

        $provider = app(SocialLoginPluginResolver::class)->resolve();

        // 密钥缺省即拒绝：appid/appkey 为空时发起授权必须抛业务异常，
        // 不能降级成「空密钥照常请求」。具体文案不钉死：
        // 未勾选渠道时先命中渠道校验、勾选了才命中凭据校验，两条路都是拒绝。
        $this->expectException(BusinessException::class);
        $provider->authorizeUrl('qq', 'https://example.com/login', 'state-x');
    }

    public function test_rainbow_client_only_exposes_known_channels(): void
    {
        $provider = app(SocialLoginPluginResolver::class)->resolve();

        $labels = $provider->channelLabels();
        $values = array_keys($labels);

        $this->assertContains('qq', $values);
        $this->assertContains('wx', $values);
        $this->assertContains('alipay', $values);
        $this->assertContains('github', $values);
        $this->assertCount(11, $values);

        // 未配置渠道时必须为空，避免前端渲染必然失败的按钮。
        $this->assertSame([], $provider->enabledChannels());
    }

    public function test_social_domain_is_registered_and_scanned(): void
    {
        $this->assertSame('social', PluginDomain::directoryName(PluginDomain::SOCIAL));
        $this->assertContains(PluginDomain::SOCIAL, PluginDomain::values());

        // 同一站点可启用多个渠道，social 不应被当成「单启用域」。
        $this->assertFalse(PluginDomain::requiresSingleEnabledPlugin(PluginDomain::SOCIAL));
    }

    private function createClientUser(): User
    {
        return User::query()->create([
            'email' => 'social-login-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => '社交登录用例',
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
}
