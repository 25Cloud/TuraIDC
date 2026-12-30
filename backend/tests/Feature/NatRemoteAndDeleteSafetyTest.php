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
use Mockery;
use Tests\TestCase;

/**
 * NAT 默认规则保护 + 远程登录地址只取默认 tcp 映射。
 */
class NatRemoteAndDeleteSafetyTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_remote_address_only_uses_the_default_tcp_mapping(): void
    {
        $runtime = $this->makeNativeDriver();
        $supplier = $this->makeSupplier();
        $detail = Mockery::mock(ServiceDetailService::class)->makePartial();
        $detail->shouldReceive('resolveRuntimeCapabilityForSupplier')->with($supplier)->andReturn($runtime);
        $fetch = new \ReflectionMethod(ServiceDetailService::class, 'fetchNatRemoteConnection');
        $rule = ['is_default' => true, 'protocol' => 'tcp', 'external_host' => 'edge.example.test', 'external_port' => '32022'];
        $runtime->readResponse['data']['list'] = [
            ['is_default' => false] + $rule,
            ['protocol' => 'udp'] + $rule,
        ];
        $this->assertSame(['checked' => true], $fetch->invoke($detail, $supplier, 89, 'native-jwt'));
        $runtime->readResponse['data']['list'][] = $rule;
        $result = $fetch->invoke($detail, $supplier, 89, 'native-jwt');
        $this->assertSame('edge.example.test:32022', $result['remote_address']);
        $this->assertSame(32022, $result['port']);
        $this->assertSame(['getNatRules', 'getNatRules'], array_column($runtime->calls, 'method'));
    }

    public function test_native_delete_rejects_default_and_protected_rules_before_writing(): void
    {
        foreach ([
            ['id' => 3, 'name' => '默认', 'is_default' => true, 'can_delete' => false],
            ['id' => 4, 'name' => '业务入口', 'is_default' => false, 'can_delete' => false],
        ] as $rule) {
            $supplier = $this->makeSupplier();
            $service = $this->makeService(931);
            $runtime = $this->makeNativeDriver('native-jwt', [$rule + [
                'protocol' => 'tcp', 'external_address' => '203.0.113.5:10000',
                'external_host' => '203.0.113.5', 'external_port' => '10000', 'internal_port' => '80',
            ]]);
            $detail = Mockery::mock(ServiceDetailService::class);
            $detail->shouldReceive('findUserService')->once()->andReturn($service);
            $detail->shouldReceive('resolveManagedSupplierAndHost')->once()->with($service)->andReturn([$supplier, 89]);
            $detail->shouldReceive('resolveRuntimeCapabilityForSupplier')->once()->with($supplier)->andReturn($runtime);
            $detail->shouldReceive('assertSuccess')->once()->andReturnNull();
            $detail->shouldReceive('extractPayload')->once()->andReturn([
                'protocols' => [['value' => 'tcp', 'label' => 'TCP']],
                'list' => [$rule + [
                    'protocol' => 'tcp', 'external_address' => '203.0.113.5:10000',
                    'external_host' => '203.0.113.5', 'external_port' => '10000', 'internal_port' => '80',
                ]],
            ]);
            $transform = Mockery::mock(ServiceTransformService::class);
            $transform->shouldReceive('canManageService')->once()->with($service)->andReturnTrue();
            $nat = new ServiceNatService(Mockery::mock(OperationLogService::class), $detail, $transform);

            try {
                $nat->deleteNatForwardingForUser(new User, 931, (int) $rule['id']);
                $this->fail('默认或不可删除 NAT 规则不能进入删除分支');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('不能删除', $exception->getMessage());
            }
            $this->assertSame(0, $runtime->deleteCalls, '拒绝必须发生在 deleteNatRule 出站前');
        }
    }

    public function test_regular_editable_rule_can_still_be_deleted(): void
    {
        $supplier = $this->makeSupplier();
        $service = $this->makeService(932);
        $rule = [
            'id' => 9, 'name' => '自定义', 'is_default' => false, 'can_delete' => true,
            'protocol' => 'tcp', 'external_address' => '203.0.113.5:10001',
            'external_host' => '203.0.113.5', 'external_port' => '10001', 'internal_port' => '8080',
        ];
        $runtime = $this->makeNativeDriver('native-jwt', [$rule]);
        $detail = Mockery::mock(ServiceDetailService::class);
        $detail->shouldReceive('findUserService')->twice()->andReturn($service);
        $detail->shouldReceive('resolveManagedSupplierAndHost')->twice()->with($service)->andReturn([$supplier, 89]);
        $detail->shouldReceive('resolveRuntimeCapabilityForSupplier')->twice()->with($supplier)->andReturn($runtime);
        $detail->shouldReceive('assertSuccess')->times(3)->andReturnNull();
        $detail->shouldReceive('extractPayload')->twice()->andReturn([
            'protocols' => [['value' => 'tcp', 'label' => 'TCP']],
            'list' => [$rule],
        ]);
        $transform = Mockery::mock(ServiceTransformService::class);
        $transform->shouldReceive('canManageService')->times(3)->with($service)->andReturnTrue();
        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog')->once();
        $nat = new ServiceNatService($logs, $detail, $transform);

        $result = $nat->deleteNatForwardingForUser(new User, 932, 9);

        $this->assertSame('删除成功', $result['message']);
        $this->assertSame(1, $runtime->deleteCalls);
    }

    public function test_delete_is_fail_closed_when_rule_list_is_empty_or_rule_has_no_id(): void
    {
        foreach ([
            'empty list' => [],
            'rule without id' => [[
                'name' => '无编号规则', 'protocol' => 'tcp', 'external_address' => '203.0.113.5:10002',
                'external_host' => '203.0.113.5', 'external_port' => '10002', 'internal_port' => '22',
                'can_delete' => true, 'is_default' => false,
            ]],
        ] as $case => $rules) {
            $supplier = $this->makeSupplier();
            $service = $this->makeService(933);
            $runtime = $this->makeNativeDriver('native-jwt', $rules);
            $detail = Mockery::mock(ServiceDetailService::class);
            $detail->shouldReceive('findUserService')->once()->andReturn($service);
            $detail->shouldReceive('resolveManagedSupplierAndHost')->once()->with($service)->andReturn([$supplier, 89]);
            $detail->shouldReceive('resolveRuntimeCapabilityForSupplier')->once()->with($supplier)->andReturn($runtime);
            $detail->shouldReceive('assertSuccess')->once()->andReturnNull();
            $detail->shouldReceive('extractPayload')->once()->andReturn([
                'protocols' => [['value' => 'tcp', 'label' => 'TCP']],
                'list' => $rules,
            ]);
            $transform = Mockery::mock(ServiceTransformService::class);
            $transform->shouldReceive('canManageService')->once()->with($service)->andReturnTrue();
            $logs = Mockery::mock(OperationLogService::class);
            $logs->shouldNotReceive('writeServiceConsoleLog');
            $nat = new ServiceNatService($logs, $detail, $transform);

            try {
                $nat->deleteNatForwardingForUser(new User, 933, 12);
                $this->fail($case.' 必须 fail-closed 拒绝删除');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('不存在或不属于当前实例', $exception->getMessage());
            }
            $this->assertSame(0, $runtime->deleteCalls, $case.' 不能触达 deleteNatRule');
        }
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

    /**
     * @param  array<int, array<string, mixed>>  $rules
     */
    private function makeNativeDriver(string $jwt = 'native-jwt', array $rules = []): object
    {
        return new class($jwt, $rules)
        {
            /** @var list<array{method:string, args:array<string, mixed>}> */
            public array $calls = [];

            public int $deleteCalls = 0;

            public array $readResponse;

            public function __construct(public string $jwt, array $rules)
            {
                $this->readResponse = ['status' => 200, 'data' => [
                    'list' => $rules,
                    'protocols' => [['value' => 'tcp', 'label' => 'TCP']],
                    'can_create' => true,
                ]];
            }

            public function login(Supplier $supplier): string
            {
                return $this->jwt;
            }

            public function getNatRules(Supplier $supplier, int $hostId, ?string $jwt = null): array
            {
                $this->calls[] = ['method' => 'getNatRules', 'args' => compact('supplier', 'hostId', 'jwt')];

                return $this->readResponse;
            }

            public function deleteNatRule(Supplier $supplier, int $hostId, int $ruleId, ?string $jwt = null): array
            {
                $this->calls[] = ['method' => 'deleteNatRule', 'args' => compact('supplier', 'hostId', 'ruleId', 'jwt')];
                $this->deleteCalls++;

                return ['status' => 200, 'msg' => '删除成功'];
            }
        };
    }
}
