<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Jobs\ProcessPaidOrderFulfillmentJob;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Jobs\SyncSupplierBalanceJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\PaymentService;
use App\Services\Finance\ZjmfV10Reservation;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use App\Services\ZjmfUpstream\V10CartService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

final class ZjmfLocalProxyPurchaseTest extends ZjmfLocalProxyTestCase
{
    public function test_default_closed_keeps_empty_clear_working_and_blocks_all_new_purchase_writes(): void
    {
        $auth = $this->login();
        $this->delete(self::CONSOLE.'/cart', [], $auth)->assertOk()
            ->assertExactJson(['status' => 200, 'msg' => '请求成功', 'data' => []]);
        $site = $this->purchaseFixture();
        config(['services.zjmf_upstream.local_purchase_enabled' => false]);

        $this->clearCart($site)->assertJsonPath('status', 400)->assertJsonPath('msg', '暂未开放本地代理自动开通');
        $this->addCart($site)->assertJsonPath('status', 400);
        $this->settleCart($site)->assertJsonPath('status', 400);
        $this->payInvoice($site, 1)->assertJsonPath('status', 400);
        $this->assertSame(0, Invoice::where('user_id', $this->buyer->id)->count());
        $this->assertSame(2, (int) $this->product->fresh()->stock);
        Http::assertNothingSent();
    }

    public function test_real_purchase_uses_exact_local_identity_reserves_without_charge_then_pays_by_balance_and_activates_once(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $site = $this->purchaseFixture();
        $this->clearCart($site)->assertJsonPath('status', 200)->assertJsonPath('data', []);
        $this->addCart($site)->assertJsonPath('status', 200);

        $data = $this->settleCart($site)->assertJsonPath('status', 200)->assertJsonPath('data.paid', false)
            ->assertJsonPath('data.hostid', [])->assertJsonPath('data.total', '28.00')->json('data');
        $invoice = Invoice::findOrFail($data['invoiceid']);
        $order = Order::findOrFail($invoice->order_id);
        $service = Service::findOrFail($invoice->service_id);
        $binding = ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->sole();
        $key = DownstreamOrderIdentity::localKey((int) $this->buyer->id, 'https://finance.example.test/shop', 36);
        $identity = DownstreamOrderIdentity::localIdentity($key, 7, strtolower($site['downstream_token']), 3, (int) $this->product->id);

        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status);
        $this->assertSame(OrderStatus::PENDING, (int) $order->status);
        $this->assertSame(ServiceStatus::PENDING, (int) $service->status);
        $this->assertTrue($service->provision_data['zjmf_awaiting_payment'] ?? false);
        $this->assertStringStartsWith('zjmf10:l', (string) $invoice->idempotency_key);
        $this->assertSame(1, (int) $this->product->fresh()->stock);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->assertTrue($binding->isFinanceLocal());
        $this->assertSame($identity, $binding->payload['identity']);
        $this->assertSame('https://finance.example.test/shop', $binding->downstream_url);
        $this->assertSame(36, (int) $binding->downstream_id);
        $this->assertSame(7, (int) $binding->payload['downstream_client_id']);
        $this->assertSame(3, (int) $binding->payload['direct_upstream_node_id']);
        $this->assertSame('28.00', $binding->payload['amount']);
        $this->assertFalse(DownstreamOrderIdentity::isNativePurchase($invoice));
        $this->assertTrue(DownstreamOrderIdentity::isLocalPurchase($invoice));
        $this->assertTrue($binding->isFinanceLocal());
        $this->assertNull(app(V10CartService::class)->paymentBinding($invoice));

        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 200)
            ->assertJsonPath('data.paid', true)->assertJsonPath('data.domainstatus', 'Active')
            ->assertJsonPath('data.hostid', [$service->id]);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->refresh()->status);
        $this->assertSame(OrderStatus::COMPLETED, (int) $order->refresh()->status);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
        $this->assertFalse($service->provision_data['zjmf_awaiting_payment'] ?? false);
        $this->assertSame(1, (int) $this->product->fresh()->stock);
        $this->assertDatabaseHas('service_upstream_bindings', [
            'service_id' => $service->id, 'provider_key' => 'mofang_cloud_api', 'upstream_service_id' => '88',
        ]);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://cloud.example.test/v1/clouds'));
    }

    public function test_lost_response_duplicate_settle_add_and_relogin_recover_the_same_invoice_without_second_charge(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        $first = [
            'invoiceid' => $invoice->id, 'orderid' => $invoice->order_id,
            'total' => '28.00', 'paid' => false, 'hostid' => [],
        ];
        $this->settleCart($site)->assertJsonPath('data', $first);
        $this->clearCart($site)->assertJsonPath('data', $first);
        $this->addCart($site)->assertJsonPath('status', 400)->assertJsonPath('msg', '该主机已有订单，请重新查单');
        $this->assertSame(1, Invoice::where('user_id', $this->buyer->id)->count());
        $this->assertSame(1, Order::where('user_id', $this->buyer->id)->count());
        $this->assertSame(1, (int) $this->product->fresh()->stock);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);

        $paid = $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 200)
            ->assertJsonPath('data.paid', true)->assertJsonPath('data.domainstatus', 'Active')->json('data');
        $serviceId = (int) $paid['hostid'][0];
        // 重登、换新登录、重复查单/结算/支付均必须回原单和原主机。
        $this->clearCart($site)->assertJsonPath('data.paid', true)->assertJsonPath('data.hostid', [$serviceId]);
        $this->settleCart($site)->assertJsonPath('data.paid', true)->assertJsonPath('data.hostid', [$serviceId]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('data.paid', true)->assertJsonPath('data.hostid', [$serviceId]);
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
        $this->assertSame(1, Invoice::where('user_id', $this->buyer->id)->count());
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://cloud.example.test/v1/clouds'));

        // 换 token/client、换站点地址或改绑 identity 后的请求不得认领原单或触发扣款。
        foreach ([
            ['downstream_token' => bin2hex(random_bytes(16))],
            ['downstream_client_id' => 8],
            ['downstream_url' => 'https://moved.example.test/shop'],
            ['downstream_id' => 37, 'downstream_host_id' => 37],
        ] as $change) {
            if (isset($change['downstream_id'])) {
                // 新主机编号是新的下游身份：只能启动空身份，不能认领旧主机/旧账单。
                $this->clearCart($change + $site)->assertJsonPath('status', 200)->assertJsonPath('data', []);
            } else {
                $this->clearCart($change + $site)->assertJsonPath('status', 400);
            }
            $this->payInvoice($change + $site, $invoice->id)->assertJsonPath('status', 400);
        }
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
    }

    public function test_insufficient_balance_disabled_switch_price_change_manual_setup_and_sold_out_never_debit(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '10.00');
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        $service = Service::findOrFail($invoice->service_id);

        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400)->assertJsonPath('msg', '余额不足');
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertSame('10.00', $this->buyer->fresh()->balance);

        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        config(['services.zjmf_upstream.local_purchase_enabled' => false]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400)->assertJsonPath('msg', '暂未开放本地代理自动开通');
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        config(['services.zjmf_upstream.local_purchase_enabled' => true]);

        $this->product->update(['pricing' => ['monthly' => '40.00']]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->product->update(['pricing' => ['monthly' => '30.00']]);

        // 改绑为其它主控或修改原始绑定后，支付事务必须回滚余额与服务状态。
        $binding = ZjmfUpstreamBinding::where('invoice_id', $invoice->id)->sole();
        $binding->update(['downstream_token' => bin2hex(random_bytes(16))]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
    }

    public function test_manual_setup_and_sold_out_are_rejected_before_reservation_or_without_charge(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $site = $this->purchaseFixture();

        $this->clearCart($site)->assertJsonPath('status', 200);
        $this->product->update(['auto_setup' => 0]);
        $this->addCart($site)->assertJsonPath('status', 400)->assertJsonPath('msg', '该商品当前无法自动开通，请联系上游');
        $this->settleCart($site)->assertJsonPath('status', 400);
        $this->assertSame(0, Invoice::where('user_id', $this->buyer->id)->count());
        $this->product->update(['auto_setup' => 1]);

        $this->clearCart($site)->assertJsonPath('status', 200);
        $this->addCart($site)->assertJsonPath('status', 200);
        $this->product->update(['stock' => 0]);
        $this->settleCart($site)->assertJsonPath('status', 400)->assertJsonPath('msg', '商品库存不足');
        $this->assertSame(0, Invoice::where('user_id', $this->buyer->id)->count());
        $this->product->update(['stock' => 2]);

        $invoice = $this->createInvoice($site);
        $this->product->update(['auto_setup' => 0]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->assertTrue((bool) ($invoice->service?->fresh()->provision_data['zjmf_awaiting_payment'] ?? false));
        Http::assertNothingSent();
    }

    public function test_cancellation_and_second_cancel_only_release_reserved_stock_once(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        $this->assertSame(1, (int) $this->product->fresh()->stock);

        app(CheckoutService::class)->cancel($invoice);
        $this->assertSame(2, (int) $this->product->fresh()->stock);
        $this->assertSame(InvoiceStatus::CANCELLED, (int) $invoice->refresh()->status);
        $this->assertSame(OrderStatus::CANCELLED, (int) $invoice->order->fresh()->status);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $invoice->service->fresh()->status);
        $this->assertFalse($invoice->service->fresh()->provision_data['zjmf_awaiting_payment'] ?? false);

        app(CheckoutService::class)->cancel($invoice->fresh());
        $this->assertSame(2, (int) $this->product->fresh()->stock);
        $this->clearCart($site)->assertJsonPath('status', 400);
        $this->settleCart($site)->assertJsonPath('status', 400);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->assertSame(1, Invoice::where('user_id', $this->buyer->id)->count());
    }

    public function test_only_paid_unstarted_local_orders_are_recovered_by_compensation_and_replayed_once(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldReceive('dispatchPaidInvoice')
            ->once()->andThrow(new \RuntimeException('模拟扣款提交后中断'));
        $this->payInvoice($site, $invoice->id)->assertJsonPath('data.paid', true)
            ->assertJsonPath('data.domainstatus', 'Pending');
        $invoice->refresh();
        $order = Order::findOrFail($invoice->order_id);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->status);
        $this->assertSame(OrderStatus::PAID, (int) $order->status);
        $this->assertTrue($invoice->config_snapshot['fulfillment_pending']);
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
        $this->assertSame(0, ZjmfV10Reservation::queueUnstartedPurchases());
        $this->travel(3)->minutes();
        // 未开始履约的已付原单不从 HTTP 再次扣款或重新建单。
        $this->payInvoice($site, $invoice->id)->assertJsonPath('data.paid', true)
            ->assertJsonPath('data.domainstatus', 'Pending');
        $this->assertSame('72.00', $this->buyer->fresh()->balance);

        Bus::fake([ProcessPaidOrderFulfillmentJob::class, PushServiceToZjmfDownstreamJob::class, SyncSupplierBalanceJob::class]);
        $this->assertSame(1, ZjmfV10Reservation::queueUnstartedPurchases());
        $job = Bus::dispatched(ProcessPaidOrderFulfillmentJob::class)->sole();
        $this->assertSame($order->id, $job->orderId);
        $job->handle(app(PaymentService::class));
        $job->handle(app(PaymentService::class));
        $this->assertSame(OrderStatus::COMPLETED, $order->refresh()->status);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $invoice->service->fresh()->status);
        $this->assertSame(0, ZjmfV10Reservation::queueUnstartedPurchases());
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://cloud.example.test/v1/clouds'));
    }
}
