<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Services\System\OperationLogService;
use App\Support\LocalRenewalBillingPolicy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 管理端免费加时：仅顺延本站计费的已开通实例到期时间。
 *
 * 加时是纯本地业务日期变更，不建单、不扣款、不访问上游；与本地续费共用服务行锁，
 * 任何资格或日期复核都必须发生在锁内，避免陈旧详情或并发续费造成重复加时。
 */
class ServiceExpiryService
{
    private const MAX_DAYS = 3650;

    private const MAX_TIMESTAMP = 2147483647;

    public function __construct(
        private LocalRenewalBillingPolicy $localRenewalBillingPolicy,
        private OperationLogService $operationLogService,
    ) {}

    public function canExtend(Service $service): bool
    {
        try {
            $this->assertCanExtend($service);

            return true;
        } catch (BusinessException) {
            return false;
        }
    }

    public function assertCanExtend(Service $service): void
    {
        if ($service->expires_at === null) {
            throw new BusinessException('当前实例没有到期时间，不支持免费加时');
        }
        if ((int) $service->status !== ServiceStatus::ACTIVE || ! Carbon::parse($service->expires_at)->isFuture()) {
            throw new BusinessException('仅已开通且未到期的实例可以免费加时');
        }
        if (BillingCycle::normalize((string) $service->billing_cycle) === BillingCycle::ON_TRIAL) {
            throw new BusinessException('试用实例不支持免费加时');
        }
        if ((int) $service->auto_renew !== 0) {
            throw new BusinessException('请先关闭自动续费后再加时');
        }

        $provisionData = $service->provision_data;
        foreach (['renew_inflight', 'upgrade_inflight', 'direct_upgrade_pending'] as $key) {
            if (! empty($provisionData[$key])) {
                throw new BusinessException('实例有处理中的续费或升级，请稍后再试');
            }
        }
        if (! $this->localRenewalBillingPolicy->isSelfBilled($service, $provisionData)) {
            throw new BusinessException('当前实例的到期时间由上游管理，不支持免费加时');
        }
        if ($this->hasProcessingOrderOrInvoice((int) $service->id)) {
            throw new BusinessException('实例有处理中的续费或升级，请稍后再试');
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function extend(
        User $user,
        int $serviceId,
        int $days,
        string $expectedExpiresAt,
        ?string $reason = null,
        array $context = [],
    ): Service {
        $reason = trim((string) ($reason ?? ''));

        return DB::transaction(function () use ($user, $serviceId, $days, $expectedExpiresAt, $reason, $context): Service {
            $service = Service::query()
                ->with('product')
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->findOrFail($serviceId);

            $this->assertCanExtend($service);
            $expiry = $service->expires_at === null ? null : Carbon::parse($service->expires_at);
            if (! $expiry instanceof Carbon || $expiry->toDateTimeString() !== $expectedExpiresAt) {
                throw new BusinessException('到期时间已变化，请刷新后重新确认加时天数');
            }
            if ($days < 1 || $days > self::MAX_DAYS) {
                throw new BusinessException('单次可加时 1 至 3650 天');
            }

            $newExpiry = $expiry->copy()->addDays($days);
            if ($newExpiry->timestamp > self::MAX_TIMESTAMP) {
                throw new BusinessException('新到期时间超出系统支持范围，请减少加时天数');
            }

            $previousExpiresAt = $expiry->toDateTimeString();
            $service->forceFill(['expires_at' => $newExpiry])->save();
            $this->operationLogService->writeServiceConsoleLogOrFail($service, 'service.console.expiry.extend', [
                'category' => 'service',
                'summary' => "管理员加时 {$days} 天，到期时间由 {$previousExpiresAt} 延至 {$newExpiry->toDateTimeString()}",
                'previous_expires_at' => $previousExpiresAt,
                'expires_at' => $newExpiry->toDateTimeString(),
                'extend_days' => $days,
                'reason' => $reason !== '' ? $reason : null,
            ], [
                'actor_type' => 'admin',
                'actor_user_id' => (int) ($context['operator_id'] ?? 0),
                'actor_name' => (string) ($context['operator_name'] ?? ''),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
                'ip_address' => (string) ($context['ip_address'] ?? ''),
            ]);

            return $service;
        }, 3);
    }

    private function hasProcessingOrderOrInvoice(int $serviceId): bool
    {
        $processingOrder = Order::query()
            ->where('service_id', $serviceId)
            ->whereIn('type', [OrderType::RENEW, OrderType::UPGRADE])
            ->whereIn('status', [OrderStatus::PAID, OrderStatus::PROCESSING])
            ->exists();
        if ($processingOrder) {
            return true;
        }

        $paidInvoices = Invoice::query()
            ->where('service_id', $serviceId)
            ->whereIn('type', [OrderType::RENEW, OrderType::UPGRADE])
            ->where('status', InvoiceStatus::PAID)
            ->get(['id', 'config_snapshot']);
        foreach ($paidInvoices as $invoice) {
            if (! empty($invoice->config_snapshot['fulfillment_pending'])) {
                return true;
            }
        }

        return false;
    }
}
