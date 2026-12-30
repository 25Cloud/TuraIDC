<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\ServiceConsoleSyncJob;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiException;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiMode;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudClientFactory;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudCredentials;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudCredentialsResolver;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\DcimsCloudClient;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\DcimsCloudOperations;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\LegacyCloudClient;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\MofangCloudAdapter;

/**
 * 魔方云通用控制能力：重装/救援/空闲预检/状态回显/监控/NAT 标记/删除确认。
 */
class MofangCloudControlExtensionsTest extends TestCase
{
    private const BASE = 'https://cloud.test';

    private const TOKEN = 'legacy-token-abc';

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadPluginLib();
        Cache::flush();
    }

    public function test_reinstall_and_other_writes_never_replay_after_401(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/login*' => Http::response('"new-token"'),
            self::BASE.'/v1/clouds/88/reinstall' => Http::response('', 401),
            self::BASE.'/v1/clouds/88/password' => Http::sequence()
                ->push('', 401)
                ->push(['status' => 'success'], 200),
        ]);

        try {
            (new LegacyCloudClient($this->credentials()))->requestWithStatus('PUT', '/clouds/88/reinstall', ['os' => '7']);
            $this->fail('重装鉴权失败必须抛错且不能重放');
        } catch (CloudApiException $exception) {
            $this->assertSame('重装请求鉴权失败，请先核对原实例', $exception->getMessage());
            $this->assertSame(401, $exception->httpCode());
            $this->assertTrue($exception->explicitRejection);
        }
        Http::assertSentCount(1);

        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        // 其他非只读请求的 401 同样不重放、不重新登录，避免未知写重复执行。
        try {
            (new LegacyCloudClient($this->credentials()))->requestWithStatus('PUT', '/clouds/88/password', ['password' => 'secret']);
            $this->fail('非只读请求鉴权失败必须抛错且不能重放');
        } catch (CloudApiException $exception) {
            $this->assertSame('写请求鉴权失败，请先核对实例状态', $exception->getMessage());
            $this->assertTrue($exception->explicitRejection);
        }
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/v1/clouds/88/password')));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/v1/login'));
    }

    #[DataProvider('nonReadOnlyRequests')]
    public function test_non_read_only_401_matrix_never_retries_or_relogins(string $method, string $path, array $payload, string $message): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake(function (Request $request): PromiseInterface {
            if (str_contains($request->url(), '/v1/login')) {
                return Http::response('"new-token"', 200);
            }

            return Http::response('', 401);
        });

        try {
            (new LegacyCloudClient($this->credentials()))->requestWithStatus($method, $path, $payload);
            $this->fail('非只读请求 401 不能重试');
        } catch (CloudApiException $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertSame(401, $exception->httpCode());
            $this->assertTrue($exception->explicitRejection);
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/v1/login'));
    }

    public static function nonReadOnlyRequests(): array
    {
        return [
            'password' => ['PUT', '/clouds/88/password', ['password' => 'fixture'], '写请求鉴权失败，请先核对实例状态'],
            'rescue enter' => ['POST', '/clouds/88/rescue', ['type' => 1, 'temp_pass' => 'fixture'], '写请求鉴权失败，请先核对实例状态'],
            'rescue exit' => ['DELETE', '/clouds/88/rescue', [], '写请求鉴权失败，请先核对实例状态'],
            'power on' => ['POST', '/clouds/88/on', [], '写请求鉴权失败，请先核对实例状态'],
            'power reboot' => ['POST', '/clouds/88/reboot', [], '写请求鉴权失败，请先核对实例状态'],
            'power hard reboot' => ['POST', '/clouds/88/hard_reboot', [], '写请求鉴权失败，请先核对实例状态'],
            'provision' => ['POST', '/clouds', ['os' => 7], '写请求鉴权失败，请先核对实例状态'],
            'terminate' => ['DELETE', '/clouds/88', [], '写请求鉴权失败，请先核对实例状态'],
            'reinstall' => ['PUT', '/clouds/88/reinstall', ['os' => '7'], '重装请求鉴权失败，请先核对原实例'],
        ];
    }

    #[DataProvider('readOnlyRequests')]
    public function test_only_read_only_get_reauthenticates_and_replays(string $path): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/login*' => Http::response('"new-token"', 200),
            self::BASE.'/v1'.$path.'*' => Http::sequence()
                ->push('', 401)
                ->push(['status' => 'on', 'id' => 88], 200),
        ]);

        $result = (new LegacyCloudClient($this->credentials()))->requestWithStatus('GET', $path);

        $this->assertSame(200, $result['http_status']);
        $this->assertCount(2, Http::recorded(fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), self::BASE.'/v1'.$path)));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v1/login'));
    }

    public static function readOnlyRequests(): array
    {
        return [
            'host status' => ['/clouds/88/status'],
            'host detail' => ['/clouds/88'],
        ];
    }

    public function test_empty_exit_rescue_delete_does_not_follow_redirects(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/clouds/88/rescue' => Http::response('', 307, ['Location' => 'https://redirect.example.test/next']),
            'redirect.example.test/*' => Http::response(['status' => 'success'], 200),
        ]);

        try {
            (new LegacyCloudClient($this->credentials()))->requestWithStatus('DELETE', '/clouds/88/rescue');
            $this->fail('307 空体不是有效受理回执');
        } catch (CloudApiException $exception) {
            $this->assertSame(307, $exception->httpCode());
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'redirect.example.test'));
    }

    #[DataProvider('writeRequestsForRedirect')]
    public function test_all_non_read_only_requests_ignore_redirects(string $method, string $path, array $payload): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1'.$path => Http::response('', 307, ['Location' => 'https://redirect.example.test/next']),
            'redirect.example.test/*' => Http::response(['status' => 'success'], 200),
        ]);

        try {
            (new LegacyCloudClient($this->credentials()))->requestWithStatus($method, $path, $payload);
            $this->fail('307 空体不是有效受理回执');
        } catch (CloudApiException $exception) {
            $this->assertSame(307, $exception->httpCode());
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'redirect.example.test'));
    }

    public static function writeRequestsForRedirect(): array
    {
        return [
            'power on' => ['POST', '/clouds/88/on', []],
            'power reboot' => ['POST', '/clouds/88/reboot', []],
            'password' => ['PUT', '/clouds/88/password', ['password' => 'fixture']],
            'rescue enter' => ['POST', '/clouds/88/rescue', ['type' => 1, 'temp_pass' => 'fixture']],
            'rescue exit' => ['DELETE', '/clouds/88/rescue', []],
            'provision' => ['POST', '/clouds', ['os' => 7]],
            'reinstall' => ['PUT', '/clouds/88/reinstall', ['os' => '7']],
        ];
    }

    public function test_control_receipt_context_logs_only_operation_metadata_and_clears_after_scope(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/clouds/88/rescue' => Http::response('', 202),
        ]);
        Log::spy();
        $operationId = str_repeat('a', 32);

        Context::scope(
            fn () => (new LegacyCloudClient($this->credentials()))->requestWithStatus('DELETE', '/clouds/88/rescue'),
            hidden: [LegacyCloudClient::CONTROL_RECEIPT_CONTEXT => $operationId],
        );

        Log::shouldHaveReceived('info')->with('魔方云旧主控控制请求回执', [
            'operation_id' => $operationId,
            'command' => 'rescue_exit',
            'method' => 'DELETE',
            'attempt' => 1,
            'phase' => 'command',
            'outcome' => 'empty_body',
            'http_status' => 202,
        ])->once();
        $this->assertNull(Context::getHidden(LegacyCloudClient::CONTROL_RECEIPT_CONTEXT));
    }

    public function test_rescue_temporary_password_and_exit_rescue_mask_password_and_keep_native_protocol(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        $password = 'Tmp9+Aa&Secret';
        Http::fake(function (Request $request) use ($password): PromiseInterface {
            if (str_contains($request->url(), '/v1/clouds/88/rescue')) {
                return $request->method() === 'POST'
                    ? Http::response(['status' => 'success', 'msg' => $password])
                    : Http::response(['status' => 'success']);
            }

            return Http::response(['error' => 'unexpected '.$request->url()]);
        });
        $supplier = $this->supplier();

        $entered = $this->adapter()->rescueWithTemporaryPassword($supplier, 88, 1, $password);
        $this->assertSame(200, $entered['status']);
        $this->assertSame('发起救援系统成功', $entered['msg']);
        $this->assertStringNotContainsString($password, json_encode($entered));

        $exited = $this->adapter()->exitRescue($supplier, 88, null);
        $this->assertSame(200, $exited['status']);
        $this->assertSame('退出救援系统发起成功', $exited['msg']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/clouds/88/rescue')
            && $request->body() === http_build_query(['type' => 1, 'temp_pass' => $password]));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/clouds/88/rescue')
            && $request->body() === '');
    }

    public function test_reinstall_with_port_uses_selected_image_and_preserves_data_disks(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/clouds/88/reinstall' => Http::response(['status' => 'success']),
        ]);

        $result = $this->adapter()->reinstallWithPort($this->supplier(), 88, '7', 2222);

        $this->assertSame(200, $result['status']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/v1/clouds/88/reinstall')
            && (string) $request['os'] === '7'
            && (int) $request['port'] === 2222
            && (string) $request['format_data_disk'] === '0');
    }

    public function test_console_reinstall_status_distinguishes_running_idle_and_unknown(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/clouds/88/status' => Http::sequence()
                ->push(['status' => 'success', 'data' => ['status' => 'task', 'task_name' => '重装系统']])
                ->push(['status' => 'success', 'data' => ['status' => 'task', 'task_name' => '重装系统']])
                ->push(['status' => 'on'])
                ->push(['status' => 'success', 'data' => []]),
        ]);
        $supplier = $this->supplier();

        $this->assertSame(
            ['scope' => 'reinstall_task', 'status' => 'running', 'des' => '重装系统中'],
            $this->adapter()->getModuleStatus($supplier, 88, 'reinstall')['data']
        );
        $this->assertSame('重装系统中', $this->adapter()->getModuleStatus($supplier, 88, 'host')['data']['des']);
        $this->assertSame('idle', $this->adapter()->getModuleStatus($supplier, 88, 'reinstall')['data']['status']);
        $this->assertSame('unknown', $this->adapter()->getModuleStatus($supplier, 88, 'reinstall')['data']['status']);
    }

    public function test_monitor_charts_have_the_platform_batch_shape_and_statistics_skip_bad_samples(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/clouds/88/flow_data*' => Http::response([
                'data' => [
                    ['time' => 1730000000, 'in' => 1.5, 'out' => 2.5],
                ],
            ]),
            self::BASE.'/v1/clouds/88' => Http::response(['id' => 88, 'node_id' => 7, 'kvmid' => 'kvm-88']),
            self::BASE.'/v1/statistics*' => Http::response([[1730000000, null, null], [1730000300, 0, 123]]),
        ]);
        $supplier = $this->supplier();

        $modules = $this->adapter()->getSupportedModules($supplier, 88);
        $this->assertSame('charts', $modules['data']['list'][0]['function']);
        $this->assertSame([['value' => 'flow', 'label' => '流量']], $modules['data']['list'][0]['select']);

        $charts = $this->adapter()->getMonitorCharts($supplier, 88, [
            'flow' => ['type' => 'flow', 'start' => 1730000000000, 'end' => 1730003600000],
        ]);
        $this->assertSame(200, $charts['flow']['status_code']);
        $flow = $charts['flow']['response'];
        $this->assertSame(200, $flow['status']);
        $this->assertSame('GB', $flow['data']['unit']);
        $this->assertSame([[['time' => 1730000000, 'value' => 1.5]], [['time' => 1730000000, 'value' => 2.5]]], $flow['data']['list']);

        $rows = $this->adapter()->getHostStatistics($supplier, 88, 'flow', 1730000000000, 1730003600000);
        $this->assertSame([['time' => 1730000300, 'value' => 0.0, 'value2' => 123.0]], $rows);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v1/statistics')
            && str_contains($request->url(), 'type=net_adapter')
            && str_contains($request->url(), 'st=1730000000000')
            && str_contains($request->url(), 'et=1730003600000'));
    }

    public function test_nat_rule_flags_honor_upstream_can_delete_and_is_default(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/clouds/88/nat_acl*' => Http::response([
                'status' => 'success',
                'nat_host_ip' => '203.0.113.10',
                'data' => [[
                    'id' => 3,
                    'name' => 'SSH',
                    'ext_port' => '2222',
                    'int_port' => '22',
                    'protocol' => 1,
                    'can_delete' => false,
                    'is_default' => 1,
                ]],
            ]),
        ]);

        $rules = $this->adapter()->getNatRules($this->supplier(), 88)['data']['list'];

        $this->assertFalse($rules[0]['can_delete']);
        $this->assertTrue($rules[0]['is_default']);
        $this->assertSame('203.0.113.10:2222', $rules[0]['external_address']);
    }

    public function test_supported_modules_expose_native_nat_only_for_legacy_api(): void
    {
        $legacy = $this->adapter('legacy')->getSupportedModules($this->supplier(), 88)['data']['list'];
        $this->assertSame(['charts', 'nat_acl'], array_column($legacy, 'function'));
        $nat = collect($legacy)->firstWhere('function', 'nat_acl');
        $this->assertSame([
            'type' => 'custom',
            'function' => 'nat_acl',
            'name' => 'NAT 转发',
            'select' => 'client_area',
        ], $nat);

        $dcims = $this->adapter('dcims')->getSupportedModules($this->supplier(), 88)['data']['list'];
        $this->assertSame(['charts'], array_column($dcims, 'function'));
        $this->assertStringNotContainsString('NatAcl', implode(',', array_column($dcims, 'function')));
        $this->assertStringNotContainsString('nat_acl', json_encode($dcims));
    }

    public function test_pending_job_normalizes_confirmed_provision_detail_envelopes_and_rejects_unconfirmed(): void
    {
        $job = new ServiceConsoleSyncJob(1, 1);
        $method = new \ReflectionMethod(ServiceConsoleSyncJob::class, 'normalizeConfirmedProvisionDetail');
        $method->setAccessible(true);
        $host = ['id' => 88, 'domainstatus' => 'on'];

        $this->assertSame($host, $method->invoke($job, ['status' => 200, 'msg' => 'ok', 'data' => ['host' => $host]], 88));
        $this->assertSame($host, $method->invoke($job, ['status' => 200, 'data' => $host], 88));
        $this->assertSame($host, $method->invoke($job, $host, 88));
        $this->assertSame([], $method->invoke($job, ['status' => 400, 'msg' => 'failed', 'data' => ['host' => $host]], 88));
        $this->assertSame([], $method->invoke($job, ['status' => 200, 'data' => ['host' => ['id' => 89, 'domainstatus' => 'on']]], 88));
        $this->assertSame([], $method->invoke($job, $host + ['error' => 'boom'], 88));
        $this->assertSame([], $method->invoke($job, ['status' => 200, 'data' => ['host' => $host, 'second_verify' => true]], 88));
        $this->assertSame([], $method->invoke($job, [], 88));
    }

    public function test_host_detail_marks_only_confirmed_missing_instance_as_deleted(): void
    {
        Cache::put($this->credentials()->tokenCacheKey(), self::TOKEN, 3600);
        Http::fake([
            self::BASE.'/v1/clouds/88' => Http::response(['error' => '云主机不存在'], 404),
        ]);

        $result = $this->adapter()->getHostDetail($this->supplier(), 88);

        $this->assertSame(200, $result['status']);
        $this->assertSame('deleted', $result['data']['host']['domainstatus']);
        $this->assertSame(88, $result['data']['host']['id']);
    }

    public function test_confirmed_provision_detail_and_idle_power_wait_for_matching_idle_host(): void
    {
        $base = self::BASE.'/api/v1/server/88';
        Http::fake([
            $base.'?*' => Http::sequence()
                ->push(['status' => 200, 'data' => ['status' => 3]])
                ->push(['status' => 200, 'data' => ['id' => 88, 'server_id' => 89, 'status' => 3]])
                ->whenEmpty(Http::response(['status' => 200, 'data' => ['server_id' => '88', 'status' => 3]])),
            $base.'/power_status*' => Http::response(['status' => 200, 'data' => ['power_status' => 'running']]),
            $base.'/tasks*' => Http::sequence()
                ->push(['status' => 200, 'data' => ['list' => 'unknown']])
                ->push(['status' => 200, 'data' => ['list' => [
                    ['task_type' => 'server_reinstall', 'status' => 'finish'],
                    ['task_type' => 'unknown', 'status' => 'exec'],
                ]]])
                ->push(['status' => 200, 'data' => ['list' => [
                    ['id' => 12, 'task_type' => 'hardware_info_collection', 'status' => 'finish'],
                    ['id' => 11, 'task_type' => 'server_reinstall', 'status' => 'failed'],
                    ['id' => 10, 'task_type' => 'server_reinstall', 'status' => 'finish'],
                ]]])
                ->push(['status' => 200, 'data' => ['list' => []]]),
        ]);
        $operations = new DcimsCloudOperations(new DcimsCloudClient(new CloudCredentials(
            supplierId: 1,
            baseUrl: self::BASE,
            account: 'appid',
            secret: 'secret',
            mode: CloudApiMode::Dcims,
        )));

        $this->assertSame([], $operations->confirmedProvisionDetail(88));
        $this->assertSame([], $operations->confirmedProvisionDetail(88));
        Http::assertSentCount(2);
        $this->assertNull($operations->idlePower(88));
        $this->assertSame([], $operations->confirmedProvisionDetail(88));
        $this->assertSame([], $operations->confirmedProvisionDetail(88));
        $this->assertSame('on', $operations->confirmedProvisionDetail(88)['domainstatus']);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    private function loadPluginLib(): void
    {
        $dir = dirname(__DIR__, 2).'/plugins/servers/mofang_cloud/lib';

        foreach ([
            'CloudApiMode.php',
            'CloudApiException.php',
            'CloudCredentials.php',
            'CloudApiClient.php',
            'CloudOperations.php',
            'LegacyCloudClient.php',
            'LegacyCloudOperations.php',
            'DcimsCloudClient.php',
            'DcimsCloudOperations.php',
            'CloudCredentialsResolver.php',
            'CloudClientFactory.php',
            'MofangCloudAdapter.php',
        ] as $file) {
            require_once $dir.'/'.$file;
        }
    }

    private function adapter(string $mode = 'legacy'): MofangCloudAdapter
    {
        $bindings = new class(self::BASE, $mode) extends PluginBindingResolver
        {
            public function __construct(private readonly string $baseUrl, private readonly string $mode) {}

            public function supplierBindingProjection(Supplier $supplier, bool $includeSecrets = false, ?string $providerKey = null): array
            {
                return [
                    'base_url' => $this->baseUrl,
                    'account_name' => 'u',
                    'api_key' => 'p',
                    'provider_config' => ['api_mode' => $this->mode],
                ];
            }
        };

        return new MofangCloudAdapter(new CloudClientFactory(new CloudCredentialsResolver($bindings)));
    }

    private function credentials(): CloudCredentials
    {
        return new CloudCredentials(
            supplierId: 1,
            baseUrl: self::BASE,
            account: 'u',
            secret: 'p',
            mode: CloudApiMode::Legacy,
        );
    }

    private function supplier(): Supplier
    {
        $supplier = new Supplier;
        $supplier->id = 1;

        return $supplier;
    }
}
