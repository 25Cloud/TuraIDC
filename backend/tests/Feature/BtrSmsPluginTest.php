<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\IntegrationPlugin;
use App\Services\Integrations\Plugins\Adapters\PluginSmsDriver;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Sms\Data\SmsMessageRequest;
use App\Services\Sms\SmsDriverManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use TuraIDC\Plugins\Sms\Btr\BtrPlugin;
use TuraIDC\Plugins\Sms\Btr\Lib\BtrSmsClient;

class BtrSmsPluginTest extends TestCase
{
    private const ENDPOINT = 'https://api.btr.cc/api/v1/sms/yx';

    private const API_KEY = 'btr-test-key-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePluginTables();
        $this->cleanPluginTables();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->cleanPluginTables();
        parent::tearDown();
    }

    public function test_manifest_registers_btr_sms_driver_without_endpoint_or_ssl_options(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->app->forgetInstance(SmsDriverManager::class);

        $driver = app(SmsDriverManager::class)->resolve('btr');
        $schema = collect(app(PluginScanner::class)->requireManifest('sms', 'btr')->configSchema)->keyBy('key');

        $this->assertSame(PluginSmsDriver::class, $driver::class);
        $this->assertTrue(class_exists(BtrPlugin::class));
        $this->assertTrue(class_exists(BtrSmsClient::class));
        $this->assertSame([['value' => 'btr', 'label' => 'BTR(云信)短信']], app(SmsDriverManager::class)->options());

        foreach (['api_key', 'verify_template_id', 'param_map', 'rate_limit_enabled', 'ip_minute_limit'] as $key) {
            $this->assertTrue($schema->has($key), "配置项 {$key} 缺失");
        }
        foreach (['api_endpoint', 'endpoint', 'ssl_verify', 'ca_bundle', 'timeout_seconds'] as $key) {
            $this->assertFalse($schema->has($key), "不应暴露配置项 {$key}");
        }
    }

    public function test_api_key_is_saved_in_encrypted_secret_storage_only(): void
    {
        $plugin = $this->activatePlugin($this->pluginConfig());
        $row = DB::table('integration_plugin_configs')->where('plugin_id', (int) $plugin->id)->first();

        $this->assertNotNull($row);
        $this->assertStringNotContainsString(self::API_KEY, (string) $row->config_json);
        $this->assertStringNotContainsString(self::API_KEY, (string) $row->secret_json);
        $this->assertNotSame('', (string) $row->secret_json);

        $hasSecret = json_decode((string) $row->has_secret_json, true);
        $this->assertIsArray($hasSecret);
        $this->assertTrue((bool) ($hasSecret['api_key'] ?? false));
    }

    public function test_send_message_posts_provider_template_id_and_variables(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 0, 'message' => 'ok'], 200));

        $result = $this->execute('sms.send_message', [
            'phone' => '13800138000',
            'template_code' => 'BTR-TPL-9',
            'content' => '您的账单即将到期',
            'options' => [
                'business_template_code' => '100004',
                'provider_template_id' => 'BTR-TPL-9',
                'template_params' => ['username' => '张三', 'invoice_no' => 'INV-1', 'site_name' => 'Tura'],
            ],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('success', $result['data']['status']);
        $this->assertSame('BTR-TPL-9', $result['data']['template_code']);
        $this->assertSame(['username' => '张三', 'invoice_no' => 'INV-1', 'site_name' => 'Tura'], $result['data']['template_params']);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === self::ENDPOINT
                && $request->hasHeader('x-api-key', self::API_KEY)
                && self::sent($request) === [
                    'mobile' => '13800138000',
                    'templateId' => 'BTR-TPL-9',
                    'paramMap' => ['username' => '张三', 'invoice_no' => 'INV-1', 'site_name' => 'Tura'],
                ];
        });
    }

    public function test_code_variable_is_also_sent_as_top_level_code(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 0], 200));

        $this->execute('sms.send_message', [
            'phone' => '13800138000',
            'template_code' => 'BTR-VERIFY',
            'content' => '验证码 654321',
            'options' => ['template_params' => ['code' => 654321, 'min' => '5']],
        ]);

        Http::assertSent(fn (Request $request): bool => (self::sent($request)['code'] ?? null) === '654321'
            && (self::sent($request)['paramMap']['code'] ?? null) === '654321');
    }

    public function test_empty_variables_are_sent_as_json_object_not_array(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 0], 200));

        $this->execute('sms.send_message', [
            'phone' => '13800138000',
            'template_code' => 'BTR-NO-VARS',
            'content' => '您的产品已开通',
            'options' => [],
        ]);

        Http::assertSent(fn (Request $request): bool => str_contains($request->body(), '"paramMap":{}')
            && ! array_key_exists('code', self::sent($request)));
    }

    public function test_param_map_renames_and_restricts_variables(): void
    {
        $this->activatePlugin($this->pluginConfig(['param_map' => ['code' => 'code', 'expire_minutes' => 'min']]));
        $this->fakeApi(Http::response(['code' => 0], 200));

        $result = $this->execute('sms.send_message', [
            'phone' => '13800138000',
            'template_code' => 'BTR-VERIFY',
            'content' => '验证码',
            'options' => ['template_params' => ['code' => '111222', 'min' => '5', 'expire_minutes' => '10', 'site_name' => 'Tura']],
        ]);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request): bool => self::sent($request)['paramMap'] === ['code' => '111222', 'min' => '10']);
    }

    public function test_param_map_accepts_json_string_from_config(): void
    {
        $this->activatePlugin($this->pluginConfig(['param_map' => '{"username":"name"}']));
        $this->fakeApi(Http::response(['code' => 0], 200));

        $this->execute('sms.send_message', [
            'phone' => '13800138000',
            'template_code' => 'BTR-X',
            'content' => 'x',
            'options' => ['template_params' => ['username' => '李四', 'other' => 'y']],
        ]);

        Http::assertSent(fn (Request $request): bool => self::sent($request)['paramMap'] === ['name' => '李四']);
    }

    public function test_phone_with_country_prefix_is_normalized(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 0], 200));

        foreach (['+8613800138000', '8613800138000', '138 0013 8000', '138-0013-8000'] as $phone) {
            $result = $this->execute('sms.send_message', [
                'phone' => $phone,
                'template_code' => 'BTR-X',
                'content' => 'x',
                'options' => [],
            ]);
            $this->assertTrue($result['success'], "手机号 {$phone} 应被接受");
        }

        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request): bool => self::sent($request)['mobile'] === '13800138000');
    }

    public function test_invalid_requests_never_reach_the_api(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 0], 200));

        $cases = [
            '缺少手机号' => ['phone' => '', 'template_code' => 'T', 'options' => []],
            '国际号码' => ['phone' => '+14155550123', 'template_code' => 'T', 'options' => []],
            '号码位数不对' => ['phone' => '1380013800', 'template_code' => 'T', 'options' => []],
            '缺少模板 ID' => ['phone' => '13800138000', 'template_code' => '', 'options' => []],
        ];

        foreach ($cases as $name => $payload) {
            $result = $this->execute('sms.send_message', $payload + ['content' => 'x']);
            $this->assertFalse($result['success'], $name);
            $this->assertNotSame('', (string) $result['message'], $name);
        }

        Http::assertNothingSent();
    }

    public function test_missing_api_key_is_rejected_by_config_and_by_client(): void
    {
        // 配置层：保存时 api_key 必填，缺失直接拒绝，不会落库
        try {
            $this->activatePlugin($this->pluginConfig(['api_key' => '']));
            $this->fail('缺少 api_key 的配置不应保存成功');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('api_key', $exception->getMessage());
        }

        // 客户端层：即便配置绕过校验，也不会向 BTR 发请求
        $this->fakeApi(Http::response(['code' => 0], 200));
        $result = (new BtrSmsClient(['api_key' => '']))->send('13800138000', 'BTR-X', []);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('API Key', $result['message']);
        Http::assertNothingSent();
    }

    public function test_api_error_is_reported_with_its_code(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 1003, 'message' => '模板未审核通过'], 200));

        $result = $this->execute('sms.send_message', $this->payload());

        $this->assertFalse($result['success']);
        $this->assertSame('模板未审核通过 [Code: 1003]', $result['message']);
    }

    public function test_api_error_message_never_leaks_the_api_key(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 401, 'message' => '无效的 key '.self::API_KEY], 200));

        $result = $this->execute('sms.send_message', $this->payload());

        $this->assertFalse($result['success']);
        $this->assertSame('未知发信错误 [Code: 401]', $result['message']);
        $this->assertStringNotContainsString(self::API_KEY, (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        // 原始响应仍要保留给后台排查，只是把其中出现的 API Key 替换掉
        $this->assertSame(401, $result['data']['raw']['code']);
        $this->assertStringContainsString('[API Key]', (string) $result['data']['raw']['message']);
    }

    public function test_success_response_raw_is_also_scrubbed_of_the_api_key(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 0, 'data' => ['echo' => 'k='.self::API_KEY, 'list' => [self::API_KEY]]], 200));

        $result = $this->execute('sms.send_message', $this->payload());

        $this->assertTrue($result['success']);
        $this->assertStringNotContainsString(self::API_KEY, (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('k=[API Key]', $result['data']['raw']['data']['echo']);
    }

    public function test_long_token_like_error_text_is_not_passed_through(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 500, 'message' => 'sk_live_'.str_repeat('a1B2', 10)], 200));

        $result = $this->execute('sms.send_message', $this->payload());

        $this->assertSame('未知发信错误 [Code: 500]', $result['message']);
    }

    public function test_http_error_status_is_a_failure_even_when_body_says_ok(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 0], 500));

        $result = $this->execute('sms.send_message', $this->payload());

        $this->assertFalse($result['success']);
    }

    public function test_non_json_response_is_a_failure(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response('<html>gateway</html>', 200));

        $result = $this->execute('sms.send_message', $this->payload());

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('无法识别', $result['message']);
    }

    public function test_connection_failure_is_reported_as_retryable_failure(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(static function (): never {
            throw new ConnectionException('timeout');
        });

        $result = $this->execute('sms.send_message', $this->payload());

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('请稍后重试', $result['message']);
    }

    public function test_fallback_system_template_code_is_called_out_in_the_error(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->fakeApi(Http::response(['code' => 1002, 'message' => '模板不存在'], 200));

        $result = $this->execute('sms.send_message', [
            'phone' => '13800138000',
            'template_code' => '100004',
            'content' => 'x',
            'options' => ['business_template_code' => '100004', 'provider_template_id' => '100004'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('尚未配置服务商模板 ID', $result['message']);
    }

    public function test_send_verify_code_uses_configured_verify_template(): void
    {
        $this->activatePlugin($this->pluginConfig(['verify_template_id' => 'BTR-VERIFY-1']));
        $this->fakeApi(Http::response(['code' => 0], 200));

        $result = $this->execute('sms.send_verify_code', [
            'phone' => '13800138000',
            'code' => '246810',
            'options' => ['template_code' => '100001'],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('BTR-VERIFY-1', $result['data']['template_code']);
        Http::assertSent(fn (Request $request): bool => self::sent($request)['templateId'] === 'BTR-VERIFY-1'
            && self::sent($request)['code'] === '246810'
            && self::sent($request)['paramMap']['code'] === '246810');
    }

    public function test_sms_test_generates_a_six_digit_code_and_requires_a_verify_template(): void
    {
        $this->activatePlugin($this->pluginConfig(['verify_template_id' => 'BTR-VERIFY-1']));
        $this->fakeApi(Http::response(['code' => 0], 200));

        $result = $this->execute('sms.test', ['phone' => '13800138000']);

        $this->assertTrue($result['success']);
        $this->assertSame('sms.test', $result['action']);
        Http::assertSent(fn (Request $request): bool => preg_match('/^\d{6}$/', (string) self::sent($request)['code']) === 1);

        $this->activatePlugin($this->pluginConfig(['verify_template_id' => '']));
        $this->fakeApi(Http::response(['code' => 0], 200));
        $missing = $this->execute('sms.test', ['phone' => '13800138000']);

        $this->assertFalse($missing['success']);
        $this->assertStringContainsString('验证码模板 ID', $missing['message']);
        Http::assertNothingSent();
    }

    public function test_unsupported_action_is_rejected(): void
    {
        $this->activatePlugin($this->pluginConfig());

        $result = $this->execute('sms.unknown', []);

        $this->assertFalse($result['success']);
        $this->assertSame('Unsupported plugin action', $result['message']);
    }

    public function test_driver_adapter_passes_template_params_through_to_the_plugin(): void
    {
        $this->activatePlugin($this->pluginConfig());
        $this->app->forgetInstance(SmsDriverManager::class);
        $this->fakeApi(Http::response(['code' => 0], 200));

        $driver = app(SmsDriverManager::class)->resolve('btr');
        $result = $driver->sendMessage(new SmsMessageRequest('13800138000', 'BTR-TPL-9', '正文', [
            'business_template_code' => '100004',
            'provider_template_id' => 'BTR-TPL-9',
            'template_params' => ['username' => '王五'],
        ]));

        $this->assertSame('success', $result->status);
        $this->assertSame('BTR-TPL-9', $result->templateCode);
        $this->assertSame(['username' => '王五'], $result->templateParams);
        Http::assertSent(fn (Request $request): bool => self::sent($request)['paramMap'] === ['username' => '王五']);
    }

    public function test_verify_code_default_rate_limit_allows_six_per_ip_and_blocks_seventh(): void
    {
        $this->activatePlugin($this->pluginConfig(['verify_template_id' => 'BTR-VERIFY-1']));
        $this->fakeApi(Http::response(['code' => 0], 200));

        for ($i = 0; $i < 6; $i++) {
            $result = $this->execute('sms.send_verify_code', [
                'phone' => '138001380'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'code' => '246810',
                'options' => [],
            ]);
            $this->assertTrue((bool) ($result['success'] ?? false), '默认配置第 '.($i + 1).' 条验证码应放行');
        }

        $blocked = $this->execute('sms.send_verify_code', [
            'phone' => '13800138006',
            'code' => '246810',
            'options' => [],
        ]);

        $this->assertFalse((bool) ($blocked['success'] ?? true));
        $this->assertSame('验证码发送过于频繁，请稍后再试', $blocked['message']);
        $this->assertFalse((bool) ($blocked['data']['success'] ?? true));
        Http::assertSentCount(6);
    }

    public function test_verify_code_rate_limit_counts_same_phone_across_rotating_ips(): void
    {
        $this->activatePlugin($this->pluginConfig([
            'verify_template_id' => 'BTR-VERIFY-1',
            'ip_minute_limit' => 2,
        ]));
        $this->fakeApi(Http::response(['code' => 0], 200));
        $payload = ['phone' => '13800138000', 'code' => '246810', 'options' => []];

        foreach (['203.0.113.10', '203.0.113.11'] as $ip) {
            $result = $this->withClientIp($ip, fn (): array => $this->execute('sms.send_verify_code', $payload));
            $this->assertTrue((bool) ($result['success'] ?? false), '轮换 IP 的第 '.$ip.' 次发送应放行');
        }

        $blocked = $this->withClientIp('203.0.113.12', fn (): array => $this->execute('sms.send_verify_code', $payload));
        $this->assertFalse((bool) ($blocked['success'] ?? true));
        $this->assertSame('验证码发送过于频繁，请稍后再试', $blocked['message']);

        // 手机号桶拦截时不消耗新 IP 的桶额度，同 IP 换手机号仍可发送。
        $other = $this->withClientIp('203.0.113.12', fn (): array => $this->execute('sms.send_verify_code', [
            'phone' => '13800138001',
            'code' => '246810',
            'options' => [],
        ]));
        $this->assertTrue((bool) ($other['success'] ?? false));
        Http::assertSentCount(3);
    }

    public function test_verify_code_rate_limit_can_be_disabled(): void
    {
        $this->activatePlugin($this->pluginConfig([
            'verify_template_id' => 'BTR-VERIFY-1',
            'rate_limit_enabled' => false,
            'ip_minute_limit' => 1,
        ]));
        $this->fakeApi(Http::response(['code' => 0], 200));

        for ($i = 0; $i < 3; $i++) {
            $result = $this->execute('sms.send_verify_code', [
                'phone' => '13800138000',
                'code' => '246810',
                'options' => [],
            ]);
            $this->assertTrue((bool) ($result['success'] ?? false), '关闭限流后第 '.($i + 1).' 次也应放行');
        }

        Http::assertSentCount(3);
    }

    public function test_verify_code_rate_limit_with_zero_minute_limit_does_not_limit(): void
    {
        $this->activatePlugin($this->pluginConfig([
            'verify_template_id' => 'BTR-VERIFY-1',
            'rate_limit_enabled' => true,
            'ip_minute_limit' => 0,
        ]));
        $this->fakeApi(Http::response(['code' => 0], 200));

        for ($i = 0; $i < 3; $i++) {
            $result = $this->execute('sms.send_verify_code', [
                'phone' => '13800138000',
                'code' => '246810',
                'options' => [],
            ]);
            $this->assertTrue((bool) ($result['success'] ?? false), '上限设为 0 时第 '.($i + 1).' 次也应放行');
        }

        Http::assertSentCount(3);
    }

    public function test_management_test_and_business_message_are_not_limited_by_verify_bucket(): void
    {
        $this->activatePlugin($this->pluginConfig([
            'verify_template_id' => 'BTR-VERIFY-1',
            'ip_minute_limit' => 1,
        ]));
        $this->fakeApi(Http::response(['code' => 0], 200));
        $verify = ['phone' => '13800138000', 'code' => '246810', 'options' => []];

        $this->assertTrue((bool) ($this->execute('sms.send_verify_code', $verify)['success'] ?? false));
        $this->assertFalse((bool) ($this->execute('sms.send_verify_code', $verify)['success'] ?? true));
        Http::assertSentCount(1);

        // 管理端测试短信走 sms.test，不被验证码桶误限。
        $test = $this->execute('sms.test', ['phone' => '13800138000']);
        $this->assertTrue((bool) ($test['success'] ?? false));
        $this->assertSame('sms.test', $test['action']);
        Http::assertSentCount(2);

        // 业务通知短信走 sms.send_message，不受验证码限流影响。
        $message = $this->execute('sms.send_message', [
            'phone' => '13800138000',
            'template_code' => 'BTR-X',
            'content' => 'x',
            'options' => [],
        ]);
        $this->assertTrue((bool) ($message['success'] ?? false));
        Http::assertSentCount(3);
    }

    /**
     * 每次换一个全新的 HTTP 工厂再模拟响应：Laravel 对同一 URL 重复 fake 时先注册的优先，
     * 同一用例里连续 fake 不同响应会互相覆盖，后面的场景实际没被测到。
     */
    private function fakeApi(mixed $response): void
    {
        Http::swap(new HttpFactory);
        Http::fake(is_callable($response) ? $response : [self::ENDPOINT => $response]);
    }

    /**
     * 解析实际发给 BTR 的 JSON 请求体（不用 Request::data()：它会原样返回我们传入的 stdClass）。
     *
     * @return array<string, mixed>
     */
    private static function sent(Request $request): array
    {
        $decoded = json_decode($request->body(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'phone' => '13800138000',
            'template_code' => 'BTR-X',
            'content' => 'x',
            'options' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function execute(string $action, array $payload): array
    {
        return app(PluginRuntimeRegistry::class)->execute(domain: 'sms', slugOrKey: 'btr', action: $action, payload: $payload);
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    private function withClientIp(string $ip, callable $callback): array
    {
        $original = app('request');
        $this->app->instance('request', HttpRequest::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]));

        try {
            return $callback();
        } finally {
            $this->app->instance('request', $original);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function pluginConfig(array $overrides = []): array
    {
        return array_replace([
            'api_key' => self::API_KEY,
            'verify_template_id' => '',
            'param_map' => [],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function activatePlugin(array $config): IntegrationPlugin
    {
        $this->ensurePluginTables();

        $manifest = app(PluginScanner::class)->requireManifest('sms', 'btr');
        $installer = app(PluginInstaller::class);
        $plugin = $installer->install('sms', 'btr');
        app(PluginConfigRepository::class)->save($plugin, $manifest, $config);

        return $installer->enable($plugin);
    }

    private function ensurePluginTables(): void
    {
        if (! Schema::hasTable('integration_plugins')) {
            Schema::create('integration_plugins', function (Blueprint $table): void {
                $table->id();
                $table->string('domain', 32);
                $table->string('slug', 120);
                $table->string('plugin_key', 120);
                $table->string('name', 120);
                $table->string('version', 32)->default('1.0.0');
                $table->string('manifest_hash', 64)->nullable();
                $table->string('provider_class', 255)->nullable();
                $table->string('entry_class', 255);
                $table->json('capabilities_json')->nullable();
                $table->json('config_schema_json')->nullable();
                $table->unsignedTinyInteger('status')->default(0);
                $table->timestamp('installed_at')->nullable();
                $table->timestamp('enabled_at')->nullable();
                $table->timestamp('disabled_at')->nullable();
                $table->unsignedBigInteger('installed_by')->nullable();
                $table->unsignedBigInteger('enabled_by')->nullable();
                $table->string('source_hash', 128)->nullable();
                $table->timestamps();
                $table->unique(['domain', 'slug']);
                $table->unique(['domain', 'plugin_key']);
            });
        }

        if (! Schema::hasTable('integration_plugin_configs')) {
            Schema::create('integration_plugin_configs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('plugin_id');
                $table->json('config_json')->nullable();
                $table->longText('secret_json')->nullable();
                $table->json('has_secret_json')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique('plugin_id');
            });
        }

        if (! Schema::hasTable('integration_plugin_bindings')) {
            Schema::create('integration_plugin_bindings', function (Blueprint $table): void {
                $table->id();
                $table->string('domain', 32);
                $table->unsignedBigInteger('plugin_id');
                $table->string('binding_type', 50);
                $table->string('bindable_type', 120)->default('global');
                $table->unsignedBigInteger('bindable_id')->default(0);
                $table->string('binding_key', 120);
                $table->string('provider_key', 120)->nullable();
                $table->integer('priority')->default(0);
                $table->unsignedTinyInteger('status')->default(1);
                $table->json('config_json')->nullable();
                $table->longText('secret_json')->nullable();
                $table->json('has_secret_json')->nullable();
                $table->json('runtime_policy_json')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->string('backfill_batch_id', 64)->nullable();
                $table->timestamps();
                $table->unique(['domain', 'binding_type', 'bindable_type', 'bindable_id', 'binding_key'], 'plugin_bindings_unique');
            });
        }
    }

    /**
     * 只清理本插件自己的登记、配置与绑定，不动共享测试库里的其它插件数据。
     */
    private function cleanPluginTables(): void
    {
        $pluginIds = DB::table('integration_plugins')
            ->where('domain', 'sms')
            ->where('slug', 'btr')
            ->pluck('id')
            ->all();

        if ($pluginIds !== []) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            try {
                DB::table('integration_plugin_bindings')->whereIn('plugin_id', $pluginIds)->delete();
                DB::table('integration_plugin_configs')->whereIn('plugin_id', $pluginIds)->delete();
                DB::table('integration_plugins')->whereIn('id', $pluginIds)->delete();
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }
    }
}
