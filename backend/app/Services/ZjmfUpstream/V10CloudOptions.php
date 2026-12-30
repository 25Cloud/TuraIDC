<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Support\TextSanitizer;

/** 将站内选项映射为 mf_cloud 的资源数值，并保留反查真实子项编号的关系。 */
final class V10CloudOptions
{
    private const LINE_FACTOR = 1000000;

    private const NUMERIC = ['cpu', 'memory', 'system_disk', 'data_disk', 'bw', 'ip_num', 'ipv6_num', 'peak_defence'];

    private array $fields = [];

    private array $fixed = [];

    private int $fixedNatAclLimit = 0;

    private array $areas = [];

    private array $networks = ['normal' => null];

    private string $memoryUnit = 'GB';

    private bool $package = true;

    public function __construct(public readonly Product $product, array $definitions)
    {
        foreach ($definitions as $option) {
            $key = match ($option['field']) {
                'disk', 'system_disk_size' => 'system_disk',
                'data_disk_size' => 'data_disk',
                'bandwidth' => 'bw',
                'ram', 'memory_mb' => 'memory',
                'os', 'image_id' => 'image',
                'area', 'area_id', 'data_center_id' => 'area',
                default => match ($option['option_type']) {
                    5 => 'image', 12 => 'area',
                    default => $option['field'],
                },
            };
            if (isset($this->fields[$key])) {
                throw new BusinessException('商品存在重复的云主机规格');
            }
            if (in_array($key, self::NUMERIC, true)) {
                $option = $this->numeric($option, $key);
                if ($option['range'] || count($option['values']) > 1 || ($key === 'data_disk' && ! $option['required'])) {
                    $this->package = false;
                }
            } elseif ($key === 'network_type' && ! $option['range']) {
                $this->networks = [];
                foreach ($option['sub'] as $sub) {
                    if (! in_array($sub['value'], ['normal', 'vpc'], true) || isset($this->networks[$sub['value']])) {
                        throw new BusinessException('商品网络类型不支持 V10 选配');
                    }
                    $this->networks[$sub['value']] = $sub['id'];
                }
            } elseif (! in_array($key, ['image', 'area'], true) || $option['range']) {
                // 例如固定流入带宽和固定 NAT 配额。不能替客户静默选择有多个取值的附加项。
                if ($option['range'] || count($option['sub']) !== 1 || $option['option_type'] === 3) {
                    throw new BusinessException('商品含有无法映射的可选规格');
                }
                $fixedId = array_key_first($option['sub']);
                $this->fixed[$option['id']] = $fixedId;
                if ($key === 'nat_acl_limit') {
                    $limit = filter_var($option['sub'][$fixedId]['value'], FILTER_VALIDATE_INT);
                    $this->fixedNatAclLimit = max(0, (int) $limit);
                }

                continue;
            }
            $this->fields[$key] = $option;
        }

        if (! isset($this->fields['image'], $this->fields['cpu'], $this->fields['memory'], $this->fields['system_disk'])) {
            throw new BusinessException('云主机缺少镜像或计算、存储规格');
        }
        // 财务推荐套餐固定以 G 展示内存。MB 规格走能显示实际单位的自定义页。
        $this->package = $this->package && $this->memoryUnit === 'GB';
        $group = TextSanitizer::cleanHtml((string) $product->productGroup?->getAttribute('name'));
        $areas = $this->fields['area']['sub'] ?? [[
            'id' => (int) $product->id, 'option_name' => $group, 'country_code' => '',
        ]];
        foreach ($areas as $sub) {
            $areaId = $sub['id'];
            $parts = explode('^', $sub['option_name']);
            $area = (string) last($parts);
            $city = count($parts) > 1 ? $parts[count($parts) - 2] : $area;
            $iso = strtoupper($sub['country_code'] ?: (count($parts) > 2 ? $parts[0] : ''));
            $iso = preg_match('/^[A-Z]{2}$/D', $iso) ? $iso : '';
            // 财务有时把本地商品号拼进线路 URL。按线路号反查上游商品后还要核对其当前区域。
            $line = (int) $product->id * self::LINE_FACTOR + $areaId % self::LINE_FACTOR;
            if (isset($this->areas[$line]) || $line > 9007199254740991) {
                throw new BusinessException('商品线路编号无效');
            }
            $this->areas[$line] = [
                'id' => $areaId, 'city' => $city, 'area' => $area, 'iso' => $iso,
                'country_name' => $iso ?: $group,
            ];
        }
    }

    public function fixedNatAclLimit(): int
    {
        return $this->fixedNatAclLimit;
    }

    /** 本地代理将区域编号同时作为线路和套餐编号，仅接受实际导出的区域。 */
    public function localLine(int $areaId): int
    {
        foreach ($this->areas as $line => $area) {
            if ($area['id'] === $areaId) {
                return $line;
            }
        }

        throw new BusinessException('商品套餐不可用');
    }

    public static function productIdForLine(int $line): int
    {
        return intdiv($line, self::LINE_FACTOR);
    }

    private function numeric(array $option, string $key): array
    {
        $values = [];
        if ($option['range']) {
            if ($key === 'memory' && ($option['field'] === 'memory_mb' || in_array(strtoupper($option['unit']), ['M', 'MB'], true))) {
                $this->memoryUnit = 'MB';
            }
            if ($option['qty_minimum'] < 0 || ($option['qty_minimum'] === 0 && in_array($key, ['cpu', 'memory', 'system_disk'], true))) {
                throw new BusinessException('商品规格范围无效');
            }
            // 财务默认主题的滑块固定步长 1。非连续取值用原生单选，避免显示无法提交的档位。
            $option['intervals'] = $this->intervals($option);
            if ($option['qty_step'] !== 1 || in_array($key, ['cpu', 'peak_defence'], true)) {
                foreach ($option['intervals'] as [$min, $max]) {
                    for ($i = $min; $i <= $max; $i += $option['qty_step']) {
                        if (count($values) >= 4096) {
                            throw new BusinessException('商品可选档位过多');
                        }
                        $values[$i] = $i;
                    }
                }
            }
        } else {
            foreach ($option['sub'] as $sub) {
                // 存量商品的内存提交值可能为 2048，页面标签为 2G。子项 ID 不能当作容量。
                $label = $sub['option_name'];
                if (! preg_match('/^\s*(\d+(?:\.\d+)?)\s*([a-zA-Z]*)/u', $label, $match)) {
                    throw new BusinessException('无法识别云主机规格');
                }
                $value = (float) $match[1];
                $unit = strtoupper($match[2] ?: $option['unit']);
                if ($key === 'memory') {
                    // 整组选项共用一个单位。先统一到 MB，以免同时有 512M 和 2G 时单位随顺序改变。
                    $value *= match ($unit) {
                        'M', 'MB', 'MIB' => 1,
                        'G', 'GB', 'GIB' => 1024,
                        'T', 'TB', 'TIB' => 1048576,
                        '' => $option['field'] === 'memory_mb' || $value >= 128 ? 1 : 1024,
                        default => throw new BusinessException('无法识别内存单位'),
                    };
                } elseif (str_ends_with($key, '_disk') && in_array($unit, ['T', 'TB', 'TIB'], true)) {
                    $value *= 1024;
                } elseif ($key === 'bw' && in_array($unit, ['G', 'GBPS', 'GBIT'], true)) {
                    $value *= 1000;
                }
                if ($value !== (float) (int) $value || $value > 9007199254740991) {
                    throw new BusinessException('商品规格无法用整数表示');
                }
                $value = (int) $value;
                if ($key === 'memory' && $value % 1024 !== 0) {
                    $this->memoryUnit = 'MB';
                }
                if (isset($values[$value]) || ($value === 0 && in_array($key, ['cpu', 'memory', 'system_disk'], true))) {
                    throw new BusinessException('商品规格取值无效或重复');
                }
                $values[$value] = $sub['id'];
            }
            if ($key === 'memory' && $this->memoryUnit === 'GB') {
                $values = array_combine(array_map(static fn (int $mb) => intdiv($mb, 1024), array_keys($values)), $values);
            }
        }
        $option['values'] = $values;

        return $option;
    }

    private function intervals(array $option): array
    {
        $intervals = [];
        foreach ($option['sub'] as $sub) {
            $min = max($option['qty_minimum'], $sub['qty_minimum']);
            $max = min($option['qty_maximum'], $sub['qty_maximum']);
            $step = $option['qty_step'];
            $min += ($step - ($min - $option['qty_minimum']) % $step) % $step;
            if ($min <= $max) {
                $intervals[] = [$min, $max];
            }
        }
        if ($intervals === []) {
            throw new BusinessException('商品暂无可选范围');
        }
        sort($intervals);

        return $intervals;
    }

    public function images(): array
    {
        $groups = [];
        foreach ($this->fields['image']['sub'] as $sub) {
            $parts = explode('^', $sub['option_name']);
            $name = (string) last($parts);
            $icon = 'Linux';
            foreach (['Windows', 'Ubuntu', 'CentOS', 'Debian', 'AlmaLinux', 'Rocky', 'ArchLinux', 'Fedora', 'FreeBSD', 'OpenEuler', 'RedHat', 'TencentOS-Server'] as $family) {
                if (stripos($parts[0], $family) === 0) {
                    $icon = $family;
                    break;
                }
            }
            $group = count($parts) > 1 ? $parts[0] : $icon;
            $groups[$group] ??= ['id' => $sub['id'], 'name' => $group, 'icon' => $icon, 'image' => []];
            $groups[$group]['image'][] = [
                'id' => $sub['id'], 'image_group_id' => $groups[$group]['id'], 'name' => $name,
                'charge' => 0, 'price' => '0.00', 'is_market' => 0,
            ];
        }

        return ['list' => array_values($groups), 'market_image_count' => 0];
    }

    public function centers(): array
    {
        return ['list' => array_values($this->areas)];
    }

    public function vpcNetworks(?int $area): array
    {
        if (! isset($this->networks['vpc']) || ($area !== null && ! in_array($area, array_column($this->areas, 'id'), true))) {
            throw new BusinessException('商品不支持该区域的 VPC 网络');
        }

        // 站内只提供自动创建，不向下游买家共享代理账户下已有的网络。
        return ['list' => []];
    }

    private function rows(string $key): array
    {
        $option = $this->fields[$key] ?? null;
        if (! $option) {
            return [];
        }
        $rows = [];
        if ($option['values']) {
            foreach ($option['values'] as $value => $id) {
                $rows[] = ['id' => $id, 'type' => 'radio', 'value' => $value, 'min_value' => $value, 'max_value' => $value, 'step' => 1];
            }
        } else {
            foreach ($option['intervals'] as [$min, $max]) {
                $rows[] = ['id' => $option['id'], 'type' => 'step', 'value' => 0, 'min_value' => $min, 'max_value' => $max, 'step' => 1];
            }
        }
        if (in_array($key, ['system_disk', 'data_disk'], true)) {
            foreach ($rows as &$row) {
                $row['other_config'] = ['disk_type' => '', 'disk_limit_enable' => 0];
                $row['customfield'] = ['multi_language' => ['other_config' => (object) []]];
                $row['disk_limit'] = [];
            }
        }

        return $rows;
    }

    public function line(int $line): array
    {
        if (! isset($this->areas[$line])) {
            throw new BusinessException('商品线路不可用');
        }
        $data = ['bill_type' => 'bw', 'sync_firewall_rule' => 0, 'bw' => $this->rows('bw')];
        foreach (['ip_num' => 'ip', 'ipv6_num' => 'ipv6', 'peak_defence' => 'defence'] as $key => $field) {
            if (isset($this->fields[$key])) {
                $data[$field] = $this->rows($key);
            }
        }

        return $data;
    }

    public function orderPage(bool $recommend): array
    {
        $centers = [];
        foreach ($this->areas as $line => $area) {
            if ($recommend && ! $this->package) {
                break;
            }
            $common = ['data_center_id' => $area['id'], 'bill_type' => 'bw'];
            $package = [];
            if ($recommend) {
                $row = $common + [
                    'id' => $line, 'line_id' => $line, 'name' => TextSanitizer::cleanHtml($this->product->custom_display_name) ?: '云服务器 #'.$this->product->id,
                    'description' => '', 'system_disk_type' => '', 'data_disk_type' => '', 'gpu_num' => 0,
                    'gpu_name' => '', 'upgrade_range' => 0, 'ontrial' => 0,
                ];
                foreach (self::NUMERIC as $key) {
                    $field = str_ends_with($key, '_disk') ? $key.'_size' : $key;
                    $row[$field] = array_key_first($this->fields[$key]['values'] ?? []) ?? 0;
                }
                $package[] = $row;
            }
            $country = $area['country_name'];
            $centers[$country] ??= ['id' => $area['id'], 'iso' => $area['iso'], 'name' => $country, 'city' => []];
            $city = $area['city'];
            $centers[$country]['city'][$city]['name'] = $city;
            $centers[$country]['city'][$city]['area'][] = [
                'id' => $area['id'], 'name' => $area['area'], 'gpu' => [], 'gpu_name' => '',
                'line' => [$common + ['id' => $line, 'name' => $area['area'], 'order_default_defence' => 0, 'sync_firewall_rule' => 0]],
                'recommend_config' => $package,
            ];
        }
        foreach ($centers as &$center) {
            $center['city'] = array_values($center['city']);
        }

        return [
            'data_center' => array_values($centers), 'cpu' => $this->rows('cpu'), 'memory' => $this->rows('memory'),
            'system_disk' => $this->rows('system_disk'), 'data_disk' => $this->rows('data_disk'),
            'config_limit' => [], 'limit_rule' => [], 'resource_package' => [], 'backup_config' => [], 'snap_config' => [],
            'config' => [
                'type' => 'host', 'only_sale_recommend_config' => (int) $this->package,
                'support_normal_network' => (int) array_key_exists('normal', $this->networks),
                'support_vpc_network' => (int) isset($this->networks['vpc']),
                'memory_unit' => $this->memoryUnit, 'disk_limit_num' => (int) isset($this->fields['data_disk']),
                'free_disk_switch' => 0, 'support_ssh_key' => 0, 'backup_enable' => 0, 'snap_enable' => 0,
                'rand_ssh_port' => 0, 'ip_mac_bind_enable' => 0, 'nat_acl_limit_enable' => 0,
                'nat_web_limit_enable' => 0, 'ipv6_num_enable' => 0, 'no_upgrade_tip_show' => 0,
            ],
        ];
    }

    /** 只接受本商品真实展示过的值。最终再由站内选项服务检查隐藏项、区间及步长。 */
    public function selection(array $input): array
    {
        $selected = $this->fixed;
        $recommend = (int) ($input['recommend_config_id'] ?? 0);
        $line = (int) ($input['line_id'] ?? $recommend);
        $area = $this->areas[$line] ?? throw new BusinessException('商品线路不可用');
        if (($recommend && (! $this->package || $recommend !== $line))
            || (int) ($input['data_center_id'] ?? ($recommend ? $area['id'] : 0)) !== $area['id']) {
            throw new BusinessException('商品套餐或区域与线路不一致');
        }
        if (isset($this->fields['area'])) {
            $selected[$this->fields['area']['id']] = $area['id'];
        }
        $network = $input['network_type'] ?? 'normal';
        if (! array_key_exists($network, $this->networks)) {
            throw new BusinessException('商品网络类型不可用');
        }
        if (isset($this->fields['network_type'])) {
            $selected[$this->fields['network_type']['id']] = $this->networks[$network];
        }
        $selected[$this->fields['image']['id']] = $input['image_id'];
        foreach (self::NUMERIC as $key) {
            $value = match ($key) {
                'system_disk' => $input['system_disk']['size'] ?? null,
                'data_disk' => $input['data_disk'][0]['size'] ?? null,
                default => $input[$key] ?? null,
            };
            $option = $this->fields[$key] ?? null;
            if (! $option) {
                if ((int) $value !== 0) {
                    throw new BusinessException('商品不支持该配置');
                }

                continue;
            }
            if ($value === null && $recommend) {
                $value = array_key_first($option['values']);
            }
            if ($key === 'data_disk' && $value === null) {
                if (! $option['required']) {
                    continue;
                }
                $value = 0;
            }
            if ($value === null) {
                throw new BusinessException('缺少商品配置项');
            }
            $selected[$option['id']] = $option['range'] ? $value
                : ($option['values'][(int) $value] ?? throw new BusinessException('商品规格不可用'));
        }

        return $selected;
    }
}
