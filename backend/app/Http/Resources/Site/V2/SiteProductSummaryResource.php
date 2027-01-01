<?php

declare(strict_types=1);

namespace App\Http\Resources\Site\V2;

use App\Http\Resources\Site\V2\Concerns\ResolvesSiteAgentDiscount;
use App\Models\Product;
use App\Services\ProductCatalog\ProductDefaultConfigPriceResolver;
use App\Services\ProductCatalog\ProductDescriptionService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductSpecHighlightService;
use App\Services\ProductCatalog\ProductStartingPriceResolver;
use App\Support\ProductGroupHierarchyFields;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteProductSummaryResource extends JsonResource
{
    use ResolvesSiteAgentDiscount;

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
        $pricing = $this->pricing($product);
        $primaryCycle = $this->primaryCycle($pricing);
        $primaryPrice = $primaryCycle !== '' ? $pricing[$primaryCycle] : '0.00';

        // 弹性商品（配置项组合定价）没有基础月价：起价回落到「最低配置」的月价之和，
        // 否则列表/详情会显示 ¥0.00。口径与 ProductSiteService、后台列表一致。
        if ((float) $primaryPrice <= 0) {
            $starting = app(ProductStartingPriceResolver::class)->resolve($product);
            if ($starting['source'] === 'config_options') {
                $primaryCycle = $starting['cycle'];
                $primaryPrice = $starting['amount'];
            }
        }
        // 列表主价格同样是「默认配置下的实际售价」：叠加默认配置加价，与详情/卡片同口径。
        // 基础价为 0 的弹性商品走上面的最低配置起价兜底，resolver 不会重复叠加。
        $defaultConfigPricing = app(ProductDefaultConfigPriceResolver::class)->resolve($product);
        if ($primaryCycle !== '' && isset($defaultConfigPricing[$primaryCycle])) {
            $primaryPrice = number_format(
                (float) $primaryPrice + $defaultConfigPricing[$primaryCycle]['amount'],
                2,
                '.',
                ''
            );
        }
        $agentDiscount = $this->siteAgentDiscount($product, $request, $primaryPrice);
        // 卡片式要靠这里渲染商品描述：列表式不读它，但同一份接口同时供两种形态使用，
        // 不按展示方式裁剪字段，避免运营切形态后才发现列表接口缺字段。
        // 描述的自动生成与 spec_highlights 同源，算一次两处用。
        $highlights = $specHighlight->resolveHighlightsForProduct($product);
        $description = app(ProductDescriptionService::class)->resolve($product, $highlights);

        return [
            'id' => (int) $product->id,
            'name' => (string) ($display['product_display_name'] !== '' ? $display['product_display_name'] : ($product->custom_display_name ?? '')),
            'display_name' => (string) $display['product_display_name'],
            'cpu_model_name' => (string) ($product->getAttribute('cpu_model_name') ?? ''),
            'cpu_base_frequency' => (string) ($product->getAttribute('cpu_base_frequency') ?? ''),
            'cpu_turbo_frequency' => (string) ($product->getAttribute('cpu_turbo_frequency') ?? ''),
            'product_type' => $productType,
            ...$hierarchy,
            'primary_cycle' => $primaryCycle,
            'primary_price' => $primaryPrice,
            'setup_fee' => number_format((float) ($product->setup_fee ?? 0), 2, '.', ''),
            'stock' => (int) ($product->stock ?? -1),
            'auto_setup' => (int) ($product->auto_setup ?? 0),
            'trial' => [
                'enabled' => $product->hasTrial(),
                'days' => (int) ($product->trial_days ?? 0),
                'price' => number_format($product->trialPrice(), 2, '.', ''),

                'once_per_user' => (int) ($product->trial_once_per_user ?? 1) === 1,

                'cycle_type' => $product->trialCycleType(),

                'max_per_user' => $product->trialMaxPerUser(),

                'num_rule' => $product->trialCountsActiveOnly(),

                'conditions' => $product->trialConditions(),
            ],
            'spec_highlights' => $highlights,
            'spec_highlight_text' => $specHighlight->highlightText($highlights),
            // 只下发 HTML：前台两种形态都只渲染它。source 是后台编辑器的概念，
            // 站点接口带出去没有消费方，列表一次 50 条时不白付这个字段。
            'description_html' => $description['html'],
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
            if (! in_array($cycle, ['monthly', 'quarterly', 'semiannually', 'annually'], true)) {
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
     */
    private function primaryCycle(array $pricing): string
    {
        foreach (['monthly', 'quarterly', 'semiannually', 'annually'] as $cycle) {
            if (isset($pricing[$cycle]) && (float) $pricing[$cycle] > 0) {
                return $cycle;
            }
        }

        return array_key_first($pricing) ?? '';
    }
}
