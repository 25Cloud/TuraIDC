<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Jobs\ServiceConsoleSyncJob;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\Provisioning\ProvisionService;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MofangCloudPendingProvisionSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE_URL = 'https://provision-cloud.example.test';

    private const HOST_ID = 88;

    private string $cloudStatus = 'unknown';

    private ?Closure $beforeDetailResponse = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateIntegrationPluginForTest('upstream', 'mofang_cloud');
        $this->app->forgetInstance(ProviderRegistry::class);
        $this->app->forgetInstance(ProviderResolver::class);
        Queue::fake()->serializeAndRestore();
        Http::preventStrayRequests();
        Http::fake([
            self::BASE_URL.'/v1/login?a=a' => Http::response('"simulated-session"'),
            self::BASE_URL.'/v1/clouds' => Http::response(['id' => self::HOST_ID]),
            self::BASE_URL.'/v1/clouds/'.self::HOST_ID => function () {
                if ($this->beforeDetailResponse !== null) {
                    ($this->beforeDetailResponse)();
                }
                if ($this->cloudStatus === 'unavailable') {
                    return Http::response(['error' => '暂时不可用'], 503);
                }

                return Http::response([
                    'id' => $this->cloudStatus === 'another_host' ? self::HOST_ID + 1 : self::HOST_ID,
                    'hostname' => 'provisioned.example.test',
                    'status' => $this->cloudStatus === 'another_host' ? 'on' : $this->cloudStatus,
                    'mainip' => '192.0.2.88',
                ]);
            },
        ]);
    }

    public function test_unknown_creation_is_rechecked_after_delay_without_reprovisioning(): void
    {
        $this->freezeTime();
        [$order, $service] = $this->provisionPaidOrder();
        $expiry = $service->expires_at?->toDateTimeString();

        $this->assertSame(ServiceStatus::PENDING, (int) $service->status);
        $this->assertSame(OrderStatus::PROCESSING, (int) $order->fresh()->status);
        $job = $this->queuedStatusCheck();
        $this->assertSame((int) $service->id, $job->serviceId);
        $this->assertTrue($job->afterCommit);
        $this->assertTrue($job->delay->equalTo(now()->addMinute()));
        $this->assertSame(self::HOST_ID, $job->pendingProvision['host_id'] ?? null);
        $this->assertSame(ProviderKey::MOFANG_CLOUD_API, $job->pendingProvision['provider_key'] ?? null);
        $this->assertIsInt($job->pendingProvision['supplier_plugin_binding_id'] ?? null);
        $this->assertGreaterThan(0, $job->pendingProvision['supplier_plugin_binding_id']);

        $this->cloudStatus = 'on';
        $job->handle(app(ServiceDetailService::class));

        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertSame(OrderStatus::COMPLETED, (int) $order->fresh()->status);
        $this->assertSame($expiry, $service->expires_at?->toDateTimeString());
        $this->assertSame('192.0.2.88', $service->provision_data['dedicated_ip'] ?? null);
        $this->assertSame('on', $service->provision_data['upstream_status'] ?? null);

        $job->handle(app(ServiceDetailService::class));
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::BASE_URL.'/v1/clouds'));
        $this->assertCount(2, Http::recorded(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::BASE_URL.'/v1/clouds/'.self::HOST_ID));
    }

    public function test_immediately_confirmed_instance_does_not_need_delayed_check(): void
    {
        $this->cloudStatus = 'on';
        [$order, $service] = $this->provisionPaidOrder();

        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertSame(OrderStatus::COMPLETED, (int) $order->fresh()->status);
        Queue::assertNotPushed(ServiceConsoleSyncJob::class);
    }

    #[DataProvider('nonActiveCloudStatuses')]
    public function test_delayed_check_keeps_pending_until_upstream_is_active(string $status): void
    {
        [$order, $service] = $this->provisionPaidOrder();
        $this->cloudStatus = $status;
        $this->queuedStatusCheck()->handle(app(ServiceDetailService::class));

        $this->assertSame(ServiceStatus::PENDING, (int) $service->fresh()->status);
        $this->assertSame(OrderStatus::PROCESSING, (int) $order->fresh()->status);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::BASE_URL.'/v1/clouds'));
    }

    public static function nonActiveCloudStatuses(): array
    {
        return [
            '未知' => ['unknown'],
            '已暂停' => ['suspend'],
            '关机' => ['off'],
            '任务中' => ['task'],
            '等待重启' => ['wait_reboot'],
            '已暂停电源' => ['paused'],
            '详情确认删除' => ['deleted'],
            '详情接口不可用' => ['unavailable'],
            '其他实例的开机状态' => ['another_host'],
        ];
    }

    #[DataProvider('readinessStatuses')]
    public function test_only_explicit_active_or_on_status_is_ready_for_completion(string $domainStatus, bool $ready): void
    {
        $job = (new \ReflectionClass(ServiceConsoleSyncJob::class))->newInstanceWithoutConstructor();
        $method = (new \ReflectionClass(ServiceConsoleSyncJob::class))->getMethod('upstreamInstanceIsReady');
        $method->setAccessible(true);

        $this->assertSame($ready, $method->invoke($job, ['domainstatus' => $domainStatus]));
    }

    public static function readinessStatuses(): array
    {
        return [
            'active' => ['active', true],
            'on' => ['on', true],
            'off' => ['off', false],
            'task' => ['task', false],
            'paused' => ['paused', false],
            'wait_reboot' => ['wait_reboot', false],
            'suspend' => ['suspend', false],
            'unknown' => ['unknown', false],
        ];
    }

    public function test_delayed_check_does_not_contact_cloud_after_order_refunded(): void
    {
        [$order, $service] = $this->provisionPaidOrder();
        $order->forceFill(['status' => OrderStatus::REFUNDED])->save();
        $requestsBeforeCheck = count(Http::recorded());
        $this->cloudStatus = 'on';
        $this->queuedStatusCheck()->handle(app(ServiceDetailService::class));

        Http::assertSentCount($requestsBeforeCheck);
        $this->assertSame(ServiceStatus::PENDING, (int) $service->fresh()->status);
        $this->assertSame(OrderStatus::REFUNDED, (int) $order->fresh()->status);
    }

    public function test_delayed_check_preserves_local_status_change_during_remote_read(): void
    {
        [$order, $service] = $this->provisionPaidOrder();
        $this->cloudStatus = 'on';
        $this->beforeDetailResponse = static function () use ($service): void {
            $service->forceFill(['status' => ServiceStatus::CANCELLED])->save();
        };

        $this->queuedStatusCheck()->handle(app(ServiceDetailService::class));

        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->fresh()->status);
        $this->assertSame(OrderStatus::PROCESSING, (int) $order->fresh()->status);
    }

    #[DataProvider('bindingChanges')]
    public function test_delayed_check_discards_result_after_binding_change(string $column, mixed $value): void
    {
        [$order, $service] = $this->provisionPaidOrder();
        DB::table('service_upstream_bindings')
            ->where('service_id', (int) $service->id)
            ->update([$column => $value]);
        $requestsBeforeCheck = count(Http::recorded());
        $this->cloudStatus = 'on';

        $this->queuedStatusCheck()->handle(app(ServiceDetailService::class));

        Http::assertSentCount($requestsBeforeCheck);
        $this->assertSame(ServiceStatus::PENDING, (int) $service->fresh()->status);
        $this->assertSame(OrderStatus::PROCESSING, (int) $order->fresh()->status);
    }

    public static function bindingChanges(): array
    {
        return [
            '改绑实例' => ['upstream_service_id', '99'],
            '改绑上游类型' => ['provider_key', 'demo_servers'],
            '改绑供应商插件绑定' => ['supplier_plugin_binding_id', null],
        ];
    }

    public function test_upstream_query_failure_keeps_pending_and_never_reprovisions(): void
    {
        [$order, $service] = $this->provisionPaidOrder();
        $this->cloudStatus = 'unavailable';
        $job = $this->queuedStatusCheck();

        $job->handle(app(ServiceDetailService::class));
        $job->handle(app(ServiceDetailService::class));

        $this->assertSame(ServiceStatus::PENDING, (int) $service->fresh()->status);
        $this->assertSame(OrderStatus::PROCESSING, (int) $order->fresh()->status);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::BASE_URL.'/v1/clouds'));
        $this->assertCount(3, Http::recorded(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::BASE_URL.'/v1/clouds/'.self::HOST_ID));
    }

    /** @return array{Order, Service} */
    private function provisionPaidOrder(): array
    {
        $user = User::factory()->create();
        $supplier = Supplier::query()->create([
            'name' => '开通回归测试供应商',
            'code' => 'cloud-provision-test',
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'custom_display_name' => '开通回归测试商品',
            'product_type' => 'server',
            'console_template' => Product::CONSOLE_TEMPLATE_COMPUTE,
            'pricing' => ['monthly' => '20.00'],
            'auto_setup' => 1,
            'status' => 1,
        ]);
        $writer = app(UpstreamBindingWriter::class);
        $this->assertIsInt($writer->syncSupplierBinding($supplier, [
            'provider_key' => ProviderKey::MOFANG_CLOUD_API,
            'base_url' => self::BASE_URL,
            'account_name' => 'fixture',
            'api_key' => bin2hex(random_bytes(16)),
            'provider_config' => ['api_mode' => 'legacy'],
            'status' => 1,
        ]));
        $this->assertGreaterThan(0, (int) $writer->syncProductBinding($product, $supplier, '1001'));

        $order = Order::query()->create([
            'order_no' => Order::generateOrderNo(),
            'user_id' => $user->id,
            'product_id' => $product->id,
            'type' => OrderType::NEW,
            'amount' => '20.00',
            'paid_amount' => '20.00',
            'billing_cycle' => 'monthly',
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
            'config_snapshot' => [
                'client_id' => 12,
                'os_id' => '112',
                'hostname' => 'provisioned.example.test',
            ],
        ]);
        $service = app(ProvisionService::class)->processPaidOrder($order);
        $this->assertInstanceOf(Service::class, $service);
        $this->assertDatabaseHas('service_upstream_bindings', [
            'service_id' => $service->id,
            'provider_key' => ProviderKey::MOFANG_CLOUD_API,
            'upstream_service_id' => (string) self::HOST_ID,
        ]);

        return [$order, $service];
    }

    private function queuedStatusCheck(): ServiceConsoleSyncJob
    {
        Queue::assertPushed(ServiceConsoleSyncJob::class, 1);

        return Queue::pushed(ServiceConsoleSyncJob::class)->sole();
    }
}
