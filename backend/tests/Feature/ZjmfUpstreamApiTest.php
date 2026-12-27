<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\Finance\PaymentService;
use App\Services\Provisioning\ProvisionService;
use App\Services\ZjmfUpstream\DcimService;
use App\Services\ZjmfUpstream\UpstreamProvisionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 上游服务商 API（被魔方财务对接）认证与按钮分发回归测试。
 *
 * 重点回归：登录账号条件必须与鉴权中间件一致（status=1 + api_open=1）。
 * 登录放行而中间件拒绝会形成「登录成功 → 每次请求 405 → 魔方财务强制重登 →
 * 再 405」的死循环，下游表现为对接持续 405。
 */
class ZjmfUpstreamApiTest extends TestCase
{
    // 上游绑定行会被外键审计断言「候选外键无孤儿」，共享测试库不回滚会污染后续运行
    use DatabaseTransactions;

    /** @var list<int> */
    private array $productIds = [];

    /** @var list<int> */
    private array $serviceIds = [];

    /** @var list<int> */
    private array $userIds = [];

    /**
     * 共享测试库上的既有列表类断言按索引取值，残留行会污染它们。
     *
     * 删除顺序按外键依赖：结算类用例会生成账单与订单（invoice 引用 product/order），
     * 必须先清账单与订单，否则 products 删除会被外键阻塞。
     */
    protected function tearDown(): void
    {
        // 绑定行必须显式删：本类的父级数据（user/service/product）已在这里硬删，
        // 而 zjmf_upstream_bindings 没有随父级级联删除。漏删会留下一条引用已不存在
        // user/service 的孤儿行，被 DatabaseEngineeringCommandTest 的
        // db:audit-foreign-keys --strict 判为 candidate_fk 孤儿——而该测试按文件名字母序
        // 排在本类之前，于是表现为「上一轮全绿、下一轮必红」的顺序性失败。
        if ($this->serviceIds !== [] || $this->userIds !== []) {
            DB::connection()->table('zjmf_upstream_bindings')
                ->whereIn('service_id', $this->serviceIds)
                ->orWhereIn('user_id', $this->userIds)
                ->delete();
        }

        if ($this->userIds !== []) {
            DB::connection()->table('invoices')->whereIn('user_id', $this->userIds)->delete();
            DB::connection()->table('orders')->whereIn('user_id', $this->userIds)->delete();
            DB::connection()->table('ticket_replies')->whereIn('user_id', $this->userIds)->delete();
            DB::connection()->table('tickets')->whereIn('user_id', $this->userIds)->delete();
        }

        DB::connection()->table('services')->whereIn('id', $this->serviceIds)->delete();
        DB::connection()->table('products')->whereIn('id', $this->productIds)->delete();
        DB::connection()->table('users')->whereIn('id', $this->userIds)->delete();

        parent::tearDown();
    }

    #[Test]
    public function login_issues_jwt_for_enabled_api_account(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);

        $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'zjmfapi_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonStructure(['jwt']);
    }

    #[Test]
    public function login_rejects_disabled_account_to_avoid_permanent_405_loop(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->createApiUser($suffix, ['status' => 0, 'api_open' => 1]);

        $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'zjmfapi_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])
            ->assertOk()
            ->assertJsonPath('status', 400);
    }

    #[Test]
    public function login_rejects_account_without_api_access(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->createApiUser($suffix, ['status' => 1, 'api_open' => 0]);

        $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'zjmfapi_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])
            ->assertOk()
            ->assertJsonPath('status', 400);
    }

    #[Test]
    public function business_request_with_invalid_jwt_returns_405(): void
    {
        $this->getJson('/api/v2/zjmf/user_info', ['Authorization' => 'Bearer invalid.token.value'])
            ->assertOk()
            ->assertJsonPath('status', 405);
    }

    #[Test]
    public function business_request_with_valid_jwt_passes_authentication(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);

        $jwt = $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'zjmfapi_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])->assertOk()->json('jwt');

        $this->assertIsString($jwt) && $jwt !== '';

        $this->getJson('/api/v2/zjmf/user_info', ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('user.id', (int) $user->id);
    }

    /**
     * JWT 有效期内策略被收紧时，业务请求必须立刻被拒。
     *
     * JWT 生命周期约 2 小时，若只在登录时判定策略，那么「关闭对接 / 凭据过期 /
     * IP 白名单收紧」之后旧 JWT 仍能继续调用上游 —— 关停等于没关。
     */
    #[Test]
    public function policy_change_invalidates_an_already_issued_jwt(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);

        $jwt = $this->apiJwt($suffix);
        $this->getJson('/api/v2/zjmf/user_info', ['Authorization' => 'Bearer '.$jwt])
            ->assertJsonPath('status', 200);

        // 关闭对接后，先前签发的 JWT 立即失效
        $user->forceFill(['api_open' => 0])->save();
        $this->getJson('/api/v2/zjmf/user_info', ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 405);
    }

    #[Test]
    public function expired_credentials_reject_an_already_issued_jwt(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);

        $jwt = $this->apiJwt($suffix);

        $user->forceFill(['api_expires_at' => now()->subMinute()])->save();
        $this->getJson('/api/v2/zjmf/user_info', ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 405);
    }

    #[Test]
    public function ip_allowlist_rejects_an_already_issued_jwt_from_unlisted_address(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);

        $jwt = $this->apiJwt($suffix);

        // 测试请求来自 127.0.0.1，白名单只放行 203.0.113.0/24 → 必须拒绝
        $user->forceFill(['api_ip_allowlist' => ['203.0.113.0/24']])->save();
        $this->getJson('/api/v2/zjmf/user_info', ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 405);

        // 白名单清空后同一 JWT 恢复可用（证明拒绝原因确实是白名单）
        $user->forceFill(['api_ip_allowlist' => null])->save();
        $this->getJson('/api/v2/zjmf/user_info', ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);
    }

    /**
     * 魔方财务对 zjmf_api 产品的全部实例操作都走 /provision/default + func 分发
     * （Host.php: on/off/reboot/hard_off/hard_reboot/vnc/status/reinstall/crack_pass/rescueSystem）。
     * 此前未知 func 一律返回 status=200 静默受理，下游判定成功但什么都没做。
     */
    #[Test]
    public function provision_default_dispatches_power_actions_to_local_console(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $service = $this->createCdnService($user, $suffix);

        $power = $this->createMock(ServicePowerService::class);
        $power->method('powerActionForUser')->willReturn(['message' => '指令已发送']);
        $this->swap(ServicePowerService::class, $power);

        foreach (['on', 'off', 'reboot', 'hard_off', 'hard_reboot'] as $func) {
            $this->postJson('/api/v2/zjmf/provision/default', [
                'id' => (int) $service->id,
                'func' => $func,
            ], ['Authorization' => 'Bearer '.$jwt])
                ->assertOk()
                ->assertJsonPath('status', 200);
        }
    }

    #[Test]
    public function provision_default_status_returns_power_state_payload(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $service = $this->createCdnService($user, $suffix);

        $power = $this->createMock(ServicePowerService::class);
        $power->method('getModuleStatusForUser')->willReturn([
            'status' => 'on',
            'description' => '开机',
            'is_finished' => true,
            'is_success' => true,
        ]);
        $this->swap(ServicePowerService::class, $power);

        // 魔方读取 data.status + data.des（Host.php status 分支）
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'status',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.status', 'on')
            ->assertJsonPath('data.des', '开机');
    }

    #[Test]
    public function provision_default_reinstall_requires_os_parameter(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $service = $this->createCdnService($user, $suffix);

        // 缺 os：明确失败，不再静默受理（走 HTTP 全链路验证协议返回）
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'reinstall',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 400);

        // 带 os：直接验证 service 层分发（HTTP 层依赖已由上一个请求覆盖）
        $power = $this->createMock(ServicePowerService::class);
        $power->expects($this->once())
            ->method('reinstallForUser')
            ->with($this->anything(), (int) $service->id, ['os_id' => '12'])
            ->willReturn(['message' => '重装系统任务已提交']);

        $serviceLayer = new UpstreamProvisionService(
            $this->app->make(ProvisionService::class),
            $power,
        );

        $result = $serviceLayer->execute($user, [
            'id' => (int) $service->id,
            'func' => 'reinstall',
            'os' => '12',
        ]);

        $this->assertSame(200, (int) ($result['status'] ?? 0));
    }

    #[Test]
    public function provision_default_rescue_accepts_both_spellings(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $service = $this->createCdnService($user, $suffix);

        $power = $this->createMock(ServicePowerService::class);
        $power->method('rescueForUser')->willReturn(['message' => '救援模式指令已提交']);
        $this->swap(ServicePowerService::class, $power);

        // 魔方客户端发 rescueSystem；参考服务端拼写为 rescue_system
        foreach (['rescueSystem', 'rescue_system'] as $func) {
            $this->postJson('/api/v2/zjmf/provision/default', [
                'id' => (int) $service->id,
                'func' => $func,
                'system' => '2',
            ], ['Authorization' => 'Bearer '.$jwt])
                ->assertOk()
                ->assertJsonPath('status', 200);
        }
    }

    #[Test]
    public function provision_default_rejects_unknown_func_instead_of_silent_success(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $service = $this->createCdnService($user, $suffix);

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'changePackage',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 400);
    }

    #[Test]
    public function provision_button_dispatches_power_actions(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'zjmfapi_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])->assertOk()->json('jwt');

        $dcim = $this->createMock(DcimService::class);
        $dcim->method('on')->willReturn(['status' => 200, 'msg' => '操作成功']);
        $this->swap(DcimService::class, $dcim);

        $this->postJson('/api/v2/zjmf/provision/button', ['id' => 321, 'func' => 'on'], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);
        $dcim->expects($this->never())->method('off');
    }

    #[Test]
    public function provision_button_rejects_unknown_func(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'zjmfapi_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])->assertOk()->json('jwt');

        $this->postJson('/api/v2/zjmf/provision/button', ['id' => 321, 'func' => 'flow'], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 400);
    }

    #[Test]
    public function host_header_exposes_custom_area_and_login_info_for_cdn_products(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $response = $this->getJson(
            '/api/v2/zjmf/host/header?host_id='.(int) $service->id,
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()->assertJsonPath('status', 200);

        // 自定义 tab：CDN 面板型产品下发「配置信息」区域，格式 [{key,name}]
        $response->assertJsonPath('data.module_client_area.0.key', 'info')
            ->assertJsonPath('data.module_client_area.0.name', '配置信息');

        // 登录信息区：魔方财务模板按 [{name,value}] 渲染
        $mainArea = $response->json('data.module_client_main_area');
        $this->assertIsArray($mainArea);
        $this->assertNotEmpty($mainArea);
        $values = array_column($mainArea, 'value');
        $this->assertContains('cdn-panel-'.$suffix.'.example.test', $values);
        $this->assertContains('cdnuser'.$suffix, $values);
    }

    #[Test]
    public function custom_content_endpoint_returns_html_for_declared_area(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $response = $this->postJson(
            '/api/v2/zjmf/zjmf_api/provision/custom/content',
            ['id' => (int) $service->id, 'key' => 'info'],
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()->assertJsonPath('status', 200);

        $html = (string) $response->json('data.html');
        $this->assertNotSame('', $html);
        $this->assertStringContainsString('cdn-panel-'.$suffix.'.example.test', $html);
        $this->assertStringContainsString('/api/v2/zjmf/provision/custom/'.(int) $service->id, $html);
    }

    #[Test]
    public function custom_content_endpoint_rejects_undeclared_area(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        // key 必须来自 host/header 下发的 module_client_area，未声明的区域不返回内容
        $this->postJson(
            '/api/v2/zjmf/zjmf_api/provision/custom/content',
            ['id' => (int) $service->id, 'key' => 'not_declared'],
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()->assertJsonPath('status', 400);
    }

    #[Test]
    public function host_header_keeps_cloud_products_without_custom_area(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createServiceWithProductType($user, $suffix, 'cloud_server');
        $jwt = $this->apiJwt($suffix);

        // 机房型产品走 /dcim/* 控制接口，不下发自定义区域，避免下游渲染空面板
        $this->getJson(
            '/api/v2/zjmf/host/header?host_id='.(int) $service->id,
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.module_client_area', [])
            ->assertJsonPath('data.module_client_main_area', []);
    }

    #[Test]
    public function host_header_reports_traffic_usage_flag_from_quota(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);

        // 有流量配额 -> 下游展示流量用量；无配额 -> 不展示
        $withQuota = $this->createServiceWithProductType($user, $suffix.'q', 'cloud_server', ['bw_limit' => 500]);
        $withoutQuota = $this->createServiceWithProductType($user, $suffix.'n', 'cloud_server');
        $jwt = $this->apiJwt($suffix);

        $this->getJson(
            '/api/v2/zjmf/host/header?host_id='.(int) $withQuota->id,
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()->assertJsonPath('data.host_data.show_traffic_usage', true);

        $this->getJson(
            '/api/v2/zjmf/host/header?host_id='.(int) $withoutQuota->id,
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()->assertJsonPath('data.host_data.show_traffic_usage', false);
    }

    /**
     * 魔方财务管理端「上游信息」直接读取这些字段且没有空值兜底，
     * 缺失会显示空白并产生 PHP 未定义索引告警。
     */
    #[Test]
    public function host_header_provides_upstream_admin_panel_fields(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $response = $this->getJson(
            '/api/v2/zjmf/host/header?host_id='.(int) $service->id,
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()->assertJsonPath('status', 200);

        // ClientsServicesController 读取的字段必须全部存在（无 ?? 兜底）
        foreach ([
            'regdate', 'domainstatus_desc', 'firstpaymentamount', 'firstpaymentamount_desc',
            'amount_desc', 'promo_code', 'payment', 'payment_zh',
            'billingcycle', 'billingcycle_desc', 'group', 'ocreate_time',
        ] as $key) {
            $this->assertArrayHasKey(
                $key,
                (array) $response->json('data.host_data'),
                "host_data 缺少下游管理端读取的字段：{$key}"
            );
        }

        $response->assertJsonPath('data.host_data.domainstatus', 'Active')
            ->assertJsonPath('data.host_data.domainstatus_desc', '正常')
            ->assertJsonPath('data.host_data.billingcycle', 'monthly')
            ->assertJsonPath('data.host_data.billingcycle_desc', '月付')
            ->assertJsonPath('data.host_data.amount_desc', '30.00');
    }

    /**
     * DCIM 按钮可用性：只声明真正实现的能力，未覆盖的（KVM/iKVM/BMC/流量图）标 off，
     * 避免下游渲染出点了必失败的按钮。
     */
    #[Test]
    public function host_header_declares_dcim_auth_capabilities(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createServiceWithProductType($user, $suffix, 'cloud_server');
        $jwt = $this->apiJwt($suffix);

        $response = $this->getJson(
            '/api/v2/zjmf/host/header?host_id='.(int) $service->id,
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()->assertJsonPath('status', 200);

        $auth = (array) $response->json('data.dcim.auth');
        $this->assertNotEmpty($auth, 'dcim.auth 必须下发，否则下游按全 off 处理');
        foreach (['on', 'off', 'reboot', 'novnc', 'reinstall', 'rescue', 'crack_pass', 'kvm', 'ikvm', 'bmc', 'traffic'] as $action) {
            $this->assertArrayHasKey($action, $auth, "dcim.auth 缺少动作：{$action}");
        }

        // 供应商协议未覆盖的动作必须 off
        $this->assertSame('off', $auth['kvm']);
        $this->assertSame('off', $auth['ikvm']);
        $this->assertSame('off', $auth['bmc']);
        $this->assertSame('off', $auth['traffic']);

        // 重装磁盘格式化开关存在（下游按它决定是否展示该选项）
        $this->assertArrayHasKey('reinstall_format_data_disk', (array) $response->json('data'));
        $this->assertArrayHasKey('flow_packet_use_list', (array) $response->json('data.dcim'));
    }

    /**
     * 魔方下游管理端展示产品名读取 data.products.name（ClientsServicesController），
     * 同步商品消费 data.products / data.product_pricings / data.flag / data.config_groups。
     * 缺少 products 包装会让下游拿到 undefined 索引，表现为「获取不到产品名」。
     */
    #[Test]
    public function get_product_config_wraps_product_for_downstream(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);

        $product = Product::query()->create([
            'custom_display_name' => 'Zjmf Product Name '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $this->getJson('/api/v2/zjmf/cart/get_product_config?pid='.(int) $product->id, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.products.id', (int) $product->id)
            ->assertJsonPath('data.products.name', 'Zjmf Product Name '.$suffix)
            ->assertJsonStructure([
                'data' => [
                    'products',
                    'product_pricings',
                    'flag',
                    'config_groups',
                ],
            ]);
    }

    /**
     * 下游在魔方下单时填的主机名与配置项必须随 settle 进入本地下单，
     * 否则客户选择被静默丢弃、只能按默认值开通。
     */
    #[Test]
    public function cart_settle_passes_downstream_hostname_and_config_options(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);

        $product = Product::query()->create([
            'name' => 'Zjmf Settle Configurable '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [
                [
                    'field' => 'cpu',
                    'option_type' => 6,
                    'sub' => [
                        ['id' => '2', 'option_name_first' => '2', 'option_name' => '2核', 'hidden' => 0],
                    ],
                ],
            ],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $response = $this->postJson('/api/v2/zjmf/cart/settle', [
            'cart_data' => [
                'pid' => (int) $product->id,
                'billingcycle' => 'monthly',
                'qty' => 1,
                'host' => 'downstream-chosen-'.$suffix,
                'password' => 'DownstreamPass123',
                // 键为配置项子项 id（本系统下发的 upstream_id）
                'configoptions' => ['2' => 2],
            ],
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $invoiceId = (int) $response->json('data.invoiceid');
        $this->assertGreaterThan(0, $invoiceId);

        $invoice = Invoice::query()->findOrFail($invoiceId);

        // 主机名归一化后（点转横杠）落进订单配置快照
        $snapshot = (array) $invoice->config_snapshot;
        $this->assertSame('downstream-chosen-'.$suffix, (string) ($snapshot['hostname'] ?? ''));

        // 配置项按 sub id 反查到字段名 cpu 并保留取值
        $order = Order::query()->findOrFail((int) $invoice->order_id);
        $orderSnapshot = (array) $order->config_snapshot;
        $this->assertSame('downstream-chosen-'.$suffix, (string) ($orderSnapshot['hostname'] ?? ''));
        $this->assertSame(2, (int) (($orderSnapshot['cpu'] ?? null) ?? 0), '下游选择的 CPU 配置应传导到订单');
    }

    #[Test]
    public function cart_settle_isolates_identical_configs_between_external_downstream_orders(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);

        $product = Product::query()->create([
            'name' => 'Zjmf Settle Fingerprint '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $cartData = [
            'pid' => (int) $product->id,
            'billingcycle' => 'monthly',
            'qty' => 1,
            'host' => 'same-customer-host-'.$suffix,
            'password' => 'DownstreamPass123',
        ];
        $headers = ['Authorization' => 'Bearer '.$jwt];
        $settle = fn (int $downstreamId): int => (int) $this->postJson('/api/v2/zjmf/cart/settle', [
            'cart_data' => $cartData,
            'downstream_id' => $downstreamId,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->json('data.invoiceid');

        $firstInvoiceId = $settle(10001);
        $sameOrderRetryId = $settle(10001);
        $otherDownstreamOrderId = $settle(10002);

        $this->assertSame($firstInvoiceId, $sameOrderRetryId, '同一外部订单重试必须复用原账单');
        $this->assertNotSame($firstInvoiceId, $otherDownstreamOrderId, '不同外部订单不得因同配置指纹串用未付账单');
        $this->assertSame(2, Invoice::query()->whereIn('id', [$firstInvoiceId, $otherDownstreamOrderId])->count());
    }

    /**
     * 下游管理端手工改绑上游主机后需要重新登记回推目标；
     * 此前该端点为 404（且返回 {code,message} 结构，违反固定 200 约定）。
     */
    #[Test]
    public function host_setdownstream_registers_push_target(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $this->postJson('/api/v2/zjmf/host/setdownstream', [
            'id' => (int) $service->id,
            'pid' => 100,
            // 公网字面 IP：回推地址守卫会解析域名并要求每个地址都属公网，
            // .example.test 解析不出 IP 会被判为不可用
            'downstream_url' => 'http://93.184.216.34',
            'downstream_token' => str_repeat('a', 32),
            'downstream_id' => 4567,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $binding = DB::connection()->table('zjmf_upstream_bindings')
            ->where('user_id', (int) $user->id)
            ->where('service_id', (int) $service->id)
            ->first();

        $this->assertNotNull($binding, '应登记下游回推绑定');
        $this->assertSame('http://93.184.216.34', (string) $binding->downstream_url);
        $this->assertSame(4567, (int) $binding->downstream_id);

        // 非法协议必须拒绝，避免登记出不可用的推送目标
        $this->postJson('/api/v2/zjmf/host/setdownstream', [
            'id' => (int) $service->id,
            'downstream_url' => 'ftp://bad.example.test',
            'downstream_token' => 'x',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 400);
    }

    /**
     * 下游管理端三个面板端点此前均为 404，管理端「上游余额/上游信息/下游汇总」空白。
     */
    #[Test]
    public function admin_panels_return_protocol_payloads(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $this->getJson('/api/v2/zjmf/cart/credit', ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonStructure(['data' => ['balance', 'account' => ['balance', 'currency' => ['code', 'prefix']]]]);

        $this->getJson('/api/v2/zjmf/cart/hostinfo?hostid='.(int) $service->id, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.host_data.id', (int) $service->id);

        $this->getJson('/api/v2/zjmf/cart/summary', ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonStructure(['data' => ['client' => ['host_count', 'active_count', 'agent_count']]]);
    }

    #[Test]
    public function provision_custom_action_is_idempotent_without_controllable_supplier(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        // 服务未接入可控供应商时幂等受理，避免下游因单点失败卡住
        $this->postJson(
            '/api/v2/zjmf/provision/custom/'.(int) $service->id,
            ['func' => 'refresh'],
            ['Authorization' => 'Bearer '.$jwt],
        )->assertOk()->assertJsonPath('status', 200);
    }

    /**
     * 魔方下游暂停走 func=suspend：reason 需透传落库，但 'expired' 是本系统
     * 到期欠费停机的保留标记（写入后会锁死 unsuspend 与自动取消链路），必须转义；
     * 重复暂停（下游重试）幂等成功。
     */
    #[Test]
    public function provision_default_suspend_is_idempotent_and_never_writes_expired_marker(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        // 正常 reason 透传
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
            'reason' => '用户要求暂停',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $service->refresh();
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->status);
        $this->assertSame('用户要求暂停', (string) $service->suspended_reason);

        // 重复暂停（下游重试）幂等成功
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
            'reason' => 'again',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        // 保留字 reason 转义，不得写入 'expired'
        $second = $this->createCdnService($user, $suffix);
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $second->id,
            'func' => 'suspend',
            'reason' => 'expired',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $second->refresh();
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $second->status);
        $this->assertNotSame(Service::SUSPENDED_REASON_EXPIRED, (string) $second->suspended_reason);

        // 转义后下游仍可解除暂停（不会被到期欠费保护拦截）
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $second->id,
            'func' => 'unsuspend',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $second->refresh()->status);
    }

    /**
     * 已到期/已取消的服务不可由下游暂停：魔方对到期服务走 suspend 会静默改写状态，
     * 破坏本系统的到期生命周期（EXPIRED → 自动取消链路）。
     */
    #[Test]
    public function provision_default_suspend_rejects_non_active_service(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $service->forceFill(['status' => ServiceStatus::EXPIRED])->save();
        $jwt = $this->apiJwt($suffix);

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
            'reason' => 'downstream',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 400);

        $this->assertSame(ServiceStatus::EXPIRED, (int) $service->refresh()->status);
    }

    /**
     * OS 配置项必须随 get_product_config 下发：下游购物车的系统选择、
     * 重装列表全部读取该选项（judgeOs / Dcim.php mos）。OS 子项无价时
     * 补 0 价 pricing 行（下游结算按 pricing 行 join 校验子项，缺行 400），
     * 子项名必须两段式 "值|显示名"（下游重装按 explode('|') 取段，缺段报错）。
     */
    #[Test]
    public function get_product_config_syncs_os_options_with_zero_pricings(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);

        $product = Product::query()->create([
            'name' => 'Zjmf Os Options '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [
                [
                    'id' => 11,
                    'field' => 'os',
                    'option_type' => 5,
                    'option_name' => '操作系统',
                    'sub' => [
                        ['id' => 21, 'option_name_first' => 'debian-12', 'option_name' => 'Debian 12', 'hidden' => 0],
                    ],
                ],
            ],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $response = $this->getJson('/api/v2/zjmf/cart/get_product_config?pid='.(int) $product->id, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $options = (array) $response->json('data.config_groups.0.options');
        $this->assertCount(1, $options, 'OS 配置项必须下发，不得被过滤');
        $this->assertSame(5, (int) ($options[0]['option_type'] ?? 0), 'OS 配置项 option_type 必须为 5（judgeOs）');

        $sub = (array) $options[0]['sub'][0];
        $this->assertSame('debian-12|Debian 12', (string) ($sub['option_name'] ?? ''), 'OS 子项名必须两段式 值|显示名');

        $pricing = (array) $sub['pricings'][0];
        $this->assertSame('configoptions', (string) ($pricing['type'] ?? ''));
        $this->assertSame(0, (int) ($pricing['monthly'] ?? -1), '无价 OS 子项必须补 0 价行，否则下游结算 400');
    }

    /**
     * 数量型配置项下发给魔方下游时必须带 unit 与真实 qty_maximum：
     * 下游购物车模板按 {$option.unit} 渲染数量单位（空串 = 下游购买页也没单位），
     * 并对数量型回传值做 min/max 钳制（ConfigOptions::filterConfigOptions）——
     * qty_maximum 传 0 会把客户选的数量钳成 0，等于白买。
     */
    #[Test]
    public function get_product_config_sends_unit_and_qty_maximum_for_quantity_options(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);

        $product = Product::query()->create([
            'name' => 'Zjmf Quantity Options '.$suffix,
            'product_type' => 'web_hosting',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [
                [
                    'id' => 21,
                    'field' => 'quotaflow',
                    'option_type' => 9,
                    'option_mode' => 'range',
                    'option_name' => 'quotaflow|每月流量',
                    'qty_minimum' => 10,
                    'qty_maximum' => 500,
                    'qty_stage' => 1,
                    'hidden' => 0,
                    // 数量型的单价挂在唯一子项上（与魔方一致）；unit 缺失由呈现层兜底
                    'sub' => [
                        [
                            'id' => 210,
                            'config_id' => 21,
                            'option_name' => '流量',
                            'qty_minimum' => 10,
                            'qty_maximum' => 500,
                            'hidden' => 0,
                            'pricing' => ['monthly' => '0.10'],
                        ],
                    ],
                ],
            ],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $response = $this->getJson('/api/v2/zjmf/cart/get_product_config?pid='.(int) $product->id, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $options = (array) $response->json('data.config_groups.0.options');
        $this->assertNotEmpty($options, '数量型配置项必须下发');
        $this->assertSame(4, (int) ($options[0]['option_type'] ?? 0), '数量型同步为 option_type 4（judgeQuantity）');
        $this->assertSame(10, (int) ($options[0]['qty_minimum'] ?? 0));
        $this->assertSame(500, (int) ($options[0]['qty_maximum'] ?? 0), 'qty_maximum 必须透传真实上限，0 会把下游数量钳成 0');
        $this->assertSame('GB', (string) ($options[0]['unit'] ?? ''), 'unit 缺失时按 option_type 兜底为魔方默认单位');
    }

    /**
     * 魔方结算回传 configoption[option_id]=sub_id（Host.php:104-111），
     * 单选型子项 id 是本系统内部标识，必须反查为子项真实值落订单配置，
     * 否则开通后 config 里存的是 901 这类内部 id，控制台/供应商拿到无效取值。
     */
    #[Test]
    public function cart_settle_resolves_select_sub_id_to_real_value(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);

        $product = Product::query()->create([
            'name' => 'Zjmf Settle Sub Resolve '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [
                [
                    'id' => 12,
                    'field' => 'bandwidth',
                    'option_type' => 1,
                    'sub' => [
                        ['id' => 901, 'option_name_first' => '200M', 'option_name' => '200M带宽', 'hidden' => 0],
                    ],
                ],
            ],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $response = $this->postJson('/api/v2/zjmf/cart/settle', [
            'cart_data' => [
                'pid' => (int) $product->id,
                'billingcycle' => 'monthly',
                'qty' => 1,
                'host' => 'sub-resolve-'.$suffix,
                'password' => 'DownstreamPass123',
                'configoptions' => ['901' => 901],
            ],
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $order = Order::query()->findOrFail((int) Invoice::query()->findOrFail((int) $response->json('data.invoiceid'))->order_id);
        $snapshot = (array) $order->config_snapshot;
        $this->assertSame('200M', (string) ($snapshot['bandwidth'] ?? ''), '单选型 sub id 必须反查为子项真实值，不得落内部 id 901');
        $this->assertNotSame('901', (string) ($snapshot['bandwidth'] ?? ''));
    }

    /**
     * 魔方工单投递（ticketDeliver/ticketReplyDeliver）依赖
     * /ticket/create（期望 200 + data.tid）与 /ticket/reply（期望 200）。
     * hostid 即本系统 Service id，tid 即 Ticket id；跨用户越权与已关闭工单必须拒绝。
     */
    #[Test]
    public function ticket_create_and_reply_from_downstream(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $created = $this->postJson('/api/v2/zjmf/ticket/create', [
            'dptid' => 1,
            'hostid' => (int) $service->id,
            'title' => '下游工单 '.$suffix,
            'content' => '实例无法开机，请协助排查',
            'priority' => 3,
            'is_api' => 1,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $tid = (int) $created->json('data.tid');
        $this->assertGreaterThan(0, $tid);

        $ticket = Ticket::query()->findOrFail($tid);
        $this->assertSame((int) $user->id, (int) $ticket->user_id);
        $this->assertSame((int) $service->id, (int) $ticket->service_id);
        $this->assertSame('下游工单 '.$suffix, (string) $ticket->subject);
        $this->assertSame(3, (int) $ticket->priority);
        $this->assertSame(0, (int) $ticket->status);

        $this->postJson('/api/v2/zjmf/ticket/reply', [
            'tid' => $tid,
            'content' => '补充：重启后依旧失败',
            'is_api' => 1,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);
        $this->assertSame(1, (int) $ticket->refresh()->status, '下游回复后工单应进入客户回复状态');

        // 已关闭工单拒绝下游回复
        $ticket->forceFill(['status' => 3])->save();
        $this->postJson('/api/v2/zjmf/ticket/reply', [
            'tid' => $tid,
            'content' => '已关闭仍回复',
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 400);

        // 其他 API 账号不能操作他人服务与工单
        $otherSuffix = bin2hex(random_bytes(4));
        $other = $this->createApiUser($otherSuffix, ['status' => 1, 'api_open' => 1]);
        $otherJwt = $this->apiJwt($otherSuffix);

        $this->postJson('/api/v2/zjmf/ticket/create', [
            'hostid' => (int) $service->id,
            'title' => '越权工单',
            'content' => '不属于我的服务',
        ], ['Authorization' => 'Bearer '.$otherJwt])
            ->assertOk()
            ->assertJsonPath('status', 400);

        $this->postJson('/api/v2/zjmf/ticket/reply', [
            'tid' => $tid,
            'content' => '越权回复',
        ], ['Authorization' => 'Bearer '.$otherJwt])
            ->assertOk()
            ->assertJsonPath('status', 400);
    }

    /**
     * 中间层透传：本服务接入可控供应商时，host/header 必须原样下发供应商的
     * module_button / module_client_area / module_chart / module_client_main_area
     * （对齐魔方财务中间层），下游才能展示最上游的自定义 tab 与按钮。
     */
    #[Test]
    public function host_header_passthroughs_upstream_module_payload(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $areas = $this->createMock(ServiceConsoleAreaService::class);
        $areas->method('passthroughModulePayload')->willReturn([
            'module_button' => ['control' => [['name' => 'restart', 'key' => 'reboot']], 'console' => []],
            'module_client_area' => [['key' => 'custom1', 'name' => '自定义面板']],
            'module_chart' => [['type' => 'charts']],
            'module_client_main_area' => [['name' => '配置信息', 'value' => '透传值']],
            'module_power_status' => true,
            'reinstall_random_port' => true,
        ]);
        $this->swap(ServiceConsoleAreaService::class, $areas);

        $this->getJson('/api/v2/zjmf/host/header?host_id='.(int) $service->id, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.module_client_area.0.key', 'custom1')
            ->assertJsonPath('data.module_client_area.0.name', '自定义面板')
            ->assertJsonPath('data.module_button.control.0.name', 'restart')
            ->assertJsonPath('data.module_client_main_area.0.value', '透传值')
            ->assertJsonPath('data.module_power_status', true)
            ->assertJsonPath('data.reinstall_random_port', true);
    }

    /**
     * 中间层透传：下游按 module_client_area.key 调 /zjmf_api/provision/custom/content
     * 时必须取回供应商面板 HTML（并把下游 api_url 继续下传上游渲染动作地址），
     * 而不是回退到本地 info 区（非 info key 本地渲染会 400）。
     */
    #[Test]
    public function custom_content_passthroughs_upstream_html(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $capturedKey = '';
        $areas = $this->createMock(ServiceConsoleAreaService::class);
        $areas->method('proxyModulePage')->willReturnCallback(
            function (Service $argService, string $areaKey, string $apiUrl) use ($service, &$capturedKey): string {
                $this->assertSame((int) $service->id, (int) $argService->id);
                $capturedKey = $areaKey;

                return '<div data-api-url="'.e($apiUrl).'">upstream panel</div>';
            },
        );
        $this->swap(ServiceConsoleAreaService::class, $areas);

        $downstreamActionUrl = 'https://downstream.example.test/api/v2/zjmf/provision/custom/'.(int) $service->id;
        $this->postJson('/api/v2/zjmf/zjmf_api/provision/custom/content', [
            'id' => (int) $service->id,
            'key' => 'custom1',
            'api_url' => $downstreamActionUrl,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.html', '<div data-api-url="'.e($downstreamActionUrl).'">upstream panel</div>');

        $this->assertSame('custom1', $capturedKey);
    }

    /**
     * 图表端点（魔方 GET /provision/chart/{id}）：服务未接入可控供应商时返回
     * 空列表而非报错，下游按 data.data.list 渲染空图表。
     */
    #[Test]
    public function provision_chart_returns_empty_list_without_controllable_supplier(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $service = $this->createCdnService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $this->getJson('/api/v2/zjmf/provision/chart/'.(int) $service->id.'?start=1700000000000&end=1700086400000', ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.list', []);
    }

    /**
     * cart/stock_control 是魔方结算前的库存闸门（zjmf376 home/CartController
     * 消费 data.product.{qty,stock_control,hidden}）：售罄（stock=0）必须下发
     * stock_control=1 + qty=0，否则下游把售罄商品当不限量继续卖，用户付款后
     * 只能等本系统结算预扣失败再退款。
     */
    #[Test]
    public function stock_control_reports_sold_out_unlimited_and_missing_products(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $auth = ['Authorization' => 'Bearer '.$jwt];

        $soldOut = $this->createStockProduct($suffix.'-soldout', 0, 1);
        $unlimited = $this->createStockProduct($suffix.'-unlimited', -1, 1);
        $stocked = $this->createStockProduct($suffix.'-stocked', 5, 1);
        $offSale = $this->createStockProduct($suffix.'-offsale', 5, 0);

        // 售罄：控制开启、数量 0，下游按缺货拦截
        $this->getJson('/api/v2/zjmf/cart/stock_control?pid='.(int) $soldOut->id, $auth)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.product.qty', 0)
            ->assertJsonPath('data.product.stock_control', 1)
            ->assertJsonPath('data.product.hidden', 0);

        // 不限量（-1）：控制关闭
        $this->getJson('/api/v2/zjmf/cart/stock_control?pid='.(int) $unlimited->id, $auth)
            ->assertOk()
            ->assertJsonPath('data.product.qty', 0)
            ->assertJsonPath('data.product.stock_control', 0);

        // 有限库存：数量与控制标记都下发
        $this->getJson('/api/v2/zjmf/cart/stock_control?pid='.(int) $stocked->id, $auth)
            ->assertOk()
            ->assertJsonPath('data.product.qty', 5)
            ->assertJsonPath('data.product.stock_control', 1);

        // 下架商品：hidden=1，下游据此隐藏本地商品
        $this->getJson('/api/v2/zjmf/cart/stock_control?pid='.(int) $offSale->id, $auth)
            ->assertOk()
            ->assertJsonPath('data.product.hidden', 1);

        // 不存在的商品：空 product，下游按「商品缺货」拦截下单
        $this->getJson('/api/v2/zjmf/cart/stock_control?pid=99999999', $auth)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.product', []);
    }

    /**
     * proinfo 的 stock_control/qty 同样按「stock>=0 才是受控库存」映射：
     * 售罄商品在定时同步里也必须呈现为「受控且数量 0」，让下游收紧库存。
     */
    #[Test]
    public function proinfo_maps_stock_semantics_for_sold_out_products(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $soldOut = $this->createStockProduct($suffix.'-soldout', 0, 1);

        $query = http_build_query(['pids' => [(int) $soldOut->id]]);
        $this->getJson('/api/v2/zjmf/api/product/proinfo?'.$query, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.info.0.id', (int) $soldOut->id)
            ->assertJsonPath('data.info.0.qty', 0)
            ->assertJsonPath('data.info.0.stock_control', 1);
    }

    /**
     * ontrialmax 的 qty 是每用户最大持有数（魔方按 clientscount 判定，0=不限制），
     * 不是库存：把库存数填进去会误限制每人购买台数，售罄 0 反而变「不限购」。
     */
    #[Test]
    public function ontrialmax_qty_is_per_user_limit_and_ignores_stock(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $stocked = $this->createStockProduct($suffix.'-stocked', 3, 1);

        $this->getJson('/api/v2/zjmf/cart/ontrialmax?pid='.(int) $stocked->id, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.product.ontrial', 0)
            ->assertJsonPath('data.product.qty', 0);
    }

    /**
     * 魔方 curlUpload（zjmf376 common.php）上传工单附件时不带任何鉴权头，
     * 端点挂在 zjmf.upstream 组内会得到 405，附件被下游静默丢弃。
     */
    #[Test]
    public function upload_image_accepts_anonymous_attachment_upload(): void
    {
        $response = $this->post('/api/v2/zjmf/upload_image', [
            'file' => UploadedFile::fake()->image('attachment.png', 8, 8),
        ]);

        $response->assertOk()->assertJsonPath('status', 200);
        $savename = (string) $response->json('savename');
        $this->assertNotSame('', $savename);

        File::delete(storage_path('app/private/'.$savename));
    }

    /**
     * apply_credit_limit 的 msg 是下游开通失败的最终展示文案（魔方余额支付
     * 失败后转信用额，再失败则以本响应的 msg 收尾）：必须点明真实原因是余额
     * 不足，不能只说「暂不支持信用额支付」让下游操作者无从排查。
     */
    #[Test]
    public function apply_credit_limit_message_explains_insufficient_balance(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $product = $this->createStockProduct($suffix.'-payable', -1, 1);

        $invoiceId = (int) $this->postJson('/api/v2/zjmf/cart/settle', [
            'cart_data' => [
                'pid' => (int) $product->id,
                'billingcycle' => 'monthly',
                'qty' => 1,
            ],
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->json('data.invoiceid');

        $this->postJson('/api/v2/zjmf/apply_credit_limit', [
            'invoiceid' => $invoiceId,
            'use_credit_limit' => 1,
            'enough' => 0,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '上游账户余额不足，且暂不支持信用额支付，请为对接账户充值后重试');
    }

    /**
     * 魔方 zjmfCurl 的多数调用点带前导斜杠传 path（zjmf376 Host.php 等），
     * 实际请求路径形如 /api/v2/zjmf//user_info；未经过反代折叠时路由也必须命中。
     */
    #[Test]
    public function double_slash_paths_are_normalized_before_routing(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $auth = ['Authorization' => 'Bearer '.$jwt];

        $this->getJson('/api/v2/zjmf//user_info', $auth)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('user.id', (int) $user->id);

        $this->postJson('/api/v2/zjmf//cart/clear', ['downstream_id' => 123], $auth)
            ->assertOk()
            ->assertJsonPath('status', 200);
    }

    /**
     * 商品同步的 host 字段必须是合法 JSON：魔方 json_decode 后直接取 ["show"]，
     * 空串会在下游触发 null 数组访问告警。
     */
    #[Test]
    public function get_product_config_returns_parsable_host_json(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $product = $this->createStockProduct($suffix.'-host', -1, 1);

        $response = $this->getJson('/api/v2/zjmf/cart/get_product_config?pid='.(int) $product->id, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $host = (string) $response->json('data.products.host');
        $decoded = json_decode($host, true);
        $this->assertIsArray($decoded, 'host 必须是可 json_decode 的字符串');
        $this->assertSame(0, (int) ($decoded['show'] ?? -1));
    }

    /**
     * 上游要求二次验证时操作并未受理：魔方对 status=200 一律判定成功，
     * reinstall / crack_pass / rescue 都必须明确返回 400 + 尚未受理说明。
     */
    #[Test]
    public function provision_default_second_verify_is_not_reported_as_accepted(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $service = $this->createCdnService($user, $suffix);
        $headers = ['Authorization' => 'Bearer '.$jwt];

        $power = $this->createMock(ServicePowerService::class);
        $power->expects($this->once())
            ->method('reinstallForUser')
            ->willReturn(['message' => '请先完成二次验证', 'second_verify' => ['required' => true]]);
        $power->expects($this->once())
            ->method('resetPasswordForUser')
            ->willReturn(['message' => '请先完成二次验证', 'second_verify' => ['required' => true]]);
        $power->expects($this->once())
            ->method('rescueForUser')
            ->willReturn(['message' => '请先完成二次验证', 'second_verify' => ['required' => true]]);
        $this->swap(ServicePowerService::class, $power);

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'reinstall',
            'os' => '12',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '上游要求二次验证，重装尚未受理');

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'crack_pass',
            'password' => 'NewPass@123456',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '上游要求二次验证，改密尚未受理');

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'rescueSystem',
            'system' => '2',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '上游要求二次验证，救援尚未受理');
    }

    /**
     * 余额支付成功但新购服务尚未生成：不得回 1001 让下游回填 dcimid 并当作开通完成；
     * 已付重试仍只做原账单核对（不重复扣款），服务生成后才按原语义回 1001。
     */
    #[Test]
    public function apply_credit_does_not_report_unfulfilled_new_purchase_as_paid_success(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $headers = ['Authorization' => 'Bearer '.$jwt];

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVUP-'.$suffix,
            'user_id' => (int) $user->id,
            'type' => 'new',
            'amount' => '30.00',
            'status' => InvoiceStatus::UNPAID,
            'billing_cycle' => 'monthly',
        ]);

        $payment = $this->createMock(PaymentService::class);
        $payment->expects($this->once())
            ->method('payByBalance')
            ->willReturnCallback(function (Invoice $paid): Invoice {
                $paid->forceFill(['status' => InvoiceStatus::PAID, 'paid_at' => now()])->save();

                return $paid;
            });
        $this->swap(PaymentService::class, $payment);

        $payload = ['invoiceid' => (int) $invoice->id, 'use_credit' => 1, 'enough' => 1];

        // 支付已完成但服务未生成：明确 400 + 可读原因，不能回 1001
        $this->postJson('/api/v2/zjmf/apply_credit', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '账单已支付，服务尚未生成，请重试原账单')
            ->assertJsonPath('data.invoiceid', (int) $invoice->id);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->refresh()->status);

        // 已付重试不重复扣款，仍提示原账单待履约
        $this->postJson('/api/v2/zjmf/apply_credit', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '账单已支付，服务尚未生成，请重试原账单');

        // 服务真正生成后，已付账单重试按原合同语义回 1001 + hostid
        $service = $this->createServiceWithProductType($user, $suffix, ProductType::CLOUD_SERVER);
        $invoice->forceFill(['service_id' => (int) $service->id])->save();

        $this->postJson('/api/v2/zjmf/apply_credit', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 1001)
            ->assertJsonPath('msg', '支付完成')
            ->assertJsonPath('data.hostid', [(int) $service->id])
            ->assertJsonPath('data.invoiceid', (int) $invoice->id);
    }

    /**
     * 续费账单已支付但尚未履约：apply_credit / pay 都不得回 1001；
     * 续期真正履约后，已付重试（含历史 /pay 通道）仍回 1001。
     */
    #[Test]
    public function apply_credit_waits_for_renew_fulfillment_before_reporting_paid_success(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $headers = ['Authorization' => 'Bearer '.$jwt];
        $service = $this->createCdnService($user, $suffix);
        $service->forceFill(['expires_at' => now()->addMonth()])->save();

        $invoiceId = (int) $this->postJson('/api/v2/zjmf/host/renew', [
            'hostid' => (int) $service->id,
            'billingcycles' => 'monthly',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->json('data.invoiceid');
        $this->assertGreaterThan(0, $invoiceId);

        $payment = $this->createMock(PaymentService::class);
        $payment->expects($this->once())
            ->method('payByBalance')
            ->willReturnCallback(function (Invoice $paid): Invoice {
                $paid->forceFill(['status' => InvoiceStatus::PAID, 'paid_at' => now()])->save();

                return $paid;
            });
        $this->swap(PaymentService::class, $payment);

        // 已扣款但续期尚未完成：400 且带原账单号，不能回 1001
        $this->postJson('/api/v2/zjmf/apply_credit', [
            'invoiceid' => $invoiceId,
            'use_credit' => 1,
            'enough' => 1,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '续费账单已支付，尚未履约，请勿重复支付')
            ->assertJsonPath('data.invoiceid', $invoiceId);

        // 已付重试同样 400，不重复扣款
        $this->postJson('/api/v2/zjmf/apply_credit', [
            'invoiceid' => $invoiceId,
            'use_credit' => 1,
            'enough' => 1,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400);

        // 续期履约完成（写入续费履约记录）后，已付重试才回 1001
        $service->refresh();
        $provisionData = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $provisionData['last_renew_invoice_id'] = $invoiceId;
        $service->forceFill(['provision_data' => $provisionData])->save();

        $this->postJson('/api/v2/zjmf/apply_credit', [
            'invoiceid' => $invoiceId,
            'use_credit' => 1,
            'enough' => 1,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 1001)
            ->assertJsonPath('msg', '支付完成')
            ->assertJsonPath('data.hostid', [(int) $service->id])
            ->assertJsonPath('data.invoiceid', $invoiceId);

        // 历史 /pay 续费通道复用同一服务入口，保持同样语义
        $this->postJson('/api/v2/zjmf/pay', [
            'invoiceid' => $invoiceId,
            'use_credit' => 1,
            'enough' => 1,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 1001)
            ->assertJsonPath('data.hostid', [(int) $service->id]);
    }

    /**
     * /host/renew 命中已支付的待履约续费账单时不能退回「续费账单已创建」200，
     * 否则下游会再次支付同一账单或把未生效的续期当成功；未付款正常建单保持 200。
     */
    #[Test]
    public function host_renew_reports_paid_unfulfilled_invoice_as_pending_instead_of_created_success(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix, ['status' => 1, 'api_open' => 1]);
        $jwt = $this->apiJwt($suffix);
        $headers = ['Authorization' => 'Bearer '.$jwt];
        $service = $this->createCdnService($user, $suffix);
        $service->forceFill(['expires_at' => now()->addMonth()])->save();

        $invoiceId = (int) $this->postJson('/api/v2/zjmf/host/renew', [
            'hostid' => (int) $service->id,
            'billingcycles' => 'monthly',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '续费账单已创建')
            ->json('data.invoiceid');
        $this->assertGreaterThan(0, $invoiceId);

        $invoice = Invoice::query()->findOrFail($invoiceId);
        $invoice->forceFill(['status' => InvoiceStatus::PAID, 'paid_at' => now()])->save();

        $this->postJson('/api/v2/zjmf/host/renew', [
            'hostid' => (int) $service->id,
            'billingcycles' => 'monthly',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '该周期已有已支付的续费账单，尚未履约，请勿重复支付')
            ->assertJsonPath('data.invoiceid', $invoiceId);
    }

    private function createStockProduct(string $nameSuffix, int $stock, int $status): Product
    {
        $product = Product::query()->create([
            'name' => 'Zjmf Stock '.$nameSuffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => $stock,
            'status' => $status,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        return $product;
    }

    private function apiJwt(string $suffix): string
    {
        return (string) $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'zjmfapi_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])->assertOk()->json('jwt');
    }

    private function createCdnService(User $user, string $suffix): Service
    {
        return $this->createServiceWithProductType($user, $suffix, ProductType::CDN);
    }

    /**
     * @param  array<string, mixed>  $provisionOverrides
     */
    private function createServiceWithProductType(
        User $user,
        string $suffix,
        string $productType,
        array $provisionOverrides = [],
    ): Service {
        $product = Product::query()->create([
            'name' => 'Zjmf Upstream '.$productType.' '.$suffix,
            'product_type' => $productType,
            'pricing' => ['monthly' => '30.00'],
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
            'name' => 'Zjmf Upstream Service '.$suffix,
            'domain' => 'cdn-'.$suffix.'.example.com',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => array_merge([
                'connection_secret' => Crypt::encryptString((string) json_encode([
                    'hostname' => 'cdn-panel-'.$suffix.'.example.test',
                    'username' => 'cdnuser'.$suffix,
                    'password' => 'CdnPass'.$suffix,
                    'port' => 8443,
                    'internal_ip' => '',
                ])),
            ], $provisionOverrides),
            'expires_at' => Carbon::parse('2026-12-20 00:00:00'),
            'auto_renew' => 0,
        ]);
        $this->serviceIds[] = (int) $service->id;

        return $service;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createApiUser(string $suffix, array $overrides): User
    {
        $user = User::query()->create([
            'email' => 'zjmfapi-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Zjmf Upstream Api',
        ]);

        $user->forceFill([
            'api_open' => (int) ($overrides['api_open'] ?? 1),
            'api_username' => 'zjmfapi_'.$suffix,
            'api_password' => Hash::make('ZjmfApi@123456'),
            'status' => (int) ($overrides['status'] ?? 1),
        ])->save();
        $this->userIds[] = (int) $user->id;

        return $user->refresh();
    }
}
