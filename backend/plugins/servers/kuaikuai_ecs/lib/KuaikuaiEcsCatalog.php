<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Exceptions\UpstreamStockShortageException;
use App\Models\Supplier;
use App\Support\TextSanitizer;

final readonly class KuaikuaiEcsCatalog
{
    private const SYSTEM_DISK_TYPE = 'SSD';

    private const SPEC_LABELS = [
        'line_id' => '线路 ID', 'cpu_model_id' => '机型 ID', 'cpu_num' => 'CPU 核数', 'memory' => '内存（GB）',
        'net_type_id' => '线路网络类型 ID', 'bandwidth' => '固定带宽（Mbps）', 'system_disk_size' => '系统盘（GB）',
        'protect' => '默认防护（G）',
    ];

    public function __construct(private KuaikuaiEcsClient $client) {}

    public function normalizeSpec(mixed $config): array
    {
        throw_if(! is_array($config), new BusinessException('快快商品未绑定套餐规格'));
        $spec = [];
        foreach (self::SPEC_LABELS as $key => $label) {
            $value = $config[$key] ?? null;
            $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $key === 'protect' ? 0 : 1, 'max_range' => 1_000_000]]);
            throw_if($number === false, new BusinessException("快快套餐参数「{$label}」无效"));
            $spec[$key] = $number;
        }

        return $spec;
    }

    public function planId(array $spec): int
    {
        // 52 位整数可由管理端 JavaScript 安全往返；购买接口只使用规格字段。
        return (int) hexdec(substr(hash('sha256', json_encode($spec, JSON_THROW_ON_ERROR)), 0, 13)) + 1;
    }

    public function findPlan(Supplier $supplier, array $spec): ?array
    {
        $query = [
            'line_id' => $spec['line_id'], 'cpu_model_id' => $spec['cpu_model_id'], 'cpu' => $spec['cpu_num'],
            'memory' => $spec['memory'], 'net_type_id' => $spec['net_type_id'], 'bill_method' => 1, 'include_sell_out' => 1,
        ];
        $data = $this->client->request($supplier, 'config/plan_list', $query);
        $match = $this->uniquePlans([$spec['line_id'] => $data])[$this->planId($spec)] ?? null;

        return ($match['spec'] ?? null) === $spec ? $match['plan'] : null;
    }

    public function lines(Supplier $supplier): array
    {
        $lines = [];
        foreach ($this->client->request($supplier, 'region/enable_line_list') as $line) {
            $id = filter_var($line['id'] ?? null, FILTER_VALIDATE_INT);
            if ($id !== false && $id > 0) {
                $lines[$id] = trim((string) ($line['name'] ?? '')) ?: "线路 {$id}";
            }
        }

        return $lines;
    }

    public function allPlans(Supplier $supplier, array $lineIds): array
    {
        return $this->uniquePlans($this->client->listFixedPlansByLine($supplier, $lineIds));
    }

    private function uniquePlans(array $byLine): array
    {
        $plans = [];
        $ambiguous = [];
        foreach ($byLine as $lineId => $catalog) {
            throw_if(! is_array($catalog['plans'] ?? null), new BusinessException('快快未返回有效套餐目录'));
            $rules = $catalog['options']['disk_rules'] ?? [];
            foreach ($catalog['plans'] as $plan) {
                if (! is_array($plan) || (int) ($plan['line_id'] ?? 0) !== (int) $lineId
                    || (int) ($plan['bill_method'] ?? 0) !== 1
                    || ! $this->supportsSystemDisk($plan, is_array($rules) ? $rules : [])) {
                    continue;
                }
                try {
                    $spec = $this->normalizeSpec([
                        'line_id' => $plan['line_id'],
                        'cpu_model_id' => $plan['cpu_model_id'] ?? null,
                        'cpu_num' => $plan['cpu'] ?? null,
                        'memory' => $plan['memory'] ?? null,
                        'net_type_id' => $plan['net_type_id'] ?? null,
                        'bandwidth' => $plan['default_bandwidth'] ?? null,
                        'system_disk_size' => $plan['system_disk_default_size'] ?? null,
                        'protect' => $plan['default_protect'] ?? null,
                    ]);
                } catch (BusinessException) {
                    continue;
                }
                $id = $this->planId($spec);
                if (isset($plans[$id])) {
                    // 官方下单未提供可用区参数；同一请求组合对应多条记录时不可销售。
                    $ambiguous[$id] = true;
                }
                foreach (['disk', 'bandwidth'] as $kind) {
                    $reference = $plan['option_refs'][$kind.'_rule'] ?? null;
                    $rule = is_string($reference) ? ($catalog['options'][$kind.'_rules'][$reference] ?? []) : [];
                    $plan['configuration_rules'][$kind] = is_array($rule) ? $rule : [];
                }
                $plans[$id] = ['spec' => $spec, 'plan' => $plan];
            }
        }

        return array_diff_key($plans, $ambiguous);
    }

    private function supportsSystemDisk(array $plan, array $rules): bool
    {
        $label = $plan['system_disk_type'] ?? null;
        if (! is_string($label) || trim($label) === '') {
            return false;
        }
        $label = trim($label);
        if ($label === self::SYSTEM_DISK_TYPE) {
            return true;
        }

        // 套餐可返回盘型展示名；仅在对应规则明确映射为采购支持的系统盘编码时接受。
        $reference = $plan['option_refs']['disk_rule'] ?? null;
        if (! is_string($reference) || ! is_array($rules[$reference] ?? null)) {
            return false;
        }
        $matched = false;
        foreach ($rules[$reference] as $disk) {
            if (! is_array($disk) || (int) ($disk['disk_property'] ?? 0) !== 1
                || ! is_string($disk['disk_type_name'] ?? null) || trim($disk['disk_type_name']) !== $label) {
                continue;
            }
            if (($disk['disk_type'] ?? null) !== self::SYSTEM_DISK_TYPE) {
                return false;
            }
            $matched = true;
        }

        return $matched;
    }

    public function inventory(Supplier $supplier, array $query = []): array
    {
        $available = [];
        foreach ($this->client->request($supplier, 'region/inventory', $query) as $line) {
            $lineId = (int) ($line['line_id'] ?? 0);
            if ($lineId <= 0 || (int) ($line['is_sellout'] ?? 0) !== 2) {
                continue;
            }
            foreach ((array) ($line['cpu_model_list'] ?? []) as $model) {
                if (is_array($model) && (int) ($model['cpu_model_id'] ?? 0) > 0 && (int) ($model['is_sellout'] ?? 0) === 2) {
                    $available[$lineId][(int) $model['cpu_model_id']] = true;
                }
            }
        }

        return $available;
    }

    public function stock(array $spec, ?array $plan, array $inventory): int
    {
        // 上游提供的是售罄标志，1 代表可订购一台，并非真实数量。
        return (int) ($plan['is_sellout'] ?? 0) === 2 && isset($inventory[$spec['line_id']][$spec['cpu_model_id']]) ? 1 : 0;
    }

    public function images(Supplier $supplier): array
    {
        $groups = $this->client->request($supplier, 'region/enable_mirror_list', ['mirror_type' => 1]);
        $images = [];
        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }
            $system = TextSanitizer::clean((string) ($group['name'] ?? '')) ?: '其他';
            foreach ((array) ($group['children'] ?? []) as $item) {
                $id = $item['id'] ?? null;
                $name = TextSanitizer::clean((string) ($item['name'] ?? ''));
                if (is_string($id) && preg_match('/^[A-Za-z0-9._-]{1,120}$/D', $id) === 1 && $name !== '') {
                    $images[$id] = ['id' => $id, 'name' => $name, 'group' => $system];
                }
            }
        }
        throw_if($images === [], new BusinessException('快快未返回可用的公共镜像'));

        return $images;
    }

    public function product(int $id, array $spec, array $plan, int $stock): array
    {
        $line = TextSanitizer::clean((string) ($plan['line_name'] ?? '')) ?: '线路 '.$spec['line_id'];
        $model = mb_substr(TextSanitizer::clean((string) ($plan['cpu_model_name'] ?? '')), 0, 120)
            ?: '机型 '.$spec['cpu_model_id'];
        $network = TextSanitizer::clean((string) ($plan['net_type_name'] ?? ''));
        $networkLabel = $network ?: '网络 '.$spec['net_type_id'];
        $disk = TextSanitizer::clean((string) ($plan['system_disk_type'] ?? '')) ?: self::SYSTEM_DISK_TYPE;
        $name = "{$model} {$spec['cpu_num']}核{$spec['memory']}G · {$networkLabel} · {$spec['bandwidth']}Mbps";

        $facts = [
            "线路：{$line}",
            "机型：{$model}",
            "规格：{$spec['cpu_num']} 核 / {$spec['memory']} GB 内存",
            "系统盘：{$disk} {$spec['system_disk_size']} GB",
            '网络：经典网络',
        ];
        if ($network !== '' && $network !== $line) {
            $facts[] = "网络类型：{$network}";
        }
        $facts[] = "固定带宽：{$spec['bandwidth']} Mbps";
        if ($spec['protect'] > 0) {
            $facts[] = "默认防护：{$spec['protect']} G";
        }
        $facts[] = '计费周期：月付、季付、半年付、年付、两年付、三年付';

        return [
            'id' => $id,
            'name' => $name,
            'description' => '<ul>'.implode('', array_map(fn (string $fact): string => '<li>'.e($fact).'</li>', $facts)).'</ul>',
            'type' => 'cloud_server',
            'type_label' => '云服务器',
            'group_name' => $line,
            'remote_group_path' => [$line, $model],
            'remote_group_keys' => [(string) $spec['line_id'], (string) $spec['cpu_model_id']],
            'cpu_model_name' => $model,
            'net_type_name' => $networkLabel,
            'billingcycle' => BillingCycle::MONTHLY,
            'billing_cycles' => array_keys(BillingCycle::EXTENDED_MONTHS),
            'monthly_price' => $this->catalogMonthlyPrice($plan['base_price'] ?? null),
            'purchase_spec' => $spec,
            'setup_fee' => '0.00',
            'allow_qty' => 1,
            'stock_control' => 1,
            'stock' => $stock,
            'qty' => $stock,
        ];
    }

    public function template(array $product, array $images, array $rules = []): array
    {
        $options = [];
        $sub = [];
        foreach ($images as $image) {
            $sub[] = [
                'id' => $image['id'], 'value' => $image['id'], 'name' => $image['name'], 'option_name' => $image['name'],
                'option_name_first' => $image['id'], 'os_group' => $image['group'], 'is_default' => $sub === [] ? 1 : 0,
                'pricing' => ['monthly' => '0.00'],
            ];
        }
        $options[] = $this->option(1, 'os', '操作系统', $sub, 5);
        $ranges = (new KuaikuaiEcsOptions($this))->ranges($product['purchase_spec'], $rules);
        foreach (['cpu_num' => ['cpu', 'CPU'], 'memory' => ['memory', '内存'], 'system_disk_size' => ['system_disk_size', '系统盘'],
            'bandwidth' => ['bw', '带宽']] as $key => [$field, $label]) {
            $value = (string) $product['purchase_spec'][$key];
            $options[] = $ranges[$field] ?? $this->option(count($options) + 1, $field, $label, [[
                'id' => 1, 'value' => $value, 'option_name_first' => $value, 'option_name' => $value,
                'name' => $value, 'is_default' => 1, 'pricing' => ['monthly' => '0.00'],
            ]], 3, true);
            unset($ranges[$field]);
        }
        $options[] = $this->choiceOption(6, 'net_type', '网络配置', [1 => '经典网络']);
        $options[] = $this->choiceOption(7, 'net_type_id', '网络类型', [$product['purchase_spec']['net_type_id'] => $product['net_type_name']]);
        $options[] = $this->choiceOption(8, 'bill_method', '带宽计费方式', [1 => '按固定带宽']);
        $options[] = $this->choiceOption(9, 'allocate_intranet_ip', '内网 IPv4', [1 => '分配', 2 => '不分配']);

        return ['product_id' => $product['id'], 'product' => $product, 'config_options' => [...$options, ...array_values($ranges)]];
    }

    public function purchasePayload(array $spec, array $disks, int $months): array
    {
        $payload = array_diff_key($spec, ['system_disk_size' => true]);
        $payload['system_disk_data'] = json_encode(['type' => self::SYSTEM_DISK_TYPE, 'size' => $spec['system_disk_size']], JSON_THROW_ON_ERROR);
        if ($disks !== []) {
            $payload['data_disks_data'] = json_encode($disks, JSON_THROW_ON_ERROR);
        }

        return $payload + ['months' => $months, 'buy_num' => 1, 'bill_method' => 1, 'net_type' => 1];
    }

    public function verifyPurchase(Supplier $supplier, array $spec, int $costLimit, array $payload, array $config): string
    {
        $plan = $this->findPlan($supplier, $spec);
        $inventory = $plan === null ? [] : $this->inventory($supplier, array_intersect_key($spec, ['line_id' => true, 'cpu_model_id' => true]));
        throw_if($this->stock($spec, $plan, $inventory) !== 1, new UpstreamStockShortageException('快快套餐已售罄或不再可订购'));
        $options = new KuaikuaiEcsOptions($this);
        $options->selection($spec, $config, $options->ranges($spec, $plan['configuration_rules'] ?? []));

        return $this->verifyCost($supplier, 'query_price/buy', $payload + ['data_disks_data' => '[]'], $costLimit);
    }

    public function verifyCost(Supplier $supplier, string $path, array $payload, int $limit): string
    {
        $data = $this->client->request($supplier, $path, $payload);
        $cost = $this->positiveMoney($data['pay_price'] ?? null, '快快采购询价金额', allowZero: true);
        throw_if($cost > $limit, new BusinessException('快快采购价超过商品采购上限，已停止提交'));

        return $this->formatMoney($cost);
    }

    public function positiveMoney(mixed $value, string $label, bool $allowZero = false): int
    {
        $parts = [];
        throw_if(
            (! is_string($value) && ! is_int($value) && ! is_float($value))
                || preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', (string) $value, $parts) !== 1,
            new BusinessException("{$label}无效")
        );
        $cents = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
        throw_if($cents === 0 && ! $allowZero, new BusinessException("{$label}须大于零"));

        return $cents;
    }

    public function formatMoney(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    private function catalogMonthlyPrice(mixed $value): ?string
    {
        try {
            return $this->formatMoney($this->positiveMoney($value, '快快套餐目录价'));
        } catch (BusinessException) {
            return null;
        }
    }

    private function option(int $id, string $field, string $name, array $sub, int $type, bool $hidden = false): array
    {
        return [
            'id' => $id, 'field' => $field, 'name' => $name, 'option_name' => $name, 'option_type' => $type,
            'option_mode' => 'select', 'hidden' => (int) $hidden, 'required' => 1,
            'sort_order' => $id, 'sub' => $sub, 'sub_items' => $sub,
        ];
    }

    private function choiceOption(int $id, string $field, string $name, array $choices): array
    {
        $sub = [];
        foreach ($choices as $value => $label) {
            $sub[] = [
                'id' => $value, 'value' => (string) $value, 'option_name_first' => (string) $value,
                'option_name' => $label, 'name' => $label, 'is_default' => $sub === [] ? 1 : 0,
                'pricing' => ['monthly' => '0.00'],
            ];
        }

        return $this->option($id, $field, $name, $sub, 3);
    }
}
