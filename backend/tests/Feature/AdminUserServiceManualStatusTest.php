<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Http\Requests\Admin\V2\UserService\UpdateUserServiceMetaRequest;
use App\Jobs\ServiceConsoleSyncJob;
use App\Models\AdminUser;
use App\Models\OperationLog;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Support\AdminPermissions;
use App\Support\ManualServiceStatusOverride;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 管理端手工订正实例状态：仅改本地状态、保留其它业务/控制快照、写审计，后续本地详情不被远端同步覆盖。
 */
class AdminUserServiceManualStatusTest extends TestCase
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
    private function serviceWithProvisionData(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'manual-status-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => 'Manual Status '.$suffix,
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'name' => 'Manual Status Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '99.00', 'quarterly' => '297.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        $provisionData = [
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
            'assigned_ips' => ['203.0.113.88', '203.0.113.89'],
            'nat_remote_address' => '198.51.100.7:2222',
            'nat_remote_host' => '198.51.100.7',
            'nat_remote_port' => 2222,
            'nat_remote_checked_at' => '2026-12-01 10:00:00',
            'connection_cached_hostname' => 'ssh.example.test',
            'connection_cached_at' => '2026-12-01 10:00:00',
            'connection_secret' => 'encrypted-connection-placeholder',
            'custom_service_name' => '管理员设置的名称',
            'custom_hostname' => 'manual.example.test',
            'last_synced_at' => '2026-12-01 10:00:00',
            'upstream_invoice_id' => 5001,
        ];

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => '保留的实例名称 '.$suffix,
            'domain' => 'manual-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '99.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [
                'monthly' => [
                    'enabled' => true,
                    'base_amount' => '99.00',
                    'manual_amount' => '88.00',
                ],
            ],
            'provision_data' => $provisionData,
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
            'name' => 'manual-status-'.$suffix,
            'label' => 'Manual Status',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'manual-status-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Manual Status',
            'email' => 'manual-status-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    /**
     * @return array<int, array{0: int}>
     */
    public static function statuses(): array
    {
        return [
            [ServiceStatus::PENDING],
            [ServiceStatus::ACTIVE],
            [ServiceStatus::SUSPENDED],
            [ServiceStatus::EXPIRED],
            [ServiceStatus::CANCELLED],
        ];
    }

    #[DataProvider('statuses')]
    public function test_status_only_update_persists_local_status_and_preserves_other_fields(int $status): void
    {
        [$user, $service] = $this->serviceWithProvisionData();
        $originalProvision = (array) $service->provision_data;
        $originalLockedPricing = (array) $service->locked_pricing;
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', [
            'status' => $status,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.service.status', $status)
            ->assertJsonPath('data.service.status_label', ServiceStatus::$labels[$status]);

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame($status, (int) $fresh->status);
        $this->assertSame($status === ServiceStatus::SUSPENDED ? '管理员手动暂停' : null, $fresh->suspended_reason);
        $this->assertSame((string) $service->name, (string) $fresh->name);
        $this->assertSame('99.00', (string) $fresh->amount);
        $this->assertEquals($originalLockedPricing, (array) $fresh->locked_pricing);
        $freshProvision = (array) $fresh->provision_data;
        foreach ($originalProvision as $key => $value) {
            $this->assertSame($value, $freshProvision[$key] ?? null, "手工改状态不得改动 provision_data.{$key}");
        }
        // 允许附带本次操作的审计元数据，但不能丢失原有控制快照字段或凭空改变其值。
        $this->assertSame([], array_values(array_diff(
            array_keys(array_diff_key($freshProvision, $originalProvision)),
            ['trace_id', 'updated_from_admin_id', 'updated_from_admin_name', ManualServiceStatusOverride::KEY]
        )));
        $marker = $freshProvision[ManualServiceStatusOverride::KEY] ?? null;
        $this->assertIsArray($marker);
        $this->assertSame($status, $marker['status'] ?? null);
        $this->assertSame(
            $status === ServiceStatus::SUSPENDED ? ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON : null,
            $marker['suspended_reason'] ?? null
        );
        $this->assertSame('admin', $marker['actor_type'] ?? null);
        $this->assertSame((int) $admin->id, $marker['actor_user_id'] ?? null);
        $this->assertSame((string) $admin->username, $marker['actor_name'] ?? '');
        $this->assertNotSame('', (string) ($marker['set_at'] ?? ''));
        $this->assertArrayHasKey('trace_id', $marker);
        $this->assertNull($fresh->deleted_at);

        $log = DB::table('operation_logs')
            ->where('action', 'service.console.meta.update')
            ->where('subject_id', $service->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame((int) $admin->id, (int) $log->user_id);
        $this->assertSame('admin', (string) $log->user_type);
        $detail = json_decode((string) $log->context, true);
        $this->assertIsArray($detail);
        $this->assertSame(ServiceStatus::ACTIVE, $detail['previous_status']);
        $this->assertSame(ServiceStatus::$labels[ServiceStatus::ACTIVE], $detail['previous_status_label']);
        $this->assertSame($status, $detail['status']);
        $this->assertSame(ServiceStatus::$labels[$status], $detail['status_label']);
        $this->assertArrayNotHasKey('mark_deleted', $detail);
        $logModel = OperationLog::query()->findOrFail((int) $log->id);
        $transformed = app(ServiceTransformService::class)->transformServiceOperationLog($logModel);
        $this->assertSame(
            $status !== ServiceStatus::ACTIVE
                ? '实例状态由'.ServiceStatus::$labels[ServiceStatus::ACTIVE].'更新为'.ServiceStatus::$labels[$status]
                : '管理员更新实例业务信息',
            $transformed['summary']
        );
        $this->assertSame(
            ServiceStatus::$labels[$status],
            collect($transformed['detail_items'])->firstWhere('label', '当前状态')['value'] ?? null
        );

        // 写后立即读本地详情：命中刚写入的缓存，不触发后台同步或上游请求。
        $local = app(ClientServiceConsoleService::class)->getDetailForUser($user, (int) $service->id, false);
        $this->assertSame($status, (int) ($local['status'] ?? -1));
        $this->assertSame(ServiceStatus::$labels[$status], (string) ($local['status_label'] ?? ''));
        Queue::assertNotPushed(ServiceConsoleSyncJob::class);
        Http::assertNothingSent();
    }

    public function test_status_update_does_not_clear_name_hostname_or_rewrite_upstream_snapshot(): void
    {
        [$user, $service] = $this->serviceWithProvisionData();
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', [
            'status' => ServiceStatus::SUSPENDED,
        ])->assertOk();

        $fresh = Service::query()->findOrFail($service->id);
        $provision = (array) $fresh->provision_data;
        $this->assertSame('管理员设置的名称', $provision['custom_service_name'] ?? null);
        $this->assertSame('manual.example.test', $provision['custom_hostname'] ?? null);
        $this->assertSame('ssh.example.test', $provision['connection_cached_hostname'] ?? null);
        $this->assertSame('Ubuntu 22.04', $provision['os'] ?? null);
        $this->assertSame('on', $provision['upstream_status'] ?? null);
        $this->assertSame('on', $provision['runtime_status'] ?? null);
    }

    /**
     * @return array<int, array{0: array<string, mixed>}>
     */
    public static function invalidPayloads(): array
    {
        return [
            [['status' => 5]],
            [['status' => null]],
            [['status' => 0.5]],
            [['status' => 'deleted']],
            [['status' => -1]],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_status_is_rejected_without_changing_service(array $body): void
    {
        [$user, $service] = $this->serviceWithProvisionData();
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 42200);
        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $fresh->status);
        $this->assertNull($fresh->suspended_reason);
    }

    public function test_meta_status_route_requires_user_manage_and_rejects_cross_user_edit(): void
    {
        [$owner, $service] = $this->serviceWithProvisionData();
        $other = User::query()->create([
            'email' => 'manual-status-other-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $url = '/api/v2/admin/users/'.$owner->id.'/services/'.$service->id.'/meta';

        $this->putJson($url, ['status' => ServiceStatus::SUSPENDED])
            ->assertUnauthorized()
            ->assertJsonPath('code', 40100);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::SERVICE_MANAGE, AdminPermissions::USER_DETAIL]));
        $this->putJson($url, ['status' => ServiceStatus::SUSPENDED])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);
        $this->assertSame(ServiceStatus::ACTIVE, (int) Service::query()->findOrFail($service->id)->status);

        // 有 user.manage 但路径用户不是服务归属用户：只能按路径用户作用域查不到服务。
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE, AdminPermissions::USER_DETAIL]);
        Sanctum::actingAs($admin);
        $this->putJson('/api/v2/admin/users/'.$other->id.'/services/'.$service->id.'/meta', [
            'status' => ServiceStatus::SUSPENDED,
        ])->assertNotFound();
        $this->assertSame(ServiceStatus::ACTIVE, (int) Service::query()->findOrFail($service->id)->status);
    }

    public function test_status_only_request_payload_omits_name_and_hostname_fields(): void
    {
        $request = UpdateUserServiceMetaRequest::create('/', 'PUT', ['status' => ServiceStatus::SUSPENDED]);
        $request->setContainer($this->app)->setRedirector($this->app['redirect']);
        $request->validateResolved();
        $payload = $request->payload();

        $this->assertSame(ServiceStatus::SUSPENDED, $payload['status'] ?? null);
        $this->assertArrayNotHasKey('mark_deleted', $payload);
        $this->assertArrayNotHasKey('service_name', $payload);
        $this->assertArrayNotHasKey('custom_hostname', $payload);
    }

    public function test_admin_can_clear_manual_status_override_and_next_sync_can_restore_upstream_state(): void
    {
        [$user, $service] = $this->serviceWithProvisionData();
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);
        $url = '/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta';

        $this->putJson($url, ['status' => ServiceStatus::SUSPENDED])->assertOk();
        $fresh = Service::query()->findOrFail($service->id);
        $this->assertIsArray($fresh->provision_data[ManualServiceStatusOverride::KEY] ?? null);
        $this->assertSame(ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON, $fresh->suspended_reason);

        $this->putJson($url, ['clear_manual_status' => true])
            ->assertOk()
            ->assertJsonPath('data.service.status', ServiceStatus::SUSPENDED);
        $fresh = Service::query()->findOrFail($service->id);
        $this->assertArrayNotHasKey(ManualServiceStatusOverride::KEY, (array) $fresh->provision_data);
        $this->assertNull($fresh->suspended_reason);
        $clearLog = DB::table('operation_logs')
            ->where('action', 'service.console.meta.update')
            ->where('subject_id', $service->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($clearLog);
        $clearContext = json_decode((string) $clearLog->context, true);
        $this->assertIsArray($clearContext);
        $this->assertSame('已清除人工状态覆盖', $clearContext['summary'] ?? null);
        $this->assertTrue((bool) ($clearContext['manual_status_cleared'] ?? false));

        // 清除后主控仍为 Active，下一次详情同步即可恢复为已开通。
        app(ServiceDetailService::class)->syncServiceFromRemote($fresh, [
            'id' => 88,
            'domainstatus' => 'active',
            'os' => 'Debian 12',
        ]);
        $synced = Service::query()->findOrFail($service->id);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $synced->status);
        $this->assertNull($synced->suspended_reason);
        $this->assertSame('Debian 12', (string) ($synced->provision_data['os'] ?? ''));
    }

    public function test_clear_manual_status_cannot_be_combined_with_status(): void
    {
        [$user, $service] = $this->serviceWithProvisionData();
        Sanctum::actingAs($this->createAdmin([AdminPermissions::USER_MANAGE]));

        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/meta', [
            'status' => ServiceStatus::SUSPENDED,
            'clear_manual_status' => true,
        ])->assertUnprocessable()->assertJsonPath('code', 42200);
        $this->assertSame(ServiceStatus::ACTIVE, (int) Service::query()->findOrFail($service->id)->status);
    }

    public function test_minimal_request_validation_rejects_unknown_status_before_service(): void
    {
        $this->expectException(ValidationException::class);
        $request = UpdateUserServiceMetaRequest::create('/', 'PUT', ['status' => 99]);
        $request->setContainer($this->app)->setRedirector($this->app['redirect']);
        $request->validateResolved();
    }
}
