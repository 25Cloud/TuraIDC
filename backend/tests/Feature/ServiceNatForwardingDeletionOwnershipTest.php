<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceNatService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\System\OperationLogService;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * 删除端口转发的归属校验。
 *
 * 背景：上游的删除端点（`DELETE /nat_acl/{ruleId}?hostid=...`）只看规则 ID，
 * 不校验这条规则挂在哪台机器上。原来的 deleteNatForwardingForUser() 在原生分支里
 * 直接把 forwardingId 转发给上游，HTML 分支即使查不到对应行也照样提交，
 * 于是任意名下有 mofang_cloud 实例的用户拿自己的 service_id 加他人的 forwardingId
 * （上游自增整数）就能删掉别人的端口转发规则。
 *
 * 断言口径：拒绝路径不仅要抛 BusinessException，还必须证明「没有向上游发出任何删除请求」；
 * 放行路径要证明请求确实按原样发出，避免补丁把正常用户的删除一并挡死。
 *
 * 注意：本文件只能有一个测试类，且类名必须等于文件名。PHPUnit 用
 * str_ends_with(类名, 文件名) 发现用例，多放一个类会让整份文件的用例根本不执行。
 */
class ServiceNatForwardingDeletionOwnershipTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    /**
     * 他人的 forwardingId：不在本实例的规则列表里，必须在发请求之前被拒。
     */
    public function test_it_rejects_a_forwarding_id_that_is_not_in_the_service_rule_list(): void
    {
        // 兜底网：断言路径上一旦有人改成直接打 HTTP，这条会立刻红
        Http::fake();

        $supplier = $this->makeSupplier();
        $localService = $this->makeService(931);
        $runtime = $this->makeNativeDriver($this->nativePayload([$this->nativeRule(12)]));

        $detailService = $this->makeNativeDetailService($localService, $supplier, $runtime, $this->nativePayload([$this->nativeRule(12)]));

        $operationLogs = Mockery::mock(OperationLogService::class);
        $operationLogs->shouldNotReceive('writeServiceConsoleLog');

        $natService = $this->makeStubbedService($detailService, $this->makeTransformService($localService), $operationLogs);

        try {
            $natService->deleteNatForwardingForUser(new User, 931, 99);
            $this->fail('不属于当前实例的转发 ID 必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
            $this->assertSame('端口转发规则不存在或不属于当前实例', $exception->getMessage());
        }

        $this->assertSame(0, $runtime->callCount('deleteNatRule'), '被拒的删除不能打到上游删除端点');
        $this->assertSame(0, $runtime->callCount('submitCustomModuleAction'));
        Http::assertNothingSent();
    }

    /**
     * 自己的规则：列表里有这个 ID，删除必须照常走完。
     */
    public function test_it_deletes_the_forwarding_when_the_id_belongs_to_the_service(): void
    {
        $supplier = $this->makeSupplier();
        $localService = $this->makeService(932);
        $payload = $this->nativePayload([$this->nativeRule(12)]);
        $runtime = $this->makeNativeDriver($payload);

        $detailService = $this->makeNativeDetailService($localService, $supplier, $runtime, $payload);
        $detailService->shouldReceive('assertSuccess')->once()->with($runtime->deleteResponse, '删除端口转发');

        $operationLogs = Mockery::mock(OperationLogService::class);
        $operationLogs->shouldReceive('writeServiceConsoleLog')
            ->once()
            ->with(
                $localService,
                'service.console.nat_forwarding.delete',
                Mockery::on(fn (array $log): bool => $log['host_id'] === 89 && $log['forwarding_id'] === 12),
                Mockery::type('array')
            );

        $natService = $this->makeStubbedService($detailService, $this->makeTransformService($localService), $operationLogs);

        $result = $natService->deleteNatForwardingForUser(new User, 932, 12);

        $this->assertSame('端口转发删除成功', $result['message']);
        $this->assertSame(1, $runtime->callCount('deleteNatRule'), '归属校验通过后必须照常发出删除请求');
        $this->assertSame([[
            'supplier' => $supplier,
            'hostId' => 89,
            'ruleId' => 12,
            'jwt' => 'native-jwt',
        ]], $runtime->callsFor('deleteNatRule'));
    }

    /**
     * 规则集为空（模板没给 data-id、或页面里根本没有删除入口）时刻意放行：
     * 「为空」是「不知道归谁」，不能当成「不属于」，否则正常用户的删除会被全部挡掉。
     */
    public function test_it_keeps_the_legacy_delete_when_the_context_has_no_rule_ids(): void
    {
        $supplier = $this->makeSupplier();
        $localService = $this->makeService(933);
        $payload = $this->nativePayload([]);
        $runtime = $this->makeNativeDriver($payload);

        $detailService = $this->makeNativeDetailService($localService, $supplier, $runtime, $payload);
        $detailService->shouldReceive('assertSuccess')->once()->with($runtime->deleteResponse, '删除端口转发');

        $operationLogs = Mockery::mock(OperationLogService::class);
        $operationLogs->shouldReceive('writeServiceConsoleLog')->once();

        $natService = $this->makeStubbedService($detailService, $this->makeTransformService($localService), $operationLogs);

        $result = $natService->deleteNatForwardingForUser(new User, 933, 12);

        $this->assertSame('端口转发删除成功', $result['message']);
        $this->assertSame([[
            'supplier' => $supplier,
            'hostId' => 89,
            'ruleId' => 12,
            'jwt' => 'native-jwt',
        ]], $runtime->callsFor('deleteNatRule'), '收集不到规则 ID 时必须保持原行为');
    }

    /**
     * 非正数 ID 连归属都无从谈起，直接拒绝。
     */
    public function test_it_rejects_a_non_positive_forwarding_id(): void
    {
        Http::fake();

        $supplier = $this->makeSupplier();
        $localService = $this->makeService(934);
        $payload = $this->nativePayload([$this->nativeRule(12)]);
        $runtime = $this->makeNativeDriver($payload);

        $detailService = $this->makeNativeDetailService($localService, $supplier, $runtime, $payload);

        $operationLogs = Mockery::mock(OperationLogService::class);
        $operationLogs->shouldNotReceive('writeServiceConsoleLog');

        $natService = $this->makeStubbedService($detailService, $this->makeTransformService($localService), $operationLogs);

        try {
            $natService->deleteNatForwardingForUser(new User, 934, 0);
            $this->fail('非正数的转发 ID 必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
            $this->assertSame('端口转发规则不存在或不属于当前实例', $exception->getMessage());
        }

        $this->assertSame(0, $runtime->callCount('deleteNatRule'));
        Http::assertNothingSent();
    }

    /**
     * HTML 自定义模块通道（qzmf 模板）同样先校验归属：
     * 页面里没有的 ID 不能提交，页面里有的 ID 照常提交带端口的 DelNatAcl。
     */
    public function test_it_checks_ownership_before_submitting_the_html_module_delete(): void
    {
        Http::fake();

        $supplier = $this->makeSupplier();
        $localService = $this->makeService(935);
        $runtime = $this->makeHtmlModuleDriver();

        $detailService = Mockery::mock(ServiceDetailService::class);
        $detailService->shouldReceive('findUserService')->twice()->andReturn($localService);
        $detailService->shouldReceive('resolveManagedSupplierAndHost')->twice()->with($localService)->andReturn([$supplier, 89]);
        $detailService->shouldReceive('resolveRuntimeCapabilityForSupplier')->twice()->with($supplier)->andReturn($runtime);
        $detailService->shouldReceive('fetchSupportedModules')->twice()->andReturn([
            ['type' => 'custom', 'function' => 'nat_acl', 'name' => 'NAT 转发'],
        ]);
        // 只有放行的那次会走到 assertSuccess
        $detailService->shouldReceive('assertSuccess')->once()->with(Mockery::type('array'), '删除端口转发');

        $operationLogs = Mockery::mock(OperationLogService::class);
        $operationLogs->shouldReceive('writeServiceConsoleLog')
            ->once()
            ->with(
                $localService,
                'service.console.nat_forwarding.delete',
                Mockery::on(fn (array $log): bool => $log['forwarding_id'] === 123366),
                Mockery::type('array')
            );

        $natService = $this->makeStubbedService($detailService, $this->makeTransformService($localService), $operationLogs);

        try {
            $natService->deleteNatForwardingForUser(new User, 935, 123367);
            $this->fail('页面里没有的转发 ID 必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('端口转发规则不存在或不属于当前实例', $exception->getMessage());
        }

        $this->assertSame([], $runtime->submits, '被拒的删除不能提交到上游模块接口');
        Http::assertNothingSent();

        $result = $natService->deleteNatForwardingForUser(new User, 935, 123366);

        $this->assertSame('端口转发删除成功', $result['message']);
        $this->assertCount(1, $runtime->submits, '页面里存在的规则必须照常提交删除');
        $this->assertSame('https://upstream.example/provision/custom/89', $runtime->submits[0]['uri']);
        $this->assertSame('DelNatAcl', $runtime->submits[0]['payload']['func']);
        $this->assertSame('123366', $runtime->submits[0]['payload']['natid']);
        $this->assertSame('22', $runtime->submits[0]['payload']['dport']);
        $this->assertSame('49865', $runtime->submits[0]['payload']['sport']);
    }

    private function makeSupplier(): Supplier
    {
        $supplier = new Supplier;
        $supplier->id = 10;

        return $supplier;
    }

    private function makeService(int $id): Service
    {
        $service = new Service;
        $service->id = $id;

        return $service;
    }

    private function makeTransformService(Service $localService): object
    {
        $transformService = Mockery::mock(ServiceTransformService::class);
        $transformService->shouldReceive('canManageService')->atLeast()->once()->with($localService)->andReturnTrue();

        return $transformService;
    }

    /**
     * 原生通道的详情桩：读规则走 getNatRules，删除的成功断言由各用例自行追加。
     *
     * @param  array<string, mixed>  $payload
     */
    private function makeNativeDetailService(Service $localService, Supplier $supplier, object $runtime, array $payload): object
    {
        $detailService = Mockery::mock(ServiceDetailService::class);
        $detailService->shouldReceive('findUserService')->once()->andReturn($localService);
        $detailService->shouldReceive('resolveManagedSupplierAndHost')->once()->with($localService)->andReturn([$supplier, 89]);
        $detailService->shouldReceive('resolveRuntimeCapabilityForSupplier')->once()->with($supplier)->andReturn($runtime);
        $detailService->shouldReceive('assertSuccess')->once()->with($runtime->readResponse, '读取端口转发');
        $detailService->shouldReceive('extractPayload')->once()->andReturn($payload);

        return $detailService;
    }

    /**
     * 写操作的被测服务：删除后的详情刷新被短路，用例只盯「有没有发出删除请求」。
     */
    private function makeStubbedService(object $detailService, object $transformService, object $operationLogs): ServiceNatService
    {
        return new class($operationLogs, $detailService, $transformService) extends ServiceNatService
        {
            public function getNatForwardingsForUser(User $user, int $serviceId): array
            {
                return [
                    'supported' => true,
                    'message' => '',
                    'error' => '',
                    'module_key' => 'nat_acl',
                    'module_name' => 'NAT 转发',
                    'endpoint' => '',
                    'can_create' => true,
                    'protocols' => [],
                    'list' => [],
                    'summary' => ['total' => 0],
                ];
            }
        };
    }

    /**
     * 原生驱动：读 / 删两个方法都实现，并把实参逐次记下来。
     *
     * @param  array<string, mixed>  $payload
     */
    private function makeNativeDriver(array $payload): object
    {
        return new class($payload)
        {
            /** @var array<int, array{method: string, args: array<string, mixed>}> */
            public array $calls = [];

            public array $readResponse;

            public array $deleteResponse = ['status' => 200, 'msg' => ''];

            public function __construct(array $payload)
            {
                $this->readResponse = ['status' => 200, 'data' => $payload];
            }

            public function login(Supplier $supplier): string
            {
                return 'native-jwt';
            }

            public function getNatRules(Supplier $supplier, int $hostId, ?string $jwt = null): array
            {
                $this->calls[] = ['method' => 'getNatRules', 'args' => compact('supplier', 'hostId', 'jwt')];

                return $this->readResponse;
            }

            public function deleteNatRule(Supplier $supplier, int $hostId, int $ruleId, ?string $jwt = null): array
            {
                $this->calls[] = ['method' => 'deleteNatRule', 'args' => compact('supplier', 'hostId', 'ruleId', 'jwt')];

                return $this->deleteResponse;
            }

            public function callCount(string $method): int
            {
                return count(array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method));
            }

            /**
             * @return array<int, array<string, mixed>>
             */
            public function callsFor(string $method): array
            {
                return array_values(array_map(
                    static fn (array $call): array => $call['args'],
                    array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method)
                ));
            }
        };
    }

    /**
     * HTML 自定义模块驱动：没有 getNatRules，只有模块页面 + 模块动作提交。
     * 页面里只有一条规则（id=123366），123367 之类的 ID 就是「别人的规则」。
     */
    private function makeHtmlModuleDriver(): object
    {
        return new class
        {
            /** @var array<int, array{uri: string, payload: array<string, string>}> */
            public array $submits = [];

            public int $pageCalls = 0;

            public function login(Supplier $supplier): string
            {
                return 'custom-jwt';
            }

            public function fetchCustomModulePage(Supplier $supplier, int $hostId, string $moduleKey, string $jwt): string
            {
                $this->pageCalls++;

                return '<table class="qzmf-table">'
                    .'<tr><th>名称</th><th>外网端口</th><th>内网端口</th><th>协议</th><th>操作</th></tr>'
                    .'<tr><td>ssh</td><td>abc123.nat.example.com:49865</td><td>22</td><td>all</td>'
                    .'<td><div class="qzmf-del delete-nat" data-id="123366" data-dport="22" data-sport="49865">删除</div></td></tr>'
                    .'</table>'
                    .'<div class="qzmf-form" id="qzmf-nat-form">'
                    .'<input type="text" id="qzmf-nat-name"><button type="button" id="qzmf-nat-submit">确定</button>'
                    .'</div>';
            }

            public function getCustomModuleActionEndpoint(Supplier $supplier, int $hostId): string
            {
                return 'https://upstream.example/provision/custom/89';
            }

            public function submitCustomModuleAction(Supplier $supplier, string $uri, array $payload = [], ?string $jwt = null): array
            {
                $this->submits[] = ['uri' => $uri, 'payload' => $payload];

                return ['status' => 200, 'msg' => ''];
            }
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $list
     * @return array<string, mixed>
     */
    private function nativePayload(array $list): array
    {
        return [
            'list' => $list,
            'protocols' => [
                ['value' => 'tcp', 'label' => 'TCP'],
                ['value' => 'udp', 'label' => 'UDP'],
            ],
            'can_create' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nativeRule(int $id): array
    {
        return [
            'id' => $id,
            'name' => '官网',
            'external_address' => '1.2.3.4:8080',
            'external_host' => '1.2.3.4',
            'external_port' => '8080',
            'internal_port' => '80',
            'protocol' => 'tcp',
            'protocol_label' => 'TCP',
            'can_delete' => true,
            'is_default' => false,
        ];
    }
}
