<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\ProcessPaidOrderFulfillmentJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Provisioning\ProvisionService;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use App\Services\ZjmfUpstream\LocalProxyQuoteService;
use App\Services\ZjmfUpstream\LocalProxyRenewalService;
use App\Support\StockReservation;
use Illuminate\Support\Facades\Schema;

/**
 * 魔方财务原生新购预留状态机：覆盖 V10 选择魔方财务（zjmf10:n）与智简魔方本地代理（zjmf10:l）。
 *
 * 结算事务内创建 Pending 服务并写绑定；余额/零元支付时写入履约待补偿标记；
 * 未付款取消必须在此校验并只释放一次库存，网关/组合支付不得接管预留。
 */
final class ZjmfV10Reservation
{
    /** 调用方持有账单行锁，且已退回组合支付预扣余额。返回是否已接管库存释放。 */
    public static function release(Invoice $invoice): bool
    {
        if (! DownstreamOrderIdentity::isPurchaseInvoice($invoice)) {
            return false;
        }

        // 组合支付退回使用另一模型实例更新实付金额，重新读取锁内的状态。
        $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
        $order = Order::query()->lockForUpdate()->find((int) $invoice->order_id);
        $error = new BusinessException('下游新购预留与账单、订单或付款记录不一致，请人工核对');
        throw_if(
            ! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)
            || $invoice->paid_at !== null || (float) $invoice->paid_amount > 0
            || ! $order instanceof Order || $order->type !== OrderType::NEW
            || (int) $order->status !== OrderStatus::PENDING
            || $order->paid_at !== null || (float) $order->paid_amount > 0
            || (int) $order->user_id !== (int) $invoice->user_id
            || (int) $invoice->product_id <= 0 || (int) $order->product_id !== (int) $invoice->product_id,
            $error
        );

        $successfulPayments = Payment::query()
            ->where(fn ($query) => $query->where('invoice_id', $invoice->id)->orWhere('order_id', $order->id))
            ->where('status', PaymentStatus::SUCCESS)
            ->lockForUpdate()
            ->get();
        // 超时网关款仅转入余额，不算本账单实收。
        throw_if(
            $successfulPayments->contains(fn (Payment $payment): bool => empty($payment->callback_raw['credited_to_balance'])
                || empty($payment->callback_raw['ignored_business_update'])),
            $error
        );

        $service = self::lockReservation($invoice, $order);
        self::clearPaymentFlag($service, cancel: true);

        $snapshot = $invoice->config_snapshot;
        $reserved = $snapshot['stock_reserved'] ?? null;
        $quantity = max((int) $invoice->quantity, 1);
        throw_if(! is_int($reserved) || $reserved < 0 || $reserved > $quantity, $error);
        $product = Product::query()->lockForUpdate()->find($invoice->product_id);
        if ($product instanceof Product) {
            StockReservation::restore($product, $snapshot, $quantity);
        }

        return true;
    }

    /** 原生 V10/本地代理预留只支持整单余额付款，所有网关与组合支付入口必须拒绝。 */
    public static function assertGatewayAllowed(?Invoice $invoice): void
    {
        if ($invoice && (DownstreamOrderIdentity::isPurchaseInvoice($invoice) || LocalProxyRenewalService::owns($invoice))) {
            throw new BusinessException(DownstreamOrderIdentity::isLocalPurchase($invoice) || LocalProxyRenewalService::owns($invoice)
                ? '请从财务本地代理使用原账单余额支付'
                : '请从财务 V10 原订单使用余额支付');
        }
    }

    /** 余额扣款或零元结算与清除待付标记同时提交；履约稍后执行时也不能再撤单。 */
    public static function confirmPayment(Invoice $invoice, ?string $localIdentity = null): void
    {
        if (LocalProxyRenewalService::owns($invoice)) {
            app(LocalProxyRenewalService::class)->confirmPayment($invoice, $localIdentity);

            return;
        }
        if (! DownstreamOrderIdentity::isPurchaseInvoice($invoice)) {
            return;
        }

        $order = Order::query()->lockForUpdate()->find((int) $invoice->order_id);
        if (! $order || $order->type !== OrderType::NEW || (int) $order->status !== OrderStatus::PENDING
            || (int) $order->user_id !== (int) $invoice->user_id || (int) $order->product_id !== (int) $invoice->product_id) {
            throw new BusinessException('下游新购与原订单不一致，无法付款');
        }
        $service = self::lockReservation($invoice, $order, paying: true, localIdentity: $localIdentity);
        $product = Product::query()->lockForUpdate()->find($invoice->product_id);
        throw_if(! $product || (int) $product->status !== 1
            || ! app(ProvisionService::class)->shouldAutoProvision($product, ! DownstreamOrderIdentity::isLocalPurchase($invoice)),
            new BusinessException('该商品当前无法自动开通，请联系上游'));
        // 和余额、预留及订单状态在同一事务提交，进程中断后仍能找回未发起的履约。
        $invoice->config_snapshot = array_merge($invoice->config_snapshot ?? [], [
            'fulfillment_pending' => true, 'fulfillment_type' => OrderType::NEW,
        ]);

        self::clearPaymentFlag($service, cancel: false);
    }

    /** 只拾取尚未进入开通中的原生 V10/本地代理已付原订单，避免补偿与正常履约同时下单。 */
    public static function queueUnstartedPurchases(): int
    {
        // 部分自动化单测只建了 invoices 的最小 SQLite 结构；没有 orders 表时不可能存在 V10 新购订单。
        if (! Schema::hasTable('orders')) {
            return 0;
        }

        $invoices = Invoice::query()->where('status', InvoiceStatus::PAID)->where('type', OrderType::NEW)
            ->where(fn ($query) => $query->where('idempotency_key', 'like', 'zjmf10:n%')
                ->orWhere('idempotency_key', 'like', 'zjmf10:l%'))
            ->where('paid_at', '<=', now()->subMinutes(2))
            ->where('config_snapshot->fulfillment_pending', 'true')
            ->whereHas('order', fn ($query) => $query->where('status', OrderStatus::PAID)->where('type', OrderType::NEW))
            ->orderBy('id')->limit(100)->get();
        $count = 0;
        foreach ($invoices as $invoice) {
            if (! empty($invoice->config_snapshot['requires_refund']) || ! DownstreamOrderIdentity::isPurchaseInvoice($invoice)) {
                continue;
            }
            ProcessPaidOrderFulfillmentJob::dispatch((int) $invoice->order_id);
            $count++;
        }

        return $count;
    }

    private static function lockReservation(Invoice $invoice, Order $order, bool $paying = false, ?string $localIdentity = null): Service
    {
        $error = new BusinessException('下游新购预留与账单、订单或付款记录不一致，请人工核对');
        $local = DownstreamOrderIdentity::isLocalPurchase($invoice);
        $bindings = ZjmfUpstreamBinding::query()
            ->where('invoice_id', $invoice->id)
            ->where('payload->downstream_system_type', 'finance')
            ->where('payload->upstream_protocol', $local ? 'local' : 'v10')
            ->lockForUpdate()
            ->limit(2)
            ->get();
        $binding = $bindings->first();
        throw_if(
            $bindings->count() !== 1 || ! DownstreamOrderIdentity::bindingMatches($invoice, $binding)
            || ($paying && $binding->isFinanceLocal() && ($localIdentity === null
                || ! hash_equals((string) ($binding->payload['identity'] ?? ''), $localIdentity)))
            || ($paying && ! DownstreamOrderIdentity::matchesAmount($invoice, $binding)),
            $error
        );
        if ($paying && $binding->isFinanceLocal()) {
            // 与余额扣减同一事务，快照、授权、库存口径或价格变更时整笔回滚；取消预留不依赖当前配置。
            app(LocalProxyQuoteService::class)->checkPayment($invoice, $binding);
        }

        $services = Service::withTrashed()
            ->where(fn ($query) => $query->where('invoice_id', $invoice->id)->orWhere('order_id', $order->id))
            ->lockForUpdate()
            ->limit(2)
            ->get();
        $service = $services->first();
        $serviceId = (int) $service?->id;
        throw_if(
            $services->count() > 1 || ! $service
            || (int) $invoice->service_id !== $serviceId
            || (int) $order->service_id !== $serviceId || (int) $binding->service_id !== $serviceId,
            $error
        );

        $data = $service->provision_data;
        throw_if(
            (int) $service->user_id !== (int) $invoice->user_id
            || (int) $service->product_id !== (int) $invoice->product_id
            || (int) $service->invoice_id !== (int) $invoice->id || (int) $service->order_id !== (int) $order->id
            || $service->trashed() || (int) $service->status !== ServiceStatus::PENDING || $service->expires_at !== null
            || ($data['zjmf_awaiting_payment'] ?? null) !== true
            || ! empty($data['upstream_host_id']) || ! empty($data['upstream_host_ids']) || ! empty($data['upstream_invoice_id'])
            || ServiceUpstreamBinding::query()->where('service_id', $serviceId)->where('upstream_service_id', '<>', '')->exists(),
            $error
        );

        return $service;
    }

    private static function clearPaymentFlag(Service $service, bool $cancel): void
    {
        $data = $service->provision_data;
        unset($data['zjmf_awaiting_payment']);
        $saved = $service->forceFill([
            'status' => $cancel ? ServiceStatus::CANCELLED : ServiceStatus::PENDING,
            'suspended_reason' => null,
            'provision_data' => $data,
        ])->save();
        throw_unless($saved, new BusinessException('更新预留服务失败'));
    }

    public static function assertOrderHasItsInvoice(Order $order, ?Invoice $invoice): void
    {
        if ($order->type !== OrderType::NEW || (int) $order->service_id <= 0
            || ($invoice && DownstreamOrderIdentity::isPurchaseInvoice($invoice))) {
            return;
        }

        // 影子订单缺失原账单时，不能沿未关联账单的旧路径单独回补库存。
        $hasV10Binding = ZjmfUpstreamBinding::query()
            ->where('service_id', $order->service_id)
            ->whereNotNull('invoice_id')
            ->where('payload->downstream_system_type', 'finance')
            ->where(fn ($query) => $query->where('payload->upstream_protocol', 'v10')
                ->orWhere('payload->upstream_protocol', 'local'))
            ->exists();
        $service = $hasV10Binding ? Service::query()->find($order->service_id) : null;
        throw_if(
            (int) $service?->order_id === (int) $order->id
            && ($service?->provision_data['zjmf_awaiting_payment'] ?? null) === true,
            new BusinessException('下游新购预留缺少原账单，请人工核对')
        );
    }
}
