<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\System\OperationLogService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiMode;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudClientFactory;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudCredentials;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudCredentialsResolver;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\MofangCloudAdapter;

/**
 * ServicePowerService 救援入口接线：Mofang 自动生成/显式临时密码/退出与其它驱动兼容。
 */
class ServiceRescueWiringTest extends TestCase
{
    private const BASE = 'https://cloud.test';

    private const TOKEN = 'legacy-rescue-token';

    protected function setUp(): void
    {
        parent::setUp();
        app(PluginFileLoader::class)->ensureLoaded(
            app(PluginScanner::class)->requireManifest('upstream', 'mofang_cloud')
        );
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_mofang_auto_generated_rescue_returns_password_only_in_result_and_not_logs(): void
    {
        $this->seedToken();
        Http::fake([self::BASE.'/v1/clouds/88/rescue' => Http::response(['status' => 'success'])]);
        $logged = [];
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->once()->withArgs(function ($service, $action, $payload) use (&$logged): bool {
            $logged = $payload;

            return true;
        });
        $power = $this->makePower($this->mofangAdapter(), $logs);

        $result = $power->rescueForUser($this->user(), 88, ['system' => '1']);

        $password = $result['temporary_password'] ?? null;
        $this->assertIsString($password);
        $this->assertNotSame('', $password);
        $this->assertSame('救援模式指令已提交', $result['message']);
        $this->assertSame([], $result['second_verify']);
        $this->assertStringNotContainsString($password, json_encode($logged));
        $this->assertSame('救援模式指令已提交', $logged['message']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/clouds/88/rescue')
            && $request->body() === http_build_query(['type' => 1, 'temp_pass' => $password]));
    }

    public function test_mofang_explicit_temporary_password_never_echoes_or_logs_password(): void
    {
        $this->seedToken();
        $password = 'Explicit#Pass9';
        Http::fake([self::BASE.'/v1/clouds/88/rescue' => Http::response(['status' => 'success', 'msg' => $password])]);
        $logged = [];
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->once()->withArgs(function ($service, $action, $payload) use (&$logged): bool {
            $logged = $payload;

            return true;
        });
        $power = $this->makePower($this->mofangAdapter(), $logs);

        $result = $power->rescueForUser($this->user(), 88, ['system' => '2', 'temp_pass' => $password]);

        $this->assertSame('发起救援系统成功', $result['message']);
        $this->assertArrayNotHasKey('temporary_password', $result);
        $this->assertStringNotContainsString($password, json_encode($result));
        $this->assertStringNotContainsString($password, json_encode($logged));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/clouds/88/rescue')
            && $request->body() === http_build_query(['type' => 2, 'temp_pass' => $password]));
    }

    public function test_mofang_exit_rescue_uses_native_delete_through_service_power(): void
    {
        $this->seedToken();
        Http::fake([self::BASE.'/v1/clouds/88/rescue' => Http::response(['status' => 'success'])]);
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->once();
        $power = $this->makePower($this->mofangAdapter(), $logs);

        $result = $power->exitRescueForUser($this->user(), 88);

        $this->assertSame('退出救援系统发起成功', $result['message']);
        $this->assertSame([], $result['second_verify']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/clouds/88/rescue')
            && $request->body() === '');
    }

    public function test_other_drivers_keep_existing_rescue_contract(): void
    {
        $runtime = new class
        {
            public array $calls = [];

            public function rescue(Supplier $supplier, int $hostId, string $system = 'linux', ?string $jwt = null): array
            {
                $this->calls[] = [$hostId, $system, $jwt];

                return ['status' => 200, 'msg' => '其他驱动已提交'];
            }
        };
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->once();
        $power = $this->makePower($runtime, $logs, 'jwt-x');

        $result = $power->rescueForUser($this->user(), 88, ['system' => '1']);

        $this->assertSame('其他驱动已提交', $result['message']);
        $this->assertArrayNotHasKey('temporary_password', $result);
        $this->assertSame([[88, '1', 'jwt-x']], $runtime->calls);
    }

    public function test_explicit_password_is_rejected_for_driver_without_explicit_contract(): void
    {
        $service = $this->service();
        $runtime = new class
        {
            public function rescue(Supplier $supplier, int $hostId, string $system = 'linux', ?string $jwt = null): array
            {
                throw new \RuntimeException('不应调用');
            }
        };
        $detail = Mockery::mock(ServiceDetailService::class);
        $detail->shouldReceive('findUserService')->once()->andReturn($service);
        $detail->shouldReceive('resolveUpstreamContext')->once()->andReturn([$runtime, $this->supplier(), 88, 'jwt-x']);
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canExecuteConsoleActions')->once()->andReturnTrue();
        $power = new ServicePowerService(
            Mockery::mock(OperationLogService::class),
            $detail,
            $transform,
            Mockery::mock(PluginBindingResolver::class)
        );

        try {
            $power->rescueForUser($this->user(), 88, ['system' => '1', 'temp_pass' => 'Explicit#Pass9']);
            $this->fail('未声明显式临时密码协议的驱动必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('不支持使用临时密码进入救援', $exception->getMessage());
        }
    }

    public function test_rest_fallback_driver_still_uses_module_rescue_fallback(): void
    {
        $runtime = new class
        {
            public array $puts = [];

            public function put(Supplier $supplier, string $uri, array $payload = [], ?string $jwt = null): array
            {
                $this->puts[] = [$uri, $payload, $jwt];

                return ['status' => 200, 'msg' => 'REST 已提交'];
            }
        };
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->once();
        $power = $this->makePower($runtime, $logs, 'jwt-x');

        $result = $power->rescueForUser($this->user(), 88, ['system' => '2']);

        $this->assertSame('REST 已提交', $result['message']);
        $this->assertSame([['/v1/hosts/88/module/rescue', ['system' => '2'], 'jwt-x']], $runtime->puts);
    }

    private function makePower(object $runtime, OperationLogService $logs, string $jwt = 'mofang-cloud:legacy'): ServicePowerService
    {
        $service = $this->service();
        $detail = Mockery::mock(ServiceDetailService::class);
        $detail->shouldReceive('findUserService')->once()->andReturn($service);
        $detail->shouldReceive('resolveUpstreamContext')->once()->andReturn([$runtime, $this->supplier(), 88, $jwt]);
        $detail->shouldReceive('assertSuccess')->once();
        $detail->shouldReceive('extractPayload')->zeroOrMoreTimes()->andReturnUsing(
            fn (array $response): array => is_array($response['data'] ?? null) ? $response['data'] : $response
        );
        $detail->shouldReceive('extractSecondVerify')->andReturn([]);
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canExecuteConsoleActions')->once()->andReturnTrue();
        $transform->shouldReceive('transformDetail')->zeroOrMoreTimes()->andReturn([]);

        return new ServicePowerService($logs, $detail, $transform, Mockery::mock(PluginBindingResolver::class));
    }

    private function mofangAdapter(): MofangCloudAdapter
    {
        $bindings = new class(self::BASE) extends PluginBindingResolver
        {
            public function __construct(private readonly string $baseUrl) {}

            public function supplierBindingProjection(Supplier $supplier, bool $includeSecrets = false, ?string $providerKey = null): array
            {
                return [
                    'base_url' => $this->baseUrl,
                    'account_name' => 'u',
                    'api_key' => 'p',
                    'provider_config' => ['api_mode' => 'legacy'],
                ];
            }
        };

        return new MofangCloudAdapter(new CloudClientFactory(new CloudCredentialsResolver($bindings)));
    }

    private function seedToken(): void
    {
        $credentials = new CloudCredentials(
            supplierId: 1,
            baseUrl: self::BASE,
            account: 'u',
            secret: 'p',
            mode: CloudApiMode::Legacy,
        );
        Cache::put($credentials->tokenCacheKey(), self::TOKEN, 3600);
    }

    private function service(): Service
    {
        $service = new Service;
        $service->id = 88;
        $service->user_id = 1;

        return $service;
    }

    private function supplier(): Supplier
    {
        $supplier = new Supplier;
        $supplier->id = 1;

        return $supplier;
    }

    private function user(): User
    {
        $user = new User;
        $user->id = 1;

        return $user;
    }
}
