<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\ServiceStatus;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\ServiceUpstreamDeletionEvidence;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Upstream\ProviderKey;
use App\Support\DatabaseSchema;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;

/**
 * 财务上游删除证据：只从真实主机详情/状态同步响应中记录，独立于 services.provision_data 保存。
 *
 * 证据的有效性同时依赖当前真实 service_upstream_bindings 身份；改绑、换主机、换供应商、
 * 换 provider 或新的非 deleted 状态都会使旧证据失效/不再匹配。
 */
final class ServiceDeletionEvidenceService
{
    public const SOURCE_HOST_DETAIL = 'upstream_host_detail';

    public const SOURCE_STATUS_SYNC = 'upstream_status_sync';

    public const IDENTITY_ERROR = '上游删除信息与当前实例绑定不一致，请重新同步';

    public function __construct(private readonly PluginBindingResolver $bindings) {}

    /**
     * 记录一次真实同步结果。
     *
     * - domainstatus 为空（运行态补丁/空响应）不制造也不清除证据；
     * - domainstatus=deleted 且当前真实绑定身份匹配 provider/supplier/host id 才落有效证据；
     * - 身份不一致或非财务 provider 不落证据，同时失效该服务旧的有效证据；
     * - 非 deleted 的新状态失效旧证据，避免资源恢复后仍可退款。
     */
    public function recordFromHost(Service $service, array $host, string $source, ?string $traceId = null): ?ServiceUpstreamDeletionEvidence
    {
        if (! DatabaseSchema::hasTableOrView('service_upstream_deletion_evidence')) {
            return null;
        }
        if (! in_array($source, [self::SOURCE_HOST_DETAIL, self::SOURCE_STATUS_SYNC], true)) {
            return null;
        }

        $status = strtolower(trim((string) ($host['domainstatus'] ?? '')));
        if ($status === '') {
            return null;
        }

        return DB::transaction(function () use ($service, $host, $source, $traceId, $status): ?ServiceUpstreamDeletionEvidence {
            $current = Service::query()
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->lockForUpdate()
                ->find((int) $service->id);
            if (! $current instanceof Service) {
                return null;
            }

            // 绑定行可能刚由写入器更新，身份必须从数据库当前真实行重新解析。
            $this->bindings->forgetService((int) $current->id);
            $identity = $this->bindings->serviceUpstreamIdentity($current);
            $bindingId = (int) ($identity['binding_id'] ?? 0);
            $providerKey = (string) ($identity['provider_key'] ?? '');
            $supplierId = (int) ($identity['supplier_id'] ?? 0);
            $boundHostId = $this->normalizePositiveId($identity['upstream_host_id'] ?? null);
            $isFinance = $providerKey === ProviderKey::ZJMF_FINANCE_API;
            $identityValid = $isFinance
                && $bindingId > 0
                && $supplierId > 0
                && $boundHostId !== null;

            if ($status !== 'deleted') {
                $this->invalidateRowsForServiceId((int) $current->id, 'upstream_status_changed:'.mb_substr($status, 0, 80));
                $this->clearIdentityError($current, $bindingId);

                return null;
            }

            if (! $identityValid) {
                $this->invalidateRowsForServiceId(
                    (int) $current->id,
                    $isFinance ? 'identity_unverifiable' : 'provider_not_supported'
                );
                if ($isFinance) {
                    $this->markIdentityError($current, $bindingId);
                } else {
                    $this->clearIdentityError($current, $bindingId);
                }

                return null;
            }

            $responseHostId = array_key_exists('id', $host)
                ? $this->normalizePositiveId($host['id'])
                : null;
            if ($responseHostId === null || $responseHostId !== $boundHostId) {
                $this->invalidateRowsForServiceId((int) $current->id, 'identity_mismatch');
                $this->markIdentityError($current, $bindingId);

                return null;
            }

            $now = now();
            $evidence = ServiceUpstreamDeletionEvidence::query()->updateOrCreate(
                [
                    'service_upstream_binding_id' => $bindingId,
                    'upstream_host_id' => $boundHostId,
                ],
                [
                    'service_id' => (int) $current->id,
                    'provider_key' => $providerKey,
                    'supplier_id' => $supplierId,
                    'upstream_status' => 'deleted',
                    'source' => $source,
                    'confirmed_at' => $now,
                    'invalidated_at' => null,
                    'invalidated_reason' => null,
                    'trace_id' => $this->normalizeTraceId($traceId ?? ($current->trace_id ?? null)),
                ]
            );

            // 同一服务的旧绑定/旧主机证据必须失效，不能拿旧证据覆盖当前身份。
            ServiceUpstreamDeletionEvidence::query()
                ->where('service_id', (int) $current->id)
                ->whereNull('invalidated_at')
                ->where(function ($query) use ($bindingId, $boundHostId): void {
                    $query->where('service_upstream_binding_id', '<>', $bindingId)
                        ->orWhere('upstream_host_id', '<>', $boundHostId);
                })
                ->update([
                    'invalidated_at' => $now,
                    'invalidated_reason' => 'superseded_by_current_binding',
                    'updated_at' => $now,
                ]);

            $this->clearIdentityError($current, $bindingId);

            return $evidence->fresh();
        }, 3);
    }

    public function invalidateForServiceId(int $serviceId, string $reason): int
    {
        return $this->invalidateRowsForServiceId($serviceId, $reason);
    }

    public function invalidateForService(Service $service, string $reason): int
    {
        return $this->invalidateRowsForServiceId((int) $service->id, $reason);
    }

    /**
     * 当前证据是否足以放行财务已删除实例的退款。
     *
     * @param  array{binding_id?: int, supplier_id?: int|null, upstream_host_id?: string|null, provider_key?: string|null}|null  $identity
     */
    public function confirmsFinanceDeletion(Service $service, ?array $identity = null): bool
    {
        if (! DatabaseSchema::hasTableOrView('service_upstream_deletion_evidence')) {
            return false;
        }
        if ($service->trashed() || (int) $service->status !== ServiceStatus::CANCELLED) {
            return false;
        }

        if ($identity === null) {
            $this->bindings->forgetService((int) $service->id);
            $identity = $this->bindings->serviceUpstreamIdentity($service);
        }

        $bindingId = (int) ($identity['binding_id'] ?? 0);
        $providerKey = (string) ($identity['provider_key'] ?? '');
        $supplierId = (int) ($identity['supplier_id'] ?? 0);
        $hostId = $this->normalizePositiveId($identity['upstream_host_id'] ?? null);
        if ($bindingId <= 0
            || $providerKey !== ProviderKey::ZJMF_FINANCE_API
            || $supplierId <= 0
            || $hostId === null) {
            return false;
        }

        $stored = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->bindings->serviceProvisionProjection($service);
        $expectedIdentity = [
            'provider_key' => $providerKey,
            'supplier_id' => $supplierId,
            'upstream_host_id' => $hostId,
        ];

        if (! $this->matchesIdentity($stored, $expectedIdentity)
            || ! $this->containsOnlyHost($stored, $hostId)
            || $this->normalizeStatus($stored['upstream_status'] ?? null) !== 'deleted'
            || trim((string) ($stored['status_sync_error'] ?? '')) !== ''
            || trim((string) ($stored['provision_error'] ?? '')) !== '') {
            return false;
        }
        // 绑定投影的 upstream_status 可能来自运行态 status_key（如 deleted host 仍带 off），
        // 不能因此否定独立证据；但身份、多主机与错误状态仍必须一致/无异常。
        if (! $this->matchesIdentity($projection, $expectedIdentity)
            || ! $this->containsOnlyHost($projection, $hostId)
            || trim((string) ($projection['status_sync_error'] ?? '')) !== ''
            || trim((string) ($projection['provision_error'] ?? '')) !== '') {
            return false;
        }

        $binding = ServiceUpstreamBinding::query()->find($bindingId);
        if (! $binding instanceof ServiceUpstreamBinding
            || trim((string) ($binding->last_sync_error ?? '')) !== ''
            || (string) $binding->provider_key !== $providerKey
            || (string) $binding->upstream_service_id !== $hostId) {
            return false;
        }

        return ServiceUpstreamDeletionEvidence::query()
            ->where('service_id', (int) $service->id)
            ->where('service_upstream_binding_id', $bindingId)
            ->where('provider_key', $providerKey)
            ->where('supplier_id', $supplierId)
            ->where('upstream_host_id', $hostId)
            ->where('upstream_status', 'deleted')
            ->whereIn('source', [self::SOURCE_HOST_DETAIL, self::SOURCE_STATUS_SYNC])
            ->whereNull('invalidated_at')
            ->whereNotNull('confirmed_at')
            ->exists();
    }

    private function invalidateRowsForServiceId(int $serviceId, string $reason): int
    {
        if (! DatabaseSchema::hasTableOrView('service_upstream_deletion_evidence')) {
            return 0;
        }
        if ($serviceId <= 0) {
            return 0;
        }

        return ServiceUpstreamDeletionEvidence::query()
            ->where('service_id', $serviceId)
            ->whereNull('invalidated_at')
            ->update([
                'invalidated_at' => now(),
                'invalidated_reason' => mb_substr(trim($reason) !== '' ? trim($reason) : 'invalidated', 0, 120),
                'updated_at' => now(),
            ]);
    }

    private function markIdentityError(Service $current, int $bindingId): void
    {
        $stored = is_array($current->provision_data ?? null) ? $current->provision_data : [];
        if (($stored['status_sync_error'] ?? '') !== self::IDENTITY_ERROR) {
            $stored['status_sync_error'] = self::IDENTITY_ERROR;
            $current->forceFill(['provision_data' => $stored])->save();
        }
        if ($bindingId > 0) {
            ServiceUpstreamBinding::query()
                ->whereKey($bindingId)
                ->update(['last_sync_error' => self::IDENTITY_ERROR, 'updated_at' => now()]);
        }
    }

    private function clearIdentityError(Service $current, int $bindingId): void
    {
        $stored = is_array($current->provision_data ?? null) ? $current->provision_data : [];
        if (($stored['status_sync_error'] ?? '') === self::IDENTITY_ERROR) {
            unset($stored['status_sync_error']);
            $current->forceFill(['provision_data' => $stored])->save();
        }
        if ($bindingId > 0) {
            ServiceUpstreamBinding::query()
                ->whereKey($bindingId)
                ->where('last_sync_error', self::IDENTITY_ERROR)
                ->update(['last_sync_error' => null, 'updated_at' => now()]);
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array{provider_key: string, supplier_id: int, upstream_host_id: string}  $identity
     */
    private function matchesIdentity(array $state, array $identity): bool
    {
        return (string) ($state['provider_key'] ?? '') === $identity['provider_key']
            && (int) ($state['supplier_id'] ?? 0) === $identity['supplier_id']
            && $this->normalizePositiveId($state['upstream_host_id'] ?? null) === $identity['upstream_host_id'];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function containsOnlyHost(array $state, string $hostId): bool
    {
        $hosts = $state['upstream_host_ids'] ?? [];
        if ($hosts === []) {
            return true;
        }
        foreach (is_array($hosts) ? $hosts : [$hosts] as $host) {
            if ($this->normalizePositiveId($host) !== $hostId) {
                return false;
            }
        }

        return true;
    }

    private function normalizeStatus(mixed $value): string
    {
        return strtolower(trim((string) ($value ?? '')));
    }

    private function normalizePositiveId(mixed $value): ?string
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }
        $value = ltrim(trim((string) $value), '0');

        return $value !== '' && ctype_digit($value) ? $value : null;
    }

    private function normalizeTraceId(mixed $value): ?string
    {
        $traceId = trim((string) ($value ?? ''));

        return $traceId !== '' ? mb_substr($traceId, 0, 64) : null;
    }
}
