<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Jobs\ServiceConsoleSyncJob;
use App\Models\AdminUser;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Support\AdminPermissions;
use App\Support\ManualServiceStatusOverride;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 人工状态覆盖持久化：详情强制/异步同步、周期快照同步、pending 复查均尊重标记，清除后恢复上游同步。
 */
class AdminManualStatusSyncOverrideTest extends TestCase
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
     * @return array{0: User, 1: Service}
     */
    private function makeService(array $provisionOverrides = [], int $status = ServiceStatus::ACTIVE): array
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'manual-sync-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => 'Manual Sync Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '99.00'],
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
            'name' => 'Manual Sync Instance '.$suffix,
            'domain' => 'manual-sync-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '99.00',
            'status' => $status,
            'provision_data' => array_replace([
                'provider_key' => 'mofang_cloud_api',
                'source_type' => 'upstream',
                'supplier_id' => 7,
                'upstream_product_id' => 701,
                'upstream_host_id' => 88,
                'upstream_status' => 'on',
                'runtime_status' => 'on',
                'runtime_description' => '运行中',
                'os' => 'Ubuntu 22.04',
                'dedicated_ip' => '203.0.113.88',
                'assigned_ips' => ['203.0.113.88'],
                'nat_remote_address' => '198.51.100.7:2222',
                'nat_remote_host' => '198.51.100.7',
                'nat_remote_port' => 2222,
                'nat_remote_checked_at' => '2026-12-01 10:00:00',
                'connection_cached_hostname' => 'ssh.example.test',
                'connection_cached_at' => '2026-12-01 10:00:00',
                'last_synced_at' => '2026-12-01 10:00:00',
            ], $provisionOverrides),
            'expires_at' => now()->addMonth(),
            'auto_renew' => 1,
        ]);

        return [$user, $service];
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'manual-sync-'.$suffix,
            'label' => 'Manual Sync',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'manual-sync-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Manual Sync',
            'email' => 'manual-sync-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    public function test_detail_sync_preserves_manual_cancelled_while_updating_other_snapshot_fields(): void
    {
        [$user, $service] = $this->makeService();
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);
        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', [
            'status' => ServiceStatus::CANCELLED,
        ])->assertOk();

        $fresh = Service::query()->findOrFail($service->id);
        $markerBefore = (array) $fresh->provision_data[ManualServiceStatusOverride::KEY];
        $newExpiry = now()->addMonths(3)->startOfSecond();

        app(ServiceDetailService::class)->syncServiceFromRemote($fresh, [
            'id' => 88,
            'domainstatus' => 'active',
            'os' => 'Debian 12',
            'dedicatedip' => '203.0.113.99',
            'assignedips' => ['203.0.113.99', '203.0.113.100'],
            'nextduedate' => $newExpiry->getTimestamp(),
            'bwusage' => 12.5,
            'bwlimit' => 100,
        ]);

        $synced = Service::query()->findOrFail($service->id);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $synced->status, '主控旧 Active 不得覆盖人工 CANCELLED');
        $this->assertNull($synced->suspended_reason);
        $this->assertSame('active', (string) ($synced->provision_data['upstream_status'] ?? ''));
        $this->assertSame('Debian 12', (string) ($synced->provision_data['os'] ?? ''));
        $this->assertSame('203.0.113.99', (string) ($synced->provision_data['dedicated_ip'] ?? ''));
        $this->assertSame(['203.0.113.99', '203.0.113.100'], $synced->provision_data['assigned_ips'] ?? []);
        $this->assertSame($newExpiry->toDateTimeString(), $synced->expires_at?->toDateTimeString());
        $this->assertSame($markerBefore, $synced->provision_data[ManualServiceStatusOverride::KEY] ?? null);
    }

    public function test_periodic_status_snapshot_sync_preserves_manual_status_and_reason(): void
    {
        [$user, $service] = $this->makeService();
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);
        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', [
            'status' => ServiceStatus::SUSPENDED,
        ])->assertOk();

        $fresh = Service::query()->findOrFail($service->id);
        $sync = app(ServiceStatusSyncService::class);
        $method = new ReflectionMethod($sync, 'syncServiceSnapshot');
        $method->setAccessible(true);
        $newExpiry = now()->addMonths(2)->startOfSecond();
        $method->invoke($sync, $fresh, [
            'domainstatus' => 'active',
            'os' => 'Rocky 9',
            'dedicatedip' => '198.51.100.20',
            'assignedips' => ['198.51.100.20'],
            'nextduedate' => $newExpiry->getTimestamp(),
        ], [
            'status' => 'on',
            'des' => '运行中',
        ], null);

        $synced = Service::query()->findOrFail($service->id);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $synced->status);
        $this->assertSame(ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON, $synced->suspended_reason);
        $this->assertSame('active', (string) ($synced->provision_data['upstream_status'] ?? ''));
        $this->assertSame('Rocky 9', (string) ($synced->provision_data['os'] ?? ''));
        $this->assertSame('198.51.100.20', (string) ($synced->provision_data['dedicated_ip'] ?? ''));
        $this->assertSame($newExpiry->toDateTimeString(), $synced->expires_at?->toDateTimeString());
        $marker = $synced->provision_data[ManualServiceStatusOverride::KEY] ?? null;
        $this->assertIsArray($marker);
        $this->assertSame(ServiceStatus::SUSPENDED, $marker['status'] ?? null);
        $this->assertSame(ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON, $marker['suspended_reason'] ?? null);
    }

    public function test_pending_provision_recheck_is_skipped_when_manual_status_override_exists(): void
    {
        [$user, $service] = $this->makeService([
            ManualServiceStatusOverride::KEY => [
                'status' => ServiceStatus::PENDING,
                'suspended_reason' => null,
                'set_at' => now()->format('Y-m-d H:i:s'),
                'actor_type' => 'admin',
                'actor_user_id' => 1,
                'actor_name' => 'admin',
                'trace_id' => '',
            ],
        ], ServiceStatus::PENDING);
        $job = new ServiceConsoleSyncJob((int) $service->id, (int) $user->id, [
            'host_id' => 88,
            'provider_key' => 'mofang_cloud_api',
            'supplier_id' => 7,
            'supplier_plugin_binding_id' => 1,
        ]);
        $method = new ReflectionMethod($job, 'matchesPendingProvision');
        $method->setAccessible(true);

        $this->assertFalse((bool) $method->invoke($job, $service));
    }

    public function test_normal_remark_and_amount_updates_keep_manual_marker_and_status(): void
    {
        [$user, $service] = $this->makeService();
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);
        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', [
            'status' => ServiceStatus::CANCELLED,
        ])->assertOk();

        app(ServiceDetailService::class)->updateRemarkForUser($user, (int) $service->id, '保留标记的备注', []);
        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', [
            'amount' => 88,
        ])->assertOk();

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $fresh->status);
        $this->assertSame('保留标记的备注', (string) ($fresh->provision_data['client_remark'] ?? ''));
        $marker = ManualServiceStatusOverride::forService($fresh);
        $this->assertNotNull($marker);
        $this->assertSame(ServiceStatus::CANCELLED, $marker['status']);
        $this->assertSame('88.00', (string) $fresh->amount);
    }

    public function test_force_refresh_path_keeps_manual_status(): void
    {
        [$user, $service] = $this->makeService();
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE, AdminPermissions::USER_DETAIL]);
        Sanctum::actingAs($admin);
        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', [
            'status' => ServiceStatus::EXPIRED,
        ])->assertOk();

        // 无可控上游绑定时强制刷新不应清掉人工标记；真实上游路径统一走已测的 syncServiceFromRemote。
        $fresh = Service::query()->findOrFail($service->id);
        $detail = app(ServiceDetailService::class)->getDetailForUser($user, (int) $service->id, true);
        $this->assertSame(ServiceStatus::EXPIRED, (int) ($detail['status'] ?? -1));
        $this->assertSame(ServiceStatus::EXPIRED, (int) Service::query()->findOrFail($fresh->id)->status);
        $marker = ManualServiceStatusOverride::forService(Service::query()->findOrFail($fresh->id));
        $this->assertNotNull($marker);
        $this->assertSame(ServiceStatus::EXPIRED, $marker['status']);
    }
}
