<?php

declare(strict_types=1);

namespace App\Http\Resources\Site\V2;

use App\Constants\BillingCycle;
use App\Constants\ProductType;
use App\Http\Resources\Site\V2\Concerns\ResolvesSiteAgentDiscount;
use App\Models\Product;
use App\Services\ProductCatalog\ProductDefaultConfigPriceResolver;
use App\Services\ProductCatalog\ProductDescriptionService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductSiteService;
use App\Services\ProductCatalog\ProductSpecHighlightService;
use App\Services\ProductCatalog\ProductStartingPriceResolver;
use App\Support\ProductConfigOptionPresenter;
use App\Support\ProductGroupHierarchyFields;
use App\Support\ProductPayType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteProductDetailResource extends JsonResource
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
        $cpuModelPayload = app(ProductSiteService::class)->cpuModelPayloadForProduct($product);
        $productType = (string) ($hierarchy['product_type'] ?? $hierarchy['service_type_code'] ?? $product->product_type ?? '');
        $basePricing = $this->pricing($product);
        // 展示价（周期按钮/primary_price）与购买页按默认配置报价的合计口径一致：
        // 叠加默认配置加价只影响展示字段，quote 的 base_amount 仍是商品基础价。
        // `pricing` 仍下发商品基础价，展示用 `pricing_entries` / `primary_price`。
        $priceResolver = app(ProductDefaultConfigPriceResolver::class);
        $defaultConfigPricing = $priceResolver->resolve($product);
        $pricing = $priceResolver->applyToPricing($basePricing, $defaultConfigPricing);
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
        $agentDiscount = $this->siteAgentDiscount($product, $request, $primaryPrice);
        // 描述的自动生成与 spec_highlights 同源，算一次两处用
        $highlights = $specHighlight->resolveHighlightsForProduct($product);
        $description = app(ProductDescriptionService::class)->resolve($product, $highlights);

        return [
            'id' => (int) $product->id,
            'name' => (string) ($display['product_display_name'] !== '' ? $display['product_display_name'] : ($product->custom_display_name ?? '')),
            'display_name' => (string) $display['product_display_name'],
            'product_display_name' => (string) $display['product_display_name'],
            'product_spec_display' => (string) $display['product_spec_display'],
            'combined_display_name' => (string) $display['combined_display_name'],
            'cpu_memory_display' => (string) $display['cpu_memory_display'],
            'cpu_display' => (string) ($display['cpu_display'] ?? ''),
            'memory_display' => (string) ($display['memory_display'] ?? ''),
            ...$cpuModelPayload,
            'product_type' => $productType,
            'type' => $productType,
            'type_label' => ProductType::businessLabelWithFallback($productType, (string) ($hierarchy['first_product_group_name'] ?? '')),
            ...$hierarchy,
            'pricing' => $basePricing,
            'pricing_entries' => $this->pricingEntries($pricing, $product, $defaultConfigPricing),
            'primary_cycle' => $primaryCycle,
            'primary_price' => $primaryPrice,
            'setup_fee' => number_format((float) ($product->setup_fee ?? 0), 2, '.', ''),
            'stock' => (int) ($product->stock ?? -1),
            'auto_setup' => (int) ($product->auto_setup ?? 0),
            'allow_qty' => (bool) ($product->allow_qty ?? false),
            // 试用：前台周期按钮直接读 pricing_entries 里追加的 ontrial 条目；
            // 这个块给卡片/摘要与「试用 N 天」文案复用，口径唯一
            'trial' => $this->trialPayload($product),
            ...$agentDiscount,
            'group' => $this->groupPayload($hierarchy, $productType, $display),
            'config_options' => $this->trimConfigOptions($product->config_options),
            'siblings' => [],
            'spec_highlights' => $highlights,
            'spec_highlight_text' => $specHighlight->highlightText($highlights),
            'description_html' => $description['html'],
        ];
    }

    /**
     * @param  array<string, mixed>  $hierarchy
     * @param  array<string, mixed>  $display
     * @return array<string, mixed>
     */
    private function groupPayload(array $hierarchy, string $productType, array $display): array
    {
        return [
            'id' => $hierarchy['effective_product_group_id'],
            'product_type' => $productType,
            'product_type_id' => (int) ($hierarchy['first_product_group_id'] ?? 0),
            'product_type_label' => ProductType::businessLabelWithFallback($productType, (string) ($hierarchy['first_product_group_name'] ?? '')),
            'name' => $hierarchy['third_product_group_name'] ?? $hierarchy['second_product_group_name'] ?? '',
            'display_name' => (string) ($display['product_display_name'] ?? ''),
            'slogan' => $hierarchy['third_product_group_description'] ?? $hierarchy['second_product_group_description'] ?? '',
            'parent_id' => $hierarchy['second_product_group_id'],
            'parent_product_type' => $productType,
            'parent_product_type_id' => (int) ($hierarchy['first_product_group_id'] ?? 0),
            'parent_name' => $hierarchy['second_product_group_name'] ?? '',
            'parent_display_name' => $hierarchy['second_product_group_name'] ?? '',
            'parent_slogan' => $hierarchy['second_product_group_description'] ?? '',
            ...$hierarchy,
            'full_name' => $this->categoryFullName($hierarchy),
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
        $payType = $product->payType();

        // 免费领取：单条 free 周期、0 元，走既有零元账单直接收口链路
        if ($payType === ProductPayType::FREE) {
            return [[
                'cycle' => BillingCycle::FREE,
                'label' => '免费领取',
                'amount' => '0.00',
                'setup_fee' => '0.00',
                'total_amount' => '0.00',
                'pay_type' => ProductPayType::FREE,
            ]];
        }

        // 一次性买断：单条 one_time 周期，价格取 pricing.one_time。
        // 注意直接读商品 pricing：$pricing 参数已按 RENEWABLE 周期白名单过滤过，
        // 不含 one_time 键。
        if ($payType === ProductPayType::ONETIME) {
            $rawPricing = (array) ($product->pricing ?? []);
            $onetimeAmount = number_format((float) ($rawPricing[BillingCycle::ONE_TIME] ?? 0), 2, '.', '');
            $onetimeSetupFee = number_format($product->getSetupFeeByBillingCycle(BillingCycle::ONE_TIME), 2, '.', '');

            return [[
                'cycle' => BillingCycle::ONE_TIME,
                'label' => '一次性买断',
                'amount' => $onetimeAmount,
                'setup_fee' => $onetimeSetupFee,
                'total_amount' => number_format((float) $onetimeAmount + (float) $onetimeSetupFee, 2, '.', ''),
                'pay_type' => ProductPayType::ONETIME,
            ]];
        }

        // 每周期独立初装费（对齐魔方定价表）：按周期取 setup_fees，未配置回落全局
        $setupFee = number_format((float) ($product->setup_fee ?? 0), 2, '.', '');
        $entries = [];

        foreach (self::BILLING_CYCLES as $cycle => $label) {
            if (! array_key_exists($cycle, $pricing)) {
                continue;
            }

            $amount = $pricing[$cycle];
            // 默认配置里带子项初装费时，一并计入该周期的设置费与合计（与 quote 口径一致）。
            $entrySetupFeeValue = $product->getSetupFeeByBillingCycle($cycle)
                + (float) ($defaultConfigPricing[$cycle]['setup_fee'] ?? 0);
            $entrySetupFee = number_format($entrySetupFeeValue, 2, '.', '');
            $entries[] = [
                'cycle' => $cycle,
                'label' => $label,
                'amount' => $amount,
                'setup_fee' => $entrySetupFee,
                'total_amount' => number_format((float) $amount + $entrySetupFeeValue, 2, '.', ''),
            ];
        }

        // 试用周期：pricing_entries 是前台周期按钮的唯一数据源，
        // 追加一条 ontrial 就让试用出现在购买页的周期选择里。
        // 试用不收设置费（total = 试用价），否则「免费试用」会变成付设置费。
        if ($product->hasTrial()) {
            $trialPrice = number_format($product->trialPrice(), 2, '.', '');
            // 时长单位来自 trial_cycle_type：魔方按小时卖试用（生产实测 CNMCDN
            // 的 CDN 商品全是「6 小时 ¥0.50」），写死「天」会让客户看到
            // 「试用 6 天」却只拿到 6 小时。
            $trialCycleType = $product->trialCycleType();
            $trialUnit = $trialCycleType === 'hour' ? '小时' : '天';
            $entries[] = [
                'cycle' => BillingCycle::ON_TRIAL,
                'label' => sprintf('试用 %d %s', (int) $product->trial_days, $trialUnit),
                'amount' => $trialPrice,
                'setup_fee' => '0.00',
                'total_amount' => $trialPrice,
                'trial_days' => (int) $product->trial_days,
                // 单位同时下发：前端合计区/角标按它渲染，不再各自猜「天」
                'trial_cycle_type' => $trialCycleType,
                'trial_unit_label' => $trialUnit,
            ];
        }

        return $entries;
    }

    /**
     * 试用信息（卡片与详情共用）。未开启试用时 enabled=false，前端按此隐藏入口。
     *
     * @return array{enabled:bool,days:int,price:string,once_per_user:bool}
     */
    private function trialPayload(Product $product): array
    {
        return [
            'enabled' => $product->hasTrial(),
            'days' => (int) ($product->trial_days ?? 0),
            'price' => number_format($product->trialPrice(), 2, '.', ''),

            'once_per_user' => (int) ($product->trial_once_per_user ?? 1) === 1,

            'cycle_type' => $product->trialCycleType(),

            'max_per_user' => $product->trialMaxPerUser(),

            'num_rule' => $product->trialCountsActiveOnly(),

            'conditions' => $product->trialConditions(),
        ];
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

    private function trimConfigOptions(mixed $configOptions): array
    {
        if (! is_array($configOptions)) {
            return [];
        }

        // 历史商品的 config_options 仍是旧结构（缺 option_mode/text_content/qty_step），
        // 读取时补齐，避免要求用户逐个商品重新拉一次模板。
        $configOptions = ProductConfigOptionPresenter::present($configOptions);

        return collect($configOptions)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(function (array $item, int $index): array {
                $clean = $this->removeSensitiveKeys($item);

                return [
                    'id' => isset($clean['id']) ? (int) $clean['id'] : 0,
                    'field' => trim((string) ($clean['field'] ?? '')),
                    'spec_key' => trim((string) ($clean['spec_key'] ?? '')),
                    'name' => trim((string) ($clean['name'] ?? $clean['option_name'] ?? '')),
                    'description' => trim((string) ($clean['description'] ?? '')),
                    'hidden' => (int) ($clean['hidden'] ?? 0),
                    'required' => (int) ($clean['required'] ?? 0),
                    'sort_order' => (int) ($clean['sort_order'] ?? $clean['order'] ?? ($index + 1)),
                    'option_type' => isset($clean['option_type']) ? (int) $clean['option_type'] : null,
                    'option_mode' => trim((string) ($clean['option_mode'] ?? '')),
                    'parameter' => trim((string) ($clean['parameter'] ?? '')),
                    'qty_minimum' => $clean['qty_minimum'] ?? null,
                    'qty_maximum' => $clean['qty_maximum'] ?? null,
                    'qty_step' => $clean['qty_step'] ?? null,
                    'qty_stage' => $clean['qty_stage'] ?? null,
                    'unit' => trim((string) ($clean['unit'] ?? '')),
                    'suffix_text' => trim((string) ($clean['suffix_text'] ?? '')),
                    // 提示型配置项（option_mode=text）的展示文案，供前台渲染购买须知
                    'text_content' => trim((string) ($clean['text_content'] ?? '')),
                    'submit_field' => trim((string) ($clean['submit_field'] ?? $clean['field'] ?? '')),
                    // 商品内唯一的表单键：上游 field 被复用时（虚拟主机/CDN 全部配置项
                    // 都是 cpu）前台用它区分各项，提交给上游仍映射回 field。
                    'form_key' => trim((string) ($clean['form_key'] ?? $clean['field'] ?? '')),
                    // 配置项联动（对齐魔方商品编辑的「配置项联动」）：
                    // {field, values[]} 表示仅当依赖项取值为 values 内时本项可选
                    'depends_on' => $this->trimConfigDependsOn($clean['depends_on'] ?? null),
                    'sub' => $this->trimSubOptions($clean['sub'] ?? []),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * 配置项联动条件白名单：{field: string, values: string[]}；
     * 结构不完整一律 null（无联动）。
     *
     * @return array{field: string, values: list<string>}|null
     */
    private function trimConfigDependsOn(mixed $dependsOn): ?array
    {
        if (! is_array($dependsOn)) {
            return null;
        }

        $field = trim((string) ($dependsOn['field'] ?? ''));
        $values = array_values(array_filter(
            array_map(static fn (mixed $value): string => trim((string) $value), (array) ($dependsOn['values'] ?? [])),
            static fn (string $value): bool => $value !== ''
        ));

        if ($field === '' || $values === []) {
            return null;
        }

        return ['field' => $field, 'values' => $values];
    }

    private function trimSubOptions(mixed $subOptions): array
    {
        if (! is_array($subOptions)) {
            return [];
        }

        return collect($subOptions)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(function (array $item, int $index): array {
                $clean = $this->removeSensitiveKeys($item);

                return [
                    'id' => isset($clean['id']) ? (string) $clean['id'] : '',
                    'label' => trim((string) ($clean['label'] ?? '')),
                    'version' => trim((string) ($clean['version'] ?? '')),
                    'option_name' => trim((string) ($clean['option_name'] ?? '')),
                    // 真实传参值：上游 parameter 里的值，提交给上游用；
                    // 不能只给 sub 的自增 id，否则前台会把 id 当参数提交。
                    'value' => trim((string) ($clean['value'] ?? $clean['option_name_first'] ?? '')),
                    'option_name_first' => trim((string) ($clean['option_name_first'] ?? '')),
                    'hidden' => (int) ($clean['hidden'] ?? 0),
                    'sort_order' => (int) ($clean['sort_order'] ?? $clean['order'] ?? $index),
                    'qty_minimum' => $clean['qty_minimum'] ?? null,
                    'qty_maximum' => $clean['qty_maximum'] ?? null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $hierarchy
     */
    private function categoryFullName(array $hierarchy): string
    {
        return collect([
            $hierarchy['first_product_group_name'] ?? '',
            $hierarchy['second_product_group_name'] ?? '',
            $hierarchy['third_product_group_name'] ?? '',
        ])
            ->map(fn (mixed $value): string => trim((string) $value))
            ->filter(fn (string $value): bool => $value !== '')
            ->implode(' / ');
    }

    private function removeSensitiveKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $clean = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                continue;
            }

            $clean[$key] = $this->removeSensitiveKeys($item);
        }

        return $clean;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        foreach (['password', 'secret', 'api_key', 'raw_response', 'third_party_response'] as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }
}
