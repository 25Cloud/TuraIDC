<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Support\TextSanitizer;

final readonly class KuaikuaiEcsOptions
{
    private const MAX_DATA_DISKS = 10;

    public function __construct(private KuaikuaiEcsCatalog $catalog) {}

    public function ranges(array $spec, array $rules): array
    {
        $ranges = [];
        $disks = $rules['disk'] ?? [];
        $system = $this->diskRule($disks, 1, $spec['system_disk_size']);
        if ($system !== null) {
            $ranges['system_disk_size'] = $this->diskRange(4, 'system_disk_size', '系统盘', $system, false, 19);
        }
        $bandwidth = $this->bandwidthRange($spec['bandwidth'], $rules['bandwidth'] ?? []);
        if ($bandwidth !== null) {
            $ranges['bw'] = $bandwidth;
        }
        $data = $this->diskRule($disks, 2);
        if ($data !== null) {
            for ($index = 1; $index <= min($data['count'], self::MAX_DATA_DISKS); $index++) {
                $field = $index === 1 ? 'data_disk_size' : "data_disk_size_{$index}";
                $ranges[$field] = $this->diskRange(9 + $index, $field, $index === 1 ? '数据盘' : "数据盘 {$index}", $data, true, 15);
            }
        }

        return $ranges;
    }

    /**
     * 按当前套餐校验选择。缺少选配的旧账单继续使用绑定的基础规格。
     */
    public function selection(array $spec, array $config, array $options): array
    {
        $fixed = [
            'cpu' => $spec['cpu_num'], 'memory' => $spec['memory'], 'net_type' => 1,
            'net_type_id' => $spec['net_type_id'], 'bill_method' => 1, 'bandwidth' => $spec['bandwidth'],
        ];
        $selectedSpec = $spec;
        $disks = [];
        $intranet = 1;
        $options = array_column($options, null, 'field');
        foreach ($config as $field => $value) {
            if (in_array($field, ['os', 'hostname'], true)) {
                continue;
            }
            if (isset($fixed[$field])) {
                throw_if((string) $fixed[$field] !== (string) $value, new BusinessException('快快套餐的基础机型和网络不可更改'));

                continue;
            }
            if ($field === 'allocate_intranet_ip') {
                throw_if(! in_array((string) $value, ['1', '2'], true), new BusinessException('内网 IP 选项无效'));
                $intranet = (int) $value;

                continue;
            }
            $specKey = match ($field) {
                'system_disk_size' => 'system_disk_size',
                'bw' => 'bandwidth',
                default => null,
            };
            $isDataDisk = is_string($field) && preg_match('/^data_disk_size(?:_([2-9]|10))?$/D', $field, $match) === 1;
            throw_if($specKey === null && ! $isDataDisk, new BusinessException('当前快快套餐不支持该选配'));
            $number = $this->integer($value);
            if ($specKey !== null && $number === $spec[$specKey]) {
                continue;
            }
            $this->assertRange($options[$field] ?? [], $number);
            if ($isDataDisk) {
                $disks[(int) ($match[1] ?? 1)] = ['type' => 'SSD', 'size' => $number];
            } else {
                $selectedSpec[$specKey] = $number;
            }
        }
        ksort($disks);

        return ['spec' => $selectedSpec, 'disks' => array_values($disks), 'intranet' => $intranet];
    }

    private function assertRange(array $option, int $number): void
    {
        $min = (int) ($option['qty_minimum'] ?? 0);
        $step = (int) ($option['qty_step'] ?? 0);
        throw_if(($option['option_mode'] ?? '') !== 'range' || ! empty($option['hidden']) || $min < 1 || $step < 1
            || $number < $min || $number > (int) ($option['qty_maximum'] ?? 0) || ($number - $min) % $step !== 0,
            new BusinessException('所选快快磁盘容量或带宽超出套餐范围或不符合步长'));
    }

    private function diskRule(array $rules, int $property, ?int $size = null): ?array
    {
        $matching = array_values(array_filter($rules, fn ($rule) => is_array($rule)
            && (int) ($rule['disk_property'] ?? 0) === $property && ($rule['disk_type'] ?? '') === 'SSD'
            && ($size === null || (int) ($rule['default_size'] ?? 0) === $size)));
        if (count($matching) !== 1) {
            return null;
        }
        $rule = $matching[0];
        try {
            $min = $this->integer($rule['default_size'] ?? null);
            $step = $this->integer($rule['increments'] ?? null);
            $max = $this->alignedMax($min, $this->integer($rule['max_size'] ?? null), $step);
            if ($property === 1 && $max === $min) {
                return null;
            }

            return [
                'min' => $min, 'max' => $max, 'step' => $step,
                'count' => $property === 2 ? $this->integer($rule['max_num'] ?? null) : 1,
                'name' => TextSanitizer::clean((string) ($rule['disk_type_name'] ?? '')) ?: 'SSD',
                'base' => $property === 2 ? $this->cents($rule['default_price'] ?? null) : 0,
                'price' => $this->cents($rule['increments_price'] ?? null),
            ];
        } catch (BusinessException) {
            return null;
        }
    }

    private function diskRange(int $id, string $field, string $label, array $rule, bool $optional, int $optionType): array
    {
        $bands = [$this->band($rule['min'], $rule['min'], $rule['base'], 0)];
        if ($rule['max'] > $rule['min']) {
            $bands[] = $this->band($rule['min'] + $rule['step'], $rule['max'], $rule['price'], $rule['base']);
        }

        return $this->option($id, $field, $label.' · '.$rule['name'], $rule['min'], $rule['max'], $rule['step'], 'GB', $bands, $optional, $optionType);
    }

    private function bandwidthRange(int $min, array $rule): ?array
    {
        try {
            if ($this->integer($rule['default_size'] ?? null) !== $min) {
                return null;
            }
            $step = $this->integer($rule['default_increments'] ?? null);
            $max = $this->alignedMax($min, $this->integer($rule['max_size'] ?? null), $step);
            if ($max === $min) {
                return null;
            }
            $price = $this->cents($rule['default_increments_price'] ?? null);
            $tiers = [];
            foreach ((array) ($rule['tier_rules'] ?? []) as $tier) {
                $tierStart = $this->integer($tier['start_size'] ?? null, 0);
                $tierEnd = $this->integer($tier['end_size'] ?? null);
                throw_if($tierEnd <= $tierStart, new BusinessException('带宽阶梯范围无效'));
                $start = max($min, $tierStart);
                $end = min($max, $tierEnd);
                if ($end <= $start) {
                    continue;
                }
                throw_if($this->integer($tier['increments'] ?? null) !== $step
                    || ($start - $min) % $step !== 0 || ($end - $min) % $step !== 0,
                    new BusinessException('带宽阶梯的步长不一致'));
                $tiers[] = [$start, $end, $this->cents($tier['increments_price'] ?? null)];
            }
            usort($tiers, fn ($left, $right) => $left[0] <=> $right[0]);
            $bands = [$this->band($min, $min, 0, 0)];
            $cursor = $min;
            $paid = 0;
            // 表单只允许统一步长；每段起价累加前面阶梯，套餐默认带宽不重复收费。
            $append = function (int $end, int $stepPrice) use (&$bands, &$cursor, &$paid, $step): void {
                if ($end === $cursor) {
                    return;
                }
                $bands[] = $this->band($cursor + $step, $end, $stepPrice, $paid);
                $paid += intdiv($end - $cursor, $step) * $stepPrice;
                $cursor = $end;
            };
            foreach ($tiers as [$start, $end, $tierPrice]) {
                throw_if($start < $cursor, new BusinessException('带宽阶梯重叠'));
                $append($start, $price);
                $append($end, $tierPrice);
            }
            $append($max, $price);

            return $this->option(5, 'bw', '独享带宽', $min, $max, $step, 'Mbps', $bands, false, 18);
        } catch (BusinessException) {
            return null;
        }
    }

    private function integer(mixed $value, int $min = 1): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 1_000_000]]);
        throw_if($number === false || is_bool($value), new BusinessException('快快增量配置无效'));

        return $number;
    }

    private function alignedMax(int $min, int $max, int $step): int
    {
        throw_if($max < $min, new BusinessException('快快增量配置范围无效'));

        return $min + intdiv($max - $min, $step) * $step;
    }

    private function cents(mixed $value): int
    {
        return $this->catalog->positiveMoney($value, '快快增量目录价', allowZero: true);
    }

    /**
     * 上游目录价按月定价，本站可售周期独立成价（含两年/三年）。
     *
     * @return array<string, string>
     */
    private function cyclePricing(int $cents): array
    {
        $pricing = [];
        foreach (BillingCycle::EXTENDED_MONTHS as $cycle => $months) {
            $pricing[$cycle] = $this->catalog->formatMoney($cents * $months);
        }

        return $pricing;
    }

    private function band(int $min, int $max, int $price, int $base): array
    {
        return [
            'id' => $min, 'option_name_first' => "range-{$min}", 'option_name' => "{$min}-{$max}",
            'qty_minimum' => $min, 'qty_maximum' => $max,
            'pricing' => $this->cyclePricing($price),
            'range_base_pricing' => $this->cyclePricing($base),
        ];
    }

    private function option(int $id, string $field, string $name, int $min, int $max, int $step, string $unit, array $bands, bool $optional = false, int $optionType = 4): array
    {
        return [
            'id' => $id, 'field' => $field, 'name' => $name, 'option_name' => $name,
            'option_type' => $optionType, 'option_mode' => 'range', 'hidden' => 0, 'required' => $optional ? 0 : 1, 'sort_order' => $id,
            'qty_minimum' => $min, 'qty_maximum' => $max, 'qty_step' => $step, 'qty_stage' => $step, 'unit' => $unit,
            'default_value' => $optional ? 0 : $min, 'sub' => $bands, 'sub_items' => $bands,
        ];
    }
}
