<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog;

use App\Constants\BillingCycle;
use App\Models\Product;
use App\Services\Finance\CheckoutService;
use App\Support\ProductConfigOptionPresenter;
use App\Support\ProductPayType;

/**
 * 官网展示价的「默认配置」加价口径。
 *
 * 背景：购买页会按前端 useWebsiteProductConfigurator::initProductDefaults() 的默认值
 * 自动选好一组配置并据此报价，但商品列表/卡片/SKU 表/详情周期按钮/SEO 只展示
 * product.pricing 的基础价。带默认配置加价的商品（如「CPU 型号：AMD EPYC」默认 +¥3.00）
 * 外面看起来就比实际默认报价便宜。
 *
 * 这里按与前端同一套规则选出默认配置（含 hidden 子项过滤、同 field 多条目按 form_key
 * 区分、数值项取 qty_minimum），再交给 CheckoutService::localConfigPricing()——
 * 与 quote 同一个 buildQuoteBreakdown——算出各可续费周期的配置加价，供资源层叠加到
 * 展示字段 primary_price / pricing_entries 上。只影响展示，不改变 quote 的 base_amount。
 */
class ProductDefaultConfigPriceResolver
{
    /** 与前端 websiteProductConfig.js 的 REGION_FIELD_KEYS 同口径 */
    private const REGION_FIELD_KEYS = ['region', 'area', 'location', 'zone', 'datacenter', 'node'];

    /** 与前端 websiteProductConfig.js 的 OS_KEYS 同口径 */
    private const OS_FIELD_KEYS = ['os', 'operating_system'];

    /** 与前端 QTY_OPTION_TYPES 同口径的数量型 option_type */
    private const QUANTITY_OPTION_TYPES = [4, 7, 9, 11, 14, 15, 16, 17, 18, 19];

    public function __construct(private readonly ?CheckoutService $checkoutService = null) {}

    /**
     * 默认配置下各可续费周期的加价。不适用（免费/一次性/试用/无基础价/无配置加价/异常）
     * 时返回空数组，调用方保持基础价即可。
     *
     * @return array<string, array{amount: float, setup_fee: float}>
     */
    public function resolve(Product $product): array
    {
        // 免费领取 / 一次性买断不走周期订阅，配置项不参与计价；试用周期的配置项也不加价。
        // 只给常规续费商品（recurring，未知值按 recurring 处理）叠加默认配置加价。
        if ($product->payType() !== ProductPayType::RECURRING) {
            return [];
        }

        $config = $this->defaultConfig($product);
        if ($config === []) {
            return [];
        }

        $pricing = is_array($product->pricing ?? null) ? $product->pricing : [];
        $checkout = $this->checkoutService ?? app(CheckoutService::class);
        $additions = [];

        foreach (array_keys(BillingCycle::RENEWABLE_LABELS) as $cycle) {
            $baseAmount = (float) ($pricing[$cycle] ?? 0);

            // 没有基础价的弹性商品由既有「最低配置起价」口径兜底，不能再叠一次配置加价；
            // 未知/缺失周期同样按基础价安全回退。
            if ($baseAmount <= 0) {
                continue;
            }

            try {
                $priced = $checkout->localConfigPricing($product, $config, $cycle);
            } catch (\Throwable) {
                // 历史脏数据/默认值超出可选范围等情况不能把展示价算崩，回退基础价。
                return [];
            }

            if ($priced['config_amount'] > 0 || $priced['config_setup_fee'] > 0) {
                $additions[$cycle] = [
                    'amount' => $priced['config_amount'],
                    'setup_fee' => $priced['config_setup_fee'],
                ];
            }
        }

        return $additions;
    }

    /**
     * 把默认配置加价叠加到按周期索引的价格表上（键顺序与取值精度保持既有口径）。
     *
     * @param  array<string, mixed>  $pricing
     * @param  array<string, array{amount: float, setup_fee: float}>  $additions
     * @return array<string, string>
     */
    public function applyToPricing(array $pricing, array $additions): array
    {
        $result = [];

        foreach ($pricing as $cycle => $amount) {
            $cycle = (string) $cycle;
            $value = is_numeric($amount) ? (float) $amount : 0.0;
            $value += (float) ($additions[$cycle]['amount'] ?? 0);
            $result[$cycle] = number_format($value, 2, '.', '');
        }

        return $result;
    }

    /**
     * 构造与前端 initProductDefaults() + buildConfigPayload() 同口径的默认配置。
     *
     * 键使用商品内唯一的 form_key：同 field（如 cpu）多条配置项各自独立，
     * 不会互相覆盖。值的形态与页面实际提交一致——单选为子项真实传参值，
     * 区间型为数量，地区为选项 value，OS 为第一个可见子项 id（与前端一致）。
     *
     * @return array<string, string|int>
     */
    public function defaultConfig(Product $product): array
    {
        $options = ProductConfigOptionPresenter::present((array) ($product->config_options ?? []));
        if ($options === []) {
            return [];
        }

        $config = [];
        $osKey = null;
        $osValue = null;
        $regionKey = null;
        $regionValue = null;

        foreach ($options as $item) {
            $key = $this->formKey($item);
            if ($key === '') {
                continue;
            }

            $hidden = (int) ($item['hidden'] ?? 0) === 1;

            // OS 与地区在前端是独立于 allParsedConfigs 的两块，先单独收口。
            if (in_array($key, self::OS_FIELD_KEYS, true)) {
                // 前端 osConfig：第一个可见（hidden !== 1）的 os 配置项。
                if ($osKey === null && ! $hidden) {
                    $osKey = $key;
                    $value = $this->firstOsVersionId($item);
                    if ($value !== '') {
                        $osValue = $value;
                    }
                }

                continue;
            }

            if (in_array($key, self::REGION_FIELD_KEYS, true)) {
                // 前端 regionOptions 合并所有地区类配置项按顺序取第一个候选，
                // 提交键落在第一条地区配置项的 key 上（默认未手选时）。
                if ($regionKey === null) {
                    $regionKey = $key;
                }

                if ($regionValue === null) {
                    $candidate = $this->firstOptionValue($item);
                    if ($candidate !== '') {
                        $regionValue = $candidate;
                    }
                }

                continue;
            }

            // 隐藏项与提示型项不进入默认配置（前端跳过提示项，不渲染隐藏项）。
            if ($hidden || trim((string) ($item['option_mode'] ?? '')) === ProductConfigOptionPresenter::MODE_TEXT) {
                continue;
            }

            if ($this->isNumberField($item)) {
                // 资源层下发的 qty_minimum 经 Presenter 补齐后总是数值，前端的默认数量即该最小值；
                // 只提交 > 0 的数量（与 buildConfigPayload 的 value > 0 过滤一致）。
                $number = (int) ($item['qty_minimum'] ?? 0);
                if ($number > 0) {
                    $config[$key] = $number;
                }

                continue;
            }

            $value = $this->firstOptionValue($item);
            if ($value !== '') {
                $config[$key] = $value;
            }
        }

        if ($regionKey !== null && $regionValue !== null) {
            $config[$regionKey] = $regionValue;
        }

        if ($osKey !== null && $osValue !== null) {
            $config[$osKey] = $osValue;
        }

        return $config;
    }

    /**
     * 配置项在表单里的唯一键：与前端 parseField() 同口径（form_key 优先，其次 field/spec_key 第一段）。
     *
     * @param  array<string, mixed>  $item
     */
    private function formKey(array $item): string
    {
        $formKey = trim((string) ($item['form_key'] ?? ''));
        if ($formKey !== '') {
            return $formKey;
        }

        $raw = trim((string) ($item['field'] ?? $item['spec_key'] ?? ''));
        $parts = explode('|', $raw);

        return trim($parts[0]);
    }

    /**
     * 非数量型配置项的默认提交值：第一个可见子项的真实传参值；没有子项时回落到
     * parameter（值|文案）的第一个值。与前端 parseSubOptions() / parseParamOptions() 同口径。
     *
     * @param  array<string, mixed>  $item
     */
    private function firstOptionValue(array $item): string
    {
        $subs = $this->visibleSubs($item);
        if ($subs !== []) {
            $value = trim((string) ($subs[0]['value'] ?? ''));
            if ($value === '') {
                $value = trim((string) ($subs[0]['option_name_first'] ?? ''));
            }
            if ($value === '') {
                $value = trim((string) ($subs[0]['id'] ?? ''));
            }

            return $value;
        }

        $options = $this->parseParameterOptions((string) ($item['parameter'] ?? ''));

        return (string) ($options[0]['id'] ?? '');
    }

    /**
     * OS 默认版本：与前端 buildOsGroups(preferSub) + initProductDefaults 同口径，
     * 取第一个可见子项 id；没有可见子项时回落到 parameter 的第一个值。
     *
     * @param  array<string, mixed>  $item
     */
    private function firstOsVersionId(array $item): string
    {
        foreach ($this->visibleSubs($item) as $sub) {
            $id = trim((string) ($sub['id'] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        $options = $this->parseParameterOptions((string) ($item['parameter'] ?? ''));

        return (string) ($options[0]['id'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<array<string, mixed>>
     */
    private function visibleSubs(array $item): array
    {
        $subs = $item['sub'] ?? [];
        if (! is_array($subs)) {
            return [];
        }

        return array_values(array_filter(
            $subs,
            static fn (mixed $sub): bool => is_array($sub) && (int) ($sub['hidden'] ?? 0) !== 1
        ));
    }

    /**
     * 是否数量型配置项：与前端 isNumberField() 同口径。
     *
     * @param  array<string, mixed>  $item
     */
    private function isNumberField(array $item): bool
    {
        $mode = trim((string) ($item['option_mode'] ?? ''));
        if ($mode === ProductConfigOptionPresenter::MODE_TEXT) {
            return false;
        }

        if ($mode === 'range') {
            return true;
        }

        if (in_array((int) ($item['option_type'] ?? -1), self::QUANTITY_OPTION_TYPES, true)) {
            return true;
        }

        $minQ = (int) ($item['qty_minimum'] ?? -1);
        $maxQ = (int) ($item['qty_maximum'] ?? -1);
        $parameter = trim((string) ($item['parameter'] ?? ''));
        if ($minQ >= 0 && $maxQ >= 0 && $minQ === $maxQ && $parameter === '' && $this->visibleSubs($item) === []) {
            return true;
        }

        return $parameter !== '' && ctype_digit($parameter);
    }

    /**
     * 解析 parameter（值|文案,值|文案），只保留默认值所需的 id。与前端 parseParamOptions() 同口径。
     *
     * @return list<array{id: string, label: string}>
     */
    private function parseParameterOptions(string $raw): array
    {
        $text = trim($raw);
        if ($text === '') {
            return [];
        }

        $segments = array_values(array_filter(
            array_map('trim', explode(',', $text)),
            static fn (string $segment): bool => $segment !== ''
        ));

        $pipeSegments = array_values(array_filter(
            $segments,
            static fn (string $segment): bool => str_contains($segment, '|')
        ));

        if (count($pipeSegments) <= 1 && count($segments) > 1) {
            $lastPipe = strrpos($text, '|');
            if ($lastPipe !== false && $lastPipe > 0) {
                return [[
                    'id' => trim(substr($text, 0, $lastPipe)),
                    'label' => trim(substr($text, $lastPipe + 1)),
                ]];
            }
        }

        $options = [];
        foreach ($segments as $segment) {
            $parts = explode('|', $segment);
            $id = trim((string) array_shift($parts));
            $label = trim(implode('|', $parts));
            $options[] = ['id' => $id, 'label' => $label !== '' ? $label : $id];
        }

        return $options;
    }
}
