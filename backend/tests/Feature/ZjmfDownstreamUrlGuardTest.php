<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\ServiceStatus;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\ZjmfUpstream\CreditService;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 下游回推地址（downstream_url）的 SSRF 封堵：三个写入口 + 一个出口。
 *
 * 入口：host/setdownstream、cart/settle 的绑定登记、apply_credit 的回填；
 * 出口：ZjmfDownstreamPushService::send() 推 host/sync。
 *
 * 全部用**字面 IP**（私网 10.0.0.5 / 回环 127.0.0.1 / 公网 93.184.216.34）构造用例，
 * 不走域名解析——Feature 库里的历史数据也可能用域名，而本类不依赖本机 DNS 是否可用。
 */
class ZjmfDownstreamUrlGuardTest extends TestCase
{
    use DatabaseTransactions;

    private const PRIVATE_URL = 'http://10.0.0.5:8080';

    private const LOOPBACK_URL = 'http://127.0.0.1:1';

    private const PUBLIC_URL = 'http://93.184.216.34';

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $productIds = [];

    /** @var list<int> */
    private array $serviceIds = [];

    /** @var list<int> */
    private array $invoiceIds = [];

    protected function tearDown(): void
    {
        // 与 ZjmfUpstreamApiTest 保持一致：绑定行没有随父级级联删除，漏删会留下
        // 引用已不存在 user/service 的孤儿行，污染后续的外键审计断言
        if ($this->serviceIds !== [] || $this->userIds !== []) {
            DB::connection()->table('zjmf_upstream_bindings')
                ->whereIn('service_id', $this->serviceIds)
                ->orWhereIn('user_id', $this->userIds)
                ->delete();
        }

        if ($this->userIds !== []) {
            DB::connection()->table('invoices')->whereIn('user_id', $this->userIds)->delete();
            DB::connection()->table('orders')->whereIn('user_id', $this->userIds)->delete();
        }

        DB::connection()->table('services')->whereIn('id', $this->serviceIds)->delete();
        DB::connection()->table('products')->whereIn('id', $this->productIds)->delete();
        DB::connection()->table('users')->whereIn('id', $this->userIds)->delete();

        parent::tearDown();
    }

    /**
     * 入口一：host/setdownstream 拒绝私网地址且不落库。
     */
    #[Test]
    public function host_setdownstream_rejects_private_target_without_writing_binding(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix);
        $service = $this->createService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $this->postJson('/api/v2/zjmf/host/setdownstream', [
            'id' => (int) $service->id,
            'pid' => 100,
            'downstream_url' => self::PRIVATE_URL,
            'downstream_token' => str_repeat('a', 32),
            'downstream_id' => 4567,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '下游回推地址不可用：不允许指向内网、回环或保留地址');

        // 关键断言：不可用的目标绝不能登记进库，否则后续推送就会打向内网
        $this->assertSame(0, DB::connection()->table('zjmf_upstream_bindings')
            ->where('user_id', (int) $user->id)
            ->where('service_id', (int) $service->id)
            ->count());
    }

    /**
     * 入口一（放行侧）：公网地址照旧登记。
     */
    #[Test]
    public function host_setdownstream_accepts_public_target(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix);
        $service = $this->createService($user, $suffix);
        $jwt = $this->apiJwt($suffix);

        $this->postJson('/api/v2/zjmf/host/setdownstream', [
            'id' => (int) $service->id,
            'pid' => 100,
            'downstream_url' => self::PUBLIC_URL,
            'downstream_token' => str_repeat('b', 32),
            'downstream_id' => 8910,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200);

        $this->assertSame(1, DB::connection()->table('zjmf_upstream_bindings')
            ->where('user_id', (int) $user->id)
            ->where('service_id', (int) $service->id)
            ->where('downstream_url', self::PUBLIC_URL)
            ->count());
    }

    /**
     * 入口二：cart/settle 的绑定登记（原先连 scheme 都不校验）。
     */
    #[Test]
    public function cart_settle_skips_binding_for_private_downstream_url(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix);
        $product = $this->createProduct($suffix);
        $jwt = $this->apiJwt($suffix);

        $response = $this->postJson('/api/v2/zjmf/cart/settle', [
            'cart_data' => [
                'pid' => (int) $product->id,
                'billingcycle' => 'monthly',
                'qty' => 1,
                'host' => 'guard-'.$suffix,
            ],
            'downstream_url' => self::PRIVATE_URL,
            'downstream_token' => str_repeat('c', 32),
            'downstream_id' => 2468,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            // 绑定是旁路能力：地址不可用时只跳过登记，下单主流程必须照常成功
            ->assertJsonPath('status', 200);

        $invoiceId = (int) $response->json('data.invoiceid');
        $this->assertGreaterThan(0, $invoiceId);

        $this->assertSame(0, DB::connection()->table('zjmf_upstream_bindings')
            ->where('user_id', (int) $user->id)
            ->where('invoice_id', $invoiceId)
            ->count());
    }

    /**
     * 入口二（放行侧）：公网地址照旧登记。
     */
    #[Test]
    public function cart_settle_records_binding_for_public_downstream_url(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix);
        $product = $this->createProduct($suffix);
        $jwt = $this->apiJwt($suffix);

        $invoiceId = $this->settle($jwt, $product, self::PUBLIC_URL, $suffix);

        $this->assertSame(1, DB::connection()->table('zjmf_upstream_bindings')
            ->where('user_id', (int) $user->id)
            ->where('invoice_id', $invoiceId)
            ->where('downstream_url', self::PUBLIC_URL)
            ->count());
    }

    /**
     * 入口三：apply_credit 成功分支里的回填。
     *
     * 直接打这条链路（recordDownstream）而不是打整个 /apply_credit：整条命令要满足
     * 余额、账单状态、履约兑现等一串前置，任何一条不满足都会返回 400，把「地址校验
     * 是否生效」这件事淹没掉。这里要钉的是：私网地址只跳过回填、不抛异常（抛了会被
     * 外层「余额支付失败」的 catch 接住，把已成功的支付报成 400）。
     */
    #[Test]
    public function apply_credit_branch_skips_private_downstream_binding_without_throwing(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createApiUser($suffix);
        $invoice = $this->createInvoice($user, $suffix);

        $credit = app(CreditService::class);
        $method = new ReflectionMethod($credit, 'recordDownstream');
        $method->setAccessible(true);

        // 不抛异常 = 支付结果不会被这条校验改写
        $method->invoke($credit, $invoice, [
            'downstream_url' => self::PRIVATE_URL,
            'downstream_token' => str_repeat('d', 32),
            'downstream_id' => 1357,
        ]);

        $this->assertSame(0, DB::connection()->table('zjmf_upstream_bindings')
            ->where('user_id', (int) $user->id)
            ->where('invoice_id', (int) $invoice->id)
            ->count());

        // 阳性对照：公网地址照常回填，说明上面那条不是因为「压根没走这条分支」
        $method->invoke($credit, $invoice, [
            'downstream_url' => self::PUBLIC_URL,
            'downstream_token' => str_repeat('d', 32),
            'downstream_id' => 1357,
        ]);

        $this->assertSame(1, DB::connection()->table('zjmf_upstream_bindings')
            ->where('user_id', (int) $user->id)
            ->where('invoice_id', (int) $invoice->id)
            ->where('downstream_url', self::PUBLIC_URL)
            ->count());
    }

    /**
     * 出口：即使库里躺着改防线之前登记的私网地址（写入口校验管不到），也不得发出请求。
     *
     * 直接调 send() 而不是 pushForService()：后者要先建服务、建绑定，CI 上分片并发时
     * 建绑定会撞锁等待（实测 1205），把「出口有没有拦住」这件事盖掉了。send() 是
     * 唯一真正出网的地方，钉住它就够了。
     */
    #[Test]
    public function send_does_not_post_to_private_downstream_target(): void
    {
        Http::fake();

        $push = app(ZjmfDownstreamPushService::class);
        $method = new ReflectionMethod($push, 'send');
        $method->setAccessible(true);

        $result = $method->invoke($push, self::LOOPBACK_URL.'/api/host/sync', ['id' => 1]);

        $this->assertIsArray($result);
        $this->assertFalse($result['ok']);
        Http::assertNothingSent();
    }

    /**
     * 出口（放行侧）：公网地址照常推送。
     */
    #[Test]
    public function send_posts_to_public_downstream_target(): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'msg' => '更新成功'])]);

        $push = app(ZjmfDownstreamPushService::class);
        $method = new ReflectionMethod($push, 'send');
        $method->setAccessible(true);

        $result = $method->invoke($push, self::PUBLIC_URL.'/api/host/sync', ['id' => 1]);

        $this->assertIsArray($result);
        $this->assertTrue($result['ok']);

        Http::assertSent(static fn ($request): bool => str_starts_with(
            $request->url(),
            self::PUBLIC_URL.'/api/host/sync'
        ));
    }

    private function settle(string $jwt, Product $product, string $downstreamUrl, string $suffix): int
    {
        $invoiceId = (int) $this->postJson('/api/v2/zjmf/cart/settle', [
            'cart_data' => [
                'pid' => (int) $product->id,
                'billingcycle' => 'monthly',
                'qty' => 1,
                'host' => 'guard-'.$suffix,
            ],
            'downstream_url' => $downstreamUrl,
            'downstream_token' => str_repeat('e', 32),
            'downstream_id' => 9753,
        ], ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->json('data.invoiceid');

        $this->assertGreaterThan(0, $invoiceId);

        return (int) $invoiceId;
    }

    private function createProduct(string $suffix): Product
    {
        $product = Product::query()->create([
            'name' => 'Zjmf Url Guard '.$suffix,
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

        return $product;
    }

    private function createApiUser(string $suffix): User
    {
        $user = User::query()->create([
            'email' => 'zjmf-url-guard-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Zjmf Url Guard',
        ]);

        $user->forceFill([
            'api_open' => 1,
            'api_username' => 'zjmfapi_'.$suffix,
            'api_password' => Hash::make('ZjmfApi@123456'),
            'status' => 1,
        ])->save();

        $this->userIds[] = (int) $user->id;

        return $user->refresh();
    }

    private function apiJwt(string $suffix): string
    {
        return (string) $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'zjmfapi_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])->assertOk()->json('jwt');
    }

    private function createService(User $user, string $suffix): Service
    {
        $product = $this->createProduct($suffix);

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Zjmf Url Guard Service '.$suffix,
            'domain' => 'guard-'.$suffix.'.example.com',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [
                'connection_secret' => Crypt::encryptString((string) json_encode([
                    'hostname' => 'guard-panel-'.$suffix.'.example.test',
                    'username' => 'guarduser'.$suffix,
                    'password' => 'GuardPass'.$suffix,
                    'port' => 8443,
                ])),
            ],
            'expires_at' => now()->addDays(30),
            'auto_renew' => 0,
        ]);
        $this->serviceIds[] = (int) $service->id;

        return $service;
    }

    /** 账单只用于承载「回填发生在哪个 invoice 上」这层归属断言。 */
    private function createInvoice(User $user, string $suffix): Invoice
    {
        $product = $this->createProduct($suffix);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVGURD'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'order_id' => null,
            'type' => 'new',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'paid_amount' => '0.00',
            'status' => InvoiceStatus::UNPAID,
        ]);
        $this->invoiceIds[] = (int) $invoice->id;

        return $invoice;
    }
}
