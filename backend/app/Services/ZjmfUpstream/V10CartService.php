<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Provisioning\ProvisionService;
use Illuminate\Support\Facades\DB;

/**
 * V10 原生新购（/v10/console/v1）的预留核验与回执。
 *
 * 只处理 zjmf10:n 订单与 downstream_system_type=finance + upstream_protocol=v10 的绑定；
 * 旧基址 V10 下游购物车、本地代理和旧协议订单不在此类中。
 */
final class V10CartService
{
    public function __construct(private readonly ProvisionService $provisioning) {}

    /** 仅原生 V10 新购账单返回已核验绑定，其余订单一律不属于 V10 预留。 */
    public function paymentBinding(Invoice $invoice): ?ZjmfUpstreamBinding
    {
        // isPurchaseInvoice 也包含本地代理 zjmf10:l；V10 绑定匹配只查询 upstream_protocol=v10，
        // 因此此公共入口必须限定原生 V10，不能把本地账单送进 V10 matchingBinding。
        return DownstreamOrderIdentity::isNativePurchase($invoice) ? $this->verifiedBinding($invoice) : null;
    }

    /** 兼容旧上游 /provision/default 重放：只读取原生 V10 原单的确认开通结果，不补开主控。 */
    public function createResult(Service $service): ?array
    {
        $invoices = Invoice::query()->where('user_id', $service->user_id)->where('idempotency_key', 'like', 'zjmf10:n%')
            ->where(function ($query) use ($service): void {
                $query->whereKey((int) $service->invoice_id)
                    ->orWhere('order_id', (int) $service->order_id)
                    ->orWhereIn('id', ZjmfUpstreamBinding::query()->select('invoice_id')
                        ->where('user_id', $service->user_id)->where('service_id', $service->id)
                        ->where('payload->downstream_system_type', 'finance')
                        ->where('payload->upstream_protocol', 'v10'));
            })->limit(2)->get();
        if ($invoices->isEmpty()) {
            return null;
        }
        if ($invoices->count() !== 1) {
            throw new BusinessException('下游服务与原订单绑定不一致');
        }

        $invoice = $invoices->first();
        $binding = $this->verifiedBinding($invoice);
        $result = $this->paidPurchaseResult($invoice, $binding, (int) $service->id);
        $result['status'] = $result['status'] === 1001 ? 200 : 400;

        return $result;
    }

    /** @return array{status:int,msg:string,data:array{invoiceid:int,hostid:list<int>,domainstatus:string}} */
    public function paidPurchaseResult(Invoice $invoice, ZjmfUpstreamBinding $binding, ?int $expectedServiceId = null): array
    {
        $data = ['invoiceid' => (int) $invoice->id, 'hostid' => [], 'domainstatus' => 'Pending'];
        if ((int) $invoice->status !== InvoiceStatus::PAID) {
            return ['status' => 400, 'msg' => '账单尚未支付', 'data' => $data];
        }

        $order = $invoice->order;
        if (! $order instanceof Order || $order->type !== OrderType::NEW
            || (int) $order->user_id !== (int) $invoice->user_id || (int) $order->product_id !== (int) $invoice->product_id
            || ! in_array((int) $order->status, [OrderStatus::PAID, OrderStatus::PROCESSING, OrderStatus::COMPLETED], true)) {
            return ['status' => 400, 'msg' => '原订单不能开通，请核对账单和订单', 'data' => array_replace($data, ['domainstatus' => 'Failed'])];
        }

        $services = Service::query()->where('user_id', $invoice->user_id)->where('order_id', $order->id)
            ->where('product_id', $invoice->product_id)->limit(2)->get();
        $service = $services->first();
        $serviceId = $service instanceof Service ? (int) $service->id : 0;
        $linkedIds = array_filter([(int) $invoice->service_id, (int) $order->service_id, (int) $binding->service_id, $expectedServiceId]);
        $localRenewedService = $service instanceof Service && $binding->isFinanceLocal()
            && LocalProxyAccess::currentInvoiceMatches($service, $invoice);
        if ($services->count() > 1 || array_diff($linkedIds, [$serviceId])
            || ($service?->invoice_id && (int) $service->invoice_id !== (int) $invoice->id && ! $localRenewedService)) {
            return ['status' => 400, 'msg' => '下游服务与原订单绑定不一致', 'data' => array_replace($data, ['domainstatus' => 'Failed'])];
        }

        if ($serviceId > 0 && $binding->service_id === null) {
            // 只补当前已核实的绑定，不覆盖并发写入，也不触发开通或重复派发通知。
            ZjmfUpstreamBinding::query()->whereKey($binding->id)->whereNull('service_id')->update(['service_id' => $serviceId]);
            if ((int) $binding->refresh()->service_id !== $serviceId) {
                return ['status' => 400, 'msg' => '下游服务与原订单绑定不一致', 'data' => array_replace($data, ['domainstatus' => 'Failed'])];
            }
        }

        $serviceStatus = (int) $service?->status;
        if ($serviceStatus === ServiceStatus::ACTIVE && (int) $order->status === OrderStatus::COMPLETED) {
            return ['status' => 1001, 'msg' => '服务已开通', 'data' => array_replace($data, ['hostid' => [$serviceId], 'domainstatus' => 'Active'])];
        }

        $data['domainstatus'] = match ($serviceStatus) {
            ServiceStatus::SUSPENDED => 'Suspended',
            ServiceStatus::EXPIRED => 'Expired',
            ServiceStatus::CANCELLED => 'Deleted',
            default => 'Pending',
        };
        $upstreamStatus = strtolower(trim((string) ($service?->provision_data['upstream_status'] ?? '')));
        if ($data['domainstatus'] === 'Pending' && $serviceStatus !== ServiceStatus::ACTIVE
            && (trim((string) ($service?->provision_data['provision_error'] ?? '')) !== ''
                || in_array($upstreamStatus, ['failed', 'error'], true)
                || (! empty($invoice->config_snapshot['requires_refund']) && $service?->suspended_reason !== '待人工开通'))) {
            $data['domainstatus'] = 'Failed';
        }

        return ['status' => 400, 'msg' => match ($data['domainstatus']) {
            'Pending' => '账单已支付，服务尚未开通，请稍后查询原订单',
            'Failed' => '账单已支付，开通失败或需人工核实，请勿重复购买',
            default => '原订单服务已暂停、到期或取消，不能重新开通',
        }, 'data' => $data];
    }

    private function verifiedBinding(Invoice $invoice): ZjmfUpstreamBinding
    {
        // 仅用于旧版未付款账单尚无服务的补齐；常规 V10 结算已在建单事务内预留服务。
        if ($invoice->service_id === null && in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)) {
            $invoice = DB::transaction(function () use ($invoice): Invoice {
                $locked = Invoice::query()->where('user_id', $invoice->user_id)
                    ->where('idempotency_key', $invoice->idempotency_key)->lockForUpdate()->findOrFail($invoice->id);
                if ($locked->service_id !== null || (int) $locked->status === InvoiceStatus::PAID) {
                    return $locked;
                }

                $binding = $this->matchingBinding($locked, lock: true);
                if ($binding->service_id !== null || ! $locked->product instanceof Product) {
                    throw new BusinessException('预留主机与原订单不一致，请先核对账单');
                }
                $service = $this->provisioning->reserveDownstreamService($locked, $locked->product);
                $binding->forceFill(['service_id' => $service->id])->saveOrFail();

                return $locked->fresh();
            }, 3);
        }

        $binding = $this->matchingBinding($invoice);
        $this->assertReservation($invoice, $binding);

        return $binding;
    }

    public function assertReservation(Invoice $invoice, ZjmfUpstreamBinding $binding): void
    {
        if ((int) $invoice->status !== InvoiceStatus::PAID) {
            $service = Service::query()->where('user_id', $invoice->user_id)->where('product_id', $invoice->product_id)
                ->where('invoice_id', $invoice->id)->where('order_id', $invoice->order_id)
                ->where('status', ServiceStatus::PENDING)->find($binding->service_id);
            $order = $invoice->order;
            if (! $service || ($service->provision_data['zjmf_awaiting_payment'] ?? null) !== true
                || (int) $invoice->service_id !== (int) $service->id
                || ! $order instanceof Order || $order->type !== OrderType::NEW
                || (int) $order->user_id !== (int) $invoice->user_id
                || (int) $order->product_id !== (int) $invoice->product_id
                || (int) $order->service_id !== (int) $service->id
                || (int) $order->status !== OrderStatus::PENDING) {
                throw new BusinessException('预留主机与原订单不一致，请先核对账单');
            }
        }
    }

    private function matchingBinding(Invoice $invoice, bool $lock = false): ZjmfUpstreamBinding
    {
        $bindings = ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)
            ->where('payload->downstream_system_type', 'finance')
            ->where('payload->upstream_protocol', 'v10')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->limit(2)->get();
        $binding = $bindings->first();
        if (! DownstreamOrderIdentity::isPurchaseInvoice($invoice) || $bindings->count() !== 1
            || ! DownstreamOrderIdentity::bindingMatches($invoice, $binding)) {
            throw new BusinessException('下游订单绑定不一致');
        }
        if (! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE, InvoiceStatus::PAID], true)) {
            throw new BusinessException('该下游订单已关闭，请核对原账单');
        }

        return $binding;
    }
}
