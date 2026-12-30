<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Upstream\ProviderKey;

/** 财务本地代理的主机/原单访问边界：每次从已付原新购单恢复直接绑定与主控账号。 */
final class LocalProxyAccess
{
    public function __construct(
        private readonly UpstreamCredentialPolicy $policy,
        private readonly PluginBindingResolver $bindings,
    ) {}

    public static function assertPurchaseEnabled(): void
    {
        if (config('services.zjmf_upstream.local_purchase_enabled') !== true) {
            throw new BusinessException('暂未开放本地代理自动开通');
        }
    }

    public function assertEnabled(): void
    {
        if (config('services.zjmf_upstream.local_management_enabled') !== true) {
            throw new BusinessException('暂未开放本地代理主机管理');
        }
    }

    public function assertControlEnabled(): void
    {
        $this->assertEnabled();
        if (config('services.zjmf_upstream.local_control_enabled') !== true) {
            throw new BusinessException('暂未开放本地代理主机控制');
        }
    }

    public function host(User $user, int $id): Service
    {
        return $this->resolve($user, $id)[0];
    }

    /** @return array{Service, ZjmfUpstreamBinding} */
    public function resolve(User $user, int $id, bool $lock = false): array
    {
        $error = new BusinessException('主机不存在或原购买绑定不一致');
        $service = Service::query()->where('user_id', $user->id)->whereIn('product_id', $this->policy->localProductIds($user))
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($id);
        if (! $service || ! $service->invoice_id || self::awaitingPayment($service)) {
            throw $error;
        }

        $bindings = ZjmfUpstreamBinding::query()->where('service_id', $id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get();
        $binding = $bindings->first();
        if ($bindings->count() !== 1 || ! $binding instanceof ZjmfUpstreamBinding
            || ! $binding->isFinanceLocal() || (int) $binding->user_id !== (int) $user->id) {
            throw $error;
        }
        $invoice = Invoice::query()->where('service_id', $id)->where('user_id', $user->id)
            ->where('product_id', $service->product_id)->where('order_id', $service->order_id)
            ->where('status', InvoiceStatus::PAID)->when($lock, fn ($query) => $query->lockForUpdate())->find($binding->invoice_id);
        $order = $service->order;
        if (! $invoice || ! DownstreamOrderIdentity::isLocalPurchase($invoice)
            || ! DownstreamOrderIdentity::bindingMatches($invoice, $binding)
            || ! $order instanceof Order || $order->type !== OrderType::NEW || (int) $order->service_id !== $id
            || (int) $order->user_id !== (int) $user->id || (int) $order->product_id !== (int) $service->product_id
            || ! in_array((int) $order->status, [OrderStatus::PAID, OrderStatus::PROCESSING, OrderStatus::COMPLETED], true)
            || ! self::currentInvoiceMatches($service, $invoice)) {
            throw $error;
        }

        return [$service, $binding];
    }

    /** 出站请求完成后，重新检查原账号的商品权限、订单和绑定。 */
    public function revalidate(Service $original, bool $lock = false): Service
    {
        $user = $original->user;
        if (! $user instanceof User || (int) $user->id !== (int) $original->user_id) {
            throw new BusinessException('主机归属已变化');
        }
        [$current, $binding] = $this->resolve($user, (int) $original->id, $lock);
        $originalOrder = $original->order;
        $originalInvoice = $originalOrder instanceof Order ? $originalOrder->invoice : null;
        if ($current->order_id !== $original->order_id || $current->product_id !== $original->product_id
            || ! $originalInvoice instanceof Invoice || (int) $binding->invoice_id !== (int) $originalInvoice->id) {
            throw new BusinessException('主机原订单已变化');
        }

        return $current;
    }

    public function controllerTarget(Service $service): array
    {
        $order = $service->order;
        if ((int) $service->status !== ServiceStatus::ACTIVE || ! $order instanceof Order
            || (int) $order->status !== OrderStatus::COMPLETED) {
            throw new BusinessException('当前实例状态不支持该操作');
        }

        return $this->boundTarget($service);
    }

    /** 生命周期出站前复核当前真实主控绑定；不额外要求实例仍处于 ACTIVE。 */
    public function bindingTarget(Service $service): array
    {
        return $this->boundTarget($service);
    }

    /** 仅供原开通单的只读复查，不能用于主机控制。 */
    public function provisioningTarget(Service $service): array
    {
        $state = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $order = $service->order;
        $invoice = $order instanceof Order ? $order->invoice : null;
        if ((int) $service->status !== ServiceStatus::PENDING || ! $order instanceof Order
            || (int) $order->status !== OrderStatus::PROCESSING
            || trim((string) $service->suspended_reason) !== ''
            || ! $invoice instanceof Invoice || (int) $invoice->id !== (int) $service->invoice_id
            || (int) $invoice->status !== InvoiceStatus::PAID || ! DownstreamOrderIdentity::isLocalPurchase($invoice)
            || ! empty($state['provision_error']) || ! empty($state['upstream_provision_uncertain_at'])
            || ! empty($state['last_power_action']) || DownstreamLifecycleService::hasPendingOperation($service)
            || ! empty($invoice->config_snapshot['requires_refund'])
            || in_array(strtolower(trim((string) ($state['upstream_status'] ?? ''))), ['failed', 'error'], true)) {
            throw new BusinessException('原开通单暂不支持自动确认');
        }

        $target = $this->boundTarget($service);
        if ((string) ($state['upstream_host_id'] ?? '') !== $target['host_id']
            || (int) ($state['supplier_id'] ?? 0) !== $target['supplier_id']) {
            throw new BusinessException('主控绑定与原开通回执不一致');
        }

        return $target + ['invoice_id' => $invoice->id, 'purchase_key' => $invoice->idempotency_key];
    }

    private function boundTarget(Service $service): array
    {
        $identity = $this->bindings->serviceUpstreamIdentity($service);
        if (($identity['provider_key'] ?? null) !== ProviderKey::MOFANG_CLOUD_API
            || empty($identity['supplier_id']) || empty($identity['upstream_host_id'])
            || (int) $identity['upstream_host_id'] < 1
            || (string) (int) $identity['upstream_host_id'] !== $identity['upstream_host_id']) {
            throw new BusinessException('当前实例未绑定受支持的主控');
        }

        // 控制台使用供应商当前账号，必须和实例开通时记录的主控账号一致。
        $supplier = $this->bindings->supplierForService($service);
        $account = $supplier ? $this->bindings->supplierBindingProjection($supplier) : [];
        $rows = ServiceUpstreamBinding::query()->where('service_id', $service->id)
            ->where('provider_key', $identity['provider_key'])
            ->where('upstream_service_id', $identity['upstream_host_id'])
            ->limit(2)->get(['id', 'supplier_plugin_binding_id']);
        $bound = $rows->first();
        if ($rows->count() !== 1 || empty($account['id'])
            || ! $supplier || (int) $supplier->id !== $identity['supplier_id']
            || ($account['provider_key'] ?? null) !== $identity['provider_key']
            || (int) $bound->supplier_plugin_binding_id !== $account['id']) {
            throw new BusinessException('实例的主控账号绑定不一致');
        }
        $state = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        if ((string) ($state['upstream_host_id'] ?? '') !== (string) $identity['upstream_host_id']
            || (int) ($state['supplier_id'] ?? 0) !== (int) $identity['supplier_id']) {
            throw new BusinessException('实例的主控账号绑定不一致');
        }

        return [
            'supplier_id' => $identity['supplier_id'],
            'host_id' => $identity['upstream_host_id'],
            'binding_id' => $bound->id,
            'account' => array_intersect_key($account, array_flip(['id', 'base_url', 'account_name'])),
        ];
    }

    public static function awaitingPayment(Service $service): bool
    {
        return is_array($service->provision_data ?? null)
            && ($service->provision_data['zjmf_awaiting_payment'] ?? null) === true;
    }

    public static function currentInvoiceMatches(Service $service, Invoice $purchase): bool
    {
        // 续费履约会更新服务的 invoice_id，但不会改写原始订单和下游绑定。
        return (int) $service->invoice_id === (int) $purchase->id
            || Invoice::query()->whereKey($service->invoice_id)->where('service_id', $service->id)
                ->where('user_id', $purchase->user_id)->where('product_id', $purchase->product_id)
                ->where('type', InvoiceType::RENEW)->where('status', InvoiceStatus::PAID)->exists();
    }
}
