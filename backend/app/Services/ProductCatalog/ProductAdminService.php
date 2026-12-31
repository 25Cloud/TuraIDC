<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog;

use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\ProductDiscountGroup;
use App\Models\SecondProductGroup;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\ProductCatalog\Concerns\HandlesProductCatalogHelpers;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\ProviderResolver;
use App\Support\Money;
use App\Support\ProductAutoSetup;
use App\Support\ProductPayType;
use App\Support\ProductProvisionHostname;
use App\Support\SqlLike;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductAdminService
{
    use HandlesProductCatalogHelpers;

    private readonly ProductGroupHierarchyService $hierarchyService;

    public function __construct(
        private readonly SettingService $settingService,
        private readonly OperationLogService $operationLogService,
        ?ProductGroupHierarchyService $hierarchyService = null,
        private readonly ?ProductDisplayNameResolver $productDisplayNameResolver = null,
        private ?UpstreamBindingWriter $upstreamBindingWriter = null,
    ) {
        $this->hierarchyService = $hierarchyService ?? app(ProductGroupHierarchyService::class);
    }

    public function adminProductList(array $filters, int $perPage = 20)
    {
        $lifecycleStatus = $this->normalizeLifecycleStatus($filters['lifecycle_status'] ?? null);
        $query = $this->applyAdminProductFilters(
            $this->applyLifecycleScope(Product::query(), $lifecycleStatus)
                ->select([
                    'id',
                    'product_type',
                    'remark',
                    'pricing',
                    'config_options',
                    'purchase_requires',
                    'stock',
                    'status',
                    'sort_order',
                    'auto_setup',
                    'allow_qty',
                    'deleted_at',
                    ...Product::optionalSelectColumns([
                        'custom_display_name',
                        'product_group_id',
                        'service_type_code',
                        'cpu_model',
                        'cpu_turbo',
                        'product_discount_group_id',
                        'description_sync_enabled',
                        'description_synced_at',
                    ]),
                    'updated_at',
                    // 试用：卡片/详情/后台列表共用同一份口径
                    'trial_enabled',
                    'trial_days',
                    'trial_price',
                    'trial_once_per_user',
                    'trial_cycle_type',
                    'trial_max_per_user',
                    'trial_num_rule',
                    'trial_conditions',
                ])
                ->with([
                    'productGroup.secondProductGroup.firstProductGroup',
                    'productDiscountGroup',
                ])
                ->withCount([
                    'services as services_count',
                    // 摘要资源契约引用 total/active 两个计数字段（详情查询同口径），
                    // 列表查询漏带会让 total_services_count 恒为 0
                    'services as total_services_count',
                    'services as active_services_count' => fn (Builder $query) => $query->where('status', 1),
                ]),
            $filters
        );

        return $query
            ->orderBy('sort_order')
            ->orderByDesc('status')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function reorderAdminProducts(array $filters, int $page, int $pageSize, array $productIds): array
    {
        $orderedProductIds = collect($productIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        throw_if($orderedProductIds->count() < 2, new BusinessException('至少需要两个商品才能拖动排序'));

        $sortedIds = $this->applyAdminProductFilters(Product::query(), $filters)
            ->orderBy('sort_order')
            ->orderByDesc('status')
            ->orderByDesc('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $sliceOffset = max($page - 1, 0) * max($pageSize, 1);
        $currentPageIds = array_slice($sortedIds, $sliceOffset, count($productIds));

        throw_if(empty($currentPageIds), new BusinessException('当前页没有可排序的商品'));
        throw_if(
            count($currentPageIds) !== $orderedProductIds->count()
            || collect($currentPageIds)->sort()->values()->all() !== $orderedProductIds->sort()->values()->all(),
            new BusinessException('商品列表已发生变化，请刷新后重新拖动排序')
        );

        $reorderedIds = $sortedIds;
        array_splice($reorderedIds, $sliceOffset, count($currentPageIds), $orderedProductIds->all());

        // 只写 sort_order 真正发生变化的商品：$reorderedIds 覆盖全部筛选结果，
        // 若一并 UPDATE，未参与本次拖动的商品也会被改写 sort_order 与 updated_at，
        // 既无谓放大写入量，也会让「最近更新」时间失真。
        $previousSortMap = $this->applyAdminProductFilters(Product::query(), $filters)
            ->whereIn('id', $sortedIds)
            ->pluck('products.sort_order', 'products.id')
            ->map(fn ($value): int => (int) $value)
            ->all();

        $sortMap = [];
        foreach ($reorderedIds as $index => $productId) {
            $productId = (int) $productId;
            $newSortOrder = $index + 1;

            if (($previousSortMap[$productId] ?? null) === $newSortOrder) {
                continue;
            }

            $sortMap[$productId] = $newSortOrder;
        }

        if ($sortMap === []) {
            // 顺序与现状一致，无需写入
            return [
                'updated_count' => 0,
                'page' => $page,
                'page_size' => $pageSize,
            ];
        }

        DB::transaction(function () use ($sortMap) {
            $bindings = [];
            $caseSql = collect($sortMap)
                ->map(function (int $sortOrder, int $productId) use (&$bindings) {
                    $bindings[] = $productId;
                    $bindings[] = $sortOrder;

                    return 'WHEN ? THEN ?';
                })
                ->implode(' ');
            $productPlaceholders = implode(',', array_fill(0, count($sortMap), '?'));
            $bindings[] = now();
            array_push($bindings, ...array_keys($sortMap));

            DB::statement(
                "UPDATE products SET sort_order = CASE id {$caseSql} END, updated_at = ? WHERE id IN ({$productPlaceholders})",
                $bindings
            );
        });

        $this->forgetSiteCatalogCache();

        return [
            'updated_count' => count($sortMap),
            'page' => $page,
            'page_size' => $pageSize,
        ];
    }

    public function moveAdminProduct(
        Product $product,
        array $targetData,
        ?int $referenceProductId,
        string $position = 'append',
    ): array {
        $targetHierarchy = $this->resolveTargetHierarchy($targetData);
        throw_if(! in_array($position, ['before', 'after', 'append'], true), new BusinessException('拖动位置参数不正确'));

        $sourceGroupId = (int) ($product->product_group_id ?? 0);
        $targetGroupId = (int) $targetHierarchy['effective_product_group_id'];
        $sameScope = $sourceGroupId === $targetGroupId;
        $sourceIds = $this->resolveProductScopeIds($sourceGroupId);
        $targetIds = $sameScope
            ? $sourceIds
            : $this->resolveProductScopeIds($targetGroupId);

        $reorderedTargetIds = $this->buildReorderedIds(
            $targetIds,
            (int) $product->id,
            $referenceProductId,
            $position,
            '商品'
        );
        $remainingSourceIds = $sameScope
            ? []
            : array_values(array_filter($sourceIds, fn (int $id) => $id !== (int) $product->id));

        DB::transaction(function () use (
            $product,
            $targetHierarchy,
            $sameScope,
            $reorderedTargetIds,
            $remainingSourceIds,
        ) {
            if (! $this->productMatchesHierarchy($product, $targetHierarchy)) {
                Product::withoutEvents(
                    fn () => $product->update($this->hierarchyProductPayload($targetHierarchy))
                );
            }

            $this->resequenceProductIds($reorderedTargetIds);

            if (! $sameScope) {
                $this->resequenceProductIds($remainingSourceIds);
            }
        });

        $this->forgetSiteCatalogCache();

        return [
            'product_id' => (int) $product->id,
            'target_first_product_group_id' => (int) $targetHierarchy['first_product_group_id'],
            'target_second_product_group_id' => (int) $targetHierarchy['second_product_group_id'],
            'target_third_product_group_id' => $targetHierarchy['third_product_group_id'],
            'target_effective_product_group_id' => $targetHierarchy['effective_product_group_id'],
            'target_effective_product_group_level' => $targetHierarchy['effective_product_group_level'],
            'position' => $position,
        ];
    }

    public function adminProductOwners(Product $product, array $filters, int $perPage = 20): array
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));

        $serviceQuery = Service::query()->where('product_id', $product->id);
        $ownerQuery = User::query()
            ->whereHas('services', fn ($query) => $query->where('product_id', $product->id))
            ->when($keyword !== '', fn ($query) => $query->search($keyword))
            ->withCount([
                'services as product_services_count' => fn ($query) => $query->where('product_id', $product->id),
                'services as active_product_services_count' => fn ($query) => $query
                    ->where('product_id', $product->id)
                    ->where('status', ServiceStatus::ACTIVE),
            ])
            ->withMax([
                'services as latest_product_service_created_at' => fn ($query) => $query->where('product_id', $product->id),
            ], 'created_at')
            ->withMax([
                'services as latest_product_service_expires_at' => fn ($query) => $query->where('product_id', $product->id),
            ], 'expires_at')
            ->orderByDesc('latest_product_service_created_at')
            ->orderByDesc('id');

        $paginator = $ownerQuery->paginate($perPage);

        return [
            'list' => collect($paginator->items())
                ->map(fn (User $user) => $this->transformProductOwnerItem($user))
                ->values()
                ->all(),
            'summary' => [
                'owners_total' => (clone $serviceQuery)->distinct('user_id')->count('user_id'),
                'services_total' => (clone $serviceQuery)->count(),
                'active_services_total' => (clone $serviceQuery)
                    ->where('status', ServiceStatus::ACTIVE)
                    ->count(),
                'latest_service_created_at' => $this->formatDateTimeValue((clone $serviceQuery)->max('created_at')),
            ],
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ];
    }

    public function createProduct(array $data): Product
    {
        $product = DB::transaction(function () use ($data) {
            $prepared = $this->prepareProductPayload($data);
            if ($prepared['binding_supplier'] instanceof Supplier) {
                throw_if(app(ProviderResolver::class)->resolveForSupplier($prepared['binding_supplier'])->supports(ProvidesManagedProductImport::class),
                    new BusinessException('请从该供应商的批量对接入口导入套餐'));
            }

            /** @var Product $product */
            $product = Product::withoutEvents(
                fn () => Product::query()->create($prepared['base'])
            );
            $this->upstreamBindingWriter()->syncProductBinding(
                $product,
                $prepared['binding_supplier'],
                $prepared['upstream_product_id'],
            );

            return $this->loadProductSnapshot($product);
        });

        $this->forgetSiteCatalogCache();

        return $product;
    }

    public function updateProduct(Product $product, array $data): Product
    {
        $updatedProduct = DB::transaction(function () use ($product, $data) {
            $product = Product::query()->withTrashed()->lockForUpdate()->findOrFail($product->id);
            if (! array_key_exists('console_template', $data)) {
                $data['console_template'] = $product->console_template;
            }

            // 以下各列在 prepareProductPayload 里是无条件写默认值（库存 -1、设置费 0、
            // 购买要求空、排序 0、试用关闭）。编辑页与「最小字段集」脚本都不会传它们，
            // 不回填就等于「保存一次，库存变不限、设置费清零、实名/手机要求丢失、排序归零、试用被关掉」。
            // 与上面的 console_template 同一口径：未传即保持原值，只有显式传才覆盖。
            foreach (['stock', 'allow_qty', 'pay_type', 'referral_reward_rate', 'setup_fee', 'setup_fees', 'purchase_requires', 'sort_order', 'trial_enabled', 'trial_days', 'trial_price', 'trial_once_per_user', 'trial_cycle_type', 'trial_max_per_user', 'trial_num_rule', 'trial_conditions'] as $preservedColumn) {
                if (! array_key_exists($preservedColumn, $data)) {
                    $data[$preservedColumn] = $product->{$preservedColumn};
                }
            }

            $prepared = $this->prepareProductPayload(array_replace($data, [
                'id' => (int) $product->id,
            ]));
            $productConfig = $this->prepareManagedProductUpdate($product, $prepared, $data);
            Product::withoutEvents(fn () => $product->update($prepared['base']));
            $product->refresh()->loadMissing('supplier');
            $this->upstreamBindingWriter()->syncProductBinding(
                $product,
                $prepared['binding_supplier'],
                $prepared['upstream_product_id'],
                productConfig: $productConfig,
            );

            return $this->loadProductSnapshot($product);
        });

        $this->forgetSiteCatalogCache();

        return $updatedProduct;
    }

    public function batchUpdateProvisionHostname(array $data, array $context = []): array
    {
        $productIds = collect((array) ($data['product_ids'] ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        throw_if($productIds->isEmpty(), new BusinessException('请选择需要设置的商品'));

        $rule = $this->normalizeProvisionHostnameRule($data['provision_hostname'] ?? []);
        $products = Product::query()
            ->whereIn('id', $productIds->all())
            ->get()
            ->keyBy('id');

        throw_if(
            $products->count() !== $productIds->count(),
            new BusinessException('存在无效商品，请刷新后重试')
        );

        $orderedProducts = $productIds
            ->map(fn (int $id) => $products->get($id))
            ->filter(fn ($product) => $product instanceof Product)
            ->values();

        DB::transaction(function () use ($products, $rule): void {
            foreach ($products as $product) {
                $purchaseRequires = is_array($product->purchase_requires ?? null)
                    ? $product->purchase_requires
                    : [];

                if ($rule === null) {
                    unset($purchaseRequires['provision_hostname']);
                } else {
                    $purchaseRequires['provision_hostname'] = $rule;
                }

                Product::withoutEvents(function () use ($product, $purchaseRequires): void {
                    $product->forceFill([
                        'purchase_requires' => $purchaseRequires,
                    ])->save();
                });
            }
        });

        $this->forgetSiteCatalogCache();

        $resolvedRule = $rule ?? [
            'mode' => ProductProvisionHostname::MODE_SYSTEM,
            'value' => '',
            'length' => 12,
        ];

        $this->operationLogService->write(
            userId: ((int) ($context['operator_id'] ?? 0)) ?: null,
            userType: 'admin',
            action: 'product.provision_hostname.batch_update',
            module: 'product',
            targetId: $orderedProducts->count() === 1 ? (int) ($orderedProducts->first()?->id ?? 0) : null,
            detail: [
                'updated_count' => $orderedProducts->count(),
                'product_ids' => $orderedProducts->map(fn (Product $product) => (int) $product->id)->all(),
                'product_names' => $orderedProducts->map(fn (Product $product) => (string) $product->name)->filter()->values()->all(),
                'mode' => (string) ($resolvedRule['mode'] ?? ProductProvisionHostname::MODE_SYSTEM),
                'value' => (string) ($resolvedRule['value'] ?? ''),
                'length' => (int) ($resolvedRule['length'] ?? 12),
                'operator_name' => (string) ($context['operator_name'] ?? ''),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ],
            ipAddress: ($context['ip_address'] ?? '') !== '' ? (string) $context['ip_address'] : null,
        );

        return [
            'updated_count' => $productIds->count(),
            'provision_hostname' => $resolvedRule,
        ];
    }

    public function batchUpdateCategory(array $data): array
    {
        $productIds = collect((array) ($data['product_ids'] ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        throw_if($productIds->isEmpty(), new BusinessException('请选择需要调整分类的商品'));

        $targetHierarchy = $this->resolveTargetHierarchy([
            'first_product_group_id' => $data['target_first_product_group_id'] ?? null,
            'second_product_group_id' => $data['target_second_product_group_id'] ?? null,
            'third_product_group_id' => $data['target_third_product_group_id'] ?? null,
        ]);

        $products = Product::query()
            ->whereIn('id', $productIds->all())
            ->get()
            ->keyBy('id');

        throw_if(
            $products->count() !== $productIds->count(),
            new BusinessException('存在无效商品，请刷新后重试')
        );

        $orderedProducts = $productIds
            ->map(fn (int $id) => $products->get($id))
            ->filter(fn ($product) => $product instanceof Product)
            ->values();

        $selectedIdSet = array_fill_keys($productIds->all(), true);
        $updatedCount = $orderedProducts
            ->reject(fn (Product $product) => $this->productMatchesHierarchy($product, $targetHierarchy))
            ->count();

        if ($updatedCount === 0) {
            return $this->buildBatchCategoryResult($productIds->count(), 0, $targetHierarchy);
        }

        $sourceScopeMap = [];
        foreach ($orderedProducts as $product) {
            if (! $product instanceof Product || $this->productMatchesHierarchy($product, $targetHierarchy)) {
                continue;
            }

            $sourceGroupId = (int) ($product->product_group_id ?? 0);
            $sourceScopeMap[$sourceGroupId] ??= $this->resolveProductScopeIds($sourceGroupId);
        }

        $targetScopeIds = array_values(array_filter(
            $this->resolveProductScopeIds((int) $targetHierarchy['effective_product_group_id']),
            fn (int $productId) => ! isset($selectedIdSet[$productId])
        ));
        $reorderedTargetIds = array_merge($targetScopeIds, $productIds->all());

        DB::transaction(function () use (
            $productIds,
            $targetHierarchy,
            $reorderedTargetIds,
            $sourceScopeMap,
            $selectedIdSet,
        ): void {
            Product::query()
                ->whereIn('id', $productIds->all())
                ->update([
                    ...$this->hierarchyProductPayload($targetHierarchy),
                    'updated_at' => now(),
                ]);

            $this->resequenceProductIds($reorderedTargetIds);

            foreach ($sourceScopeMap as $sourceScopeIds) {
                $remainingIds = array_values(array_filter(
                    $sourceScopeIds,
                    fn (int $productId) => ! isset($selectedIdSet[$productId])
                ));
                $this->resequenceProductIds($remainingIds);
            }
        });

        $this->forgetSiteCatalogCache();

        return $this->buildBatchCategoryResult($productIds->count(), $updatedCount, $targetHierarchy);
    }

    /**
     * 批量更新商品字段（控制台类型 / 代理商品折扣分组）。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function batchUpdateProducts(array $data): array
    {
        $productIds = $this->normalizeProductIdList($data);

        $update = $this->buildProductBatchUpdatePayload($data);
        throw_if($update === [], new BusinessException('请选择要更新的字段'));

        $updatedCount = DB::transaction(function () use ($productIds, $update): int {
            return Product::query()
                ->whereIn('id', $productIds->all())
                ->update([...$update, 'updated_at' => now()]);
        });

        $this->forgetSiteCatalogCache();

        return [
            'requested_count' => $productIds->count(),
            'updated_count' => $updatedCount,
            'fields' => array_keys($update),
        ];
    }

    /**
     * 批量删除商品：仅删除无服务实例的商品，存在实例的跳过并返回原因。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function batchDeleteProducts(array $data): array
    {
        $productIds = $this->normalizeProductIdList($data);

        $deletedCount = 0;
        $failed = [];

        DB::transaction(function () use ($productIds, &$deletedCount, &$failed): void {
            Product::query()
                ->whereIn('id', $productIds->all())
                ->get()
                ->each(function (Product $product) use (&$deletedCount, &$failed): void {
                    if ($product->services()->count() > 0) {
                        $failed[] = [
                            'id' => (int) $product->id,
                            'name' => (string) ($product->custom_display_name ?? $product->name ?? ''),
                            'reason' => '存在服务实例',
                        ];

                        return;
                    }

                    $product->delete();
                    $deletedCount++;
                });
        });

        if ($deletedCount > 0) {
            $this->forgetSiteCatalogCache();
        }

        return [
            'requested_count' => $productIds->count(),
            'deleted_count' => $deletedCount,
            'failed' => $failed,
        ];
    }

    /**
     * 批量强制删除商品：同步软删除相关服务实例，物理删除商品与上游绑定。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function batchForceDeleteProducts(array $data): array
    {
        $productIds = $this->normalizeProductIdList($data);

        $result = DB::transaction(function () use ($productIds): array {
            $products = Product::query()
                ->withTrashed()
                ->whereIn('id', $productIds->all())
                ->get();

            $deletedCount = 0;
            $deletedServices = 0;
            foreach ($products as $product) {
                $serviceIds = Service::query()
                    ->where('product_id', (int) $product->id)
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->filter(fn (int $id): bool => $id > 0)
                    ->values();

                if ($serviceIds->isNotEmpty()) {
                    if (Schema::hasTable('orders')) {
                        DB::table('orders')->whereIn('service_id', $serviceIds->all())->update(['service_id' => null]);
                    }
                    if (Schema::hasTable('tickets')) {
                        DB::table('tickets')->whereIn('service_id', $serviceIds->all())->update(['service_id' => null]);
                    }
                    if (Schema::hasTable('service_upstream_bindings')) {
                        DB::table('service_upstream_bindings')->whereIn('service_id', $serviceIds->all())->delete();
                    }
                    Service::query()->whereIn('id', $serviceIds->all())->delete();
                    $deletedServices += $serviceIds->count();
                }

                if (Schema::hasTable('product_upstream_bindings')) {
                    DB::table('product_upstream_bindings')
                        ->where('product_id', (int) $product->id)
                        ->delete();
                }

                $product->forceDelete();
                $deletedCount++;
            }

            return [
                'requested_count' => $productIds->count(),
                'deleted_count' => $deletedCount,
                'deleted_services' => $deletedServices,
            ];
        });

        if ($result['deleted_count'] > 0) {
            $this->forgetSiteCatalogCache();
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeProductIdList(array $data): Collection
    {
        $productIds = collect((array) ($data['product_ids'] ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        throw_if($productIds->isEmpty(), new BusinessException('请选择商品'));

        return $productIds;
    }

    public function splitProducts(array $data): array
    {
        $productIds = $this->normalizeSplitProductIds($data);
        $products = $this->loadSplitProducts($productIds);

        $result = [
            'requested_count' => $productIds->count(),
            'created_count' => 0,
            'updated_count' => 0,
            'skipped_count' => 0,
            'items' => [],
        ];

        DB::transaction(function () use ($productIds, $products, &$result): void {
            foreach ($productIds as $productId) {
                /** @var Product $source */
                $source = $products->get($productId);
                $variants = $this->buildSplitProductVariants($source);

                if ($variants === []) {
                    $result['skipped_count']++;
                    $result['items'][] = [
                        'source_product_id' => (int) $source->id,
                        'source_display_name' => (string) ($this->resolveProductDisplayNameResolver()->resolveForProduct($source)['product_display_name'] ?? ''),
                        'action' => 'skipped',
                        'reason' => '未找到可拆分的 CPU 或内存子选项',
                    ];

                    continue;
                }

                $sourceVariantKey = $this->resolveSourceSplitVariantKey($source, $variants);

                foreach ($variants as $variant) {
                    $payload = $this->buildSplitProductPayload($source, $variant);
                    $existing = $sourceVariantKey !== ''
                        && $sourceVariantKey === (string) ($variant['variant_key'] ?? '')
                        ? $source
                        : $this->findExistingSplitProduct($source, (string) $variant['variant_key']);

                    if ($existing instanceof Product) {
                        Product::withoutEvents(fn () => $existing->forceFill($payload)->save());
                        $product = $existing->refresh();
                        $this->syncSplitProductBinding($source, $product);
                        $action = 'updated';
                        $result['updated_count']++;
                    } else {
                        $product = Product::withoutEvents(fn () => Product::query()->create($payload));
                        $this->syncSplitProductBinding($source, $product);
                        $action = 'created';
                        $result['created_count']++;
                    }

                    $result['items'][] = [
                        'source_product_id' => (int) $source->id,
                        'source_display_name' => (string) ($this->resolveProductDisplayNameResolver()->resolveForProduct($source)['product_display_name'] ?? ''),
                        'product_id' => (int) $product->id,
                        'display_name' => (string) ($this->resolveProductDisplayNameResolver()->resolveForProduct($product)['product_display_name'] ?? ''),
                        'variant_key' => (string) $variant['variant_key'],
                        'action' => $action,
                    ];
                }
            }
        });

        if (($result['created_count'] + $result['updated_count']) > 0) {
            $this->forgetSiteCatalogCache();
        }

        return $result;
    }

    private function normalizeSplitProductIds(array $data)
    {
        $productIds = collect((array) ($data['product_ids'] ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        throw_if($productIds->isEmpty(), new BusinessException('请选择需要拆分的商品'));

        return $productIds;
    }

    private function loadSplitProducts($productIds)
    {
        $products = Product::query()
            ->whereIn('id', $productIds->all())
            ->get()
            ->keyBy('id');

        throw_if(
            $products->count() !== $productIds->count(),
            new BusinessException('存在无效商品，请刷新后重试')
        );

        return $products;
    }

    public function previewSplitProducts(array $data): array
    {
        $productIds = $this->normalizeSplitProductIds($data);
        $products = $this->loadSplitProducts($productIds);
        $items = [];
        $previewCount = 0;
        $skippedCount = 0;

        foreach ($productIds as $productId) {
            /** @var Product $source */
            $source = $products->get($productId);
            $variants = $this->buildSplitProductVariants($source);

            if ($variants === []) {
                $skippedCount++;
                $items[] = [
                    'source_product_id' => (int) $source->id,
                    'action' => 'skipped',
                    'reason' => '未找到可拆分的 CPU 或内存子选项',
                    'variants' => [],
                ];

                continue;
            }

            $sourceVariantKey = $this->resolveSourceSplitVariantKey($source, $variants);
            $previewVariants = [];
            foreach ($variants as $variant) {
                $previewProduct = new Product($this->buildSplitProductPayload($source, $variant));
                $previewSnapshot = array_merge((array) ($variant['defaults'] ?? []), [
                    'legacy_product_name' => (string) ($variant['name'] ?? ''),
                ]);
                $existing = $sourceVariantKey !== ''
                    && $sourceVariantKey === (string) ($variant['variant_key'] ?? '')
                    ? $source
                    : $this->findExistingSplitProduct($source, (string) $variant['variant_key']);
                $previewVariants[] = [
                    'product_id' => $existing instanceof Product ? (int) $existing->id : null,
                    'display_name' => (string) ($this->resolveProductDisplayNameResolver()->resolveForProduct(
                        $previewProduct,
                        $previewSnapshot
                    )['product_display_name'] ?? ''),
                    'source_display_name' => (string) ($this->resolveProductDisplayNameResolver()->resolveForProduct($source)['product_display_name'] ?? ''),
                    'variant_key' => (string) $variant['variant_key'],
                    'cpu' => (string) (($variant['defaults'] ?? [])['cpu'] ?? ''),
                    'memory' => (string) (($variant['defaults'] ?? [])['memory'] ?? ''),
                    'pricing' => (array) ($variant['pricing'] ?? []),
                    'action' => $existing instanceof Product ? 'update' : 'create',
                ];
                $previewCount++;
            }

            $items[] = [
                'source_product_id' => (int) $source->id,
                'source_display_name' => (string) ($this->resolveProductDisplayNameResolver()->resolveForProduct($source)['product_display_name'] ?? ''),
                'action' => 'preview',
                'variants' => $previewVariants,
            ];
        }

        return [
            'requested_count' => $productIds->count(),
            'preview_count' => $previewCount,
            'skipped_count' => $skippedCount,
            'items' => $items,
        ];
    }

    public function updateProductSortOrder(Product $product, int $sortOrder): Product
    {
        $product->update([
            'sort_order' => max($sortOrder, 0),
        ]);

        $this->forgetSiteCatalogCache();

        return $product->refresh()->load(['productGroup.secondProductGroup.firstProductGroup', 'supplier']);
    }

    public function deleteProduct(Product $product): void
    {
        throw_if($product->services()->count() > 0, new BusinessException('该商品已有服务实例，无法直接删除'));

        $product->delete();
        $this->forgetSiteCatalogCache();
    }

    public function restoreProduct(Product $product): Product
    {
        $restored = DB::transaction(function () use ($product): Product {
            $locked = Product::query()->withTrashed()->lockForUpdate()->findOrFail($product->id);
            throw_if(! $locked->trashed(), new BusinessException('商品未删除，无需恢复'));

            $managed = app(ProviderResolver::class)->resolveForProduct($locked)->maybe(ProvidesManagedProductImport::class);
            if ($managed instanceof ProvidesManagedProductImport) {
                try {
                    $managed->validateProductSale(
                        app(PluginBindingResolver::class)->productPurchaseBinding($locked)['config'] ?? [],
                        $locked->pricing,
                        (array) $locked->config_options,
                        (int) $locked->auto_setup === 1
                    );
                } catch (BusinessException) {
                    // 无效的托管套餐允许恢复后继续修正，但不能带着上架状态回到售卖目录。
                    $locked->forceFill(['status' => 0]);
                }
            }

            $locked->restore();
            $locked->refresh();
            $this->syncManagedBindingStatus($locked);

            return $locked->refresh()->load(['productGroup.secondProductGroup.firstProductGroup', 'supplier']);
        });

        $this->forgetSiteCatalogCache();

        return $restored;
    }

    public function forceDeleteProduct(Product $product): void
    {
        throw_if(! $product->trashed(), new BusinessException('请先删除商品，再执行彻底删除'));
        throw_if($product->services()->count() > 0, new BusinessException('该商品已有服务实例，无法彻底删除'));

        // 绑定清理与物理删除同事务：物理删除失败时保留绑定，避免软删商品丢失上游映射。
        DB::transaction(function () use ($product): void {
            if (Schema::hasTable('product_upstream_bindings')) {
                DB::table('product_upstream_bindings')
                    ->where('product_id', (int) $product->id)
                    ->delete();
            }

            $product->forceDelete();
        });

        $this->forgetSiteCatalogCache();
    }

    public function toggleProductStatus(Product $product): Product
    {
        $product = DB::transaction(function () use ($product): Product {
            $locked = Product::query()->lockForUpdate()->findOrFail($product->id);
            $status = $locked->status === 1 ? 0 : 1;
            if ($status === 1) {
                app(ProviderResolver::class)->resolveForProduct($locked)->maybe(ProvidesManagedProductImport::class)?->validateProductSale(
                    app(PluginBindingResolver::class)->productPurchaseBinding($locked)['config'] ?? [],
                    $locked->pricing,
                    (array) $locked->config_options,
                    (int) $locked->auto_setup === 1
                );
            }
            $locked->update(['status' => $status]);
            $this->syncManagedBindingStatus($locked->refresh());

            return $locked;
        });

        $this->forgetSiteCatalogCache();

        return $product->refresh()->load(['productGroup.secondProductGroup.firstProductGroup', 'supplier']);
    }

    /**
     * 固定套餐只允许维护售价与采购上限，不允许在商品编辑页换绑上游套餐。
     *
     * @param  array<string, mixed>  $prepared
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null
     */
    private function prepareManagedProductUpdate(Product $product, array &$prepared, array $input): ?array
    {
        $resolver = app(ProviderResolver::class);
        $current = $resolver->resolveForProduct($product)->maybe(ProvidesManagedProductImport::class);
        $supplier = $prepared['binding_supplier'];
        $target = $supplier instanceof Supplier ? $resolver->resolveForSupplier($supplier)->supports(ProvidesManagedProductImport::class) : false;
        if (! $current instanceof ProvidesManagedProductImport && ! $target) {
            return null;
        }

        $binding = app(PluginBindingResolver::class)->productPurchaseBinding($product);
        throw_if(! $current instanceof ProvidesManagedProductImport || ! $target || $binding === null
            || $binding['supplier_id'] !== (int) $supplier->id || $binding['upstream_product_id'] !== $prepared['upstream_product_id'],
            new BusinessException('已对接的固定套餐不可换绑，请另行导入新套餐'));

        // 普通商品编辑页只提交它认识的周期；托管固定套餐不能因此丢失两年/三年价。
        // 先沿用原周期，再补回缺失周期（按月价折算），最后覆盖本次显式提交的价格。
        $pricing = array_replace(
            $product->pricing,
            $prepared['pricing']
        );
        $pricing = $current->completePricing($pricing);
        $prepared['pricing'] = $pricing;
        $prepared['base']['pricing'] = $pricing;

        $config = $binding['config'];
        if (isset($input['upstream_binding']['max_monthly_cost'])) {
            $config['max_monthly_cost'] = Money::format($input['upstream_binding']['max_monthly_cost']);
        }
        if (! isset($config['max_monthly_cost']) || ! is_numeric($config['max_monthly_cost']) || (float) $config['max_monthly_cost'] <= 0) {
            $config['max_monthly_cost'] = Money::format($pricing['monthly'] ?? 0);
        }
        if ((int) $prepared['base']['status'] === 1) {
            $current->validateProductSale($config, $prepared['pricing'], $prepared['config_options'], (int) $prepared['base']['auto_setup'] === 1);
        }

        return $config;
    }

    /**
     * 仅对托管商品启用时补齐当前主采购绑定的启用状态；不改普通/V10/local 绑定，也不切换主绑定。
     *
     * 多绑定时先保存全部原状态；只有主绑定（status desc, id desc 解析结果）同属托管驱动且仍为停用时
     * 才置 1，使目录投影可用。异常时精确恢复保存的原状态。
     */
    private function syncManagedBindingStatus(Product $product): void
    {
        $provider = app(ProviderResolver::class)->resolveForProduct($product);
        if (! $provider->supports(ProvidesManagedProductImport::class)) {
            return;
        }
        $rows = DB::table('product_upstream_bindings')->where('product_id', (int) $product->id)
            ->orderByDesc('status')->orderByDesc('id')
            ->get(['id', 'status', 'provider_key']);
        if ($rows->isEmpty()) {
            return;
        }
        $primary = $rows->first();
        if ((string) $primary->provider_key !== (string) ($provider->key() ?? '')
            || (int) $product->status !== 1 || (int) $primary->status === 1) {
            return;
        }
        $originals = [];
        foreach ($rows as $row) {
            $originals[(int) $row->id] = (int) $row->status;
        }
        try {
            DB::table('product_upstream_bindings')->where('id', (int) $primary->id)->update([
                'status' => 1,
                'updated_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            foreach ($originals as $id => $status) {
                DB::table('product_upstream_bindings')->where('id', $id)->update(['status' => $status]);
            }

            throw $exception;
        }
    }

    private function applyAdminProductFilters(Builder $query, array $filters): Builder
    {
        $lifecycleStatus = $this->normalizeLifecycleStatus($filters['lifecycle_status'] ?? null);
        $hasProductUpstreamBindings = Schema::hasTable('product_upstream_bindings');
        $productType = trim((string) ($filters['product_type'] ?? $filters['type'] ?? ''));
        $firstGroupCode = trim((string) ($filters['first_product_group_code'] ?? ''));

        return $query
            ->when(! empty($filters['keyword']), function (Builder $builder) use ($filters, $lifecycleStatus, $hasProductUpstreamBindings) {
                $keyword = trim((string) $filters['keyword']);
                $matchedProductIds = $this->resolveDisplayNameMatchedProductIds($keyword, $lifecycleStatus);

                $builder->where(function (Builder $keywordQuery) use ($keyword, $matchedProductIds, $hasProductUpstreamBindings) {
                    $keywordQuery->whereIn('products.id', $matchedProductIds !== [] ? $matchedProductIds : [-1]);

                    if ($hasProductUpstreamBindings) {
                        $keywordQuery->orWhereExists(function ($query) use ($keyword): void {
                            $query
                                ->select(DB::raw(1))
                                ->from('product_upstream_bindings as pub')
                                ->whereColumn('pub.product_id', 'products.id')
                                ->where(function ($bindingQuery) use ($keyword): void {
                                    $bindingQuery
                                        ->where('pub.provider_key', 'like', SqlLike::contains($keyword))
                                        ->orWhere('pub.upstream_product_id', 'like', SqlLike::contains($keyword));
                                });
                        });
                    }

                });
            })
            ->when($productType !== '', fn (Builder $builder) => $builder->where('products.product_type', ProductType::normalizeBusinessValue($productType)))
            ->when($firstGroupCode !== '', fn (Builder $builder) => $builder->underRootProductGroup($firstGroupCode))
            ->when(
                array_key_exists('status', $filters) && $filters['status'] !== null && $filters['status'] !== '',
                fn (Builder $builder) => $builder->where('status', (int) $filters['status'])
            )
            ->when(! empty($filters['first_product_group_id']), function (Builder $builder) use ($filters) {
                $builder->inFirstProductGroup((int) $filters['first_product_group_id']);
            })
            ->when(! empty($filters['second_product_group_id']), function (Builder $builder) use ($filters) {
                $builder->inSecondProductGroup((int) $filters['second_product_group_id']);
            })
            ->when(! empty($filters['third_product_group_id']), function (Builder $builder) use ($filters) {
                $builder->inCurrentProductGroup((int) $filters['third_product_group_id']);
            })
            ->when(
                ! empty($filters['supplier_id']) || ! empty($filters['provider_key']),
                function (Builder $builder) use ($filters, $hasProductUpstreamBindings): void {
                    if (! $hasProductUpstreamBindings) {
                        // 绑定表缺失时不存在任何已绑定产品，返回空而非全量。
                        $builder->whereKey(0);

                        return;
                    }

                    $supplierId = (int) ($filters['supplier_id'] ?? 0);
                    $providerKey = trim((string) ($filters['provider_key'] ?? ''));

                    // 仅匹配启用的商品与上游绑定（绑定 status 随产品启用状态写入），
                    // 且供应商插件绑定必须启用（无论是否按 supplier_id 过滤），
                    // 与工单传递规则 ensureRuleTarget 的校验口径一致，
                    // 避免停用的商品/供应商绑定仍出现在「按供应商选择已绑定上游产品」的下拉中。
                    $builder->where('products.status', 1)
                        ->whereHas('upstreamBindings', function (Builder $bindingQuery) use ($supplierId, $providerKey): void {
                            $bindingQuery->where('status', 1)
                                ->when(
                                    $providerKey !== '',
                                    fn (Builder $query): Builder => $query->where('provider_key', $providerKey)
                                )
                                ->whereHas(
                                    'supplierPluginBinding',
                                    fn (Builder $supplierQuery): Builder => $supplierQuery
                                        ->where('status', 1)
                                        ->when($supplierId > 0, fn (Builder $query): Builder => $query->where('supplier_id', $supplierId))
                                );
                        });
                }
            );
    }

    /**
     * @return array<int, int>
     */
    private function resolveDisplayNameMatchedProductIds(string $keyword, string $lifecycleStatus = 'active'): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        return $this->applyLifecycleScope(Product::query(), $lifecycleStatus)
            // custom_display_name 必须带上：显示名解析器算完候选值后还会回头按 ID 单查这一列，
            // 缺列时全表 978 个商品就是 978 次额外 SELECT。
            ->select(['id', 'product_type', 'purchase_requires', 'config_options', 'custom_display_name'])
            ->get()
            ->filter(function (Product $product) use ($keyword): bool {
                $displayName = trim((string) ($this->resolveProductDisplayNameResolver()->resolveForProduct($product)['product_display_name'] ?? ''));

                return $displayName !== '' && mb_stripos($displayName, $keyword) !== false;
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function applyLifecycleScope(Builder $query, string $lifecycleStatus): Builder
    {
        return match ($lifecycleStatus) {
            'all' => $query->withTrashed(),
            'deleted' => $query->onlyTrashed(),
            default => $query,
        };
    }

    private function normalizeLifecycleStatus(mixed $value): string
    {
        $normalized = trim((string) $value);

        return in_array($normalized, ['active', 'deleted', 'all'], true)
            ? $normalized
            : 'active';
    }

    private function buildSplitProductVariants(Product $source): array
    {
        $splitOptions = [];

        foreach ((array) ($source->config_options ?? []) as $option) {
            $option = (array) $option;
            $field = $this->parseSplitOptionField($option);
            if (! in_array($field, ['cpu', 'memory'], true)) {
                continue;
            }

            $subItems = collect((array) ($option['sub'] ?? []))
                ->map(fn ($sub) => $this->normalizeSplitSubItem((array) $sub, $field))
                ->filter()
                ->values()
                ->all();

            if (count($subItems) < 2) {
                continue;
            }

            $splitOptions[] = [
                'field' => $field,
                'sub_items' => $subItems,
            ];
        }

        if ($splitOptions === []) {
            return [];
        }

        $variants = [[
            'defaults' => [],
            'labels' => [],
            'pricing_delta' => [],
            'variant_parts' => [],
        ]];

        foreach ($splitOptions as $splitOption) {
            $nextVariants = [];

            foreach ($variants as $variant) {
                foreach ($splitOption['sub_items'] as $subItem) {
                    $nextVariant = $variant;
                    $nextVariant['defaults'][$splitOption['field']] = (string) $subItem['value'];
                    $nextVariant['labels'][$splitOption['field']] = (string) $subItem['label'];
                    $nextVariant['variant_parts'][] = $splitOption['field'].'='.(string) $subItem['value'];
                    $nextVariant['pricing_delta'] = $this->mergePricingDelta(
                        (array) $nextVariant['pricing_delta'],
                        (array) $subItem['pricing_delta']
                    );
                    $nextVariants[] = $nextVariant;
                }
            }

            $variants = $nextVariants;
        }

        return collect($variants)
            ->map(function (array $variant) use ($source): array {
                $variant['variant_key'] = implode(';', (array) $variant['variant_parts']);
                $variant['name'] = $this->buildSplitVariantName(
                    (string) $source->name,
                    (array) $variant['labels']
                );
                $variant['pricing'] = $this->applyPricingDelta(
                    (array) ($source->pricing ?? []),
                    (array) $variant['pricing_delta']
                );
                $variant['config_options'] = $this->buildSplitVariantConfigOptions(
                    (array) ($source->config_options ?? []),
                    (array) ($variant['defaults'] ?? [])
                );

                return $variant;
            })
            ->values()
            ->all();
    }

    private function buildSplitProductPayload(Product $source, array $variant): array
    {
        $sourceProductType = ProductType::normalizeBusinessValue($source->getRawOriginal('product_type') ?: $source->product_type);
        $purchaseRequires = is_array($source->purchase_requires ?? null) ? $source->purchase_requires : [];
        $purchaseRequires['upstream_default_config'] = (array) ($variant['defaults'] ?? []);
        $purchaseRequires['upstream_split'] = [
            'source_product_id' => (int) $source->id,
            'source_product_name' => (string) $source->name,
            'variant_key' => (string) $variant['variant_key'],
        ];

        return [
            'name' => (string) $variant['name'],
            'product_type' => $sourceProductType,
            'console_template' => $source->console_template,
            'product_group_id' => (int) ($source->product_group_id ?? 0) ?: null,
            'service_type_code' => $sourceProductType,
            'remark' => $source->remark,
            'pricing' => (array) ($variant['pricing'] ?? []),
            'setup_fee' => (float) ($source->setup_fee ?? 0),
            'config_options' => (array) ($variant['config_options'] ?? []),
            'purchase_requires' => $purchaseRequires,
            'stock' => (int) ($source->stock ?? -1),
            'status' => (int) ($source->status ?? 1),
            'sort_order' => (int) ($source->sort_order ?? 0),
            'auto_setup' => (int) ($source->auto_setup ?? 0),
        ];
    }

    private function findExistingSplitProduct(Product $source, string $variantKey): ?Product
    {
        $candidates = Product::query()
            ->inCurrentProductGroup((int) ($source->product_group_id ?? 0))
            ->where('id', '!=', (int) $source->id)
            ->get();

        foreach ($candidates as $candidate) {
            $split = (array) (($candidate->purchase_requires ?? [])['upstream_split'] ?? []);
            if (
                (int) ($split['source_product_id'] ?? 0) === (int) $source->id
                && (string) ($split['variant_key'] ?? '') === $variantKey
            ) {
                return $candidate;
            }
        }

        return null;
    }

    private function syncSplitProductBinding(Product $source, Product $target): void
    {
        $resolver = app(PluginBindingResolver::class);
        $supplier = $resolver->supplierForProduct($source);
        $upstreamProductId = $resolver->upstreamProductIdForProduct($source);

        if (! $supplier instanceof Supplier || $upstreamProductId === null) {
            return;
        }

        $this->upstreamBindingWriter()->syncProductBinding($target, $supplier, $upstreamProductId);
    }

    private function isSplitSourceVariant(Product $source, array $variant): bool
    {
        $sourceName = $this->normalizeProductNameForSplitComparison((string) $source->name);
        $variantName = $this->normalizeProductNameForSplitComparison((string) ($variant['name'] ?? ''));

        return $sourceName !== '' && $sourceName === $variantName;
    }

    private function resolveSourceSplitVariantKey(Product $source, array $variants): string
    {
        foreach ($variants as $variant) {
            if ($this->isSplitSourceVariant($source, $variant)) {
                return (string) ($variant['variant_key'] ?? '');
            }
        }

        $preferredDefaults = $this->extractPreferredSplitDefaults($source);
        if ($preferredDefaults !== []) {
            foreach ($variants as $variant) {
                if ($this->matchesSplitVariantDefaults($preferredDefaults, (array) ($variant['defaults'] ?? []))) {
                    return (string) ($variant['variant_key'] ?? '');
                }
            }
        }

        // 商品名无法识别规格时，回退到首个可拆分子项作为基础规格，避免把所有规格都新建出来。
        return (string) (($variants[0]['variant_key'] ?? '') ?: '');
    }

    private function extractPreferredSplitDefaults(Product $source): array
    {
        $defaults = [];

        $purchaseDefaults = (array) (($source->purchase_requires ?? [])['upstream_default_config'] ?? []);
        foreach ($purchaseDefaults as $field => $value) {
            $field = $this->normalizeSplitConfigField((string) $field);
            $normalizedValue = $this->normalizeSplitComparableValue($field, $value);
            if ($field === '' || $normalizedValue === '') {
                continue;
            }

            $defaults[$field] = $normalizedValue;
        }

        foreach ((array) ($source->config_options ?? []) as $option) {
            $option = (array) $option;
            $field = $this->parseSplitOptionField($option);
            if ($field === '' || array_key_exists($field, $defaults)) {
                continue;
            }

            $configuredDefault = $this->resolveSplitOptionDefaultValue($option, $field);
            if ($configuredDefault !== '') {
                $defaults[$field] = $configuredDefault;
            }
        }

        return $defaults;
    }

    private function resolveSplitOptionDefaultValue(array $option, string $field): string
    {
        foreach ((array) ($option['sub'] ?? []) as $sub) {
            $sub = (array) $sub;
            if (! $this->isMarkedAsDefaultSplitSubItem($sub)) {
                continue;
            }

            $value = $sub['option_name_first'] ?? $sub['value'] ?? $sub['id'] ?? $sub['option_name'] ?? null;

            return $this->normalizeSplitComparableValue($field, $value);
        }

        foreach (['default_value', 'default'] as $key) {
            $normalized = $this->normalizeSplitComparableValue($field, $option[$key] ?? null);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return '';
    }

    private function isMarkedAsDefaultSplitSubItem(array $sub): bool
    {
        foreach (['is_default', 'default', 'selected'] as $key) {
            $value = $sub[$key] ?? null;
            if (is_bool($value) ? $value : in_array($value, [1, '1', 'true', 'yes', 'on'], true)) {
                return true;
            }
        }

        return false;
    }

    private function matchesSplitVariantDefaults(array $preferredDefaults, array $variantDefaults): bool
    {
        if ($preferredDefaults === [] || $variantDefaults === []) {
            return false;
        }

        foreach ($preferredDefaults as $field => $value) {
            if (! array_key_exists($field, $variantDefaults)) {
                return false;
            }

            if ($this->normalizeSplitComparableValue((string) $field, $variantDefaults[$field]) !== (string) $value) {
                return false;
            }
        }

        return true;
    }

    private function normalizeSplitComparableValue(string $field, mixed $value): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }

        $number = $this->parseSpecNumber($text);
        if ($number === '') {
            return mb_strtolower($text, 'UTF-8');
        }

        if ($field === 'memory') {
            return $this->normalizeMemoryDisplayNumber($number);
        }

        return ltrim($number, '0') !== '' ? ltrim($number, '0') : '0';
    }

    private function normalizeProductNameForSplitComparison(string $name): string
    {
        $normalized = preg_replace('/\s+/u', '', trim($name)) ?? trim($name);

        return mb_strtolower($normalized, 'UTF-8');
    }

    private function parseSplitOptionField(array $option): string
    {
        $field = $this->normalizeSplitConfigField((string) ($option['field'] ?? ''));
        if ($field !== '') {
            return $field;
        }

        $label = strtolower(trim(implode('|', array_filter([
            (string) ($option['name'] ?? ''),
            (string) ($option['option_name'] ?? ''),
            (string) ($option['spec_key'] ?? ''),
            (string) ($option['key'] ?? ''),
        ], fn (string $value) => trim($value) !== ''))));

        if ($label === '') {
            return '';
        }

        if (preg_match('/流量|带宽|系统盘|数据盘|磁盘|硬盘|traffic|flow|bandwidth|bw|disk|ip/u', $label)) {
            return '';
        }

        if (preg_match('/限制|智能|型号|模型|limit|advanced|model/u', $label)) {
            return '';
        }

        if (preg_match('/内存|memory|ram/u', $label)) {
            return 'memory';
        }

        return preg_match('/cpu|vcpu|核心|核数/u', $label) ? 'cpu' : '';
    }

    private function normalizeSplitConfigField(string $field): string
    {
        $normalized = strtolower(trim($field));
        $normalized = str_replace(['-', ' '], '_', $normalized);

        return match ($normalized) {
            'cpu', 'vcpu', 'core', 'cores', 'cpu_core', 'cpu_cores', 'cpu_num', 'cpu_number', 'core_num', 'cores_num' => 'cpu',
            'memory', 'ram', 'mem', 'memory_size', 'mem_size', 'ram_size', 'memory_num', 'ram_num' => 'memory',
            default => '',
        };
    }

    private function normalizeSplitSubItem(array $sub, string $field): ?array
    {
        if ((int) ($sub['hidden'] ?? 0) === 1) {
            return null;
        }

        $label = trim((string) ($sub['option_name'] ?? $sub['version'] ?? $sub['option_name_first'] ?? $sub['name'] ?? ''));
        $value = trim((string) ($sub['option_name_first'] ?? ''));

        if ($value === '') {
            $value = $this->parseSpecNumber($label);
        }

        if ($label === '') {
            $label = $value !== '' ? $this->formatSpecLabel($field, $value) : '';
        }

        if ($value === '' || $label === '') {
            return null;
        }

        return [
            'value' => $value,
            'label' => $this->formatSpecLabel($field, $label),
            'pricing_delta' => $this->normalizeSplitPricingDelta($sub['pricing'] ?? []),
        ];
    }

    private function normalizeSplitPricingDelta(mixed $pricing): array
    {
        if (! is_array($pricing)) {
            return [];
        }

        $result = [];
        foreach ($pricing as $cycle => $amount) {
            if ($amount === null || $amount === '' || ! is_numeric($amount)) {
                continue;
            }

            $result[(string) $cycle] = (float) $amount;
        }

        return $result;
    }

    private function mergePricingDelta(array $current, array $delta): array
    {
        foreach ($delta as $cycle => $amount) {
            $current[(string) $cycle] = (float) ($current[(string) $cycle] ?? 0) + (float) $amount;
        }

        return $current;
    }

    private function applyPricingDelta(array $basePricing, array $delta): array
    {
        $pricing = [];

        foreach ($basePricing as $cycle => $amount) {
            if (! is_numeric($amount)) {
                continue;
            }

            $pricing[(string) $cycle] = number_format(
                max(0, (float) $amount + (float) ($delta[(string) $cycle] ?? 0)),
                2,
                '.',
                ''
            );
        }

        return $pricing;
    }

    private function removeSplitConfigOptions(array $configOptions): array
    {
        return array_values(array_filter($configOptions, function ($option): bool {
            return $this->parseSplitOptionField((array) $option) === '';
        }));
    }

    private function buildSplitVariantConfigOptions(array $configOptions, array $variantDefaults): array
    {
        $normalizedDefaults = [];
        foreach ($variantDefaults as $field => $value) {
            $normalizedField = $this->normalizeSplitConfigField((string) $field);
            $normalizedValue = $this->normalizeSplitComparableValue($normalizedField, $value);
            if ($normalizedField === '' || $normalizedValue === '') {
                continue;
            }

            $normalizedDefaults[$normalizedField] = $normalizedValue;
        }

        return collect($configOptions)
            ->map(function ($option) use ($normalizedDefaults) {
                $option = (array) $option;
                $field = $this->parseSplitOptionField($option);

                if ($field === '') {
                    return $option;
                }

                $selectedValue = $normalizedDefaults[$field] ?? '';
                if ($selectedValue === '') {
                    return null;
                }

                return $this->buildFixedSplitConfigOption($option, $field, $selectedValue);
            })
            ->filter(fn ($option) => is_array($option))
            ->values()
            ->all();
    }

    private function buildFixedSplitConfigOption(array $option, string $field, string $selectedValue): ?array
    {
        $matchedSub = $this->findMatchingSplitSubItem($option, $field, $selectedValue);
        if ($matchedSub === null) {
            return null;
        }

        $fixedOption = $option;
        $fixedOption['hidden'] = 1;
        $fixedOption['required'] = 0;
        $fixedOption['default_value'] = (string) ($matchedSub['option_name_first'] ?? $matchedSub['value'] ?? $selectedValue);
        $fixedOption['parameter'] = $this->buildSingleSplitOptionParameter($matchedSub);
        $fixedOption['sub'] = [$this->normalizeFixedSplitSubItem($matchedSub)];

        if (array_key_exists('sub_items', $fixedOption)) {
            $fixedOption['sub_items'] = [$this->buildFixedSplitSubItemRecord($matchedSub)];
        }

        return $fixedOption;
    }

    private function findMatchingSplitSubItem(array $option, string $field, string $selectedValue): ?array
    {
        foreach ((array) ($option['sub'] ?? []) as $sub) {
            $sub = (array) $sub;
            $candidateValue = $this->normalizeSplitComparableValue(
                $field,
                $sub['option_name_first'] ?? $sub['value'] ?? $sub['id'] ?? $sub['option_name'] ?? null
            );

            if ($candidateValue === $selectedValue) {
                return $sub;
            }
        }

        foreach ((array) ($option['sub_items'] ?? []) as $sub) {
            $sub = (array) $sub;
            $candidateValue = $this->normalizeSplitComparableValue(
                $field,
                $sub['value'] ?? $sub['option_name_first'] ?? $sub['id'] ?? $sub['label'] ?? null
            );

            if ($candidateValue === $selectedValue) {
                return [
                    'id' => $sub['raw_id'] ?? $sub['id'] ?? $sub['value'] ?? $sub['label'] ?? $selectedValue,
                    'option_name' => $sub['label'] ?? $sub['option_name'] ?? $sub['value'] ?? '',
                    'option_name_first' => $sub['value'] ?? $sub['option_name_first'] ?? $selectedValue,
                    'version' => $sub['label'] ?? $sub['version'] ?? '',
                    'pricing' => (array) ($sub['pricing'] ?? []),
                    'sort_order' => $sub['sort_order'] ?? 0,
                    'hidden' => 0,
                ];
            }
        }

        return null;
    }

    private function normalizeFixedSplitSubItem(array $sub): array
    {
        $normalized = $sub;
        $normalized['hidden'] = 0;
        $normalized['pricing'] = $this->zeroConfigPricing((array) ($sub['pricing'] ?? []));

        return $normalized;
    }

    private function buildFixedSplitSubItemRecord(array $sub): array
    {
        return [
            'label' => (string) ($sub['option_name'] ?? $sub['version'] ?? $sub['label'] ?? $sub['option_name_first'] ?? ''),
            'value' => (string) ($sub['option_name_first'] ?? $sub['value'] ?? $sub['id'] ?? ''),
            'pricing' => $this->zeroConfigPricing((array) ($sub['pricing'] ?? [])),
            'sort_order' => (int) ($sub['sort_order'] ?? 0),
            'hidden' => false,
            'raw_id' => $sub['id'] ?? '',
        ];
    }

    private function buildSingleSplitOptionParameter(array $sub): string
    {
        $value = trim((string) ($sub['option_name_first'] ?? $sub['value'] ?? $sub['id'] ?? ''));
        $label = trim((string) ($sub['option_name'] ?? $sub['version'] ?? $sub['label'] ?? $value));

        if ($value === '' && $label === '') {
            return '';
        }

        return $value === '' ? $label : $value.'|'.($label !== '' ? $label : $value);
    }

    private function zeroConfigPricing(array $pricing): array
    {
        $normalized = [];

        foreach ($pricing as $cycle => $amount) {
            if (! is_string($cycle) || $cycle === '') {
                continue;
            }

            $normalized[$cycle] = is_numeric($amount) ? '0.00' : $amount;
        }

        return $normalized;
    }

    private function buildSplitVariantName(string $sourceName, array $labels): string
    {
        $name = trim($sourceName);
        $cpuLabel = isset($labels['cpu']) ? $this->formatSpecLabel('cpu', (string) $labels['cpu']) : null;
        $memoryLabel = isset($labels['memory']) ? $this->formatSpecLabel('memory', (string) $labels['memory']) : null;

        if ($cpuLabel !== null && $memoryLabel !== null) {
            $combined = $cpuLabel.$memoryLabel;
            $pattern = '/\d+\s*[HhCcv]\s*\d+\s*[Gg](?:[Bb])?/u';
            if (preg_match($pattern, $name)) {
                return preg_replace($pattern, $combined, $name, 1) ?? $name;
            }

            return trim($name.' '.$combined);
        }

        if ($memoryLabel !== null) {
            $pattern = '/(\d+)\s*[HhCcv]\s*\d+\s*[Gg](?:[Bb])?/u';
            if (preg_match($pattern, $name)) {
                return preg_replace_callback(
                    $pattern,
                    fn (array $matches) => (string) $matches[1].'H'.$memoryLabel,
                    $name,
                    1
                ) ?? $name;
            }

            return trim($name.' '.$memoryLabel);
        }

        if ($cpuLabel !== null) {
            $pattern = '/\d+\s*[HhCcv](\s*\d+\s*[Gg](?:[Bb])?)/u';
            if (preg_match($pattern, $name)) {
                return preg_replace($pattern, $cpuLabel.'${1}', $name, 1) ?? $name;
            }

            return trim($name.' '.$cpuLabel);
        }

        return $name;
    }

    private function formatSpecLabel(string $field, string $value): string
    {
        $number = $this->parseSpecNumber($value);
        if ($number === '') {
            return strtoupper(trim($value));
        }

        if ($field === 'cpu') {
            return $number.'H';
        }

        $displayNumber = $this->normalizeMemoryDisplayNumber($number);

        return $displayNumber.'G';
    }

    private function normalizeMemoryDisplayNumber(string $number): string
    {
        if (! is_numeric($number)) {
            return $number;
        }

        $value = (float) $number;
        if ($value >= 1024 && fmod($value, 1024.0) === 0.0) {
            $value = $value / 1024;
        }

        return fmod($value, 1.0) === 0.0
            ? (string) (int) $value
            : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function parseSpecNumber(string $value): string
    {
        if (preg_match('/\d+(?:\.\d+)?/', $value, $matches)) {
            return (string) $matches[0];
        }

        return '';
    }

    private function transformProductOwnerItem(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'display_name' => $user->display_name,
            'nickname' => $user->nickname,
            'email' => $user->email,
            'phone' => $user->phone,
            'status' => (int) $user->status,
            'status_label' => (int) $user->status === 1 ? '正常' : '已禁用',
            'product_services_count' => (int) ($user->product_services_count ?? 0),
            'active_product_services_count' => (int) ($user->active_product_services_count ?? 0),
            'latest_service_created_at' => $this->formatDateTimeValue($user->latest_product_service_created_at ?? null),
            'latest_service_expires_at' => $this->formatDateTimeValue($user->latest_product_service_expires_at ?? null),
            'created_at' => $user->created_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function resolveProductScopeIds(int $thirdProductGroupId): array
    {
        if ($thirdProductGroupId <= 0) {
            return [];
        }

        return Product::query()
            ->inCurrentProductGroup($thirdProductGroupId)
            ->orderBy('sort_order')
            ->orderByDesc('status')
            ->orderByDesc('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function resequenceProductIds(array $productIds): void
    {
        if ($productIds === []) {
            return;
        }

        $bindings = [];
        $caseSql = collect(array_values($productIds))
            ->map(function (int $productId, int $index) use (&$bindings) {
                $bindings[] = $productId;
                $bindings[] = $index + 1;

                return 'WHEN ? THEN ?';
            })
            ->implode(' ');
        $productPlaceholders = implode(',', array_fill(0, count($productIds), '?'));
        $bindings[] = now();
        array_push($bindings, ...array_values($productIds));

        DB::statement(
            "UPDATE products SET sort_order = CASE id {$caseSql} END, updated_at = ? WHERE id IN ({$productPlaceholders})",
            $bindings
        );
    }

    private function buildBatchCategoryResult(int $selectedCount, int $updatedCount, array $targetHierarchy): array
    {
        return [
            'selected_count' => $selectedCount,
            'updated_count' => $updatedCount,
            'target_effective_product_group_id' => $targetHierarchy['effective_product_group_id'],
            'target_effective_product_group_level' => $targetHierarchy['effective_product_group_level'],
            'target_first_product_group_id' => (int) $targetHierarchy['first_product_group_id'],
            'target_second_product_group_id' => (int) $targetHierarchy['second_product_group_id'],
            'target_third_product_group_id' => $targetHierarchy['third_product_group_id'],
            'target_effective_product_group_name' => (string) $targetHierarchy['effective_product_group_name'],
            'target_effective_product_group_full_name' => (string) $targetHierarchy['full_name'],
        ];
    }

    private function prepareProductPayload(array $data): array
    {
        $targetHierarchy = $this->resolveTargetHierarchy($data);
        $productTypeCode = (string) $targetHierarchy['service_type_code'];

        $upstreamBinding = is_array($data['upstream_binding'] ?? null) ? $data['upstream_binding'] : [];
        $supplierId = $this->normalizeNullableInt($upstreamBinding['supplier_id'] ?? null);
        $upstreamProductId = $this->normalizeNullableString(
            $upstreamBinding['upstream_product_id'] ?? null
        );
        $supplier = null;

        if ($upstreamProductId !== null && $supplierId === null) {
            throw new BusinessException('选择供应商商品前请先选择供应商');
        }

        if ($supplierId !== null) {
            $supplier = Supplier::query()->enabled()->find($supplierId);
            throw_if(! $supplier, new BusinessException('供应商接口不存在或已停用'));
            throw_if(
                app(PluginBindingResolver::class)->providerKeyForSupplier($supplier) === null,
                new BusinessException('供应商未配置插件绑定，无法绑定上游商品')
            );
        }

        if ($supplierId === null) {
            $upstreamProductId = null;
        }

        $managed = $supplier instanceof Supplier && app(ProviderResolver::class)->resolveForSupplier($supplier)->supports(ProvidesManagedProductImport::class);
        $pricing = $this->normalizePricing($data['pricing'] ?? [], expandMonthly: ! $managed);
        throw_if($pricing === [], new BusinessException('请至少配置一个计费周期价格'));

        $derivedDisplayName = $this->deriveInternalProductName($data);
        $customDisplayName = $this->resolveSubmittedCustomDisplayName($data, $derivedDisplayName);

        $discountGroupId = null;
        if (array_key_exists('product_discount_group_id', $data)) {
            $discountGroupId = $this->normalizeNullableInt($data['product_discount_group_id'] ?? null);
            if ($discountGroupId !== null) {
                throw_unless(
                    ProductDiscountGroup::query()->whereKey($discountGroupId)->exists(),
                    new BusinessException('商品折扣分组不存在')
                );
            }
        }

        return [
            'base' => [
                'name' => $derivedDisplayName,
                // 只有提交里真的带了名称才动 custom_display_name：部分更新（只改
                // 控制台面板这类）的请求不带该字段，resolveSubmittedCustomDisplayName
                // 返回 null 时写 null 会把用户起的名清掉，显示名退化成「未配置规格 #ID」。
                // 与下方 description 的处理同源：不携带就不动这一列。
                ...($customDisplayName !== null
                    ? ['custom_display_name' => $customDisplayName]
                    : []),
                'product_type' => $productTypeCode,
                'console_template' => $this->normalizeConsoleTemplate($data['console_template'] ?? null),
                ...$this->hierarchyProductPayload($targetHierarchy),
                ...(array_key_exists('product_discount_group_id', $data)
                    ? ['product_discount_group_id' => $discountGroupId]
                    : []),
                ...(array_key_exists('cpu_model', $data)
                    ? ['cpu_model' => $this->normalizeNullableString($data['cpu_model'] ?? null)]
                    : []),
                ...(array_key_exists('cpu_turbo', $data)
                    ? ['cpu_turbo' => $this->normalizeNullableString($data['cpu_turbo'] ?? null)]
                    : []),
                'remark' => $this->normalizeNullableString($data['remark'] ?? null),
                // 落库即消毒：前台直接 v-html 渲染这一列，存什么就该是什么。
                //
                // 只有提交里真的带了 description 才动这一列。此前是
                // sanitize($data['description'] ?? null)，任何一个不携带该字段的保存
                // （前端详情接口异常导致表单里是空串、批量/脚本按最小字段集改商品）
                // 都会把已编辑好的描述写成空串，前台卡片随之退回 remark 里的旧上游
                // 描述——现象就是「同步过、保存一下又变回老的」。
                ...(array_key_exists('description', $data)
                    ? ['description' => app(ProductDescriptionService::class)->sanitize($data['description'] ?? null)]
                    : []),
                'pricing' => $pricing,
                'setup_fee' => max((float) ($data['setup_fee'] ?? 0), 0),
                // 每周期独立初装费（对齐魔方定价表）：只归一传入的周期键；
                // 「未传即不动」由 updateProduct 的保留名单机制处理。
                'setup_fees' => $this->normalizeSetupFees($data['setup_fees'] ?? null),
                'config_options' => $this->normalizeConfigOptions($data['config_options'] ?? []),
                'purchase_requires' => $this->normalizePurchaseRequires($data['purchase_requires'] ?? []),
                'stock' => (int) ($data['stock'] ?? -1),
                // 允许一次购买多件（对齐魔方 allow_qty）：默认关闭
                'allow_qty' => (bool) ($data['allow_qty'] ?? false),
                // 付款类型：normalize 未知名回落 recurring
                'pay_type' => ProductPayType::normalize($data['pay_type'] ?? null),
                // 商品级推介佣金率：null = 跟随等级；>0 覆盖（0/负值归一为 null）
                'referral_reward_rate' => $this->normalizeReferralRewardRate($data['referral_reward_rate'] ?? null),
                'status' => (int) (($data['status'] ?? 1) ? 1 : 0),
                'sort_order' => max((int) ($data['sort_order'] ?? 0), 0),
                'auto_setup' => ProductAutoSetup::autoProvisionsAfterPayment((int) ($data['auto_setup'] ?? 0))
                ? ProductAutoSetup::AFTER_PAYMENT
                : (in_array((int) ($data['auto_setup'] ?? 0), ProductAutoSetup::values(), true)
                    ? (int) ($data['auto_setup'] ?? 0)
                    : ProductAutoSetup::MANUAL),
                // 试用四列保持「未传即不动」：updateProduct 会把原值回填进 $data，
                // 新建时则走这里的默认值（不提供试用）。
                ...(array_key_exists('trial_enabled', $data)
                    ? ['trial_enabled' => ! empty($data['trial_enabled']) ? 1 : 0]
                    : ['trial_enabled' => 0]),
                ...(array_key_exists('trial_days', $data)
                    ? ['trial_days' => max((int) $data['trial_days'], 0)]
                    : ['trial_days' => 0]),
                ...(array_key_exists('trial_price', $data)
                    ? ['trial_price' => max((float) $data['trial_price'], 0)]
                    : ['trial_price' => 0]),
                ...(array_key_exists('trial_once_per_user', $data)
                    ? ['trial_once_per_user' => ! empty($data['trial_once_per_user']) ? 1 : 0]
                    : ['trial_once_per_user' => 1]),
                // 试用资格四列：未传即不动（update 会回填原值），新建时走默认
                ...(array_key_exists('trial_cycle_type', $data)
                    ? ['trial_cycle_type' => in_array($data['trial_cycle_type'], ['day', 'hour'], true) ? $data['trial_cycle_type'] : 'day']
                    : ['trial_cycle_type' => 'day']),
                ...(array_key_exists('trial_max_per_user', $data)
                    ? ['trial_max_per_user' => (int) $data['trial_max_per_user']]
                    : ['trial_max_per_user' => 1]),
                ...(array_key_exists('trial_num_rule', $data)
                    ? ['trial_num_rule' => ! empty($data['trial_num_rule']) ? 1 : 0]
                    : ['trial_num_rule' => 0]),
                ...(array_key_exists('trial_conditions', $data)
                    ? ['trial_conditions' => array_values(array_intersect(['email', 'phone', 'wechat', 'realname'], (array) $data['trial_conditions']))]
                    : ['trial_conditions' => null]),
            ],
            'category' => $targetHierarchy,
            'pricing' => $pricing,
            'config_options' => $this->normalizeConfigOptions($data['config_options'] ?? []),
            'purchase_requires' => $this->normalizePurchaseRequires($data['purchase_requires'] ?? []),
            'binding_supplier' => $supplier,
            'upstream_product_id' => $upstreamProductId,
        ];
    }

    private function normalizeConsoleTemplate(mixed $value): string
    {
        return Product::normalizeConsoleTemplate($value);
    }

    private function deriveInternalProductName(array $data): string
    {
        $purchaseRequires = $this->normalizePurchaseRequires($data['purchase_requires'] ?? []);
        $upstreamDefaults = is_array($purchaseRequires['upstream_default_config'] ?? null)
            ? $purchaseRequires['upstream_default_config']
            : [];
        $configOptions = $this->normalizeConfigOptions($data['config_options'] ?? []);
        $temporaryProduct = new Product([
            'id' => (int) ($data['id'] ?? 0),
            'purchase_requires' => $purchaseRequires,
            'config_options' => $configOptions,
        ]);
        $resolved = $this->resolveProductDisplayNameResolver()->resolveForProduct($temporaryProduct, $upstreamDefaults);

        foreach ([
            $resolved['product_spec_display'] ?? '',
        ] as $candidate) {
            $normalized = trim((string) $candidate);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return '未配置规格 #'.(int) ($data['id'] ?? 0);
    }

    private function resolveSubmittedCustomDisplayName(array $data, string $derivedDisplayName): ?string
    {
        $rawValue = null;

        if (array_key_exists('custom_display_name', $data)) {
            $rawValue = $data['custom_display_name'];
        } elseif (array_key_exists('display_name', $data)) {
            $rawValue = $data['display_name'];
        } elseif (array_key_exists('name', $data)) {
            $rawValue = $data['name'];
        }

        $customDisplayName = $this->normalizeNullableString($rawValue);
        if ($customDisplayName === null) {
            return null;
        }

        return $customDisplayName === trim($derivedDisplayName) ? null : $customDisplayName;
    }

    private function resolveTargetHierarchy(array $data): array
    {
        $firstId = $this->normalizeNullableInt($data['first_product_group_id'] ?? null);
        $secondId = $this->normalizeNullableInt($data['second_product_group_id'] ?? null);
        $thirdId = $this->normalizeNullableInt($data['third_product_group_id'] ?? null);
        $thirdGroup = null;

        if ($thirdId !== null) {
            $thirdGroup = ThirdProductGroup::query()
                ->with(['secondProductGroup.firstProductGroup'])
                ->find($thirdId);
            throw_if(! $thirdGroup, new BusinessException('三级分组不存在'));

            $resolvedSecond = $thirdGroup->secondProductGroup;
            throw_if(! $resolvedSecond instanceof SecondProductGroup, new BusinessException('三级分组缺少二级归属'));
            throw_if(
                $secondId !== null && $secondId !== (int) $resolvedSecond->id,
                new BusinessException('二级分组与三级分组不匹配')
            );
            $secondGroup = $resolvedSecond;
        } else {
            throw new BusinessException('商品必须挂载到三级分组下');
        }

        $firstGroup = $secondGroup->firstProductGroup;
        throw_if(! $firstGroup instanceof FirstProductGroup, new BusinessException('二级分组缺少一级归属'));
        throw_if(
            $firstId !== null && $firstId !== (int) $firstGroup->id,
            new BusinessException('一级分组与二级分组不匹配')
        );

        $serviceTypeCode = ProductType::businessValueForFirstGroup(
            $firstGroup,
            $data['product_type'] ?? $data['type'] ?? $data['service_type_code'] ?? null
        );

        $thirdName = (string) $thirdGroup->name;
        $secondName = (string) $secondGroup->name;

        return [
            'first_product_group_id' => (int) $firstGroup->id,
            'first_product_group_code' => (string) $firstGroup->code,
            'first_product_group_name' => (string) $firstGroup->name,
            'second_product_group_id' => (int) $secondGroup->id,
            'second_product_group_name' => $secondName,
            'third_product_group_id' => (int) $thirdGroup->id,
            'third_product_group_name' => $thirdName,
            'effective_product_group_id' => (int) $thirdGroup->id,
            'effective_product_group_level' => 3,
            'effective_product_group_name' => $thirdName,
            'full_name' => implode(' / ', array_values(array_filter([
                (string) $firstGroup->name,
                $secondName,
                $thirdName,
            ], fn (?string $value): bool => $value !== null && $value !== ''))),
            'service_type_code' => $serviceTypeCode,
        ];
    }

    private function hierarchyProductPayload(array $targetHierarchy): array
    {
        $serviceTypeCode = (string) $targetHierarchy['service_type_code'];

        return [
            'product_type' => $serviceTypeCode,
            'product_group_id' => (int) $targetHierarchy['effective_product_group_id'],
            'service_type_code' => $serviceTypeCode,
        ];
    }

    private function productMatchesHierarchy(Product $product, array $targetHierarchy): bool
    {
        return (int) ($product->product_group_id ?? 0) === (int) $targetHierarchy['effective_product_group_id'];
    }

    private function loadProductSnapshot(Product $product): Product
    {
        return $product->refresh()->load([
            'productGroup.secondProductGroup.firstProductGroup',
            'upstreamBindings.supplierPluginBinding.supplier',
        ]);
    }

    private function formatDateTimeValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 每周期独立初装费归一（对齐魔方定价表「每周期两个数」）。
     * 只认 BillingCycle 周期键，数值取 max(0, x)；全空返回 null（不写键，
     * 该周期回落全局 setup_fee 列）。
     */
    private function normalizeSetupFees(mixed $fees): ?array
    {
        if (! is_array($fees)) {
            return null;
        }

        $normalized = [];
        foreach ($fees as $cycle => $value) {
            $cycle = trim((string) $cycle);
            if ($cycle === '' || ! is_numeric($value)) {
                continue;
            }

            $normalized[$cycle] = number_format(max((float) $value, 0), 2, '.', '');
        }

        return $normalized !== [] ? $normalized : null;
    }

    /**
     * 商品级推介佣金率归一：null/空串/非正数/超过 100 一律 null（跟随等级），
     * 其余保留两位小数。
     */
    private function normalizeReferralRewardRate(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $rate = round((float) $value, 2);

        return $rate > 0 && $rate <= 100 ? number_format($rate, 2, '.', '') : null;
    }

    private function normalizePurchaseRequires(mixed $requires): array
    {
        if (! is_array($requires)) {
            return [];
        }

        $normalized = array_filter([
            'require_verification' => isset($requires['require_verification']) ? (bool) $requires['require_verification'] : null,
            'require_phone' => isset($requires['require_phone']) ? (bool) $requires['require_phone'] : null,
        ], fn ($v) => $v !== null && $v !== false);

        $provisionHostnameRule = $this->normalizeProvisionHostnameRule($requires['provision_hostname'] ?? []);
        if ($provisionHostnameRule !== null) {
            $normalized['provision_hostname'] = $provisionHostnameRule;
        }

        // 单账户持有上限（对齐魔方 clientscount / clientscount_rule）：
        // 值 >0 才写键（省略即不限），计数规则只在限量生效时随键保存。
        $maxPerUser = isset($requires['max_per_user']) && is_numeric($requires['max_per_user'])
            ? (int) $requires['max_per_user']
            : 0;
        if ($maxPerUser > 0) {
            $normalized['max_per_user'] = $maxPerUser;
            $rule = trim((string) ($requires['max_per_user_rule'] ?? 'active'));
            $normalized['max_per_user_rule'] = $rule === 'any' ? 'any' : 'active';
        }

        // 密码生成规则（对齐魔方 password_rule_*）：开关关闭或没选任何字符集时
        // 不写键，开通阶段沿用系统默认口令，避免半配置状态产生「看似生效实则没有」。
        $passwordRule = $this->normalizeProvisionPasswordRule($requires['provision_credential_rule'] ?? []);
        if ($passwordRule !== null) {
            $normalized['provision_credential_rule'] = $passwordRule;
        }

        // 主机名允许字符集（对齐魔方 host_rule_upper/lower/num）：至少选一类才写键，
        // 全空表示跟随系统字符池。
        $charsetRule = $this->normalizeProvisionHostnameCharset($requires['provision_hostname_charset'] ?? []);
        if ($charsetRule !== null) {
            $normalized['provision_hostname_charset'] = $charsetRule;
        }

        return $normalized;
    }

    /**
     * 商品级密码规则规范化：长度 6-20（魔方 password_rule_len_num 口径），
     * 大写/小写/数字/特殊字符至少选一类。开关关闭或未选字符集返回 null
     * （不写键），开通时走系统默认口令。
     */
    private function normalizeProvisionPasswordRule(mixed $rule): ?array
    {
        if (! is_array($rule) || empty($rule['enabled'])) {
            return null;
        }

        $length = isset($rule['length']) && is_numeric($rule['length'])
            ? (int) $rule['length']
            : 13;
        $length = max(6, min(20, $length));

        $charset = [
            'uppercase' => (bool) ($rule['uppercase'] ?? false),
            'lowercase' => (bool) ($rule['lowercase'] ?? false),
            'digits' => (bool) ($rule['digits'] ?? false),
            'special' => (bool) ($rule['special'] ?? false),
        ];

        if (! in_array(true, $charset, true)) {
            return null;
        }

        return ['length' => $length] + $charset;
    }

    /**
     * 主机名允许字符集规范化：大写/小写/数字至少选一类，否则返回 null
     * （不写键，生成阶段沿用系统字符池）。
     */
    private function normalizeProvisionHostnameCharset(mixed $rule): ?array
    {
        if (! is_array($rule)) {
            return null;
        }

        $charset = [
            'uppercase' => (bool) ($rule['uppercase'] ?? false),
            'lowercase' => (bool) ($rule['lowercase'] ?? false),
            'digits' => (bool) ($rule['digits'] ?? false),
        ];

        if (! in_array(true, $charset, true)) {
            return null;
        }

        return $charset;
    }

    private function normalizeProvisionHostnameRule(mixed $rule): ?array
    {
        if (! is_array($rule)) {
            return null;
        }

        $mode = trim((string) ($rule['mode'] ?? ProductProvisionHostname::MODE_SYSTEM));
        if (! in_array($mode, ProductProvisionHostname::modes(), true)) {
            $mode = ProductProvisionHostname::MODE_SYSTEM;
        }

        if ($mode === ProductProvisionHostname::MODE_SYSTEM) {
            return null;
        }

        $rawValue = trim((string) ($rule['value'] ?? ''));
        $rawLength = isset($rule['length']) && is_numeric($rule['length'])
            ? (int) $rule['length']
            : 12;

        if ($mode === ProductProvisionHostname::MODE_FIXED) {
            $value = $this->settingService->normalizeHostname($rawValue, true);
            throw_if($value === '', new BusinessException('固定主机名不能为空'));

            return [
                'mode' => ProductProvisionHostname::MODE_FIXED,
                'value' => $value,
                'length' => $this->clampHostnameRuleLength($rawLength, $value),
            ];
        }

        $prefix = $this->settingService->sanitizeHostnamePrefix($rawValue);
        throw_if($prefix === '', new BusinessException('主机名前缀不能为空，且只能包含字母'));

        return [
            'mode' => ProductProvisionHostname::MODE_PREFIX,
            'value' => $prefix,
            'length' => $this->clampHostnameRuleLength($rawLength, $prefix),
        ];
    }

    /**
     * 商品级主机名长度收口。
     *
     * 商品规则里的 length 是「前缀 + 随机位」的总长度，最终仍要服从系统上限
     * （MySQL 用户名 16 位）。这里在写入时就钳住，避免管理端填了 30 之后
     * 每次都靠开通阶段再截断——那种「配置看起来生效、实际被悄悄改掉」更难排查。
     */
    private function clampHostnameRuleLength(int $rawLength, string $prefix): int
    {
        $maxLength = (int) ($this->settingService->getProvisionHostnameConfig()['max_length']
            ?? ProductProvisionHostname::DEFAULT_MAX_LENGTH);
        $length = max(ProductProvisionHostname::MIN_LENGTH, min(ProductProvisionHostname::MAX_LENGTH_CEILING, $rawLength));

        return max(min($length, $maxLength), min(mb_strlen($prefix), $maxLength));
    }

    private function resolveProductDisplayNameResolver(): ProductDisplayNameResolver
    {
        return $this->productDisplayNameResolver ?? new ProductDisplayNameResolver;
    }

    private function upstreamBindingWriter(): UpstreamBindingWriter
    {
        return $this->upstreamBindingWriter ??= app(UpstreamBindingWriter::class);
    }
}
