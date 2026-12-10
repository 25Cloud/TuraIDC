<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\Integrations\Social\SocialLoginProvider;
use App\Exceptions\BusinessException;
use App\Models\IntegrationPlugin;
use App\Models\IntegrationPluginConfig;
use App\Services\Auth\SocialLoginPluginResolver;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginScanner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 彩虹聚合登录的协议解析。
 *
 * 用 Http::fake 固定应答，重点覆盖三个容易写错的点：
 *  1. code 用字符串 "0" 或整数 0 都必须认；
 *  2. code=2 是「未完成登录」，不能当失败也不能当成功；
 *  3. state 要正确拼进 redirect_uri（地址已带 query 时用 & 而不是 ?）。
 */
class RainbowClientTest extends TestCase
{
    /**
     * 走的接口而不是插件类：插件命名空间不在 composer autoload 里，
     * 静态分析期不可见，写具体类会被判为 unloadable type。
     */
    private SocialLoginProvider $client;

    protected function setUp(): void
    {
        parent::setUp();

        $scanner = app(PluginScanner::class);

        if ($scanner->find(PluginDomain::SOCIAL, 'rainbow') === null) {
            $this->markTestSkipped('plugins/social/rainbow 目录缺失');
        }

        app(PluginFileLoader::class)->ensureLoaded(
            $scanner->requireManifest(PluginDomain::SOCIAL, 'rainbow')
        );

        $this->seedPluginConfig();

        $this->client = app(SocialLoginPluginResolver::class)->resolve();
    }

    protected function tearDown(): void
    {
        IntegrationPluginConfig::query()
            ->whereHas('plugin', fn ($q) => $q->where('slug', 'rainbow'))
            ->delete();
        IntegrationPlugin::query()->where('slug', 'rainbow')->delete();
        Cache::flush();

        parent::tearDown();
    }

    public function test_authorize_url_returns_upstream_url(): void
    {
        Http::fake([
            '*/connect.php*' => Http::response([
                'code' => 0,
                'msg' => 'succ',
                'type' => 'qq',
                'url' => 'https://graph.qq.com/oauth2.0/authorize?x=1',
            ]),
        ]);

        $url = $this->client->authorizeUrl('qq', 'https://example.com/client/login', 'state-abc');

        $this->assertSame('https://graph.qq.com/oauth2.0/authorize?x=1', $url);
    }

    public function test_authorize_url_merges_state_into_redirect_uri_with_existing_query(): void
    {
        Http::fake(['*/connect.php*' => Http::response(['code' => 0, 'url' => 'https://up.example.com/go'])]);

        $this->client->authorizeUrl('qq', 'https://example.com/login?from=console', 'state-xyz');

        Http::assertSent(function ($request): bool {
            $redirect = (string) ($request['redirect_uri'] ?? '');

            // 已有 query 时必须用 & 拼，不能出现两个 ?
            return str_contains($redirect, 'from=console&state=state-xyz')
                && ! str_contains($redirect, '?from=console?');
        });
    }

    public function test_fetch_user_accepts_zero_code(): void
    {
        Http::fake([
            '*/connect.php*' => Http::response([
                'code' => 0,
                'social_uid' => 'uid-1',
                'nickname' => '大白',
                'faceimg' => 'https://img.example.com/a.png',
                'gender' => '男',
                'location' => '某市',
                'ip' => '1.2.3.4',
            ]),
        ]);

        $profile = $this->client->fetchUser('qq', 'auth-code');

        $this->assertSame('uid-1', $profile['social_uid']);
        $this->assertSame('大白', $profile['nickname']);
        $this->assertStringStartsWith('https://img.example.com', $profile['avatar']);
    }

    public function test_fetch_user_accepts_string_zero_code(): void
    {
        Http::fake([
            '*/connect.php*' => Http::response(['code' => '0', 'social_uid' => 'uid-str-zero']),
        ]);

        $this->assertSame('uid-str-zero', $this->client->fetchUser('qq', 'c')['social_uid']);
    }

    public function test_incomplete_login_code_is_treated_as_retryable_not_failure(): void
    {
        Http::fake([
            '*/connect.php*' => Http::response(['code' => 2, 'msg' => '未完成登录']),
        ]);

        try {
            $this->client->fetchUser('qq', 'c');
            $this->fail('code=2 应当抛出「未完成授权」');
        } catch (BusinessException $exception) {
            // 文案要能引导重试，而不是把未完成授权说成配置错误或失败
            $this->assertStringContainsString('还没有完成第三方授权', $exception->getMessage());
        }
    }

    public function test_business_error_code_surfaces_upstream_message(): void
    {
        Http::fake([
            '*/connect.php*' => Http::response(['code' => 1, 'msg' => 'appid 不存在']),
        ]);

        $this->expectExceptionMessage('appid 不存在');
        $this->client->fetchUser('qq', 'c');
    }

    public function test_missing_social_uid_is_rejected(): void
    {
        Http::fake([
            '*/connect.php*' => Http::response(['code' => 0, 'nickname' => '无 uid']),
        ]);

        $this->expectExceptionMessage('未返回用户标识');
        $this->client->fetchUser('qq', 'c');
    }

    public function test_network_failure_is_reported_as_service_unavailable(): void
    {
        Http::fake([
            '*/connect.php*' => function (): void {
                throw new \RuntimeException('timeout');
            },
        ]);

        $this->expectExceptionMessage('暂时不可用');
        $this->client->fetchUser('qq', 'c');
    }

    public function test_unknown_channel_is_rejected(): void
    {
        $this->expectExceptionMessage('不支持的第三方登录方式');
        $this->client->fetchUser('not-a-channel', 'c');
    }

    public function test_channel_not_selected_in_config_is_rejected(): void
    {
        // 配置里只勾了 qq / wx，钉钉没勾
        $this->expectExceptionMessage('该第三方登录方式未启用');
        $this->client->fetchUser('dingtalk', 'c');
    }

    public function test_missing_upstream_url_in_response_is_rejected(): void
    {
        Http::fake(['*/connect.php*' => Http::response(['code' => 0])]);

        $this->expectExceptionMessage('未返回跳转地址');
        $this->client->authorizeUrl('qq', 'https://example.com/login', 's');
    }

    public function test_enabled_channels_intersects_config_with_known_channels(): void
    {
        // 配置里塞一个不存在的渠道，必须被过滤掉
        $this->updateConfig(['channels' => ['qq', 'wx', 'not-real']]);

        $channels = $this->client->enabledChannels();

        $this->assertSame(['qq', 'wx'], $channels);
    }

    public function test_is_enabled_requires_switch_and_channels(): void
    {
        $this->updateConfig(['enabled' => false, 'channels' => ['qq']]);
        $this->assertFalse($this->client->isEnabled());

        $this->updateConfig(['enabled' => true, 'channels' => []]);
        $this->assertFalse($this->client->isEnabled());

        $this->updateConfig(['enabled' => true, 'channels' => ['qq']]);
        $this->assertTrue($this->client->isEnabled());
    }

    /**
     * 造一行已启用的插件登记与配置。
     */
    private function seedPluginConfig(): void
    {
        IntegrationPluginConfig::query()
            ->whereHas('plugin', fn ($q) => $q->where('slug', 'rainbow'))
            ->delete();
        IntegrationPlugin::query()->where('slug', 'rainbow')->delete();

        $plugin = app(PluginInstaller::class)
            ->install(PluginDomain::SOCIAL, 'rainbow');

        // install() 默认是未启用，这里直接置为启用，省掉一次额外事务。
        $plugin->forceFill(['status' => IntegrationPlugin::STATUS_ENABLED])->save();

        IntegrationPluginConfig::query()->create([
            'plugin_id' => (int) $plugin->id,
            'config_json' => [
                'enabled' => true,
                'api_base' => 'https://ju.zixiyun.cn',
                'appid' => 'test-appid',
                'appkey' => 'test-appkey',
                'channels' => ['qq', 'wx'],
                'auto_register' => false,
            ],
            'secret_json' => '',
        ]);

        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function updateConfig(array $overrides): void
    {
        $config = IntegrationPluginConfig::query()
            ->whereHas('plugin', fn ($q) => $q->where('slug', 'rainbow'))
            ->first();

        $this->assertNotNull($config);

        $config->config_json = array_merge((array) $config->config_json, $overrides);
        $config->save();

        Cache::flush();
    }
}
