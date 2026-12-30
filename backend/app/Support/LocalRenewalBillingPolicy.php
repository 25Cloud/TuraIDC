<?php

declare(strict_types=1);

namespace App\Support;

use App\Constants\BillingCycle;
use App\Constants\ServiceStatus;
use App\Models\Service;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\Contracts\UsesLocalRenewalBilling;
use App\Services\Upstream\ProviderResolver;

/**
 * 明确区分“本站维护续费与到期时间”的自营/本地实例和真正走上游续费的实例。
 *
 * 只有本地计费才允许免费加时、或在快照同步时保留较晚的本地到期时间；
 * 声明了上游续费能力的驱动始终以上游到期结果为准（含更早的纠错、退款、降配）。
 */
final class LocalRenewalBillingPolicy
{
    public function __construct(
        private readonly ProviderResolver $providerResolver,
        private readonly PluginBindingResolver $bindingResolver,
    ) {}

    /**
     * @param  array<string, mixed>|null  $provisionData
     */
    public function isSelfBilled(Service $service, ?array $provisionData = null): bool
    {
        $provider = $this->providerResolver->resolveForService($service);
        if ($provider->supports(ProvidesRenewal::class)) {
            return false;
        }

        $provisionData ??= $service->provision_data;
        $bindingId = trim((string) ($this->bindingResolver->upstreamServiceIdForService($service) ?? ''));
        $provisionHostId = trim((string) ($provisionData['upstream_host_id'] ?? ''));
        $hasUpstreamBinding = ! in_array($bindingId, ['', '0'], true)
            || ! in_array($provisionHostId, ['', '0'], true)
            || ($provisionData['source_type'] ?? null) === 'upstream';
        if (! $hasUpstreamBinding) {
            return true;
        }

        return $provider->supports(UsesLocalRenewalBilling::class)
            && ctype_digit($bindingId)
            && (int) $bindingId > 0;
    }

    /**
     * 快照同步是否应保留比上游更晚的本地到期时间。
     *
     * 仅限自营/本地计费、已开通、关闭自动续费且非试用的实例；普通上游计费实例
     * 必须接受上游更早的 nextduedate，避免把退款、降配、纠错持续回写回旧日期。
     */
    public function shouldPreserveLaterLocalExpiry(Service $service): bool
    {
        if (! $this->isSelfBilled($service)) {
            return false;
        }
        if ((int) $service->status !== ServiceStatus::ACTIVE || (int) $service->auto_renew !== 0) {
            return false;
        }

        return BillingCycle::normalize((string) $service->billing_cycle) !== BillingCycle::ON_TRIAL;
    }
}
