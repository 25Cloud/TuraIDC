<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\ServiceRefundHold;
use App\Support\DatabaseSchema;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * 退款期间对 PENDING 未交付实例/订单的持久 hold。
 *
 * 目的：管理端退款通过资源守卫后、资金动作前落 hold，阻止并发/后续自动开通、重试、
 * 人工“重新开通”再向上游提交。只有真正成功/失败退款的调用方负责释放本次新建的 hold；
 * 成功退款后 hold 保留作为审计阻断，由人工核对后显式释放。
 */
final class ServiceRefundHoldService
{
    private const TABLE = 'service_refund_holds';

    /**
     * 与 InvoiceRefundResourceGuard 相同的关联口径，供退款预检先锁住相关订单的开通串行锁。
     *
     * @return array<int, int>
     */
    public function provisionLockOrderIdsForInvoice(Invoice $invoice): array
    {
        if (! $this->available()) {
            return [];
        }

        $orderIds = [];
        if ((int) ($invoice->order_id ?? 0) > 0) {
            $orderIds[] = (int) $invoice->order_id;
        }
        foreach ($this->linkedServices($invoice, false) as $service) {
            if ((int) ($service->order_id ?? 0) > 0) {
                $orderIds[] = (int) $service->order_id;
            }
        }

        $orderIds = array_values(array_unique(array_filter($orderIds, static fn (int $id): bool => $id > 0)));
        sort($orderIds);

        return $orderIds;
    }

    /**
     * 必须在调用方已开启事务并已锁住 invoice/order/关联 services 后调用。
     * 始终为本次退款的 invoice/order 创建主 hold（service_id=0），不依赖是否已有 service；
     * 同时为关联的 PENDING 实例创建精确 service hold。已有同 invoice hold 幂等复用，
     * 其他 invoice 的 active hold 冲突拒绝。
     *
     * @param  array<string, mixed>  $context
     * @return array{active_ids: array<int, int>, created_ids: array<int, int>}
     */
    public function acquireForInvoice(Invoice $invoice, array $context = []): array
    {
        if (! $this->available()) {
            return ['active_ids' => [], 'created_ids' => []];
        }

        $services = $this->linkedServices($invoice, true);
        $invoiceId = (int) $invoice->id;
        $orderId = (int) ($invoice->order_id ?? 0);
        $serviceIds = $services->modelKeys();
        $primaryOrderId = $orderId > 0 ? $orderId : 0;
        if ($primaryOrderId <= 0) {
            foreach ($services as $service) {
                if ((int) ($service->order_id ?? 0) > 0) {
                    $primaryOrderId = (int) $service->order_id;
                    break;
                }
            }
        }

        $existingHolds = ServiceRefundHold::query()
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at')
            ->where(function ($query) use ($serviceIds, $orderId, $invoiceId): void {
                $query->where('invoice_id', $invoiceId);
                if ($serviceIds !== []) {
                    $query->orWhereIn('service_id', $serviceIds);
                }
                if ($orderId > 0) {
                    $query->orWhere('order_id', $orderId);
                }
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $differentInvoiceIds = $existingHolds
            ->pluck('invoice_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0 && $id !== $invoiceId)
            ->unique()
            ->values()
            ->all();
        if ($differentInvoiceIds !== []) {
            $invoiceStatuses = Invoice::query()
                ->whereIn('id', $differentInvoiceIds)
                ->pluck('status', 'id');
            foreach ($differentInvoiceIds as $differentInvoiceId) {
                $status = (int) ($invoiceStatuses[$differentInvoiceId] ?? InvoiceStatus::UNPAID);
                // 已完成退款的历史账单 hold 只是审计阻断，不应阻止同订单另一张账单正常退款；
                // 仍未完成（含网关结果未知/人工待核）的 hold 才表示同订单退款正在处理中。
                if (! in_array($status, [InvoiceStatus::REFUNDED, InvoiceStatus::PARTIALLY_REFUNDED], true)) {
                    throw new BusinessException('该实例或订单存在其他退款处理中，请等待完成或人工核对后再试');
                }
            }
        }

        $holdsByService = $existingHolds->groupBy('service_id');
        $createdIds = [];
        $now = now();
        $reason = trim((string) ($context['refund_hold_reason'] ?? 'refund_pending'));
        $reason = $reason !== '' ? mb_substr($reason, 0, 120) : 'refund_pending';
        $traceId = trim((string) ($context['trace_id'] ?? $invoice->trace_id ?? ''));
        $traceId = $traceId !== '' ? mb_substr($traceId, 0, 64) : null;
        $createdBy = trim((string) ($context['operator_name'] ?? ($context['operator_id'] ?? 'system')));
        $createdBy = $createdBy !== '' ? mb_substr($createdBy, 0, 100) : 'system';

        // 主 hold：即使此刻还没有任何 service 行（并发 ensureLocalService 可能稍后创建），
        // 也先占住本次退款的 invoice/order，Provision 侧按 invoice/order 也能查到。
        $existingPrimary = $existingHolds->first(
            static fn (ServiceRefundHold $hold): bool => (int) $hold->service_id === 0
                && (int) $hold->invoice_id === $invoiceId
        );
        if (! $existingPrimary instanceof ServiceRefundHold) {
            $primary = ServiceRefundHold::query()->create([
                'service_id' => 0,
                'user_id' => (int) $invoice->user_id,
                'order_id' => $primaryOrderId > 0 ? $primaryOrderId : null,
                'invoice_id' => $invoiceId,
                'reason' => $reason,
                'trace_id' => $traceId,
                'created_by' => $createdBy,
                'active_flag' => ServiceRefundHold::ACTIVE_FLAG,
                'released_at' => null,
                'release_reason' => null,
            ]);
            $createdIds[] = (int) $primary->id;
        }

        foreach ($services as $service) {
            if ((int) $service->status !== ServiceStatus::PENDING) {
                continue;
            }
            $serviceId = (int) $service->id;
            if ($holdsByService->has($serviceId)) {
                continue;
            }

            $hold = ServiceRefundHold::query()->create([
                'service_id' => $serviceId,
                'user_id' => (int) $invoice->user_id,
                'order_id' => (int) ($service->order_id ?? 0) > 0
                    ? (int) $service->order_id
                    : ($orderId > 0 ? $orderId : null),
                'invoice_id' => $invoiceId,
                'reason' => $reason,
                'trace_id' => $traceId,
                'created_by' => $createdBy,
                'active_flag' => ServiceRefundHold::ACTIVE_FLAG,
                'released_at' => null,
                'release_reason' => null,
            ]);
            $createdIds[] = (int) $hold->id;
        }

        $activeIds = $existingHolds->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $activeIds = array_values(array_unique(array_merge($activeIds, $createdIds)));

        return ['active_ids' => $activeIds, 'created_ids' => $createdIds];
    }

    /**
     * 只释放本次失败请求新建的 hold；绝不触碰此前已有的 hold。
     *
     * @param  array<int, int|string>  $holdIds
     */
    public function releaseForAttempt(array $holdIds, string $reason): int
    {
        if (! $this->available()) {
            return 0;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $holdIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        return ServiceRefundHold::query()
            ->whereIn('id', $ids)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at')
            ->update([
                'active_flag' => null,
                'released_at' => now(),
                'release_reason' => $this->normalizeReason($reason),
                'updated_at' => now(),
            ]);
    }

    public function releaseActiveForServiceId(int $serviceId, string $reason = 'manual_release'): int
    {
        if (! $this->available() || $serviceId <= 0) {
            return 0;
        }

        return ServiceRefundHold::query()
            ->where('service_id', $serviceId)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at')
            ->update([
                'active_flag' => null,
                'released_at' => now(),
                'release_reason' => $this->normalizeReason($reason),
                'updated_at' => now(),
            ]);
    }

    public function releaseActiveForOrderId(int $orderId, string $reason = 'manual_release'): int
    {
        if (! $this->available() || $orderId <= 0) {
            return 0;
        }

        return ServiceRefundHold::query()
            ->where('order_id', $orderId)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at')
            ->update([
                'active_flag' => null,
                'released_at' => now(),
                'release_reason' => $this->normalizeReason($reason),
                'updated_at' => now(),
            ]);
    }

    public function releaseActiveForInvoiceId(int $invoiceId, string $reason = 'manual_release'): int
    {
        if (! $this->available() || $invoiceId <= 0) {
            return 0;
        }

        return ServiceRefundHold::query()
            ->where('invoice_id', $invoiceId)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at')
            ->update([
                'active_flag' => null,
                'released_at' => now(),
                'release_reason' => $this->normalizeReason($reason),
                'updated_at' => now(),
            ]);
    }

    public function activeHoldForProvision(Service $service, ?int $orderId = null): ?ServiceRefundHold
    {
        if (! $this->available()) {
            return null;
        }

        $serviceId = (int) $service->id;
        $orderId = (int) ($orderId ?? $service->order_id ?? 0);
        $invoiceIds = Invoice::query()
            ->where(function ($query) use ($serviceId, $orderId, $service): void {
                $query->where('service_id', $serviceId);
                if ($orderId > 0) {
                    $query->orWhere('order_id', $orderId);
                }
                if ((int) ($service->invoice_id ?? 0) > 0) {
                    $query->orWhere('id', (int) $service->invoice_id);
                }
            })
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return ServiceRefundHold::query()
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at')
            ->where(function ($query) use ($serviceId, $orderId, $invoiceIds): void {
                $query->where('service_id', $serviceId);
                if ($orderId > 0) {
                    $query->orWhere('order_id', $orderId);
                }
                if ($invoiceIds !== []) {
                    $query->orWhereIn('invoice_id', $invoiceIds);
                }
            })
            ->orderBy('id')
            ->first();
    }

    public function activeHoldForOrder(int $orderId): ?ServiceRefundHold
    {
        if (! $this->available() || $orderId <= 0) {
            return null;
        }

        return ServiceRefundHold::query()
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at')
            ->where('order_id', $orderId)
            ->orderBy('id')
            ->first();
    }

    public function activeHoldForInvoice(int $invoiceId): ?ServiceRefundHold
    {
        if (! $this->available() || $invoiceId <= 0) {
            return null;
        }

        return ServiceRefundHold::query()
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at')
            ->where('invoice_id', $invoiceId)
            ->orderBy('id')
            ->first();
    }

    /**
     * @return EloquentCollection<int, Service>
     */
    private function linkedServices(Invoice $invoice, bool $lockForUpdate): EloquentCollection
    {
        $order = (int) ($invoice->order_id ?? 0) > 0
            ? Order::query()->find((int) $invoice->order_id)
            : null;
        $linkedIds = [(int) $invoice->service_id, $order instanceof Order ? (int) ($order->service_id ?? 0) : 0];
        if ($invoice->type === InvoiceType::RENEW || $order?->type === OrderType::RENEW) {
            $invoiceSnapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
            $orderSnapshot = $order instanceof Order && is_array($order->config_snapshot ?? null) ? $order->config_snapshot : [];
            $linkedIds[] = (int) ($invoiceSnapshot['renew_service_id'] ?? 0);
            $linkedIds[] = (int) ($orderSnapshot['renew_service_id'] ?? 0);
        }
        $linkedIds = array_values(array_unique(array_filter($linkedIds, static fn (int $id): bool => $id > 0)));

        return Service::query()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->where(function ($query) use ($linkedIds, $invoice, $order): void {
                if ($linkedIds !== []) {
                    $query->whereIn('id', $linkedIds);
                }
                $invoiceMethod = $linkedIds !== [] ? 'orWhere' : 'where';
                $query->{$invoiceMethod}('invoice_id', (int) $invoice->id);
                if ($order instanceof Order) {
                    $query->orWhere('order_id', (int) $order->id);
                }
            })
            ->orderBy('id')
            ->when($lockForUpdate, static fn ($query) => $query->lockForUpdate())
            ->get();
    }

    private function available(): bool
    {
        return DatabaseSchema::hasTableOrView(self::TABLE);
    }

    private function normalizeReason(string $reason): string
    {
        $reason = trim($reason);

        return mb_substr($reason !== '' ? $reason : 'released', 0, 120);
    }
}
