<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\AccountTransaction;
use App\Models\AutomationLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Automation\AutoRenewService;
use App\Services\Finance\PaymentService;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\User\AccountService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AutoRenewBalanceSettlementTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Service::query()->update(['auto_renew' => 0]);
    }

    public function test_auto_renew_settles_only_the_remaining_invoice_amount(): void
    {
        [$user, $service, $order, $invoice] = $this->createRenewal(
            balance: '70.00',
            alreadyPaid: '40.00',
        );
        $pendingPayment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => $user->id,
            'invoice_id' => $invoice->id,
            'order_id' => $order->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => '60.00',
            'status' => PaymentStatus::PENDING,
            'callback_raw' => ['mix_payment' => true, 'balance_amount' => '40.00'],
        ]);
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldReceive('dispatchPaidInvoice')->once();

        $summary = app(AutoRenewService::class)->handle();

        $this->assertSame(1, $summary['paid']);
        $this->assertSame(0, $summary['pending']);
        $this->assertSame(0, $summary['failed']);
        $this->assertSame('10.00', $user->fresh()->balance);
        $this->assertSame('100.00', $invoice->fresh()->paid_amount);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertTrue($invoice->fresh()->config_snapshot['fulfillment_pending']);
        $this->assertSame('renew', $invoice->fresh()->config_snapshot['fulfillment_type']);
        $this->assertSame('100.00', $order->fresh()->paid_amount);
        $this->assertSame(OrderStatus::PAID, (int) $order->fresh()->status);
        $this->assertSame(PaymentStatus::FAILED, (int) $pendingPayment->fresh()->status);
        $this->assertSame(1, Invoice::query()->where('service_id', $service->id)->count());
        $this->assertDatabaseHas('account_transactions', [
            'user_id' => $user->id,
            'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
            'source_type' => 'invoice',
            'source_id' => $invoice->id,
            'change_amount' => '-60.00',
        ]);
        $this->assertSame(1, AccountTransaction::query()->where('user_id', $user->id)->count());

        $this->assertNull(app(PaymentService::class)->payAutoRenewByBalance(
            $invoice->fresh(),
            $user->fresh(),
            (int) $service->id,
            $service->fresh()->expires_at,
        ));
        $this->assertSame('10.00', $user->fresh()->balance);
        $this->assertSame(1, AccountTransaction::query()->where('user_id', $user->id)->count());
    }

    public function test_auto_renew_marks_pending_without_charging_when_partial_remaining_exceeds_balance(): void
    {
        [$user, $service, $order, $invoice] = $this->createRenewal(
            balance: '50.00',
            alreadyPaid: '40.00',
        );
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldNotReceive('dispatchPaidInvoice');

        $summary = app(AutoRenewService::class)->handle();

        $this->assertSame(1, $summary['matched']);
        $this->assertSame(0, $summary['paid']);
        $this->assertSame(1, $summary['pending']);
        $this->assertSame(0, $summary['failed']);
        $this->assertUnpaidRenewal($user, $order, $invoice, '50.00');
        $this->assertSame('40.00', $invoice->fresh()->paid_amount);
        $this->assertSame(0, AutomationLog::query()
            ->where('task_key', 'auto_renew')
            ->where('object_type', 'service')
            ->where('object_id', $service->id)
            ->count());
    }

    public function test_auto_renew_requires_current_consent(): void
    {
        [$user, $service, $order, $invoice] = $this->createRenewal(autoRenew: 0);
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldNotReceive('dispatchPaidInvoice');

        $this->assertNull(app(PaymentService::class)->payAutoRenewByBalance(
            $invoice,
            $user,
            (int) $service->id,
            $service->expires_at,
        ));

        $this->assertUnpaidRenewal($user, $order, $invoice);
    }

    public function test_auto_renew_requires_the_exact_expected_expiry(): void
    {
        [$user, $service, $order, $invoice] = $this->createRenewal();
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldNotReceive('dispatchPaidInvoice');

        $this->assertNull(app(PaymentService::class)->payAutoRenewByBalance(
            $invoice,
            $user,
            (int) $service->id,
            $service->expires_at->copy()->addMinute(),
        ));

        $this->assertUnpaidRenewal($user, $order, $invoice);
    }

    public function test_auto_renew_requires_service_status_to_be_active_or_expired(): void
    {
        [$user, $service, $order, $invoice] = $this->createRenewal();
        $service->forceFill(['status' => ServiceStatus::SUSPENDED])->save();
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldNotReceive('dispatchPaidInvoice');

        $this->assertNull(app(PaymentService::class)->payAutoRenewByBalance(
            $invoice,
            $user,
            (int) $service->id,
            $service->fresh()->expires_at,
        ));

        $this->assertUnpaidRenewal($user, $order, $invoice);
    }

    public function test_auto_renew_skips_when_shadow_order_is_not_pending(): void
    {
        [$user, $service, $order, $invoice] = $this->createRenewal();
        $order->forceFill(['status' => OrderStatus::CANCELLED])->save();
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldNotReceive('dispatchPaidInvoice');

        $this->assertNull(app(PaymentService::class)->payAutoRenewByBalance(
            $invoice,
            $user,
            (int) $service->id,
            $service->expires_at,
        ));

        $this->assertUnpaidRenewal($user, $order, $invoice, expectedOrderStatus: OrderStatus::CANCELLED);
    }

    public function test_auto_renew_does_not_settle_a_zero_amount_invoice_as_free(): void
    {
        [$user, $service, $order, $invoice] = $this->createRenewal(amount: '0.00');
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldNotReceive('dispatchPaidInvoice');

        try {
            app(PaymentService::class)->payAutoRenewByBalance(
                $invoice,
                $user,
                (int) $service->id,
                $service->expires_at,
            );
            $this->fail('自动续费不能按零元账单收口');
        } catch (BusinessException $exception) {
            $this->assertSame('自动续费金额异常，已拦截本次续费', $exception->getMessage());
        }

        $this->assertUnpaidRenewal($user, $order, $invoice);
        $this->assertDatabaseMissing('account_transactions', [
            'user_id' => $user->id,
            'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
        ]);
    }

    /** @return array{User, Service, Order, Invoice} */
    private function createRenewal(
        string $amount = '100.00',
        string $balance = '100.00',
        string $alreadyPaid = '0.00',
        int $autoRenew = 1,
    ): array {
        $suffix = bin2hex(random_bytes(4));
        $user = User::factory()->create();
        app(AccountService::class)->setCashBalance($user, $balance);
        $user->refresh();
        $product = Product::query()->create([
            'name' => '自动续费测试商品 '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => $amount],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $service = Service::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'name' => '自动续费测试服务',
            'domain' => $suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => $amount,
            'locked_pricing' => ['monthly' => $amount],
            'provision_data' => [],
            'status' => ServiceStatus::ACTIVE,
            'auto_renew' => $autoRenew,
            'expires_at' => now()->addDay()->setTime(12, 0),
        ]);
        $order = Order::query()->create([
            'order_no' => Order::generateOrderNo(),
            'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'service_id' => $service->id,
            'type' => OrderType::RENEW,
            'billing_cycle' => 'monthly',
            'amount' => $amount,
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'quantity' => 1,
            'status' => OrderStatus::PENDING,
        ]);
        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'order_id' => $order->id,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'service_id' => $service->id,
            'type' => InvoiceType::RENEW,
            'billing_cycle' => 'monthly',
            'amount' => $amount,
            'discount' => '0.00',
            'paid_amount' => $alreadyPaid,
            'status' => InvoiceStatus::UNPAID,
            'due_date' => now()->addDays(7),
        ]);

        return [$user, $service, $order, $invoice];
    }

    private function assertUnpaidRenewal(
        User $user,
        Order $order,
        Invoice $invoice,
        string $expectedBalance = '100.00',
        int $expectedOrderStatus = OrderStatus::PENDING,
    ): void {
        $this->assertSame($expectedBalance, $user->fresh()->balance);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->fresh()->status);
        $this->assertSame($expectedOrderStatus, (int) $order->fresh()->status);
        $this->assertDatabaseMissing('account_transactions', [
            'user_id' => $user->id,
            'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
        ]);
    }
}
