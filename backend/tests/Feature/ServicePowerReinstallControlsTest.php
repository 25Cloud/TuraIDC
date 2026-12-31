<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\ServiceConsoleSyncJob;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\ClientServiceConsole\ServiceResolverService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 重装控制通用修复：可选端口、空闲预检、回执凭据回写与审计边界。
 */
class ServicePowerReinstallControlsTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_reinstall_with_port_prechecks_idle_and_caches_receipt_credentials(): void
    {
        Queue::fake();
        $service = $this->makeService();
        $supplier = new Supplier;
        $supplier->id = 1;
        $runtime = $this->makeRuntime();
        $detail = $this->makeDetail($service, $supplier, $runtime, [
            'password' => 'NewPass#123',
            'username' => 'newroot',
        ]);
        $detail->shouldReceive('extractSecondVerify')->once()->andReturn([]);
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canExecuteConsoleActions')->once()->with($service)->andReturnTrue();
        $transform->shouldReceive('supportsConsoleAction')->once()->andReturnTrue();
        $transform->shouldReceive('transformDetail')->once()->with($service)->andReturn([]);
        $transform->shouldReceive('cacheSubmittedPasswordForService')
            ->once()
            ->with(Mockery::on(fn ($current): bool => $current instanceof Service && (int) $current->id === (int) $service->id), 'NewPass#123', 'newroot', 2222);
        $bindings = Mockery::mock(PluginBindingResolver::class);
        $bindings->shouldReceive('forgetService')->once()->with((int) $service->id);
        $bindings->shouldReceive('supplierIdForService')->once()
            ->with(Mockery::on(fn ($current): bool => $current instanceof Service && (int) $current->id === (int) $service->id))
            ->andReturn(1);
        $bindings->shouldReceive('upstreamServiceIdForService')->once()->andReturn('55');
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->once()
            ->with($service, 'service.console.reinstall.submit', Mockery::on(fn (array $payload): bool => ! str_contains(json_encode($payload), 'NewPass#123')), Mockery::any());

        $power = new ServicePowerService($logs, $detail, $transform, $bindings);

        $result = $power->reinstallForUser($service->user, (int) $service->id, ['os_id' => '7', 'port' => 2222]);

        $this->assertSame('重装任务已提交', $result['message']);
        $this->assertSame('on', $runtime->idleCalls[0] ?? null);
        $this->assertSame([['os' => '7', 'port' => 2222]], $runtime->reinstallCalls);
        Queue::assertPushed(ServiceConsoleSyncJob::class, fn (ServiceConsoleSyncJob $job): bool => $job->serviceId === (int) $service->id && $job->userId === (int) $service->user_id);
    }

    public function test_second_verify_or_placeholder_password_never_writes_connection_or_queues_sync(): void
    {
        Queue::fake();
        foreach ([
            ['second_verify' => ['required' => true], 'receipt' => ['password' => 'NewPass#123', 'username' => 'newroot']],
            ['second_verify' => [], 'receipt' => ['password' => '********', 'username' => '']],
            ['second_verify' => [], 'receipt' => ['password' => 'hidden', 'username' => '']],
        ] as $case) {
            $service = $this->makeService();
            $supplier = new Supplier;
            $supplier->id = 1;
            $runtime = $this->makeRuntime();
            $detail = $this->makeDetail($service, $supplier, $runtime, $case['receipt']);
            $detail->shouldReceive('extractSecondVerify')->once()->andReturn($case['second_verify']);
            $transform = Mockery::mock(ServiceTransformService::class);
            $transform->shouldReceive('canExecuteConsoleActions')->once()->andReturnTrue();
            $transform->shouldReceive('supportsConsoleAction')->once()->andReturnTrue();
            $transform->shouldReceive('transformDetail')->once()->andReturn([]);
            $transform->shouldNotReceive('cacheSubmittedPasswordForService');
            $bindings = Mockery::mock(PluginBindingResolver::class);
            $bindings->shouldNotReceive('forgetService');
            $logs = Mockery::mock(OperationLogService::class);
            $logs->shouldReceive('writeServiceConsoleLog')->once();

            $result = (new ServicePowerService($logs, $detail, $transform, $bindings))
                ->reinstallForUser($service->user, (int) $service->id, ['os_id' => '7']);

            $this->assertArrayNotHasKey('password', $result);
            Queue::assertNotPushed(ServiceConsoleSyncJob::class);
        }
    }

    public function test_binding_change_during_reinstall_skips_credential_write(): void
    {
        Queue::fake();
        $service = $this->makeService();
        $supplier = new Supplier;
        $supplier->id = 1;
        $runtime = $this->makeRuntime();
        $detail = $this->makeDetail($service, $supplier, $runtime, ['password' => 'NewPass#123', 'username' => 'newroot']);
        $detail->shouldReceive('extractSecondVerify')->once()->andReturn([]);
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canExecuteConsoleActions')->once()->andReturnTrue();
        $transform->shouldReceive('supportsConsoleAction')->once()->andReturnTrue();
        $transform->shouldReceive('transformDetail')->once()->andReturn([]);
        $transform->shouldNotReceive('cacheSubmittedPasswordForService');
        $bindings = Mockery::mock(PluginBindingResolver::class);
        $bindings->shouldReceive('forgetService')->once()->with((int) $service->id);
        $bindings->shouldReceive('supplierIdForService')->once()->andReturn(1);
        $bindings->shouldReceive('upstreamServiceIdForService')->once()->andReturn('66');
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->once();

        $result = (new ServicePowerService($logs, $detail, $transform, $bindings))
            ->reinstallForUser($service->user, (int) $service->id, ['os_id' => '7', 'port' => 2222]);

        $this->assertSame('重装任务已提交', $result['message']);
        Queue::assertPushed(ServiceConsoleSyncJob::class);
    }

    #[DataProvider('invalidPorts')]
    public function test_invalid_port_is_rejected_before_any_upstream_call(mixed $port): void
    {
        $service = $this->makeService();
        $detail = Mockery::mock(ServiceDetailService::class);
        $detail->shouldReceive('findUserService')->once()->andReturn($service);
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canExecuteConsoleActions')->once()->andReturnTrue();
        $transform->shouldReceive('supportsConsoleAction')->once()->andReturnTrue();

        try {
            (new ServicePowerService(Mockery::mock(OperationLogService::class), $detail, $transform, Mockery::mock(PluginBindingResolver::class)))
                ->reinstallForUser($service->user, (int) $service->id, ['os_id' => '7', 'port' => $port]);
            $this->fail('非法端口必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('远程端口不合法', $exception->getMessage());
        }
    }

    public static function invalidPorts(): array
    {
        return [
            'zero' => [0], 'too large' => [65536], 'fraction' => ['22.1'], 'boolean' => [true], 'negative' => [-1], 'leading zero' => ['022'],
        ];
    }

    public function test_unconfirmed_idle_power_blocks_reinstall_without_sending_command(): void
    {
        $service = $this->makeService();
        $supplier = new Supplier;
        $supplier->id = 1;
        $runtime = $this->makeRuntime();
        $runtime->idle = null;
        $detail = Mockery::mock(ServiceDetailService::class);
        $detail->shouldReceive('findUserService')->once()->andReturn($service);
        $detail->shouldReceive('resolveUpstreamContext')->once()->andReturn([$runtime, $supplier, 55, '']);
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canExecuteConsoleActions')->once()->andReturnTrue();
        $transform->shouldReceive('supportsConsoleAction')->once()->andReturnTrue();

        try {
            (new ServicePowerService(Mockery::mock(OperationLogService::class), $detail, $transform, Mockery::mock(PluginBindingResolver::class)))
                ->reinstallForUser($service->user, (int) $service->id, ['os_id' => '7']);
            $this->fail('主控空闲状态未确认时不能重装');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('未提交重装', $exception->getMessage());
        }
        $this->assertSame([], $runtime->reinstallCalls);
    }

    public function test_cache_submitted_password_updates_username_and_port_without_plaintext(): void
    {
        $service = $this->makeService([
            'connection_secret' => Crypt::encryptString((string) json_encode([
                'hostname' => '203.0.113.9',
                'username' => 'root',
                'password' => 'OldPass#1',
                'port' => 22,
                'internal_ip' => '10.0.0.2',
            ])),
            'nat_remote_port' => 40000,
        ]);
        $transform = new ServiceTransformService(new ServiceResolverService, new SettingService);

        $transform->cacheSubmittedPasswordForService($service, 'NewPass#2', 'newroot', 2222);
        $service->refresh();
        $decoded = json_decode((string) Crypt::decryptString((string) $service->provision_data['connection_secret']), true);

        $this->assertSame('newroot', $decoded['username']);
        $this->assertSame('NewPass#2', $decoded['password']);
        $this->assertSame(2222, $decoded['port']);
        $this->assertSame('203.0.113.9', $decoded['hostname']);
        $this->assertSame(40000, $service->provision_data['nat_remote_port']);
        $this->assertArrayNotHasKey('password', $service->provision_data);
        $this->assertSame('newroot', $service->provision_data['username']);
        $this->assertSame(2222, $service->provision_data['port']);
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    private function makeDetail(Service $service, Supplier $supplier, object $runtime, array $receipt): MockInterface
    {
        $detail = Mockery::mock(ServiceDetailService::class);
        $detail->shouldReceive('findUserService')->once()->andReturn($service);
        $detail->shouldReceive('resolveUpstreamContext')->once()->andReturn([$runtime, $supplier, 55, '']);
        $detail->shouldReceive('assertSuccess')->once();
        $detail->shouldReceive('extractPayload')->zeroOrMoreTimes()->andReturn($receipt);
        $detail->shouldReceive('normalizeModuleStatus')->zeroOrMoreTimes()->andReturn([]);
        $detail->shouldReceive('fetchModuleStatusPayload')->once()->andThrow(new \RuntimeException('状态暂不可用'));
        $detail->shouldReceive('forgetDetailCaches')->zeroOrMoreTimes();

        return $detail;
    }

    private function makeRuntime(): object
    {
        return new class
        {
            public array $reinstallCalls = [];

            public array $idleCalls = [];

            public ?string $idle = 'on';

            public function idlePower(Supplier $supplier, int $hostId): ?string
            {
                $this->idleCalls[] = $this->idle;

                return $this->idle;
            }

            public function reinstallWithPort(Supplier $supplier, int $hostId, string $osId, int $port, ?string $jwt = null): array
            {
                $this->reinstallCalls[] = ['os' => $osId, 'port' => $port];

                return ['status' => 200, 'msg' => '重装任务已提交', 'data' => []];
            }

            public function reinstall(Supplier $supplier, int $hostId, string $osId, ?string $jwt = null): array
            {
                $this->reinstallCalls[] = ['os' => $osId];

                return ['status' => 200, 'msg' => '重装任务已提交', 'data' => []];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $provisionData
     */
    private function makeService(array $provisionData = []): Service
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'power-reinstall-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'custom_display_name' => 'Reinstall Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Reinstall Service '.$suffix,
            'domain' => 'reinstall-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => $provisionData,
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);
        $service->load('user');

        return $service;
    }
}
