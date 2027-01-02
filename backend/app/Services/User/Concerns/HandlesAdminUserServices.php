<?php

declare(strict_types=1);

namespace App\Services\User\Concerns;

use App\Constants\BillingCycle;
use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\AccountTransaction;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceUpgradeService;
use App\Services\Finance\ServiceDeletionEvidenceService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\Provisioning\AdminServiceProductChangeService;
use App\Services\Provisioning\ServiceExpiryService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\Contracts\ProvidesHostTermination;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use App\Support\ManualServiceStatusOverride;
use App\Support\ServiceHostname;
use App\Support\TextSanitizer;
use App\Support\UpstreamInstanceId;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

trait HandlesAdminUserServices
{
    /**
     * 用户服务列表
     */
    public function services(User $user, array $filters, int $perPage = 20)
    {
        return $this->clientServiceConsoleService->paginateForUser($user, array_merge($filters, [
            'page_size' => $perPage,
        ]));
    }

    /**
     * 用户服务详情
     */
    public function serviceDetail(User $user, int $serviceId, bool $refreshRemote = false, bool $includeSensitiveConnection = true): array
    {
        return $this->clientServiceConsoleService->getDetailForUser($user, $serviceId, $refreshRemote, $includeSensitiveConnection);
    }

    public function serviceBaseDetail(User $user, int $serviceId, bool $includeSensitiveConnection = true): array
    {
        return $this->clientServiceConsoleService->getBaseDetailForUser($user, $serviceId, $includeSensitiveConnection);
    }

    public function serviceRemoteStatusPatch(User $user, int $serviceId, bool $includeSensitiveConnection = true, bool $forceRefresh = false): array
    {
        return $this->clientServiceConsoleService->getRemoteStatusPatchForUser($user, $serviceId, $includeSensitiveConnection, $forceRefresh);
    }

    public function refreshServiceStatuses(User $user, array $serviceIds = []): array
    {
        $ids = collect($serviceIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $services = Service::query()
            ->select([
                'id',
                'user_id',
                'product_id',
                'name',
                'domain',
                'status',
                'provision_data',
                'expires_at',
            ])
            ->where('user_id', $user->id)
            ->when($ids !== [], fn ($query) => $query->whereIn('id', $ids))
            ->get();

        throw_if($services->isEmpty(), new BusinessException('没有可刷新的服务记录'));

        return $this->serviceStatusSyncService->syncServices($services);
    }

    /**
     * 更新用户服务业务信息
     */
    public function updateServiceMeta(User $user, int $serviceId, array $data, array $context = []): array
    {
        if (isset($data['extend_days'])) {
            return $this->extendServiceExpiry($user, $serviceId, $data, $context);
        }

        $service = Service::query()
            ->with(['product.supplier', 'user'])
            ->where('user_id', $user->id)
            ->findOrFail($serviceId);

        $currentProvisionData = $this->serviceProvisionData($service);
        $currentProvisionData = ManualServiceStatusOverride::keepLegacyMarker($currentProvisionData, $service);
        $previousStatus = (int) $service->status;
        $newStatus = array_key_exists('status', $data) ? (int) $data['status'] : null;
        throw_if($newStatus !== null && ! array_key_exists($newStatus, ServiceStatus::$labels), new BusinessException('请选择有效的实例状态'));
        $clearManualStatus = ! empty($data['clear_manual_status']);
        throw_if(
            $clearManualStatus && $newStatus !== null,
            new BusinessException('清除人工状态覆盖与设置状态请分开操作')
        );
        $previousStatusLabel = ServiceStatus::label($previousStatus, $currentProvisionData);
        $previousCustomHostname = ServiceHostname::custom($currentProvisionData);
        $previousAmount = round((float) ($service->amount ?? 0), 2);
        $previousSupplierId = $this->resolveServiceSupplierId($service, $currentProvisionData);
        $previousUpstreamProductId = $this->resolveServiceUpstreamProductId($service, $currentProvisionData);
        $previousUpstreamHostId = $this->resolveServiceUpstreamHostId($service, $currentProvisionData);
        $supportsUpstream = $this->supportsManagedUpstream($service->product);
        $hasUpstreamBinding = $previousSupplierId > 0 || $this->bindingResolver()->upstreamServiceIdForService($service) !== null;
        $rawAmount = $data['amount'] ?? null;
        $newAmount = $rawAmount === null ? null : round((float) $rawAmount, 2);
        $rawSupplierId = $data['supplier_id'] ?? null;
        $supplierId = $rawSupplierId === null ? null : (int) $rawSupplierId;
        $rawUpstreamProductId = $data['upstream_product_id'] ?? null;
        $upstreamProductId = $rawUpstreamProductId === null ? null : (int) $rawUpstreamProductId;
        $rawUpstreamHostId = $data['upstream_host_id'] ?? null;
        $upstreamHostId = $rawUpstreamHostId === null ? null : UpstreamInstanceId::normalize($rawUpstreamHostId);
        throw_if($rawUpstreamHostId !== null && $upstreamHostId === null, new BusinessException('请输入有效的上游主机 ID'));
        $selectedSupplier = null;

        if ($newAmount !== null) {
            throw_if($newAmount < 0, new BusinessException('请输入有效的购买价格'));
        }

        if ($supplierId !== null) {
            $selectedSupplier = Supplier::query()
                ->enabled()
                ->find($supplierId);

            throw_if(! $selectedSupplier instanceof Supplier, new BusinessException('请选择有效的上游接口'));
            app(UpstreamBindingWriter::class)->syncSupplierBinding($selectedSupplier);
            throw_if(
                ! app(ProviderResolver::class)->resolveForSupplier($selectedSupplier)->supports(ProvidesConsoleRuntime::class),
                new BusinessException('当前上游接口不支持实例控制')
            );
            throw_if(
                $upstreamHostId === null && $upstreamProductId === null,
                new BusinessException('重新绑定上游接口时必须填写新的上游产品 ID 或上游实例 ID')
            );
        }

        if ($upstreamProductId !== null) {
            throw_if($upstreamProductId <= 0, new BusinessException('请输入有效的上游产品 ID'));
            throw_if(
                $supplierId === null && $upstreamHostId === null,
                new BusinessException('更换上游产品 ID 时必须同时绑定上游接口或上游实例 ID')
            );
        }

        if ($upstreamHostId !== null) {
            throw_if(
                ! $supportsUpstream && ! $hasUpstreamBinding && ! $selectedSupplier instanceof Supplier,
                new BusinessException('当前服务未接入可控上游，无法修改上游主机 ID')
            );
        }

        $traceId = trim((string) ($context['trace_id'] ?? ''));
        $operatorId = (int) (($context['operator_id'] ?? 0) ?: 0);
        $operatorName = trim((string) ($context['operator_name'] ?? ''));
        $rawServiceName = array_key_exists('service_name', $data) ? (string) ($data['service_name'] ?? '') : null;
        $newServiceName = $rawServiceName === null ? 'skip' : mb_substr(TextSanitizer::clean($rawServiceName), 0, 120);
        $clearCustomHostname = ! empty($data['clear_custom_hostname']);
        $newCustomHostname = 'skip';

        if ($clearCustomHostname) {
            $newCustomHostname = '';
        } elseif (array_key_exists('custom_hostname', $data)) {
            $rawCustomHostname = trim((string) ($data['custom_hostname'] ?? ''));
            $normalizedCustomHostname = $rawCustomHostname !== ''
                ? $this->settingService->normalizeHostname($rawCustomHostname, true)
                : '';

            if ($rawCustomHostname !== '' && $normalizedCustomHostname === '') {
                throw new BusinessException('请输入有效的自定义主机名');
            }

            $newCustomHostname = $normalizedCustomHostname;
        }

        $productPricing = Service::extractSupportedRenewPricing(
            is_array($service->product?->pricing ?? null) ? $service->product->pricing : []
        );
        $currentRenewPricing = $service->resolveRenewPricingConfig($productPricing);
        $renewCycles = Service::SUPPORTED_RENEW_BILLING_CYCLES;
        foreach (array_keys($currentRenewPricing) as $cycle) {
            if (isset(BillingCycle::EXTENDED_LABELS[$cycle])) {
                $renewCycles[$cycle] = BillingCycle::EXTENDED_LABELS[$cycle];
            }
        }
        $amountChangedForPricing = $newAmount !== null
            && $newAmount > 0
            && abs($newAmount - $previousAmount) > 0.0001;
        $nextRenewPricing = $amountChangedForPricing
            ? Service::buildDefaultRenewPricing(
                $productPricing,
                (string) $service->billing_cycle,
                $newAmount,
            )
            : [];
        $storedLockedPricing = is_array($service->locked_pricing ?? null) ? $service->locked_pricing : [];
        $hasStructuredLockedPricing = false;
        foreach ($renewCycles as $cycle => $label) {
            if (is_array($storedLockedPricing[$cycle] ?? null)) {
                $hasStructuredLockedPricing = true;
                break;
            }
        }

        // 处理续费配置：clear_locked_pricing=true 恢复默认快照，否则按传入值更新，未传则跳过
        $clearLocked = ! empty($data['clear_locked_pricing']);
        $newLockedPricing = 'skip';

        if ($clearLocked) {
            $newLockedPricing = $service->resetRenewPricingConfig($productPricing);
        } elseif (isset($data['locked_pricing']) && is_array($data['locked_pricing'])) {
            $newLockedPricing = [];

            foreach ($renewCycles as $cycle => $cycleLabel) {
                $incoming = is_array($data['locked_pricing'][$cycle] ?? null) ? $data['locked_pricing'][$cycle] : [];
                $currentCycleConfig = is_array($currentRenewPricing[$cycle] ?? null) ? $currentRenewPricing[$cycle] : [
                    'enabled' => false,
                    'base_amount' => null,
                    'manual_amount' => null,
                ];

                $baseAmount = $this->normalizePositiveAmount($currentCycleConfig['base_amount'] ?? null);
                $manualAmount = array_key_exists('manual_amount', $incoming)
                    ? $this->normalizePositiveAmount($incoming['manual_amount'])
                    : $this->normalizePositiveAmount($currentCycleConfig['manual_amount'] ?? null);
                $enabled = array_key_exists('enabled', $incoming)
                    ? filter_var($incoming['enabled'], FILTER_VALIDATE_BOOLEAN)
                    : (bool) ($currentCycleConfig['enabled'] ?? false);

                $effectiveAmount = $manualAmount !== null && $manualAmount > 0 ? $manualAmount : $baseAmount;
                if ($enabled && ($effectiveAmount === null || $effectiveAmount <= 0)) {
                    throw new BusinessException("{$cycleLabel}已开启，请填写有效续费价格");
                }

                $newLockedPricing[$cycle] = [
                    'enabled' => (bool) ($enabled && $effectiveAmount !== null && $effectiveAmount > 0),
                    'base_amount' => $baseAmount !== null && $baseAmount > 0 ? number_format($baseAmount, 2, '.', '') : null,
                    'manual_amount' => $manualAmount !== null && $manualAmount > 0 ? number_format($manualAmount, 2, '.', '') : null,
                ];
            }
        }

        // 实例金额与手动续费价原本相同，说明两者仍是同一份报价；
        // 管理员只改实例金额时同步这类续费价，避免下次续费继续沿用旧金额。
        // 已经不同的手动续费价属于明确的人工覆盖，不能被实例金额改动带走。
        // 未配置 locked_pricing 时保持原样，不凭空生成快照。
        if ($amountChangedForPricing && ! $clearLocked) {
            $pricingToUpdate = is_array($newLockedPricing)
                ? $newLockedPricing
                : ($hasStructuredLockedPricing ? $currentRenewPricing : null);
            $pricingChangedByAmount = false;

            if (is_array($pricingToUpdate)) {
                foreach ($renewCycles as $cycle => $label) {
                    $currentCycleConfig = is_array($currentRenewPricing[$cycle] ?? null)
                        ? $currentRenewPricing[$cycle]
                        : [];
                    $nextCycleConfig = is_array($nextRenewPricing[$cycle] ?? null)
                        ? $nextRenewPricing[$cycle]
                        : [];
                    $entry = is_array($pricingToUpdate[$cycle] ?? null) ? $pricingToUpdate[$cycle] : [];
                    $currentBaseAmount = $this->normalizePositiveAmount($currentCycleConfig['base_amount'] ?? null);
                    $currentManualAmount = $this->normalizePositiveAmount($currentCycleConfig['manual_amount'] ?? null);
                    $targetManualAmount = $this->normalizePositiveAmount($entry['manual_amount'] ?? null);
                    $nextBaseAmount = $this->normalizePositiveAmount($nextCycleConfig['base_amount'] ?? null);

                    if (
                        $currentManualAmount !== null
                        && $this->sameRenewPricingAmount($currentManualAmount, $currentBaseAmount)
                        && $this->sameRenewPricingAmount($targetManualAmount, $currentManualAmount)
                        && $nextBaseAmount !== null
                        && ! $this->sameRenewPricingAmount($nextBaseAmount, $currentManualAmount)
                    ) {
                        $entry['manual_amount'] = number_format($nextBaseAmount, 2, '.', '');
                        // 价格沿用原来的手动计价方式；这里只替换仍与实例金额绑定的数值。
                        $pricingChangedByAmount = true;
                    }

                    if ($nextBaseAmount !== null && array_key_exists('base_amount', $entry)) {
                        $nextBaseText = number_format($nextBaseAmount, 2, '.', '');
                        $entryBaseAmount = $this->normalizePositiveAmount($entry['base_amount'] ?? null);
                        if (! $this->sameRenewPricingAmount($entryBaseAmount, $nextBaseAmount)) {
                            $entry['base_amount'] = $nextBaseText;
                            $pricingChangedByAmount = true;
                        }
                    }

                    $pricingToUpdate[$cycle] = $entry;
                }
            }

            if ($pricingChangedByAmount) {
                $newLockedPricing = $pricingToUpdate;
            }
        }

        $supplierChanged = false;
        $supplierProductChanged = false;
        $amountChanged = false;
        $upstreamHostChanged = false;

        DB::transaction(function () use (
            $service,
            $newAmount,
            $newStatus,
            $clearManualStatus,
            $selectedSupplier,
            $upstreamHostId,
            $upstreamProductId,
            $currentProvisionData,
            $traceId,
            $operatorId,
            $operatorName,
            $newLockedPricing,
            $newServiceName,
            $newCustomHostname,
            &$supplierChanged,
            &$supplierProductChanged,
            &$amountChanged,
            &$upstreamHostChanged,
            $previousAmount,
            $previousSupplierId,
            $previousUpstreamProductId,
            $previousUpstreamHostId
        ) {
            // 与免费加时、本地续费共用同一服务行锁，明确串行化状态订正/元数据更新的提交顺序。
            Service::query()->lockForUpdate()->findOrFail($service->id);
            $provisionData = $currentProvisionData;
            $fillData = [];

            if ($newStatus !== null) {
                // 手工订正只更新本地业务状态与暂停原因，不向主控发送指令；后续控制台读取走本地快照。
                $fillData['status'] = $newStatus;
                $manualSuspendedReason = $newStatus === ServiceStatus::SUSPENDED
                    ? ManualServiceStatusOverride::MANUAL_SUSPENDED_REASON
                    : null;
                $fillData['suspended_reason'] = $manualSuspendedReason;
                $provisionData = ManualServiceStatusOverride::set($provisionData, $newStatus, $manualSuspendedReason, [
                    'operator_id' => $operatorId,
                    'operator_name' => $operatorName,
                    'trace_id' => $traceId,
                ]);
            } elseif ($clearManualStatus) {
                $existingOverride = ManualServiceStatusOverride::fromArray($provisionData);
                $provisionData = ManualServiceStatusOverride::clear($provisionData);
                if ($existingOverride !== null
                    && (string) ($service->suspended_reason ?? '') === (string) ($existingOverride['suspended_reason'] ?? '')) {
                    $fillData['suspended_reason'] = null;
                }
            }

            if ($newAmount !== null) {
                $fillData['amount'] = $newAmount;
                $amountChanged = abs($newAmount - $previousAmount) > 0.0001;
            }

            if ($selectedSupplier instanceof Supplier) {
                $providerKey = $this->resolveSupplierProviderKey($selectedSupplier);
                throw_if($providerKey === '', new BusinessException('供应商未配置上游插件绑定，无法绑定上游实例'));

                $provisionData['source_type'] = 'upstream';
                $provisionData['provider_key'] = $providerKey;
                $provisionData['supplier_id'] = (int) $selectedSupplier->id;
                $provisionData['upstream_product_id'] = $upstreamProductId ?? $this->resolveProductUpstreamProductId($service->product);
                $supplierChanged = (int) $selectedSupplier->id !== $previousSupplierId;
                $supplierProductChanged = (int) $provisionData['upstream_product_id'] !== $previousUpstreamProductId;
            }

            if ($upstreamHostId !== null) {
                $provisionData['source_type'] = 'upstream';
                $existingProvider = $selectedSupplier instanceof Supplier
                    ? $this->resolveSupplierProviderKey($selectedSupplier)
                    : $this->resolveServiceProviderKey($service, $provisionData);
                throw_if($existingProvider === '', new BusinessException('服务未配置上游插件绑定，无法绑定上游实例'));

                $provisionData['provider_key'] = $existingProvider;
                $provisionData['supplier_id'] = $selectedSupplier instanceof Supplier
                    ? (int) $selectedSupplier->id
                    : $this->resolveServiceSupplierId($service, $provisionData);
                $provisionData['upstream_product_id'] = $upstreamProductId
                    ?? $this->resolveServiceUpstreamProductId($service, $provisionData);
                $supplierProductChanged = (int) $provisionData['upstream_product_id'] !== $previousUpstreamProductId;
                $provisionData['upstream_host_id'] = $upstreamHostId;
                $provisionData['last_manual_linked_at'] = now()->format('Y-m-d H:i:s');
                // 手工绑定实例 = 人已经核实上游确实存在这台机器，上一轮的「结果未确认」标记随之作废，
                // 否则闸门会一直挡住后续的开通/续费动作。
                unset(
                    $provisionData['upstream_provision_uncertain_at'],
                    $provisionData['upstream_provision_uncertain_reason']
                );
                $upstreamHostChanged = $upstreamHostId !== $previousUpstreamHostId;
                $provisionData = $this->syncUpstreamHostIdsAfterSwitch($provisionData, $upstreamHostId, $upstreamHostChanged);
            }

            if ($supplierChanged || $supplierProductChanged || $upstreamHostChanged) {
                unset(
                    $provisionData['connection_secret'],
                    $provisionData['connection_cached_at'],
                    $provisionData['last_synced_at'],
                    $provisionData['last_status_sync_at'],
                    $provisionData['last_status_sync_attempt_at'],
                    $provisionData['status_sync_error'],
                    $provisionData['runtime_status'],
                    $provisionData['runtime_description'],
                    $provisionData['host_config_option'],
                    $provisionData['assigned_ips'],
                    $provisionData['dedicated_ip'],
                    $provisionData['nat_remote_address'],
                    $provisionData['nat_remote_host'],
                    $provisionData['nat_remote_port'],
                    $provisionData['nat_remote_checked_at'],
                    $provisionData['upstream_status'],
                    $provisionData['upstream_product_name'],
                    $provisionData['os'],
                    $provisionData['provision_error']
                );
            }

            if ($traceId !== '') {
                $provisionData['trace_id'] = $traceId;
            }

            if ($operatorId > 0) {
                $provisionData['updated_from_admin_id'] = $operatorId;
            }

            if ($operatorName !== '') {
                $provisionData['updated_from_admin_name'] = $operatorName;
            }

            if ($newServiceName !== 'skip') {
                $provisionData = ServiceHostname::rememberDefaultServiceName($provisionData, (string) ($service->name ?? ''));
                $provisionData = ServiceHostname::writeCustomServiceName($provisionData, (string) $newServiceName, [
                    'operator_id' => $operatorId,
                    'operator_name' => $operatorName,
                ]);
                $fillData['name'] = ServiceHostname::resolveInstanceName($service, $provisionData);
            }

            if ($newCustomHostname !== 'skip') {
                $provisionData = ServiceHostname::writeCustomHostname($provisionData, (string) $newCustomHostname, [
                    'operator_id' => $operatorId,
                    'operator_name' => $operatorName,
                ]);
            }
            $fillData['provision_data'] = $provisionData;

            // 'skip' 表示请求未传 locked_pricing 字段，保持现有值不变
            if ($newLockedPricing !== 'skip') {
                $fillData['locked_pricing'] = $newLockedPricing;
            }

            $service->forceFill($fillData)->save();

            if ($newStatus !== null && $newStatus !== ServiceStatus::CANCELLED) {
                app(ServiceDeletionEvidenceService::class)->invalidateForServiceId(
                    (int) $service->id,
                    'manual_status_change'
                );
            }
            if ($supplierChanged || $supplierProductChanged || $upstreamHostChanged) {
                app(ServiceDeletionEvidenceService::class)->invalidateForServiceId(
                    (int) $service->id,
                    'manual_binding_change'
                );
            }
        });

        $service = $service->refresh()->loadMissing(['product', 'order']);
        if ($supplierChanged || $supplierProductChanged || $upstreamHostChanged || $newServiceName !== 'skip' || $newCustomHostname !== 'skip' || $newStatus !== null || $clearManualStatus) {
            app(ServiceUpstreamBindingWriter::class)->syncServiceState(
                $service,
                $service->product,
                (array) ($service->provision_data ?? [])
            );
        }
        app(ServiceDetailService::class)->forgetDetailCaches($service);

        if ($newCustomHostname !== 'skip' && $previousCustomHostname !== $newCustomHostname) {
            try {
                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.hostname.update', [
                    'category' => 'service',
                    'summary' => $newCustomHostname !== '' ? '设置自定义主机名' : '清空自定义主机名',
                    'hostname' => $newCustomHostname,
                    'previous_hostname' => $previousCustomHostname,
                ], [
                    'actor_type' => 'admin',
                    'actor_user_id' => $operatorId,
                    'actor_name' => $operatorName,
                    'trace_id' => $traceId,
                ]);
            } catch (\Throwable $exception) {
                Log::warning('[管理员更新服务业务信息] 自定义主机名日志写入失败', [
                    'user_id' => $user->id,
                    'service_id' => $service->id,
                    'operator_id' => $operatorId,
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);
            }
        }

        if ($newServiceName !== 'skip') {
            try {
                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.name.update', [
                    'category' => 'service',
                    'summary' => trim((string) ($service->name ?? '')) !== '' ? '管理员更新实例名称' : '管理员清空实例名称',
                    'service_name' => (string) ($service->name ?? ''),
                ], [
                    'actor_type' => 'admin',
                    'actor_user_id' => $operatorId,
                    'actor_name' => $operatorName,
                    'trace_id' => $traceId,
                    'ip_address' => (string) ($context['ip_address'] ?? ''),
                ]);
            } catch (\Throwable $exception) {
                Log::warning('[管理员更新服务业务信息] 实例名称日志写入失败', [
                    'user_id' => $user->id,
                    'service_id' => $service->id,
                    'operator_id' => $operatorId,
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);
            }
        }

        if ($amountChanged || $supplierChanged || $supplierProductChanged || $upstreamHostChanged || $newLockedPricing !== 'skip' || $newStatus !== null || $clearManualStatus) {
            try {
                $renewPricingChanges = [];
                if ($newLockedPricing !== 'skip') {
                    foreach ($renewCycles as $cycle => $label) {
                        $entry = is_array($newLockedPricing[$cycle] ?? null) ? $newLockedPricing[$cycle] : [];
                        $renewPricingChanges[] = [
                            'billing_cycle' => $cycle,
                            'billing_cycle_label' => $label,
                            'enabled' => (bool) ($entry['enabled'] ?? false),
                            'manual_amount' => $entry['manual_amount'] ?? null,
                        ];
                    }
                }

                $latestProvisionData = $this->serviceProvisionData($service);
                $statusSummary = $newStatus !== null && $newStatus !== $previousStatus
                    ? '实例状态由'.$previousStatusLabel.'更新为'.ServiceStatus::label($newStatus, $latestProvisionData)
                    : ($clearManualStatus ? '已清除人工状态覆盖' : '管理员更新实例业务信息');
                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.meta.update', [
                    'category' => 'service',
                    'summary' => $statusSummary,
                    ...($newStatus !== null || $clearManualStatus ? [
                        'previous_status' => $previousStatus,
                        'previous_status_label' => $previousStatusLabel,
                        'status' => (int) $service->status,
                        'status_label' => ServiceStatus::label((int) $service->status, $latestProvisionData),
                        'manual_status_cleared' => $clearManualStatus,
                    ] : []),
                    'previous_amount' => number_format($previousAmount, 2, '.', ''),
                    'amount' => number_format((float) $service->amount, 2, '.', ''),
                    'previous_supplier_id' => $previousSupplierId > 0 ? $previousSupplierId : null,
                    'supplier_id' => (int) (($latestProvisionData['supplier_id'] ?? 0) ?: 0),
                    'supplier_name' => $selectedSupplier?->name,
                    'previous_upstream_product_id' => $previousUpstreamProductId > 0 ? $previousUpstreamProductId : null,
                    'upstream_product_id' => (int) (($latestProvisionData['upstream_product_id'] ?? 0) ?: 0),
                    'previous_upstream_host_id' => $previousUpstreamHostId,
                    'upstream_host_id' => UpstreamInstanceId::normalize($latestProvisionData['upstream_host_id'] ?? null) ?? 0,
                    'clear_locked_pricing' => ! empty($data['clear_locked_pricing']),
                    'renew_pricing_changes' => $renewPricingChanges,
                ], [
                    'actor_type' => 'admin',
                    'actor_user_id' => $operatorId,
                    'actor_name' => $operatorName,
                    'trace_id' => $traceId,
                    'ip_address' => (string) ($context['ip_address'] ?? ''),
                ]);
            } catch (\Throwable $exception) {
                Log::warning('[管理员更新服务业务信息] 操作日志写入失败', [
                    'user_id' => $user->id,
                    'service_id' => $service->id,
                    'operator_id' => $operatorId,
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);
            }
        }

        // 上游绑定切换属于「本地写」：事务提交 + 绑定行同步完成后必须立刻返回。
        //
        // 这里此前强制 getDetailForUser($user, $serviceId, true) 同步拉取上游，
        // 生产实测单次 fetchRemoteState 耗时 26.2s（详情 0.9s + 电源状态 5.4s +
        // 3 个 area HTML 页 6.7/5.0/6.4s + NAT 抓取），远超管理端 axios 的 10s 超时：
        // nginx 记 499、界面提示「失败」，但数据库其实已经写入
        // （service_upstream_bindings 已出现新的 upstream_service_id 行）。
        //
        // 因此改为读本地快照立即返回，上游数据交给后台同步任务补齐。
        if ($supplierChanged || $supplierProductChanged || $upstreamHostChanged) {
            // 上游侧身份变了，事务里已清空来自上游的本地快照字段：
            // 派发一次后台同步，把新上游主机的数据拉回来（内部 10 秒节流，不会打爆上游）。
            app(ServiceDetailService::class)->dispatchBackgroundSync($service);
        }

        if (($newStatus !== null || $clearManualStatus) && ! $supplierChanged && ! $supplierProductChanged && ! $upstreamHostChanged) {
            // 普通详情读取可能按快照新鲜度派发远端同步；手工改状态走纯本地详情，避免刚写入的状态被立即覆盖。
            return $this->clientServiceConsoleService->getBaseDetailForUser($user, $serviceId);
        }

        return $this->clientServiceConsoleService->getDetailForUser($user, $serviceId, false);
    }

    /**
     * 本地改绑实例商品（不调用上游、不修改实例名/域名/状态/到期时间/计费周期/自动续费）。
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function changeServiceProduct(User $user, int $serviceId, array $data, array $context = []): array
    {
        return app(AdminServiceProductChangeService::class)->change($user, $serviceId, $data, $context);
    }

    /**
     * 自营实例免费加时：只改到期时间，不修改状态、暂停原因或计费信息。
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     */
    private function extendServiceExpiry(User $user, int $serviceId, array $data, array $context): array
    {
        $service = app(ServiceExpiryService::class)->extend(
            $user,
            $serviceId,
            (int) $data['extend_days'],
            (string) $data['expected_expires_at'],
            isset($data['reason']) ? (string) $data['reason'] : null,
            $context,
        );

        app(ServiceDetailService::class)->forgetDetailCaches($service);

        // 手工加时是本地业务日期变更，直接返回本地详情，不触发远端同步。
        return $this->clientServiceConsoleService->getBaseDetailForUser($user, $serviceId);
    }

    /**
     * 用户服务电源操作
     */
    public function servicePower(User $user, int $serviceId, string $action, array $context = []): array
    {
        return $this->clientServiceConsoleService->powerActionForUser($user, $serviceId, $action, $context);
    }

    /**
     * 用户服务模块状态
     */
    public function serviceModuleStatus(User $user, int $serviceId, string $type = 'host'): array
    {
        return $this->clientServiceConsoleService->getModuleStatusForUser($user, $serviceId, $type);
    }

    /**
     * 用户服务重装系统选项
     */
    public function serviceReinstallOptions(User $user, int $serviceId, bool $forceRefresh = false): array
    {
        return $this->clientServiceConsoleService->getReinstallOptionsForUser($user, $serviceId, $forceRefresh);
    }

    /**
     * 用户服务重置密码
     */
    public function serviceResetPassword(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->resetPasswordForUser($user, $serviceId, $data, $context);
    }

    /**
     * 用户服务重装系统
     */
    public function serviceReinstall(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->reinstallForUser($user, $serviceId, $data, $context);
    }

    /**
     * 暂停服务（用户端/管理端）
     */
    public function suspendService(User $user, int $serviceId, array $data = [], array $context = []): array
    {
        return $this->clientServiceConsoleService->suspendForUser($user, $serviceId, $data, $context);
    }

    /**
     * 解除暂停服务（用户端/管理端）
     */
    public function unsuspendService(User $user, int $serviceId, array $context = []): array
    {
        return $this->clientServiceConsoleService->unsuspendForUser($user, $serviceId, $context);
    }

    /**
     * 续费预览（管理端复用）
     */
    public function renewServicePreview(User $user, int $serviceId, ?string $billingCycle = null): array
    {
        return $this->renewService()->previewForUser($user, $serviceId, $billingCycle);
    }

    /**
     * 创建续费订单（管理端复用）
     */
    public function renewServiceOrder(User $user, int $serviceId, string $billingCycle, array $context = []): array
    {
        $order = $this->renewService()->createRenewOrderForUser($user, $serviceId, $billingCycle, 0, $context);

        return [
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'amount' => round((float) $order->amount, 2),
            'invoice_id' => (int) ($order->invoice?->id ?? 0),
            'invoice_no' => (string) ($order->invoice?->invoice_no ?? ''),
        ];
    }

    private function renewService(): ServiceRenewService
    {
        return $this->renewService ??= app(ServiceRenewService::class);
    }

    /**
     * 服务救援模式（管理端复用用户端控制台能力）
     */
    public function serviceRescue(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->rescueForUser($user, $serviceId, $data, $context);
    }

    /**
     * 服务监控（单图）
     */
    public function serviceMonitor(User $user, int $serviceId, array $filters = []): array
    {
        return $this->clientServiceConsoleService->getMonitorForUser($user, $serviceId, $filters);
    }

    /**
     * 服务监控（批量）
     */
    public function serviceMonitorBatch(User $user, int $serviceId, array $filters = []): array
    {
        return $this->clientServiceConsoleService->getMonitorBatchForUser($user, $serviceId, $filters);
    }

    /**
     * 服务操作日志
     */
    public function serviceOperationLogs(User $user, int $serviceId, array $filters = [], int $perPage = 10): array
    {
        return $this->clientServiceConsoleService->getOperationLogsForUser($user, $serviceId, $filters, $perPage);
    }

    /**
     * 服务配置模板
     */
    public function serviceConsoleConfig(User $user, int $serviceId): array
    {
        return $this->clientServiceConsoleService->getServiceConfigForUser($user, $serviceId);
    }

    /**
     * 更新服务备注
     */
    public function updateServiceRemark(User $user, int $serviceId, ?string $remark, array $context = []): array
    {
        return $this->clientServiceConsoleService->updateRemarkForUser($user, $serviceId, $remark, $context);
    }

    /**
     * 更新服务名称
     */
    public function updateServiceName(User $user, int $serviceId, ?string $name, array $context = []): array
    {
        return $this->clientServiceConsoleService->updateServiceNameForUser($user, $serviceId, $name, $context);
    }

    /**
     * 控制台能力下发（自定义区域 / NAT / 监控）
     */
    public function serviceConsoleCapabilities(User $user, int $serviceId): array
    {
        return $this->clientServiceConsoleService->getConsoleCapabilitiesForUser($user, $serviceId);
    }

    /**
     * 创建控制台自定义区域访问票据
     */
    public function createServiceConsoleAreaTicket(User $user, int $serviceId): array
    {
        return $this->clientServiceConsoleService->createConsoleAreaTicketForUser($user, $serviceId);
    }

    /**
     * 流量包预览
     */
    public function serviceTrafficPackages(User $user, int $serviceId): array
    {
        return $this->clientServiceConsoleService->getTrafficPackagePreviewForUser($user, $serviceId);
    }

    /**
     * 流量包询价
     */
    public function quoteServiceTrafficPackage(User $user, int $serviceId, array $data): array
    {
        return $this->clientServiceConsoleService->quoteTrafficPackageForUser($user, $serviceId, $data);
    }

    /**
     * 创建流量包账单
     */
    public function createServiceTrafficPackageOrder(User $user, int $serviceId, array $data, array $context = []): Invoice
    {
        return $this->clientServiceConsoleService->createTrafficPackageInvoiceForUser($user, $serviceId, $data, $context);
    }

    /**
     * 规格升降级预览
     */
    public function serviceUpgradePreview(User $user, int $serviceId): array
    {
        return $this->clientServiceConsoleService->getHostUpgradePreviewForUser($user, $serviceId);
    }

    /**
     * 规格升降级询价
     */
    public function quoteServiceHostUpgrade(User $user, int $serviceId, array $data): array
    {
        return $this->clientServiceConsoleService->quoteHostUpgradeForUser($user, $serviceId, $data);
    }

    /**
     * 创建规格升降级账单
     */
    public function createServiceHostUpgradeOrder(User $user, int $serviceId, array $data, array $context = []): Invoice
    {
        return $this->clientServiceConsoleService->createHostUpgradeInvoiceForUser($user, $serviceId, $data, $context);
    }

    /**
     * 更新自动续费开关（管理端复用）
     */
    public function updateServiceAutoRenew(User $user, int $serviceId, int $enabled, array $context = []): array
    {
        return $this->renewService()->updateAutoRenewForUser($user, $serviceId, $enabled, $context);
    }

    /**
     * NAT 端口转发列表
     */
    public function serviceNatForwardings(User $user, int $serviceId): array
    {
        return $this->clientServiceConsoleService->getNatForwardingsForUser($user, $serviceId);
    }

    /**
     * 创建 NAT 端口转发
     */
    public function createServiceNatForwarding(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->createNatForwardingForUser($user, $serviceId, $data, $context);
    }

    /**
     * 删除 NAT 端口转发
     */
    public function deleteServiceNatForwarding(User $user, int $serviceId, int $forwardingId, array $context = []): array
    {
        return $this->clientServiceConsoleService->deleteNatForwardingForUser($user, $serviceId, $forwardingId, $context);
    }

    /**
     * 安全组列表
     */
    public function serviceSecurityGroups(User $user, int $serviceId, bool $fresh = false): array
    {
        return $this->clientServiceConsoleService->getSecurityGroupsForUser($user, $serviceId, $fresh);
    }

    /**
     * 安全组规则列表
     */
    public function serviceSecurityGroupRules(User $user, int $serviceId, int $groupId): array
    {
        return $this->clientServiceConsoleService->getSecurityGroupRulesForUser($user, $serviceId, $groupId);
    }

    /**
     * 创建安全组
     */
    public function createServiceSecurityGroup(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->createSecurityGroupForUser($user, $serviceId, $data, $context);
    }

    /**
     * 应用安全组
     */
    public function applyServiceSecurityGroup(User $user, int $serviceId, int $groupId, array $context = []): array
    {
        return $this->clientServiceConsoleService->applySecurityGroupForUser($user, $serviceId, $groupId, $context);
    }

    /**
     * 删除安全组
     */
    public function deleteServiceSecurityGroup(User $user, int $serviceId, int $groupId, array $context = []): array
    {
        return $this->clientServiceConsoleService->deleteSecurityGroupForUser($user, $serviceId, $groupId, $context);
    }

    /**
     * 创建安全组规则
     */
    public function createServiceSecurityRule(User $user, int $serviceId, int $groupId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->createSecurityRuleForUser($user, $serviceId, $groupId, $data, $context);
    }

    /**
     * 删除安全组规则
     */
    public function deleteServiceSecurityRule(User $user, int $serviceId, int $groupId, int $ruleId, array $context = []): array
    {
        return $this->clientServiceConsoleService->deleteSecurityRuleForUser($user, $serviceId, $groupId, $ruleId, $context);
    }

    /**
     * 快照 / 备份列表
     */
    public function serviceSnapshots(User $user, int $serviceId): array
    {
        return $this->clientServiceConsoleService->getSnapshotsForUser($user, $serviceId);
    }

    /**
     * 创建快照 / 备份
     */
    public function createServiceSnapshot(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->createSnapshotForUser($user, $serviceId, $data, $context);
    }

    /**
     * 删除快照 / 备份
     */
    public function deleteServiceSnapshot(User $user, int $serviceId, int $snapshotId, array $context = []): array
    {
        return $this->clientServiceConsoleService->deleteSnapshotForUser($user, $serviceId, $snapshotId, $context);
    }

    /**
     * 用快照 / 备份回滚实例
     */
    public function restoreServiceSnapshot(User $user, int $serviceId, int $snapshotId, array $context = []): array
    {
        return $this->clientServiceConsoleService->restoreSnapshotForUser($user, $serviceId, $snapshotId, $context);
    }

    /**
     * ISO 面板（可选镜像 + 当前挂载 + 启动项）
     */
    public function serviceIsoPanel(User $user, int $serviceId): array
    {
        return $this->clientServiceConsoleService->getIsoPanelForUser($user, $serviceId);
    }

    /**
     * 挂载 ISO
     */
    public function mountServiceIso(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->mountIsoForUser($user, $serviceId, $data, $context);
    }

    /**
     * 卸载 ISO
     */
    public function unmountServiceIso(User $user, int $serviceId, array $context = []): array
    {
        return $this->clientServiceConsoleService->unmountIsoForUser($user, $serviceId, $context);
    }

    /**
     * 设置启动项
     */
    public function setServiceIsoBootOrder(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->setBootOrderForUser($user, $serviceId, $data, $context);
    }

    /**
     * 变更实例规格（改配）
     *
     * 只在管理端开放：改配会改变上游资源占用，但本平台没有「按配置项补差价」的订单模型，
     * 计费口径由运营在订单侧自行处理，不放进用户控制台。
     */
    public function changeServiceHostConfig(User $user, int $serviceId, array $data, array $context = []): array
    {
        return $this->clientServiceConsoleService->changeHostConfigForService($user, $serviceId, $data, $context);
    }

    /**
     * 获取 VNC 控制台链接（管理端复用）
     */
    public function serviceVnc(User $user, int $serviceId, array $context = []): array
    {
        return $this->clientServiceConsoleService->getVncUrlForUser($user, $serviceId, $context);
    }

    /**
     * 管理员手动新增服务
     */
    public function createManualService(User $user, array $data, array $context = []): array
    {
        $product = Product::query()
            ->with('supplier')
            ->findOrFail((int) $data['product_id']);
        $sourceType = trim((string) ($data['source_type'] ?? 'manual'));

        throw_if((int) $product->status !== 1, new BusinessException('商品已下架，无法开通'));
        throw_if($sourceType === 'upstream' && (int) $product->stock === 0, new BusinessException('该商品库存不足，无法继续开通'));

        $billingCycle = trim((string) ($data['billing_cycle'] ?? ''));
        $cyclePrice = $product->getPriceByBillingCycle($billingCycle);

        throw_if(
            $cyclePrice <= 0,
            new BusinessException('所选计费周期不在当前商品的可售范围内')
        );

        $status = (int) ($data['status'] ?? ServiceStatus::ACTIVE);
        $domain = trim((string) ($data['domain'] ?? ''));
        $amount = isset($data['amount'])
            ? round((float) $data['amount'], 2)
            : round((float) $cyclePrice, 2);

        throw_if($amount < 0, new BusinessException('服务金额不能小于 0'));

        $supportsUpstream = $this->supportsManagedUpstream($product);
        $upstreamHostId = UpstreamInstanceId::normalize($data['upstream_host_id'] ?? null);

        if ($sourceType === 'upstream') {
            throw_if(! $supportsUpstream, new BusinessException('当前商品未接入可控上游，无法绑定上游主机'));
            throw_if($upstreamHostId === null, new BusinessException('请输入有效的上游实例 ID'));
        }
        $upstreamHostId ??= 0;

        $createOrder = (int) ($data['create_order'] ?? 1) === 1;
        $createInvoice = (int) ($data['create_invoice'] ?? 1) === 1;
        $deductBalance = (int) ($data['deduct_balance'] ?? 1) === 1;

        throw_if($deductBalance && ! $createInvoice, new BusinessException('从余额扣款需同时开启自动创建账单'));

        $now = now();
        $orderStatus = $status === ServiceStatus::PENDING ? OrderStatus::PROCESSING : OrderStatus::COMPLETED;
        $expiresAt = $this->resolveManualServiceExpiresAt(
            $data['expires_at'] ?? null,
            $billingCycle,
            $status
        );
        $serviceName = $this->resolveManualServiceName($product, $data, $domain);
        $traceId = trim((string) ($context['trace_id'] ?? ''));
        $operatorId = (int) (($context['operator_id'] ?? 0) ?: 0);
        $operatorName = trim((string) ($context['operator_name'] ?? ''));
        $ipAddress = trim((string) ($context['ip_address'] ?? ''));
        $autoRenew = (int) ($data['auto_renew'] ?? 1);
        $remark = trim((string) ($data['remark'] ?? ''));
        $upstreamStatus = trim((string) ($data['upstream_status'] ?? ''));
        $upstreamProviderKey = $sourceType === 'upstream'
            ? $this->resolveProductProviderKey($product)
            : '';
        throw_if($sourceType === 'upstream' && $upstreamProviderKey === '', new BusinessException('商品未配置上游插件绑定，无法创建上游服务'));

        $upstreamSupplierId = $sourceType === 'upstream' ? $this->resolveProductSupplierId($product) : 0;
        $upstreamProductId = $sourceType === 'upstream' ? $this->resolveProductUpstreamProductId($product) : 0;
        $dedicatedIp = trim((string) ($data['dedicated_ip'] ?? ''));
        $internalIp = trim((string) ($data['internal_ip'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $os = trim((string) ($data['os'] ?? ''));
        $port = (int) (($data['port'] ?? 0) ?: 0);

        $balanceTransactionId = 0;
        $balanceAfter = '';

        $service = DB::transaction(function () use (
            $user,
            $product,
            $billingCycle,
            $amount,
            $status,
            $sourceType,
            $domain,
            $now,
            $orderStatus,
            $expiresAt,
            $serviceName,
            $traceId,
            $operatorId,
            $operatorName,
            $remark,
            $upstreamHostId,
            $upstreamStatus,
            $upstreamProviderKey,
            $upstreamSupplierId,
            $upstreamProductId,
            $dedicatedIp,
            $internalIp,
            $username,
            $password,
            $os,
            $port,
            $autoRenew,
            $createOrder,
            $createInvoice,
            $deductBalance,
            &$balanceTransactionId,
            &$balanceAfter
        ) {
            $order = null;
            if ($createOrder) {
                $order = Order::create([
                    'order_no' => Order::generateOrderNo(),
                    'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'product_spec_snapshot' => trim((string) $product->name),
                    'product_type_snapshot' => (string) $product->product_type,
                    'type' => 'new',
                    'amount' => $amount,
                    'discount' => 0,
                    'paid_amount' => 0,
                    'billing_cycle' => $billingCycle,
                    'config_snapshot' => array_filter([
                        'hostname' => $domain,
                        'source_type' => $sourceType,
                        'admin_manual' => true,
                        'remark' => $remark,
                        'trace_id' => $traceId,
                    ], fn ($value) => ! in_array($value, ['', null], true)),
                    'status' => OrderStatus::PENDING,
                    'operator' => $operatorName !== '' ? $operatorName : null,
                    'trace_id' => $traceId !== '' ? $traceId : null,
                ]);
            }

            $provisionData = array_filter([
                'source_type' => $sourceType,
                'provider_key' => $upstreamProviderKey,
                'supplier_id' => $upstreamSupplierId,
                'upstream_product_id' => $upstreamProductId,
                'upstream_host_id' => $sourceType === 'upstream' ? $upstreamHostId : 0,
                'upstream_status' => $sourceType === 'upstream'
                    ? ($upstreamStatus !== '' ? $upstreamStatus : ($status === ServiceStatus::ACTIVE ? 'active' : 'pending'))
                    : '',
                'dedicated_ip' => $dedicatedIp,
                'os' => $os,
                'requested_host' => $domain,
                'manual_remark' => $remark,
                'created_from_admin' => true,
                'created_from_admin_id' => $operatorId > 0 ? $operatorId : null,
                'created_from_admin_name' => $operatorName,
                'trace_id' => $traceId,
                'last_manual_linked_at' => $now->format('Y-m-d H:i:s'),
                'connection_secret' => $this->buildConnectionSecret([
                    'hostname' => $domain,
                    'username' => $username,
                    'password' => $password,
                    'port' => $port,
                    'internal_ip' => $internalIp,
                ]),
                'connection_cached_at' => ($domain !== '' || $username !== '' || $password !== '' || $port > 0 || $internalIp !== '')
                    ? $now->format('Y-m-d H:i:s')
                    : '',
            ], function ($value, string $key) {
                if (in_array($key, ['created_from_admin', 'source_type'], true)) {
                    return true;
                }

                return ! in_array($value, ['', null, 0], true);
            }, ARRAY_FILTER_USE_BOTH);

            $service = Service::create([
                'user_id' => $user->id,
                'product_id' => $product->id,
                'name' => $serviceName,
                'domain' => $domain,
                'billing_cycle' => $billingCycle,
                'amount' => $amount,
                'locked_pricing' => Service::buildDefaultRenewPricing(
                    is_array($product->pricing ?? null) ? $product->pricing : [],
                    $billingCycle,
                    $amount
                ),
                'status' => $status,
                'provision_data' => $provisionData,
                'expires_at' => $expiresAt,
                'auto_renew' => $autoRenew,
                'suspended_reason' => $status === ServiceStatus::PENDING
                    ? '管理员已创建服务，等待后续开通'
                    : ($status === ServiceStatus::SUSPENDED ? '管理员手动暂停' : null),
            ]);

            if ($order instanceof Order) {
                $order->forceFill([
                    'service_id' => $service->id,
                ])->save();
                $service->forceFill(['order_id' => $order->id])->save();
            }

            $invoice = null;
            if ($createInvoice) {
                $invoice = $order instanceof Order
                    ? $this->invoiceService->createFromOrder($order)
                    : $this->invoiceService->createDirect([
                        'user_id' => $user->id,
                        'product_id' => $product->id,
                        'product_spec_snapshot' => trim((string) $product->name),
                        'product_type_snapshot' => (string) $product->product_type,
                        'service_id' => $service->id,
                        'type' => 'normal',
                        'amount' => $amount,
                        'billing_cycle' => $billingCycle,
                        'config_snapshot' => array_filter([
                            'hostname' => $domain,
                            'source_type' => $sourceType,
                            'admin_manual' => true,
                            'remark' => $remark,
                            'trace_id' => $traceId,
                        ], fn ($value) => ! in_array($value, ['', null], true)),
                        'trace_id' => $traceId !== '' ? $traceId : null,
                    ]);

                $invoice->forceFill([
                    'service_id' => $service->id,
                    'remark' => $remark !== '' ? $remark : null,
                    'operator' => $operatorName !== '' ? $operatorName : null,
                ])->save();

                $provisionData['source_invoice_id'] = (int) $invoice->id;
                $service->forceFill([
                    'invoice_id' => $invoice->id,
                    'provision_data' => $provisionData,
                ])->save();
            }

            if ($deductBalance && $invoice instanceof Invoice) {
                $lockedUser = User::query()
                    ->lockForUpdate()
                    ->findOrFail($user->id);
                $currentBalance = $this->accounts()->cashBalance($lockedUser, true);

                throw_if(
                    $currentBalance < $amount,
                    new BusinessException('余额不足，无法创建实例')
                );

                if ($amount > 0) {
                    $balanceAfter = $this->accounts()->setCashBalance($lockedUser, $currentBalance - $amount);
                    $balanceTransaction = AccountTransaction::query()->create([
                        'user_id' => (int) $lockedUser->id,
                        'account_type' => 'cash',
                        'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
                        'change_amount' => number_format(-$amount, 2, '.', ''),
                        'balance_after' => $balanceAfter,
                        'source_type' => 'invoice',
                        'source_id' => (int) $invoice->id,
                        'origin_type' => 'invoice',
                        'origin_id' => (int) $invoice->id,
                        'remark' => '支付账单 '.(string) $invoice->invoice_no,
                        'operator' => $operatorName !== '' ? $operatorName : null,
                        'trace_id' => $traceId !== '' ? $traceId : null,
                    ]);
                    $balanceTransactionId = (int) $balanceTransaction->id;
                }

                if ($order instanceof Order) {
                    $order->forceFill([
                        'status' => $orderStatus,
                        'paid_amount' => $amount,
                        'paid_at' => $now,
                    ])->save();
                }

                $invoice->forceFill([
                    'status' => InvoiceStatus::PAID,
                    'paid_amount' => $amount,
                    'paid_at' => $now,
                ])->save();
            }

            if ($invoice instanceof Invoice) {
                $this->invoiceService->syncProjection($invoice);
            }

            if ($sourceType === 'upstream' && (int) $product->stock > 0) {
                $product->decrement('stock');
            }

            return $service;
        });

        $service->loadMissing(['order.invoice', 'invoice']);
        if ($sourceType === 'upstream') {
            $service->loadMissing('product.supplier');
            app(ServiceUpstreamBindingWriter::class)->syncServiceState(
                $service,
                $service->product,
                $this->serviceProvisionData($service, includeSecrets: true)
            );
        }

        try {
            $invoice = $service->invoice ?? $service->order?->invoice;
            $this->operationLogService->write(
                userId: $operatorId > 0 ? $operatorId : null,
                userType: 'admin',
                action: 'order.service.manual_create',
                module: $service->order ? 'order' : 'service',
                targetId: (int) ($service->order?->id ?? $service->id),
                detail: [
                    'order_no' => $service->order?->order_no ?? '',
                    'invoice_id' => (int) ($invoice?->id ?? 0),
                    'invoice_no' => $invoice?->invoice_no ?? '',
                    'service_id' => (int) $service->id,
                    'source_type' => $sourceType,
                    'service_status' => $status,
                    'billing_cycle' => $billingCycle,
                    'amount' => number_format($amount, 2, '.', ''),
                    'create_order' => $createOrder,
                    'create_invoice' => $createInvoice,
                    'deduct_balance' => $deductBalance,
                    'payment_method' => $deductBalance ? 'balance' : null,
                    'balance_transaction_id' => $balanceTransactionId ?: null,
                    'balance_after' => $balanceAfter !== '' ? $balanceAfter : null,
                    'operator_name' => $operatorName,
                    'trace_id' => $traceId,
                ],
                ipAddress: $ipAddress !== '' ? $ipAddress : null,
            );
        } catch (\Throwable $exception) {
            Log::warning('[管理员添加服务] 操作日志写入失败', [
                'user_id' => $user->id,
                'service_id' => $service->id,
                'order_id' => (int) ($service->order?->id ?? 0),
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }

        return $this->clientServiceConsoleService->getDetailForUser($user, (int) $service->id, false);
    }

    /**
     * 管理员待核实的直扣升级订单（只读）。
     *
     * @return list<array<string, mixed>>
     */
    public function pendingDirectUpgradeReconciliations(int $limit = 100): array
    {
        return app(ServiceUpgradeService::class)->pendingDirectUpgradeReconciliations($limit);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function confirmDirectUpgradeSuccess(int $orderId, array $data, array $context = []): array
    {
        return app(ServiceUpgradeService::class)->confirmDirectUpgradeSuccess($orderId, $data, $context);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function confirmDirectUpgradeFailure(int $orderId, array $data, array $context = []): array
    {
        return app(ServiceUpgradeService::class)->confirmDirectUpgradeFailure($orderId, $data, $context);
    }

    private function normalizePositiveAmount(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $amount = round((float) $value, 2);

        return $amount > 0 ? $amount : null;
    }

    private function sameRenewPricingAmount(?float $left, ?float $right): bool
    {
        return $left !== null && $right !== null && abs($left - $right) <= 0.0001;
    }

    /**
     * 管理员一键上游开通：不填上游接口和实例 ID，直接按商品已配置的上游绑定跑完
     * 「加购 → 结算 → 供应商余额支付」，成功后再把上游实例 ID 回填到服务上。
     *
     * 与「上游绑定」的分工：绑定是人工兜底（已有机器、或上游手工建单后补录），
     * 这里是把「下单给上游」这件事自动化——和魔方财务作为下游对接上游时的行为一致。
     */
    public function provisionUpstreamService(User $user, int $serviceId, array $data, array $context = []): array
    {
        $service = Service::query()
            ->with(['product.supplier', 'order'])
            ->where('user_id', $user->id)
            ->findOrFail($serviceId);

        throw_if(! $service->product, new BusinessException('服务未关联商品，无法向上游下单'));

        $order = $service->order;
        $boundInvoice = null;

        if (! $order instanceof Order) {
            // 历史数据里有一批「只有账单没有订单」的服务，仍然允许从账单发起上游开通
            $boundInvoice = Invoice::query()
                ->where(function ($query) use ($service) {
                    $query->where('service_id', (int) $service->id);

                    if ((int) ($service->invoice_id ?? 0) > 0) {
                        $query->orWhere('id', (int) $service->invoice_id);
                    }
                })
                ->latest('id')
                ->first();

            throw_if(
                ! $boundInvoice instanceof Invoice,
                new BusinessException('服务未关联订单或账单，无法自动向上游下单；请改用「上游绑定」手工填写实例 ID')
            );
        }

        $currentProvisionData = $this->serviceProvisionData($service);
        $boundHostId = $this->resolveServiceUpstreamHostId($service, $currentProvisionData);
        throw_if(
            $boundHostId !== null,
            new BusinessException(sprintf('该服务已绑定上游实例 #%s，无需重复开通；如需同步状态请刷新实例状态', (string) $boundHostId))
        );

        $uncertainAt = trim((string) ($currentProvisionData['upstream_provision_uncertain_at'] ?? ''));
        $force = filter_var($data['force'] ?? false, FILTER_VALIDATE_BOOL);
        $remark = TextSanitizer::clean((string) ($data['remark'] ?? ''), true);

        // 上一轮结果未确认时，默认拦住；force=1 表示管理员已去上游核实过「没有生成订单」。
        throw_if(
            $uncertainAt !== '' && ! $force,
            new BusinessException(sprintf(
                '上次开通（%s）结果未确认，请先到上游核实是否已生成订单；确认没有后再勾选「已确认上游无此订单」重新发起',
                $uncertainAt
            ))
        );

        if ($uncertainAt !== '') {
            $service = $this->provisionService->clearUpstreamProvisionUncertainty(
                $service,
                $remark !== '' ? $remark : '管理员确认上游无对应订单'
            );
        }

        $operatorId = (int) (($context['operator_id'] ?? 0) ?: 0);
        $operatorName = trim((string) ($context['operator_name'] ?? ''));
        $traceId = trim((string) ($context['trace_id'] ?? ''));
        $ipAddress = trim((string) ($context['ip_address'] ?? ''));
        $logContext = [
            'actor_type' => 'admin',
            'actor_user_id' => $operatorId,
            'actor_name' => $operatorName,
            'ip_address' => $ipAddress,
            'trace_id' => $traceId,
        ];

        try {
            $service = $order instanceof Order
                ? $this->provisionService->adminInitiatedProvision($order)
                : $this->provisionService->retryFailedProvisionByInvoice($boundInvoice);
        } catch (\Throwable $exception) {
            $this->writeUpstreamProvisionLog($service, $remark, 'failed', $exception->getMessage(), $logContext);

            throw $exception;
        }

        $this->writeUpstreamProvisionLog($service, $remark, 'submitted', '', $logContext);

        return $this->clientServiceConsoleService->getDetailForUser($user, (int) $service->id, true);
    }

    private function writeUpstreamProvisionLog(
        Service $service,
        string $remark,
        string $result,
        string $error,
        array $logContext,
    ): void {
        try {
            $payload = [
                'category' => 'service',
                'summary' => $result === 'submitted' ? '管理员一键上游开通' : '管理员一键上游开通失败',
                'remark' => $remark,
                'manual_source' => 'admin_initiated_upstream_purchase',
                'result' => $result,
            ];

            if ($error !== '') {
                $payload['provision_error'] = $error;
            }

            $this->operationLogService->writeServiceConsoleLog(
                $service->refresh()->loadMissing(['product', 'order']),
                'service.console.manual_provision',
                $payload,
                $logContext
            );
        } catch (\Throwable $exception) {
            Log::warning('[管理员一键上游开通] 操作日志写入失败', [
                'service_id' => (int) $service->id,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * 管理员回收魔方云实例。
     *
     * 只对当前绑定到魔方云的实例开放；同一实例的电源/重装/救援动作共用控制台互斥锁。
     * 回收结果必须由同一实例的最新详情明确返回 deleted 才算成功；连接中断只重试只读详情，
     * 绝不重发回收指令，未确认时返回 termination_pending 交给人工核对。
     */
    public function terminateMofangInstance(User $user, int $serviceId, int $expectedHostId, array $context = []): void
    {
        $lock = Cache::lock('lock:service:console-action:'.$serviceId, 120);
        if (! $lock->get()) {
            throw new BusinessException('该实例的上一个控制台操作还在处理中，请稍后再试', 42200);
        }

        try {
            DB::transaction(function () use ($user, $serviceId, $expectedHostId, $context): void {
                $service = Service::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($serviceId);
                throw_if($expectedHostId <= 0, new BusinessException('缺少有效的上游实例编号'));
                throw_if(
                    $this->bindingResolver()->providerKeyForService($service) !== ProviderKey::MOFANG_CLOUD_API,
                    new BusinessException('仅支持删除已绑定的魔方云实例')
                );
                throw_if(
                    (string) $this->bindingResolver()->upstreamServiceIdForService($service) !== (string) $expectedHostId,
                    new BusinessException('上游绑定已变化，请刷新列表后重试')
                );

                $provisionData = $this->serviceProvisionData($service);
                throw_if(! empty($provisionData['renew_inflight']), new BusinessException('实例正在续费，请稍后重试'));
                $inflightOrder = Order::query()
                    ->where('service_id', (int) $service->id)
                    ->whereIn('type', [OrderType::RENEW, OrderType::UPGRADE])
                    ->where('status', OrderStatus::PROCESSING)
                    ->exists();
                throw_if($inflightOrder, new BusinessException('实例存在进行中的续费或升级操作，请稍后重试'));

                $detail = app(ServiceDetailService::class);
                [$runtime, $supplier, $hostId, $jwt] = $detail->resolveUpstreamContext($service);
                throw_if(
                    ! $runtime instanceof ProvidesHostTermination
                        || ! method_exists($runtime, 'getHostDetail')
                        || (int) $hostId !== $expectedHostId,
                    new BusinessException('无法确认实例的上游删除能力或绑定')
                );
                /** @var callable(Supplier, int, ?string): array<string, mixed> $fetchHostDetail */
                $fetchHostDetail = [$runtime, 'getHostDetail'];

                $readStatus = function () use ($detail, $fetchHostDetail, $supplier, $hostId, $jwt): string {
                    $response = $fetchHostDetail($supplier, $hostId, $jwt);
                    $detail->assertSuccess($response, '核对魔方云实例状态');
                    $payload = $detail->extractPayload($response);
                    $host = is_array($payload['host'] ?? null) ? $payload['host'] : $payload;
                    throw_if(
                        (int) ($host['id'] ?? 0) !== $hostId,
                        new BusinessException('主控返回的实例编号与绑定不一致，请核对绑定')
                    );

                    return strtolower(trim((string) ($host['domainstatus'] ?? '')));
                };
                // 插件异常类不属于核心 autoload；按公开只读标记读取连接失败语义，不依赖插件命名空间。
                $connectionFailed = static fn (\Throwable $error): bool => (bool) (get_object_vars($error)['connectionFailed'] ?? false);

                try {
                    $status = retry(2, $readStatus, 250, $connectionFailed);
                } catch (BusinessException $error) {
                    if (! $connectionFailed($error)) {
                        throw $error;
                    }
                    throw new BusinessException('无法连接魔方云核对实例状态，未发送回收指令，请稍后重试');
                }

                if ($status !== 'deleted') {
                    throw_if((int) $service->status === ServiceStatus::CANCELLED, new BusinessException('实例已终止，请先核对主控状态'));
                    throw_if($status === '' || $status === 'unknown', new BusinessException('主控未返回有效实例状态，未发送回收指令'));

                    try {
                        $detail->assertSuccess($runtime->terminateHost($supplier, $hostId, '管理员从实例管理回收', $jwt), '回收魔方云实例');
                    } catch (BusinessException $error) {
                        if (! $connectionFailed($error)) {
                            throw $error;
                        }
                        // 主控可能已执行回收，只能根据同一实例的最新详情确认结果，绝不重发回收指令。
                        Log::warning('[管理员回收魔方云实例] 连接中断，正在复查', [
                            'service_id' => $serviceId,
                            'host_id' => $hostId,
                        ]);
                    }

                    try {
                        $confirmed = retry(2, $readStatus, 250, $connectionFailed) === 'deleted';
                    } catch (\Throwable $error) {
                        Log::warning('[管理员回收魔方云实例] 复查失败', [
                            'service_id' => $serviceId,
                            'host_id' => $hostId,
                            'exception' => $error::class,
                        ]);
                        $confirmed = false;
                    }
                    throw_unless(
                        $confirmed,
                        new BusinessException('魔方云尚未确认回收结果，请先同步实例状态，勿重复提交', context: ['termination_pending' => true])
                    );
                }

                if (ManualServiceStatusOverride::forService($service) !== null) {
                    // 管理员确认回收成功是明确的状态终态：保留覆盖标记并把覆盖状态收敛到已取消。
                    $service->forceFill([
                        'provision_data' => ManualServiceStatusOverride::updateStatus(
                            is_array($service->provision_data ?? null) ? $service->provision_data : [],
                            ServiceStatus::CANCELLED,
                            null
                        ),
                    ])->save();
                }
                $detail->syncServiceFromRemote($service, ['domainstatus' => 'deleted']);
                $detail->forgetDetailCaches($service);
                $service->refresh();
                PushServiceToZjmfDownstreamJob::dispatch(
                    (int) $service->id,
                    ZjmfDownstreamPushService::TYPE_TERMINATE
                );
                try {
                    $this->operationLogService->writeServiceConsoleLog($service, 'service.console.terminate', [
                        'category' => 'service',
                        'summary' => '管理员回收魔方云实例',
                        'host_id' => $hostId,
                    ], $context);
                } catch (\Throwable $exception) {
                    Log::warning('[管理员回收魔方云实例] 操作日志写入失败', [
                        'service_id' => $serviceId,
                        'host_id' => $hostId,
                        'message' => $exception->getMessage(),
                    ]);
                }
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * 删除用户服务记录
     */
    public function deleteService(User $user, int $serviceId, array $context = []): void
    {
        $service = Service::query()
            ->with(['product', 'order.invoice'])
            ->where('user_id', $user->id)
            ->findOrFail($serviceId);

        $product = $service->product;
        $order = $service->order;
        $serviceName = trim((string) ($service->name ?: ($product?->name ?? '')));
        $orderNo = trim((string) ($order?->order_no ?? ''));
        $productDisplayName = trim((string) ($product?->name ?? ''));
        $operatorId = (int) (($context['operator_id'] ?? 0) ?: 0);
        $operatorName = trim((string) ($context['operator_name'] ?? ''));
        $traceId = trim((string) ($context['trace_id'] ?? ''));
        $ipAddress = trim((string) ($context['ip_address'] ?? ''));

        DB::transaction(function () use ($service, $product) {
            Order::query()
                ->where('service_id', $service->id)
                ->update(['service_id' => null]);

            Ticket::query()
                ->where('service_id', $service->id)
                ->update(['service_id' => null]);

            // Record-only deletion must not invoke or destroy the upstream instance.
            DB::table('service_upstream_bindings')
                ->where('service_id', $service->id)
                ->delete();

            if ($product instanceof Product && (int) $product->stock >= 0) {
                $product->increment('stock');
            }

            $service->delete();
        });

        try {
            $this->operationLogService->write(
                userId: $user->id,
                userType: 'client',
                action: 'service.record.deleted',
                module: 'service',
                targetId: $serviceId,
                detail: [
                    'service_id' => $serviceId,
                    'service_name' => $serviceName,
                    'product_name' => $productDisplayName,
                    'order_no' => $orderNo,
                    'operator_type' => 'admin',
                    'operator_id' => $operatorId,
                    'operator_name' => $operatorName,
                    'trace_id' => $traceId,
                ],
                ipAddress: $ipAddress !== '' ? $ipAddress : null,
            );

            $this->operationLogService->write(
                userId: $operatorId > 0 ? $operatorId : null,
                userType: 'admin',
                action: 'user.service.record.deleted',
                module: 'service',
                targetId: $serviceId,
                detail: [
                    'target_user_id' => (int) $user->id,
                    'target_user_email' => trim((string) $user->email),
                    'service_name' => $serviceName,
                    'product_name' => $productDisplayName,
                    'order_no' => $orderNo,
                    'operator_name' => $operatorName,
                    'trace_id' => $traceId,
                ],
                ipAddress: $ipAddress !== '' ? $ipAddress : null,
            );
        } catch (\Throwable $exception) {
            Log::warning('[管理员删除服务记录] 操作日志写入失败', [
                'user_id' => $user->id,
                'service_id' => $serviceId,
                'operator_id' => $operatorId,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    private function supportsManagedUpstream(?Product $product): bool
    {
        if (! $product instanceof Product) {
            return false;
        }

        $supplier = $this->bindingResolver()->supplierForProduct($product);

        if ($supplier instanceof Supplier) {
            $supplier = $this->bindingResolver()->supplierWithRuntimeCredentials($supplier);
            app(UpstreamBindingWriter::class)->syncSupplierBinding($supplier);
            app(UpstreamBindingWriter::class)->syncProductBinding($product, $supplier);
        }

        return $supplier instanceof Supplier
            && app(ProviderResolver::class)->resolveForSupplier($supplier)->supports(ProvidesConsoleRuntime::class);
    }

    /**
     * @param  array<string, mixed>  $provisionData
     */
    private function resolveServiceProviderKey(Service $service, array $provisionData): string
    {
        $providerKey = $this->bindingResolver()->providerKeyForService($service);
        $providerKey ??= $service->product instanceof Product ? $this->resolveProductProviderKey($service->product) : null;

        return trim((string) $providerKey);
    }

    private function resolveProductProviderKey(?Product $product): string
    {
        if (! $product instanceof Product) {
            return '';
        }

        $providerKey = $this->bindingResolver()->providerKeyForProduct($product);

        return trim((string) $providerKey);
    }

    private function resolveSupplierProviderKey(Supplier $supplier): string
    {
        $providerKey = $this->bindingResolver()->providerKeyForSupplier($supplier);

        return trim((string) ($providerKey ?? ''));
    }

    /**
     * @param  array<string, mixed>  $provisionData
     */
    private function resolveServiceSupplierId(Service $service, array $provisionData): int
    {
        $supplierId = $this->bindingResolver()->supplierIdForService($service);
        $supplierId ??= $service->product instanceof Product ? $this->resolveProductSupplierId($service->product) : null;

        return (int) ($supplierId ?? 0);
    }

    private function resolveProductSupplierId(?Product $product): int
    {
        if (! $product instanceof Product) {
            return 0;
        }

        $supplierId = $this->bindingResolver()->supplierIdForProduct($product);

        return (int) ($supplierId ?? 0);
    }

    /**
     * @param  array<string, mixed>  $provisionData
     */
    private function resolveServiceUpstreamProductId(Service $service, array $provisionData): int
    {
        $upstreamProductId = $this->bindingResolver()->upstreamProductIdForService($service);
        $upstreamProductId ??= $service->product instanceof Product ? $this->resolveProductUpstreamProductId($service->product) : null;

        return (int) ($upstreamProductId ?? 0);
    }

    private function resolveProductUpstreamProductId(?Product $product): int
    {
        if (! $product instanceof Product) {
            return 0;
        }

        $upstreamProductId = $this->positiveInt($this->bindingResolver()->upstreamProductIdForProduct($product));

        return (int) ($upstreamProductId ?? 0);
    }

    /**
     * @param  array<string, mixed>  $provisionData
     */
    private function resolveServiceUpstreamHostId(Service $service, array $provisionData): int|string|null
    {
        $bound = UpstreamInstanceId::normalize($this->bindingResolver()->upstreamServiceIdForService($service));
        if ($bound !== null) {
            return $bound;
        }

        return UpstreamInstanceId::normalize($provisionData['upstream_host_id'] ?? null);
    }

    private function positiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $normalized = (int) $value;

        return $normalized > 0 ? $normalized : null;
    }

    private function nonBlank(mixed $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));

        return $normalized !== '' ? $normalized : null;
    }

    private function bindingResolver(): PluginBindingResolver
    {
        return app(PluginBindingResolver::class);
    }

    private function serviceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->bindingResolver()->serviceProvisionProjection($service, $includeSecrets);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $includeSecrets
            ? $provisionData
            : $this->bindingResolver()->sanitizeServiceProvisionData($provisionData);
    }

    /**
     * 切换上游主机后收敛 provision_data 里的上游主机 ID 列表。
     *
     * upstream_host_ids 是开通时写入的主机列表，切换上游主机后它仍指向切换前的主机；
     * 继续保留会让绑定快照（service_upstream_bindings.resource_json）与管理端服务列表
     * 继续显示旧主机，因此切换后统一收敛成新主机。
     *
     * @param  array<string, mixed>  $provisionData
     * @return array<string, mixed>
     */
    private function syncUpstreamHostIdsAfterSwitch(array $provisionData, int|string $upstreamHostId, bool $upstreamHostChanged): array
    {
        if (! $upstreamHostChanged) {
            return $provisionData;
        }

        $provisionData['upstream_host_ids'] = [$upstreamHostId];

        return $provisionData;
    }

    private function resolveManualServiceExpiresAt(mixed $expiresAt, string $billingCycle, int $status): ?Carbon
    {
        if ($expiresAt !== null && $expiresAt !== '') {
            return Carbon::parse((string) $expiresAt);
        }

        if ($status === ServiceStatus::CANCELLED) {
            return null;
        }

        return BillingCycle::advance(now(), $billingCycle);
    }

    private function resolveManualServiceName(Product $product, array $data, string $domain): string
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }

        if ($domain !== '') {
            return $domain;
        }

        return trim((string) $product->name) !== '' ? (string) $product->name : '未命名服务';
    }

    private function buildConnectionSecret(array $connection): ?string
    {
        $payload = [
            'hostname' => trim((string) ($connection['hostname'] ?? '')),
            'username' => trim((string) ($connection['username'] ?? '')),
            'password' => (string) ($connection['password'] ?? ''),
            'port' => (int) (($connection['port'] ?? 0) ?: 0),
            'internal_ip' => trim((string) ($connection['internal_ip'] ?? '')),
        ];

        $hasValue = collect($payload)->contains(fn ($value) => ! in_array($value, ['', null, 0], true));
        if (! $hasValue) {
            return null;
        }

        return Crypt::encryptString((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
