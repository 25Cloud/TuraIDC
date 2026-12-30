<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Http\Resources\Service\V2\ServiceDetailResource;
use App\Jobs\ServiceConsoleSyncJob;
use App\Models\AdminUser;
use App\Models\Invoice;
use App\Models\OperationLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Provisioning\ServiceExpiryService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\System\OperationLogService;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\Contracts\UpstreamDriver;
use App\Services\Upstream\Contracts\UsesLocalRenewalBilling;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Services\User\AccountService;
use App\Support\AdminPermissions;
use App\Support\ManualServiceStatusOverride;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * 管理端免费加时：只延长本站计费的已开通实例，不变更状态和计费，不接受陈旧预览。
 */
class ServiceExpiryExtensionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo('2028-02-26 09:08:07');
    }

    public function test_admin_extends_active_local_service_with_full_audit_and_no_side_effects(): void
    {
        [$user, $service] = $this->makeService();
        $admin = $this->makeAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);
        $url = "/api/v2/admin/users/{$user->id}/services/{$service->id}";

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.service.actions.extend_expiry', true)
            ->assertJsonPath('data.service.expires_at', '2028-02-28 18:20:30');

        $originalProvision = (array) $service->provision_data;
        $originalLockedPricing = (array) $service->locked_pricing;
        $counts = $this->tradeCounts();

        $this->withHeader('X-Request-Id', 'expiry-audit-trace')->putJson($url.'/meta', [
            'extend_days' => 7,
            'expected_expires_at' => '2028-02-28 18:20:30',
            'reason' => '故障补偿',
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.service.expires_at', '2028-03-06 18:20:30')
            ->assertJsonPath('data.service.status', ServiceStatus::ACTIVE)
            ->assertJsonPath('data.service.actions.extend_expiry', true);

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame('2028-03-06 18:20:30', $fresh->expires_at->toDateTimeString());
        $this->assertSame(ServiceStatus::ACTIVE, (int) $fresh->status);
        $this->assertNull($fresh->suspended_reason);
        $this->assertSame(0, (int) $fresh->auto_renew);
        $this->assertSame('99.00', (string) $fresh->amount);
        $this->assertSame('monthly', $fresh->billing_cycle);
        $this->assertNull($fresh->order_id);
        $this->assertSame($originalProvision, (array) $fresh->provision_data);
        $this->assertEquals($originalLockedPricing, (array) $fresh->locked_pricing);
        $this->assertSame($counts, $this->tradeCounts());

        $log = DB::table('operation_logs')
            ->where('action', 'service.console.expiry.extend')
            ->where('subject_id', $service->id)
            ->first();
        $this->assertNotNull($log);
        $this->assertSame((int) $admin->id, (int) $log->user_id);
        $this->assertSame('admin', (string) $log->user_type);
        $detail = json_decode((string) $log->context, true);
        $this->assertSame('2028-02-28 18:20:30', $detail['previous_expires_at'] ?? null);
        $this->assertSame('2028-03-06 18:20:30', $detail['expires_at'] ?? null);
        $this->assertSame(7, $detail['extend_days'] ?? null);
        $this->assertSame('故障补偿', $detail['reason'] ?? null);
        $this->assertSame((string) $admin->username, $detail['actor_name'] ?? null);
        $this->assertSame('expiry-audit-trace', $detail['trace_id'] ?? null);
        $this->assertNotEmpty($log->ip_address);

        $logModel = OperationLog::query()->findOrFail((int) $log->id);
        $transformed = app(ServiceTransformService::class)
            ->transformServiceOperationLog($logModel);
        $this->assertSame('实例加时', $transformed['action_label'] ?? null);

        // 此前详情已读并缓存；加时后不刷新远端也应读到新日期。
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.service.expires_at', '2028-03-06 18:20:30');
        Queue::assertNotPushed(ServiceConsoleSyncJob::class);
        Http::assertNothingSent();
    }

    public function test_repeating_the_same_preview_adds_days_only_once(): void
    {
        [$user, $service] = $this->makeService();
        Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));
        $payload = [
            'extend_days' => 3,
            'expected_expires_at' => '2028-02-28 18:20:30',
        ];
        $url = "/api/v2/admin/users/{$user->id}/services/{$service->id}/meta";

        $this->putJson($url, $payload)->assertOk();
        $this->putJson($url, $payload)->assertUnprocessable()
            ->assertJsonPath('message', '到期时间已变化，请刷新后重新确认加时天数');

        $this->assertSame(
            '2028-03-02 18:20:30',
            Service::query()->findOrFail($service->id)->expires_at->toDateTimeString()
        );
        $this->assertSame(1, DB::table('operation_logs')
            ->where('action', 'service.console.expiry.extend')
            ->where('subject_id', $service->id)
            ->count());
    }

    public function test_route_requires_user_manage_and_scopes_service_to_path_user(): void
    {
        [$owner, $service] = $this->makeService();
        $other = $this->makeUser();
        $url = "/api/v2/admin/users/{$owner->id}/services/{$service->id}/meta";
        $payload = ['extend_days' => 1, 'expected_expires_at' => '2028-02-28 18:20:30'];

        $this->putJson($url, $payload)->assertUnauthorized();
        Sanctum::actingAs($this->makeAdmin([AdminPermissions::SERVICE_MANAGE, AdminPermissions::USER_DETAIL]));
        $this->putJson($url, $payload)->assertForbidden();
        $this->assertSame('2028-02-28 18:20:30', $service->fresh()->expires_at->toDateTimeString());

        Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));
        $this->putJson("/api/v2/admin/users/{$other->id}/services/{$service->id}/meta", $payload)
            ->assertNotFound();
        $this->assertSame('2028-02-28 18:20:30', $service->fresh()->expires_at->toDateTimeString());
        $this->assertSame(0, DB::table('operation_logs')
            ->where('action', 'service.console.expiry.extend')
            ->where('subject_id', $service->id)
            ->count());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidExtensionPayloads(): array
    {
        $expected = ['expected_expires_at' => '2028-02-28 18:20:30'];

        return [
            '缺少天数' => [$expected],
            '缺少到期时间' => [['extend_days' => 1]],
            '天数为零' => [['extend_days' => 0] + $expected],
            '天数为负' => [['extend_days' => -1] + $expected],
            '天数为布尔' => [['extend_days' => true] + $expected],
            '天数为小数' => [['extend_days' => 1.5] + $expected],
            '天数为字符串' => [['extend_days' => '7'] + $expected],
            '天数超限' => [['extend_days' => 3651] + $expected],
            '日期格式错误' => [['extend_days' => 1, 'expected_expires_at' => '2028-02-28']],
            '原因非字符串' => [['extend_days' => 1, 'reason' => ['x']] + $expected],
            '原因超长' => [['extend_days' => 1, 'reason' => str_repeat('长', 201)] + $expected],
            '混传状态' => [['status' => ServiceStatus::SUSPENDED, 'extend_days' => 1] + $expected],
            '混传金额' => [['amount' => 1, 'extend_days' => 1] + $expected],
            '混传清定价' => [['clear_locked_pricing' => true, 'extend_days' => 1] + $expected],
            '混传清人工状态' => [['clear_manual_status' => true, 'extend_days' => 1] + $expected],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('invalidExtensionPayloads')]
    public function test_invalid_extension_payload_is_rejected_without_writes(array $body): void
    {
        [$user, $service] = $this->makeService();
        Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));

        $this->putJson("/api/v2/admin/users/{$user->id}/services/{$service->id}/meta", $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 42200);

        $this->assertSame(
            '2028-02-28 18:20:30',
            Service::query()->findOrFail($service->id)->expires_at->toDateTimeString()
        );
        $this->assertSame(0, DB::table('operation_logs')
            ->where('action', 'service.console.expiry.extend')
            ->where('subject_id', $service->id)
            ->count());
    }

    public function test_reason_alone_is_ignored_by_normal_meta_update(): void
    {
        [$user, $service] = $this->makeService();
        Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));

        $this->putJson("/api/v2/admin/users/{$user->id}/services/{$service->id}/meta", [
            'status' => ServiceStatus::SUSPENDED,
            'reason' => '普通业务说明不应触发加时',
        ])->assertOk()
            ->assertJsonPath('data.service.status', ServiceStatus::SUSPENDED)
            ->assertJsonPath('data.service.expires_at', '2028-02-28 18:20:30');

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame('2028-02-28 18:20:30', $fresh->expires_at->toDateTimeString());
        $this->assertSame(0, DB::table('operation_logs')
            ->where('action', 'service.console.expiry.extend')
            ->where('subject_id', $service->id)
            ->count());
        $this->assertSame(1, DB::table('operation_logs')
            ->where('action', 'service.console.meta.update')
            ->where('subject_id', $service->id)
            ->count());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function nonActiveStatuses(): array
    {
        return [
            '待开通' => [ServiceStatus::PENDING],
            '暂停' => [ServiceStatus::SUSPENDED],
            '已过期状态' => [ServiceStatus::EXPIRED],
            '已取消' => [ServiceStatus::CANCELLED],
        ];
    }

    #[DataProvider('nonActiveStatuses')]
    public function test_non_active_status_is_rejected(int $status): void
    {
        [$user, $service] = $this->makeService([
            'status' => $status,
            'suspended_reason' => $status === ServiceStatus::SUSPENDED ? '管理员手动暂停' : null,
        ]);
        Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));

        $this->putJson("/api/v2/admin/users/{$user->id}/services/{$service->id}/meta", [
            'extend_days' => 1,
            'expected_expires_at' => '2028-02-28 18:20:30',
        ])->assertUnprocessable()
            ->assertJsonPath('message', '仅已开通且未到期的实例可以免费加时');

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame($status, (int) $fresh->status);
        $this->assertSame('2028-02-28 18:20:30', $fresh->expires_at->toDateTimeString());
    }

    public function test_trial_no_expiry_expired_auto_renew_and_inflight_services_are_rejected(): void
    {
        $cases = [
            [['billing_cycle' => 'ontrial'], '2028-02-28 18:20:30', '试用实例不支持免费加时'],
            [['expires_at' => null], null, '当前实例没有到期时间，不支持免费加时'],
            [['expires_at' => '2028-02-26 09:00:00'], '2028-02-26 09:00:00', '仅已开通且未到期的实例可以免费加时'],
            [['auto_renew' => 1], '2028-02-28 18:20:30', '请先关闭自动续费后再加时'],
            [['provision_data' => ['source_type' => 'local', 'renew_inflight' => ['status' => 'pending_submit']]], '2028-02-28 18:20:30', '实例有处理中的续费或升级，请稍后再试'],
            [['provision_data' => ['source_type' => 'local', 'upgrade_inflight' => ['order_id' => 1]]], '2028-02-28 18:20:30', '实例有处理中的续费或升级，请稍后再试'],
            [['provision_data' => ['source_type' => 'local', 'direct_upgrade_pending' => true]], '2028-02-28 18:20:30', '实例有处理中的续费或升级，请稍后再试'],
        ];

        foreach ($cases as [$overrides, $expectedExpiry, $message]) {
            [$user, $service] = $this->makeService($overrides);
            Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));

            $this->putJson("/api/v2/admin/users/{$user->id}/services/{$service->id}/meta", [
                'extend_days' => 1,
                'expected_expires_at' => '2028-02-28 18:20:30',
            ])->assertUnprocessable()->assertJsonPath('message', $message);

            $fresh = Service::query()->findOrFail($service->id);
            $this->assertSame(
                $expectedExpiry,
                $fresh->expires_at?->toDateTimeString(),
                $message
            );
        }
    }

    public function test_paid_processing_renewal_or_upgrade_order_blocks_extension(): void
    {
        foreach ([[OrderType::RENEW, OrderStatus::PAID], [OrderType::UPGRADE, OrderStatus::PROCESSING]] as [$type, $status]) {
            [$user, $service] = $this->makeService();
            Order::query()->create([
                'order_no' => Order::generateOrderNo(),
                'user_id' => (int) $user->id,
                'product_id' => (int) $service->product_id,
                'service_id' => (int) $service->id,
                'type' => $type,
                'amount' => '99.00',
                'billing_cycle' => 'monthly',
                'status' => $status,
            ]);
            Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));

            $this->putJson("/api/v2/admin/users/{$user->id}/services/{$service->id}/meta", [
                'extend_days' => 1,
                'expected_expires_at' => '2028-02-28 18:20:30',
            ])->assertUnprocessable()
                ->assertJsonPath('message', '实例有处理中的续费或升级，请稍后再试');
        }

        [$user, $service] = $this->makeService();
        Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $service->product_id,
            'service_id' => (int) $service->id,
            'type' => OrderType::RENEW,
            'amount' => '99.00',
            'paid_amount' => '99.00',
            'billing_cycle' => 'monthly',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
            'config_snapshot' => ['fulfillment_pending' => true],
        ]);
        Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));
        $this->putJson("/api/v2/admin/users/{$user->id}/services/{$service->id}/meta", [
            'extend_days' => 1,
            'expected_expires_at' => '2028-02-28 18:20:30',
        ])->assertUnprocessable();
    }

    public function test_completed_order_does_not_block_extension(): void
    {
        [$user, $service] = $this->makeService();
        Order::query()->create([
            'order_no' => Order::generateOrderNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $service->product_id,
            'service_id' => (int) $service->id,
            'type' => OrderType::RENEW,
            'amount' => '99.00',
            'billing_cycle' => 'monthly',
            'status' => OrderStatus::COMPLETED,
        ]);
        Sanctum::actingAs($this->makeAdmin([AdminPermissions::USER_MANAGE]));

        $this->putJson("/api/v2/admin/users/{$user->id}/services/{$service->id}/meta", [
            'extend_days' => 1,
            'expected_expires_at' => '2028-02-28 18:20:30',
        ])->assertOk();
    }

    public function test_upstream_renewable_drivers_are_rejected_while_explicit_local_billing_is_allowed(): void
    {
        foreach ([
            [[ProvidesRenewal::class], '77', false, '当前实例的到期时间由上游管理，不支持免费加时'],
            [[], '77', false, '当前实例的到期时间由上游管理，不支持免费加时'],
            [[UsesLocalRenewalBilling::class], '77', true, null],
            [[UsesLocalRenewalBilling::class], 'abc', false, '当前实例的到期时间由上游管理，不支持免费加时'],
        ] as [$capabilities, $hostId, $allowed, $message]) {
            [$user, $service] = $this->makeService([
                'provision_data' => ['source_type' => 'upstream', 'upstream_host_id' => $hostId],
            ]);
            $this->bindProvider($capabilities, $hostId);
            $expiry = app(ServiceExpiryService::class);

            $this->assertSame($allowed, $expiry->canExtend($service), $message ?? '应允许');
            if ($allowed) {
                $updated = $expiry->extend(
                    $user,
                    (int) $service->id,
                    7,
                    '2028-02-28 18:20:30',
                    null,
                    ['operator_id' => 9, 'operator_name' => '测试管理员']
                );
                $this->assertSame('2028-03-06 18:20:30', $updated->expires_at->toDateTimeString());
            } else {
                try {
                    $expiry->extend($user, (int) $service->id, 7, '2028-02-28 18:20:30');
                    $this->fail('不应允许上游续费驱动加时');
                } catch (BusinessException $exception) {
                    $this->assertSame($message, $exception->getMessage());
                }
            }
        }
    }

    public function test_mofang_cloud_manifest_explicitly_declares_local_billing(): void
    {
        $config = require base_path('plugins/servers/mofang_cloud/config.php');
        $this->assertContains(UsesLocalRenewalBilling::class, $config['info']['capabilities']);
    }

    public function test_expiry_calculation_preserves_time_and_rejects_2038_overflow(): void
    {
        [$user, $service] = $this->makeService([
            'expires_at' => '2028-02-28 18:20:30',
        ]);
        $expiry = app(ServiceExpiryService::class);

        $updated = $expiry->extend($user, (int) $service->id, 1, '2028-02-28 18:20:30');
        $this->assertSame('2028-02-29 18:20:30', $updated->expires_at->toDateTimeString());

        [$user2, $service2] = $this->makeService([
            'expires_at' => '2038-01-19 11:14:07',
            'auto_renew' => 0,
        ]);
        $before = DB::table('operation_logs')->where('subject_id', $service2->id)->count();
        try {
            app(ServiceExpiryService::class)->extend($user2, (int) $service2->id, 1, '2038-01-19 11:14:07');
            $this->fail('超过 MySQL TIMESTAMP 上限必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('新到期时间超出系统支持范围，请减少加时天数', $exception->getMessage());
            $this->assertSame('2038-01-19 11:14:07', $service2->fresh()->expires_at->toDateTimeString());
            $this->assertSame($before, DB::table('operation_logs')->where('subject_id', $service2->id)->count());
        }
    }

    public function test_audit_failure_rolls_back_expiry_change(): void
    {
        [$user, $service] = $this->makeService();
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLogOrFail')->once()->andThrow(new RuntimeException('audit store down'));
        $this->app->instance(OperationLogService::class, $logs);

        try {
            app(ServiceExpiryService::class)->extend(
                $user,
                (int) $service->id,
                7,
                '2028-02-28 18:20:30',
                '故障补偿',
                ['operator_id' => 9, 'operator_name' => '测试管理员']
            );
            $this->fail('审计失败必须向上抛出并回滚');
        } catch (RuntimeException $exception) {
            $this->assertSame('audit store down', $exception->getMessage());
        }

        $this->assertSame('2028-02-28 18:20:30', Service::query()->findOrFail($service->id)->expires_at->toDateTimeString());
        $this->assertSame(0, DB::table('operation_logs')
            ->where('action', 'service.console.expiry.extend')
            ->where('subject_id', $service->id)
            ->count());
    }

    public function test_expiry_can_be_extended_twice_with_fresh_preview_and_same_user_only(): void
    {
        [$user, $service] = $this->makeService();
        $expiry = app(ServiceExpiryService::class);
        $expiry->extend($user, (int) $service->id, 2, '2028-02-28 18:20:30');
        $expiry->extend($user, (int) $service->id, 3, '2028-03-01 18:20:30');
        $this->assertSame('2028-03-04 18:20:30', $service->fresh()->expires_at->toDateTimeString());

        try {
            $expiry->extend($this->makeUser(), (int) $service->id, 1, '2028-03-04 18:20:30');
            $this->fail('不同用户不得加时归属用户的服务');
        } catch (ModelNotFoundException) {
            $this->assertSame('2028-03-04 18:20:30', $service->fresh()->expires_at->toDateTimeString());
        }
    }

    public function test_extension_then_local_renewal_uses_latest_expiry(): void
    {
        [$user, $service] = $this->makeService();
        $invoice = $this->paidRenewInvoice($user, $service);
        app(ServiceExpiryService::class)->extend($user, (int) $service->id, 7, '2028-02-28 18:20:30');

        $result = app(ServiceRenewService::class)->processPaidRenewInvoice($invoice);
        $this->assertNotNull($result);
        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame('2028-04-06 18:20:30', $fresh->expires_at->toDateTimeString());
        $this->assertSame('local_invoice', (string) ($fresh->provision_data['last_renew_source'] ?? ''));
        $this->assertSame(1, DB::table('operation_logs')
            ->where('action', 'service.console.expiry.extend')
            ->where('subject_id', $service->id)
            ->count());
    }

    public function test_stale_local_renewal_finish_uses_locked_latest_expiry(): void
    {
        [$user, $service] = $this->makeService();
        $invoice = $this->paidRenewInvoice($user, $service);
        $staleService = Service::query()->findOrFail($service->id);

        app(ServiceExpiryService::class)->extend($user, (int) $service->id, 7, '2028-02-28 18:20:30');

        $renewal = app(ServiceRenewService::class);
        (new ReflectionMethod($renewal, 'completeLocalRenewByInvoice'))
            ->invoke($renewal, $staleService, $invoice, 'monthly');

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame('2028-04-06 18:20:30', $fresh->expires_at->toDateTimeString());
        $this->assertSame(1, (int) DB::table('operation_logs')
            ->where('action', 'service.console.expiry.extend')
            ->where('subject_id', $service->id)
            ->count());
    }

    public function test_renewal_first_makes_old_extension_preview_fail(): void
    {
        [$user, $service] = $this->makeService();
        $invoice = $this->paidRenewInvoice($user, $service);
        app(ServiceRenewService::class)->processPaidRenewInvoice($invoice);
        $this->assertSame('2028-03-28 18:20:30', $service->fresh()->expires_at->toDateTimeString());

        try {
            app(ServiceExpiryService::class)->extend($user, (int) $service->id, 7, '2028-02-28 18:20:30');
            $this->fail('续费后的陈旧加时需要重新确认');
        } catch (BusinessException $exception) {
            $this->assertSame('到期时间已变化，请刷新后重新确认加时天数', $exception->getMessage());
        }
        $this->assertSame('2028-03-28 18:20:30', $service->fresh()->expires_at->toDateTimeString());
    }

    public function test_stale_detail_sync_and_status_sync_do_not_shorten_manual_extension(): void
    {
        [$user, $service] = $this->makeService();
        $staleForDetail = Service::query()->findOrFail($service->id);
        $staleForStatus = Service::query()->findOrFail($service->id);
        $oldTimestamp = $service->expires_at->timestamp;
        app(ServiceExpiryService::class)->extend($user, (int) $service->id, 7, '2028-02-28 18:20:30');

        $host = ['id' => 88, 'domainstatus' => 'active', 'nextduedate' => $oldTimestamp, 'os' => 'Debian 12'];
        app(ServiceDetailService::class)->syncServiceFromRemote($staleForDetail, $host);
        $this->assertSame('2028-03-06 18:20:30', $service->fresh()->expires_at->toDateTimeString());

        $staleForStatus = Service::query()->findOrFail($service->id);
        // 再次模拟：读对象在加时前已经拿到旧日期，写入时却落到已延长的新行。
        DB::table('services')->where('id', $service->id)->update(['expires_at' => '2028-03-10 18:20:30']);
        (new ReflectionMethod(ServiceStatusSyncService::class, 'syncServiceSnapshot'))
            ->invoke(app(ServiceStatusSyncService::class), $staleForStatus, $host);
        $this->assertSame('2028-03-10 18:20:30', $service->fresh()->expires_at->toDateTimeString());
        $this->assertSame('Debian 12', (string) ($service->fresh()->provision_data['os'] ?? ''));

        // 上游明确给出更晚日期时仍允许前移。
        $staleForStatus = Service::query()->findOrFail($service->id);
        $newerTimestamp = $service->fresh()->expires_at->copy()->addDays(20)->timestamp;
        (new ReflectionMethod(ServiceStatusSyncService::class, 'syncServiceSnapshot'))
            ->invoke(app(ServiceStatusSyncService::class), $staleForStatus, array_merge($host, ['nextduedate' => $newerTimestamp]));
        $this->assertSame(
            now()->setTimestamp($newerTimestamp)->toDateTimeString(),
            $service->fresh()->expires_at->toDateTimeString()
        );
    }

    public function test_stale_detail_sync_preserves_concurrent_connection_manual_state_renewal_marker_and_balance(): void
    {
        [$user, $service] = $this->makeService([
            'provision_data' => [
                'source_type' => 'local',
                'connection_cached_hostname' => 'old.example.test',
                'connection_secret' => Crypt::encryptString(json_encode([
                    'hostname' => 'old.example.test',
                    'username' => 'root',
                    'password' => 'old-pass',
                    'port' => 22,
                    'internal_ip' => '',
                ])),
                'connection_cached_at' => '2028-02-01 00:00:00',
            ],
        ]);
        $stale = Service::query()->findOrFail($service->id);
        $concurrent = $this->applyConcurrentServiceState($user, $service);
        $newExpiry = now()->addDays(30)->startOfSecond();

        app(ServiceDetailService::class)->syncServiceFromRemote($stale, [
            'domainstatus' => 'active',
            'os' => 'Debian 12',
            'nextduedate' => $newExpiry->timestamp,
        ]);

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame('2028-03-27 09:08:07', $fresh->expires_at->toDateTimeString());
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $fresh->status);
        $this->assertSame(ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON, $fresh->suspended_reason);
        $this->assertEquals($concurrent['marker'], $fresh->provision_data[ManualServiceStatusOverride::KEY] ?? null);
        $this->assertEquals($concurrent['renew_inflight'], $fresh->provision_data['renew_inflight'] ?? null);
        $this->assertSame('Debian 12', (string) ($fresh->provision_data['os'] ?? ''));

        $connection = json_decode(Crypt::decryptString((string) $fresh->provision_data['connection_secret']), true);
        $this->assertSame('concurrent-pass', $connection['password'] ?? null);
        $this->assertSame('concurrent.example.test', $connection['hostname'] ?? null);
        $this->assertSame('321.50', (string) $user->fresh()->balance);
    }

    public function test_stale_periodic_status_sync_preserves_concurrent_connection_manual_state_renewal_marker_and_balance(): void
    {
        [$user, $service] = $this->makeService([
            'provision_data' => [
                'source_type' => 'local',
                'connection_cached_hostname' => 'old.example.test',
                'connection_secret' => Crypt::encryptString(json_encode([
                    'hostname' => 'old.example.test',
                    'username' => 'root',
                    'password' => 'old-pass',
                    'port' => 22,
                    'internal_ip' => '',
                ])),
                'connection_cached_at' => '2028-02-01 00:00:00',
            ],
        ]);
        $stale = Service::query()->findOrFail($service->id);
        $concurrent = $this->applyConcurrentServiceState($user, $service);
        $newExpiry = now()->addDays(30)->startOfSecond();

        (new ReflectionMethod(ServiceStatusSyncService::class, 'syncServiceSnapshot'))
            ->invoke(app(ServiceStatusSyncService::class), $stale, [
                'domainstatus' => 'active',
                'os' => 'Rocky 9',
                'nextduedate' => $newExpiry->timestamp,
            ], ['status' => 'on', 'des' => '运行中'], null);

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame('2028-03-27 09:08:07', $fresh->expires_at->toDateTimeString());
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $fresh->status);
        $this->assertSame(ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON, $fresh->suspended_reason);
        $this->assertEquals($concurrent['marker'], $fresh->provision_data[ManualServiceStatusOverride::KEY] ?? null);
        $this->assertEquals($concurrent['renew_inflight'], $fresh->provision_data['renew_inflight'] ?? null);
        $this->assertSame('Rocky 9', (string) ($fresh->provision_data['os'] ?? ''));

        $connection = json_decode(Crypt::decryptString((string) $fresh->provision_data['connection_secret']), true);
        $this->assertSame('concurrent-pass', $connection['password'] ?? null);
        $this->assertSame('concurrent.example.test', $connection['hostname'] ?? null);
        $this->assertSame('321.50', (string) $user->fresh()->balance);
    }

    public function test_stale_local_renewal_finalize_merges_only_renewal_fields_into_locked_latest_row(): void
    {
        [$user, $service] = $this->makeService([
            'provision_data' => [
                'source_type' => 'local',
                'connection_cached_hostname' => 'old.example.test',
                'connection_secret' => Crypt::encryptString(json_encode([
                    'hostname' => 'old.example.test',
                    'username' => 'root',
                    'password' => 'old-pass',
                    'port' => 22,
                    'internal_ip' => '',
                ])),
                'connection_cached_at' => '2028-02-01 00:00:00',
                'initiative_renew' => 0,
                'upstream_invoice_id' => 5001,
            ],
        ]);
        $invoice = $this->paidRenewInvoice($user, $service);
        $stale = Service::query()->findOrFail($service->id);

        $current = Service::query()->findOrFail($service->id);
        $provisionData = $current->provision_data;
        $provisionData['connection_cached_hostname'] = 'concurrent.example.test';
        $provisionData['connection_secret'] = Crypt::encryptString(json_encode([
            'hostname' => 'concurrent.example.test',
            'username' => 'root',
            'password' => 'concurrent-pass',
            'port' => 2222,
            'internal_ip' => '10.0.0.9',
        ]));
        $provisionData['connection_cached_at'] = '2028-02-25 12:00:00';
        $provisionData['last_renew_attempt_at'] = '2028-02-25 11:59:00';
        $provisionData['renew_recovery_context'] = ['concurrent' => true];
        $provisionData['renew_inflight'] = [
            'invoice_id' => 777,
            'status' => 'submitted',
            'started_at' => '2028-02-25 11:59:00',
        ];
        $provisionData['upstream_invoice_id'] = 9001;
        $provisionData['initiative_renew'] = 1;
        $provisionData[self::manualMarkerKey()] = [
            'status' => ServiceStatus::SUSPENDED,
            'suspended_reason' => ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON,
            'set_at' => '2028-02-25 11:58:00',
            'actor_type' => 'admin',
            'actor_user_id' => 9,
            'actor_name' => '并发管理员',
            'trace_id' => 'race-manual',
        ];
        $current->forceFill([
            'expires_at' => '2028-03-10 18:20:30',
            'status' => ServiceStatus::SUSPENDED,
            'suspended_reason' => ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON,
            'auto_renew' => 1,
            'provision_data' => $provisionData,
        ])->save();
        $marker = $provisionData[self::manualMarkerKey()];
        app(AccountService::class)->setCashBalance($user, '321.50');
        $user->refresh();

        $renewal = app(ServiceRenewService::class);
        (new ReflectionMethod($renewal, 'completeLocalRenewByInvoice'))
            ->invoke($renewal, $stale, $invoice, 'monthly');

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame('2028-04-10 18:20:30', $fresh->expires_at->toDateTimeString());
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $fresh->status);
        $this->assertSame(ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON, $fresh->suspended_reason);
        $this->assertEquals($marker, $fresh->provision_data[self::manualMarkerKey()] ?? null);
        $this->assertSame(1, (int) $fresh->auto_renew);
        $this->assertSame(1, $fresh->provision_data['initiative_renew'] ?? null);
        $this->assertSame('2028-02-25 11:59:00', $fresh->provision_data['last_renew_attempt_at'] ?? null);
        $this->assertSame(['concurrent' => true], $fresh->provision_data['renew_recovery_context'] ?? null);
        $this->assertSame(777, $fresh->provision_data['renew_inflight']['invoice_id'] ?? null);
        $this->assertSame(9001, $fresh->provision_data['upstream_invoice_id'] ?? null);
        $this->assertSame((int) $invoice->id, $fresh->provision_data['last_renew_invoice_id'] ?? null);
        $this->assertSame('local_invoice', $fresh->provision_data['last_renew_source'] ?? null);
        $this->assertSame('succeeded', $fresh->provision_data['renew_fulfillment_status'] ?? null);

        $connection = json_decode(Crypt::decryptString((string) $fresh->provision_data['connection_secret']), true);
        $this->assertSame('concurrent-pass', $connection['password'] ?? null);
        $this->assertSame('concurrent.example.test', $connection['hostname'] ?? null);
        $this->assertSame(2222, $connection['port'] ?? null);
        $this->assertSame('321.50', (string) $user->fresh()->balance);
        Http::assertNothingSent();
    }

    public function test_local_self_billed_expiry_keeps_later_local_date_while_upstream_billed_accepts_earlier_correction(): void
    {
        $selfBilledProvision = [
            'provider_key' => 'mofang_cloud_api',
            'source_type' => 'upstream',
            'upstream_host_id' => '88',
        ];
        $this->bindProvider([UsesLocalRenewalBilling::class], '88');
        [, $local] = $this->makeService([
            'provision_data' => $selfBilledProvision,
            'expires_at' => '2028-03-10 18:20:30',
        ]);
        $olderTimestamp = $local->expires_at->copy()->subDays(9)->timestamp;
        $olderDue = '2028-03-01 18:20:30';
        $transform = app(ServiceTransformService::class);
        $statusSync = app(ServiceStatusSyncService::class);
        $resolveExpiry = new ReflectionMethod(ServiceStatusSyncService::class, 'resolveExpiry');

        $this->assertSame(
            '2028-03-10 18:20:30',
            $transform->resolveExpiry(['nextduedate' => $olderTimestamp], $local)?->toDateTimeString()
        );
        $this->assertSame(
            '2028-03-10 18:20:30',
            $resolveExpiry->invoke($statusSync, ['nextduedate' => $olderTimestamp], $local)?->toDateTimeString()
        );

        [, $autoRenewOn] = $this->makeService([
            'provision_data' => $selfBilledProvision,
            'expires_at' => '2028-03-10 18:20:30',
            'auto_renew' => 1,
        ]);
        $this->assertSame(
            $olderDue,
            $transform->resolveExpiry(['nextduedate' => $olderTimestamp], $autoRenewOn)?->toDateTimeString()
        );

        $this->bindProvider([ProvidesRenewal::class], '88');
        [, $upstreamBilled] = $this->makeService([
            'provision_data' => $selfBilledProvision,
            'expires_at' => '2028-03-10 18:20:30',
        ]);
        $transform = app(ServiceTransformService::class);
        $statusSync = app(ServiceStatusSyncService::class);
        $resolveExpiry = new ReflectionMethod(ServiceStatusSyncService::class, 'resolveExpiry');
        $this->assertSame(
            $olderDue,
            $transform->resolveExpiry(['nextduedate' => $olderTimestamp], $upstreamBilled)?->toDateTimeString()
        );
        $this->assertSame(
            $olderDue,
            $resolveExpiry->invoke($statusSync, ['nextduedate' => $olderTimestamp], $upstreamBilled)?->toDateTimeString()
        );
    }

    public function test_client_detail_does_not_receive_extend_expiry_action(): void
    {
        [$user, $service] = $this->makeService();
        $detail = app(ClientServiceConsoleService::class)->getBaseDetailForUser($user, (int) $service->id);

        $admin = (new ServiceDetailResource($detail))->resolve(Request::create(
            "/api/v2/admin/users/{$user->id}/services/{$service->id}",
            'GET'
        ));
        $client = (new ServiceDetailResource($detail))->resolve(Request::create(
            "/api/v2/client/services/{$service->id}",
            'GET'
        ));

        $this->assertArrayHasKey('extend_expiry', $admin['actions']);
        $this->assertArrayNotHasKey('extend_expiry', $client['actions']);
    }

    /**
     * @return array{marker: array<string, mixed>, renew_inflight: array<string, mixed>}
     */
    private function applyConcurrentServiceState(User $user, Service $service): array
    {
        $current = Service::query()->findOrFail($service->id);
        $provisionData = $current->provision_data;
        $provisionData['connection_cached_hostname'] = 'concurrent.example.test';
        $provisionData['connection_secret'] = Crypt::encryptString(json_encode([
            'hostname' => 'concurrent.example.test',
            'username' => 'root',
            'password' => 'concurrent-pass',
            'port' => 22,
            'internal_ip' => '',
        ]));
        $provisionData['connection_cached_at'] = '2028-02-25 12:00:00';
        $provisionData['renew_inflight'] = [
            'invoice_id' => 777,
            'status' => 'submitted',
            'started_at' => '2028-02-25 11:59:00',
        ];
        $provisionData = ManualServiceStatusOverride::set(
            $provisionData,
            ServiceStatus::SUSPENDED,
            ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON,
            ['operator_id' => 9, 'operator_name' => '并发管理员', 'trace_id' => 'race-manual']
        );
        $current->forceFill([
            'status' => ServiceStatus::SUSPENDED,
            'suspended_reason' => ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON,
            'provision_data' => $provisionData,
        ])->save();
        app(AccountService::class)->setCashBalance($user, '321.50');
        $user->refresh();

        return [
            'marker' => $provisionData[ManualServiceStatusOverride::KEY],
            'renew_inflight' => $provisionData['renew_inflight'],
        ];
    }

    private static function manualMarkerKey(): string
    {
        return ManualServiceStatusOverride::KEY;
    }

    private function bindProvider(array $capabilities, string $hostId): void
    {
        $driver = new class($capabilities) implements UpstreamDriver
        {
            public function __construct(private array $capabilities) {}

            public function key(): string
            {
                return 'expiry-test';
            }

            public function label(): string
            {
                return 'Expiry Test';
            }

            public function capabilities(): array
            {
                return $this->capabilities;
            }

            public function supports(string $capability): bool
            {
                return in_array($capability, $this->capabilities, true);
            }

            public function resolve(string $capability): ?object
            {
                return null;
            }
        };
        $bindingResolver = Mockery::mock(PluginBindingResolver::class);
        $bindingResolver->shouldReceive('providerKeyForService')->andReturn('expiry-test');
        $bindingResolver->shouldReceive('upstreamServiceIdForService')->andReturn($hostId);
        $providerResolver = new ProviderResolver(new ProviderRegistry([$driver]), $bindingResolver);
        $this->app->instance(ProviderResolver::class, $providerResolver);
        $this->app->instance(PluginBindingResolver::class, $bindingResolver);
    }

    private function paidRenewInvoice(User $user, Service $service): Invoice
    {
        return Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $service->product_id,
            'service_id' => (int) $service->id,
            'type' => OrderType::RENEW,
            'amount' => '99.00',
            'paid_amount' => '99.00',
            'billing_cycle' => 'monthly',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function tradeCounts(): array
    {
        return [
            'orders' => DB::table('orders')->count(),
            'invoices' => DB::table('invoices')->count(),
            'payments' => DB::table('payments')->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: User, 1: Service}
     */
    private function makeService(array $overrides = []): array
    {
        $user = $this->makeUser();
        $suffix = bin2hex(random_bytes(4));
        $product = Product::query()->create([
            'name' => 'Expiry Product '.$suffix,
            'product_type' => 'cloud_host',
            'pricing' => ['monthly' => '99.00', 'quarterly' => '297.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $service = Service::query()->create(array_merge([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Expiry Service '.$suffix,
            'domain' => 'expiry-'.$suffix.'.example.test',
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
            'provision_data' => ['source_type' => 'local'],
            'expires_at' => '2028-02-28 18:20:30',
            'auto_renew' => 0,
        ], $overrides));

        return [$user, $service];
    }

    private function makeUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create([
            'email' => 'expiry-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => 'Expiry User '.$suffix,
            'status' => 1,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'expiry-admin-'.$suffix,
            'label' => 'Expiry Admin',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'expiry-admin-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Expiry Admin',
            'email' => 'expiry-admin-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }
}
