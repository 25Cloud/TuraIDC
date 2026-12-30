<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Services\Finance\CheckoutService;
use App\Support\ProductConfigOptionPresenter;
use App\Support\ProductPayType;

/**
 * 单件报价失败后的只读诊断。
 *
 * 只在正式报价已经返回 422 后运行，不重新发起报价、不访问上游。
 * 只检查公开可见的 chargeable 配置项，固定原因枚举；不输出隐藏字段、
 * 配置原串、上游错误、采购价或内部代理信息。
 */
final class QuoteDiagnosis
{
    /** 对外可记录的固定原因枚举（与 api_key_usage_logs.quote_reason 的 32 字符列匹配）。 */
    public const REASONS = [
        'invalid_cycle',
        'missing_config',
        'invalid_config',
        'image_unavailable',
        'unavailable',
    ];

    /** 与 HandlesOrderCalculation::TYPE_FIELD_MAP 相同的字段回退，仅用于识别可见选项键。 */
    private const TYPE_FIELD_MAP = [
        4 => 'ip_num',
        5 => 'os',
        6 => 'cpu',
        7 => 'cpu',
        8 => 'memory',
        9 => 'memory',
        10 => 'bw',
        11 => 'bw',
        12 => 'area',
        13 => 'system_disk_size',
        14 => 'system_disk_size',
        16 => 'cpu',
        17 => 'memory',
        18 => 'bw',
        19 => 'system_disk_size',
    ];

    public function __construct(private readonly CheckoutService $checkout) {}

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function explain(Product $product, string $billingCycle, array $config): array
    {
        $links = self::linksFor((int) $product->id);

        if (! $this->cycleCanBeQuoted($product, $billingCycle)) {
            return ['reason' => 'invalid_cycle'] + $links;
        }

        $options = $this->checkout->purchaseOptions($product)['config_options'];
        $optionKeys = array_map(static fn (array $option): string => (string) $option['key'], $options);

        // 可见的必选镜像全部不可选时，购买选项里不会有 os；只把它归类为镜像不可用，
        // 不把原始配置值或隐藏子项带回响应。
        if (! in_array('os', $optionKeys, true) && $this->hasVisibleRequiredImageOption($product)) {
            return ['reason' => 'image_unavailable'] + $links;
        }

        $missing = [];
        $invalid = [];
        foreach ($options as $option) {
            $key = (string) $option['key'];
            $value = $config[$key] ?? null;

            if ($this->isMissingValue($value)) {
                if ((bool) ($option['required'] ?? false)) {
                    $missing[] = $key;
                }

                continue;
            }

            if (($option['type'] ?? '') === 'select') {
                $choices = array_map(
                    static fn (array $choice): string => (string) ($choice['value'] ?? ''),
                    (array) ($option['choices'] ?? [])
                );
                if (! is_scalar($value) || ! in_array($this->scalarText($value), $choices, true)) {
                    $invalid[] = $key;
                }

                continue;
            }

            if (($option['type'] ?? '') === 'range' && ! $this->validRangeValue($value, $option)) {
                $invalid[] = $key;
            }
        }

        $invalid = array_values(array_unique($invalid));
        $missing = array_values(array_unique($missing));
        if ($invalid !== []) {
            return ['reason' => 'invalid_config', 'invalid_fields' => $invalid] + $links;
        }
        if ($missing !== []) {
            return ['reason' => 'missing_config', 'requires_config' => true, 'missing_fields' => $missing] + $links;
        }

        // 复用正式报价的配置归一与联动规则；失败字段只从可见项计算，绝不回显隐藏项。
        $normalized = $this->checkout->normalizeConfig($product, $config);
        try {
            $this->checkout->assertConfigDependencies($product, $normalized);
        } catch (BusinessException) {
            $dependencyFields = $this->dependencyInvalidFields($product, $normalized);

            return $dependencyFields !== []
                ? ['reason' => 'invalid_config', 'invalid_fields' => $dependencyFields] + $links
                : ['reason' => 'unavailable'] + $links;
        }

        return ['reason' => 'unavailable'] + $links;
    }

    /**
     * @return array{purchase_options_url: string, reference_prices_url: string}
     */
    public static function linksFor(int $productId): array
    {
        return [
            'purchase_options_url' => "/api/v2/open/products/{$productId}/purchase-options",
            'reference_prices_url' => "/api/v2/open/products/reference-prices?product_ids={$productId}",
        ];
    }

    /**
     * 与正式报价的周期分支保持一致：
     * - 试用：仅 hasTrial()（正试用价、已开启且有试用名额）时视为可用周期；
     * - 免费：仅 pay_type=free 时可用；
     * - 其它已知周期：有正基础价或存在可见配置项时，不提前判 invalid_cycle——
     *   弹性/零基础价商品可能完全由配置项定价，需交给可见配置校验与实际报价决定；
     * - 未知周期，或既无基础价也无可见配置项时，才是确定的 invalid_cycle。
     */
    private function cycleCanBeQuoted(Product $product, string $billingCycle): bool
    {
        if ($billingCycle === BillingCycle::ON_TRIAL) {
            return $product->hasTrial();
        }
        if ($billingCycle === BillingCycle::FREE) {
            return $product->payType() === ProductPayType::FREE;
        }
        if (BillingCycle::months($billingCycle) === null) {
            return false;
        }
        if ($product->getPriceByBillingCycle($billingCycle) > 0) {
            return true;
        }

        return $this->visibleConfigItems($product) !== [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function visibleConfigItems(Product $product): array
    {
        $items = [];
        foreach (ProductConfigOptionPresenter::present((array) $product->config_options) as $item) {
            if ((int) ($item['hidden'] ?? 0) === 1 || ($item['option_mode'] ?? '') === 'text') {
                continue;
            }
            $items[] = $item;
        }

        return $items;
    }

    private function hasVisibleRequiredImageOption(Product $product): bool
    {
        foreach ($this->visibleConfigItems($product) as $item) {
            if ((int) ($item['required'] ?? 0) === 1 && $this->optionKey($item) === 'os') {
                return true;
            }
        }

        return false;
    }

    /**
     * 与 HandlesOrderCalculation 的联动失败口径一致，但只返回可见字段。
     *
     * @param  array<string, mixed>  $normalized
     * @return list<string>
     */
    private function dependencyInvalidFields(Product $product, array $normalized): array
    {
        $fields = [];
        foreach ($this->visibleConfigItems($product) as $item) {
            $key = $this->optionKey($item);
            if ($key === '' || ! array_key_exists($key, $normalized)) {
                continue;
            }
            $dependsOn = $item['depends_on'] ?? null;
            if (! is_array($dependsOn)) {
                continue;
            }
            $depField = trim((string) ($dependsOn['field'] ?? ''));
            $allowed = array_values(array_filter(
                array_map(static fn (mixed $value): string => trim((string) $value), (array) ($dependsOn['values'] ?? [])),
                static fn (string $value): bool => $value !== ''
            ));
            if ($depField === '' || $allowed === []) {
                continue;
            }
            $depValue = $normalized[$depField] ?? null;
            $depValue = is_scalar($depValue) ? trim((string) $depValue) : '';
            if ($depValue === '' || ! in_array($depValue, $allowed, true)) {
                $fields[] = $key;
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function optionKey(array $item): string
    {
        $formKey = trim((string) ($item['form_key'] ?? ''));
        if ($formKey !== '') {
            return $formKey;
        }
        $field = trim((string) ($item['field'] ?? ''));
        if ($field !== '') {
            return $field;
        }
        $type = (int) ($item['option_type'] ?? -1);
        if (isset(self::TYPE_FIELD_MAP[$type])) {
            return self::TYPE_FIELD_MAP[$type];
        }
        $source = trim((string) ($item['option_name'] ?? $item['spec_key'] ?? ''));
        $parts = explode('|', $source, 2);

        return trim($parts[0]);
    }

    private function isMissingValue(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    private function scalarText(mixed $value): string
    {
        return is_string($value) ? trim($value) : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $option
     */
    private function validRangeValue(mixed $value, array $option): bool
    {
        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return false;
        }
        $text = is_string($value) ? trim($value) : (string) $value;
        if (! preg_match('/\A-?[0-9]+\z/', $text)) {
            return false;
        }
        $number = (int) $text;
        $min = max(0, (int) ($option['min'] ?? 0));
        $max = (int) ($option['max'] ?? 0);

        return $number >= $min && ($max <= 0 || $number <= $max);
    }
}
