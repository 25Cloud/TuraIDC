<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Services\Finance\CheckoutService;
use App\Support\ProductConfigOptionPresenter;
use App\Support\TextSanitizer;

/** 两种代理协议共用的选项 ID、站内表单键与实际提交值转换。 */
class V10ProductOptions
{
    public function __construct(private readonly CheckoutService $checkout) {}

    public function definitions(Product $product): array
    {
        $options = [];
        foreach (ProductConfigOptionPresenter::present($product->config_options) as $item) {
            if (! empty($item['hidden']) || $item['option_mode'] === 'text') {
                continue;
            }
            $id = (int) ($item['id'] ?? 0);
            // 站内原生规格只有表单字段。用商品和字段生成稳定的正整数，不依赖选项排列顺序。
            if ($id <= 0 && $item['form_key'] !== '') {
                $id = 1000000000 + crc32($product->id.':'.$item['form_key']) % 1000000000;
            }
            $type = (int) ($item['option_type'] ?? 1);
            $range = $item['option_mode'] === 'range' || ProductConfigOptionPresenter::isRangeOptionType($type);
            if ($id <= 0 || isset($options[$id]) || $type < 1 || $type > 19) {
                throw new BusinessException('该商品的配置项暂不支持 V10 订购');
            }
            $min = $item['qty_minimum'];
            $max = $item['qty_maximum'];
            $subs = [];
            foreach ($item['sub'] as $sub) {
                if (! empty($sub['hidden'])) {
                    continue;
                }
                $sid = (int) ($sub['id'] ?? 0);
                if (! $range && ($sid <= 0 || isset($subs[$sid]))) {
                    throw new BusinessException('商品子选项编号无效');
                }
                $label = TextSanitizer::cleanHtml((string) ($sub['option_name'] ?? $sub['label'] ?? ''));
                $row = ['id' => $sid, 'option_name' => $label];
                if ($range) {
                    $subs[] = $row + [
                        'qty_minimum' => (int) ($sub['qty_minimum'] ?? $min),
                        'qty_maximum' => (int) ($sub['qty_maximum'] ?? $max),
                    ];
                } else {
                    $subs[$sid] = $row + [
                        'value' => $sub['option_name_first'],
                        'country_code' => (string) ($sub['country_code'] ?? ''),
                    ];
                }
            }
            if ($range && ! $item['sub']) {
                $subs[] = ['id' => $id, 'option_name' => '', 'qty_minimum' => $min, 'qty_maximum' => $max];
            }
            if (! $subs || ($range && ($max <= 0 || $max < $min))) {
                throw new BusinessException('商品配置项暂无可售规格');
            }
            $options[$id] = [
                'id' => $id,
                'option_name' => TextSanitizer::cleanHtml((string) ($item['name'] ?? $item['option_name'] ?? $item['field'] ?? '')),
                'option_type' => $range && ! ProductConfigOptionPresenter::isRangeOptionType($type) ? 4 : $type,
                'qty_minimum' => $min,
                'qty_maximum' => $max,
                'qty_step' => $item['qty_step'],
                'unit' => TextSanitizer::cleanHtml($item['unit']),
                'sub' => $subs,
                'field' => $item['form_key'],
                'required' => (int) ($item['required'] ?? 0) === 1,
                'range' => $range,
            ];
        }

        return $options;
    }

    public function checkValue(array $option, mixed $value): int
    {
        if ((! is_string($value) && ! is_int($value)) || filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new BusinessException('配置项取值无效');
        }
        $value = (int) $value;
        if ($option['range']) {
            $min = $option['qty_minimum'];
            if ($value >= $min && $value <= $option['qty_maximum'] && ($value - $min) % $option['qty_step'] === 0) {
                foreach ($option['sub'] as $sub) {
                    if ($sub['qty_minimum'] <= $value && $value <= $sub['qty_maximum']) {
                        return $value;
                    }
                }
            }
        } elseif (isset($option['sub'][$value]) || ($option['option_type'] === 3 && $value === 0)) {
            return $value;
        }

        throw new BusinessException('配置项已失效或超出可选范围');
    }

    /** 同时回传两种结构时逐项比对，避免试算与结算使用不同规格。 */
    public function selection(Product $product, array $input, bool $nativeCloud = false): array
    {
        $options = $this->definitions($product);
        $nested = $input['upstream_product']['config_options'] ?? [];
        $sources = [$input['configoption'] ?? [], $nested['configoption'] ?? []];
        unset($nested['cycle'], $nested['configoption']);
        $sources[] = $nested;
        $selected = [];
        $fields = array_column($options, 'id', 'field');
        foreach ($sources as $source) {
            // 模块会将主机名和密码同时放进 configoption，站内只接收顶层 host。
            unset($source['host'], $source['password']);
            foreach ($source as $key => $value) {
                $id = is_int($key) ? $key : ($fields[$key] ?? null);
                $option = $options[$id] ?? throw new BusinessException('商品配置项不存在');
                if (is_string($key) && ! $option['range'] && is_scalar($value)) {
                    foreach ($option['sub'] as $sub) {
                        if ($sub['value'] === (string) $value) {
                            $value = $sub['id'];
                            break;
                        }
                    }
                }
                $value = $this->checkValue($option, $value);
                if (isset($selected[$id]) && $selected[$id] !== $value) {
                    throw new BusinessException('商品配置项取值不一致');
                }
                $selected[$id] = $value;
            }
        }

        $details = [];
        $fields = [];
        $selection = $selected;
        ksort($selection);
        foreach ($options as $id => $option) {
            // mf_cloud 只有点击添加后才会传数据盘，空数组经财务表单编码后整个字段消失。
            if ($nativeCloud && ! isset($selected[$id]) && ! $option['required']
                && in_array($option['field'], ['data_disk_size', 'data_disk'], true)) {
                continue;
            }
            $value = $selected[$id] ?? throw new BusinessException('缺少商品配置项');
            if ($value === 0 && $option['option_type'] === 3) {
                unset($selected[$id]);

                continue;
            }
            // 已校验的子项先还原为站内真实取值，避免将生成的展示编号传给供应商。
            if ($option['field'] !== '') {
                $fields[$option['field']] = $option['range'] ? $value : $option['sub'][$value]['value'];
                unset($selected[$id]);
            }
            $details[] = [
                'field' => $option['field'],
                'option_name' => $option['option_name'],
                'suboption_name' => $option['range'] ? $value.$option['unit'] : $option['sub'][$value]['option_name'],
            ];
        }
        $config = $fields + $this->checkout->normalizeUpstreamConfigOptions($product, $selected);
        if (! empty($input['host'])) {
            $config['hostname'] = $input['host'];
        }

        return [$this->checkout->normalizeConfig($product, $config), $details, $selection];
    }
}
