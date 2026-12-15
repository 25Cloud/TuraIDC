<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog;

use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Collection;

/**
 * ProductCatalogService - 外观类，委托给各专责子服务。
 *
 * 子服务：
 *   - ProductCategoryService 分类管理（三层商品分组）
 *   - ProductAdminService  商品后台管理（列表、CRUD、排序、移动、开关）
 *   - ProductSyncService   上游同步（批量同步、固化绑定、库存）
 *   - ProductSiteService   前台目录（商品类型、分组树、商品卡片、全量 Catalog）
 */
class ProductCatalogService
{
    public function __construct(
        private readonly ProductCategoryService $categoryService,
        private readonly ProductAdminService $adminService,
        private readonly ProductSyncService $syncService,
        private readonly ProductSiteService $siteService,
        private readonly ProductDescriptionSyncService $descriptionSync,
    ) {}

    // -------------------------------------------------------------------------
    // 分组管理
    // -------------------------------------------------------------------------

    public function adminSummary(): array
    {
        return $this->categoryService->adminSummary();
    }

    public function adminGroupTree(?string $productType = null): array
    {
        return $this->categoryService->adminCategoryTree($productType);
    }

    public function adminCategoryTree(?string $productType = null): array
    {
        return $this->categoryService->adminCategoryTree($productType);
    }

    public function groupOptions(?string $productType = null): array
    {
        return $this->categoryService->categoryOptions($productType);
    }

    public function categoryOptions(?string $productType = null): array
    {
        return $this->categoryService->categoryOptions($productType);
    }

    public function createGroup(array $data): array
    {
        return $this->categoryService->createCategory($data);
    }

    public function createCategory(array $data): array
    {
        return $this->categoryService->createCategory($data);
    }

    public function updateGroup(int $groupId, array $data): array
    {
        return $this->categoryService->updateCategory($groupId, $data);
    }

    public function updateCategory(int $groupId, array $data): array
    {
        return $this->categoryService->updateCategory($groupId, $data);
    }

    public function deleteGroup(int $groupId, int $level): void
    {
        $this->categoryService->deleteCategory($groupId, $level);
    }

    public function deleteCategory(int $groupId, int $level): void
    {
        $this->categoryService->deleteCategory($groupId, $level);
    }

    public function forceDeleteCategory(int $groupId, int $level): array
    {
        return $this->categoryService->forceDeleteCategory($groupId, $level);
    }

    public function batchUpdateGroupProducts(int $groupId, int $level, array $data): array
    {
        return $this->categoryService->batchUpdateGroupProducts($groupId, $level, $data);
    }

    public function reorderAdminGroups(int $level, ?int $parentId, array $groupIds): array
    {
        return $this->categoryService->reorderAdminCategories($level, $parentId, $groupIds);
    }

    public function reorderAdminCategories(int $level, ?int $parentId, array $groupIds): array
    {
        return $this->categoryService->reorderAdminCategories($level, $parentId, $groupIds);
    }

    public function moveAdminGroup(
        int $level,
        int $groupId,
        ?int $targetParentId,
        ?int $referenceGroupId,
        string $position = 'append',
    ): array {
        return $this->categoryService->moveAdminCategory($level, $groupId, $targetParentId, $referenceGroupId, $position);
    }

    public function moveAdminCategory(
        int $level,
        int $groupId,
        ?int $targetParentId,
        ?int $referenceCategoryId,
        string $position = 'append',
    ): array {
        return $this->categoryService->moveAdminCategory($level, $groupId, $targetParentId, $referenceCategoryId, $position);
    }

    // -------------------------------------------------------------------------
    // 商品后台管理
    // -------------------------------------------------------------------------

    public function adminProductList(array $filters, int $perPage = 20)
    {
        return $this->adminService->adminProductList($filters, $perPage);
    }

    public function reorderAdminProducts(array $filters, int $page, int $pageSize, array $productIds): array
    {
        return $this->adminService->reorderAdminProducts($filters, $page, $pageSize, $productIds);
    }

    public function moveAdminProduct(
        Product $product,
        array $targetHierarchy,
        ?int $referenceProductId,
        string $position = 'append',
    ): array {
        return $this->adminService->moveAdminProduct($product, $targetHierarchy, $referenceProductId, $position);
    }

    public function adminProductOwners(Product $product, array $filters, int $perPage = 20): array
    {
        return $this->adminService->adminProductOwners($product, $filters, $perPage);
    }

    public function createProduct(array $data): Product
    {
        return $this->adminService->createProduct($data);
    }

    public function updateProduct(Product $product, array $data): Product
    {
        return $this->adminService->updateProduct($product, $data);
    }

    public function batchUpdateProvisionHostname(array $data, array $context = []): array
    {
        return $this->adminService->batchUpdateProvisionHostname($data, $context);
    }

    public function batchUpdateCategory(array $data): array
    {
        return $this->adminService->batchUpdateCategory($data);
    }

    public function batchUpdateProducts(array $data): array
    {
        return $this->adminService->batchUpdateProducts($data);
    }

    public function batchDeleteProducts(array $data): array
    {
        return $this->adminService->batchDeleteProducts($data);
    }

    public function batchForceDeleteProducts(array $data): array
    {
        return $this->adminService->batchForceDeleteProducts($data);
    }

    public function splitProducts(array $data): array
    {
        return $this->adminService->splitProducts($data);
    }

    public function previewSplitProducts(array $data): array
    {
        return $this->adminService->previewSplitProducts($data);
    }

    public function updateProductSortOrder(Product $product, int $sortOrder): Product
    {
        return $this->adminService->updateProductSortOrder($product, $sortOrder);
    }

    public function deleteProduct(Product $product): void
    {
        $this->adminService->deleteProduct($product);
    }

    public function restoreProduct(Product $product): Product
    {
        return $this->adminService->restoreProduct($product);
    }

    public function forceDeleteProduct(Product $product): void
    {
        $this->adminService->forceDeleteProduct($product);
    }

    public function toggleProductStatus(Product $product): Product
    {
        return $this->adminService->toggleProductStatus($product);
    }

    // -------------------------------------------------------------------------
    // 上游同步 / 库存
    // -------------------------------------------------------------------------

    public function batchSyncProducts(array $data): array
    {
        return $this->syncService->batchSyncProducts($data);
    }

    /**
     * 商品目录「同步上游」：从目录树的二级分组 / 三级分组 / 商品节点发起，
     * 按范围解析商品后分别走价格/配置批量同步与描述同步。
     *
     * 三个开关默认全开（弹窗默认全选），「同步价格」= 商品价格 + 配置项价格
     * 两项一起同步；「同步配置」只拉配置项结构。
     *
     * @param  array{scope_type:string, scope_id:int, product_ids?:list<int>, sync_description?:bool, sync_pricing?:bool, sync_config_options?:bool, sync_config_pricing?:bool, sync_trial?:bool}  $data
     * @return array<string, mixed>
     */
    public function catalogSync(array $data): array
    {
        // FormRequest 保证 scope_type / scope_id 必有且合法，这里不再兜底（PHPStan 对必有键的 ?? 会报冗余）
        $scopeType = (string) $data['scope_type'];
        $scopeId = (int) $data['scope_id'];

        $productIds = collect(match ($scopeType) {
            'product' => [$scopeId],
            // 批量条入口：按勾选的商品集合同步
            'products' => (array) ($data['product_ids'] ?? []),
            // 二级分组：含其下全部三级分组（scope 与描述同步的 inSecondProductGroup 同口径）
            'second_group' => Product::query()->inSecondProductGroup($scopeId)->pluck('id'),
            default => Product::query()->inCurrentProductGroup($scopeId)->pluck('id'),
        })
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        throw_if($productIds === [], new BusinessException('该范围下没有可同步的商品'));

        $syncDescription = (bool) ($data['sync_description'] ?? true);
        $syncPricing = (bool) ($data['sync_pricing'] ?? true);
        $syncConfigOptions = (bool) ($data['sync_config_options'] ?? true);
        $syncConfigPricing = (bool) ($data['sync_config_pricing'] ?? true);
        $syncTrial = (bool) ($data['sync_trial'] ?? true);

        throw_if(
            ! $syncDescription && ! $syncPricing && ! $syncConfigOptions && ! $syncConfigPricing && ! $syncTrial,
            new BusinessException('请至少选择一个同步项')
        );

        $result = [
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'product_count' => count($productIds),
            'product_ids' => $productIds,
        ];

        if ($syncPricing || $syncConfigOptions || $syncConfigPricing || $syncTrial) {
            $result['pricing_config'] = $this->syncService->batchSyncProducts([
                'product_ids' => $productIds,
                'sync_pricing' => $syncPricing ? 1 : 0,
                'sync_config_options' => $syncConfigOptions ? 1 : 0,
                'sync_config_pricing' => $syncConfigPricing ? 1 : 0,
                'sync_trial' => $syncTrial ? 1 : 0,
            ]);
        }

        if ($syncDescription) {
            // 走描述同步服务而不是 syncUpstreamProductDescriptions：
            // 包装层带执行日志与列就绪检查，与描述同步页的行为完全一致
            $result['description'] = $this->descriptionSync->syncProducts($productIds, true);
        }

        return $result;
    }

    public function finalizeUpstreamBindings(array $data = []): array
    {
        return $this->syncService->finalizeUpstreamBindings($data);
    }

    public function syncUpstreamProductConfigOptions(): array
    {
        return $this->syncService->syncUpstreamProductConfigOptions();
    }

    public function syncUpstreamProductStocks(
        ?string $providerKey = null,
        int $batchSize = 0,
        ?int $pacingMs = null,
        array $excludedProviderKeys = []
    ): array {
        return $this->syncService->syncUpstreamProductStocks($providerKey, $batchSize, $pacingMs, $excludedProviderKeys);
    }

    public function applyLiveStockToProduct(Product $product, bool $strict = false): Product
    {
        return $this->syncService->applyLiveStockToProduct($product, $strict);
    }

    public function applyLiveStockToProducts(Collection $products, bool $strict = false): Collection
    {
        return $this->syncService->applyLiveStockToProducts($products, $strict);
    }

    public function siteProductStock(int $productId): ?array
    {
        return $this->syncService->siteProductStock($productId);
    }

    public function assertProductCanBeProvisioned(Product $product, int $requiredQuantity = 1): void
    {
        $this->syncService->assertProductCanBeProvisioned($product, $requiredQuantity);
    }

    public function bulkConnectSupplierProducts(Supplier $supplier, array $data): array
    {
        return $this->syncService->bulkConnectSupplierProducts($supplier, $data);
    }

    // -------------------------------------------------------------------------
    // 前台商品目录
    // -------------------------------------------------------------------------

    public function siteProductTypes(): array
    {
        return $this->siteService->siteProductTypes();
    }

    public function siteRootGroups(?string $productType = null): array
    {
        return $this->siteService->siteRootGroups($productType);
    }

    public function siteRootCategories(?string $productType = null): array
    {
        return $this->siteService->siteRootGroups($productType);
    }

    public function siteChildGroups(int $groupId): array
    {
        return $this->siteService->siteChildGroups($groupId);
    }

    public function siteChildCategories(int $groupId): array
    {
        return $this->siteService->siteChildGroups($groupId);
    }

    public function siteGroupCatalog(int $groupId): array
    {
        return $this->siteService->siteGroupCatalog($groupId);
    }

    public function siteCategoryCatalog(int $groupId): array
    {
        return $this->siteService->siteGroupCatalog($groupId);
    }

    public function siteProductsByGroupIds(array $groupIds): array
    {
        return $this->siteService->siteProductsByGroupIds($groupIds);
    }

    public function siteProductDetail(int $productId): ?array
    {
        return $this->siteService->siteProductDetail($productId);
    }

    public function siteCatalog(): Collection
    {
        return $this->siteService->siteCatalog();
    }
}
