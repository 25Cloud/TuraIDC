<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Exceptions\BusinessException;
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
use App\Services\System\OperationLogService;
use Tests\TestCase;

/**
 * 下单幂等 / 指纹去重防护：
 * 1. 指纹命中只能复用「仍可支付」的账单，已支付账单不得当作新下单结果返回；
 * 2. 幂等键撞唯一索引时不能冒 500，要回落成既有账单或明确的业务错误。
 */
class CheckoutIdempotencyGuardTest extends TestCase
{
    public function test_fingerprint_reuse_skips_already_paid_invoice(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUser($suffix);
        $product = $this->createProduct('指纹去重商品 '.$suffix);
        $checkout = $this->makeCheckoutService();

        $first = $this->createInvoice($checkout, $user, $product, 'idem-guard-r2-first-'.$suffix);

        // 首单付款完成：这张账单已经代表一次完成的交易
        $first->forceFill([
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
        ])->save();
        $this->assertSame(InvoiceStatus::PAID, (int) $first->fresh()->status);

        // 3 分钟内同用户、同商品、同配置、同周期再下单（不同幂等键 → 必然走指纹去重分支）
        $second = $this->createInvoice($checkout, $user, $product, 'idem-guard-r2-second-'.$suffix);

        $this->assertNotSame((int) $first->id, (int) $second->id, '已支付账单不能被指纹去重当作新下单结果复用');
        $this->assertSame(InvoiceStatus::UNPAID, (int) $second->fresh()->status);
        $this->assertSame(2, Invoice::query()->where('user_id', (int) $user->id)->count());
        $this->assertSame(InvoiceStatus::PAID, (int) $first->fresh()->status, '复用判定不得改动原账单状态');
    }

    public function test_idempotency_key_conflict_on_cancelled_invoice_returns_business_error(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUser($suffix);
        $product = $this->createProduct('幂等冲突商品 '.$suffix);
        $checkout = $this->makeCheckoutService();
        $idempotencyKey = 'idem-guard-r4-'.$suffix;

        $first = $this->createInvoice($checkout, $user, $product, $idempotencyKey);

        // 账单作废：此时同键重试既不能复用、也不能再插入同键账单
        $first->forceFill(['status' => InvoiceStatus::CANCELLED])->save();

        try {
            $this->createInvoice($checkout, $user, $product, $idempotencyKey);
            $this->fail('作废账单后同幂等键重试必须给出业务错误，不能静默成功也不能冒 500');
        } catch (BusinessException $exception) {
            $this->assertSame('该次下单已作废，请重新下单', $exception->getMessage());
        }

        // 没有第二张同键账单落库
        $this->assertSame(1, Invoice::query()
            ->where('user_id', (int) $user->id)
            ->where('idempotency_key', $idempotencyKey)
            ->count());
    }

    private function createUser(string $suffix): User
    {
        return User::query()->create([
            'email' => "idem-guard-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '138'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => 1,
            'verification_status' => 2,
        ]);
    }

    private function createProduct(string $name): Product
    {
        return Product::query()->create([
            'name' => $name,
            'product_type' => 'server',
            'pricing' => ['monthly' => '99.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 10,
            'status' => 1,
            'auto_setup' => 0,
        ]);
    }

    /**
     * 走真实 CheckoutService 的 create()：报价令牌由同一个 CheckoutSecurityService 签发。
     */
    private function createInvoice(CheckoutService $checkout, User $user, Product $product, string $idempotencyKey): Invoice
    {
        $checkoutSecurity = new CheckoutSecurityService;
        $quote = $checkout->quote($product, 'monthly', [], 1);
        $tokenData = $checkoutSecurity->issueQuoteToken($product->id, 'monthly', [], array_merge($quote, [
            'subtotal_amount' => $quote['total_amount'],
        ]));

        return $checkout->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config' => [],
            'quote_token' => (string) ($tokenData['quote_token'] ?? ''),
        ], [
            'idempotency_key' => $idempotencyKey,
            'trace_id' => 'trace-'.$idempotencyKey,
        ]);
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
