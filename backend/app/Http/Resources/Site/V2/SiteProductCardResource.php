<?php

declare(strict_types=1);

namespace App\Http\Resources\Site\V2;

use App\Constants\BillingCycle;
use App\Http\Resources\Site\V2\Concerns\ResolvesSiteAgentDiscount;
use App\Models\Product;
use App\Services\ProductCatalog\ProductDefaultConfigPriceResolver;
use App\Services\ProductCatalog\ProductDescriptionService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductSpecHighlightService;
use App\Services\ProductCatalog\ProductStartingPriceResolver;
use App\Support\Money;
use App\Support\ProductGroupHierarchyFields;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteProductCardResource extends JsonResource
{
    use ResolvesSiteAgentDiscount;

    private const BILLING_CYCLES = BillingCycle::RENEWABLE_LABELS;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Product $product */
        $product = $this->resource;
        $display = app(ProductDisplayNameResolver::class)->resolveForProduct($product);
        $specHighlight = app(ProductSpecHighlightService::class);
        $hierarchy = ProductGroupHierarchyFields::fromProduct($product);
        $productType = (string) ($hierarchy['product_type'] ?? $hierarchy['service_type_code'] ?? $product->product_type ?? '');
        $basePricing = $this->pricing($product);
        // 展示价要与购买页按默认配置报价的合计口径一致：把默认配置的加价叠加到
        // 各可续费周期的展示价上（只影响展示字段，quote 的 base_amount 不变）。
        // `pricing` 仍下发商品基础价，展示用 `pricing_entries` / `primary_price`。
        $priceResolver = app(ProductDefaultConfigPriceResolver::class);
        $defaultConfigPricing = $priceResolver->resolve($product);
        $pricing = $priceResolver->applyToPricing($basePricing, $defaultConfigPricing);
        $primaryCycle = $this->primaryCycle($pricing);
        $primaryPrice = $primaryCycle !== '' ? $pricing[$primaryCycle] : '0.00';

        // 弹性商品（配置项组合定价）没有基础月价：起价回落到「最低配置」的月价之和，
        // 否则购物车卡片会显示 ¥0.00。口径与 ProductSiteService / 后台列表一致。
        if ((float) $primaryPrice <= 0) {
            $starting = app(ProductStartingPriceResolver::class)->resolve($product);
            if ($starting['source'] === 'config_options') {
                $primaryCycle = $starting['cycle'];
                $primaryPrice = $starting['amount'];
            }
        }
        $agentDiscount = $this->siteAgentDiscount($product, $request, $primaryPrice);
        // 分组浏览（/product-groups/{id}/products）用的就是这个资源，是购物车卡片网格
        // 的主要数据源，所以描述必须在这里下发；自动生成与 spec_highlights 同源，算一次两处用。
        $highlights = $specHighlight->resolveHighlightsForProduct($product);
        $description = app(ProductDescriptionService::class)->resolve($product, $highlights);

        return [
            'id' => (int) $product->id,
            'name' => (string) ($display['product_display_name'] !== '' ? $display['product_display_name'] : ($product->custom_display_name ?? '')),
            'display_name' => (string) $display['product_display_name'],
            'product_display_name' => (string) $display['product_display_name'],
            'combined_display_name' => (string) $display['combined_display_name'],
            'product_spec_display' => (string) $display['product_spec_display'],
            'cpu_memory_display' => (string) $display['cpu_memory_display'],
            'cpu_display' => (string) ($display['cpu_display'] ?? ''),
            'memory_display' => (string) ($display['memory_display'] ?? ''),
            'cpu_model_name' => (string) ($product->getAttribute('cpu_model_name') ?? ''),
            'cpu_base_frequency' => (string) ($product->getAttribute('cpu_base_frequency') ?? ''),
            'cpu_turbo_frequency' => (string) ($product->getAttribute('cpu_turbo_frequency') ?? ''),
            'product_type' => $productType,
            ...$hierarchy,
            'pricing' => $basePricing,
            'pricing_entries' => $this->pricingEntries($pricing, $product, $defaultConfigPricing),
            'primary_cycle' => $primaryCycle,
            'primary_price' => $primaryPrice,
            'setup_fee' => number_format((float) ($product->setup_fee ?? 0), 2, '.', ''),
            'stock' => (int) ($product->stock ?? -1),
            'auto_setup' => (int) ($product->auto_setup ?? 0),
            'allow_qty' => (bool) ($product->allow_qty ?? false),
            // 试用：卡片上要显示「试用价 + 天数」的角标，没有这组字段前端只能靠猜
            'trial' => [
                'enabled' => $product->hasTrial(),
                'days' => (int) ($product->trial_days ?? 0),
                'price' => number_format($product->trialPrice(), 2, '.', ''),
                // 折后试用价：与主周期同一套用户层级折扣（客户组/代理组）。不下发它前端
                // 只能显示原价，与主价格「¥4.50 9折」口径不一致。
                'discounted_price' => (static function () use ($product, $agentDiscount): string {
                    $price = (float) number_format($product->trialPrice(), 2, '.', '');
                    $rate = (float) ($agentDiscount['agent_discount_rate'] ?? 100);
                    if ($rate >= 100) {
                        return number_format($price, 2, '.', '');
                    }

                    return number_format(Money::round(Money::multiply($price, Money::divide($rate, 100))), 2, '.', '');
                })(),

                'once_per_user' => (int) ($product->trial_once_per_user ?? 1) === 1,

                'cycle_type' => $product->trialCycleType(),

                'max_per_user' => $product->trialMaxPerUser(),

                'num_rule' => $product->trialCountsActiveOnly(),

                'conditions' => $product->trialConditions(),
            ],
            'spec_highlights' => $highlights,
            'description_html' => $description['html'],
            'spec_highlight_text' => $specHighlight->highlightText($highlights),
            ...$agentDiscount,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function pricing(Product $product): array
    {
        $pricing = [];

        foreach ((array) ($product->pricing ?? []) as $cycle => $amount) {
            $cycle = (string) $cycle;
            if (! array_key_exists($cycle, self::BILLING_CYCLES)) {
                continue;
            }

            $pricing[$cycle] = is_numeric($amount)
                ? number_format((float) $amount, 2, '.', '')
                : '0.00';
        }

        return $pricing;
    }

    /**
     * @param  array<string, string>  $pricing
     * @param  array<string, array{amount: float, setup_fee: float}>  $defaultConfigPricing
     * @return array<int, array<string, string>>
     */
    private function pricingEntries(array $pricing, Product $product, array $defaultConfigPricing = []): array
    {
        $setupFee = number_format((float) ($product->setup_fee ?? 0), 2, '.', '');
        $entries = [];

        foreach (self::BILLING_CYCLES as $cycle => $label) {
            if (! array_key_exists($cycle, $pricing)) {
                continue;
            }

            $amount = $pricing[$cycle];
            // 默认配置里带子项初装费时，一并计入该周期的设置费与合计（与 quote 口径一致）。
            $entrySetupFee = (float) $setupFee + (float) ($defaultConfigPricing[$cycle]['setup_fee'] ?? 0);
            $entries[] = [
                'cycle' => $cycle,
                'label' => $label,
                'amount' => $amount,
                'setup_fee' => number_format($entrySetupFee, 2, '.', ''),
                'total_amount' => number_format((float) $amount + $entrySetupFee, 2, '.', ''),
            ];
        }

        return $entries;
    }

    /**
     * @param  array<string, string>  $pricing
     */
    private function primaryCycle(array $pricing): string
    {
        foreach (self::BILLING_CYCLES as $cycle => $_label) {
            if (isset($pricing[$cycle]) && (float) $pricing[$cycle] > 0) {
                return $cycle;
            }
        }

        return array_key_first($pricing) ?? '';
    }
}
