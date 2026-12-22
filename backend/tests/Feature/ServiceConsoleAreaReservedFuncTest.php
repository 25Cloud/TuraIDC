<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use App\Services\ClientServiceConsole\ServiceConsoleAssetService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ZjmfUpstream\PushService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * 自定义面板不得回发内置 tab 专用的保留 func。
 *
 * 背景：控制台「自定义面板」有两条通道把请求体原样转给上游 /provision/custom/{hostId}——
 *   入口 1（免登录、凭票据）：POST /api/v2/client/services/{service}/console-area/actions
 *   入口 2（ZJMF 上游协议）：POST /api/v2/zjmf/provision/custom/{id}
 * 两条通道都只校验「服务属于当前用户」，不看请求体；插件层 ZjmfSecurityService 也只校验
 * endpoint 路径。于是把 func 换成安全组 / NAT 专用端点的字面量，就能跳过那些端点里的
 * 归属断言，删改同主机上他人的安全组或端口转发。
 *
 * 因此 ServiceConsoleAreaService 增加了 RESERVED_AREA_FUNCS 黑名单，两个入口都在**自己的
 * try 之外**调用校验。本用例锁住三件事：
 *   1. 两条入口对保留 func 都必须拒绝，且一个上游请求都不发（Http::fake 记账）；
 *   2. 拒绝必须「露头」——票据入口不能被自己的 catch 换成 422 回包，ZJMF 入口不能让
 *      PushService 走「status 200 操作成功」的兜底；
 *   3. 阳性对照：非保留 func 的自定义模块照常转发，黑名单不能把整个面板打死。
 *
 * 入口 1 要按票据反查服务行（ServiceConsoleAreaService::resolveTicketService 直接查库），
 * 入口 2 的 PushService 也要按 user_id 反查服务，因此本用例是**连库**的 Feature 测试：
 * 用 DatabaseTransactions 包住，所有行都在事务里回滚。上游 HTTP 一律 Http::fake 拦截，
 * 不会真的外呼。
 */
class ServiceConsoleAreaReservedFuncTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 入口 1：保留 func 必须被拒，且不发上游请求。
     *
     * 直接驱动服务层而不是只测私有校验方法，是为了锁住「校验发生在 try 之外」这一位置：
     * 放进 try 的话这里拿到的是 ['status' => 422, 'msg' => '操作失败，请稍后重试'] 而不是异常。
     */
    #[Test]
    public function ticket_entry_rejects_reserved_funcs_without_touching_upstream(): void
    {
        foreach (['delNatAcl', 'delSecurityGroup', 'DeleteFirewallRule', 'linkSecurityGroup'] as $func) {
            [$user, $service] = $this->makeUserAndService();
            $runtime = $this->makeFakeRuntime();
            $area = $this->makeAreaService($runtime);
            $ticket = $this->issueTicket($user, $service);

            Http::fake(['*' => Http::response(['status' => 200, 'msg' => '不该被调用'], 200)]);

            $thrown = null;

            try {
                $area->submitAreaActionForTicket($ticket, (int) $service->id, [
                    'func' => $func,
                    'id' => '9001',
                ]);
            } catch (\Throwable $exception) {
                $thrown = $exception;
            }

            $this->assertInstanceOf(BusinessException::class, $thrown, "票据入口必须拒绝保留 func：{$func}");
            $this->assertSame(40300, $thrown->getErrorCode(), '拒绝响应的错误码应为 40300');
            $this->assertSame('该操作只能在对应的管理页面发起', $thrown->getMessage());

            // 一个上游请求都不许发：Http 记账为空，运行时桩也没被调用过
            Http::assertNothingSent();
            $this->assertSame([], $runtime->calls, "保留 func 不得转发上游：{$func}");
        }
    }

    /**
     * 入口 1 走真实路由与控制器：iframe 拿到的必须是拒绝回包，不是上游结果。
     *
     * 控制器会把服务层异常统一转成 {status: 403, msg: …}。这条断言同时区分两种错误实现：
     * 校验缺失 → 上游桩返回 status 200；校验塞进 try → 服务层自己回 status 422。
     */
    #[Test]
    public function ticket_entry_route_returns_rejection_instead_of_upstream_result(): void
    {
        [$user, $service] = $this->makeUserAndService();
        $runtime = $this->makeFakeRuntime();
        $ticket = $this->issueTicket($user, $service);

        // 控制器构造 ClientServiceConsoleService 时会解析 ServiceDetailService，
        // 这里把 mock 塞进容器即可让整条链用上桩（两者都不是 singleton，按需新建）。
        $this->instance(ServiceDetailService::class, $this->makeDetailService($runtime));

        Http::fake(['*' => Http::response(['status' => 200, 'msg' => '不该被调用'], 200)]);

        $this->postJson(
            '/api/v2/client/services/'.(int) $service->id.'/console-area/actions?ticket='.rawurlencode($ticket),
            ['func' => 'delNatAcl', 'id' => '9001'],
        )->assertOk()->assertJsonPath('status', 403);

        Http::assertNothingSent();
        $this->assertSame([], $runtime->calls);
    }

    /**
     * 入口 2：同样的 func 经 PushService::provisionCustom 必须被拒。
     *
     * 若校验被塞进 proxyModuleAction 的 try，catch 会返回 null，PushService 随即走
     * 「status 200 操作成功」的幂等兜底——攻击者收到成功、实际什么都没转发。所以这里
     * 断言的是「抛异常露头」，而不是任意一个可接受的返回值。
     */
    #[Test]
    public function zjmf_entry_rejects_reserved_funcs_without_touching_upstream(): void
    {
        foreach (['delNatAcl', 'DelNatAcl', 'delSecurityGroup'] as $func) {
            [$user, $service] = $this->makeUserAndService();
            $runtime = $this->makeFakeRuntime();
            $push = new PushService($this->makeAreaService($runtime));

            Http::fake(['*' => Http::response(['status' => 200, 'msg' => '不该被调用'], 200)]);

            $thrown = null;
            $result = null;

            try {
                $result = $push->provisionCustom($user, (int) $service->id, [
                    'id' => (int) $service->id,
                    'func' => $func,
                    'natid' => '9001',
                ]);
            } catch (\Throwable $exception) {
                $thrown = $exception;
            }

            $this->assertInstanceOf(BusinessException::class, $thrown, "ZJMF 入口必须拒绝保留 func：{$func}");
            $this->assertSame(40300, $thrown->getErrorCode());
            $this->assertNull($result, '被拒时不得回出 status 200 的幂等兜底');

            Http::assertNothingSent();
            $this->assertSame([], $runtime->calls, "保留 func 不得转发上游：{$func}");
        }
    }

    /**
     * 阳性对照：非保留 func（商家真正的自定义模块）照常转发，两条入口都不能被误杀。
     */
    #[Test]
    public function ordinary_custom_module_func_still_reaches_upstream(): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'msg' => '上游已受理'], 200)]);

        // 入口 1
        [$user, $service] = $this->makeUserAndService();
        $runtime = $this->makeFakeRuntime();
        $area = $this->makeAreaService($runtime);
        $ticket = $this->issueTicket($user, $service);

        $result = $area->submitAreaActionForTicket($ticket, (int) $service->id, ['func' => 'getAreaInfo']);

        $this->assertSame('上游已受理', $result['msg'] ?? null, '正常自定义模块应原样拿到上游结果');
        $this->assertCount(1, $runtime->calls, '正常自定义模块必须真的转发上游');
        $this->assertSame('getAreaInfo', $runtime->calls[0]['data']['func']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/provision/custom/'));

        // 入口 2
        $runtime2 = $this->makeFakeRuntime();
        $push = new PushService($this->makeAreaService($runtime2));

        $result2 = $push->provisionCustom($user, (int) $service->id, ['func' => 'getAreaInfo']);

        $this->assertSame('上游已受理', $result2['msg'] ?? null, 'ZJMF 入口同样应转发正常自定义模块');
        $this->assertCount(1, $runtime2->calls);
        Http::assertSentCount(2);
    }

    /**
     * 非 func 型载荷（字段缺失或不是字符串）直接放行，不产生误伤。
     */
    #[Test]
    public function payload_without_func_field_is_not_rejected(): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'msg' => '上游已受理'], 200)]);

        [$user, $service] = $this->makeUserAndService();
        $runtime = $this->makeFakeRuntime();
        $area = $this->makeAreaService($runtime);
        $ticket = $this->issueTicket($user, $service);

        // 字段缺失
        $missing = $area->submitAreaActionForTicket($ticket, (int) $service->id, ['action' => 'refresh']);
        $this->assertSame('上游已受理', $missing['msg'] ?? null);

        // func 存在但不是字符串（上游面板里 select 多选可能提交数组）
        $notString = $area->submitAreaActionForTicket($ticket, (int) $service->id, ['func' => 123]);
        $this->assertSame('上游已受理', $notString['msg'] ?? null);

        $this->assertCount(2, $runtime->calls, '非 func 型载荷不得被拦下');
        Http::assertSentCount(2);
    }

    /**
     * 上游运行时桩：只实现 post（不实现 submitCustomModuleAction / ProvidesLocalConsoleActions），
     * 让服务层走「原生 post」分支；真正发请求走 Laravel Http 客户端，便于 Http::fake 记账。
     */
    private function makeFakeRuntime(): object
    {
        return new class
        {
            /** @var array<int, array{endpoint: string, data: array<string, mixed>}> */
            public array $calls = [];

            /**
             * @param  array<string, mixed>  $data
             * @param  array<int, string>  $headers
             * @return array<string, mixed>
             */
            public function post(Supplier $supplier, string $endpoint, array $data, ?string $jwt = null, array $headers = []): array
            {
                $this->calls[] = ['endpoint' => $endpoint, 'data' => $data];

                Http::asForm()->post($endpoint, $data);

                return ['status' => 200, 'msg' => '上游已受理', 'data' => []];
            }
        };
    }

    private function makeDetailService(object $runtime): ServiceDetailService
    {
        $detailService = $this->getMockBuilder(ServiceDetailService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['resolveUpstreamContext', 'resolveSupplierRootUrl', 'canManageService'])
            ->getMock();

        $detailService->method('resolveUpstreamContext')->willReturn([$runtime, new Supplier, 4242, 'jwt-token']);
        $detailService->method('resolveSupplierRootUrl')->willReturn('https://upstream.example.test');
        $detailService->method('canManageService')->willReturn(true);

        return $detailService;
    }

    private function makeAreaService(object $runtime): ServiceConsoleAreaService
    {
        return new ServiceConsoleAreaService($this->makeDetailService($runtime), new ServiceConsoleAssetService);
    }

    /**
     * 按服务层的真实口径写票据缓存（前缀从常量取，改了常量这里跟着走）。
     */
    private function issueTicket(User $user, Service $service): string
    {
        $prefix = (string) (new ReflectionClass(ServiceConsoleAreaService::class))
            ->getConstant('AREA_TICKET_CACHE_PREFIX');

        $ticket = 'RESERVEDFUNC'.bin2hex(random_bytes(6));
        Cache::put(
            $prefix.$ticket,
            ['user_id' => (int) $user->id, 'service_id' => (int) $service->id],
            now()->addSeconds(600)
        );

        return $ticket;
    }

    /**
     * @return array{0: User, 1: Service}
     */
    private function makeUserAndService(): array
    {
        $suffix = bin2hex(random_bytes(4));

        $user = User::query()->create([
            'email' => 'reserved-func-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => '保留 func 测试',
        ]);

        $product = Product::query()->create([
            'name' => '保留 func 产品 '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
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
            'name' => '保留 func 服务 '.$suffix,
            'domain' => 'reserved-'.$suffix.'.example.com',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            // 用相对时间，避免固定日期随系统时间漂移成「已过期」而影响服务状态判定
            'expires_at' => Carbon::now()->addMonth(),
            'auto_renew' => 0,
        ]);

        return [$user->refresh(), $service];
    }
}
