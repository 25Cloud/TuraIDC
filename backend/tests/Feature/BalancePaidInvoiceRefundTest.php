<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\User\UserService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 余额支付账单的退款可用性。
 *
 * 生产账单 INV202612171944043199：用户先充值 13 元（支付宝）再用余额付 20 元。
 * 余额扣款走 account_transactions，不产生 payments 记录，于是
 * resolveInvoiceRefundActions() 判「未找到可退款的支付记录」，把「退回余额」
 * 和「原路退款」一起禁掉——而 PaymentService::refundInvoiceToBalance() 根本不依赖
 * payment 记录，这类账单本来完全可以退回余额。
 */
class BalancePaidInvoiceRefundTest extends TestCase
{
    /** @var list<int> */
    private array $createdInvoiceIds = [];

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdServiceIds = [];

    /** @var list<int> */
    private array $createdProductIds = [];

    protected function tearDown(): void
    {
        // 按外键依赖逆序清理：invoices.service_id → services.user_id/product_id → users
        if ($this->createdInvoiceIds !== []) {
            DB::table('invoices')->whereIn('id', $this->createdInvoiceIds)->delete();
        }
        if ($this->createdServiceIds !== []) {
            DB::table('services')->whereIn('id', $this->createdServiceIds)->delete();
        }
        if ($this->createdProductIds !== []) {
            DB::table('products')->whereIn('id', $this->createdProductIds)->delete();
        }
        if ($this->createdUserIds !== []) {
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
        }

        parent::tearDown();
    }

    public function test_balance_paid_invoice_can_refund_to_balance(): void
    {
        $user = $this->makeUser();
        // 余额支付：已支付、无 payments 记录、无关联服务（未开通）
        $invoice = $this->makeInvoice($user, ['service_id' => null]);

        $actions = $this->resolveRefundActions($invoice);

        $this->assertTrue($actions['can_balance'], '余额支付的账单必须允许退回余额');
        $this->assertFalse($actions['can_original'], '没有第三方交易，原路退款不适用');
        $this->assertSame('', $actions['blocked_reason']);
        $this->assertStringContainsString('退回余额', $actions['original_blocked_reason']);
    }

    public function test_unpaid_invoice_still_blocked(): void
    {
        $user = $this->makeUser();
        $invoice = $this->makeInvoice($user, ['status' => 0]);

        $actions = $this->resolveRefundActions($invoice);

        $this->assertFalse($actions['can_balance']);
        $this->assertStringContainsString('仅已支付账单', $actions['blocked_reason']);
    }

    public function test_invoice_with_open_service_still_blocked(): void
    {
        $user = $this->makeUser();
        $serviceId = $this->makeService($user);
        $invoice = $this->makeInvoice($user, ['service_id' => $serviceId]);

        $actions = $this->resolveRefundActions($invoice);

        $this->assertFalse($actions['can_balance']);
        $this->assertStringContainsString('服务控制台', $actions['blocked_reason']);
    }

    private function resolveRefundActions(Invoice $invoice): array
    {
        $service = app(UserService::class);
        $reflection = new \ReflectionClass($service);

        $summaryMethod = $reflection->getMethod('buildInvoicePaymentSummary');
        $summaryMethod->setAccessible(true);
        $actionsMethod = $reflection->getMethod('resolveInvoiceRefundActions');
        $actionsMethod->setAccessible(true);

        return (array) $actionsMethod->invoke(
            $service,
            $invoice->loadMissing(['service', 'order', 'payments']),
            $summaryMethod->invoke($service, $invoice),
        );
    }

    private function makeUser(): User
    {
        $suffix = bin2hex(random_bytes(3));
        $user = User::query()->create([
            'email' => "balance-refund-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '139'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $this->createdUserIds[] = (int) $user->id;

        return $user;
    }

    private function makeInvoice(User $user, array $overrides = []): Invoice
    {
        $invoice = Invoice::query()->create(array_merge([
            'invoice_no' => 'INVTEST'.bin2hex(random_bytes(4)),
            'user_id' => (int) $user->id,
            'type' => 'new',
            'amount' => '20.00',
            'paid_amount' => '20.00',
            'status' => 1,
            'paid_at' => now(),
            'service_id' => null,
        ], $overrides));
        $this->createdInvoiceIds[] = (int) $invoice->id;

        return $invoice;
    }

    private function makeService(User $user): int
    {
        $product = Product::query()->create([
            'name' => 'refund-probe-'.bin2hex(random_bytes(3)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '20.00'],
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
            'name' => 'refund-svc-'.bin2hex(random_bytes(3)),
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => 1,
            'provision_data' => [],
        ]);

        $this->createdProductIds[] = (int) $product->id;
        $this->createdServiceIds[] = (int) $service->id;

        return (int) $service->id;
    }
}
