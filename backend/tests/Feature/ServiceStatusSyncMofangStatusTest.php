<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\Upstream\Contracts\ProvidesBatchStatusSync;
use App\Services\Upstream\Contracts\ProvidesStatusSync;
use App\Services\Upstream\Contracts\UpstreamDriver;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

/**
 * 定时状态同步对魔方云电源状态的兼容，以及魔方财务状态语义不回归。
 */
class ServiceStatusSyncMofangStatusTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateIntegrationPluginForTest('upstream', 'mofang_cloud');
    }

    #[DataProvider('activePowerStates')]
    public function test_mofang_on_and_off_do_not_regress_pending_or_active_services(int $initialStatus, string $domainStatus): void
    {
        $statusSync = $this->batchStatusSync($domainStatus);
        ['service' => $service, 'host_id' => $hostId] = $this->makeMofangServiceStack($initialStatus, $domainStatus);

        $summary = $this->makeStatusSyncService($statusSync)->syncServices(new EloquentCollection([
            $service->fresh(),
        ]));

        $this->assertSame(1, $summary['synced']);
        $this->assertSame($domainStatus, $statusSync->lastDomainStatus);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        $this->assertSame($domainStatus, (string) ($service->provision_data['upstream_status'] ?? ''));
        $this->assertDatabaseHas('service_upstream_bindings', [
            'service_id' => (int) $service->id,
            'provider_key' => ProviderKey::MOFANG_CLOUD_API,
            'upstream_service_id' => (string) $hostId,
        ]);
    }

    public static function activePowerStates(): array
    {
        return [
            'PENDING + on' => [ServiceStatus::PENDING, 'on'],
            'PENDING + off' => [ServiceStatus::PENDING, 'off'],
            'ACTIVE + on' => [ServiceStatus::ACTIVE, 'on'],
            'ACTIVE + off' => [ServiceStatus::ACTIVE, 'off'],
        ];
    }

    #[DataProvider('unknownStatuses')]
    public function test_other_unknown_upstream_statuses_still_fall_back_to_pending(string $domainStatus): void
    {
        $statusSync = $this->batchStatusSync($domainStatus);
        ['service' => $service] = $this->makeMofangServiceStack(ServiceStatus::ACTIVE, $domainStatus);

        $summary = $this->makeStatusSyncService($statusSync)->syncServices(new EloquentCollection([
            $service->fresh(),
        ]));

        $this->assertSame(1, $summary['synced']);
        $this->assertSame(ServiceStatus::PENDING, (int) $service->refresh()->status);
    }

    public static function unknownStatuses(): array
    {
        return [
            'unknown' => ['unknown'],
            'pending' => ['pending'],
            '' => [''],
        ];
    }

    #[DataProvider('upstreamStatusMapping')]
    public function test_status_mapping_keeps_finance_semantics_and_handles_mofang_power_states(string $status, int $expected): void
    {
        $service = (new ReflectionClass(ServiceStatusSyncService::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass($service))->getMethod('resolveServiceStatusFromUpstream');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($service, $status));
    }

    public static function upstreamStatusMapping(): array
    {
        return [
            'Finance Active' => ['Active', ServiceStatus::ACTIVE],
            'Finance Suspended' => ['Suspended', ServiceStatus::SUSPENDED],
            'Finance Cancelled' => ['Cancelled', ServiceStatus::CANCELLED],
            'Finance Deleted' => ['Deleted', ServiceStatus::CANCELLED],
            '魔方云 on' => ['on', ServiceStatus::ACTIVE],
            '魔方云 off' => ['off', ServiceStatus::ACTIVE],
            '魔方云 task' => ['task', ServiceStatus::ACTIVE],
            '魔方云 wait_reboot' => ['wait_reboot', ServiceStatus::ACTIVE],
            '魔方云 paused' => ['paused', ServiceStatus::ACTIVE],
            '魔方云 suspend' => ['suspend', ServiceStatus::SUSPENDED],
            'pending 不当作已开通' => ['pending', ServiceStatus::PENDING],
            '未知状态' => ['unknown', ServiceStatus::PENDING],
        ];
    }

    private function batchStatusSync(string $domainStatus): object
    {
        return new class($domainStatus) implements ProvidesBatchStatusSync
        {
            public ?string $lastDomainStatus = null;

            public function __construct(private readonly string $domainStatus) {}

            public function syncServiceStatuses(Supplier $supplier, array $items, int $chunkSize = 10): array
            {
                $responses = [];
                foreach ($items as $item) {
                    $serviceId = (int) ($item['service_id'] ?? 0);
                    $hostId = (int) ($item['host_id'] ?? 0);
                    $this->lastDomainStatus = $this->domainStatus;
                    $responses[$serviceId] = [
                        'host' => [
                            'id' => $hostId,
                            'domainstatus' => $this->domainStatus,
                            'domain' => 'mofang-'.$hostId.'.example.test',
                            'product_id' => 9001,
                            'product_name' => 'Mofang Cloud Host',
                            'dedicatedip' => '192.0.2.88',
                            'assignedips' => [],
                            'username' => 'root',
                            'password' => 'secret',
                            'port' => 22,
                            'os' => 'Ubuntu-24.04',
                        ],
                        'runtime' => ['status' => 'on', 'des' => 'Running'],
                    ];
                }

                return ['services' => $responses];
            }
        };
    }

    private function makeStatusSyncService(object $statusSync): ServiceStatusSyncService
    {
        $driver = new class($statusSync) implements UpstreamDriver
        {
            public function __construct(private readonly object $statusSync) {}

            public function key(): string
            {
                return ProviderKey::MOFANG_CLOUD_API;
            }

            public function label(): string
            {
                return 'Mofang Cloud';
            }

            public function capabilities(): array
            {
                return [ProvidesStatusSync::class];
            }

            public function supports(string $capability): bool
            {
                return $capability === ProvidesStatusSync::class;
            }

            public function resolve(string $capability): ?object
            {
                return $this->supports($capability) ? $this->statusSync : null;
            }
        };

        return new ServiceStatusSyncService(new ProviderResolver(new ProviderRegistry([$driver])));
    }

    /**
     * @return array{service: Service, host_id: int}
     */
    private function makeMofangServiceStack(int $initialStatus, string $domainStatus): array
    {
        $unique = 'mofang-status-'.bin2hex(random_bytes(4));
        $pluginId = (int) DB::table('integration_plugins')
            ->where('domain', 'upstream')
            ->where('plugin_key', ProviderKey::MOFANG_CLOUD_API)
            ->value('id');
        $this->assertGreaterThan(0, $pluginId);

        $user = User::query()->create([
            'email' => $unique.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $supplier = Supplier::query()->create([
            'name' => 'Mofang Status Supplier '.$unique,
            'code' => 'status-'.$unique,
            'status' => 1,
            'sort_order' => 1,
        ]);
        $product = Product::query()->create([
            'custom_display_name' => 'Mofang Status Product '.$unique,
            'product_type' => 'server',
            'pricing' => ['monthly' => '99.00'],
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 1,
        ]);
        $supplierBindingId = (int) DB::table('supplier_plugin_bindings')->insertGetId([
            'supplier_id' => (int) $supplier->id,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::MOFANG_CLOUD_API,
            'environment' => 'production',
            'status' => 1,
            'priority' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productBindingId = (int) DB::table('product_upstream_bindings')->insertGetId([
            'product_id' => (int) $product->id,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::MOFANG_CLOUD_API,
            'upstream_product_id' => '9001',
            'auto_setup' => 1,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Mofang Status Service '.$unique,
            'domain' => $unique.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '99.00',
            'status' => $initialStatus,
            'locked_pricing' => [],
            'provision_data' => [
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'supplier_id' => (int) $supplier->id,
                'upstream_product_id' => 9001,
                'upstream_host_id' => 88,
                'upstream_status' => $domainStatus,
            ],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 1,
        ]);
        DB::table('service_upstream_bindings')->insert([
            'service_id' => (int) $service->id,
            'product_upstream_binding_id' => $productBindingId,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::MOFANG_CLOUD_API,
            'upstream_service_id' => '88',
            'status_snapshot' => $domainStatus,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['service' => $service, 'host_id' => 88];
    }
}
