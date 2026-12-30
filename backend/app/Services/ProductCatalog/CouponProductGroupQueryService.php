<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog;

use App\Exceptions\BusinessException;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Support\SqlLike;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CouponProductGroupQueryService
{
    public function __construct(
        private readonly InstanceSpecCatalogService $specs,
        private readonly ProductDisplayNameResolver $names,
    ) {}

    /**
     * 优惠券保存、领用和商品树共用展示名。仅名称需推导的商品分批读取大配置，
     * 避免数千份镜像、磁盘选项同时驻留内存。
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, array<string, string>>
     */
    public function productDisplays(Collection $products, bool $withSpecs = false): array
    {
        $specs = $this->specs->resolveProductSpecMap($products->pluck('id')->all());
        if ($products->isEmpty()) {
            return [];
        }

        // 主解析器仍按单商品缓存自定义名与规格；先批量预载，避免缺列/空值时逐行回查。
        $this->names->preloadProducts($products->all(), $specs);
        $displays = [];
        $pending = [];
        foreach ($products as $product) {
            $id = (int) $product->id;
            $spec = $specs[$id]['instance_spec_text'] ?? '';
            $name = $this->explicitCatalogName((string) $product->custom_display_name, $spec);
            if ($name === null || ($withSpecs && $this->needsFullOptions($product))) {
                $pending[] = $id;

                continue;
            }

            $displays[$id] = $withSpecs
                ? $this->names->resolveForProduct($product, ['instance_spec_text' => $spec])
                : ['product_display_name' => $name];
        }

        foreach (array_chunk($pending, 50) as $ids) {
            $batch = Product::query()
                ->with('productGroup.secondProductGroup.firstProductGroup')
                ->whereKey($ids)
                ->get(['id', 'product_group_id', 'product_type', 'custom_display_name', 'purchase_requires', 'config_options']);
            $this->names->preloadProducts($batch->all(), $specs);
            foreach ($batch as $product) {
                $displays[$product->id] = $this->names->resolveForProduct($product, [
                    'instance_spec_text' => $specs[$product->id]['instance_spec_text'] ?? '',
                ]);
            }
        }

        return $displays;
    }

    /**
     * 列表只需要展示名时，明确的自定义名无需读取整份配置。
     * CPU 和内存拼出的默认名以数字开头，可能命中默认名或规格别名时仍走完整解析。
     */
    private function explicitCatalogName(string $customName, string $instanceSpecText): ?string
    {
        $name = Str::squish($customName);
        $comparable = $this->normalizeSlugComparable($name);
        if ($comparable === '' || is_numeric($comparable[0])
            || $comparable === $this->normalizeSlugComparable($instanceSpecText)) {
            return null;
        }

        return $this->normalizeDisplayNameText($name);
    }

    private function needsFullOptions(Product $product): bool
    {
        // 仅 JSON 数组可以走投影；JSON null、对象、标量以及数据库 NULL 都不能当空数组跳过回读。
        if ($product->getAttribute('config_option_type') !== 'ARRAY') {
            return true;
        }

        if (! $product->getAttribute('option_count')) {
            return false;
        }

        $fields = json_decode((string) $product->getAttribute('option_fields'), true);
        $optionTypes = json_decode((string) $product->getAttribute('option_types'), true);
        if (! is_array($fields) || ! is_array($optionTypes) || count($fields) !== count($optionTypes)) {
            return true;
        }

        $cpuPositions = array_keys($fields, 'cpu', true);
        $memoryPositions = array_keys($fields, 'memory', true);
        if (count($cpuPositions) !== 1 || count($memoryPositions) !== 1) {
            return true;
        }

        // 必须保留原始 cpu 在前、memory 在后的顺序，避免 JSON_SEARCH 重排后掩盖乱序。
        if ($cpuPositions[0] > $memoryPositions[0]) {
            return true;
        }

        // 其它字段可能通过别名/关键字/option_type 被完整解析器识别为规格或带宽，不能只凭 field_count 冒险。
        $specKeywords = ['cpu', 'core', '处理器', '核', 'memory', 'ram', '内存', 'bw', 'band', 'bandwidth', 'speed'];
        foreach ($fields as $index => $field) {
            if (! is_string($field) || trim($field) === '') {
                return true;
            }

            if (in_array((int) $optionTypes[$index], [10, 11, 18], true)) {
                return true;
            }

            if (in_array($field, ['cpu', 'memory'], true)) {
                continue;
            }

            $lowerField = strtolower(trim($field));
            foreach ($specKeywords as $keyword) {
                if (str_contains($lowerField, $keyword)) {
                    return true;
                }
            }
        }

        return array_column($product->config_options, 'field') !== ['cpu', 'memory'];
    }

    private function normalizeSlugComparable(string $value): string
    {
        $normalized = Str::lower(preg_replace('/[\s_-]+/u', '', trim($value)) ?? trim($value));
        $normalized = preg_replace('/(\d+(?:\.\d+)?)(?:v?cpu|cores?|core|h|c|核)(?![a-z])/u', '$1vcpu', $normalized) ?? $normalized;
        $normalized = preg_replace('/(\d+(?:\.\d+)?)(?:gb|g)(?![a-z])/u', '$1gib', $normalized) ?? $normalized;
        $normalized = preg_replace('/(\d+(?:\.\d+)?)(?:mb|m)(?![a-z])/u', '$1mib', $normalized) ?? $normalized;

        return $normalized;
    }

    private function normalizeDisplayNameText(string $value): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $clean = trim((string) preg_replace('/\s+/u', ' ', strip_tags($decoded)));

        return mb_strlen($clean) <= 200 ? $clean : mb_substr($clean, 0, 200);
    }

    /** @param  Collection<int, Product>  $products */
    private function loadProductDisplays(Collection $products): void
    {
        if ($products->isEmpty()) {
            return;
        }

        $displays = $this->productDisplays($products, true);
        foreach ($products as $product) {
            $product->setAttribute('coupon_display', $displays[$product->id] ?? []);
        }
    }

    public function paginateFirstGroups(array $filters, int $page, int $pageSize): LengthAwarePaginator
    {
        return FirstProductGroup::query()
            ->select(['id', 'code', 'name', 'sort_order', 'is_visible'])
            ->withCount([
                'secondProductGroups as children_count',
            ])
            ->selectSub($this->productTreeCountSubquery('first_product_groups.id', 1), 'products_count')
            ->selectSub($this->directProductCountSubquery('first_product_groups.id', 1), 'direct_products_count')
            ->when($this->keyword($filters) !== '', function (Builder $query) use ($filters): void {
                $keyword = $this->keyword($filters);
                $query->where(function (Builder $builder) use ($keyword): void {
                    $builder
                        ->where('name', 'like', SqlLike::contains($keyword))
                        ->orWhere('code', 'like', SqlLike::contains($keyword));
                });
            })
            ->when($this->status($filters) !== null, fn (Builder $query) => $query->where('is_visible', $this->status($filters)))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($pageSize, ['*'], 'page', $page);
    }

    public function paginateChildren(
        int $groupId,
        int $level,
        array $filters,
        int $page,
        int $pageSize,
    ): LengthAwarePaginator {
        if ($level === 1) {
            $this->firstGroup($groupId);

            return SecondProductGroup::query()
                ->select(['id', 'first_product_group_id', 'name', 'sort_order', 'is_visible'])
                ->where('first_product_group_id', $groupId)
                ->with(['firstProductGroup:id,code,name'])
                ->withCount([
                    'thirdProductGroups as children_count',
                ])
                ->selectSub($this->productTreeCountSubquery('second_product_groups.id', 2), 'products_count')
                ->selectSub($this->directProductCountSubquery('second_product_groups.id', 2), 'direct_products_count')
                ->when($this->keyword($filters) !== '', fn (Builder $query) => $query->where('name', 'like', SqlLike::contains($this->keyword($filters))))
                ->when($this->status($filters) !== null, fn (Builder $query) => $query->where('is_visible', $this->status($filters)))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->paginate($pageSize, ['*'], 'page', $page);
        }

        if ($level === 2) {
            $this->secondGroup($groupId);

            return ThirdProductGroup::query()
                ->select(['id', 'second_product_group_id', 'name', 'sort_order', 'is_visible'])
                ->where('second_product_group_id', $groupId)
                ->with(['secondProductGroup:id,first_product_group_id,name', 'secondProductGroup.firstProductGroup:id,code,name'])
                ->withCount([
                    'products as products_count',
                    'products as direct_products_count',
                ])
                ->when($this->keyword($filters) !== '', fn (Builder $query) => $query->where('name', 'like', SqlLike::contains($this->keyword($filters))))
                ->when($this->status($filters) !== null, fn (Builder $query) => $query->where('is_visible', $this->status($filters)))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->paginate($pageSize, ['*'], 'page', $page);
        }

        throw new BusinessException('商品分组层级不正确');
    }

    public function paginateProducts(
        int $groupId,
        int $level,
        array $filters,
        int $page,
        int $pageSize,
    ): LengthAwarePaginator {
        $query = $this->productQuery();

        if ($level === 1) {
            $this->firstGroup($groupId);
            $query->whereIn('product_group_id', ThirdProductGroup::query()
                ->select('third_product_groups.id')
                ->join('second_product_groups', 'second_product_groups.id', '=', 'third_product_groups.second_product_group_id')
                ->where('second_product_groups.first_product_group_id', $groupId));
        } elseif ($level === 2) {
            $this->secondGroup($groupId);
            $query->whereIn('product_group_id', ThirdProductGroup::query()
                ->select('id')
                ->where('second_product_group_id', $groupId));
        } elseif ($level === 3) {
            $this->thirdGroup($groupId);
            $query->inCurrentProductGroup($groupId);
        } else {
            throw new BusinessException('商品分组层级不正确');
        }

        $paginator = $query
            ->when($this->keyword($filters) !== '', function (Builder $query) use ($filters): void {
                $keyword = $this->keyword($filters);
                $query->where(function (Builder $builder) use ($keyword): void {
                    $builder
                        ->where('custom_display_name', 'like', SqlLike::contains($keyword))
                        ->orWhere('product_type', 'like', SqlLike::contains($keyword))
                        ->orWhere('service_type_code', 'like', SqlLike::contains($keyword));
                });
            })
            ->when($this->status($filters) !== null, fn (Builder $query) => $query->where('status', $this->status($filters)))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($pageSize, ['*'], 'page', $page);
        $this->loadProductDisplays($paginator->getCollection());

        return $paginator;
    }

    /**
     * 批量拉取多个分组的产品，每个分组最多返回 500 条。
     *
     * 结果以“层级:分组ID”为键，避免不同分组表中相同的数值 ID 相互覆盖。
     *
     * @param  array<int, array{id: int, level: int}>  $groups
     * @return array<string, Collection<int, Product>>
     */
    public function batchProducts(array $groups): array
    {
        $result = [];

        foreach ($groups as $group) {
            $groupId = (int) ($group['id'] ?? 0);
            $level = (int) ($group['level'] ?? 0);

            if ($groupId <= 0 || ! in_array($level, [1, 2, 3], true)) {
                continue;
            }

            $query = $this->productQuery();

            if ($level === 1) {
                $query->whereIn('product_group_id', ThirdProductGroup::query()
                    ->select('third_product_groups.id')
                    ->join('second_product_groups', 'second_product_groups.id', '=', 'third_product_groups.second_product_group_id')
                    ->where('second_product_groups.first_product_group_id', $groupId));
            } elseif ($level === 2) {
                $query->whereIn('product_group_id', ThirdProductGroup::query()
                    ->select('id')
                    ->where('second_product_group_id', $groupId));
            } else {
                $query->inCurrentProductGroup($groupId);
            }

            $products = $query
                ->orderBy('sort_order')
                ->orderBy('id')
                ->limit(500)
                ->get();

            $this->loadProductDisplays($products);
            $result[$level.':'.$groupId] = $products;
        }

        return $result;
    }

    /**
     * 一次性返回商品分组整树（三层全部分组 + 全部产品）。
     *
     * 供优惠券/活动等「按分类选择商品」场景一次请求构建选择树，
     * 替代前端递归逐层分页拉取（整树动辄几十个请求）造成的请求风暴。
     * 返回的分组保持 sort_order/id 排序，与分页接口一致。
     *
     * @return array{
     *     groups: Collection<int, FirstProductGroup|SecondProductGroup|ThirdProductGroup>,
     *     products: Collection<int, Product>
     * }
     */
    public function fullTree(): array
    {
        $firstGroups = FirstProductGroup::query()
            ->select(['id', 'code', 'name', 'sort_order', 'is_visible'])
            ->withCount(['secondProductGroups as children_count'])
            ->selectSub($this->productTreeCountSubquery('first_product_groups.id', 1), 'products_count')
            ->selectSub($this->directProductCountSubquery('first_product_groups.id', 1), 'direct_products_count')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $firstIds = $firstGroups->pluck('id')->all();

        $secondGroups = SecondProductGroup::query()
            ->select(['id', 'first_product_group_id', 'name', 'sort_order', 'is_visible'])
            ->whereIn('first_product_group_id', $firstIds)
            ->with(['firstProductGroup:id,code,name'])
            ->withCount(['thirdProductGroups as children_count'])
            ->selectSub($this->productTreeCountSubquery('second_product_groups.id', 2), 'products_count')
            ->selectSub($this->directProductCountSubquery('second_product_groups.id', 2), 'direct_products_count')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $secondIds = $secondGroups->pluck('id')->all();

        $thirdGroups = ThirdProductGroup::query()
            ->select(['id', 'second_product_group_id', 'name', 'sort_order', 'is_visible'])
            ->whereIn('second_product_group_id', $secondIds)
            ->with(['secondProductGroup:id,first_product_group_id,name', 'secondProductGroup.firstProductGroup:id,code,name'])
            ->withCount(['products as products_count', 'products as direct_products_count'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $thirdIds = $thirdGroups->pluck('id')->all();

        $products = $this->productQuery()
            ->whereIn('product_group_id', $thirdIds)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $this->loadProductDisplays($products);

        return [
            'groups' => $firstGroups->concat($secondGroups)->concat($thirdGroups),
            'products' => $products,
        ];
    }

    private function firstGroup(int $id): FirstProductGroup
    {
        $group = FirstProductGroup::query()->find($id);

        if (! $group instanceof FirstProductGroup) {
            throw new BusinessException('商品分组不存在', 40400, 404);
        }

        return $group;
    }

    private function secondGroup(int $id): SecondProductGroup
    {
        $group = SecondProductGroup::query()->find($id);

        if (! $group instanceof SecondProductGroup) {
            throw new BusinessException('商品分组不存在', 40400, 404);
        }

        return $group;
    }

    private function thirdGroup(int $id): ThirdProductGroup
    {
        $group = ThirdProductGroup::query()->find($id);

        if (! $group instanceof ThirdProductGroup) {
            throw new BusinessException('商品分组不存在', 40400, 404);
        }

        return $group;
    }

    private function productTreeCountSubquery(string $outerColumn, int $level): Builder
    {
        $query = Product::query()->selectRaw('COUNT(*)');

        return match ($level) {
            1 => $query
                ->join('third_product_groups as group_tree', 'group_tree.id', '=', 'products.product_group_id')
                ->join('second_product_groups as group_tree_parent', 'group_tree_parent.id', '=', 'group_tree.second_product_group_id')
                ->whereColumn('group_tree_parent.first_product_group_id', $outerColumn),
            2 => $query
                ->join('third_product_groups as group_tree', 'group_tree.id', '=', 'products.product_group_id')
                ->whereColumn('group_tree.second_product_group_id', $outerColumn),
            default => $query->whereColumn('products.product_group_id', $outerColumn),
        };
    }

    private function directProductCountSubquery(string $outerColumn, int $level): Builder
    {
        if ($level !== 3) {
            return Product::query()->selectRaw('COUNT(*)')->whereRaw('1 = 0');
        }

        return Product::query()
            ->selectRaw('COUNT(*)')
            ->whereColumn('products.product_group_id', $outerColumn);
    }

    /** @return Builder<Product> */
    private function productQuery(): Builder
    {
        // 只在字段名数组中查找 CPU 和内存的位置，避免传输大批无关镜像、磁盘选项。
        // 缺少标准字段或索引不匹配时，productDisplays 会分批回读完整配置。
        return Product::query()
            ->select([
                'id', 'product_group_id', 'service_type_code', 'product_type', 'custom_display_name',
                'pricing', 'status', 'sort_order', 'purchase_requires',
            ])
            ->selectRaw(<<<'SQL'
                JSON_LENGTH(config_options) AS option_count,
                JSON_TYPE(config_options) AS config_option_type,
                JSON_EXTRACT(config_options, '$[*].field') AS option_fields,
                JSON_EXTRACT(config_options, '$[*].option_type') AS option_types,
                JSON_EXTRACT(
                    config_options,
                    JSON_UNQUOTE(JSON_SEARCH(JSON_EXTRACT(config_options, '$[*].field'), 'one', 'cpu')),
                    JSON_UNQUOTE(JSON_SEARCH(JSON_EXTRACT(config_options, '$[*].field'), 'one', 'memory'))
                ) AS config_options
                SQL)
            ->with('productGroup.secondProductGroup.firstProductGroup');
    }

    private function keyword(array $filters): string
    {
        return trim((string) ($filters['keyword'] ?? ''));
    }

    private function status(array $filters): ?int
    {
        if (! array_key_exists('status', $filters) || $filters['status'] === null || $filters['status'] === '') {
            return null;
        }

        return (int) $filters['status'];
    }
}
