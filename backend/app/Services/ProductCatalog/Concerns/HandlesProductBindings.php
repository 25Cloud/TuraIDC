<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog\Concerns;

use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\SiteCatalogCacheInvalidator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** CPU 型号和实例规格共用绑定格式，各自保留目录结构和启用状态的判定。 */
trait HandlesProductBindings
{
    abstract private function normalizeBinaryStatus(mixed $status): int;

    /**
     * @param  array<int, array<string, mixed>>  $catalog
     * @return array<int, array<string, mixed>>
     */
    public function saveCatalog(array $catalog): array
    {
        $normalized = $this->normalizeCatalog($catalog, true);

        Setting::setValue(
            self::SETTING_GROUP,
            self::SETTING_KEY,
            json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        app(SiteCatalogCacheInvalidator::class)->flush();

        return $normalized;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readStoredCatalog(): array
    {
        $storedValue = Setting::getValue(self::SETTING_GROUP, self::SETTING_KEY, '[]');
        $decoded = json_decode((string) $storedValue, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 每个目录只收集一次商品 ID，跨型号/规格去重；展示信息不跨目录或请求缓存。
     *
     * @param  array<int, mixed>  $bindingLists
     * @return array<int, array<string, string>>
     */
    private function bindingDisplays(array $bindingLists): array
    {
        $ids = [];
        foreach ($bindingLists as $bindings) {
            if (! is_array($bindings)) {
                continue;
            }
            foreach ($bindings as $binding) {
                $id = is_array($binding) ? (int) ($binding['product_id'] ?? 0) : 0;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        if ($ids === [] || ! Schema::hasTable('products')) {
            return [];
        }

        $resolver = app(ProductDisplayNameResolver::class);
        $displays = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            // 不把自定义名加进规格计算的输入：历史上它只参与显示名回退。
            $products = Product::query()->whereKey($chunk)->get(['id', 'purchase_requires', 'config_options']);
            $resolver->preloadProducts($products->all());
            foreach ($products as $product) {
                $id = (int) $product->id;
                $resolved = $resolver->resolveForProduct($product);
                $custom = trim($resolved['custom_display_name']);
                $spec = trim($resolved['product_spec_display']);
                $cpu = trim($resolved['cpu_memory_display']);
                $combined = trim($resolved['combined_display_name']);
                $displays[$id] = [
                    'display_name' => $custom ?: ($spec ?: ($cpu ?: ($combined ?: '未配置规格 #'.$id))),
                    'custom_display_name' => $custom,
                    'cpu_memory_display' => $cpu,
                    'product_spec_display' => $spec,
                    'combined_display_name' => $combined,
                ];
            }
        }

        return $displays;
    }

    /**
     * @param  array<int, array<string, string>>|null  $displays  官网只索引型号时传 null，不读取商品展示信息。
     * @return list<array<string, mixed>>
     */
    private function normalizeBindings(mixed $bindings, string $context, string $formatError, bool $strict, ?array $displays): array
    {
        if ($bindings === null || $bindings === '') {
            return [];
        }
        if (! is_array($bindings)) {
            throw new BusinessException($context.$formatError);
        }

        $rows = [];
        foreach ($bindings as $binding) {
            $id = is_array($binding) ? (int) ($binding['product_id'] ?? 0) : 0;
            if ($id <= 0) {
                if ($strict) {
                    throw new BusinessException($context.'存在无效绑定商品');
                }

                continue;
            }
            if (isset($rows[$id])) {
                continue;
            }

            $rows[$id] = ['product_id' => $id];
            if ($displays === null) {
                continue;
            }
            $fallback = '未配置规格 #'.$id;
            $rows[$id] += $displays[$id] ?? [
                'display_name' => $fallback,
                'custom_display_name' => '',
                'cpu_memory_display' => $fallback,
                'product_spec_display' => '',
                'combined_display_name' => '',
            ];
            $rows[$id] += [
                'category_full_name' => $this->limitText((string) ($binding['category_full_name'] ?? ''), 160),
                'primary_price' => $this->normalizeBindingPrice($binding['primary_price'] ?? []),
                'status' => $this->normalizeBinaryStatus($binding['status'] ?? 0),
            ];
        }

        return array_values($rows);
    }

    /**
     * @param  array<string, bool>  $seenValues
     */
    private function normalizeValue(string $value, string $prefix, array $seenValues): string
    {
        $normalized = Str::slug(trim($value), '_');

        if ($normalized === '') {
            $normalized = $prefix.'_'.Str::lower(Str::random(6));
        }

        $normalized = Str::limit($normalized, 60, '');
        $candidate = $normalized;
        $suffix = 2;

        while (isset($seenValues[$candidate])) {
            // 先给后缀留位，避免满长标识截断后永远命中同一项。
            $tail = '_'.$suffix++;
            $candidate = Str::limit($normalized, 60 - strlen($tail), '').$tail;
        }

        return $candidate;
    }

    private function normalizeLabel(string $value, string $errorMessage): string
    {
        $normalized = trim($value);

        if ($normalized === '') {
            throw new BusinessException($errorMessage);
        }

        return mb_substr($normalized, 0, 80);
    }

    /**
     * @return array{cycle: string, amount: string}
     */
    private function normalizeBindingPrice(mixed $price): array
    {
        if (! is_array($price)) {
            return [
                'cycle' => '',
                'amount' => '0.00',
            ];
        }

        $cycle = $this->limitText((string) ($price['cycle'] ?? ''), 40);
        $amount = trim((string) ($price['amount'] ?? '0.00'));

        if ($amount === '') {
            $amount = '0.00';
        } elseif (is_numeric($amount)) {
            $amount = number_format((float) $amount, 2, '.', '');
        } else {
            $amount = $this->limitText($amount, 40);
        }

        return [
            'cycle' => $cycle,
            'amount' => $amount,
        ];
    }

    private function limitText(string $value, int $maxLength): string
    {
        return mb_substr(trim($value), 0, $maxLength);
    }

    private function normalizeId(mixed $id, string $prefix, int $primaryIndex, ?int $secondaryIndex = null): string
    {
        $candidate = trim((string) $id);

        if ($candidate !== '') {
            return mb_substr($candidate, 0, 80);
        }

        $tail = $secondaryIndex === null ? (string) ($primaryIndex + 1) : ($primaryIndex + 1).'_'.($secondaryIndex + 1);

        return $prefix.'_'.Str::lower(Str::random(6)).'_'.$tail;
    }
}
