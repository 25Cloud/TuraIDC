<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Provisioning\ProvisionService;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesOrderProvisioning;
use App\Services\Upstream\Contracts\ProvidesProvisioning;
use App\Services\Upstream\Contracts\UpstreamDriver;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Support\ManualServiceStatusOverride;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 开通成功/激活回写尊重人工状态覆盖：不把人工 CANCELLED/SUSPENDED 改回 ACTIVE，不误完成订单；清除后可正常开通。
 */
class AdminManualStatusProvisionOverrideTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        Queue::fake();
    }

    /**
     * @return array{user: User, supplier: Supplier, product: Product, order: Order, service: Service}
     */
    private function stack(int $initialStatus = ServiceStatus::PENDING, ?array $marker = null): array
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'provision-manual-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $supplier = Supplier::query()->create([
            'code' => 'provision-manual-'.$suffix,
            'name' => 'Provision Manual '.$suffix,
            'interface_type' => ProviderKey::ZJMF_FINANCE_API,
            'status' => 1,
            'sort_order' => 0,
        ]);
        $product = Product::query()->create([
            'custom_display_name' => 'Provision Manual Product '.$suffix,
            'product_type' => 'vps',
            'supplier_id' => (int) $supplier->id,
            'supplier_product_id' => 9001,
            'auto_setup' => 1,
            'provision_module' => ProviderKey::ZJMF_FINANCE_API,
            'pricing' => ['monthly' => '99.00'],
            'setup_fee' => '0.00',
            'purchase_requires' => ['provision_hostname' => ['mode' => 'system']],
            'stock' => -1,
            'status' => 1,
            'config_options' => [],
        ]);
        $order = Order::query()->create([
            'order_no' => 'PM'.$suffix,
            'user_id' => (int) $user->id,
            'type' => 'new',
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'amount' => '99.00',
            'discount' => '0.00',
            'paid_amount' => '99.00',
            'quantity' => 1,
            'status' => OrderStatus::PAID,
            'product_spec_snapshot' => 'Provision Manual',
            'config_snapshot' => ['hostname' => 'pm-'.$suffix],
        ]);
        $provisionData = ['created_from_order' => (string) $order->order_no];
        if ($marker !== null) {
            $provisionData[ManualServiceStatusOverride::KEY] = $marker;
        }
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'order_id' => (int) $order->id,
            'name' => 'Provision Manual '.$suffix,
            'domain' => 'pm-'.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '99.00',
            'locked_pricing' => [],
            'status' => $initialStatus,
            'provision_data' => $provisionData,
            'auto_renew' => 0,
        ]);
        $order->forceFill(['service_id' => $service->id])->save();
        $order->setRelation('service', $service)->setRelation('product', $product)->setRelation('user', $user);
        $product->setRelation('supplier', $supplier);

        return compact('user', 'supplier', 'product', 'order', 'service');
    }

    /**
     * @param  array{user: User, supplier: Supplier, product: Product, order: Order, service: Service}  $stack
     * @param  (\Closure(Order, Supplier, ?Service): void)|null  $duringProvision
     */
    private function provisionService(array $stack, ?\Closure $duringProvision = null): ProvisionService
    {
        $supplier = $stack['supplier'];
        $product = $stack['product'];
        $bindings = new class($supplier, (int) $product->id) extends PluginBindingResolver
        {
            public function __construct(private readonly Supplier $supplier, private readonly int $productId) {}

            public function providerKeyForProduct(Product $product): ?string
            {
                return ProviderKey::ZJMF_FINANCE_API;
            }

            public function providerKeyForSupplier(Supplier $supplier): ?string
            {
                return ProviderKey::ZJMF_FINANCE_API;
            }

            public function providerKeyForService(Service $service): ?string
            {
                return ProviderKey::ZJMF_FINANCE_API;
            }

            public function supplierIdForProduct(Product $product): ?int
            {
                return $product->id === $this->productId ? (int) $this->supplier->id : null;
            }

            public function supplierForProduct(Product $product): ?Supplier
            {
                return $product->id === $this->productId ? $this->supplier : null;
            }

            public function supplierWithRuntimeCredentials(Supplier $supplier, bool $includeSecrets = true, ?string $providerKey = null): Supplier
            {
                return $supplier;
            }

            public function upstreamProductIdForProduct(Product $product): ?string
            {
                return $product->id === $this->productId ? '9001' : null;
            }
        };
        $provisioning = new class($duringProvision) implements ProvidesOrderProvisioning
        {
            public function __construct(private readonly ?\Closure $duringProvision) {}

            public function provisionOrder(Order $order, Supplier $supplier, ?Service $existingService = null): array
            {
                if ($this->duringProvision instanceof \Closure) {
                    ($this->duringProvision)($order, $supplier, $existingService);
                }

                return [
                    'upstream_invoice_id' => 5001,
                    'upstream_host_id' => 88,
                    'upstream_host_ids' => [88],
                    'requested_host' => 'pm-test-host',
                    'host_detail' => [
                        'id' => 88,
                        'domainstatus' => 'active',
                        'domain' => 'pm-test-host.example.test',
                        'os' => 'Debian 12',
                        'dedicatedip' => '203.0.113.88',
                        'assignedips' => ['203.0.113.88'],
                        'username' => 'root',
                        'password' => 'TempPass123',
                        'port' => 22,
                        'product_name' => 'Provision Manual Product',
                    ],
                ];
            }
        };
        $driver = new class($provisioning) implements UpstreamDriver
        {
            public function __construct(private readonly ProvidesOrderProvisioning $provisioning) {}

            public function key(): string
            {
                return ProviderKey::ZJMF_FINANCE_API;
            }

            public function label(): string
            {
                return '测试上游';
            }

            public function capabilities(): array
            {
                return [ProvidesProvisioning::class];
            }

            public function supports(string $capability): bool
            {
                return $capability === ProvidesProvisioning::class;
            }

            public function resolve(string $capability): ?object
            {
                return $this->supports($capability) ? $this->provisioning : null;
            }
        };
        $providerResolver = new ProviderResolver(new ProviderRegistry([$driver]), $bindings);
        $settingService = new class extends SettingService
        {
            public function getProvisionHostnameConfig(): array
            {
                return ['prefix' => 'pm', 'length' => 10, 'pool' => '0123456789'];
            }
        };

        return new ProvisionService($providerResolver, $settingService, $bindings);
    }

    private function marker(int $status, ?string $reason = null): array
    {
        return [
            'status' => $status,
            'suspended_reason' => $reason,
            'set_at' => now()->format('Y-m-d H:i:s'),
            'actor_type' => 'admin',
            'actor_user_id' => 1,
            'actor_name' => 'admin',
            'trace_id' => 'trace-provision',
        ];
    }

    public function test_provision_success_preserves_concurrent_manual_cancelled_and_does_not_complete_order(): void
    {
        $stack = $this->stack(ServiceStatus::PENDING);
        $serviceId = (int) $stack['service']->id;
        $provisionService = $this->provisionService($stack, function (Order $order) use ($serviceId): void {
            $service = Service::query()->findOrFail($serviceId);
            $marker = $this->marker(ServiceStatus::CANCELLED);
            $service->forceFill([
                'status' => ServiceStatus::CANCELLED,
                'suspended_reason' => null,
                'provision_data' => ManualServiceStatusOverride::set((array) $service->provision_data, ServiceStatus::CANCELLED, null, ['operator_id' => 9, 'operator_name' => '并发管理员', 'trace_id' => 'race-cancel']),
            ])->save();
            $this->assertSame(ServiceStatus::CANCELLED, (int) $service->fresh()->status);
            $this->assertSame(ServiceStatus::CANCELLED, $this->markerStatus($serviceId));
        });

        $result = $provisionService->processPaidOrder($stack['order']);

        $this->assertInstanceOf(Service::class, $result);
        $fresh = Service::query()->findOrFail($serviceId);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $fresh->status, '开通成功不得把人工 CANCELLED 改回 ACTIVE');
        $this->assertNull($fresh->suspended_reason);
        $this->assertSame(OrderStatus::PROCESSING, (int) $stack['order']->fresh()->status, '人工取消时不得误完成订单');
        $this->assertSame(88, (int) ($fresh->provision_data['upstream_host_id'] ?? 0));
        $this->assertSame('active', (string) ($fresh->provision_data['upstream_status'] ?? ''));
        $this->assertSame('Debian 12', (string) ($fresh->provision_data['os'] ?? ''));
        $this->assertSame('203.0.113.88', (string) ($fresh->provision_data['dedicated_ip'] ?? ''));
        $this->assertIsArray($fresh->provision_data[ManualServiceStatusOverride::KEY] ?? null);
        $this->assertSame(ServiceStatus::CANCELLED, $fresh->provision_data[ManualServiceStatusOverride::KEY]['status'] ?? null);
        $this->assertSame('并发管理员', $fresh->provision_data[ManualServiceStatusOverride::KEY]['actor_name'] ?? null);
    }

    public function test_provision_success_preserves_preexisting_manual_suspended_and_reason(): void
    {
        $stack = $this->stack(
            ServiceStatus::SUSPENDED,
            $this->marker(ServiceStatus::SUSPENDED, ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON)
        );
        $provisionService = $this->provisionService($stack);

        $result = $provisionService->processPaidOrder($stack['order']);

        $this->assertInstanceOf(Service::class, $result);
        $fresh = Service::query()->findOrFail($stack['service']->id);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $fresh->status);
        $this->assertSame(ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON, $fresh->suspended_reason);
        $this->assertSame(OrderStatus::PROCESSING, (int) $stack['order']->fresh()->status);
        $this->assertSame(88, (int) ($fresh->provision_data['upstream_host_id'] ?? 0));
        $this->assertSame('Debian 12', (string) ($fresh->provision_data['os'] ?? ''));
        $this->assertSame(ServiceStatus::SUSPENDED, $fresh->provision_data[ManualServiceStatusOverride::KEY]['status'] ?? null);
        $this->assertSame(
            ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON,
            $fresh->provision_data[ManualServiceStatusOverride::KEY]['suspended_reason'] ?? null
        );
    }

    public function test_manual_cancelled_skips_auto_provision_and_after_clear_normal_provision_restores(): void
    {
        $stack = $this->stack(ServiceStatus::CANCELLED, $this->marker(ServiceStatus::CANCELLED));
        $calls = 0;
        $provisionService = $this->provisionService($stack, function () use (&$calls): void {
            $calls++;
        });

        $result = $provisionService->processPaidOrder($stack['order']);
        $this->assertInstanceOf(Service::class, $result);
        $this->assertSame(0, $calls, '人工 CANCELLED 不应继续向上游发起开通');
        $this->assertSame(ServiceStatus::CANCELLED, (int) $stack['service']->fresh()->status);
        $this->assertSame(OrderStatus::PAID, (int) $stack['order']->fresh()->status);

        $service = $stack['service']->fresh();
        $provisionData = ManualServiceStatusOverride::clear((array) $service->provision_data);
        $service->forceFill(['provision_data' => $provisionData])->save();
        $stack['order']->forceFill(['status' => OrderStatus::PAID])->save();
        $stack['order']->setRelation('service', $service->fresh());

        $result = $provisionService->processPaidOrder($stack['order']);

        $this->assertSame(1, $calls, '清除人工覆盖后应恢复普通开通');
        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $fresh->status);
        $this->assertNull($fresh->suspended_reason);
        $this->assertSame(OrderStatus::COMPLETED, (int) $stack['order']->fresh()->status);
        $this->assertArrayNotHasKey(ManualServiceStatusOverride::KEY, (array) $fresh->provision_data);
    }

    public function test_provision_without_marker_keeps_normal_active_and_order_completed(): void
    {
        $stack = $this->stack(ServiceStatus::PENDING);
        $calls = 0;
        $provisionService = $this->provisionService($stack, function () use (&$calls): void {
            $calls++;
        });

        $result = $provisionService->processPaidOrder($stack['order']);

        $this->assertInstanceOf(Service::class, $result);
        $this->assertSame(1, $calls);
        $fresh = Service::query()->findOrFail($stack['service']->id);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $fresh->status);
        $this->assertNull($fresh->suspended_reason);
        $this->assertSame(OrderStatus::COMPLETED, (int) $stack['order']->fresh()->status);
        $this->assertSame(88, (int) ($fresh->provision_data['upstream_host_id'] ?? 0));
        $this->assertSame('Debian 12', (string) ($fresh->provision_data['os'] ?? ''));
        $this->assertArrayNotHasKey(ManualServiceStatusOverride::KEY, (array) $fresh->provision_data);
    }

    private function markerStatus(int $serviceId): ?int
    {
        $service = Service::query()->findOrFail($serviceId);
        $marker = ManualServiceStatusOverride::forService($service);

        return $marker['status'] ?? null;
    }
}
