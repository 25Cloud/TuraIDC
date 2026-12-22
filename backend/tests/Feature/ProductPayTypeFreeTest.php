<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Http\Resources\Site\V2\SiteProductDetailResource;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\Site\SiteProductQuoteService;
use App\Services\System\OperationLogService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 免费领取（pay_type=free）：
 * - 购买页周期按钮只有一条 free（0 元），走既有零元账单直接收口链路；
 * - quote 对 free 周期 0 元（不计配置项与设置费）；
 * - free 周期只属于 pay_type=free 的商品，付费商品带 free 进来必须拒绝（否则 0 元买走付费商品）。
 */
class ProductPayTypeFreeTest extends TestCase
{
    /** @var list<int> */
    private array $productIds = [];

    /** @var list<int> */
    private array $userIds = [];

    protected function tearDown(): void
    {
        if ($this->userIds !== []) {
            DB::table('invoices')->whereIn('user_id', $this->userIds)->delete();
            DB::table('users')->whereIn('id', $this->userIds)->delete();
        }

        if ($this->productIds !== []) {
            DB::table('products')->whereIn('id', $this->productIds)->delete();
        }

        parent::tearDown();
    }

    public function test_free_product_entries_and_quote(): void
    {
        $product = Product::query()->create([
            'name' => 'free-claim-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90', 'one_time' => '199.00'],
            'setup_fee' => '5.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
            'pay_type' => 'free',
        ]);
        $this->productIds[] = (int) $product->id;

        // pricing_entries：单条 free，0 元，定价区周期价与设置费都不生效
        $resource = new SiteProductDetailResource($product);
        $payload = $resource->toArray(request());
        $entries = $payload['pricing_entries'] ?? [];

        $this->assertCount(1, $entries);
        $this->assertSame('free', $entries[0]['cycle']);
        $this->assertSame('0.00', $entries[0]['amount']);
        $this->assertSame('0.00', $entries[0]['total_amount']);

        // quote：free 周期 0 元（不计配置项与设置费）
        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'free', [], 1);
        $this->assertSame('0.00', $quote['total_amount']);

        // 一次性买断：价格直接读商品 pricing.one_time（不会被 RENEWABLE 白名单过滤掉）
        $product->forceFill(['pay_type' => 'onetime'])->save();
        $onetimeEntries = (new SiteProductDetailResource($product->fresh()))->toArray(request())['pricing_entries'] ?? [];
        $this->assertCount(1, $onetimeEntries);
        $this->assertSame('one_time', $onetimeEntries[0]['cycle']);
        $this->assertSame('199.00', $onetimeEntries[0]['amount']);
        $this->assertSame('204.00', $onetimeEntries[0]['total_amount']);
    }

    public function test_paid_product_rejects_free_billing_cycle_in_quote(): void
    {
        $product = $this->makePaidProduct();
        $checkout = app(CheckoutService::class);

        // 付费商品带 free 周期：不能得到 0 元报价
        try {
            $checkout->quote($product, 'free', [], 1);
            $this->fail('付费商品使用 free 计费周期时应拒绝报价');
        } catch (BusinessException $exception) {
            $this->assertSame('无效的计费周期', $exception->getMessage());
        }

        // 正常周期的报价不受影响
        $quote = $checkout->quote($product, 'monthly', [], 1);
        $this->assertSame('9.90', $quote['total_amount']);
    }

    public function test_site_quote_service_rejects_free_cycle_for_paid_product(): void
    {
        $product = $this->makePaidProduct();
        $user = $this->makeUser();
        $quoteService = app(SiteProductQuoteService::class);

        // 站点报价接口（POST /api/v2/site/products/{id}/quote）委托给该服务：访客与登录用户两条路径都要拦
        $calls = [
            fn () => $quoteService->quote($product, ['billing_cycle' => 'free']),
            fn () => $quoteService->quoteForUser($product, ['billing_cycle' => 'free'], $user),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('付费商品使用 free 计费周期时站点报价应失败，而不是返回 0 元报价');
            } catch (BusinessException $exception) {
                $this->assertSame('无效的计费周期', $exception->getMessage());
            }
        }
    }

    public function test_checkout_create_rejects_free_cycle_for_paid_product(): void
    {
        $user = $this->makeUser();
        $product = $this->makePaidProduct();
        $checkout = $this->makeCheckoutService();
        $suffix = bin2hex(random_bytes(4));

        try {
            $checkout->create((int) $user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => 'free',
                'quantity' => 1,
                'config' => [],
                'quote_token' => 'forged-free-claim-token',
            ], [
                'idempotency_key' => 'free-claim-paid-'.$suffix,
                'trace_id' => 'trace-free-claim-paid-'.$suffix,
            ]);

            $this->fail('付费商品使用 free 计费周期时下单应被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('无效的计费周期', $exception->getMessage());
        }

        $this->assertSame(0, Invoice::query()->where('user_id', (int) $user->id)->count());
    }

    /**
     * 付费商品：pay_type=recurring，有月付价；free 周期不属于它。
     */
    private function makePaidProduct(): Product
    {
        $product = Product::query()->create([
            'name' => 'paid-product-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
            'pay_type' => 'recurring',
        ]);
        $this->productIds[] = (int) $product->id;

        return $product;
    }

    private function makeUser(): User
    {
        $user = User::query()->create([
            'username' => 'free-claim-'.bin2hex(random_bytes(4)),
            'password' => 'Temp@123456',
            'email' => 'free-claim-'.bin2hex(random_bytes(4)).'@example.com',
            'status' => 1,
        ]);
        $this->userIds[] = (int) $user->id;

        return $user;
    }

    private function makeCheckoutService(): CheckoutService
    {
        $productCatalogService = $this->createMock(ProductCatalogService::class);
        $productCatalogService->method('assertProductCanBeProvisioned');

        $couponService = $this->createMock(CouponService::class);
        $couponService->method('reserveOwnedCouponForInvoice')->willReturn([]);

        $operationLogService = $this->createMock(OperationLogService::class);
        $operationLogService->method('write');

        $adminOrderNotificationService = $this->createMock(AdminOrderNotificationService::class);
        $adminOrderNotificationService->method('notifyInvoicePaidAfterResponse');

        return new CheckoutService(
            new InvoiceService,
            $this->createMock(PaymentService::class),
            $productCatalogService,
            new CheckoutSecurityService,
            $couponService,
            $operationLogService,
            $adminOrderNotificationService,
        );
    }
}
