<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog;

use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\ProductUpstreamBinding;
use App\Models\SecondProductGroup;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\ProviderRegistry;

final class SitePurchaseLineCatalog
{
    public function __construct(private readonly ProviderRegistry $providers) {}

    /** @param array<int, SecondProductGroup> $groups */
    public function attach(array $groups): void
    {
        $drivers = array_filter($this->providers->all(), static fn ($driver) => $driver->supports(ProvidesManagedProductImport::class));
        if (! $drivers || ! $groups) {
            return;
        }

        // 只聚合当前页公开目录，不加载商品详情、采购配置或价格。多条绑定与购买时一样取最新启用项。
        $rows = Product::query()->onSale()->toBase()
            ->join('third_product_groups as g', 'g.id', '=', 'products.product_group_id')
            ->join('product_upstream_bindings as b', 'b.product_id', '=', 'products.id')
            ->whereIn('g.second_product_group_id', array_map(static fn ($group): int => (int) $group->id, $groups))
            ->where('g.is_visible', 1)
            ->whereIn('b.provider_key', array_keys($drivers))
            ->where('b.status', 1)
            ->where('b.id', ProductUpstreamBinding::query()->select('id')
                ->whereColumn('product_id', 'products.id')->where('status', 1)->orderByDesc('id')->limit(1))
            ->select('g.second_product_group_id', 'g.id', 'g.name', 'b.provider_key')
            ->selectRaw("COUNT(*) AS product_count, MIN(cpu_model) AS model, COUNT(DISTINCT COALESCE(cpu_model, '')) AS model_count")
            ->groupBy('g.second_product_group_id', 'g.id', 'g.name', 'g.sort_order', 'b.provider_key')
            ->orderBy('g.sort_order')->orderBy('g.id')
            ->get()->groupBy('second_product_group_id');

        $catalogs = [];
        foreach ($groups as $group) {
            $children = $rows->get($group->id);
            // 混合来源、绑定不全时保留普通目录，不能漏掉同组的其他在售商品。
            if ((int) $group->getAttribute('direct_products_count') > 0
                || ! $children || $children->sum('product_count') !== (int) $group->getAttribute('child_products_count')
                || $children->pluck('provider_key')->unique()->count() !== 1) {
                continue;
            }
            $key = $children->first()->provider_key;
            if (! array_key_exists($key, $catalogs)) {
                try {
                    $catalogs[$key] = $drivers[$key]->resolve(ProvidesManagedProductImport::class);
                } catch (BusinessException) {
                    // 插件停用期间仍能打开普通选购目录。
                    $catalogs[$key] = null;
                }
            }
            $catalog = $catalogs[$key];
            if (! $catalog instanceof ProvidesManagedProductImport) {
                continue;
            }

            $lines = [];
            foreach ($children as $child) {
                $model = (int) $child->model_count === 1 ? trim((string) $child->model) : '';
                $line = $catalog->purchaseLine($group->name, $child->name, $model);
                $lines[] = [
                    'id' => (int) $child->id,
                    'name' => $line['name'],
                    'region' => $line['region'],
                    'model' => $model,
                    'product_count' => (int) $child->product_count,
                ];
            }
            $group->setAttribute('purchase_lines', $lines);
        }
    }
}
