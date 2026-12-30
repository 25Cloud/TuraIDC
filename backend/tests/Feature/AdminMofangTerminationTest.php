<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Upstream\ProviderKey;
use App\Services\User\UserService;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use App\Support\AdminPermissions;
use App\Support\ManualServiceStatusOverride;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiMode;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudClientFactory;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudCredentials;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudCredentialsResolver;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\MofangCloudAdapter;

/**
 * 管理端回收魔方云实例：只读重试、只读复查、不重发回收指令、未确认 pending、成功后本地取消与下游推送。
 */
class AdminMofangTerminationTest extends TestCase
{
    private const BASE = 'https://cloud.test';

    private const HOST_ID = 88;

    private const TOKEN = 'legacy-termination-token';

    /** @var list<int> */
    private array $serviceIds = [];

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $productIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        app(PluginFileLoader::class)->ensureLoaded(app(PluginScanner::class)->requireManifest('upstream', 'mofang_cloud'));
        Cache::flush();
        Http::preventStrayRequests();
        Queue::fake();
        Sleep::fake();

        $credentials = new CloudCredentials(
            supplierId: 1,
            baseUrl: self::BASE,
            account: 'u',
            secret: 'p',
            mode: CloudApiMode::Legacy,
        );
        Cache::put($credentials->tokenCacheKey(), self::TOKEN, 3600);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->serviceIds !== []) {
                DB::table('operation_logs')
                    ->where('subject_id', $this->serviceIds)
                    ->whereIn('action', ['service.console.terminate'])
                    ->delete();
                DB::table('activity_logs')
                    ->where('subject_type', 'service')
                    ->whereIn('subject_id', $this->serviceIds)
                    ->where('action', 'service.console.terminate')
                    ->delete();
                DB::table('service_upstream_bindings')->whereIn('service_id', $this->serviceIds)->delete();
                DB::table('service_runtime_snapshots')->whereIn('service_id', $this->serviceIds)->delete();
                DB::table('service_connection_snapshots')->whereIn('service_id', $this->serviceIds)->delete();
                DB::table('services')->whereIn('id', $this->serviceIds)->delete();
            }
            if ($this->productIds !== []) {
                DB::table('products')->whereIn('id', $this->productIds)->delete();
            }
            if ($this->userIds !== []) {
                DB::table('users')->whereIn('id', $this->userIds)->delete();
            }
        } catch (\Throwable) {
            // 清理失败不影响测试结论，测试库使用唯一标识避免串扰。
        }
        Cache::flush();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $provisionOverrides
     * @return array{0: User, 1: Service}
     */
    private function context(array $provisionOverrides = []): array
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'termination-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => 'Termination '.$suffix,
            'status' => 1,
        ]);
        $this->userIds[] = (int) $user->id;

        $product = Product::query()->create([
            'name' => 'Termination Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '99.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Termination Instance '.$suffix,
            'domain' => 'termination-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '99.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => array_replace([
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'source_type' => 'upstream',
                'supplier_id' => 1,
                'upstream_product_id' => 701,
                'upstream_host_id' => self::HOST_ID,
                'upstream_status' => 'on',
                'runtime_status' => 'on',
                'runtime_description' => '运行中',
                'custom_hostname' => 'termination-'.$suffix.'.example.test',
                'last_synced_at' => '2026-12-01 10:00:00',
            ], $provisionOverrides),
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);
        $this->serviceIds[] = (int) $service->id;

        $bindings = new AdminTerminationTestBindings(self::BASE);
        $this->app->instance(PluginBindingResolver::class, $bindings);
        $adapter = new MofangCloudAdapter(new CloudClientFactory(new CloudCredentialsResolver($bindings)));
        $realDetail = app(ServiceDetailService::class);
        $supplier = (new Supplier)->forceFill(['id' => 1]);
        $this->app->instance(
            ServiceDetailService::class,
            new AdminTerminationTestDetailService($realDetail, $adapter, $supplier, self::HOST_ID)
        );

        return [$user, $service];
    }

    /**
     * @param  list<array<string, mixed>|null>  $responses
     */
    private function fakeCloudResponses(array $responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $response) {
            $response === null ? $sequence->pushFailedConnection() : $sequence->push($response);
        }
        Http::fake([self::BASE.'/v1/clouds/'.self::HOST_ID => $sequence]);
    }

    /**
     * @return list<string>
     */
    private function cloudMethods(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/v1/clouds/'.self::HOST_ID))
            ->map(fn (array $pair): string => $pair[0]->method())
            ->values()
            ->all();
    }

    /**
     * @return array<string, array{0: list<array<string, mixed>|null>, 1: list<string>, 2: string|null}>
     */
    public static function terminationResponses(): array
    {
        $active = ['id' => self::HOST_ID, 'status' => 'on'];
        $deleted = ['id' => self::HOST_ID, 'status' => 'deleted'];
        $accepted = ['status' => 'success'];

        return [
            '回收前只读重试后恢复' => [[null, $active, $accepted, $deleted], ['GET', 'GET', 'DELETE', 'GET'], null],
            '回收前持续超时' => [[null, null], ['GET', 'GET'], '未发送回收指令'],
            '已回收' => [[$deleted], ['GET'], null],
            '回执丢失但已回收' => [[$active, null, $deleted], ['GET', 'DELETE', 'GET'], null],
            '回执丢失且仍未回收' => [[$active, null, $active], ['GET', 'DELETE', 'GET'], '勿重复提交'],
            '回收后只读重试成功' => [[$active, $accepted, null, $deleted], ['GET', 'DELETE', 'GET', 'GET'], null],
            '回收后持续超时' => [[$active, $accepted, null, null], ['GET', 'DELETE', 'GET', 'GET'], '勿重复提交'],
            '回收后仍显示开机' => [[$active, $accepted, $active], ['GET', 'DELETE', 'GET'], '勿重复提交'],
            '回收后返回其他实例' => [[$active, $accepted, ['id' => 89, 'status' => 'deleted']], ['GET', 'DELETE', 'GET'], '勿重复提交'],
            '明确拒绝' => [[$active, ['error' => '没有操作权限']], ['GET', 'DELETE'], '没有操作权限'],
            '错误编号' => [[['id' => 89, 'status' => 'on']], ['GET'], '实例编号与绑定不一致'],
            '状态缺失' => [[['id' => self::HOST_ID]], ['GET'], '未发送回收指令'],
        ];
    }

    /**
     * @param  list<array<string, mixed>|null>  $responses
     * @param  list<string>  $methods
     */
    #[DataProvider('terminationResponses')]
    public function test_admin_termination_only_retries_reads_and_requires_deleted_confirmation(array $responses, array $methods, ?string $failure): void
    {
        [$user, $service] = $this->context();
        $this->fakeCloudResponses($responses);

        try {
            app(UserService::class)->terminateMofangInstance($user, (int) $service->id, self::HOST_ID, [
                'operator_id' => 9,
                'operator_name' => '测试管理员',
                'actor_type' => 'admin',
                'actor_user_id' => 9,
                'actor_name' => '测试管理员',
            ]);
            $this->assertNull($failure);
        } catch (BusinessException $error) {
            $this->assertNotNull($failure);
            $this->assertStringContainsString($failure, $error->getMessage());
            if ($failure === '勿重复提交') {
                $this->assertTrue((bool) ($error->render()->getData(true)['data']['termination_pending'] ?? false));
            }
        }

        $this->assertSame($methods, $this->cloudMethods());
        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame($failure === null ? ServiceStatus::CANCELLED : ServiceStatus::ACTIVE, (int) $fresh->status);
        $this->assertSame(
            $failure === null,
            DB::table('operation_logs')->where('action', 'service.console.terminate')->where('subject_id', $service->id)->exists()
        );
        if ($failure === null) {
            $this->assertSame('deleted', (string) ($fresh->provision_data['upstream_status'] ?? ''));
            Queue::assertPushed(
                PushServiceToZjmfDownstreamJob::class,
                fn (PushServiceToZjmfDownstreamJob $job): bool => $job->serviceId === (int) $service->id
                    && $job->type === ZjmfDownstreamPushService::TYPE_TERMINATE
            );
        } else {
            Queue::assertNothingPushed();
        }
    }

    public function test_termination_rejects_renew_inflight_and_busy_control_lock_without_http(): void
    {
        [$user, $service] = $this->context([
            'renew_inflight' => ['invoice_id' => 9001, 'status' => 'submitted', 'upstream_invoice_id' => 5001],
        ]);

        try {
            app(UserService::class)->terminateMofangInstance($user, (int) $service->id, self::HOST_ID, []);
            $this->fail('续费中的实例不应允许回收');
        } catch (BusinessException $error) {
            $this->assertStringContainsString('实例正在续费', $error->getMessage());
        }
        Http::assertNothingSent();
        $this->assertSame(ServiceStatus::ACTIVE, (int) Service::query()->findOrFail($service->id)->status);

        [$user2, $service2] = $this->context();
        $lock = Cache::lock('lock:service:console-action:'.$service2->id, 120);
        $this->assertTrue($lock->get());
        try {
            app(UserService::class)->terminateMofangInstance($user2, (int) $service2->id, self::HOST_ID, []);
            $this->fail('控制台操作进行中不应允许回收');
        } catch (BusinessException $error) {
            $this->assertStringContainsString('控制台操作还在处理中', $error->getMessage());
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
    }

    public function test_termination_rejects_processing_renew_or_upgrade_order(): void
    {
        [$user, $service] = $this->context();
        Order::query()->create([
            'user_id' => (int) $user->id,
            'service_id' => (int) $service->id,
            'type' => OrderType::UPGRADE,
            'status' => OrderStatus::PROCESSING,
            'amount' => '10.00',
            'order_no' => 'UPG-'.bin2hex(random_bytes(4)),
        ]);

        try {
            app(UserService::class)->terminateMofangInstance($user, (int) $service->id, self::HOST_ID, []);
            $this->fail('有进行中续费/升级订单时不应允许回收');
        } catch (BusinessException $error) {
            $this->assertStringContainsString('进行中的续费或升级操作', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_termination_endpoint_requires_user_manage_and_matching_host_id(): void
    {
        [$user, $service] = $this->context();
        $url = '/api/v2/admin/users/'.$user->id.'/services/'.$service->id.'/termination';

        $this->postJson($url, ['upstream_host_id' => self::HOST_ID])
            ->assertUnauthorized()
            ->assertJsonPath('code', 40100);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::SERVICE_MANAGE]));
        $this->postJson($url, ['upstream_host_id' => self::HOST_ID])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::USER_MANAGE]));
        $this->postJson($url, ['upstream_host_id' => self::HOST_ID + 1])
            ->assertUnprocessable()
            ->assertJsonPath('code', 42200);

        $this->assertSame(ServiceStatus::ACTIVE, (int) Service::query()->findOrFail($service->id)->status);
        Http::assertNothingSent();
    }

    public function test_successful_termination_updates_existing_manual_override_to_cancelled_without_clearing_marker(): void
    {
        [$user, $service] = $this->context([
            ManualServiceStatusOverride::KEY => [
                'status' => ServiceStatus::ACTIVE,
                'suspended_reason' => null,
                'set_at' => '2026-12-01 10:00:00',
                'actor_type' => 'admin',
                'actor_user_id' => 9,
                'actor_name' => '原管理员',
                'trace_id' => 'trace-original',
            ],
        ]);
        $this->fakeCloudResponses([
            ['id' => self::HOST_ID, 'status' => 'on'],
            ['status' => 'success'],
            ['id' => self::HOST_ID, 'status' => 'deleted'],
        ]);

        app(UserService::class)->terminateMofangInstance($user, (int) $service->id, self::HOST_ID, [
            'operator_id' => 9,
            'operator_name' => '测试管理员',
            'actor_type' => 'admin',
            'actor_user_id' => 9,
            'actor_name' => '测试管理员',
        ]);

        $fresh = Service::query()->findOrFail($service->id);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $fresh->status);
        $marker = ManualServiceStatusOverride::forService($fresh);
        $this->assertNotNull($marker, '成功回收后不应误清人工状态覆盖标记');
        $this->assertSame(ServiceStatus::CANCELLED, $marker['status']);
        $this->assertNull($marker['suspended_reason']);
        $this->assertSame('原管理员', $marker['raw']['actor_name'] ?? null);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'termination-'.$suffix,
            'label' => 'Termination',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'termination-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Termination',
            'email' => 'termination-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }
}

final class AdminTerminationTestBindings extends PluginBindingResolver
{
    public function __construct(private readonly string $baseUrl) {}

    public function providerKeyForService(Service $service): ?string
    {
        return ProviderKey::MOFANG_CLOUD_API;
    }

    public function providerKeyForProduct(Product $product): ?string
    {
        return ProviderKey::MOFANG_CLOUD_API;
    }

    public function upstreamServiceIdForService(Service $service): ?string
    {
        return '88';
    }

    public function supplierBindingProjection(Supplier $supplier, bool $includeSecrets = false, ?string $providerKey = null): array
    {
        return [
            'base_url' => $this->baseUrl,
            'account_name' => 'u',
            'api_key' => 'p',
            'provider_config' => ['api_mode' => 'legacy'],
        ];
    }

    public function serviceProvisionProjection(Service $service, bool $includeSecrets = false): array
    {
        return [];
    }

    public function sanitizeServiceProvisionData(array $provisionData): array
    {
        return $provisionData;
    }
}

final class AdminTerminationTestDetailService extends ServiceDetailService
{
    public function __construct(
        private readonly ServiceDetailService $real,
        private readonly MofangCloudAdapter $runtime,
        private readonly Supplier $supplier,
        private readonly int $hostId,
    ) {}

    public function resolveUpstreamContext(Service $service): array
    {
        return [$this->runtime, $this->supplier, $this->hostId, 'legacy-termination-token'];
    }

    public function assertSuccess(array $response, string $action, string $providerKey = ''): void
    {
        $this->real->assertSuccess($response, $action, $providerKey);
    }

    public function extractPayload(array $response): array
    {
        return $this->real->extractPayload($response);
    }

    public function syncServiceFromRemote(Service $service, array $host, array $runtime = [], array $nat = []): void
    {
        $this->real->syncServiceFromRemote($service, $host, $runtime, $nat);
    }

    public function forgetDetailCaches(Service $service): void
    {
        $this->real->forgetDetailCaches($service);
    }
}
