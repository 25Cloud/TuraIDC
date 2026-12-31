<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Provisioning\ServiceRenewService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * 管理端退款前的资源守卫（第一阶段：只读取本地记录，不调用上游）。
 *
 * 原则：
 * - 账单、订单以及通过 services.invoice_id / order_id 反向关联的实例必须一起检查；
 * - 缺失关联、跨用户关联、软删实例、已开通/暂停/到期/取消实例默认拦截；
 * - PENDING 必须确认没有创建上游资源，才允许走原有未开通退款；
 * - 续费账单按续费履约状态判断，不因原实例 ACTIVE 一律误伤已确认未履约的续费；
 * - 所有异常/不确定状态 fail-closed，由管理员先在实例控制台同步或回收资源。
 */
final class InvoiceRefundResourceGuard
{
    public const RESOURCE_BLOCKED = '账单已开通服务，请先在服务控制台处理资源后再退款';

    public const RENEW_BLOCKED = '续费账单已履约或上游续费扣费待核实，请先核对续费履约记录后再退款';

    public function __construct(
        private readonly PluginBindingResolver $bindings,
        private readonly ServiceDeletionEvidenceService $deletionEvidence,
    ) {}

    public function assertRefundable(Invoice $invoice): void
    {
        $reason = $this->blockedReason($invoice, lockForUpdate: true);
        if ($reason !== null) {
            throw new BusinessException($reason);
        }
    }

    public function blockedReason(Invoice $invoice, bool $lockForUpdate = false): ?string
    {
        if (! empty($invoice->config_snapshot['direct_renew_checkpoint'])) {
            return '上游续费结果待核实，请先核对供应商扣费记录';
        }

        $orderId = (int) ($invoice->order_id ?? 0);
        $loadedOrder = $invoice->relationLoaded('order') ? $invoice->getRelation('order') : null;
        $order = $loadedOrder instanceof Order
            ? $loadedOrder
            : ($orderId > 0 ? Order::query()->find($orderId) : null);

        if ($orderId > 0 && (! $order instanceof Order || (int) $order->user_id !== (int) $invoice->user_id)) {
            return self::RESOURCE_BLOCKED;
        }

        $isRenew = $this->isRenewInvoice($invoice, $order);
        $linkedIds = [(int) $invoice->service_id, $order instanceof Order ? (int) ($order->service_id ?? 0) : 0];
        if ($isRenew) {
            $linkedIds[] = (int) ($this->configSnapshot($invoice)['renew_service_id'] ?? 0);
            $linkedIds[] = (int) ($this->configSnapshot($order)['renew_service_id'] ?? 0);
        }
        $linkedIds = array_values(array_unique(array_filter($linkedIds, static fn (int $id): bool => $id > 0)));

        $services = Service::query()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->where(function (Builder $query) use ($linkedIds, $invoice, $orderId): void {
                $query->whereIn('id', $linkedIds)->orWhere('invoice_id', (int) $invoice->id);
                if ($orderId > 0) {
                    $query->orWhere('order_id', $orderId);
                }
            })
            ->orderBy('id')
            ->when($lockForUpdate, fn (Builder $query) => $query->lockForUpdate())
            ->get();

        // 账单/订单显式指向的实例若已硬删或跨用户，不能当作“没有资源”放行。
        if (array_diff($linkedIds, $services->modelKeys()) !== []) {
            return self::RESOURCE_BLOCKED;
        }

        $renewTargetIds = $isRenew ? $this->renewTargetIds($invoice, $order) : [];
        if ($isRenew && $renewTargetIds === []) {
            return self::RENEW_BLOCKED;
        }

        return $this->bindings->withReadScope(function () use ($services, $invoice, $order, $isRenew, $renewTargetIds): ?string {
            $this->bindings->preloadServiceBindings($services->modelKeys());
            $cancelledServiceIds = $services
                ->filter(static fn (Service $service): bool => (int) $service->status === ServiceStatus::CANCELLED)
                ->modelKeys();
            if ($cancelledServiceIds !== []) {
                $this->bindings->preloadServiceSnapshots($cancelledServiceIds);
            }

            foreach ($services as $service) {
                if ((int) $service->user_id !== (int) $invoice->user_id) {
                    return self::RESOURCE_BLOCKED;
                }

                // 软删只擦掉了本地记录，不代表上游资源已回收；续费目标同样不能例外。
                if ($service->trashed()) {
                    return self::RESOURCE_BLOCKED;
                }

                // 明确核实未交付的已付升级账单：原实例仍为旧规格，允许走正常退款（仍受权限/限额/支付/hold检查）。
                if ($this->failedDirectUpgradeNotDelivered($invoice, $order, $service)) {
                    continue;
                }

                $binding = $this->bindings->serviceUpstreamIdentity($service);

                if ($isRenew && in_array((int) $service->id, $renewTargetIds, true)) {
                    $status = (int) $service->status;
                    if ($status === ServiceStatus::CANCELLED
                        && ! $this->deletionEvidence->confirmsFinanceDeletion($service, $binding)) {
                        return self::RESOURCE_BLOCKED;
                    }
                    if ($status === ServiceStatus::PENDING && $this->standardServiceBlocked($service, $binding)) {
                        return self::RESOURCE_BLOCKED;
                    }

                    $renewBlocked = $this->renewBlockedReason($invoice, $service);
                    if ($renewBlocked !== null) {
                        return $renewBlocked;
                    }

                    continue;
                }

                if ($this->standardServiceBlocked($service, $binding)) {
                    return self::RESOURCE_BLOCKED;
                }
            }

            return null;
        });
    }

    private function standardServiceBlocked(Service $service, ?array $binding = null): bool
    {
        if ($service->trashed()) {
            return true;
        }

        $status = (int) $service->status;
        if ($status === ServiceStatus::CANCELLED) {
            // 只有当前真实财务绑定 + 独立证据表确认的上游删除实例才放行；
            // 手工取消、无证据、旧 last_synced_at、错身份与其它 provider 一律拦截。
            return ! $this->deletionEvidence->confirmsFinanceDeletion($service, $binding);
        }
        // 第一阶段继续保守拦截已开通/暂停/到期；只有明确“未创建上游资源”的 PENDING 才放行。
        if ($status !== ServiceStatus::PENDING) {
            return true;
        }

        $stored = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        if ($this->hasHostValue($stored['upstream_host_id'] ?? null)
            || ! empty($stored['upstream_host_ids'])
            || $this->hasPositiveValue($stored['upstream_invoice_id'] ?? null)
            || trim((string) ($stored['upstream_provision_uncertain_at'] ?? '')) !== ''
            || ! empty($stored['renew_inflight'])) {
            return true;
        }

        $binding ??= $this->bindings->serviceUpstreamIdentity($service);
        if ($this->hasHostValue($binding['upstream_host_id'] ?? null)) {
            return true;
        }

        return false;
    }

    private function failedDirectUpgradeNotDelivered(Invoice $invoice, ?Order $order, Service $service): bool
    {
        if ($invoice->type !== OrderType::UPGRADE || ! $order instanceof Order || $order->type !== OrderType::UPGRADE) {
            return false;
        }
        if ((int) $invoice->status !== InvoiceStatus::PAID || ! $invoice->paid_at
            || (int) $order->status === OrderStatus::COMPLETED
            || (int) $service->status === ServiceStatus::CANCELLED) {
            return false;
        }
        $invoiceSnapshot = $this->configSnapshot($invoice);
        $orderSnapshot = $this->configSnapshot($order);
        $serviceData = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $invoiceReconcile = is_array($invoiceSnapshot['direct_upgrade_reconciliation'] ?? null)
            ? $invoiceSnapshot['direct_upgrade_reconciliation'] : [];
        $orderReconcile = is_array($orderSnapshot['direct_upgrade_reconciliation'] ?? null)
            ? $orderSnapshot['direct_upgrade_reconciliation'] : [];
        $serviceReconcile = is_array($serviceData['direct_upgrade_reconciliation'] ?? null)
            ? $serviceData['direct_upgrade_reconciliation'] : [];
        if (($invoiceReconcile['status'] ?? '') !== 'failed' || ($orderReconcile['status'] ?? '') !== 'failed'
            || ($serviceReconcile['status'] ?? '') !== 'failed') {
            return false;
        }
        if ((int) ($invoiceReconcile['order_id'] ?? 0) !== (int) $order->id
            || (int) ($orderReconcile['order_id'] ?? 0) !== (int) $order->id) {
            return false;
        }
        if ((int) $service->id !== (int) $invoice->service_id && (int) $service->id !== (int) $order->service_id) {
            return false;
        }
        if (! empty($serviceData['direct_upgrade_pending'])
            || trim((string) ($orderSnapshot['direct_upgrade_submitted_at'] ?? '')) !== '') {
            return false;
        }
        $meta = (array) data_get($order->config_pricing_snapshot ?? [], 'meta', []);
        $targetProductId = (int) ($meta['product_id'] ?? 0);

        return $targetProductId > 0 && (int) $service->product_id !== $targetProductId;
    }

    private function renewBlockedReason(Invoice $invoice, Service $service): ?string
    {
        $snapshot = $this->configSnapshot($invoice);
        $provision = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $serviceRenewInvoiceId = (int) ($provision['renew_invoice_id'] ?? 0);
        $belongsToInvoice = $serviceRenewInvoiceId === (int) $invoice->id
            || (int) ($provision['last_renew_invoice_id'] ?? 0) === (int) $invoice->id;

        // 已确认履约：无论原实例状态如何都不允许再退。
        if (app(ServiceRenewService::class)->isRenewInvoiceFulfilled($invoice, $service)) {
            return self::RENEW_BLOCKED;
        }

        $invoiceStatus = strtolower(trim((string) ($snapshot['renew_fulfillment_status'] ?? '')));
        $serviceStatus = $belongsToInvoice
            ? strtolower(trim((string) ($provision['renew_fulfillment_status'] ?? '')))
            : '';
        $statuses = array_values(array_filter([$invoiceStatus, $serviceStatus], static fn (string $status): bool => $status !== ''));

        if (in_array('succeeded', $statuses, true) || in_array('processing', $statuses, true)) {
            return self::RENEW_BLOCKED;
        }

        $upstreamInvoiceId = $this->positiveInt($snapshot['upstream_invoice_id'] ?? null);
        $serviceUpstreamInvoiceId = $belongsToInvoice && $serviceRenewInvoiceId === (int) $invoice->id
            ? $this->positiveInt($provision['upstream_invoice_id'] ?? null)
            : 0;
        if ($upstreamInvoiceId > 0 || $serviceUpstreamInvoiceId > 0) {
            return self::RENEW_BLOCKED;
        }

        if (! empty($snapshot['renew_inflight'])
            || ($belongsToInvoice && ! empty($provision['renew_inflight']))
            || ! empty($snapshot['renew_recovery_context'])
            || ($belongsToInvoice && ! empty($provision['renew_recovery_context']))) {
            return self::RENEW_BLOCKED;
        }

        // 明确失败且没有上游账单/inflight/恢复上下文：确认未履约、未扣上游，可退。
        if (in_array('failed', $statuses, true)) {
            return null;
        }

        // processing 之外的其他显式状态（含未知状态）保守拦截。
        if ($statuses !== []) {
            return self::RENEW_BLOCKED;
        }

        // 没有任何履约状态记录：视为“已付待履约”。若已有尝试/错误/续费成功时间戳，
        // 说明可能已提交上游或已由旧版本履约，必须人工核对，不能直接放行。
        $invoiceAttemptAt = trim((string) ($snapshot['last_renew_attempt_at'] ?? ''));
        $serviceAttemptAt = $belongsToInvoice ? trim((string) ($provision['last_renew_attempt_at'] ?? '')) : '';
        $invoiceError = trim((string) ($snapshot['renew_error'] ?? ''));
        $serviceError = $belongsToInvoice ? trim((string) ($provision['renew_error'] ?? '')) : '';
        if ($invoiceAttemptAt !== '' || $serviceAttemptAt !== '' || $invoiceError !== '' || $serviceError !== '') {
            return self::RENEW_BLOCKED;
        }

        // 旧版本可能没有续费账单号，只留下成功时间；只要服务在该账单支付后成功续费过，
        // 就无法证明这笔续费未履约，保守转人工核对。
        $lastRenewedAt = trim((string) ($provision['last_renewed_at'] ?? ''));
        $paidAtText = trim((string) ($invoice->paid_at ?? ''));
        $paidAtTimestamp = $paidAtText !== '' ? strtotime($paidAtText) : false;
        $lastRenewedTimestamp = $lastRenewedAt !== '' ? strtotime($lastRenewedAt) : false;
        if ($paidAtTimestamp !== false && $lastRenewedTimestamp !== false && $lastRenewedTimestamp >= $paidAtTimestamp) {
            return self::RENEW_BLOCKED;
        }

        return null;
    }

    private function isRenewInvoice(Invoice $invoice, ?Order $order): bool
    {
        return $invoice->type === InvoiceType::RENEW || $order?->type === OrderType::RENEW;
    }

    /**
     * @return array<int, int>
     */
    private function renewTargetIds(Invoice $invoice, ?Order $order): array
    {
        $ids = [
            (int) ($this->configSnapshot($invoice)['renew_service_id'] ?? 0),
            (int) ($this->configSnapshot($order)['renew_service_id'] ?? 0),
            (int) $invoice->service_id,
            $order instanceof Order ? (int) ($order->service_id ?? 0) : 0,
        ];

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /**
     * @return array<string, mixed>
     */
    private function configSnapshot(Invoice|Order|null $model): array
    {
        if (! $model instanceof Invoice && ! $model instanceof Order) {
            return [];
        }

        return is_array($model->config_snapshot ?? null) ? $model->config_snapshot : [];
    }

    private function hasHostValue(mixed $value): bool
    {
        $hostId = trim((string) ($value ?? ''));

        return $hostId !== '' && $hostId !== '0';
    }

    private function hasPositiveValue(mixed $value): bool
    {
        return $this->positiveInt($value) > 0;
    }

    private function positiveInt(mixed $value): int
    {
        if (is_int($value)) {
            return max($value, 0);
        }
        if (is_string($value) && ctype_digit(trim($value))) {
            return (int) trim($value);
        }

        return 0;
    }
}
