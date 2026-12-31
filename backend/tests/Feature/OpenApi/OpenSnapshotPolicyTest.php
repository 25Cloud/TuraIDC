<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceSnapshotService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\OpenApi\ApiKeyService;
use App\Services\System\OperationLogService;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\Contracts\ProvidesSnapshotPolicies;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * 开放接口快照策略：真实 ServiceSnapshotService + fake ProvidesSnapshotPolicies runtime；
 * 覆盖 granular scopes、归属、DTO 过滤、create/update/attach/detach/delete、幂等/确认/错误映射与不支持 400。
 */
final class OpenSnapshotPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private User $other;

    private Service $service;

    private Service $otherService;

    private Supplier $supplier;

    private FakeOpenSnapshotRuntime $runtime;

    private string $writeToken;

    private string $readToken;

    private string $legacyToken;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '180', 'write_rate_limit' => '180']);
        $this->owner = $this->createUser();
        $this->other = $this->createUser();
        $this->supplier = Supplier::query()->create([
            'name' => 'Snapshot Supplier '.bin2hex(random_bytes(3)),
            'code' => 'snap-'.bin2hex(random_bytes(3)),
            'status' => 1,
        ]);
        $this->service = $this->createService($this->owner);
        $this->otherService = $this->createService($this->other);
        $this->runtime = new FakeOpenSnapshotRuntime;
        $this->runtime->panel = [
            'disks' => [
                ['key' => 'root-fixture', 'name' => '系统盘 · 40 GB', 'is_system' => true, 'raw_secret' => 'SNAP-RAW-LEAK'],
            ],
            'policies' => [
                [
                    'id' => 'asp-test',
                    'name' => '每日策略',
                    'disks' => ['root-fixture'],
                    'hours' => [0, 5],
                    'weekdays' => [1, 2],
                    'keep_days' => 7,
                    'overwrite' => false,
                    'raw' => ['upstream_secret' => 'POLICY-RAW-LEAK'],
                ],
            ],
        ];
        $this->bindRealSnapshotServiceWithFakeRuntime();
        $this->writeToken = $this->key([
            'snapshot_policies' => 'read',
            'snapshot_policy_manage' => 'write',
        ]);
        $this->readToken = $this->key(['snapshot_policies' => 'read']);
        $this->legacyToken = $this->key([
            'products' => 'read',
            'orders' => 'write',
            'services' => 'write',
            'finance' => 'read',
            'tickets' => 'write',
        ]);
    }

    public function test_legacy_and_read_only_keys_are_denied_for_policy_read_and_writes(): void
    {
        $serviceId = (int) $this->service->id;
        $base = "/api/v2/open/services/{$serviceId}/snapshot-policies";
        $create = $this->write([
            'confirm_service_id' => $serviceId,
            'name' => '每日',
            'weekdays' => [1, 2],
            'hours' => [0, 5],
            'keep_days' => 7,
            'overwrite' => false,
        ]);

        $this->withToken($this->legacyToken)->getJson($base)->assertForbidden()->assertJsonPath('code', 40300);
        $this->withToken($this->legacyToken)->postJson($base.'/create', $create)->assertForbidden();
        $this->withToken($this->readToken)->getJson($base)->assertOk();
        $this->withToken($this->readToken)->postJson($base.'/create', $create)->assertForbidden();
        $this->withToken($this->writeToken)->getJson($base)->assertOk();
    }

    public function test_policy_read_returns_only_whitelisted_dto_and_checks_ownership(): void
    {
        $serviceId = (int) $this->service->id;
        $base = "/api/v2/open/services/{$serviceId}/snapshot-policies";
        $response = $this->withToken($this->writeToken)->getJson($base)->assertOk();
        $response->assertJsonPath('data.supported', true)
            ->assertJsonPath('data.disks.0.key', 'root-fixture')
            ->assertJsonPath('data.disks.0.is_system', true)
            ->assertJsonPath('data.policies.0.id', 'asp-test')
            ->assertJsonPath('data.policies.0.hours', [0, 5])
            ->assertJsonPath('data.policies.0.overwrite', false)
            ->assertJsonMissingPath('data.disks.0.raw_secret')
            ->assertJsonMissingPath('data.policies.0.raw')
            ->assertDontSee('SNAP-RAW-LEAK')
            ->assertDontSee('POLICY-RAW-LEAK');
        $this->assertSame(['key', 'name', 'is_system'], array_keys($response->json('data.disks.0')));
        $this->assertSame(['id', 'name', 'disks', 'hours', 'weekdays', 'keep_days', 'overwrite'], array_keys($response->json('data.policies.0')));

        $this->withToken($this->writeToken)->getJson("/api/v2/open/services/{$this->otherService->id}/snapshot-policies")
            ->assertNotFound()->assertJsonPath('message', '服务不存在或不可访问');
        $this->withToken($this->writeToken)->getJson($base.'?unexpected=1')->assertUnprocessable();
    }

    public function test_policy_writes_use_real_service_runtime_with_confirm_idempotency_and_dto_payload(): void
    {
        $serviceId = (int) $this->service->id;
        $base = "/api/v2/open/services/{$serviceId}/snapshot-policies";
        $this->withToken($this->writeToken);

        // 确认缺失/目标不符/参数错误不触达 runtime。
        $this->postJson($base.'/create', ['name' => 'NoConfirm'])->assertUnprocessable();
        $this->postJson($base.'/asp-test/update', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_policy_id' => 'asp-other',
            'name' => '每日',
            'weekdays' => [1],
            'hours' => [0],
            'keep_days' => 7,
            'overwrite' => false,
        ]))->assertUnprocessable();
        $this->postJson($base.'/create', $this->write([
            'confirm_service_id' => $serviceId,
            'name' => '每日',
            'weekdays' => [1],
            'hours' => [24],
            'keep_days' => 7,
            'overwrite' => false,
        ]))->assertUnprocessable();
        $this->postJson($base.'/asp-test/attach', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_policy_id' => 'asp-test',
            'disk_key' => '../root',
        ]))->assertUnprocessable();
        $this->assertSame([], $this->runtime->changes);

        // create：成功、payload 白名单、幂等重放 409。
        $create = $this->write([
            'confirm_service_id' => $serviceId,
            'name' => '每日',
            'weekdays' => [1, 2],
            'hours' => [0, 5],
            'keep_days' => 7,
            'overwrite' => false,
        ]);
        $createKey = str_repeat('b', 32);
        $create['idempotency_key'] = $createKey;
        $this->postJson($base.'/create', $create)->assertOk()
            ->assertJsonPath('data.action', 'create')
            ->assertJsonPath('data.message', '快照策略操作成功');
        $created = $this->runtime->lastChange();
        $this->assertSame('create', $created['action']);
        $this->assertSame('每日', $created['name']);
        $this->assertSame([1, 2], $created['weekdays']);
        $this->assertSame([0, 5], $created['hours']);
        $this->assertFalse($created['overwrite']);
        $this->assertArrayNotHasKey('confirm', $created);
        $this->assertArrayNotHasKey('idempotency_key', $created);
        $count = count($this->runtime->changes);
        $this->postJson($base.'/create', $create)->assertStatus(409);
        $this->assertCount($count, $this->runtime->changes);

        // update。
        $this->postJson($base.'/asp-test/update', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_policy_id' => 'asp-test',
            'name' => '每周',
            'weekdays' => [1, 3, 5],
            'hours' => [2, 4],
            'keep_days' => 14,
            'overwrite' => true,
        ]))->assertOk()->assertJsonPath('data.action', 'update');
        $updated = $this->runtime->lastChange();
        $this->assertSame('update', $updated['action']);
        $this->assertSame('asp-test', $updated['policy_id']);
        $this->assertTrue($updated['overwrite']);

        // attach / detach / delete。
        foreach (['attach', 'detach'] as $action) {
            $this->postJson($base.'/asp-test/'.$action, $this->write([
                'confirm_service_id' => $serviceId,
                'confirm_policy_id' => 'asp-test',
                'disk_key' => 'root-fixture',
            ]))->assertOk()->assertJsonPath('data.action', $action);
            $changed = $this->runtime->lastChange();
            $this->assertSame($action, $changed['action']);
            $this->assertSame('asp-test', $changed['policy_id']);
            $this->assertSame('root-fixture', $changed['disk_key']);
        }
        $this->postJson($base.'/asp-test/delete', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_policy_id' => 'asp-test',
        ]))->assertOk()->assertJsonPath('data.action', 'delete')
            ->assertJsonPath('data.policy_id', 'asp-test');
        $deleted = $this->runtime->lastChange();
        $this->assertSame(['action' => 'delete', 'policy_id' => 'asp-test'], $deleted);

        // 上游归属/状态拒绝：固定安全 422，不泄露原始业务错误。
        $this->runtime->error = new BusinessException('无权管理此策略', 42200);
        $before = count($this->runtime->changes);
        $retryDelete = $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_policy_id' => 'asp-test',
        ]);
        $retryDelete['idempotency_key'] = str_repeat('f', 32);
        $this->postJson($base.'/asp-test/delete', $retryDelete)->assertStatus(422)
            ->assertJsonPath('message', '快照策略操作被拒绝，请检查策略归属、磁盘绑定或当前实例状态')
            ->assertDontSee('无权管理此策略');
        $this->assertCount($before + 1, $this->runtime->changes);
        // 明确上游业务拒绝视为未执行副作用：释放幂等 key，同 key 重试成功。
        $this->runtime->error = null;
        $this->postJson($base.'/asp-test/delete', $retryDelete)->assertOk()
            ->assertJsonPath('data.action', 'delete');
        $this->assertCount($before + 2, $this->runtime->changes);

        // 明确“不支持”也属于未执行：同幂等 key 在能力恢复后可重试成功。
        $unsupportedRetry = $this->write([
            'confirm_service_id' => $serviceId,
            'name' => '恢复后创建',
            'weekdays' => [1],
            'hours' => [0],
            'keep_days' => 7,
            'overwrite' => false,
        ]);
        $unsupportedRetry['idempotency_key'] = str_repeat('g', 32);
        $this->runtime->error = new BusinessException('当前上游不支持自动快照策略', 42200);
        $this->postJson($base.'/create', $unsupportedRetry)->assertStatus(400)
            ->assertJsonPath('message', '当前实例或上游暂不支持自动快照策略');
        $this->runtime->error = null;
        $this->postJson($base.'/create', $unsupportedRetry)->assertOk()
            ->assertJsonPath('data.action', 'create');

        // 未知/超时结果（主服务包装为 BusinessException，但不在明确拒绝白名单）：
        // 502 且幂等 key 必须保留，同 key 重放 409 不重复执行。
        $this->runtime->error = new BusinessException('快快接口未返回结果，请核对上游状态');
        $unknownBody = $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_policy_id' => 'asp-test',
            'disk_key' => 'root-fixture',
        ]);
        $unknownBody['idempotency_key'] = str_repeat('9', 32);
        $beforeUnknown = count($this->runtime->changes);
        $this->postJson($base.'/asp-test/attach', $unknownBody)->assertStatus(502)
            ->assertJsonPath('message', '快照策略操作结果未知或上游失败，请先查询当前状态后再试');
        $this->assertCount($beforeUnknown + 1, $this->runtime->changes);
        $this->runtime->error = null;
        $this->postJson($base.'/asp-test/attach', $unknownBody)->assertStatus(409)
            ->assertJsonPath('message', '请求标识已使用，请先查询原操作结果');
        $this->assertCount($beforeUnknown + 1, $this->runtime->changes);

        // 跨账号写 404，不触达 runtime。
        $before = count($this->runtime->changes);
        $this->postJson("/api/v2/open/services/{$this->otherService->id}/snapshot-policies/create", $this->write([
            'confirm_service_id' => (int) $this->otherService->id,
            'name' => '越权',
            'weekdays' => [1],
            'hours' => [0],
            'keep_days' => 7,
            'overwrite' => false,
        ]))->assertNotFound()->assertJsonPath('message', '服务或策略不存在、不可访问');
        $this->assertCount($before, $this->runtime->changes);
    }

    public function test_unsupported_snapshot_policy_runtime_returns_400_and_never_leaks_upstream(): void
    {
        $detailService = Mockery::mock(ServiceDetailService::class);
        $detailService->shouldReceive('findUserService')->andReturnUsing(fn (User $user, int $serviceId): Service => $this->service);
        $detailService->shouldReceive('resolveUpstreamContext')->andReturnUsing(
            fn (): array => [new FakeNonPolicyRuntime, $this->supplier, 'host-99', 'jwt']
        );
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canManageService')->andReturn(true);
        $service = new ServiceSnapshotService(
            Mockery::mock(OperationLogService::class),
            $detailService,
            $transform,
        );
        $this->app->instance(ServiceSnapshotService::class, $service);
        $serviceId = (int) $this->service->id;
        $base = "/api/v2/open/services/{$serviceId}/snapshot-policies";

        $this->withToken($this->writeToken)->getJson($base)->assertStatus(400)
            ->assertJsonPath('message', '当前实例或上游暂不支持自动快照策略');
        $createBody = $this->write([
            'confirm_service_id' => $serviceId,
            'name' => '每日',
            'weekdays' => [1],
            'hours' => [0],
            'keep_days' => 7,
            'overwrite' => false,
        ]);
        $createBody['idempotency_key'] = str_repeat('a', 32);
        $this->withToken($this->writeToken)->postJson($base.'/create', $createBody)->assertStatus(400)
            ->assertJsonPath('message', '当前实例或上游暂不支持自动快照策略')
            ->assertDontSee('当前上游不支持自动快照策略');
    }

    private function bindRealSnapshotServiceWithFakeRuntime(): void
    {
        $detailService = Mockery::mock(ServiceDetailService::class);
        $detailService->shouldReceive('findUserService')->andReturnUsing(function (User $user, int $serviceId): Service {
            if ((int) $user->id !== (int) $this->owner->id || $serviceId !== (int) $this->service->id) {
                throw new BusinessException('服务不存在', 40400, 404);
            }

            return $this->service;
        });
        $detailService->shouldReceive('resolveUpstreamContext')->andReturnUsing(
            fn (Service $service): array => [$this->runtime, $this->supplier, 'host-99', 'jwt']
        );
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canManageService')->andReturn(true);
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->andReturnNull();
        $logs->shouldReceive('write')->andReturnNull();
        $snapshotService = new ServiceSnapshotService($logs, $detailService, $transform);
        $this->app->instance(ServiceSnapshotService::class, $snapshotService);
    }

    private function key(array $scopes): string
    {
        [, $plain] = app(ApiKeyService::class)->createForUser($this->owner, 'snapshot key '.bin2hex(random_bytes(3)), $scopes);

        return $plain;
    }

    /** @param array<string, mixed> $data */
    private function write(array $data = []): array
    {
        return $data + ['confirm' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'email' => "open-snapshot-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Snapshot User',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ]);
    }

    private function createService(User $owner): Service
    {
        $product = Product::query()->create([
            'name' => 'Snapshot Product '.bin2hex(random_bytes(3)),
            'product_type' => ProductType::CLOUD_SERVER,
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 3,
            'status' => 1,
            'pay_type' => 'recurring',
            'auto_setup' => 0,
        ]);

        return Service::query()->create([
            'user_id' => (int) $owner->id,
            'product_id' => (int) $product->id,
            'name' => 'Snapshot Service '.bin2hex(random_bytes(3)),
            'domain' => 'snapshot-'.bin2hex(random_bytes(3)).'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 1,
        ]);
    }
}

final class FakeOpenSnapshotRuntime implements ProvidesSnapshotPolicies
{
    /** @var array{disks: array<int, mixed>, policies: array<int, mixed>} */
    public array $panel = ['disks' => [], 'policies' => []];

    /** @var list<array<string, mixed>> */
    public array $changes = [];

    public ?\Throwable $error = null;

    public function snapshotPolicies(Service $service, Supplier $supplier, string $id): array
    {
        return $this->panel['policies'];
    }

    public function snapshotPolicyPanel(Service $service, Supplier $supplier, string $id): array
    {
        return $this->panel + ['top_level_raw_secret' => 'TOP-LEVEL-SNAP-LEAK'];
    }

    public function changeSnapshotPolicy(Service $service, Supplier $supplier, string $id, array $data): void
    {
        $this->changes[] = $data;
        if ($this->error !== null) {
            throw $this->error;
        }
    }

    /** @return array<string, mixed> */
    public function lastChange(): array
    {
        if ($this->changes === []) {
            throw new \RuntimeException('runtime 未收到策略写操作');
        }

        return $this->changes[count($this->changes) - 1];
    }
}

final class FakeNonPolicyRuntime implements ProvidesConsoleRuntime {}
