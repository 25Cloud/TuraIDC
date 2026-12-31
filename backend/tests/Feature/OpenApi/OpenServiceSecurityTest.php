<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Rules\KnownApiScopeDomains;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceNatService;
use App\Services\ClientServiceConsole\ServiceSecurityGroupService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\OpenServiceActionGuard;
use App\Services\System\OperationLogService;
use App\Services\Upstream\Contracts\ProvidesInstanceSecurityGroups;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * 开放接口安全组：真实 ServiceSecurityGroupService + fake ProvidesInstanceSecurityGroups runtime，
 * 覆盖 granular scopes、旧 key 拒绝、归属、DTO 过滤 raw、错误安全映射、幂等/锁/目标确认。
 */
final class OpenServiceSecurityTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private User $other;

    private Service $service;

    private Service $otherService;

    private Supplier $supplier;

    private FakeOpenSecurityRuntime $runtime;

    private bool $managementAllowed = true;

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
            'name' => 'Security Supplier '.bin2hex(random_bytes(3)),
            'code' => 'sec-'.bin2hex(random_bytes(3)),
            'status' => 1,
        ]);
        $this->service = $this->createService($this->owner);
        $this->otherService = $this->createService($this->other);
        $this->runtime = new FakeOpenSecurityRuntime;
        $this->runtime->groups = [
            [
                'id' => 18,
                'name' => 'Web 专用组',
                'description' => '仅本实例',
                'is_applied' => false,
                'can_view' => true,
                'can_add_rule' => true,
                'can_apply' => true,
                'can_delete' => true,
                'raw' => ['upstream_secret' => 'SECURITY-RAW-LEAK'],
            ],
            [
                'id' => 7,
                'name' => '共享默认组',
                'description' => '不可写',
                'is_applied' => false,
                'can_view' => false,
                'can_add_rule' => false,
                'can_apply' => false,
                'can_delete' => false,
                'raw' => ['is_default' => 1],
            ],
        ];
        $this->runtime->rules = [[
            'id' => 9,
            'description' => 'HTTPS',
            'direction' => 'in',
            'direction_label' => '入方向',
            'protocol' => 'TCP',
            'port' => '443',
            'ip' => '203.0.113.0/24',
            'action' => 'accept',
            'action_label' => '允许',
            'priority' => 1,
            'lock' => 0,
            'create_time' => '2026-12-31 10:00:00',
            'host_type' => 'instance',
            'raw' => ['upstream_secret' => 'RULE-RAW-LEAK'],
        ]];

        $this->bindRealSecurityServiceWithFakeRuntime();
        $this->writeToken = $this->key([
            'security_groups' => 'read',
            'security_group_manage' => 'write',
        ]);
        $this->readToken = $this->key(['security_groups' => 'read']);
        $this->legacyToken = $this->key([
            'products' => 'read',
            'orders' => 'write',
            'services' => 'write',
            'finance' => 'read',
            'tickets' => 'write',
        ]);
    }

    public function test_legacy_services_write_and_read_only_keys_cannot_use_new_scopes(): void
    {
        $serviceId = (int) $this->service->id;
        $base = "/api/v2/open/services/{$serviceId}/security-groups";
        $write = $this->write(['confirm_service_id' => $serviceId, 'name' => 'NewGroup']);

        $this->withToken($this->legacyToken)->getJson($base)->assertForbidden()->assertJsonPath('code', 40300);
        $this->withToken($this->legacyToken)->postJson($base.'/create', $write)->assertForbidden();
        $this->withToken($this->readToken)->getJson($base)->assertOk();
        $this->withToken($this->readToken)->postJson($base.'/create', $write)->assertForbidden();

        $validator = Validator::make(
            ['scopes' => ['security_groups' => 'write', 'security_group_manage' => 'read']],
            ['scopes' => ['required', 'array', new KnownApiScopeDomains], 'scopes.*' => ['string', 'in:read,write']]
        );
        $this->assertTrue($validator->fails());
        $this->assertSame(
            ['services' => 'write', 'security_groups' => 'read', 'security_group_manage' => 'write'],
            app(ApiKeyService::class)->normalizeScopes([
                'security_groups' => 'read',
                'security_group_manage' => 'write',
                'services' => 'write',
            ])
        );
        $this->assertSame(
            [],
            app(ApiKeyService::class)->normalizeScopes([
                'security_groups' => 'write',
                'security_group_manage' => 'read',
            ])
        );
    }

    public function test_groups_and_rules_read_are_owned_and_only_whitelisted_dto_is_returned(): void
    {
        $serviceId = (int) $this->service->id;
        $base = "/api/v2/open/services/{$serviceId}/security-groups";
        $groups = $this->withToken($this->writeToken)->getJson($base.'?fresh=1')->assertOk();
        $groups->assertJsonPath('data.supported', true)
            ->assertJsonPath('data.groups.0.id', 18)
            ->assertJsonPath('data.groups.0.name', 'Web 专用组')
            ->assertJsonPath('data.groups.0.can_apply', true)
            ->assertJsonPath('data.directions.0.label', '入方向')
            ->assertJsonMissingPath('data.groups.0.raw')
            ->assertJsonMissingPath('data.groups.0.raw.upstream_secret')
            ->assertJsonMissingPath('data.groups.1.raw')
            ->assertDontSee('SECURITY-RAW-LEAK');
        $this->assertSame(
            ['id', 'name', 'description', 'is_applied', 'can_view', 'can_add_rule', 'can_apply', 'can_delete', 'apply_disabled', 'delete_disabled'],
            array_keys($groups->json('data.groups.0'))
        );

        $rules = $this->withToken($this->readToken)->getJson($base.'/18/rules')->assertOk();
        $rules->assertJsonPath('data.group_id', 18)
            ->assertJsonPath('data.list.0.id', 9)
            ->assertJsonPath('data.list.0.port', '443')
            ->assertJsonMissingPath('data.list.0.raw')
            ->assertDontSee('RULE-RAW-LEAK');
        $this->assertSame(
            ['id', 'description', 'direction', 'direction_label', 'protocol', 'port', 'ip', 'action', 'action_label', 'priority', 'lock', 'create_time', 'host_type'],
            array_keys($rules->json('data.list.0'))
        );

        // 默认组不可查看：主服务拒绝后映射固定安全文案（不泄露上游原文）。
        $this->withToken($this->writeToken)->getJson($base.'/7/rules')->assertStatus(422)
            ->assertJsonPath('message', '安全组操作被拒绝，请检查参数、归属、默认组限制或当前实例状态');

        // 跨账号/跨实例归属：只返回 404，不探测他人实例。
        $this->withToken($this->writeToken)->getJson("/api/v2/open/services/{$this->otherService->id}/security-groups")
            ->assertNotFound()->assertJsonPath('message', '服务不存在或不可访问');

        // 读请求未知查询键被拒。
        $this->withToken($this->writeToken)->getJson($base.'?unexpected=1')->assertUnprocessable();
    }

    public function test_writes_require_confirm_idempotency_target_match_lock_and_use_runtime_actions(): void
    {
        $serviceId = (int) $this->service->id;
        $base = "/api/v2/open/services/{$serviceId}/security-groups";
        $this->withToken($this->writeToken);

        // 缺少 confirm/错误目标确认均 422，且不触达 runtime。
        $this->postJson($base.'/create', ['name' => 'NoConfirm'])->assertUnprocessable();
        $this->postJson($base.'/create', $this->write(['confirm_service_id' => $serviceId + 1, 'name' => 'WrongService']))
            ->assertUnprocessable();
        $this->postJson($base.'/18/apply', $this->write(['confirm_service_id' => $serviceId, 'confirm_group_id' => 19]))
            ->assertUnprocessable();
        $this->assertSame([], $this->runtime->actions);

        // 成功创建：响应固定文案，不返回上游 raw msg；幂等重放 409 不重复执行。
        $key = str_repeat('a', 32);
        $create = $this->write(['confirm_service_id' => $serviceId, 'name' => 'Web 专用组 2', 'description' => '新组']);
        $create['idempotency_key'] = $key;
        $this->postJson($base.'/create', $create)->assertOk()
            ->assertJsonPath('data.message', '安全组创建成功')
            ->assertDontSee('UPSTREAM RAW MSG LEAK');
        $createAction = $this->runtime->lastAction('createSecurityGroup');
        $this->assertSame(['name' => 'Web 专用组 2', 'description' => '新组'], $createAction['payload']);
        $count = count($this->runtime->actions);
        $this->postJson($base.'/create', $create)->assertStatus(409);
        $this->assertCount($count, $this->runtime->actions);

        // apply / 创建规则 / 删除规则全部经过真实主服务并透传正确 payload。
        $this->postJson($base.'/18/apply', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
        ]))->assertOk()->assertJsonPath('data.message', '安全组已应用');
        $this->assertSame(['id' => 18], $this->runtime->lastAction('linkSecurityGroup')['payload']);

        $this->postJson($base.'/18/rules/create', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
            'direction' => 'in',
            'protocol' => 'TCP',
            'port' => '443',
            'ip' => '203.0.113.0/24',
            'description' => 'HTTPS',
        ]))->assertOk()->assertJsonPath('data.message', '规则创建成功')
            ->assertDontSee('UPSTREAM RAW MSG LEAK');
        $ruleAction = $this->runtime->lastAction('createSecurityRule');
        $this->assertSame(18, $ruleAction['payload']['id']);
        $this->assertSame('in', $ruleAction['payload']['direction']);
        $this->assertSame('TCP', $ruleAction['payload']['protocol']);
        $this->assertSame('443', $ruleAction['payload']['port']);

        $this->postJson($base.'/18/rules/9/delete', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
            'confirm_rule_id' => 9,
        ]))->assertOk()->assertJsonPath('data.message', '规则已删除');
        $deleteRule = $this->runtime->lastAction('delSecurityRule');
        $this->assertSame(['id' => 9, 'group' => 18], $deleteRule['payload']);

        // 共享默认组不能应用/删除：主服务拒绝，OpenAPI 固定 422；不会调用 runtime 危险动作。
        $before = count($this->runtime->actions);
        $this->postJson($base.'/7/apply', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 7,
        ]))->assertStatus(422)->assertJsonPath('message', '安全组操作被拒绝，请检查参数、归属、默认组限制或当前实例状态');
        $this->assertCount($before, $this->runtime->actions);

        // 非法端口由主服务业务校验拒绝，响应不泄露上游原文。
        $retryKey = str_repeat('c', 32);
        $invalidRule = $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
            'direction' => 'in',
            'protocol' => 'TCP',
            'port' => 'bad',
            'ip' => '203.0.113.0/24',
        ]);
        $invalidRule['idempotency_key'] = $retryKey;
        $this->postJson($base.'/18/rules/create', $invalidRule)->assertStatus(422)
            ->assertJsonPath('message', '安全组操作被拒绝，请检查参数、归属、默认组限制或当前实例状态');
        // 422 明确未执行：释放幂等 key，修正端口后同 key 可成功。
        $correctedRule = $invalidRule;
        $correctedRule['port'] = '8443';
        $this->postJson($base.'/18/rules/create', $correctedRule)->assertOk()
            ->assertJsonPath('data.message', '规则创建成功');
        $this->assertSame('8443', $this->runtime->lastAction('createSecurityRule')['payload']['port']);

        // 服务级写锁被占用：3 秒内拿不到锁返回 409，不执行 runtime。
        $lock = Cache::lock(sprintf('lock:open:service:%d:%d:actions', (int) $this->owner->id, $serviceId), 20);
        $this->assertTrue($lock->get());
        $before = count($this->runtime->actions);
        $this->postJson($base.'/18/apply', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
        ]))->assertStatus(409)->assertJsonPath('message', '实例操作处理中，请勿重复提交');
        $this->assertCount($before, $this->runtime->actions);
        $lock->release();

        // 回调内部其他 Cache::lock 超时：不被 guard 误报动作锁 409；
        // 控制器按未知失败固定 502，且幂等 key 保持占用（不重复危险动作）。
        $this->runtime->actionError = new LockTimeoutException('其它锁超时');
        $unknownKey = str_repeat('d', 32);
        $unknownBody = $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
        ]);
        $unknownBody['idempotency_key'] = $unknownKey;
        $before = count($this->runtime->actions);
        $this->postJson($base.'/18/apply', $unknownBody)->assertStatus(502)
            ->assertJsonPath('message', '应用安全组失败，请稍后重试');
        $this->assertCount($before + 1, $this->runtime->actions);
        $this->runtime->actionError = null;
        $this->postJson($base.'/18/apply', $unknownBody)->assertStatus(409)
            ->assertJsonPath('message', '请求标识已使用，请先查询原操作结果');
        $this->assertCount($before + 1, $this->runtime->actions);

        // 主服务把网络超时/响应异常包装成 BusinessException，但不在明确拒绝白名单：
        // 仍按未知结果 502 保留幂等 key，禁止重复危险动作。
        $this->runtime->actionError = new BusinessException('快快接口未返回结果，请核对上游状态');
        $unknownKey2 = str_repeat('f', 32);
        $unknownBody2 = $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
        ]);
        $unknownBody2['idempotency_key'] = $unknownKey2;
        $before2 = count($this->runtime->actions);
        $this->postJson($base.'/18/apply', $unknownBody2)->assertStatus(502)
            ->assertJsonPath('message', '安全组操作结果未知或上游失败，请先查询当前状态后再试');
        $this->assertCount($before2 + 1, $this->runtime->actions);
        $this->runtime->actionError = null;
        $this->postJson($base.'/18/apply', $unknownBody2)->assertStatus(409)
            ->assertJsonPath('message', '请求标识已使用，请先查询原操作结果');
        $this->assertCount($before2 + 1, $this->runtime->actions);
    }

    public function test_action_lock_ttl_survives_slow_runtime_and_serializes_different_keys(): void
    {
        [$key1] = app(ApiKeyService::class)->createForUser($this->owner, 'lock key 1', [
            'security_groups' => 'read',
            'security_group_manage' => 'write',
        ]);
        [$key2] = app(ApiKeyService::class)->createForUser($this->owner, 'lock key 2', [
            'security_groups' => 'read',
            'security_group_manage' => 'write',
        ]);
        $guard = app(OpenServiceActionGuard::class);
        $serviceId = (int) $this->service->id;
        $req1 = $this->guardRequest($key1);
        $req2 = $this->guardRequest($key2);
        $this->assertGreaterThanOrEqual(180, OpenServiceActionGuard::LOCK_TTL_SECONDS);

        $order = [];
        $first = $guard->execute($req1, $serviceId, 'first-idem-key-0001', 'test', function () use ($guard, $req2, $serviceId, &$order): string {
            $order[] = 'first-start';
            // 模拟上游 HTTP 超过旧 20s TTL：锁仍应有效，覆盖整个慢调用。
            $this->travel(25)->seconds();
            try {
                $guard->execute($req2, $serviceId, 'second-idem-key-0002', 'test', function () use (&$order): string {
                    $order[] = 'second-ran';

                    return 'second';
                });
                $order[] = 'second-unexpected';
            } catch (BusinessException $exception) {
                $order[] = ['second-locked', $exception->getErrorCode(), $exception->getMessage()];
            }
            $order[] = 'first-end';

            return 'first';
        });
        $this->assertSame('first', $first);
        $this->assertSame(['first-start', ['second-locked', 40900, '实例操作处理中，请勿重复提交'], 'first-end'], $order);

        // 释放后不同 key 使用刚才被锁住的不同幂等 key 可以执行成功。
        $second = $guard->execute($req2, $serviceId, 'second-idem-key-0002', 'test', fn (): string => 'second-ok');
        $this->assertSame('second-ok', $second);

        // 幂等按 key+service 资源隔离：同 key 同幂等标识用于另一 service 资源可执行；
        // 同 key 同 service 资源重复仍 409。
        $otherServiceId = $serviceId + 1;
        $this->assertSame('other-service', $guard->execute($req1, $otherServiceId, 'first-idem-key-0001', 'test', fn (): string => 'other-service'));
        try {
            $guard->execute($req1, $serviceId, 'first-idem-key-0001', 'test', fn (): string => 'duplicate');
            $this->fail('同 key 同 service 同幂等标识重复应 409');
        } catch (BusinessException $exception) {
            $this->assertSame(40900, $exception->getErrorCode());
            $this->assertSame('请求标识已使用，请先查询原操作结果', $exception->getMessage());
        }
    }

    public function test_unsupported_capability_and_cross_user_writes_return_safe_errors(): void
    {
        $serviceId = (int) $this->service->id;
        $base = "/api/v2/open/services/{$serviceId}/security-groups";
        $this->managementAllowed = false;
        $this->withToken($this->writeToken)->getJson($base)->assertStatus(400)
            ->assertJsonPath('message', '当前实例暂不支持安全组管理');

        $this->managementAllowed = true;
        $this->runtime->actionError = new BusinessException('当前上游仅支持安全组列表和应用操作', 42200);
        $this->withToken($this->writeToken)->postJson($base.'/18/apply', $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
        ]))->assertStatus(400)
            ->assertJsonPath('message', '当前实例或上游暂不支持该安全组操作')
            ->assertDontSee('当前上游仅支持安全组列表和应用操作');
        // 400 不支持属于明确未执行：同幂等 key 在能力恢复后可重试成功。
        $retryKey = str_repeat('e', 32);
        $applyBody = $this->write([
            'confirm_service_id' => $serviceId,
            'confirm_group_id' => 18,
        ]);
        $applyBody['idempotency_key'] = $retryKey;
        $this->runtime->actionError = new BusinessException('当前上游仅支持安全组列表和应用操作', 42200);
        $this->postJson($base.'/18/apply', $applyBody)->assertStatus(400);
        $this->runtime->actionError = null;
        $this->postJson($base.'/18/apply', $applyBody)->assertOk()->assertJsonPath('data.message', '安全组已应用');

        // 跨账号写：404 固定文案，不调用 runtime action。
        $before = count($this->runtime->actions);
        $this->withToken($this->writeToken)->postJson("/api/v2/open/services/{$this->otherService->id}/security-groups/create", $this->write([
            'confirm_service_id' => (int) $this->otherService->id,
            'name' => '越权组',
        ]))->assertNotFound()->assertJsonPath('message', '安全组或规则不存在、不可访问');
        $this->assertCount($before, $this->runtime->actions);
    }

    private function bindRealSecurityServiceWithFakeRuntime(): void
    {
        $detailService = Mockery::mock(ServiceDetailService::class);
        $detailService->shouldReceive('findUserService')->andReturnUsing(function (User $user, int $serviceId): Service {
            if ((int) $user->id !== (int) $this->owner->id || $serviceId !== (int) $this->service->id) {
                throw new BusinessException('服务不存在', 40400, 404);
            }

            return $this->service;
        });
        $detailService->shouldReceive('resolveManagedSupplierAndHost')
            ->andReturnUsing(fn (Service $service): array => [$this->supplier, 'host-99']);
        $detailService->shouldReceive('resolveRuntimeCapabilityForSupplier')
            ->andReturnUsing(fn (Supplier $supplier): object => $this->runtime);
        $detailService->shouldReceive('assertSuccess')->andReturnNull();
        $detailService->shouldReceive('extractPayload')->andReturnUsing(fn (array $response): array => is_array($response['data'] ?? null) ? $response['data'] : $response);

        $transformService = Mockery::mock(ServiceTransformService::class);
        $transformService->shouldReceive('canManageService')->andReturnUsing(fn (Service $service): bool => $this->managementAllowed);
        $transformService->shouldReceive('resolveSelectOptionLabel')->andReturn('');

        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->andReturnNull();
        $logs->shouldReceive('write')->andReturnNull();

        $securityService = new ServiceSecurityGroupService(
            $logs,
            $detailService,
            $transformService,
            Mockery::mock(ServiceNatService::class),
        );
        $this->app->instance(ServiceSecurityGroupService::class, $securityService);
    }

    private function key(array $scopes): string
    {
        [, $plain] = app(ApiKeyService::class)->createForUser($this->owner, 'security key '.bin2hex(random_bytes(3)), $scopes);

        return $plain;
    }

    private function guardRequest(ApiKey $key): Request
    {
        $request = Request::create('/api/v2/open/services/1/security-groups/18/apply', 'POST');
        $request->attributes->set('api_key_user', $this->owner);
        $request->attributes->set('api_key', $key);
        $request->attributes->set('request_id', 'trace-lock-test');

        return $request;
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
            'email' => "open-security-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Security User',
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
            'name' => 'Security Product '.bin2hex(random_bytes(3)),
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
            'name' => 'Security Service '.bin2hex(random_bytes(3)),
            'domain' => 'security-'.bin2hex(random_bytes(3)).'.example.test',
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

final class FakeOpenSecurityRuntime implements ProvidesInstanceSecurityGroups
{
    /** @var list<array<string, mixed>> */
    public array $groups = [];

    /** @var list<array<string, mixed>> */
    public array $rules = [];

    /** @var list<array{action: string, payload: array<string, mixed>}> */
    public array $actions = [];

    public ?\Throwable $actionError = null;

    public function instanceSecurityGroups(Service $service, Supplier $supplier, string $id): array
    {
        return [
            'module_key' => 'security_group',
            'module_name' => '安全组',
            'host_type' => 'instance',
            'can_create' => true,
            'directions' => [['value' => 'in', 'label' => '入方向', 'raw' => 'LEAK'], ['value' => 'out', 'label' => '出方向']],
            'protocols' => [['value' => 'TCP', 'label' => 'TCP'], ['value' => 'UDP', 'label' => 'UDP'], ['value' => 'ICMP', 'label' => 'ICMP'], ['value' => 'ALL', 'label' => 'ALL']],
            'groups' => $this->groups,
            'top_level_raw_secret' => 'TOP-LEVEL-LEAK',
        ];
    }

    public function instanceSecurityAction(Service $service, Supplier $supplier, string $id, string $action, array $payload): array
    {
        $this->actions[] = ['action' => $action, 'payload' => $payload];
        if ($this->actionError !== null) {
            throw $this->actionError;
        }
        if ($action === 'showSecurityRules') {
            return ['status' => 200, 'msg' => 'UPSTREAM RAW MSG LEAK', 'data' => ['list' => $this->rules]];
        }

        return ['status' => 200, 'msg' => 'UPSTREAM RAW MSG LEAK', 'data' => []];
    }

    /** @return array{action: string, payload: array<string, mixed>} */
    public function lastAction(string $action): array
    {
        $matches = array_values(array_filter($this->actions, static fn (array $row): bool => $row['action'] === $action));
        $this->assertNotEmpty($matches, '未找到 runtime 动作：'.$action);

        return $matches[count($matches) - 1];
    }

    private function assertNotEmpty(array $value, string $message): void
    {
        if ($value === []) {
            throw new \RuntimeException($message);
        }
    }
}
