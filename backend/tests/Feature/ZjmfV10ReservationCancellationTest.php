<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\ProcessPaidOrderFulfillmentJob;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\AdminUser;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Automation\InvoiceCleanupAutomationService;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Order\OrderService;
use App\Services\System\SettingService;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ZjmfV10ReservationCancellationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Http::fake();
    }

    #[DataProvider('cancellationRoutes')]
    public function test_cancellation_routes_release_the_same_reservation_once(string $route): void
    {
        [$invoice, $order, $service, $product, $binding] = $this->makeReservation();
        $actor = $route === 'admin/invoices' ? $this->makeAdmin() : $invoice->user;
        Sanctum::actingAs($actor);

        $id = $route === 'client/orders' ? $order->id : $invoice->id;
        $path = "/api/v2/{$route}/{$id}/cancellations";
        $this->postJson($path)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson($path)->assertOk()->assertJsonPath('data.status', 'completed');

        // 模拟另一入口已取得旧模型，排队后才拿到账单锁。
        app(CheckoutService::class)->cancel($invoice);
        app(OrderService::class)->cancel($order);

        $this->assertReleased($invoice, $order, $service);
        $this->assertSame(1, (int) $product->refresh()->stock);
        $this->assertSame((int) $service->id, (int) $binding->refresh()->service_id);
    }

    public static function cancellationRoutes(): array
    {
        return [
            '用户取消账单' => ['client/invoices'],
            '用户取消订单' => ['client/orders'],
            '管理员取消账单' => ['admin/invoices'],
        ];
    }

    public function test_scheduled_cleanup_skips_a_misbound_reservation_and_releases_the_next_one(): void
    {
        [$badInvoice, $badOrder, $badService, $badProduct, $badBinding] = $this->makeReservation(expired: true);
        [$invoice, $order, $service, $product] = $this->makeReservation(expired: true);
        $badBinding->update(['service_id' => $service->id]);

        $settings = $this->createMock(SettingService::class);
        $settings->method('getAutomationConfig')->willReturn([
            'pending_order_cleanup_enabled' => true,
            'pending_recharge_cleanup_enabled' => false,
        ]);
        $payments = $this->createMock(PaymentService::class);
        $payments->method('settleZeroAmountInvoices')->willReturn(0);
        $cleanup = new InvoiceCleanupAutomationService(
            $settings,
            app(CheckoutService::class),
            $payments,
            app(OrderService::class),
        );

        $summary = $cleanup->handle();

        $this->assertGreaterThanOrEqual(1, $summary['invoices_cancelled']);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $badInvoice->refresh()->status);
        $this->assertSame(OrderStatus::PENDING, (int) $badOrder->refresh()->status);
        $this->assertSame(ServiceStatus::PENDING, (int) $badService->refresh()->status);
        $this->assertTrue($badService->provision_data['zjmf_awaiting_payment']);
        $this->assertSame(0, (int) $badProduct->refresh()->stock);
        $this->assertReleased($invoice, $order, $service);
        $this->assertSame(1, (int) $product->refresh()->stock);
    }

    public function test_non_v10_service_is_untouched_even_if_it_is_pending(): void
    {
        [$invoice, $order, $service, $product] = $this->makeReservation(v10: false);
        app(CheckoutService::class)->cancel($invoice);

        $this->assertSame(InvoiceStatus::CANCELLED, (int) $invoice->refresh()->status);
        $this->assertSame(OrderStatus::CANCELLED, (int) $order->refresh()->status);
        $this->assertSame(ServiceStatus::PENDING, (int) $service->refresh()->status);
        $this->assertSame(1, (int) $product->refresh()->stock);
    }

    public function test_order_cannot_release_stock_if_its_v10_invoice_is_detached(): void
    {
        [$invoice, $order, $service, $product] = $this->makeReservation();
        $invoice->update(['order_id' => null]);

        $this->assertCancellationBlocked(fn () => app(OrderService::class)->cancel($order));
        $this->assertSame(OrderStatus::PENDING, (int) $order->refresh()->status);
        $this->assertTrue($service->refresh()->provision_data['zjmf_awaiting_payment']);
        $this->assertSame(0, (int) $product->refresh()->stock);
    }

    public function test_paid_invoice_and_inconsistent_successful_payment_are_not_cancelled(): void
    {
        [$invoice, $order, $service, $product] = $this->makeReservation();
        $invoice->update(['status' => InvoiceStatus::PAID]);
        $this->assertCancellationBlocked(fn () => app(CheckoutService::class)->cancel($invoice));
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->refresh()->status);

        $invoice->update(['status' => InvoiceStatus::UNPAID]);
        $this->makePayment($invoice, PaymentStatus::SUCCESS);
        $this->assertCancellationBlocked(fn () => app(OrderService::class)->cancel($order));

        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertSame(OrderStatus::PENDING, (int) $order->refresh()->status);
        $this->assertSame(ServiceStatus::PENDING, (int) $service->refresh()->status);
        $this->assertTrue($service->provision_data['zjmf_awaiting_payment']);
        $this->assertSame(0, (int) $product->refresh()->stock);
    }

    public function test_zero_reserved_stock_does_not_create_inventory(): void
    {
        [$invoice, $order, $service, $product] = $this->makeReservation(stockReserved: 0);
        app(OrderService::class)->cancel($order);

        $this->assertReleased($invoice, $order, $service);
        $this->assertSame(0, (int) $product->refresh()->stock);
    }

    public function test_expired_gateway_capture_credits_balance_without_fulfilling_the_reservation(): void
    {
        [$invoice, $order, $service, $product] = $this->makeReservation(expired: true);
        app(AccountService::class)->setCashBalance($invoice->user, '0.00');
        $invoice->update(['paid_amount' => '10.00']);
        $order->update(['paid_amount' => '10.00']);
        $payment = $this->makePayment($invoice, PaymentStatus::PENDING, [
            'amount' => '20.00',
            'callback_raw' => ['mix_payment' => true, 'balance_amount' => '10.00'],
        ]);
        $trade = [
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'late-v10-'.bin2hex(random_bytes(5)),
            'out_trade_no' => $payment->payment_no,
            'total_amount' => '20.00',
        ];
        $this->app->instance(PaymentGatewayManager::class, $this->makePaymentGatewayManagerForTest(
            $this->makeFakePaymentGateway(['query' => $trade + ['raw' => $trade]])
        ));

        $payments = app(PaymentService::class);
        $payments->queryAlipayStatus($payment);
        $payments->queryAlipayStatus($payment->refresh());

        $this->assertReleased($invoice, $order, $service);
        $this->assertSame(1, (int) $product->refresh()->stock);
        $this->assertSame('0.00', $invoice->paid_amount);
        $this->assertSame('0.00', $order->paid_amount);
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->refresh()->status);
        $this->assertTrue($payment->callback_raw['credited_to_balance']);
        $this->assertTrue($payment->callback_raw['balance_restored']);
        $this->assertSame('30.00', $invoice->user->fresh()->balance);
    }

    private function assertReleased(Invoice $invoice, Order $order, Service $service): void
    {
        $this->assertSame(InvoiceStatus::CANCELLED, (int) $invoice->refresh()->status);
        $this->assertSame(OrderStatus::CANCELLED, (int) $order->refresh()->status);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->refresh()->status);
        $this->assertArrayNotHasKey('zjmf_awaiting_payment', $service->provision_data);
        $this->assertSame('保留的原配置', $service->provision_data['fixture']);
        $this->assertNull($service->suspended_reason);
        $this->assertNull($service->expires_at);
        Bus::assertNotDispatched(ProcessPaidOrderFulfillmentJob::class);
        Bus::assertNotDispatched(PushServiceToZjmfDownstreamJob::class);
        Http::assertNothingSent();
    }

    private function assertCancellationBlocked(callable $cancel): void
    {
        try {
            $cancel();
            $this->fail('存在归属或付款异常时不应取消');
        } catch (BusinessException) {
            // 继续核对事务未修改财务和服务状态。
        }
    }

    /** @return array{Invoice, Order, Service, Product, ZjmfUpstreamBinding|null} */
    private function makeReservation(bool $v10 = true, bool $expired = false, int $stockReserved = 1): array
    {
        $user = User::factory()->create();
        $product = Product::query()->create([
            'name' => 'V10 预留测试',
            'product_type' => ProductType::CLOUD_SERVER,
            'pricing' => ['monthly' => '30.00'],
            'stock' => 0,
            'status' => 1,
        ]);
        $snapshot = ['stock_reserved' => $stockReserved];
        $order = Order::query()->create([
            'order_no' => Order::generateOrderNo(),
            'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'type' => OrderType::NEW,
            'status' => OrderStatus::PENDING,
            'amount' => '30.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config_snapshot' => $snapshot,
        ]);
        $site = 'https://v10-reservation.example.test';
        $hostId = 10086;
        $clientId = 51;
        $token = bin2hex(random_bytes(16));
        $key = DownstreamOrderIdentity::nativeKey((int) $user->id, $site, $hostId);
        $identity = DownstreamOrderIdentity::nativeIdentity($key, $clientId, $token);
        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => $user->id,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'status' => InvoiceStatus::UNPAID,
            'amount' => '30.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config_snapshot' => $snapshot,
            'due_date' => now()->addDays(7),
            'idempotency_key' => $v10 ? $key : null,
        ]);
        $service = Service::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'invoice_id' => $invoice->id,
            'order_id' => $order->id,
            'name' => $product->name,
            'status' => ServiceStatus::PENDING,
            'amount' => '30.00',
            'billing_cycle' => 'monthly',
            'provision_data' => $v10 ? ['zjmf_awaiting_payment' => true, 'fixture' => '保留的原配置'] : [],
            'suspended_reason' => $v10 ? '待付款' : null,
        ]);
        $invoice->update(['service_id' => $service->id]);
        $order->update(['service_id' => $service->id]);
        $binding = $v10 ? ZjmfUpstreamBinding::query()->create([
            'user_id' => $user->id,
            'invoice_id' => $invoice->id,
            'service_id' => $service->id,
            'downstream_url' => $site,
            'downstream_id' => $hostId,
            'downstream_token' => $token,
            'payload' => [
                'downstream_system_type' => 'finance',
                'upstream_protocol' => 'v10',
                'downstream_client_id' => $clientId,
                'identity' => $identity,
                'amount' => '30.00',
            ],
        ]) : null;

        if ($expired) {
            $createdAt = now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds() + 60);
            foreach ([$invoice, $order] as $model) {
                $model->forceFill(['created_at' => $createdAt])->save();
            }
        }

        return [$invoice, $order, $service, $product, $binding];
    }

    private function makePayment(Invoice $invoice, int $status, array $overrides = []): Payment
    {
        return Payment::query()->create($overrides + [
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => $invoice->user_id,
            'invoice_id' => $invoice->id,
            'order_id' => $invoice->order_id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => $invoice->amount,
            'status' => $status,
        ]);
    }

    private function makeAdmin(): AdminUser
    {
        $name = 'v10-reservation-'.bin2hex(random_bytes(6));
        $role = Role::query()->create([
            'name' => $name,
            'label' => $name,
            'permissions' => [AdminPermissions::INVOICE_MANAGE],
        ]);

        return AdminUser::query()->create([
            'username' => $name,
            'password' => bin2hex(random_bytes(16)),
            'role_id' => $role->id,
            'nickname' => $name,
            'email' => $name.'@example.test',
            'status' => 1,
        ]);
    }
}
