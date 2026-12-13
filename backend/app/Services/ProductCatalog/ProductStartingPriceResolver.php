<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog;

use App\Models\Product;

/**
 * 商品「起价」解析：统一前台首页、商品列表、商品详情、控制台与后台的展示口径。
 *
 * 背景：弹性商品（虚拟主机的空间/流量/带宽这类组合商品）在上游没有基础月价，
 * `products.pricing` 全是 0，按「取第一个大于 0 的周期价」的旧口径就会在
 * 首页、列表、控制台全部显示 ¥0.00，看起来像免费商品。
 *
 * 这里的口径（唯一）：
 *   1. `pricing` 里存在大于 0 的周期价 → 直接用第一个（保持既有行为，不动普通商品）；
 *   2. 全为 0（弹性商品）→ 起价 = 各「可见配置项分组」里最低月价之和。
 *      取每个分组的最低价，等于「按最低配置下单」的价格，也就是商家想让顾客看到的起步价。
 *   3. 两者都拿不到 → 仍返回 0，由调用方决定怎么展示（例如「待补价」）。
 */
class ProductStartingPriceResolver
{
    /** 配置项里带月价可能出现的键名（本地既有数据是 ZJMF 结构的 pricings[0].monthly） */
    private const MONTHLY_PRICE_KEYS = ['monthly', 'month'];

    /**
     * @return array{cycle: string, amount: string, source: 'pricing'|'config_options'|'none'}
     */
    public function resolve(Product $product): array
    {
        $pricing = is_array($product->pricing ?? null) ? $product->pricing : [];

        foreach ($pricing as $cycle => $amount) {
            if ((float) $amount > 0) {
                return [
                    'cycle' => (string) $cycle,
                    'amount' => number_format((float) $amount, 2, '.', ''),
                    'source' => 'pricing',
                ];
            }
        }

        $configAmount = $this->resolveMinConfigMonthly($product->config_options ?? null);
        if ($configAmount > 0) {
            return [
                'cycle' => 'monthly',
                'amount' => number_format($configAmount, 2, '.', ''),
                'source' => 'config_options',
            ];
        }

        return ['cycle' => '', 'amount' => '0.00', 'source' => 'none'];
    }

    /**
     * 按最低配置算月价：每个可见选项组取最低月价再求和。
     *
     * 只算「有价」的分组；不可见分组跳过（隐藏项顾客选不到，算进来会虚高）。
     *
     * 数量型分组（如「每月流量」，`qty_minimum=10`、单价 0.10/G）的价格是**单价 × 数量**，
     * 不能直接拿单价当整组价格：那样算出来是 0.10 而不是 10G 的 1.00，整体起价会偏低。
     * 有 `qty_minimum > 0` 的分组一律按最小可选数量计价。
     */
    public function resolveMinConfigMonthly(mixed $configOptions): float
    {
        if (! is_array($configOptions)) {
            return 0.0;
        }

        $total = 0.0;

        foreach ($configOptions as $option) {
            if (! is_array($option)) {
                continue;
            }

            if ((int) ($option['hidden'] ?? 0) === 1) {
                continue;
            }

            $minPrice = $this->minSubMonthlyPrice($option['sub'] ?? []);

            if ($minPrice !== null) {
                $total += $this->applyMinimumQuantity($minPrice, $option);
            }
        }

        return round($total, 2);
    }

    /**
     * 数量型分组按最小可选数量计价。
     *
     * `qty_minimum` 是该配置项允许的最小数量（流量这类按 G 计价的项才有）。
     * 为 0 或缺失表示「选一个方案」的普通单选组，不乘数量。
     */
    private function applyMinimumQuantity(float $unitPrice, array $option): float
    {
        $qtyMinimum = (int) ($option['qty_minimum'] ?? 0);

        if ($qtyMinimum <= 0) {
            return $unitPrice;
        }

        return $unitPrice * $qtyMinimum;
    }

    private function minSubMonthlyPrice(mixed $subs): ?float
    {
        if (! is_array($subs)) {
            return null;
        }

        $min = null;

        foreach ($subs as $sub) {
            if (! is_array($sub)) {
                continue;
            }

            if ((int) ($sub['hidden'] ?? 0) === 1) {
                continue;
            }

            $price = $this->subMonthlyPrice($sub);
            if ($price === null) {
                continue;
            }

            $min = $min === null ? $price : min($min, $price);
        }

        return $min;
    }

    /**
     * 取单个子选项的月价。
     *
     * 本地数据有两种形态：直接 `monthly` 字段，或上游原样的 `pricings[0].monthly`；
     * 后者是 ZJMF 的定价行，按币种可能有多行，取第一行非空的月价即可。
     */
    private function subMonthlyPrice(array $sub): ?float
    {
        foreach (self::MONTHLY_PRICE_KEYS as $key) {
            if (array_key_exists($key, $sub)) {
                $value = $this->toAmount($sub[$key]);
                if ($value !== null) {
                    return $value;
                }
            }
        }

        $pricings = $sub['pricings'] ?? null;
        if (is_array($pricings)) {
            foreach ($pricings as $row) {
                if (! is_array($row)) {
                    continue;
                }

                foreach (self::MONTHLY_PRICE_KEYS as $key) {
                    if (array_key_exists($key, $row)) {
                        $value = $this->toAmount($row[$key]);
                        if ($value !== null) {
                            return $value;
                        }
                    }
                }
            }
        }

        return null;
    }

    private function toAmount(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }
}
