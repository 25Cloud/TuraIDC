<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceOverviewService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\System\OperationLogService;
use App\Support\ProductPayType;
use App\Support\UpstreamInstanceId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 管理端「本地改绑实例商品」。
 *
 * 只改本地服务关联的商品、金额/续费价快照与上游商品绑定标记：
 * - 不调用上游 HTTP、不派发同步任务、不生成账单或订单；
 * - 不修改实例名称、域名、状态、到期时间、计费周期、自动续费；
 * - 上游实例 ID（upstream_host_id / upstream_service_id）保持不变，只把商品绑定指针切到目标商品。
 */
class AdminServiceProductChangeService
{
    public function __construct(
        private readonly OperationLogService $operationLogService,
        private readonly ServiceDetailService $detailService,
        private readonly ServiceUpstreamBindingWriter $bindingWriter,
        private readonly PluginBindingResolver $bindingResolver,
        private readonly ClientServiceConsoleService $consoleService,
        private readonly ServiceOverviewService $overviewService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function change(User $user, int $serviceId, array $data, array $context = []): array
    {
        $targetProductId = (int) ($data['product_id'] ?? 0);
        throw_if($targetProductId <= 0, new BusinessException('请选择要改绑的目标商品'));

        $syncRaw = array_key_exists('sync_renew_pricing', $data)
            ? filter_var($data['sync_renew_pricing'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : true;
        $syncRenewPricing = $syncRaw === null ? true : (bool) $syncRaw;
        $expectedProductId = array_key_exists('expected_product_id', $data) && $data['expected_product_id'] !== null
            ? (int) $data['expected_product_id']
            : null;
        $reason = trim((string) ($data['reason'] ?? ''));
        $reason = $reason !== '' ? mb_substr($reason, 0, 200) : '';
        $operatorId = (int) ($context['operator_id'] ?? $context['actor_user_id'] ?? 0);
        $operatorName = trim((string) ($context['operator_name'] ?? $context['actor_name'] ?? ''));
        $traceId = trim((string) ($context['trace_id'] ?? ''));

        $outcome = DB::transaction(function () use (
            $user,
            $serviceId,
            $targetProductId,
            $syncRenewPricing,
            $expectedProductId,
            $reason,
            $operatorId,
            $operatorName,
            $traceId,
        ): array {
            $service = Service::query()
                ->with(['product.productGroup.secondProductGroup.firstProductGroup', 'user'])
                ->where('user_id', (int) $user->id)
                ->lockForUpdate()
                ->findOrFail($serviceId);

            $currentProduct = $service->product;
            throw_if(
                ! $currentProduct instanceof Product,
                new BusinessException('实例当前关联的商品不存在或已删除，无法改绑商品')
            );
            $currentProductId = (int) $currentProduct->id;

            // 同商品重复提交按幂等成功处理：不写库、不写日志、不改 updated_at，
            // 因此即使请求携带了旧的 expected_product_id 也直接返回当前详情。
            if ($currentProductId === $targetProductId) {
                return ['changed' => false, 'service' => $service];
            }

            if ($expectedProductId !== null && $currentProductId !== $expectedProductId) {
                throw new BusinessException('实例商品已发生变化，请刷新后重试', 40900, 409);
            }

            $targetProduct = Product::query()
                ->withTrashed()
                ->with(['productGroup.secondProductGroup.firstProductGroup'])
                ->lockForUpdate()
                ->find($targetProductId);
            if (! $targetProduct instanceof Product) {
                throw new BusinessException('目标商品不存在');
            }
            if ($targetProduct->trashed()) {
                throw new BusinessException('目标商品已删除，无法改绑');
            }
            if ((int) $targetProduct->status !== 1) {
                throw new BusinessException('目标商品已停用，无法改绑');
            }
            if ($targetProduct->payType() !== ProductPayType::RECURRING) {
                throw new BusinessException(
                    '只能改绑到周期订阅（recurring）类型的商品，目标商品付款类型为'
                    .ProductPayType::label($targetProduct->payType()).'，不能改绑'
                );
            }

            $currentGroupId = (int) ($currentProduct->product_group_id ?? 0);
            $targetGroupId = (int) ($targetProduct->product_group_id ?? 0);
            if ($currentGroupId <= 0 || $targetGroupId <= 0 || $currentGroupId !== $targetGroupId) {
                throw new BusinessException('只能改绑到同一商品分组的商品');
            }

            // 商品类型按原始列比较：访问器会因分组关系/归一化把 server 变成 other，不能作为改绑兼容口径。
            $currentRawType = trim((string) $currentProduct->getRawOriginal('product_type'));
            $targetRawType = trim((string) $targetProduct->getRawOriginal('product_type'));
            if ($currentRawType !== $targetRawType) {
                throw new BusinessException('目标商品类型与当前商品不一致，不能改绑');
            }
            $currentServiceType = trim((string) $currentProduct->getRawOriginal('service_type_code'));
            $targetServiceType = trim((string) $targetProduct->getRawOriginal('service_type_code'));
            if ($currentServiceType !== $targetServiceType) {
                throw new BusinessException('目标商品的服务类型与当前商品不一致，不能改绑');
            }
            $currentConsoleTemplate = trim((string) $currentProduct->getRawOriginal('console_template'));
            $targetConsoleTemplate = trim((string) $targetProduct->getRawOriginal('console_template'));
            if ($currentConsoleTemplate !== $targetConsoleTemplate) {
                throw new BusinessException('目标商品的控制台类型与当前商品不一致，不能改绑');
            }

            $previousAmount = round((float) ($service->amount ?? 0), 2);
            $billingCycle = BillingCycle::normalize((string) ($service->billing_cycle ?? ''));
            $billingCycleLabel = BillingCycle::label($billingCycle) ?: $billingCycle;
            $targetPricingRaw = $targetProduct->pricing;
            $newAmount = $previousAmount;
            $newLockedPricing = null;
            if ($syncRenewPricing) {
                $targetCyclePricing = Service::extractSupportedRenewPricing($targetPricingRaw);
                if ($billingCycle === '' || ! isset($targetCyclePricing[$billingCycle])) {
                    throw new BusinessException(
                        '目标商品未配置当前计费周期（'.$billingCycleLabel.'）的有效价格，无法同步续费价；如需保留原价请关闭续费价同步'
                    );
                }
                $newAmount = round((float) $targetCyclePricing[$billingCycle], 2);
                if ($newAmount <= 0) {
                    throw new BusinessException(
                        '目标商品未配置当前计费周期（'.$billingCycleLabel.'）的有效价格，无法同步续费价；如需保留原价请关闭续费价同步'
                    );
                }
                // 与月付新购、updateServiceMeta 改金额保持同一口径：以当前周期价折算全周期默认续费价。
                $newLockedPricing = Service::buildDefaultRenewPricing($targetPricingRaw, $billingCycle, $newAmount);
            }

            $currentProvisionData = $this->serviceProvisionData($service);
            $sourceType = trim((string) ($currentProvisionData['source_type'] ?? ''));
            $provisionProviderKey = trim((string) ($currentProvisionData['provider_key'] ?? ''));
            $boundUpstreamServiceId = $this->bindingResolver->upstreamServiceIdForService($service);
            $provisionUpstreamHostId = UpstreamInstanceId::normalize($currentProvisionData['upstream_host_id'] ?? null);
            $hasUpstreamInstance = $boundUpstreamServiceId !== null || $provisionUpstreamHostId !== null;
            $hasProvisionUpstreamProduct = trim((string) ($currentProvisionData['upstream_product_id'] ?? '')) !== ''
                && trim((string) ($currentProvisionData['upstream_product_id'] ?? '')) !== '0';
            $hasProvisionProductBinding = $this->positiveInt($currentProvisionData['product_upstream_binding_id'] ?? null) !== null;
            $hasUpstream = $this->bindingResolver->serviceUpstreamIdentity($service) !== null
                || $hasUpstreamInstance
                || ($sourceType === 'upstream' && $provisionProviderKey !== '')
                || $hasProvisionUpstreamProduct
                || $hasProvisionProductBinding;

            $currentProviderKey = trim((string) ($this->bindingResolver->providerKeyForService($service) ?? ''));
            if ($currentProviderKey === '') {
                $currentProviderKey = $provisionProviderKey;
            }
            if ($currentProviderKey === '') {
                $currentProviderKey = trim((string) ($this->bindingResolver->providerKeyForProduct($currentProduct) ?? ''));
            }
            $currentSupplierId = (int) ($this->bindingResolver->supplierIdForService($service) ?? 0);
            if ($currentSupplierId <= 0) {
                $currentSupplierId = (int) ($currentProvisionData['supplier_id'] ?? 0);
            }
            if ($currentSupplierId <= 0) {
                $currentSupplierId = (int) ($this->bindingResolver->supplierIdForProduct($currentProduct) ?? 0);
            }

            $matchedBinding = null;
            if ($hasUpstream) {
                if ($currentProviderKey === '' || $currentSupplierId <= 0) {
                    throw new BusinessException('无法确认当前实例的上游接口与供应商，不能改绑商品');
                }
                $targetBindings = $this->targetProductBindings($targetProductId);
                if ($targetBindings === []) {
                    throw new BusinessException('目标商品未绑定可用的上游，当前实例已绑定上游，不能改绑');
                }
                // 与 PluginBindingResolver 选主绑定同序（status desc, id desc）：只认商品当前生效的主绑定，
                // 避免改到商品上一条非主绑定后，后续购买/续费解析又回到另一条接口。
                $primaryBinding = $targetBindings[0];
                if ($primaryBinding['provider_key'] !== $currentProviderKey) {
                    throw new BusinessException('目标商品绑定的上游接口与当前实例不一致，不能改绑');
                }
                if ($primaryBinding['supplier_id'] <= 0
                    || $primaryBinding['supplier_id'] !== $currentSupplierId
                    || $primaryBinding['supplier_plugin_binding_id'] <= 0) {
                    throw new BusinessException('目标商品绑定的上游供应商与当前实例不一致，不能改绑');
                }
                if ($primaryBinding['status'] !== 1) {
                    throw new BusinessException('目标商品的上游绑定已停用，不能改绑');
                }
                $matchedBinding = $primaryBinding;
            }

            $previousProductName = $this->productDisplayLabel($currentProduct);
            $targetProductName = $this->productDisplayLabel($targetProduct);
            $previousUpstreamProductId = $this->normalizeUpstreamProductId($currentProvisionData['upstream_product_id'] ?? null);
            $previousProductBindingId = $this->positiveInt($currentProvisionData['product_upstream_binding_id'] ?? null);
            $previousUpstreamHostId = UpstreamInstanceId::normalize($currentProvisionData['upstream_host_id'] ?? null)
                ?? UpstreamInstanceId::normalize($boundUpstreamServiceId);

            $newProvisionData = $currentProvisionData;
            $newUpstreamProductId = null;
            $newProductBindingId = $previousProductBindingId;
            if ($matchedBinding !== null) {
                $newProductBindingId = $matchedBinding['id'];
                $newProvisionData['product_upstream_binding_id'] = $matchedBinding['id'];
                $newUpstreamProductId = $this->normalizeUpstreamProductId($matchedBinding['upstream_product_id']);
                if ($newUpstreamProductId !== null) {
                    $newProvisionData['upstream_product_id'] = $newUpstreamProductId;
                } else {
                    // 目标绑定没有远端 SKU（例如仅按节点/镜像开通的上游）时清掉旧商品 SKU，避免残留。
                    unset($newProvisionData['upstream_product_id']);
                }
                $newProvisionData['upstream_product_name'] = $targetProductName;
            }

            // 绑定投影读出的主机 ID 是字符串；落库前归一成与原 provision_data 相同的类型，且值不变。
            $normalizedHostId = UpstreamInstanceId::normalize($newProvisionData['upstream_host_id'] ?? null);
            if ($normalizedHostId !== null) {
                $newProvisionData['upstream_host_id'] = $normalizedHostId;
            }
            if (is_array($newProvisionData['upstream_host_ids'] ?? null)) {
                $normalizedHostIds = [];
                foreach ((array) $newProvisionData['upstream_host_ids'] as $hostIdItem) {
                    $normalizedItem = UpstreamInstanceId::normalize($hostIdItem);
                    if ($normalizedItem !== null) {
                        $normalizedHostIds[] = $normalizedItem;
                    }
                }
                if ($normalizedHostIds !== []) {
                    $newProvisionData['upstream_host_ids'] = $normalizedHostIds;
                }
            }

            $now = now();
            $newProvisionData['last_product_change_at'] = $now->format('Y-m-d H:i:s');
            $newProvisionData['last_product_change_from_id'] = $currentProductId;
            $newProvisionData['last_product_change_to_id'] = $targetProductId;
            $newProvisionData['last_product_change_by'] = $operatorId;
            if ($operatorName !== '') {
                $newProvisionData['last_product_change_by_name'] = $operatorName;
            }
            $newProvisionData['last_product_change_sync_renew_pricing'] = $syncRenewPricing;
            if ($reason !== '') {
                $newProvisionData['last_product_change_reason'] = $reason;
            } else {
                unset($newProvisionData['last_product_change_reason']);
            }
            if ($traceId !== '') {
                $newProvisionData['trace_id'] = $traceId;
            }
            if ($operatorId > 0) {
                $newProvisionData['updated_from_admin_id'] = $operatorId;
            }
            if ($operatorName !== '') {
                $newProvisionData['updated_from_admin_name'] = $operatorName;
            }

            $fillData = [
                'product_id' => $targetProductId,
                'provision_data' => $newProvisionData,
            ];
            if ($syncRenewPricing) {
                $fillData['amount'] = number_format($newAmount, 2, '.', '');
                $fillData['locked_pricing'] = (array) $newLockedPricing;
            }
            $service->forceFill($fillData)->save();

            // 上游绑定是本地写：把商品绑定指针切到目标绑定，沿用原服务绑定行的上游实例 ID 与快照。
            // 必须走保留连接快照的路径：$newProvisionData 来自脱敏投影，不含密钥，不能拿它重写 secret_json。
            if ($hasUpstreamInstance && $matchedBinding !== null) {
                $service->setRelation('product', $targetProduct);
                $bindingId = $this->bindingWriter->syncServiceState($service, $targetProduct, $newProvisionData, true);
                if ($bindingId === null) {
                    throw new BusinessException('实例上游绑定同步失败，本次改绑未生效，请稍后重试');
                }
            }

            $freshService = Service::query()
                ->with(['product.productGroup.secondProductGroup.firstProductGroup', 'order:id,order_no'])
                ->findOrFail($serviceId);
            $effectiveAmount = $syncRenewPricing ? $newAmount : $previousAmount;
            $amountChangeText = $syncRenewPricing
                ? '金额由￥'.number_format($previousAmount, 2, '.', '').'调整为￥'.number_format($effectiveAmount, 2, '.', '').'，续费价已按新商品同步'
                : '保留原金额￥'.number_format($previousAmount, 2, '.', '').'及原续费价';
            $summary = '实例商品由「'.$previousProductName.'」改绑为「'.$targetProductName.'」，'.$amountChangeText;
            $logDetail = [
                'category' => 'service',
                'summary' => $summary,
                'previous_product_id' => $currentProductId,
                'previous_product_name' => $previousProductName,
                'product_id' => $targetProductId,
                'product_name' => $targetProductName,
                'new_product_name' => $targetProductName,
                'previous_amount' => number_format($previousAmount, 2, '.', ''),
                'amount' => number_format($effectiveAmount, 2, '.', ''),
                'sync_renew_pricing' => $syncRenewPricing,
                'renew_pricing_synced' => $syncRenewPricing,
                'previous_upstream_product_id' => $previousUpstreamProductId,
                'upstream_product_id' => $newUpstreamProductId,
                'upstream_product_name' => $matchedBinding !== null ? $targetProductName : null,
                'upstream_host_id' => $previousUpstreamHostId,
                'previous_product_upstream_binding_id' => $previousProductBindingId,
                'product_upstream_binding_id' => $newProductBindingId,
                'product_change_reason' => $reason !== '' ? $reason : null,
                'operator_id' => $operatorId > 0 ? $operatorId : null,
                'operator_name' => $operatorName !== '' ? $operatorName : null,
            ];

            return [
                'changed' => true,
                'service' => $freshService,
                'log_detail' => $logDetail,
            ];
        }, 1);

        if ($outcome['changed'] === true) {
            $freshService = $outcome['service'];
            $this->detailService->forgetDetailCaches($freshService);
            $this->bindingResolver->forgetService($serviceId);
            $this->overviewService->forgetGroupedOverviewCache((int) $user->id);
            $this->overviewService->forgetSummaryCache((int) $user->id);

            try {
                $this->operationLogService->writeServiceConsoleLog(
                    $freshService,
                    'service.console.product.change',
                    (array) $outcome['log_detail'],
                    [
                        'actor_type' => (string) ($context['actor_type'] ?? 'admin') ?: 'admin',
                        'actor_user_id' => $operatorId,
                        'actor_name' => $operatorName,
                        'trace_id' => $traceId,
                        'ip_address' => (string) ($context['ip_address'] ?? ''),
                    ]
                );
            } catch (\Throwable $exception) {
                Log::warning('[管理员修改实例商品] 操作日志写入失败', [
                    'user_id' => $user->id,
                    'service_id' => $serviceId,
                    'operator_id' => $operatorId,
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);
            }
        }

        return $this->consoleService->getBaseDetailForUser($user, $serviceId, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceProvisionData(Service $service): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->bindingResolver->serviceProvisionProjection($service, false);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $this->bindingResolver->sanitizeServiceProvisionData($provisionData);
    }

    /**
     * 目标商品的上游绑定行（与 PluginBindingResolver 选主绑定相同排序：status desc, id desc）。
     *
     * @return list<array{id:int,supplier_plugin_binding_id:int,supplier_id:int,provider_key:string,upstream_product_id:string,status:int}>
     */
    private function targetProductBindings(int $productId): array
    {
        $rows = DB::table('product_upstream_bindings as pub')
            ->leftJoin('supplier_plugin_bindings as spb', 'spb.id', '=', 'pub.supplier_plugin_binding_id')
            ->where('pub.product_id', $productId)
            ->orderByDesc('pub.status')
            ->orderByDesc('pub.id')
            ->get([
                'pub.id as id',
                'pub.supplier_plugin_binding_id as supplier_plugin_binding_id',
                'spb.supplier_id as supplier_id',
                'pub.provider_key as provider_key',
                'pub.upstream_product_id as upstream_product_id',
                'pub.status as status',
            ]);

        $bindings = [];
        foreach ($rows as $row) {
            $bindings[] = [
                'id' => (int) ($row->id ?? 0),
                'supplier_plugin_binding_id' => (int) ($row->supplier_plugin_binding_id ?? 0),
                'supplier_id' => (int) ($row->supplier_id ?? 0),
                'provider_key' => trim((string) ($row->provider_key ?? '')),
                'upstream_product_id' => trim((string) ($row->upstream_product_id ?? '')),
                'status' => (int) ($row->status ?? 0),
            ];
        }

        return $bindings;
    }

    private function productDisplayLabel(Product $product): string
    {
        $name = trim((string) $product->name);

        return $name !== '' ? $name : '商品 #'.(int) $product->id;
    }

    private function normalizeUpstreamProductId(mixed $value): int|string|null
    {
        $normalized = trim((string) ($value ?? ''));
        if ($normalized === '') {
            return null;
        }
        if (ctype_digit($normalized)) {
            $numeric = (int) $normalized;

            return $numeric > 0 ? $numeric : $normalized;
        }

        return $normalized;
    }

    private function positiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }
        $normalized = (int) $value;

        return $normalized > 0 ? $normalized : null;
    }
}
