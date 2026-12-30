<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\PaymentService;
use App\Services\Order\OrderService;
use App\Services\User\AccountService;

final class ZjmfLocalProxyReservationTest extends ZjmfLocalProxyTestCase
{
    public function test_local_expiry_releases_inventory_once_and_misbound_reservation_is_never_released(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        $this->assertSame(1, (int) $this->product->fresh()->stock);
        $createdAt = now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds() + 60);
        $invoice->forceFill(['created_at' => $createdAt])->save();
        $invoice->order->forceFill(['created_at' => $createdAt])->save();

        // 原单绑定被改坏时不能认定库存已释放，也不能取消成普通账单绕过预留。
        $binding = ZjmfUpstreamBinding::where('invoice_id', $invoice->id)->sole();
        $identity = $binding->payload['identity'];
        $binding->update(['payload' => ['identity' => str_repeat('0', 64)] + $binding->payload]);
        try {
            app(CheckoutService::class)->cancelExpiredUnpaidInvoice($invoice->fresh());
            $this->fail('改绑预留不应被自动取消');
        } catch (BusinessException) {
        }
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertSame(1, (int) $this->product->fresh()->stock);
        $this->assertTrue((bool) ($invoice->service->fresh()->provision_data['zjmf_awaiting_payment'] ?? false));

        $binding->update(['payload' => ['identity' => $identity] + $binding->payload]);
        app(CheckoutService::class)->cancelExpiredUnpaidInvoice($invoice->fresh());
        $this->assertSame(InvoiceStatus::CANCELLED, (int) $invoice->refresh()->status);
        $this->assertSame(OrderStatus::CANCELLED, (int) $invoice->order->fresh()->status);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $invoice->service->fresh()->status);
        $this->assertSame(2, (int) $this->product->fresh()->stock);

        // 重复过期清理、管理员取消、订单取消均不得再次回补库存。
        app(CheckoutService::class)->cancelExpiredUnpaidInvoice($invoice->fresh());
        app(CheckoutService::class)->cancel($invoice->fresh());
        app(OrderService::class)->cancel($invoice->order->fresh());
        $this->assertSame(2, (int) $this->product->fresh()->stock);
    }

    public function test_old_finance_style_zjmf10_invoice_is_not_treated_as_local_or_v10_reservation(): void
    {
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        $service = $invoice->service;
        $this->assertSame(1, (int) $this->product->fresh()->stock);

        // 旧财务协议也使用 zjmf10:<hex>，但既不是 zjmf10:n 也不是 zjmf10:l；不得进入新预留状态机。
        $invoice->forceFill(['idempotency_key' => 'zjmf10:'.bin2hex(random_bytes(20))])->save();
        $state = $service->provision_data;
        unset($state['zjmf_awaiting_payment']);
        $service->forceFill(['provision_data' => $state])->save();
        ZjmfUpstreamBinding::where('invoice_id', $invoice->id)->delete();

        app(CheckoutService::class)->cancel($invoice->fresh());
        $this->assertSame(InvoiceStatus::CANCELLED, (int) $invoice->refresh()->status);
        $this->assertSame(2, (int) $this->product->fresh()->stock);
        $this->assertSame(ServiceStatus::PENDING, (int) $service->fresh()->status);
    }

    public function test_local_new_purchase_only_accepts_whole_balance_payment_and_rejects_gateway_or_mixed_entries(): void
    {
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        try {
            app(PaymentService::class)->payByGateway($invoice, $this->buyer, 'alipay');
            $this->fail('本地新购不应允许网关付款');
        } catch (BusinessException $exception) {
            $this->assertSame('请从财务本地代理使用原账单余额支付', $exception->getMessage());
        }
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertSame('0.00', (string) $this->buyer->fresh()->balance);
        $this->assertSame(1, (int) $this->product->fresh()->stock);
    }
}
