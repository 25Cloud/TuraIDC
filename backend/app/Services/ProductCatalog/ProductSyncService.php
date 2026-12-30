<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\RunHeartbeatTaskJob;
use App\Models\FirstProductGroup;
use App\Models\Order;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\Supplier;
use App\Models\ThirdProductGroup;
use App\Services\Automation\Heartbeat\HeartbeatTaskRegistry;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\ProductCatalog\Concerns\HandlesProductCatalogHelpers;
use App\Services\Upstream\Contracts\ProvidesConsoleCatalog;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\ProviderResolver;
use App\Support\ProductGroupHierarchyFields;
use App\Support\TextSanitizer;
use App\Support\UpstreamStockCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProductSyncService
{
    use HandlesProductCatalogHelpers;

    private const IMPORT_PRICING_MONTHS = BillingCycle::RENEWABLE_MONTHS;

    /** 上游商品库存同步（核心心跳任务，见 CoreScheduledTaskProvider） */
    private const STOCK_SYNC_TASK_KEY = 'supplier-product-stock-sync';

    /** 派发来源标记：只进运行日志，用来区分「心跳触发」与「浏览路径兜底触发」 */
    private const STOCK_REFRESH_JOB_SOURCE = 'stock_cache_stale';

    /**
     * 上游售罄覆盖窗口：开通/升级被上游以「库存不足」拒绝后写入，
     * 期间该上游商品的库存读取一律按 0 处理。上游补货无法被主动感知
     * （qty 是展示口径、不可信），依赖 TTL 自然过期恢复与真实库存的一致窗口。
     */
    private const UPSTREAM_STOCK_SHORTAGE_TTL_SECONDS = 86400;

    /** 上游商品配置定时同步整体时间预算（秒），需小于任务超时 3600s。 */
    private const UPSTREAM_SYNC_DEADLINE_SECONDS = 2700;

    /** 单个供应商拉取配置的时间预算（秒），防止单个慢供应商拖垮整批。 */
    private const UPSTREAM_SUPPLIER_BUDGET_SECONDS = 240;

    private readonly ProductGroupHierarchyService $hierarchyService;

    /** `products.stock_synced_at` 列存在性缓存，避免逐商品重复查元数据 */
    private ?bool $hasStockSyncedAtColumn = null;

    /** 上游库存三层缓存（新鲜 / 陈旧 / 失败退避），键与 TTL 见 App\Support\UpstreamStockCache */
    private ?UpstreamStockCache $upstreamStockCache = null;

    public function __construct(
        private readonly ProviderResolver $providerResolver,
        ?ProductGroupHierarchyService $hierarchyService = null,
        private readonly ?ProductDisplayNameResolver $productDisplayNameResolver = null,
        private ?UpstreamBindingWriter $upstreamBindingWriter = null,
        private ?PluginBindingResolver $bindingResolver = null,
        private ?ProductStartingPriceResolver $startingPriceResolver = null,
    ) {
        $this->hierarchyService = $hierarchyService ?? app(ProductGroupHierarchyService::class);
    }

    /** 每人试用台数的业务上限，与管理端 StoreProductRequest 的 max:1000 对齐 */
    public const TRIAL_MAX_PER_USER_CAP = 1000;

    public function batchSyncProducts(array $data): array
    {
        $productIds = collect($data['product_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        throw_if($productIds->isEmpty(), new BusinessException('请至少选择一个商品'));

        $syncPricing = (int) ($data['sync_pricing'] ?? 0) === 1;
        $syncConfigOptions = (int) ($data['sync_config_options'] ?? 0) === 1;
        $syncConfigPricing = (int) ($data['sync_config_pricing'] ?? 0) === 1;
        // 试用独立开关（默认开，与弹窗默认全选一致）：试用价/时长/资格随上游
        // catalog 的 ontrial_* 一起更新，上游关了本地不再白送
        $syncTrial = (int) ($data['sync_trial'] ?? 1) === 1;

        throw_if(
            ! $syncPricing && ! $syncConfigOptions && ! $syncConfigPricing && ! $syncTrial,
            new BusinessException('请至少选择一个同步项')
        );

        $products = Product::query()
            ->with(['productGroup.secondProductGroup.firstProductGroup', 'supplier'])
            ->whereIn('id', $productIds->all())
            ->get()
            ->keyBy(fn (Product $product) => (int) $product->id);

        $items = [];
        $validProductsBySupplier = [];

        foreach ($productIds as $productId) {
            $product = $products->get($productId);

            if (! $product instanceof Product) {
                $items[] = $this->buildBatchSyncSkippedItem($productId, null, '商品不存在或已删除');

                continue;
            }

            $supplier = $this->resolveProductSupplier($product);

            if (! $supplier instanceof Supplier) {
                $items[] = $this->buildBatchSyncSkippedItem($productId, $product, '商品未绑定供应商');

                continue;
            }

            if ($this->resolveProductUpstreamProductId($product) <= 0) {
                $items[] = $this->buildBatchSyncSkippedItem($productId, $product, '商品未绑定上游商品');

                continue;
            }

            if (! $this->providerResolver->resolveForSupplier($supplier)->supports(ProvidesConsoleCatalog::class)) {
                $items[] = $this->buildBatchSyncSkippedItem($productId, $product, '当前供应商暂不支持批量同步');

                continue;
            }

            $validProductsBySupplier[(int) $supplier->id][] = $product;
        }

        foreach ($validProductsBySupplier as $supplierProducts) {
            $supplier = $this->resolveProductSupplier($supplierProducts[0]);

            if (! $supplier instanceof Supplier) {
                continue;
            }

            try {
                $catalogProducts = [];
                $remoteConfigOptions = [];
                $catalogCapability = $this->resolveCatalogCapability($supplier);

                if ($syncPricing || $syncTrial) {
                    $catalog = $catalogCapability->getProductCatalog($supplier);
                    $catalogProducts = $catalog['products'] ?? [];

                    $selectedIds = collect($supplierProducts)
                        ->map(fn (Product $product) => $this->resolveProductUpstreamProductId($product))
                        ->filter(fn (int $supplierProductId) => $supplierProductId > 0)
                        ->values()
                        ->all();

                    // ZJMF 等上游的列表接口不返回价格，价格要按选中的商品单独补充；
                    // 少了这一步，buildImportedPricing() 会因「上游商品缺少可导入价格」
                    // 把整批同步全部跳过（对接重上架后的供应商时实测）。
                    if ($syncPricing && method_exists($catalogCapability, 'hydrateSelectedPricing') && $selectedIds !== []) {
                        $catalogProducts = $catalogCapability->hydrateSelectedPricing(
                            $supplier,
                            $catalogProducts,
                            $selectedIds,
                        );
                    }

                    // 试用同理：/cart/all 不含 ontrial，需要逐商品从 get_product_config 补充
                    if ($syncTrial && method_exists($catalogCapability, 'hydrateSelectedTrial') && $selectedIds !== []) {
                        $catalogProducts = $catalogCapability->hydrateSelectedTrial(
                            $supplier,
                            $catalogProducts,
                            $selectedIds,
                        );
                    }

                    $catalogProducts = collect($catalogProducts)
                        ->filter(fn ($item) => is_array($item) && (int) ($item['id'] ?? 0) > 0)
                        ->keyBy(fn (array $item) => (int) ($item['id'] ?? 0))
                        ->all();
                }

                if ($syncConfigOptions || $syncConfigPricing) {
                    $remoteConfigOptions = $this->prefetchImportedConfigOptions(
                        $supplier,
                        collect($supplierProducts)
                            ->map(fn (Product $product) => $this->resolveProductUpstreamProductId($product))
                            ->filter(fn (int $supplierProductId) => $supplierProductId > 0)
                            ->values()
                            ->all()
                    );
                }

                foreach ($supplierProducts as $product) {
                    $syncResult = $this->syncSingleSupplierProduct(
                        $product,
                        $catalogProducts,
                        $remoteConfigOptions,
                        $syncPricing,
                        $syncConfigOptions,
                        $syncConfigPricing,
                        $syncTrial
                    );

                    $items[] = array_merge($syncResult, [
                        'product_id' => (int) $product->id,
                        'product_name' => (string) $product->name,
                        'supplier_id' => (int) $supplier->id,
                        'supplier_name' => (string) ($supplier->name ?? ''),
                    ]);
                }
            } catch (\Throwable $exception) {
                Log::warning('[商品批量同步] 供应商同步失败', [
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);

                foreach ($supplierProducts as $product) {
                    $items[] = $this->buildBatchSyncSkippedItem(
                        (int) $product->id,
                        $product,
                        '供应商同步失败：'.$exception->getMessage()
                    );
                }
            }
        }

        $syncedCount = collect($items)->where('status', 'synced')->count();
        $skippedCount = collect($items)->where('status', 'skipped')->count();

        if ($syncedCount > 0) {
            $this->forgetSiteCatalogCache();
        }

        return [
            'requested_count' => $productIds->count(),
            'synced_count' => $syncedCount,
            'skipped_count' => $skippedCount,
            'sync_pricing' => $syncPricing,
            'sync_config_options' => $syncConfigOptions,
            'sync_config_pricing' => $syncConfigPricing,
            'items' => $items,
        ];
    }

    /**
     * 归一前端传来的分组载荷。
     *
     * 载荷来自 HTTP，字段可能缺失或类型不保证，这里只保留「有名字且至少一个有效商品」的分组。
     *
     * @return list<array{group_name:string, product_ids:list<int>}>
     */
    private function normalizeBulkConnectGroups(mixed $groups): array
    {
        if (! is_array($groups)) {
            return [];
        }

        $normalized = [];
        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            $name = trim((string) ($group['group_name'] ?? ''));
            $ids = [];
            foreach ((array) ($group['product_ids'] ?? []) as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }

            $productIds = array_values($ids);
            if ($name === '' || $productIds === []) {
                continue;
            }

            $normalized[] = ['group_name' => $name, 'product_ids' => $productIds];
        }

        return $normalized;
    }

    /**
     * 按上游分组批量对接：每个分组各自建/找一个同名二级分类，组内商品进该分类下的默认三级。
     *
     * 复用单组导入的全部逻辑（定价、配置项、上游绑定、跳过原因），只是把「导入位置」
     * 从「用户手选的一个分类」换成「按分组名逐个解析」，因此对接前不必先在后台建分类。
     *
     * @param  list<array{group_name:string, product_ids:list<int>}>  $groups
     */
    private function bulkConnectByGroups(Supplier $supplier, array $data, string $firstGroupCode, array $groups): array
    {
        $importedProducts = [];
        $skippedItems = [];
        $createdCount = 0;
        $updatedCount = 0;
        $selectedCount = 0;

        // 同一个商品可能被勾在多个分组下（上游数据不保证互斥），只导入第一次出现的分组
        $handledProductIds = [];

        foreach ($groups as $group) {
            $productIds = array_values(array_filter(
                $group['product_ids'],
                static function (int $id) use (&$handledProductIds): bool {
                    if (isset($handledProductIds[$id])) {
                        return false;
                    }
                    $handledProductIds[$id] = true;

                    return true;
                }
            ));

            if ($productIds === []) {
                continue;
            }

            $selectedCount += count($productIds);

            try {
                $result = $this->bulkConnectSupplierProducts($supplier, array_merge($data, [
                    'groups' => null,
                    'product_ids' => $productIds,
                    // 分组名即目标二级分类名；三级先留空，由内部走「默认分类」
                    'second_product_group_id' => 0,
                    'second_product_group_name' => $group['group_name'],
                    'third_product_group_id' => 0,
                    'third_product_group_name' => null,
                ]));
            } catch (\Throwable $exception) {
                // 单个分组失败不该让整批停下：把该组商品记为跳过并写明原因
                Log::warning('[商品批量对接] 分组导入失败', [
                    'supplier_id' => (int) $supplier->id,
                    'group_name' => $group['group_name'],
                    'product_ids' => $productIds,
                    'message' => $exception->getMessage(),
                ]);

                foreach ($productIds as $productId) {
                    $skippedItems[] = $this->buildBulkConnectSkippedItem(
                        $productId,
                        null,
                        '分组「'.$group['group_name'].'」导入失败：'.$exception->getMessage()
                    );
                }

                continue;
            }

            $createdCount += (int) ($result['created_count'] ?? 0);
            $updatedCount += (int) ($result['updated_count'] ?? 0);

            foreach ((array) ($result['imported_products'] ?? []) as $item) {
                if (is_array($item)) {
                    $importedProducts[] = $item;
                }
            }

            foreach ((array) ($result['skipped_items'] ?? []) as $item) {
                if (is_array($item)) {
                    $skippedItems[] = $item;
                }
            }
        }

        if (($createdCount + $updatedCount) > 0) {
            $this->forgetSiteCatalogCache();
        }

        return [
            'selected_count' => $selectedCount,
            'created_count' => $createdCount,
            'updated_count' => $updatedCount,
            'skipped_count' => count($skippedItems),
            'imported_products' => $importedProducts,
            'skipped_items' => $skippedItems,
            'mode' => 'by_upstream_group',
        ];
    }

    public function bulkConnectSupplierProducts(Supplier $supplier, array $data): array
    {
        $firstGroupCode = trim((string) ($data['first_product_group_code'] ?? ''));
        throw_if($firstGroupCode === '', new BusinessException('请选择所属一级分组'));

        // 分组模式：groups 非空时，每个上游分组各自建/找同名二级分类后再导入。
        // 走同一个入口而不是另加公开方法，插件侧只认 request_action 一个动作。
        $groups = $this->normalizeBulkConnectGroups($data['groups'] ?? null);
        if ($groups !== []) {
            return $this->bulkConnectByGroups($supplier, $data, $firstGroupCode, $groups);
        }

        $supplierProductIds = collect($data['product_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        throw_if($supplierProductIds->isEmpty(), new BusinessException('请选择至少一个上游商品'));

        $catalogCapability = $this->resolveCatalogCapability($supplier);
        $managedImport = $catalogCapability instanceof ProvidesManagedProductImport;
        $catalog = $catalogCapability->getProductCatalog($supplier);
        $catalogProducts = collect($catalog['products'] ?? [])
            ->filter(fn ($item) => is_array($item) && (int) ($item['id'] ?? 0) > 0)
            ->keyBy(fn (array $item) => (int) ($item['id'] ?? 0));

        // ZJMF 等上游的列表接口不返回价格，价格需要按选中的商品单独补充，
        // 避免批量对接时因缺少可导入价格而全部跳过。
        if (method_exists($catalogCapability, 'hydrateSelectedPricing')) {
            $catalog['products'] = $catalogCapability->hydrateSelectedPricing(
                $supplier,
                $catalog['products'] ?? [],
                $supplierProductIds->all(),
            );
            $catalogProducts = collect($catalog['products'] ?? [])
                ->filter(fn ($item) => is_array($item) && (int) ($item['id'] ?? 0) > 0)
                ->keyBy(fn (array $item) => (int) ($item['id'] ?? 0));
        }

        // 试用随导入落库：/cart/all 不含 ontrial，与价格一样逐商品补充
        if (method_exists($catalogCapability, 'hydrateSelectedTrial')) {
            $catalog['products'] = $catalogCapability->hydrateSelectedTrial(
                $supplier,
                $catalog['products'] ?? [],
                $supplierProductIds->all(),
            );
            $catalogProducts = collect($catalog['products'] ?? [])
                ->filter(fn ($item) => is_array($item) && (int) ($item['id'] ?? 0) > 0)
                ->keyBy(fn (array $item) => (int) ($item['id'] ?? 0));
        }

        $existingProducts = $this->findExistingProductsBySupplierUpstreamIds($supplier, $supplierProductIds->all());

        $defaultStatus = (int) ($data['default_status'] ?? 1) === 1 ? 1 : 0;
        $defaultAutoSetup = (int) ($data['default_auto_setup'] ?? 1) === 1 ? 1 : 0;
        $syncConfigOptions = (int) ($data['sync_config_options'] ?? 0) === 1;

        $firstGroup = $this->resolveImportedFirstProductGroup(
            $firstGroupCode,
            (int) ($data['first_product_group_id'] ?? 0)
        );
        $productType = ProductType::businessValueForFirstGroup($firstGroup, $firstGroupCode);
        throw_if($managedImport && $productType !== 'cloud_server', new BusinessException('请选择云服务器商品分组'));
        $autoCreate = $managedImport && ! empty($data['auto_create_groups']);
        $secondId = (int) ($data['second_product_group_id'] ?? 0);
        $targetSecondGroup = $autoCreate && $secondId <= 0 ? null : $this->resolveImportedSecondProductGroup(
            $firstGroup,
            $secondId,
            TextSanitizer::nullable((string) ($data['second_product_group_name'] ?? ''))
        );
        $targetThirdGroup = $autoCreate ? null : ($this->resolveImportedThirdProductGroup(
            $targetSecondGroup,
            (int) ($data['third_product_group_id'] ?? 0),
            TextSanitizer::nullable((string) ($data['third_product_group_name'] ?? ''))
        ) ?? $this->resolveOrCreateImportedThirdProductGroup($targetSecondGroup, '默认分类'));

        throw_if($managedImport && (
            ProductType::normalizeBusinessValueFromMenuCode($firstGroupCode) !== 'cloud_server'
            || ! ProductType::isVisible($firstGroupCode)
            || (int) $firstGroup->is_visible !== 1
            || ($targetSecondGroup && (int) $targetSecondGroup->is_visible !== 1)
            || ($targetThirdGroup && (int) $targetThirdGroup->is_visible !== 1)
        ), new BusinessException($autoCreate ? '请选择已公开的云服务器目录' : '请选择已公开的三级云服务器分类'));

        $importedProducts = [];
        $skippedItems = [];
        $createdCount = 0;
        $updatedCount = 0;
        $createdGroupCount = 0;

        foreach ($supplierProductIds as $supplierProductId) {
            $supplierProduct = $catalogProducts->get($supplierProductId);
            if (! is_array($supplierProduct)) {
                $skippedItems[] = $this->buildBulkConnectSkippedItem(
                    $supplierProductId,
                    null,
                    '未找到对应的上游商品'
                );

                continue;
            }

            $localProduct = $existingProducts->get($supplierProductId);
            if ($managedImport && $localProduct instanceof Product && ! $localProduct->trashed()) {
                $skippedItems[] = $this->buildBulkConnectSkippedItem($supplierProductId, $supplierProduct, '套餐已对接，保留本站售价和采购上限');

                continue;
            }

            $managed = null;
            if ($managedImport) {
                try {
                    $managed = $catalogCapability->prepareProductImport($supplierProduct);
                    $pricing = $managed['pricing'];
                } catch (BusinessException $exception) {
                    $skippedItems[] = $this->buildBulkConnectSkippedItem($supplierProductId, $supplierProduct, $exception->getMessage());

                    continue;
                }
            } else {
                $pricing = $this->buildImportedPricing($supplierProduct);
                if ($pricing === []) {
                    // 弹性商品（虚拟主机这类）在上游没有基础月价，价格全在配置项里。
                    // 这里只确认「配置项确实有价」以决定是否导入，pricing 一律写零价：
                    // 写成配置合计会变成商品基础价，与明细里的配置项重复相加
                    // （上游 2.00 的配置成本会被报成 1.10 + 2.00 = 3.10）。
                    // 起始价由 ProductStartingPriceResolver 按配置项推导（它跳过 0 值）。
                    $minimumConfig = $this->resolveImportedMinConfigMonthly($supplier, $supplierProductId, $supplierProduct);
                    if ($minimumConfig > 0) {
                        $pricing = $this->buildZeroPricing();
                    }
                }
            }

            if ($pricing === []) {
                // 既没有基础价、也拿不到配置项价格，只能跳过；原因写清楚，前端会原样展示。
                Log::warning('[商品批量对接] 跳过：上游未返回可导入售价', [
                    'supplier_id' => (int) $supplier->id,
                    'upstream_product_id' => $supplierProductId,
                    'product_name' => (string) ($supplierProduct['name'] ?? ''),
                    'product_price' => $supplierProduct['product_price'] ?? null,
                    'monthly_price' => $supplierProduct['monthly_price'] ?? null,
                    'billingcycle' => $supplierProduct['billingcycle'] ?? '',
                ]);

                $skippedItems[] = $this->buildBulkConnectSkippedItem(
                    $supplierProductId,
                    $supplierProduct,
                    '上游未返回可导入售价，且配置项也没有价格（请在上游设置基础价或配置项价格后重试）'
                );

                continue;
            }

            $targetHierarchy = $targetThirdGroup
                ? $this->buildImportedTargetHierarchy($firstGroup, $targetSecondGroup, $targetThirdGroup)
                : [
                    'product_type' => $productType,
                    'service_type_code' => $productType,
                    'product_group_id' => 0,
                ];

            $configOptions = $this->resolveImportedBatchConfigOptions(
                $supplier,
                $supplierProduct,
                $managedImport || $syncConfigOptions,
                $managedImport ? [] : ($localProduct?->config_options ?? []),
                $managedImport ? $catalogCapability : null
            );
            if ($managedImport && $configOptions === []) {
                $skippedItems[] = $this->buildBulkConnectSkippedItem($supplierProductId, $supplierProduct, '未能导入套餐配置及镜像');

                continue;
            }
            if ($managed !== null) {
                try {
                    $catalogCapability->validateProductSale($managed['product_config'], $pricing, $configOptions, true);
                } catch (BusinessException $exception) {
                    $skippedItems[] = $this->buildBulkConnectSkippedItem($supplierProductId, $supplierProduct, $exception->getMessage());

                    continue;
                }
            }

            $payload = $this->buildBulkConnectProductPayload(
                $supplier,
                $targetHierarchy,
                $supplierProduct,
                $productType,
                $pricing,
                $managedImport ? 0 : $defaultStatus,
                $managedImport ? 1 : $defaultAutoSetup,
                $configOptions
            );
            if ($managed !== null) {
                $payload['upstream_binding']['product_config'] = $managed['product_config'];
                $payload['console_template'] = Product::CONSOLE_TEMPLATE_COMPUTE;
                $payload['cpu_model'] = $managed['cpu_model'];
            }
            if ($localProduct instanceof Product) {
                $payload['sort_order'] = (int) ($localProduct->sort_order ?? 0);
                // 已经人工设过展示名的商品，重复对接时保留人工值。
                if (trim((string) ($localProduct->custom_display_name ?? '')) !== '') {
                    unset($payload['custom_display_name']);
                }
                // 描述同理：只补空，不覆盖后台人工编辑过的描述。
                if (trim((string) ($localProduct->description ?? '')) !== '') {
                    unset($payload['description']);
                }
            }

            // 先完成上游校验，再把目录、商品和绑定一起写入，跳过或回滚的套餐不留下空目录。
            $updating = $localProduct instanceof Product;
            try {
                [$localProduct, $newGroups] = DB::transaction(function () use (
                    $supplier, $supplierProduct, $managedImport, $firstGroup, $targetSecondGroup,
                    $targetThirdGroup, $localProduct, $payload
                ) {
                    if ($managedImport) {
                        $active = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->value('status');
                        throw_if((int) $active !== 1, new BusinessException('供应商已停用或不存在'));
                        $boundId = $this->bindingResolver()->productIdForSupplierAndUpstreamProduct($supplier->id, $supplierProduct['id']);
                        throw_if($boundId && Product::query()->whereKey($boundId)->exists(),
                            new BusinessException('套餐已对接，保留本站售价和采购上限'));
                    }

                    [$group, $newGroups] = $targetThirdGroup
                        ? [$targetThirdGroup, 0]
                        : $this->resolveAutoImportGroups($firstGroup, $targetSecondGroup, $supplierProduct);
                    $payload['product_group_id'] = (int) $group->id;
                    $product = $localProduct instanceof Product
                        ? $this->persistProductWithStructuredSync($localProduct, $payload)
                        : $this->createProductWithStructuredSync($payload);

                    return [$product, $newGroups];
                });
            } catch (BusinessException $exception) {
                if (! $autoCreate) {
                    throw $exception;
                }
                $skippedItems[] = $this->buildBulkConnectSkippedItem($supplierProductId, $supplierProduct, $exception->getMessage());

                continue;
            }
            $createdGroupCount += $newGroups;
            if ($updating) {
                $updatedCount++;
                $action = 'updated';
            } else {
                $createdCount++;
                $action = 'created';
            }

            $importedProducts[] = $this->buildBulkConnectImportedItem(
                $localProduct,
                $supplierProductId,
                $supplierProduct,
                $action
            );
        }

        if (($createdCount + $updatedCount) > 0) {
            $this->forgetSiteCatalogCache();
        }

        return [
            'selected_count' => $supplierProductIds->count(),
            ...($autoCreate ? ['created_group_count' => $createdGroupCount] : []),
            'created_count' => $createdCount,
            'updated_count' => $updatedCount,
            'skipped_count' => count($skippedItems),
            'imported_products' => $importedProducts,
            'skipped_items' => $skippedItems,
        ];
    }

    public function finalizeUpstreamBindings(array $data = []): array
    {
        $productIds = collect(explode(',', (string) ($data['product_ids'] ?? '')))
            ->map(fn ($id) => (int) trim((string) $id))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        $forceAll = (bool) ($data['force_all'] ?? false);
        $syncConfigOptions = ! (bool) ($data['skip_config'] ?? false);
        $dryRun = (bool) ($data['dry_run'] ?? false);

        $products = Product::query()
            ->when(
                $productIds->isNotEmpty(),
                fn ($query) => $query->whereIn('id', $productIds->all())
            )
            ->tap(fn (Builder $query) => $this->applyHasUpstreamProductBindingScope($query))
            ->orderBy('id')
            ->get();

        $items = [];
        $eligibleProducts = $products->filter(
            fn (Product $product) => $forceAll || $this->productNeedsUpstreamFinalize($product, $syncConfigOptions)
        );

        foreach ($eligibleProducts->groupBy(fn (Product $product) => (int) ($this->resolveProductSupplier($product)?->id ?? 0)) as $supplierProducts) {
            $firstProduct = $supplierProducts->first();
            $supplier = $firstProduct instanceof Product ? $this->resolveProductSupplier($firstProduct) : null;

            if (! $supplier instanceof Supplier) {
                foreach ($supplierProducts as $product) {
                    $items[] = $this->buildFinalizeUpstreamSkippedItem($product, '商品未找到有效供应商');
                }

                continue;
            }

            if (! $this->providerResolver->resolveForSupplier($supplier)->supports(ProvidesConsoleCatalog::class)) {
                foreach ($supplierProducts as $product) {
                    $items[] = $this->buildFinalizeUpstreamSkippedItem($product, '当前供应商接口不支持批量固化');
                }

                continue;
            }

            $remoteConfigOptions = [];

            if ($syncConfigOptions) {
                $remoteConfigOptions = $this->prefetchImportedConfigOptions(
                    $supplier,
                    $supplierProducts
                        ->map(fn (Product $product) => $this->resolveProductUpstreamProductId($product))
                        ->filter(fn (int $supplierProductId) => $supplierProductId > 0)
                        ->values()
                        ->all()
                );
            }

            foreach ($supplierProducts as $product) {
                $payload = [];
                $updatedFields = [];

                if ((int) ($product->auto_setup ?? 0) !== 1) {
                    $payload['auto_setup'] = 1;
                    $updatedFields[] = 'auto_setup';
                }

                if ($syncConfigOptions) {
                    $supplierProductId = $this->resolveProductUpstreamProductId($product);
                    $normalizedRemoteConfigOptions = $this->normalizeImportedConfigOptions(
                        $remoteConfigOptions[$supplierProductId] ?? []
                    );
                    $localConfigOptions = $this->normalizeConfigOptions($product->config_options);

                    if ($normalizedRemoteConfigOptions !== []) {
                        $mergedConfigOptions = $this->mergeConfigOptionsPreservingPricing(
                            $localConfigOptions,
                            $normalizedRemoteConfigOptions
                        );

                        if ($mergedConfigOptions !== $localConfigOptions) {
                            $payload['config_options'] = $mergedConfigOptions;
                            $updatedFields[] = 'config_options';
                        }
                    }
                }

                if ($payload === []) {
                    $items[] = array_merge(
                        $this->buildFinalizeUpstreamSkippedItem($product, '当前商品无需更新'),
                        ['updated_fields' => []]
                    );

                    continue;
                }

                if (! $dryRun) {
                    $product = $this->persistProductWithStructuredSync($product, $payload);
                }

                $items[] = [
                    'status' => 'updated',
                    'product_id' => (int) $product->id,
                    'product_name' => (string) $product->name,
                    'supplier_id' => (int) $supplier->id,
                    'supplier_name' => (string) ($supplier->name ?? ''),
                    'upstream_product_id' => $this->resolveProductUpstreamProductId($product),
                    'updated_fields' => $updatedFields,
                ];
            }
        }

        $updatedCount = collect($items)->where('status', 'updated')->count();
        $skippedCount = collect($items)->where('status', 'skipped')->count();

        return [
            'requested_count' => $productIds->isNotEmpty() ? $productIds->count() : $products->count(),
            'matched_count' => $products->count(),
            'eligible_count' => $eligibleProducts->count(),
            'updated_count' => $updatedCount,
            'skipped_count' => $skippedCount,
            'sync_config_options' => $syncConfigOptions,
            'force_all' => $forceAll,
            'dry_run' => $dryRun,
            'items' => $items,
        ];
    }

    public function syncUpstreamProductConfigOptions(): array
    {
        $summary = [
            'matched_products' => 0,
            'matched_suppliers' => 0,
            'synced_products' => 0,
            'skipped_products' => 0,
            'failed_products' => 0,
        ];

        $products = Product::query()
            ->tap(fn (Builder $query) => $this->applyHasUpstreamProductBindingScope($query))
            ->orderBy('id')
            ->get();

        $summary['matched_products'] = $products->count();

        if ($products->isEmpty()) {
            return $summary;
        }

        // 整体时间预算：上游拉取慢时宁可部分跳过也要保证在任务超时前正常收尾，
        // 避免运行记录被队列超时强杀后永久卡在 running（自愈兜底见 HeartbeatScheduler）。
        $syncDeadline = microtime(true) + self::UPSTREAM_SYNC_DEADLINE_SECONDS;

        $hasChanges = false;

        foreach ($products->groupBy(fn (Product $product) => (int) ($this->resolveProductSupplier($product)?->id ?? 0)) as $supplierProducts) {
            $firstProduct = $supplierProducts->first();
            $supplier = $firstProduct instanceof Product ? $this->resolveProductSupplier($firstProduct) : null;

            if (! $supplier instanceof Supplier) {
                $summary['skipped_products'] += $supplierProducts->count();

                continue;
            }

            if ((int) ($supplier->status ?? 0) !== 1) {
                $summary['skipped_products'] += $supplierProducts->count();

                Log::info('[定时任务] 上游产品配置同步跳过：供应商未启用', [
                    'supplier_id' => $supplier->id,
                    'product_ids' => $supplierProducts->pluck('id')->values()->all(),
                ]);

                continue;
            }

            if (! $this->providerResolver->resolveForSupplier($supplier)->supports(ProvidesConsoleCatalog::class)) {
                $summary['skipped_products'] += $supplierProducts->count();

                continue;
            }

            if (microtime(true) >= $syncDeadline) {
                $summary['skipped_products'] += $supplierProducts->count();

                Log::info('[定时任务] 上游产品配置同步跳过：整体时间预算已耗尽', [
                    'supplier_id' => $supplier->id,
                    'product_ids' => $supplierProducts->pluck('id')->values()->all(),
                ]);

                continue;
            }

            $summary['matched_suppliers']++;

            try {
                $catalogCapability = $this->resolveCatalogCapability($supplier);
                $supplierProductIds = $supplierProducts
                    ->map(fn (Product $product) => $this->resolveProductUpstreamProductId($product))
                    ->filter(fn (int $supplierProductId) => $supplierProductId > 0)
                    ->unique()
                    ->values()
                    ->all();
                // 单个供应商最多占用剩余预算（上限 240s），超时立即停止拉取，避免拖垮后续供应商。
                $supplierDeadline = microtime(true) + min(self::UPSTREAM_SUPPLIER_BUDGET_SECONDS, max(1.0, $syncDeadline - microtime(true)));
                $remoteConfigOptions = $catalogCapability->fetchBatchProductConfigOptions(
                    $supplier,
                    $supplierProductIds,
                    8,
                    $supplierDeadline,
                );
            } catch (\Throwable $exception) {
                $summary['failed_products'] += $supplierProducts->count();

                Log::error('[定时任务] 上游产品配置同步失败：供应商拉取异常', [
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'product_ids' => $supplierProducts->pluck('id')->values()->all(),
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);

                continue;
            }

            // 早期导入的商品、以及上游把公告项也标成 CPU 类型导致派生名退化成
            // 「未配置规格 #ID」的商品，这里用上游商品名补一次展示名。
            // 只有真的缺名字才去拉目录——目录冷启动要 30s+（约 35 次上游请求），
            // 无条件拉会在缓存刚被清掉时把进程池白白占满。
            $missingNameProductIds = $supplierProducts
                ->filter(fn (Product $product) => trim((string) ($product->custom_display_name ?? '')) === '')
                ->map(fn (Product $product) => $this->resolveProductUpstreamProductId($product))
                ->filter(fn (int $supplierProductId) => $supplierProductId > 0)
                ->values()
                ->all();

            $displayNames = $missingNameProductIds === []
                ? []
                : $this->resolveUpstreamProductDisplayNames(
                    $catalogCapability,
                    $supplier,
                    $missingNameProductIds
                );

            foreach ($supplierProducts as $product) {
                $supplierProductId = $this->resolveProductUpstreamProductId($product);
                $payload = [];

                $normalizedRemoteConfigOptions = $this->normalizeImportedConfigOptions(
                    $remoteConfigOptions[$supplierProductId] ?? []
                );

                if ($normalizedRemoteConfigOptions !== []) {
                    $localConfigOptions = is_array($product->config_options) ? $product->config_options : [];
                    $mergedConfigOptions = $this->mergeConfigOptionsPreservingPricing(
                        $localConfigOptions,
                        $normalizedRemoteConfigOptions
                    );

                    if ($mergedConfigOptions !== $localConfigOptions) {
                        $payload['config_options'] = $mergedConfigOptions;
                    }
                }

                $displayName = (string) ($displayNames[$supplierProductId] ?? '');
                if ($displayName !== '' && trim((string) ($product->custom_display_name ?? '')) === '') {
                    $payload['custom_display_name'] = $displayName;
                }

                if ($payload === []) {
                    $summary['skipped_products']++;

                    continue;
                }

                $this->persistProductWithStructuredSync($product, $payload);

                $summary['synced_products']++;
                $hasChanges = true;
            }
        }

        if ($hasChanges) {
            $this->forgetSiteCatalogCache();
        }

        return $summary;
    }

    /**
     * 从上游商品目录取「上游商品 ID => 商品名」，用于回填本地缺失的展示名。
     *
     * 只在确实有商品缺展示名时才被用到；目录本身有缓存（插件侧 6h），
     * 拿不到时返回空数组，不影响同批次的配置项同步。
     *
     * @param  array<int, int>  $supplierProductIds
     * @return array<int, string>
     */
    private function resolveUpstreamProductDisplayNames(
        object $catalogCapability,
        Supplier $supplier,
        array $supplierProductIds
    ): array {
        $wanted = [];
        foreach ($supplierProductIds as $supplierProductId) {
            $supplierProductId = (int) $supplierProductId;
            if ($supplierProductId > 0) {
                $wanted[$supplierProductId] = true;
            }
        }

        if ($wanted === []) {
            return [];
        }

        try {
            $catalog = $catalogCapability->getProductCatalog($supplier);
        } catch (\Throwable $exception) {
            Log::warning('[定时任务] 上游商品目录拉取失败，跳过展示名回填', [
                'supplier_id' => (int) $supplier->id,
                'message' => $exception->getMessage(),
            ]);

            return [];
        }

        $names = [];

        foreach ((array) ($catalog['products'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $supplierProductId = (int) ($item['id'] ?? 0);
            if (! isset($wanted[$supplierProductId])) {
                continue;
            }

            $name = trim((string) ($item['name'] ?? ''));
            if ($name !== '' && $name !== '未命名商品') {
                $names[$supplierProductId] = $name;
            }
        }

        return $names;
    }

    /** 定时同步时每批之间的等待毫秒数，避免持续高频请求被上游风控拦截 */
    /**
     * 把上游商品描述刷回本地商品。
     *
     * 导入路径只在本地描述为空时写上游描述（人工填写的描述不会被覆盖），
     * 这里提供显式的「从上游拉」路径：按供应商分组拉一次目录，按上游商品 id 命中后
     * 覆盖 products.description，并记录 description_synced_at。
     *
     * @param  array<int, int>  $productIds
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, int>}
     */
    public function syncUpstreamProductDescriptions(array $productIds, bool $overwrite = true): array
    {
        $productIds = collect($productIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $summary = ['total' => $productIds->count(), 'synced' => 0, 'changed' => 0, 'skipped' => 0, 'failed' => 0];

        if ($productIds->isEmpty()) {
            return ['items' => [], 'summary' => $summary];
        }

        $products = Product::query()
            ->with(['productGroup.secondProductGroup.firstProductGroup', 'supplier'])
            ->whereIn('id', $productIds->all())
            ->get();

        // 按供应商分组：一次目录拉取覆盖该供应商下全部目标商品，避免逐商品打上游
        $grouped = [];
        $skipped = [];
        foreach ($products as $product) {
            $supplier = $this->resolveProductSupplier($product);

            if (! $supplier instanceof Supplier) {
                $summary['skipped']++;
                $skipped[] = [$product, '商品未绑定供应商'];

                continue;
            }

            $upstreamId = $this->resolveProductUpstreamProductId($product);

            if ($upstreamId <= 0) {
                $summary['skipped']++;
                $skipped[] = [$product, '商品未绑定上游商品'];

                continue;
            }

            if (! $this->providerResolver->resolveForSupplier($supplier)->supports(ProvidesConsoleCatalog::class)) {
                $summary['skipped']++;
                $skipped[] = [$product, '当前供应商暂不支持商品目录同步'];

                continue;
            }

            $grouped[(int) $supplier->id][] = [$product, $upstreamId];
        }

        $items = [];

        foreach ($skipped as [$product, $reason]) {
            $items[] = $this->buildDescriptionSyncItem($product, 'skipped', $reason);
        }

        foreach ($grouped as $entries) {

            /** @var Product $firstProduct */
            $firstProduct = $entries[0][0];
            $supplier = $this->resolveProductSupplier($firstProduct);

            if (! $supplier instanceof Supplier) {
                continue;
            }

            try {
                $catalog = $this->resolveCatalogCapability($supplier)->getProductCatalog($supplier);
            } catch (\Throwable $exception) {
                foreach ($entries as [$product, $upstreamId]) {
                    $summary['failed']++;
                    $items[] = $this->buildDescriptionSyncItem($product, 'failed', '拉取上游商品目录失败：'.$exception->getMessage());
                }

                continue;
            }

            $remoteProducts = collect($catalog['products'] ?? [])
                ->filter(fn ($item): bool => is_array($item))
                ->keyBy(fn (array $item): int => (int) ($item['id'] ?? 0));

            foreach ($entries as [$product, $upstreamId]) {
                $remote = $remoteProducts->get((int) $upstreamId);

                if (! is_array($remote)) {
                    $summary['skipped']++;
                    $items[] = $this->buildDescriptionSyncItem($product, 'skipped', '上游目录中已找不到该商品');

                    continue;
                }

                $html = app(ProductDescriptionService::class)->normalizeUpstreamHtml($remote['description'] ?? null);

                if ($html === '') {
                    $summary['skipped']++;
                    $items[] = $this->buildDescriptionSyncItem($product, 'skipped', '上游商品没有描述');

                    continue;
                }

                $before = (string) ($product->description ?? '');

                if (! $overwrite && trim($before) !== '') {
                    $summary['skipped']++;
                    $items[] = $this->buildDescriptionSyncItem($product, 'skipped', '本地已有描述，未开启覆盖');

                    continue;
                }

                $product->description = $html;
                $product->description_synced_at = now();
                $product->save();

                $changed = $before !== $html;
                $summary['synced']++;
                if ($changed) {
                    $summary['changed']++;
                }
                $items[] = $this->buildDescriptionSyncItem(
                    $product,
                    'synced',
                    $changed ? '已同步上游描述' : '描述内容与上游一致',
                    ['changed' => $changed]
                );
            }
        }

        return ['items' => $items, 'summary' => $summary];
    }

    /**
     * 描述同步的逐条结果。
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function buildDescriptionSyncItem(Product $product, string $status, string $message, array $extra = []): array
    {
        return array_merge([
            'id' => (int) $product->id,
            'status' => $status,
            'message' => $message,
        ], $extra);
    }

    public const STOCK_SYNC_PACING_MS = 500;

    /** 定时同步时每批并发查询的商品数 */
    public const STOCK_SYNC_CHUNK_SIZE = 8;

    /**
     * 批量同步上游库存。
     *
     * 上游库存必须逐商品查询——实测某方 /cart/all 列表里的 stock_control 不可信
     * （24 个抽样中 14 个与商品详情接口不一致，2 个实际售罄却报"不限量"），
     * 所以请求数等于商品数，无法用一次列表请求代替。
     *
     * 为此在批与批之间插入固定等待，把脉冲式的并发打散成平缓的涓流：
     * 473 个商品 ≈ 60 批，每批 8 并发约 1 秒 + 等待 0.5 秒 ≈ 88 秒跑完，
     * 平均约 5 请求/秒，远低于会触发风控的水平。
     *
     * @param  int  $batchSize  单轮最多同步多少个商品，<=0 表示全量
     * @param  int|null  $pacingMs  批间等待毫秒，null 取默认值；实时查询路径不走本方法，不受影响
     * @param  array<int, string>  $excludedProviderKeys  这些上游 provider 的商品不在本任务范围内。
     *                                                    插件接管联合同步后，与服务状态同步使用同一份排除名单，避免重复请求上游。
     */
    public function syncUpstreamProductStocks(
        ?string $providerKey = null,
        int $batchSize = 0,
        ?int $pacingMs = null,
        array $excludedProviderKeys = []
    ): array {
        $pacingMs = max(0, $pacingMs ?? self::STOCK_SYNC_PACING_MS);
        $normalizedProviderKey = trim((string) $providerKey);
        $summary = [
            'matched_products' => 0,
            'matched_suppliers' => 0,
            'synced_products' => 0,
            'skipped_products' => 0,
            'failed_products' => 0,
            'batch_size' => $batchSize,
        ];

        $products = Product::query()
            ->tap(fn (Builder $query) => $this->applyHasUpstreamProductBindingScope(
                $query,
                $normalizedProviderKey !== '' ? $normalizedProviderKey : null,
                $excludedProviderKeys,
            ))
            ->tap(fn (Builder $query) => $this->applyStockSyncPriority($query, $batchSize))
            ->get();

        $summary['matched_products'] = $products->count();

        if ($products->isEmpty()) {
            return $summary;
        }

        $hasChanges = false;

        foreach ($products->groupBy(fn (Product $product) => (int) ($this->resolveProductSupplier($product)?->id ?? 0)) as $supplierProducts) {
            $firstProduct = $supplierProducts->first();
            $supplier = $firstProduct instanceof Product ? $this->resolveProductSupplier($firstProduct) : null;

            if (! $supplier instanceof Supplier) {
                $summary['skipped_products'] += $supplierProducts->count();

                continue;
            }

            if ((int) ($supplier->status ?? 0) !== 1) {
                $summary['skipped_products'] += $supplierProducts->count();

                Log::info('[定时任务] 上游商品库存同步跳过：供应商未启用', [
                    'supplier_id' => $supplier->id,
                    'product_ids' => $supplierProducts->pluck('id')->values()->all(),
                ]);

                continue;
            }

            if (! $this->providerResolver->resolveForSupplier($supplier)->supports(ProvidesConsoleCatalog::class)) {
                $summary['skipped_products'] += $supplierProducts->count();

                continue;
            }

            $supplierProductIds = $supplierProducts
                ->map(fn (Product $product) => $this->resolveProductUpstreamProductId($product))
                ->filter(fn (int $supplierProductId) => $supplierProductId > 0)
                ->unique()
                ->values()
                ->all();

            if ($supplierProductIds === []) {
                $summary['skipped_products'] += $supplierProducts->count();

                continue;
            }

            $summary['matched_suppliers']++;

            try {
                $remoteStocks = $this->fetchStocksWithPacing($supplier, $supplierProductIds, $pacingMs);
            } catch (\Throwable $exception) {
                $summary['failed_products'] += $supplierProducts->count();

                Log::error('[定时任务] 上游商品库存同步失败：供应商拉取异常', [
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'product_ids' => $supplierProducts->pluck('id')->values()->all(),
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);

                continue;
            }

            foreach ($supplierProducts as $product) {
                $supplierProductId = $this->resolveProductUpstreamProductId($product);
                $remoteStock = array_key_exists($supplierProductId, $remoteStocks)
                    ? $remoteStocks[$supplierProductId]
                    : null;

                if ($remoteStock === null) {
                    $summary['skipped_products']++;

                    continue;
                }

                if ($remoteStock === (int) ($product->stock ?? 0)) {
                    // 值没变也要盖同步时间戳，否则该商品会永远排在轮转队首，
                    // 把后面的商品饿死。
                    $this->touchStockSyncedAt($product);
                    $this->recordProductStockSnapshot($product, $supplier, $supplierProductId, $remoteStock);
                    $summary['skipped_products']++;

                    continue;
                }

                $this->persistProductWithStructuredSync($product, [
                    'stock' => $remoteStock,
                ]);
                $this->touchStockSyncedAt($product);
                $this->recordProductStockSnapshot($product->fresh() ?? $product, $supplier, $supplierProductId, $remoteStock);

                $summary['synced_products']++;
                $hasChanges = true;
            }
        }

        if ($hasChanges) {
            $this->forgetSiteCatalogCache();
        }

        return $summary;
    }

    /**
     * 上游以「库存不足」拒绝开通/升级后的本地库存校准。
     *
     * 上游的加购与结算是唯一的真实库存闸门，返回的 qty 只是展示口径。
     * 被拒绝说明本地快照已经虚高，因此做三件事：
     * 1) 写售罄覆盖标记，TTL 内该上游商品的库存读取按 0 处理，
     *    阻断浏览回写把展示口径的假 qty 重新写回快照；
     * 2) 把本地快照归零，让结账闸门立即生效；
     * 3) 清前台库存缓存，售罄立即可见。
     *
     * 校准本身是 best-effort：调用方在失败分支之后还有 provision_error 等留痕逻辑，
     * 校准失败不得中断留痕。覆盖缺失的窗口内用户可能再被收一次款后开不出来，
     * 下次上游再拒绝时会重新触发校准。
     */
    public function markUpstreamStockShortage(int $productId): void
    {
        try {
            $this->doMarkUpstreamStockShortage($productId);
        } catch (\Throwable $exception) {
            Log::warning('[商品库存] 上游售罄校准执行失败', [
                'product_id' => $productId,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    private function doMarkUpstreamStockShortage(int $productId): void
    {
        $product = Product::query()->find($productId);

        if (! $product instanceof Product) {
            return;
        }

        $supplier = $this->resolveProductSupplier($product);
        $supplierProductId = $this->resolveProductUpstreamProductId($product);
        $supplierId = $supplier instanceof Supplier ? (int) $supplier->id : 0;

        $store = Cache::store('redis_volatile');

        if ($supplierId > 0 && $supplierProductId > 0) {
            $store->put(
                $this->upstreamStockShortageCacheKey($supplierId, $supplierProductId),
                true,
                now()->addSeconds(self::UPSTREAM_STOCK_SHORTAGE_TTL_SECONDS)
            );
        }

        // 与定时同步同款落库口径：products.stock 是结账闸门读的值，
        // 绑定快照是给控制台与排障看的，两者都要归零。
        // 快照已是 0 时跳过，避免无谓的写放大。
        if ((int) ($product->stock ?? 0) !== 0) {
            $this->persistProductWithStructuredSync($product, ['stock' => 0]);

            if ($supplier instanceof Supplier && $supplierProductId > 0) {
                $this->recordProductStockSnapshot($product->fresh() ?? $product, $supplier, $supplierProductId, 0);
            }
        }

        $cacheKey = 'site_product_stock:'.$productId;
        $store->forget($cacheKey);

        Log::info('[商品库存] 上游拒绝库存不足/已下架，本地快照已归零并写售罄覆盖', [
            'product_id' => $productId,
            'supplier_id' => $supplierId,
            'upstream_product_id' => $supplierProductId,
            'override_ttl_seconds' => self::UPSTREAM_STOCK_SHORTAGE_TTL_SECONDS,
        ]);
    }

    /**
     * 上游售罄覆盖：命中标记的上游商品，其库存读取一律按 0 处理。
     *
     * 覆盖只作用于读取出口，缓存里存的仍是上游原始值，因此上游补货后
     * 随覆盖标记过期自然恢复，不需要额外的失效动作。
     */
    private function applyUpstreamStockShortageOverrides(int $supplierId, array $remoteStocks): array
    {
        if ($remoteStocks === []) {
            return $remoteStocks;
        }

        $store = Cache::store('redis_volatile');

        foreach (array_keys($remoteStocks) as $supplierProductId) {
            if ($store->get($this->upstreamStockShortageCacheKey($supplierId, (int) $supplierProductId)) !== null) {
                $remoteStocks[$supplierProductId] = 0;
            }
        }

        return $remoteStocks;
    }

    private function upstreamStockShortageCacheKey(int $supplierId, int $supplierProductId): string
    {
        return 'upstream_stock_shortage:'.$supplierId.':'.$supplierProductId;
    }

    public function siteProductStock(int $productId): ?array
    {
        $cacheKey = 'site_product_stock:'.$productId;
        $cached = Cache::store('redis_volatile')->get($cacheKey);

        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $product = $this->findSaleProductForStock($productId);

        if (! $product instanceof Product) {
            Cache::store('redis_volatile')->put($cacheKey, false, now()->addSeconds(10));

            return null;
        }

        // 浏览路径：非 strict，只读新鲜/陈旧缓存，未命中回退本地快照，请求内绝不同步打上游。
        // 上游库存缓存最短 15 秒，而一次真实拉取实测 1.5~3 秒；照旧在请求内拉上游会让
        // 商品详情页的库存区长时间停在「加载中」。真正的实时闸门是下单时的
        // assertProductCanBeProvisioned()（strict），它不看这份缓存。
        $sources = [];
        $product = $this->applyLiveStockToProduct($product->loadMissing('supplier'), false, $sources);

        $result = [
            'product_id' => (int) $product->id,
            'stock' => (int) ($product->live_stock ?? $product->stock),
        ];

        // 命中陈旧/空缓存时补一次后台刷新：数字最多落后一分钟，而不是死等下一个心跳槽。
        // 触发失败、队列不可用、拿不到去重锁都只是跳过，绝不影响本次响应与返回值来源。
        $this->requestBrowseStockRefresh($product, $sources);

        // 这里再压一层 60 秒的「成品响应」缓存：商品页会同时请求多个商品的库存，
        // 展示口径不需要秒级新鲜，省掉连带的在途预留聚合查询。
        Cache::store('redis_volatile')->put($cacheKey, $result, now()->addSeconds(60));

        return $result;
    }

    public function assertProductCanBeProvisioned(Product $product, int $requiredQuantity = 1): void
    {
        $product = $this->applyLiveStockToProduct($product->loadMissing('supplier'), true);
        $availableStock = (int) ($product->getAttribute('live_stock') ?? $product->stock ?? 0);

        throw_if(
            $availableStock >= 0 && $availableStock < max($requiredQuantity, 1),
            new BusinessException('该商品库存不足，无法继续下单')
        );
    }

    public function applyLiveStockToProduct(Product $product, bool $strict = false, ?array &$sources = null): Product
    {
        $products = $this->applyLiveStockToProducts(new Collection([$product]), $strict, $sources);

        return $products->first() ?? $product;
    }

    /**
     * 把上游库存叠加成 `live_stock`（= 上游值 − 在途预留）。
     *
     * $strict=false（浏览路径 `/stock`）：只读新鲜/陈旧缓存，未命中回退本地快照，
     * 请求内绝不同步打上游——上游库存缓存最短 15 秒，过期后每个请求等 1.5~3 秒，
     * 商品详情页的库存区就会长时间停在「加载中」。
     * $strict=true（下单单据校验、后台刷新）：允许打上游，且上游不可用时必须失败，
     * 放行会让用户付完款才发现开不出来。
     *
     * @param  array<int, string>|null  $sources  出参：供应商 id → 本次库存值来源（见 UpstreamStockCache::SOURCE_*）
     */
    public function applyLiveStockToProducts(Collection $products, bool $strict = false, ?array &$sources = null): Collection
    {
        if ($products->isEmpty()) {
            return $products;
        }

        $products->loadMissing('supplier');

        $reservedCounts = $this->queryOpenStockReservations(
            $products->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->values()
                ->all()
        );

        // 一次请求里同一供应商只解析一次：绑定查询与 provider 能力探测都是 DB 查询，
        // 按商品重复调用等于把固定开销乘上商品数（定时同步一次要过成百上千个商品）。
        /** @var array<int, Supplier|null> $supplierByProduct */
        $supplierByProduct = [];
        /** @var array<int, bool> $catalogSupportBySupplier */
        $catalogSupportBySupplier = [];

        $liveStockMap = [];

        /** @var array<int, list<Product>> $productsBySupplier */
        $productsBySupplier = [];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $supplier = $this->resolveProductSupplierCached($product, $supplierByProduct);

            if (! $supplier instanceof Supplier) {
                continue;
            }

            if ($this->resolveProductUpstreamProductId($product) <= 0) {
                continue;
            }

            if (! $this->supplierSupportsConsoleCatalog($supplier, $catalogSupportBySupplier)) {
                continue;
            }

            $productsBySupplier[(int) $supplier->id][] = $product;
        }

        foreach ($productsBySupplier as $supplierProducts) {
            $firstProduct = $supplierProducts[0] ?? null;
            $supplier = $firstProduct instanceof Product
                ? ($supplierByProduct[(int) $firstProduct->id] ?? null)
                : null;

            if (! $supplier instanceof Supplier) {
                continue;
            }

            $supplierProductIds = [];
            foreach ($supplierProducts as $product) {
                $supplierProductId = $this->resolveProductUpstreamProductId($product);
                if ($supplierProductId > 0) {
                    $supplierProductIds[$supplierProductId] = $supplierProductId;
                }
            }

            $batch = $this->loadSupplierRemoteStocks($supplier, array_values($supplierProductIds), $strict);

            if ($sources !== null) {
                $sources[(int) $supplier->id] = $batch['source'];
            }

            if ($batch['error'] instanceof \Throwable) {
                // 无论是否 strict 都要落日志：strict 是前台下单路径，此前直接抛出
                // 且不记录，导致一次前台失败在日志里完全看不到痕迹，只能靠猜。
                // 失败已经写进 60 秒退避窗口，这里按供应商维度节流，避免异常期把日志刷爆。
                $this->logUpstreamStockFailure($supplier, $batch['error'], $strict);

                if ($strict) {
                    throw new BusinessException(
                        $this->buildUpstreamStockFailureMessage($batch['error']),
                        50300,
                        503,
                    );
                }
            } elseif ($batch['source'] === UpstreamStockCache::SOURCE_BACKOFF && $strict) {
                // 上游刚失败过、正处于退避窗口：不再发请求，但严格校验不能拿陈旧值放行。
                throw new BusinessException('暂时无法获取上游库存，请稍后重试', 50300, 503);
            }

            $remoteStocks = $batch['stocks'];

            // 只有「真的取到过上游口径值」才允许回写快照。三层缓存全空时用的是本地旧值，
            // 把本地值再写回去等于把快照钉死，之后永远不会被刷新。
            $allowSnapshotWrite = $batch['source'] !== UpstreamStockCache::SOURCE_EMPTY;

            foreach ($supplierProducts as $product) {
                $productId = (int) $product->id;
                $supplierProductId = $this->resolveProductUpstreamProductId($product);
                $remoteStock = array_key_exists($supplierProductId, $remoteStocks)
                    ? $remoteStocks[$supplierProductId]
                    : null;

                if ($remoteStock === null) {
                    // 与拉取失败同理：strict 是前台路径，必须留痕。
                    // 上游没给出这台商品的库存时不会写缓存，高频商品会反复命中此处，
                    // 因此沿用按商品维度的 60 秒节流，避免异常期把日志刷爆。
                    $notFoundThrottleKey = 'stock_log:not_found:'.$productId;
                    if (! Cache::store('redis_volatile')->has($notFoundThrottleKey)) {
                        Cache::store('redis_volatile')->put($notFoundThrottleKey, true, now()->addSeconds(60));
                        Log::warning('[商品库存] 未找到对应上游商品库存', [
                            'product_id' => $productId,
                            'supplier_id' => (int) $supplier->id,
                            'supplier_name' => $supplier->name,
                            'upstream_product_id' => $supplierProductId,
                            'strict' => $strict,
                        ]);
                    }

                    if ($strict) {
                        throw new BusinessException('未找到上游库存信息，请稍后重试', 50301, 503);
                    }

                    continue;
                }

                $liveStockMap[$productId] = $this->resolveLiveStockValue(
                    (int) ($product->stock ?? -1),
                    $remoteStock,
                    (int) ($reservedCounts[$productId] ?? 0),
                    true
                );

                // 回写的是上游原始值，不是上面那份已扣过在途预留的净值：
                // 净值落库会把预留重复扣一次（预留在 products.stock 的 decrement 和
                // queryOpenStockReservations 里已经各算过一遍），下一轮定时同步又会按
                // 上游值纠回来，products.stock 会在两个口径之间来回跳。
                if ($allowSnapshotWrite && $product instanceof Product) {
                    $this->persistSyncedStock($product, $remoteStock);
                }
            }
        }

        foreach ($products as $product) {
            $productId = (int) $product->id;
            $product->setAttribute(
                'live_stock',
                $liveStockMap[$productId] ?? $this->resolveLiveStockValue(
                    (int) ($product->stock ?? -1),
                    null,
                    (int) ($reservedCounts[$productId] ?? 0),
                    false
                )
            );
        }

        return $products;
    }

    /**
     * 分批拉取上游库存，批与批之间等待固定时长。
     *
     * 切块放在调用层而不是插件里：插件的 fetchBatchProductStocks 同时服务于下单时的
     * 实时校验，在那里加等待会让用户下单直接卡住数秒。这里只影响定时同步。
     *
     * @param  int[]  $supplierProductIds
     * @return array<int, int|null>
     */
    private function fetchStocksWithPacing(Supplier $supplier, array $supplierProductIds, int $pacingMs): array
    {
        $chunks = array_chunk($supplierProductIds, self::STOCK_SYNC_CHUNK_SIZE);
        $remoteStocks = [];

        foreach ($chunks as $index => $chunk) {
            if ($index > 0 && $pacingMs > 0) {
                usleep($pacingMs * 1000);
            }

            $remoteStocks += $this->resolveSupplierRemoteStocks($supplier, $chunk);
        }

        return $remoteStocks;
    }

    /**
     * `products.stock_synced_at` 是否已存在（按实例缓存）。
     *
     * 全量同步会对每个商品走一次该判断，而 hasColumn() 在 Laravel 12 下会真去查
     * 列信息（getColumnListing），逐商品调用等于把元数据查询乘上商品数。
     * 该列由本次迁移新增、进程生命周期内不会变，缓存一次即可。
     */
    private function hasStockSyncedAtColumn(): bool
    {
        return $this->hasStockSyncedAtColumn ??= Schema::hasColumn('products', 'stock_synced_at');
    }

    /**
     * 盖上库存同步时间戳。
     *
     * 直接走查询构造器而不是模型 save()：这里只关心一个时间列，不需要触发模型事件、
     * 也不该把 updated_at 一起改掉（那会让"商品最近修改时间"被同步任务污染）。
     */
    private function touchStockSyncedAt(Product $product): void
    {
        if (! $this->hasStockSyncedAtColumn()) {
            return;
        }

        DB::table('products')->where('id', (int) $product->id)->update(['stock_synced_at' => now()]);
    }

    /**
     * 库存同步的取数优先级与批量限制。
     *
     * 实测：上游库存必须逐商品查询（列表接口的 stock_control 不可信），473 个商品
     * 全量刷一次就是 473 个请求，容易被上游风控判成攻击。因此分批轮转，并让最需要
     * 新鲜度的商品排在前面：
     *   1. 从未同步过（stock_synced_at 为空）——必须先建立基线
     *   2. 已售罄或余量吃紧（0 <= stock <= 5）——最容易卖超，必须最勤
     *   3. 其它限量商品（stock > 5）
     *   4. 不限量商品（stock < 0）——值永远是 -1，最不需要刷
     * 同档内按最久未同步优先，保证轮转覆盖不会饿死任何商品。
     */
    private function applyStockSyncPriority(Builder $query, int $batchSize): void
    {
        if ($this->hasStockSyncedAtColumn()) {
            $query->orderByRaw('CASE WHEN stock_synced_at IS NULL THEN 0 ELSE 1 END')
                ->orderByRaw('CASE WHEN stock >= 0 AND stock <= 5 THEN 0 WHEN stock >= 0 THEN 1 ELSE 2 END')
                ->orderByRaw('CASE WHEN stock_synced_at IS NULL THEN 0 ELSE 1 END, stock_synced_at ASC');
        }

        $query->orderBy('id');

        if ($batchSize > 0) {
            $query->limit($batchSize);
        }
    }

    /**
     * 回写实时查询到的上游库存。
     *
     * 用 afterCommit 延迟：下单校验发生在事务内且商品已 lockForUpdate，直接 UPDATE
     * 会延长行锁持有时间、增加与库存扣减的冲突面；而在无事务的只读路径（商品详情页）
     * 上 afterCommit 会立即执行，两种场景都安全。
     *
     * 只在值真变化时写，避免每次浏览都产生无谓 UPDATE。
     */
    private function persistSyncedStock(Product $product, ?int $remoteStock): void
    {
        if ($remoteStock === null || ! $this->hasStockSyncedAtColumn()) {
            return;
        }

        $productId = (int) $product->id;
        $currentStock = (int) ($product->stock ?? -1);
        $changed = $currentStock !== $remoteStock;

        DB::afterCommit(function () use ($productId, $remoteStock, $changed): void {
            try {
                $payload = ['stock_synced_at' => now()];
                if ($changed) {
                    $payload['stock'] = $remoteStock;
                }

                DB::table('products')->where('id', $productId)->update($payload);
            } catch (\Throwable $exception) {
                // 回写是旁路优化，失败不能影响下单或页面渲染
                Log::warning('[商品库存] 回写上游库存失败', [
                    'product_id' => $productId,
                    'message' => $exception->getMessage(),
                ]);
            }
        });
    }

    /**
     * 把上游拉取失败归类成可安全展示给终端用户的文案。
     *
     * 固定文案「暂时无法获取上游库存」让用户和运维都看不出到底是上游挂了、
     * 超时还是认证失效，只能 SSH 翻日志。但也不能直接把上游异常原文透出：
     * 其中可能带上游地址、内网 IP、密钥片段，属于信息泄露。
     * 因此这里只按可判别的特征归类，真实细节仍只进日志。
     */
    private function buildUpstreamStockFailureMessage(\Throwable $exception): string
    {
        $message = $exception->getMessage();

        if (str_contains($message, '接口地址未配置') || str_contains($message, '未配置')) {
            return '商品的上游供应商尚未完成配置，暂时无法查询库存，请联系管理员';
        }

        if (str_contains($message, 'HTTP 401') || str_contains($message, 'HTTP 403')
            || str_contains($message, '未授权') || str_contains($message, '登录')) {
            return '商品的上游供应商认证失败，暂时无法查询库存，请联系管理员';
        }

        if (str_contains($message, 'HTTP 404')) {
            return '商品的上游接口暂时不可用，请稍后重试';
        }

        if (str_contains($message, 'HTTP 429')) {
            return '商品的上游供应商请求过于频繁，请稍后重试';
        }

        if (str_contains($message, 'Connection timed out') || str_contains($message, 'timed out')
            || str_contains($message, 'HTTP 504') || str_contains($message, 'HTTP 502')
            || str_contains($message, 'HTTP 522')) {
            return '商品的上游供应商响应超时，请稍后重试';
        }

        if (str_contains($message, 'cURL error') || str_contains($message, 'Could not resolve')
            || str_contains($message, 'Failed to connect')) {
            return '暂时无法连接商品的上游供应商，请稍后重试';
        }

        return '暂时无法获取上游库存，请稍后重试';
    }

    /**
     * 打上游取库存（定时同步专用，失败向上抛）。
     *
     * 与 loadSupplierRemoteStocks() 的区别只有一个：这里把「取不到」也当成异常，
     * 让定时任务按供应商整体记失败；实时路径需要区分「失败」与「这台上游没给值」，
     * 所以走下面的非抛出版本。
     *
     * @param  int[]  $supplierProductIds
     * @return array<int, int|null>
     */
    private function resolveSupplierRemoteStocks(Supplier $supplier, array $supplierProductIds): array
    {
        $result = $this->loadSupplierRemoteStocks($supplier, $supplierProductIds, true);

        if ($result['error'] instanceof \Throwable) {
            throw $result['error'];
        }

        if ($result['source'] === UpstreamStockCache::SOURCE_BACKOFF) {
            throw new BusinessException('暂时无法获取上游库存，请稍后重试', 50300, 503);
        }

        return $result['stocks'];
    }

    /**
     * 库存读取的唯一入口：是否允许打上游由调用方决定。
     *
     * $allowUpstreamFetch=false → 只读新鲜/陈旧缓存（浏览路径）；
     * $allowUpstreamFetch=true  → 缓存未命中才打上游，失败写入 60 秒退避窗口并把异常交回调用方。
     *
     * @param  int[]  $supplierProductIds
     * @return array{stocks: array<int, int|null>, source: string, error: \Throwable|null}
     */
    private function loadSupplierRemoteStocks(Supplier $supplier, array $supplierProductIds, bool $allowUpstreamFetch): array
    {
        $supplierId = (int) $supplier->id;

        $result = $allowUpstreamFetch
            ? $this->upstreamStockCache()->remember(
                $supplierId,
                $supplierProductIds,
                fn (array $ids): array => $this->fetchSupplierRemoteStocks($supplier, $ids)
            )
            : $this->upstreamStockCache()->read($supplierId, $supplierProductIds);

        // 售罄覆盖必须套在缓存之外：缓存里是上游原始值，覆盖按 TTL 自然过期，
        // 若写进缓存则上游补货后要等缓存过期才恢复，且缓存键按商品集合分片，
        // 单个商品售罄会连累同批其它商品的缓存条目。
        $result['stocks'] = $this->applyUpstreamStockShortageOverrides($supplierId, $result['stocks']);

        return $result;
    }

    private function fetchSupplierRemoteStocks(Supplier $supplier, array $supplierProductIds): array
    {
        // 供应商配置（含 syncSupplierBinding 的一次绑定写入）在一批里只解析一次：
        // 此前下面 fallback 分支又调了一次 resolveCatalogCapability()，同一批库存要跑两遍绑定同步。
        $catalogCapability = $this->resolveCatalogCapability($supplier);

        $configStocks = $catalogCapability->fetchBatchProductStocks($supplier, $supplierProductIds);
        $catalogProducts = [];
        $missingCatalogIds = collect($supplierProductIds)
            ->filter(fn (int $supplierProductId) => ! is_array($configStocks[$supplierProductId] ?? null))
            ->values()
            ->all();

        if ($missingCatalogIds !== []) {
            $missingCatalogLookup = array_fill_keys($missingCatalogIds, true);
            $catalog = $catalogCapability->getProductCatalog($supplier);
            $catalogProducts = collect($catalog['products'] ?? [])
                ->filter(fn ($item) => is_array($item) && isset($missingCatalogLookup[(int) ($item['id'] ?? 0)]))
                ->keyBy(fn (array $item) => (int) ($item['id'] ?? 0))
                ->all();
        }

        $remoteStocks = [];

        foreach ($supplierProductIds as $supplierProductId) {
            $remoteStocks[$supplierProductId] = $this->resolvePreferredRemoteStock(
                $configStocks[$supplierProductId] ?? null,
                $catalogProducts[$supplierProductId] ?? null
            );
        }

        return $remoteStocks;
    }

    /**
     * 上游库存拉取失败的留痕，按供应商 60 秒节流。
     *
     * strict 是前台下单路径，此前直接抛出且不记录，一次前台失败在日志里完全看不到痕迹。
     */
    private function logUpstreamStockFailure(Supplier $supplier, \Throwable $exception, bool $strict): void
    {
        $throttleKey = 'stock_log:detail_fail:'.$supplier->id;

        if (Cache::store('redis_volatile')->has($throttleKey)) {
            return;
        }

        Cache::store('redis_volatile')->put($throttleKey, true, now()->addSeconds(60));
        Log::warning('[商品库存] 拉取上游明细库存失败', [
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'strict' => $strict,
            'message' => $exception->getMessage(),
            'exception' => $exception::class,
        ]);
    }

    /**
     * 同一请求内复用商品 → 供应商解析结果（绑定时查询是 DB 查询）。
     *
     * @param  array<int, Supplier|null>  $cache
     */
    private function resolveProductSupplierCached(Product $product, array &$cache): ?Supplier
    {
        $productId = (int) $product->id;

        if (array_key_exists($productId, $cache)) {
            return $cache[$productId];
        }

        return $cache[$productId] = $this->resolveProductSupplier($product);
    }

    /**
     * 同一请求内复用供应商 → 是否具备商品目录能力（每次探测都要读一次上游插件绑定）。
     *
     * @param  array<int, bool>  $cache
     */
    private function supplierSupportsConsoleCatalog(Supplier $supplier, array &$cache): bool
    {
        $supplierId = (int) $supplier->id;

        if (array_key_exists($supplierId, $cache)) {
            return $cache[$supplierId];
        }

        return $cache[$supplierId] = $this->providerResolver
            ->resolveForSupplier($supplier)
            ->supports(ProvidesConsoleCatalog::class);
    }

    private function upstreamStockCache(): UpstreamStockCache
    {
        return $this->upstreamStockCache ??= app(UpstreamStockCache::class);
    }

    /**
     * 浏览路径命中的是陈旧/空缓存时，异步补一次该供应商的库存刷新。
     *
     * 三条硬要求：
     * - 不阻塞：只做一次 dispatch，绝不同步执行任务；
     * - 不影响响应：注册表解析、队列驱动、派发失败一律吞掉并留日志；
     * - 不改变返回值来源：本次仍用缓存/快照的值，刷新结果下一轮请求才可见。
     *
     * @param  array<int, string>  $sources  供应商 id → 本次库存值来源
     */
    private function requestBrowseStockRefresh(Product $product, array $sources): void
    {
        // 先用「值来源」做个零成本预判：新鲜命中或退避窗口内都不该推，省掉查绑定的开销。
        $refreshable = [UpstreamStockCache::SOURCE_STALE, UpstreamStockCache::SOURCE_EMPTY];
        if (array_intersect($refreshable, $sources) === []) {
            return;
        }

        // 只有真要推的时候才解析供应商：这一步要查上游绑定，不能给每个 /stock 请求都加上。
        $supplier = $this->resolveProductSupplier($product);

        if (! $supplier instanceof Supplier) {
            return;
        }

        if (! in_array($sources[(int) $supplier->id] ?? null, $refreshable, true)) {
            return;
        }

        // 同步驱动下 dispatch() 会在当前请求里直接执行整批同步（最长 900 秒），
        // 那就不是「异步」了：宁可等下一个心跳槽，也不能把商品页钉住。
        if (in_array((string) config('queue.default', 'sync'), ['sync', 'null'], true)) {
            return;
        }

        $cache = $this->upstreamStockCache();

        // 距上次成功取数还不到 60 秒：刚同步过，不用补。
        if (! $cache->refreshRequestDue((int) $supplier->id)) {
            return;
        }

        // 60 秒内同一供应商只推一次；抢不到说明别的请求已经在推，直接跳过。
        if (! $cache->claimRefreshRequest((int) $supplier->id)) {
            return;
        }

        try {
            $taskKey = $this->resolveStockRefreshTaskKey($supplier);

            if ($taskKey === null) {
                return;
            }

            RunHeartbeatTaskJob::dispatch($taskKey, null, null, null, self::STOCK_REFRESH_JOB_SOURCE);
        } catch (\Throwable $exception) {
            Log::warning('[商品库存] 浏览路径触发后台刷新失败', [
                'product_id' => (int) $product->id,
                'supplier_id' => (int) $supplier->id,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    /** 补刷与两个核心定时任务共用归属，插件未接管时走核心任务。 */
    private function resolveStockRefreshTaskKey(Supplier $supplier): ?string
    {
        $registry = app(HeartbeatTaskRegistry::class);
        $providerKey = trim((string) ($supplier->provider_key ?? ''));

        return $registry->upstreamSyncTasks()[$providerKey]
            ?? ($registry->supports(self::STOCK_SYNC_TASK_KEY) ? self::STOCK_SYNC_TASK_KEY : null);
    }

    private function findSaleProductForStock(int $productId): ?Product
    {
        return $this->saleProductQuery()
            ->select([
                'id',
                'product_group_id',
                'stock',
            ])
            ->whereKey($productId)
            ->first();
    }

    private function resolveRemoteCatalogStock(array $remoteProduct): int
    {
        if (array_key_exists('stock', $remoteProduct)) {
            return (int) $remoteProduct['stock'];
        }

        if ((int) ($remoteProduct['stock_control'] ?? 0) !== 1) {
            return -1;
        }

        $qty = $remoteProduct['qty'] ?? null;
        if ($qty === null || $qty === '' || ! is_numeric($qty)) {
            return 0;
        }

        return max((int) $qty, 0);
    }

    private function resolvePreferredRemoteStock(?array $configStock, mixed $catalogProduct): ?int
    {
        if (is_array($configStock) && array_key_exists('stock', $configStock)) {
            return (int) $configStock['stock'];
        }

        if (is_array($catalogProduct)) {
            return $this->resolveRemoteCatalogStock($catalogProduct);
        }

        return null;
    }

    private function resolveLiveStockValue(int $localStock, ?int $remoteStock, int $reservedCount, bool $preferUpstream): int
    {
        if (! $preferUpstream || $remoteStock === null) {
            return $localStock;
        }

        if ($remoteStock < 0) {
            return $localStock >= 0 ? $localStock : -1;
        }

        return max($remoteStock - max($reservedCount, 0), 0);
    }

    private function buildBatchSyncSkippedItem(int $productId, ?Product $product, string $reason): array
    {
        $supplier = $product instanceof Product ? $this->resolveProductSupplier($product) : null;

        return [
            'status' => 'skipped',
            'product_id' => $productId,
            'product_name' => $product instanceof Product ? (string) $product->name : '',
            'supplier_id' => $supplier instanceof Supplier ? (int) $supplier->id : 0,
            'supplier_name' => $supplier instanceof Supplier ? (string) ($supplier->name ?? '') : '',
            'updated_fields' => [],
            'reason' => $reason,
        ];
    }

    private function prefetchImportedConfigOptions(Supplier $supplier, array $supplierProductIds): array
    {
        $normalizedSupplierProductIds = collect($supplierProductIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $supplierProductId) => $supplierProductId > 0)
            ->unique()
            ->values()
            ->all();

        if ($normalizedSupplierProductIds === []) {
            return [];
        }

        try {
            $templates = $this->resolveCatalogCapability($supplier)->fetchBatchProductConfigOptions($supplier, $normalizedSupplierProductIds);
        } catch (\Throwable $exception) {
            Log::warning('[商品同步] 批量拉取上游配置项失败', [
                'supplier_id' => (int) $supplier->id,
                'upstream_product_ids' => $normalizedSupplierProductIds,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return [];
        }

        $result = [];

        foreach ($normalizedSupplierProductIds as $supplierProductId) {
            $result[$supplierProductId] = $this->normalizeImportedConfigOptions($templates[$supplierProductId] ?? []);
        }

        return $result;
    }

    private function syncSingleSupplierProduct(
        Product $product,
        array $catalogProducts,
        array $remoteConfigOptions,
        bool $syncPricing,
        bool $syncConfigOptions,
        bool $syncConfigPricing,
        bool $syncTrial = false,
    ): array {
        $supplierProductId = $this->resolveProductUpstreamProductId($product);
        $supplier = $this->resolveProductSupplier($product);

        if (! $supplier instanceof Supplier) {
            return $this->buildBatchSyncSkippedItem((int) $product->id, $product, '商品未绑定供应商');
        }

        $payload = [];
        $updatedFields = [];

        if ($syncPricing) {
            $remoteProduct = $catalogProducts[$supplierProductId] ?? null;
            if (! is_array($remoteProduct)) {
                return $this->buildBatchSyncSkippedItem((int) $product->id, $product, '未找到对应的上游商品');
            }

            $provider = $this->providerResolver->resolveForSupplier($supplier);
            if ($provider->supports(ProvidesManagedProductImport::class)) {
                // 受托管的固定套餐只按本站月价补齐缺失周期，不覆盖已有售价与采购上限。
                $managed = $provider->require(ProvidesManagedProductImport::class);
                $current = $product->pricing;
                $completed = $managed instanceof ProvidesManagedProductImport ? $managed->completePricing($current) : $current;
                if ($completed !== $current) {
                    $payload['pricing'] = $completed;
                    $updatedFields[] = 'pricing';
                }

                $remoteStock = $this->resolveRemoteCatalogStock($remoteProduct);
                if ($remoteStock !== (int) ($product->stock ?? 0)) {
                    $payload['stock'] = $remoteStock;
                    $updatedFields[] = 'stock';
                }

                // 跳过下方通用上游改价逻辑，把流程交给配置项/试用同步。
                $syncPricing = false;
            }
        }

        if ($syncPricing) {
            $remoteProduct = $catalogProducts[$supplierProductId] ?? null;
            if (! is_array($remoteProduct)) {
                return $this->buildBatchSyncSkippedItem((int) $product->id, $product, '未找到对应的上游商品');
            }

            $pricing = $this->buildImportedPricing($remoteProduct);
            if ($pricing === []) {
                // 弹性商品上游没有基础月价（价格全在配置项里）：写零价，让起始价回落
                // 到配置项推导。以前这里直接跳过「上游商品缺少可导入价格」，等于上游
                // 调价后本地永远不更新这条商品的价格。
                $pricing = $this->buildZeroPricing();
            }

            if ($pricing !== $this->normalizePricing($product->pricing)) {
                $payload['pricing'] = $pricing;
                $updatedFields[] = 'pricing';
            }

            $remoteStock = $this->resolveRemoteCatalogStock($remoteProduct);
            if ($remoteStock !== (int) ($product->stock ?? 0)) {
                $payload['stock'] = $remoteStock;
                $updatedFields[] = 'stock';
            }

        }

        // 试用独立开关：试用价/时长/资格随上游 catalog 的 ontrial_* 一起更新，
        // 上游关了试用本地不再白送。条件判断放分支内：/cart/all 类上游的
        // catalog 条目没有 ontrial 字段时 buildImportedTrialPayload 返回全关，
        // 勾了同步试用却拉不到试用信息的上游（如旧版魔方）不会误关本地试用。
        if ($syncTrial && array_key_exists('ontrial', $catalogProducts[$supplierProductId] ?? [])) {
            $trialPayload = $this->buildImportedTrialPayload($catalogProducts[$supplierProductId] ?? []);
            $localTrial = [
                'trial_enabled' => (int) ($product->trial_enabled ?? 0),
                'trial_days' => (int) ($product->trial_days ?? 0),
                'trial_price' => number_format((float) ($product->trial_price ?? 0), 2, '.', ''),
                'trial_once_per_user' => (int) ($product->trial_once_per_user ?? 1),
                'trial_cycle_type' => $product->trialCycleType(),
                'trial_max_per_user' => $product->trialMaxPerUser(),
                'trial_num_rule' => (int) ($product->trial_num_rule ?? 0),
                // cast 已是 list，直接取；PHPStan 对恒 list 的 array_values 报冗余
                'trial_conditions' => (array) ($product->trial_conditions ?? []),
            ];
            $sortedLocal = $localTrial;
            $sortedRemote = $trialPayload;
            sort($sortedLocal['trial_conditions']);
            sort($sortedRemote['trial_conditions']);
            if ($sortedLocal !== $sortedRemote) {
                $payload = array_merge($payload, $trialPayload);
                $updatedFields[] = 'trial';
            }
        }

        if ($syncConfigOptions || $syncConfigPricing) {
            $normalizedRemoteConfigOptions = $this->normalizeImportedConfigOptions(
                $remoteConfigOptions[$supplierProductId] ?? []
            );
            $localConfigOptions = $this->normalizeConfigOptions($product->config_options);

            if ($normalizedRemoteConfigOptions !== []) {
                // 即使选择「同步上游定价」，也要把商家的 markup 加价策略带回来：
                // 该字段是本地后台配置的经营策略，上游目录不提供，覆盖会静默清空商家定价。
                $mergedConfigOptions = $syncConfigPricing
                    ? $this->carryOverLocalMarkup($localConfigOptions, $normalizedRemoteConfigOptions)
                    : $this->mergeConfigOptionsPreservingPricing($localConfigOptions, $normalizedRemoteConfigOptions);

                if ($mergedConfigOptions !== $localConfigOptions) {
                    $payload['config_options'] = $mergedConfigOptions;
                    $updatedFields[] = 'config_options';
                }
            }
        }

        if ($payload === []) {
            return [
                'status' => 'skipped',
                'updated_fields' => [],
                'reason' => '当前商品无需更新',
            ];
        }

        $this->persistProductWithStructuredSync($product, $payload);

        return [
            'status' => 'synced',
            'updated_fields' => $updatedFields,
            'reason' => '',
        ];
    }

    private function productNeedsUpstreamFinalize(Product $product, bool $syncConfigOptions): bool
    {
        $supplier = $this->resolveProductSupplier($product);
        if (! $supplier instanceof Supplier) {
            return false;
        }

        if ((int) ($product->auto_setup ?? 0) !== 1) {
            return true;
        }

        if (! $syncConfigOptions) {
            return false;
        }

        return true;
    }

    private function buildFinalizeUpstreamSkippedItem(Product $product, string $reason): array
    {
        $supplier = $this->resolveProductSupplier($product);

        return [
            'status' => 'skipped',
            'product_id' => (int) $product->id,
            'product_name' => (string) $product->name,
            'supplier_id' => $supplier instanceof Supplier ? (int) $supplier->id : 0,
            'supplier_name' => $supplier instanceof Supplier ? (string) ($supplier->name ?? '') : '',
            'upstream_product_id' => $this->resolveProductUpstreamProductId($product),
            'reason' => $reason,
        ];
    }

    /**
     * 「同步上游定价」路径下搬运本地 markup。
     *
     * 该路径按语义会用远端配置整体替换本地定价（含 pricing），但 markup 是商家
     * 在后台手工配置的加价策略、与上游定价无关，必须保留，否则同步一次就清空。
     *
     * @param  array<int, array<string, mixed>>  $localConfigOptions
     * @param  array<int, array<string, mixed>>  $remoteConfigOptions
     * @return array<int, array<string, mixed>>
     */
    private function carryOverLocalMarkup(array $localConfigOptions, array $remoteConfigOptions): array
    {
        $localMap = collect($localConfigOptions)
            ->filter(fn ($item) => is_array($item))
            ->keyBy(fn (array $item, int $index) => $this->resolveConfigOptionKey($item, $index));

        return collect($remoteConfigOptions)
            ->filter(fn ($item) => is_array($item))
            ->map(function (array $remoteOption, int $index) use ($localMap) {
                $localOption = $localMap->get($this->resolveConfigOptionKey($remoteOption, $index));

                if (is_array($localOption) && array_key_exists('markup', $localOption)) {
                    $remoteOption['markup'] = $localOption['markup'];
                }

                return $remoteOption;
            })
            ->values()
            ->all();
    }

    private function mergeConfigOptionsPreservingPricing(array $localConfigOptions, array $remoteConfigOptions): array
    {
        $localMap = collect($localConfigOptions)
            ->filter(fn ($item) => is_array($item))
            ->keyBy(fn (array $item, int $index) => $this->resolveConfigOptionKey($item, $index));

        return collect($remoteConfigOptions)
            ->filter(fn ($item) => is_array($item))
            ->map(function (array $remoteOption, int $index) use ($localMap) {
                $key = $this->resolveConfigOptionKey($remoteOption, $index);
                $localOption = $localMap->get($key);

                if (! is_array($localOption)) {
                    return $remoteOption;
                }

                $mergedOption = $remoteOption;

                if (array_key_exists('pricing', $localOption)) {
                    $mergedOption['pricing'] = $localOption['pricing'];
                }

                if (array_key_exists('default_value', $localOption)) {
                    $mergedOption['default_value'] = $localOption['default_value'];
                }

                // markup 是商家在本地后台配置的加价策略，上游目录不提供，
                // 不同步就会被远端配置覆盖清空，导致商家加价静默失效。
                if (array_key_exists('markup', $localOption)) {
                    $mergedOption['markup'] = $localOption['markup'];
                }

                // hidden=1 是商家在后台把某个配置项下架（不展示、不计价）的运营决定，
                // 上游目录里没有本地运营状态。不保留它，每晚的配置同步都会把
                // 已下架的配置项重新放出来，连带其加价重新参与计价。
                // 只做「本地已下架则保持下架」的单向合并：上游自行下架的配置项
                // 仍按远端走，商家取消下架后也不会被这条规则拦回去。
                if ((int) ($localOption['hidden'] ?? 0) === 1) {
                    $mergedOption['hidden'] = 1;
                }

                $localSubMap = collect($localOption['sub'] ?? [])
                    ->filter(fn ($sub) => is_array($sub))
                    ->keyBy(fn (array $sub, int $subIndex) => $this->resolveConfigSubOptionKey($sub, $subIndex));

                $mergedOption['sub'] = collect($remoteOption['sub'] ?? [])
                    ->filter(fn ($sub) => is_array($sub))
                    ->map(function (array $remoteSub, int $subIndex) use ($localSubMap) {
                        $localSub = $localSubMap->get($this->resolveConfigSubOptionKey($remoteSub, $subIndex));
                        if (! is_array($localSub)) {
                            return $remoteSub;
                        }

                        if (array_key_exists('pricing', $localSub)) {
                            $remoteSub['pricing'] = $localSub['pricing'];
                        }

                        return $remoteSub;
                    })
                    ->values()
                    ->all();

                return $mergedOption;
            })
            ->values()
            ->all();
    }

    /**
     * 弹性商品的「最低配置月价」：拉一次上游配置项，按每个可见分组的最低月价求和。
     *
     * 拉取失败或无配置项时返回 0.0——调用方据此决定是否跳过，不在这里抛异常，
     * 否则一个商品的配置项接口抖动会打断整批对接。
     */
    private function resolveImportedMinConfigMonthly(
        Supplier $supplier,
        int $supplierProductId,
        array $supplierProduct
    ): float {
        try {
            $options = $this->resolveImportedConfigOptions($supplier, $supplierProduct, []);
        } catch (\Throwable $exception) {
            Log::warning('[商品批量对接] 拉取配置项失败，无法按最低配置定价', [
                'supplier_id' => (int) $supplier->id,
                'upstream_product_id' => $supplierProductId,
                'product_name' => (string) ($supplierProduct['name'] ?? ''),
                'message' => $exception->getMessage(),
            ]);

            return 0.0;
        }

        return $this->startingPriceResolver()->resolveMinConfigMonthly($options);
    }

    /**
     * 全周期零价矩阵：上游把价格全放在配置项里（弹性商品）时用。
     *
     * 返回零价而不是空数组，是为了让商品仍能导入与同步；起始价由
     * ProductStartingPriceResolver 回落到配置项推导（它会跳过 0 值）。
     * 不要在这里写「配置合计」——那个数字会被当成商品基础价，
     * 与明细里的配置项重复相加（上游 2.00 的成本会被报成 3.10）。
     *
     * @return array<string, string>
     */
    private function buildZeroPricing(): array
    {
        $pricing = [];

        foreach (array_keys(self::IMPORT_PRICING_MONTHS) as $cycle) {
            $pricing[$cycle] = '0.00';
        }

        return $pricing;
    }

    private function startingPriceResolver(): ProductStartingPriceResolver
    {
        return $this->startingPriceResolver ??= app(ProductStartingPriceResolver::class);
    }

    private function buildImportedPricing(array $supplierProduct): array
    {
        $monthlyBasePrice = $this->resolveMonthlyBaseAmount(
            $supplierProduct['monthly_price'] ?? null,
            $supplierProduct['product_price'] ?? null,
            $supplierProduct['billingcycle'] ?? ''
        );

        if ($monthlyBasePrice === null) {
            return [];
        }

        // 上游金额是两位小数字符串（如 '19.99'）。周期换算先转为“分”整数再相乘，
        // 避免浮点乘法（如 19.99 * 12 = 239.87999...）在边界产生一分钱误差。
        $monthlyBaseCents = (int) round(((float) $monthlyBasePrice) * 100);
        $pricing = [];

        foreach (self::IMPORT_PRICING_MONTHS as $cycle => $months) {
            $pricing[$cycle] = number_format($monthlyBaseCents * $months / 100, 2, '.', '');
        }

        return $pricing;
    }

    private function resolveConfigOptionKey(array $option, int $index): string
    {
        $field = trim((string) ($option['field'] ?? ''));
        if ($field !== '') {
            return 'field:'.$field;
        }

        $name = trim((string) ($option['name'] ?? ''));
        if ($name !== '') {
            return 'name:'.$name;
        }

        return 'index:'.$index;
    }

    private function resolveConfigSubOptionKey(array $subOption, int $index): string
    {
        $id = (int) ($subOption['id'] ?? 0);
        if ($id > 0) {
            return 'id:'.$id;
        }

        $value = trim((string) ($subOption['option_name_first'] ?? $subOption['option_name'] ?? ''));
        if ($value !== '') {
            return 'value:'.$value;
        }

        return 'index:'.$index;
    }

    private function normalizeImportedAmount(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $amount = (float) $value;

        return $amount > 0 ? number_format($amount, 2, '.', '') : null;
    }

    private function resolveMonthlyBaseAmount(mixed $monthlyCandidate, mixed $productPriceCandidate, mixed $billingCycle): ?float
    {
        $monthlyAmount = $this->normalizeImportedAmount($monthlyCandidate);
        if ($monthlyAmount !== null) {
            return (float) $monthlyAmount;
        }

        $productPrice = $this->normalizeImportedAmount($productPriceCandidate);
        if ($productPrice === null) {
            return null;
        }

        $months = $this->resolveBillingCycleMonths($billingCycle);
        if ($months <= 0) {
            return null;
        }

        return round(((float) $productPrice) / $months, 2);
    }

    private function mapSupplierBillingCycle(mixed $billingCycle): string
    {
        return match (strtolower(trim((string) $billingCycle))) {
            'free', 'monthly' => 'monthly',
            'quarterly' => 'quarterly',
            'semiannually', 'semi-annually', 'semi_annual', 'semi' => 'semiannually',
            'annually', 'yearly' => 'annually',
            'biennially', 'biennial' => 'biennially',
            'triennially', 'triennial' => 'triennially',
            'onetime', 'one_time', 'once' => 'onetime',
            default => 'monthly',
        };
    }

    private function resolveBillingCycleMonths(mixed $billingCycle): int
    {
        $cycle = $this->mapSupplierBillingCycle($billingCycle);

        return self::IMPORT_PRICING_MONTHS[$cycle] ?? 1;
    }

    private function resolveImportedChildGroupName(array $supplierProduct): string
    {
        foreach (['group_label', 'group_name', 'first_group_name'] as $key) {
            $value = trim((string) ($supplierProduct[$key] ?? ''));
            if ($value !== '') {
                return mb_substr($value, 0, 100);
            }
        }

        return '默认子菜单';
    }

    private function resolveImportedConfigOptions(
        Supplier $supplier,
        array $supplierProduct,
        array $fallback = [],
        ?ProvidesManagedProductImport $managedCatalog = null
    ): array {
        $supplierProductId = (int) ($supplierProduct['id'] ?? 0);
        if ($supplierProductId <= 0) {
            return $fallback;
        }

        try {
            $template = ($managedCatalog ?? $this->resolveCatalogCapability($supplier))->getProductConfigTemplate($supplier, $supplierProductId);
            $configOptions = $this->normalizeImportedConfigOptions($template['config_options'] ?? []);

            return $configOptions !== [] ? $configOptions : $fallback;
        } catch (\Throwable $exception) {
            Log::warning('[商品批量对接] 自动拉取配置项失败', [
                'supplier_id' => $supplier->id,
                'upstream_product_id' => $supplierProductId,
                'message' => $exception->getMessage(),
            ]);

            return $fallback;
        }
    }

    private function resolveCatalogCapability(Supplier $supplier): object
    {
        $this->upstreamBindingWriter()->syncSupplierBinding($supplier);

        return $this->providerResolver
            ->resolveForSupplier($supplier)
            ->require(ProvidesConsoleCatalog::class, '当前供应商不支持商品目录同步');
    }

    private function normalizeImportedConfigOptions(mixed $configOptions): array
    {
        $items = $this->normalizeConfigOptions($configOptions);

        return collect($items)
            ->map(function (array $item, int $index) {
                $normalized = $item;
                $normalized['sort_order'] = (int) ($item['sort_order'] ?? $item['order'] ?? ($index + 1));
                $normalized['required'] = (int) ($item['required'] ?? 0);
                $normalized['hidden'] = (int) ($item['hidden'] ?? 0);
                $normalized['allow_upgrade'] = (int) ($item['allow_upgrade'] ?? 0);
                $normalized['allow_promo_code'] = array_key_exists('allow_promo_code', $item)
                    ? (int) $item['allow_promo_code']
                    : 1;
                $normalized['parameter'] = trim((string) ($item['parameter'] ?? $this->buildImportedConfigParameter($item)));
                $normalized['sub'] = $this->normalizeImportedConfigSubOptions($item['sub'] ?? []);

                return $normalized;
            })
            ->values()
            ->all();
    }

    private function normalizeImportedConfigSubOptions(mixed $subOptions): array
    {
        if (! is_array($subOptions)) {
            return [];
        }

        return collect($subOptions)
            ->filter(fn ($sub) => is_array($sub))
            ->map(function (array $sub, int $index) {
                $pricing = $this->normalizeImportedSubPricing($sub['pricing'] ?? $sub['pricings'] ?? []);
                $optionName = trim((string) ($sub['option_name'] ?? $sub['version'] ?? ''));
                $optionNameFirst = trim((string) ($sub['option_name_first'] ?? ''));

                if ($optionNameFirst === '') {
                    $optionNameFirst = $optionName !== '' ? $optionName : (string) ($sub['id'] ?? '');
                }

                return array_merge($sub, [
                    'option_name' => $optionName,
                    'option_name_first' => $optionNameFirst,
                    'hidden' => (int) ($sub['hidden'] ?? 0),
                    'sort_order' => (int) ($sub['sort_order'] ?? $sub['order'] ?? $index),
                    'qty_minimum' => (int) ($sub['qty_minimum'] ?? 0),
                    'qty_maximum' => (int) ($sub['qty_maximum'] ?? 0),
                    'pricing' => $pricing,
                ]);
            })
            ->values()
            ->all();
    }

    private function normalizeImportedSubPricing(mixed $pricing): array
    {
        $pricingData = [];

        if (is_array($pricing)) {
            $pricingData = isset($pricing[0]) && is_array($pricing[0])
                ? (array) $pricing[0]
                : $pricing;
        }

        $directPricing = $this->normalizePricing($this->normalizeImportedPricingKeys($pricingData));
        if ($directPricing !== []) {
            return $directPricing;
        }

        $monthlyBasePrice = $this->resolveMonthlyBaseAmount(
            $pricingData['monthly'] ?? null,
            $this->resolveFirstAvailablePricingValue($pricingData),
            $this->resolveFirstAvailablePricingCycle($pricingData)
        );

        if ($monthlyBasePrice === null) {
            return [];
        }

        $normalized = [];
        foreach (self::IMPORT_PRICING_MONTHS as $cycle => $months) {
            $normalized[$cycle] = number_format($monthlyBasePrice * $months, 2, '.', '');
        }

        return $normalized;
    }

    private function normalizeImportedPricingKeys(array $pricingData): array
    {
        $normalized = [];
        $cycleMap = [
            'hour' => 'hour',
            'day' => 'day',
            'ontrial' => 'ontrial',
            'monthly' => 'monthly',
            'quarterly' => 'quarterly',
            'semiannually' => 'semiannually',
            'annually' => 'annually',
            'biennially' => 'biennially',
            'triennially' => 'triennially',
            'fourly' => 'fourly',
            'fively' => 'fively',
            'sixly' => 'sixly',
            'sevenly' => 'sevenly',
            'eightly' => 'eightly',
            'ninely' => 'ninely',
            'tenly' => 'tenly',
            'onetime' => 'one_time',
            'one_time' => 'one_time',
        ];

        foreach ($cycleMap as $source => $target) {
            if (! array_key_exists($source, $pricingData)) {
                continue;
            }

            $normalized[$target] = $pricingData[$source];
        }

        return $normalized;
    }

    private function resolveFirstAvailablePricingValue(array $pricingData): mixed
    {
        foreach (array_keys(self::IMPORT_PRICING_MONTHS) as $cycle) {
            if (($pricingData[$cycle] ?? null) !== null && $pricingData[$cycle] !== '') {
                return $pricingData[$cycle];
            }
        }

        foreach (['biennially', 'triennially', 'onetime', 'onetime_fee', 'yearly'] as $cycle) {
            if (($pricingData[$cycle] ?? null) !== null && $pricingData[$cycle] !== '') {
                return $pricingData[$cycle];
            }
        }

        return null;
    }

    private function resolveFirstAvailablePricingCycle(array $pricingData): string
    {
        foreach (array_keys(self::IMPORT_PRICING_MONTHS) as $cycle) {
            if (($pricingData[$cycle] ?? null) !== null && $pricingData[$cycle] !== '') {
                return $cycle;
            }
        }

        foreach (['biennially', 'triennially', 'onetime', 'onetime_fee', 'yearly'] as $cycle) {
            if (($pricingData[$cycle] ?? null) !== null && $pricingData[$cycle] !== '') {
                return $cycle;
            }
        }

        return 'monthly';
    }

    private function buildImportedConfigParameter(array $item): string
    {
        if (! is_array($item['sub'] ?? null)) {
            return '';
        }

        return collect($item['sub'])
            ->filter(fn ($sub) => is_array($sub) && (int) ($sub['hidden'] ?? 0) !== 1)
            ->map(function (array $sub) {
                $value = trim((string) ($sub['option_name_first'] ?? $sub['option_name'] ?? $sub['id'] ?? ''));
                $label = trim((string) ($sub['version'] ?? $sub['option_name'] ?? $sub['option_name_first'] ?? $sub['id'] ?? ''));

                return $value !== '' ? "{$value}|{$label}" : '';
            })
            ->filter()
            ->implode(',');
    }

    private function resolveImportedFirstProductGroup(string $productType, int $firstProductGroupId): FirstProductGroup
    {
        $query = FirstProductGroup::query();
        $group = $firstProductGroupId > 0
            ? $query->whereKey($firstProductGroupId)->first()
            : $query->where('code', $productType)->first();

        throw_if(! $group instanceof FirstProductGroup, new BusinessException('目标一级分组不存在'));
        throw_if(
            trim((string) $group->code) !== $productType,
            new BusinessException('目标一级分组与商品类型不匹配')
        );

        return $group;
    }

    private function resolveImportedSecondProductGroup(
        FirstProductGroup $firstGroup,
        int $secondProductGroupId,
        ?string $secondProductGroupName
    ): SecondProductGroup {
        if ($secondProductGroupId > 0) {
            $group = SecondProductGroup::query()->whereKey($secondProductGroupId)->first();
            throw_if(! $group instanceof SecondProductGroup, new BusinessException('目标二级分组不存在'));
            throw_if(
                (int) $group->first_product_group_id !== (int) $firstGroup->id,
                new BusinessException('目标二级分组不属于所选一级分组')
            );

            return $group;
        }

        $name = TextSanitizer::nullable((string) $secondProductGroupName) ?: '默认分类';

        return $this->resolveOrCreateImportedSecondProductGroup($firstGroup, $name);
    }

    private function resolveImportedThirdProductGroup(
        SecondProductGroup $secondGroup,
        int $thirdProductGroupId,
        ?string $thirdProductGroupName
    ): ?ThirdProductGroup {
        if ($thirdProductGroupId > 0) {
            $group = ThirdProductGroup::query()->whereKey($thirdProductGroupId)->first();
            throw_if(! $group instanceof ThirdProductGroup, new BusinessException('目标三级分组不存在'));
            throw_if(
                (int) $group->second_product_group_id !== (int) $secondGroup->id,
                new BusinessException('目标三级分组不属于所选二级分组')
            );

            return $group;
        }

        $name = TextSanitizer::nullable((string) $thirdProductGroupName);

        return $name !== null ? $this->resolveOrCreateImportedThirdProductGroup($secondGroup, $name) : null;
    }

    /**
     * @return array{product_type:string,service_type_code:string,product_group_id:int}
     */
    private function buildImportedTargetHierarchy(
        FirstProductGroup $firstGroup,
        SecondProductGroup $secondGroup,
        ThirdProductGroup $thirdGroup
    ): array {
        $productType = ProductType::businessValueForFirstGroup($firstGroup, $firstGroup->code);

        return [
            'product_type' => $productType,
            'service_type_code' => $productType,
            'product_group_id' => (int) $thirdGroup->id,
        ];
    }

    private function resolveImportedBatchConfigOptions(
        Supplier $supplier,
        array $supplierProduct,
        bool $syncConfigOptions,
        mixed $fallbackConfigOptions,
        ?ProvidesManagedProductImport $managedCatalog = null
    ): array {
        $fallback = $this->normalizeConfigOptions($fallbackConfigOptions);
        // 本地还没有任何配置项时，即使没勾「同步配置项」也尽力拉一次：
        // 空壳商品在后台/控制台会退化成「未配置规格 #ID」，等同于上游数据没下来。
        // 已手工配过配置项的仍尊重开关，避免覆盖本地定价。
        if (! $syncConfigOptions && $fallback !== []) {
            return $fallback;
        }

        return $this->resolveImportedConfigOptions($supplier, $supplierProduct, $fallback, $managedCatalog);
    }

    private function buildBulkConnectProductPayload(
        Supplier $supplier,
        array $targetHierarchy,
        array $supplierProduct,
        string $productType,
        array $pricing,
        int $defaultStatus,
        int $defaultAutoSetup,
        array $configOptions
    ): array {
        $name = TextSanitizer::nullable((string) ($supplierProduct['name'] ?? ''));
        throw_if($name === null, new BusinessException('上游商品名称不能为空'));
        $purchaseRequires = $this->buildImportedPurchaseRequires($name);
        $this->upstreamBindingWriter()->syncSupplierBinding($supplier);
        $providerKey = $this->providerResolver->resolveForSupplier($supplier)->key();

        return [
            'name' => $name,
            // products 表没有 name 列，Product::setNameAttribute() 会把 name 原样丢掉。
            // 不同步到 custom_display_name 的话，导入出来的商品在列表里只会显示
            // 「未配置规格 #ID」（ProductDisplayNameResolver 派生不出 CPU/内存时的兜底文案）。
            'custom_display_name' => $name,
            'product_type' => ProductType::normalizeBusinessValue($productType),
            'service_type_code' => (string) $targetHierarchy['service_type_code'],
            'product_group_id' => (int) $targetHierarchy['product_group_id'],
            'pricing' => $pricing,
            'setup_fee' => $this->normalizeImportedAmount($supplierProduct['setup_fee'] ?? null) ?? '0.00',
            'config_options' => $configOptions,
            'purchase_requires' => $purchaseRequires,
            // 上游商品描述（HTML 片段）在此之前从未导入，前台只能按规格猜一段描述，
            // 与上游商品页文案不一致。这里解码实体、补列表容器并过白名单后落库；
            // 之后同步只补空描述，不覆盖商家在后台改过的描述。
            'description' => app(ProductDescriptionService::class)->normalizeUpstreamHtml($supplierProduct['description'] ?? null) ?: null,
            'stock' => $this->resolveRemoteCatalogStock($supplierProduct),
            'status' => $defaultStatus,
            'sort_order' => 0,
            'auto_setup' => $defaultAutoSetup,
            // 上游试用：catalog 里 ontrial=1 才视为可试用，时长按天/小时归一——
            // 本地只支持按天（trial_days），上游按小时给的最小折算 1 天。
            ...$this->buildImportedTrialPayload($supplierProduct),
            'upstream_binding' => [
                'provider_key' => $providerKey !== null && trim($providerKey) !== '' ? trim($providerKey) : null,
                'supplier_id' => (int) $supplier->id,
                'upstream_product_id' => (int) ($supplierProduct['id'] ?? 0),
            ],
        ];
    }

    /**
     * 上游试用 → 本地 trial_* 列（对齐魔方 pay_type 的试用口径）。
     *
     * 上游用 ontrial / ontrial_cycle / ontrial_cycle_type / ontrial_price /
     * ontrial_max_per_user / ontrial_conditions 表达试用，本地逐项落库：
     *   - 时长保留上游单位（day / hour），不再折算成天；
     *   - 台数与资格条件一并带下来，拿不到时按魔方默认「每人 1 台、无额外条件」；
     *   - 上游没给 ontrial=1 时一律关闭，不在导入时「猜」试用。
     *
     * @param  array<string, mixed>  $supplierProduct
     * @return array<string, mixed>
     */
    /**
     * 上游「每人试用台数」归一（对齐魔方 pay_ontrial_num）。
     *
     * 语义与本地一致：-1 = 不限、0 = 不允许试用、1..上限 = 每人上限。
     * 上游常用极大值（本家实测 9999999999）表达「不限」，直接透传会超出
     * products.trial_max_per_user（int，管理端校验上限 1000）触发
     * SQLSTATE[22003]/1264，整批同步中断。超上限一律归一为 -1（不限）。
     */
    public static function normalizeImportedTrialMaxPerUser(mixed $raw): int
    {
        if (! is_numeric($raw)) {
            return 1;
        }

        $value = (int) $raw;

        if ($value > self::TRIAL_MAX_PER_USER_CAP) {
            return -1;
        }

        // 小于 -1 的负数没有语义，按「默认 1 台/人」处理，避免意外放开
        return $value < -1 ? 1 : $value;
    }

    private function buildImportedTrialPayload(array $supplierProduct): array
    {
        $rawPrice = $this->normalizeImportedAmount($supplierProduct['ontrial_price'] ?? null);
        $price = $rawPrice ?? '0.00';
        // 上游 ontrial=-1（或未填）表示「没有配置试用价」，不是 0 元免费试用。
        // 之前这里把未配置回落成 0.00：本地凭空多出「试用 N 天 ¥0.00」，
        // 客户下了 0 元单却因为零元单没有支付入口卡住（生产商品 2049）。
        // 没有明确正试用价就不导试用；站点不卖 0 元。
        $hasPrice = $rawPrice !== null && (float) $rawPrice > 0;
        $enabled = (int) ($supplierProduct['ontrial'] ?? 0) === 1 && $hasPrice;
        $duration = max((int) ($supplierProduct['ontrial_cycle'] ?? 0), 0);
        $cycleType = strtolower(trim((string) ($supplierProduct['ontrial_cycle_type'] ?? 'day')));
        $cycleType = $cycleType === 'hour' ? 'hour' : 'day';
        $days = $duration;
        // 台数：上游给了 max_per_user 就按它（-1 不限），否则按魔方默认 1 台/人。
        // 必须归一：上游常用极大值（生产实测 9999999999）表达「不限」，原样落库会
        // 撑爆 products.trial_max_per_user（int）→ SQLSTATE 1264，整批同步中断。
        $maxPerUser = self::normalizeImportedTrialMaxPerUser(
            $supplierProduct['ontrial_max_per_user'] ?? null
        );
        $countAll = (int) ($supplierProduct['ontrial_num_rule'] ?? 0) === 0;
        $conditions = array_values(array_intersect(
            ['email', 'phone', 'wechat', 'realname'],
            array_map('strval', (array) ($supplierProduct['ontrial_conditions'] ?? []))
        ));

        return [
            'trial_enabled' => $enabled && $days > 0 ? 1 : 0,
            'trial_days' => $enabled && $days > 0 ? min($days, $cycleType === 'hour' ? 8760 : 3650) : 0,
            'trial_price' => $enabled && $days > 0 ? $price : '0.00',
            'trial_once_per_user' => $enabled && $days > 0 && $maxPerUser === 1 ? 1 : 0,
            'trial_cycle_type' => $cycleType,
            'trial_max_per_user' => $enabled && $days > 0 ? $maxPerUser : 0,
            'trial_num_rule' => $countAll ? 0 : 1,
            'trial_conditions' => $conditions,
        ];
    }

    private function buildImportedPurchaseRequires(string $name): array
    {
        [$cpu, $memory] = $this->extractCpuMemoryDefaultsFromName($name);
        if ($cpu === null && $memory === null) {
            return [];
        }

        $defaultConfig = [];
        if ($cpu !== null) {
            $defaultConfig['cpu'] = $cpu;
        }
        if ($memory !== null) {
            $defaultConfig['memory'] = $memory;
        }

        return [
            'upstream_default_config' => $defaultConfig,
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractCpuMemoryDefaultsFromName(string $name): array
    {
        $normalizedName = trim($name);
        if ($normalizedName === '') {
            return [null, null];
        }

        $patterns = [
            '/(\d+(?:\.\d+)?)\s*(?:v?cpu|核|c|h)\s*[-_\/ ]*(\d+(?:\.\d+)?)\s*(g|gb|m|mb)\b/iu',
            '/(\d+(?:\.\d+)?)\s*(?:c|h|核)\s*(\d+(?:\.\d+)?)\s*(g|gb|m|mb)\b/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $normalizedName, $matches) !== 1) {
                continue;
            }

            $cpu = $this->normalizeImportedConfigNumeric($matches[1]);
            $memory = $this->normalizeImportedMemoryConfigValue($matches[2], $matches[3] ?? '');

            return [$cpu, $memory];
        }

        return [null, null];
    }

    private function normalizeImportedConfigNumeric(string $value): ?string
    {
        $number = (float) $value;
        if ($number <= 0) {
            return null;
        }

        if (floor($number) === $number) {
            return (string) ((int) $number);
        }

        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }

    private function normalizeImportedMemoryConfigValue(string $number, string $unit): ?string
    {
        $numeric = (float) $number;
        if ($numeric <= 0) {
            return null;
        }

        $normalizedUnit = strtolower(trim($unit));
        if (in_array($normalizedUnit, ['g', 'gb'], true)) {
            return $this->normalizeImportedConfigNumeric($number);
        }

        if (in_array($normalizedUnit, ['m', 'mb'], true)) {
            return (string) ((int) round($numeric));
        }

        return $this->normalizeImportedConfigNumeric($number);
    }

    private function buildBulkConnectImportedItem(
        Product $product,
        int $supplierProductId,
        array $supplierProduct,
        string $action
    ): array {
        $hierarchyFields = ProductGroupHierarchyFields::fromProduct($product);
        $groupNameSegments = array_values(array_filter([
            trim((string) ($hierarchyFields['first_product_group_name'] ?? '')),
            trim((string) ($hierarchyFields['second_product_group_name'] ?? '')),
            trim((string) ($hierarchyFields['third_product_group_name'] ?? '')),
        ], static fn (string $name): bool => $name !== ''));

        return [
            'action' => $action,
            'product_id' => (int) $product->id,
            'upstream_product_id' => $supplierProductId,
            'supplier_display_name' => (string) ($supplierProduct['name'] ?? ''),
            'local_display_name' => $this->resolveProductDisplayName($product),
            'first_product_group_id' => $hierarchyFields['first_product_group_id'],
            'first_product_group_name' => $hierarchyFields['first_product_group_name'],
            'second_product_group_id' => $hierarchyFields['second_product_group_id'],
            'second_product_group_name' => $hierarchyFields['second_product_group_name'],
            'third_product_group_id' => $hierarchyFields['third_product_group_id'],
            'third_product_group_name' => $hierarchyFields['third_product_group_name'],
            'effective_product_group_id' => $hierarchyFields['effective_product_group_id'],
            'effective_product_group_level' => $hierarchyFields['effective_product_group_level'],
            'effective_product_group_full_name' => implode(' / ', $groupNameSegments),
        ];
    }

    private function buildBulkConnectSkippedItem(int $supplierProductId, ?array $supplierProduct, string $reason): array
    {
        return [
            'upstream_product_id' => $supplierProductId,
            'supplier_display_name' => (string) ($supplierProduct['name'] ?? ''),
            'reason' => $reason,
        ];
    }

    private function resolveProductDisplayName(Product $product): string
    {
        $resolver = $this->productDisplayNameResolver ?? new ProductDisplayNameResolver;
        $displayName = trim((string) ($resolver->resolveForProduct($product)['product_display_name'] ?? ''));

        return $displayName !== '' ? $displayName : ('未配置规格 #'.(int) $product->id);
    }

    private function generateUniqueSecondProductGroupSlug(FirstProductGroup $firstGroup, string $source): string
    {
        return $this->generateUniqueProductGroupSlug(
            SecondProductGroup::query()->where('first_product_group_id', (int) $firstGroup->id),
            $source,
            'second-group'
        );
    }

    private function generateUniqueThirdProductGroupSlug(SecondProductGroup $secondGroup, string $source): string
    {
        return $this->generateUniqueProductGroupSlug(
            ThirdProductGroup::query()->where('second_product_group_id', (int) $secondGroup->id),
            $source,
            'third-group'
        );
    }

    private function generateUniqueProductGroupSlug(Builder $query, string $source, string $fallback): string
    {
        $slug = Str::slug(trim($source)) ?: $fallback;
        $candidate = $slug;
        $suffix = 1;

        while ((clone $query)->where('slug', $candidate)->exists()) {
            $suffix++;
            $candidate = $slug.'-'.$suffix;
        }

        return $candidate;
    }

    /**
     * 按上游目录路径解析/创建二级、三级目录；同一父级下只复用唯一且公开的同名目录。
     *
     * @param  array<string, mixed>  $supplierProduct
     * @return array{0: ThirdProductGroup, 1: int}
     */
    private function resolveAutoImportGroups(
        FirstProductGroup $firstGroup,
        ?SecondProductGroup $secondGroup,
        array $supplierProduct
    ): array {
        $path = $supplierProduct['remote_group_path'] ?? [];
        $parent = TextSanitizer::clean((string) ($path[0] ?? ''));
        $child = TextSanitizer::clean((string) ($path[1] ?? ''));
        throw_if($parent === '' || $child === '', new BusinessException('上游商品目录不完整'));

        // 同一父级串行查建，不能把导入前已隐藏、移走的目录重新公开。
        $root = FirstProductGroup::query()->whereKey($firstGroup->id)->lockForUpdate()->first();
        throw_if(! $root || ! $root->is_visible || $root->code !== $firstGroup->code
            || ProductType::businessValueForFirstGroup($root) !== 'cloud_server', new BusinessException('目标一级目录已变更或隐藏'));
        if ($secondGroup) {
            $second = SecondProductGroup::query()->whereKey($secondGroup->id)
                ->where('first_product_group_id', $root->id)->lockForUpdate()->first();
            throw_if(! $second || ! $second->is_visible, new BusinessException('目标二级目录已变更或隐藏'));
            if ($second->name !== $this->importGroupName($parent)) {
                $child = $parent.' · '.$child;
            }
        } else {
            $second = $this->resolveOrCreateImportedSecondProductGroup($root, $this->importGroupName($parent), true);
        }
        $third = $this->resolveOrCreateImportedThirdProductGroup($second, $this->importGroupName($child), true);

        return [$third, (int) $second->wasRecentlyCreated + (int) $third->wasRecentlyCreated];
    }

    private function importGroupName(string $name): string
    {
        return mb_strlen($name) <= 100 ? $name : mb_substr($name, 0, 89).' · '.substr(sha1($name), 0, 8);
    }

    private function resolveOrCreateImportedSecondProductGroup(FirstProductGroup $firstGroup, string $name, bool $autoCreate = false): SecondProductGroup
    {
        $existing = $this->findImportedGroup(SecondProductGroup::query()
            ->where('first_product_group_id', (int) $firstGroup->id)
            ->where('name', $name), $name, $autoCreate);

        if ($existing instanceof SecondProductGroup) {
            return $existing;
        }

        /** @var SecondProductGroup $group */
        $group = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => $name,
            'slug' => $this->generateUniqueSecondProductGroupSlug($firstGroup, $name),
            'description' => null,
            'banner_image' => null,
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        return $group;
    }

    private function resolveOrCreateImportedThirdProductGroup(SecondProductGroup $secondGroup, string $name, bool $autoCreate = false): ThirdProductGroup
    {
        $existing = $this->findImportedGroup(ThirdProductGroup::query()
            ->where('second_product_group_id', (int) $secondGroup->id)
            ->where('name', $name), $name, $autoCreate);

        if ($existing instanceof ThirdProductGroup) {
            return $existing;
        }

        /** @var ThirdProductGroup $group */
        $group = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => $name,
            'slug' => $this->generateUniqueThirdProductGroupSlug($secondGroup, $name),
            'description' => null,
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        return $group;
    }

    /**
     * @template TGroup of SecondProductGroup|ThirdProductGroup
     *
     * @param  Builder<TGroup>  $query
     * @return TGroup|null
     */
    private function findImportedGroup(Builder $query, string $name, bool $autoCreate): SecondProductGroup|ThirdProductGroup|null
    {
        $query->where('name', $name);
        if (! $autoCreate) {
            return $query->first();
        }

        $matches = $query->lockForUpdate()->limit(2)->get();
        throw_if($matches->count() > 1, new BusinessException("存在多个同名目录「{$name}」，请手动选择目标目录"));
        $group = $matches->first();
        throw_if($group && ! $group->is_visible, new BusinessException("目录「{$name}」已隐藏，未上架"));

        return $group;
    }

    private function createProductWithStructuredSync(array $payload): Product
    {
        $bindingPayload = $this->extractUpstreamBindingPayload($payload);
        unset($payload['upstream_binding']);

        /** @var Product $product */
        $product = Product::withoutEvents(fn () => Product::create($payload));
        $product = $product->fresh() ?? $product;
        $this->syncProductBindingFromPayload($product, $bindingPayload);

        return $product->fresh([
            'productGroup.secondProductGroup.firstProductGroup',
        ]);
    }

    private function persistProductWithStructuredSync(Product $product, array $payload): Product
    {
        $bindingPayload = $this->extractUpstreamBindingPayload($payload);
        unset($payload['upstream_binding']);

        Product::withoutEvents(function () use ($product, $payload): void {
            $product->fill($payload)->save();
        });

        if ($product->trashed()) {
            $product->restore();
        }

        $product->refresh();
        $this->syncProductBindingFromPayload($product, $bindingPayload);

        return $product->fresh([
            'productGroup.secondProductGroup.firstProductGroup',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{supplier_id: int, upstream_product_id: string, product_config: array<string, mixed>}|null
     */
    private function extractUpstreamBindingPayload(array $payload): ?array
    {
        $binding = is_array($payload['upstream_binding'] ?? null) ? $payload['upstream_binding'] : [];
        $supplierId = (int) (($binding['supplier_id'] ?? 0) ?: 0);
        $upstreamProductId = trim((string) ($binding['upstream_product_id'] ?? ''));

        if ($supplierId <= 0 || $upstreamProductId === '') {
            return null;
        }

        return [
            'supplier_id' => $supplierId,
            'upstream_product_id' => $upstreamProductId,
            'product_config' => is_array($binding['product_config'] ?? null) ? $binding['product_config'] : [],
        ];
    }

    private function syncProductBindingFromPayload(Product $product, ?array $bindingPayload): void
    {
        if ($bindingPayload === null) {
            return;
        }

        $supplier = Supplier::query()->find($bindingPayload['supplier_id']);
        if (! $supplier instanceof Supplier) {
            return;
        }

        $this->upstreamBindingWriter()->syncProductBinding(
            $product,
            $supplier,
            $bindingPayload['upstream_product_id'],
            productConfig: $bindingPayload['product_config'] !== [] ? $bindingPayload['product_config'] : null
        );
    }

    /**
     * @param  array<int, string>  $excludedProviderKeys
     */
    private function applyHasUpstreamProductBindingScope(Builder $query, ?string $providerKey = null, array $excludedProviderKeys = []): void
    {
        if (Schema::hasTable('product_upstream_bindings')) {
            $normalizedProviderKey = trim((string) $providerKey);
            $excluded = array_values(array_filter(array_map(
                static fn ($key): string => trim((string) $key),
                $excludedProviderKeys
            ), static fn (string $key): bool => $key !== ''));

            $query->whereExists(function ($subQuery) use ($normalizedProviderKey, $excluded): void {
                $subQuery
                    ->selectRaw('1')
                    ->from('product_upstream_bindings as pub')
                    ->whereColumn('pub.product_id', 'products.id')
                    ->where('pub.status', 1);

                if ($normalizedProviderKey !== '') {
                    $subQuery->where('pub.provider_key', $normalizedProviderKey);
                }

                // whereNotIn 放进 EXISTS 子查询：只要商品还有一条「不在排除名单里」的绑定就纳入。
                // 因为同步是按商品主供应商分组取数的，被排除的 provider 由它自己的插件任务负责。
                if ($excluded !== []) {
                    $subQuery->whereNotIn('pub.provider_key', $excluded);
                }
            });

            return;
        }

        $query->whereRaw('0 = 1');
    }

    private function findExistingProductsBySupplierUpstreamIds(Supplier $supplier, array $supplierProductIds)
    {
        $normalizedIds = collect($supplierProductIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($normalizedIds !== [] && Schema::hasTable('product_upstream_bindings') && Schema::hasTable('supplier_plugin_bindings')) {
            return Product::withTrashed()
                ->with(['productGroup.secondProductGroup.firstProductGroup'])
                ->select('products.*', 'pub.upstream_product_id as binding_upstream_product_id')
                ->join('product_upstream_bindings as pub', 'pub.product_id', '=', 'products.id')
                ->join('supplier_plugin_bindings as spb', 'spb.id', '=', 'pub.supplier_plugin_binding_id')
                ->where('spb.supplier_id', (int) $supplier->id)
                ->whereIn('pub.upstream_product_id', array_map(static fn (int $id): string => (string) $id, $normalizedIds))
                ->orderByDesc('pub.status')
                ->orderByDesc('pub.id')
                ->get()
                ->keyBy(fn (Product $product) => (int) ($product->getAttribute('binding_upstream_product_id') ?: $this->resolveProductUpstreamProductId($product)));
        }

        return collect();
    }

    private function resolveProductSupplier(Product $product): ?Supplier
    {
        $supplier = $this->bindingResolver()->supplierForProduct($product);
        if ($supplier instanceof Supplier) {
            return $this->bindingResolver()->supplierWithRuntimeCredentials($supplier);
        }

        return null;
    }

    private function resolveProductUpstreamProductId(Product $product): int
    {
        $bindingValue = $this->bindingResolver()->upstreamProductIdForProduct($product);
        if ($bindingValue !== null && trim((string) $bindingValue) !== '') {
            return (int) $bindingValue;
        }

        return 0;
    }

    private function upstreamBindingWriter(): UpstreamBindingWriter
    {
        return $this->upstreamBindingWriter ??= app(UpstreamBindingWriter::class);
    }

    private function recordProductStockSnapshot(Product $product, Supplier $supplier, int $supplierProductId, int $remoteStock): void
    {
        $this->upstreamBindingWriter()->syncProductBinding($product, $supplier, (string) $supplierProductId, [
            'stock' => $remoteStock,
            'source' => 'scheduled_stock_sync',
            'synced_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function bindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= app(PluginBindingResolver::class);
    }

    private function queryOpenStockReservations(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return Order::query()
            ->selectRaw('product_id, SUM(CASE WHEN quantity IS NULL OR quantity < 1 THEN 1 ELSE quantity END) as aggregate')
            ->whereIn('product_id', $productIds)
            ->where('type', OrderType::NEW)
            ->whereIn('status', [
                OrderStatus::PENDING,
                OrderStatus::PAID,
                OrderStatus::PROCESSING,
            ])
            // 账单才是付款状态真源；历史订单投影可能仍为待付款，不能永久占用库存。
            ->whereHas('invoice', function (Builder $invoiceQuery): void {
                $invoiceQuery->whereIn('status', [InvoiceStatus::PAID, InvoiceStatus::PARTIALLY_REFUNDED])
                    ->orWhere(function (Builder $unpaidQuery): void {
                        $unpaidQuery->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
                            ->where('created_at', '>', now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds()));
                    });
            })
            ->where(function ($query) {
                $query->whereNull('service_id')
                    // 服务已挂单但仍在开通中时，库存仍然需要继续占用。
                    ->orWhereHas('service', function ($serviceQuery) {
                        $serviceQuery->where('status', ServiceStatus::PENDING);
                    });
            })
            ->groupBy('product_id')
            ->pluck('aggregate', 'product_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    private function saleProductQuery(): Builder
    {
        $visibleProductTypes = ProductType::visibleValues();

        if ($visibleProductTypes === []) {
            return Product::query()->whereRaw('1 = 0');
        }

        return Product::query()
            ->onSale()
            ->whereNotNull('product_group_id')
            ->withVisibleProductGroupPath($visibleProductTypes);
    }
}
