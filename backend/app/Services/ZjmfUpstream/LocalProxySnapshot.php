<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\Finance\CheckoutService;
use App\Support\Money;

/** 将套餐和按容量计费的数据盘转换为财务 mf_cloud 导入器读取的平铺配置。 */
final class LocalProxySnapshot
{
    public function __construct(
        private readonly V10ProductOptions $options,
        private readonly CheckoutService $checkout,
    ) {}

    /** @return array{array, array<string, string>} */
    public function build(V10CloudOptions $cloud, User $user): array
    {
        $page = $cloud->orderPage(true);
        $custom = ! $page['config']['only_sale_recommend_config'];
        if ($custom) {
            $page = $cloud->orderPage(false);
        }
        $centers = $cloud->centers()['list'];
        $config = $page['config'];
        // 原版按 country_id 聚合，未映射国家编号时不同国家会合并到第一个国家。
        if (! $centers || count($page['data_center']) !== 1 || ! $config['support_normal_network']
            || ($custom ? count($centers) !== 1 : $config['support_vpc_network'])) {
            throw new BusinessException('暂不支持该商品的本地代理配置');
        }
        $images = $groups = [];
        foreach ($cloud->images()['list'] as $group) {
            foreach ($group['image'] as $image) {
                $images[] = $image + ['enable' => 1];
            }
            unset($group['image']);
            $groups[] = $group;
        }
        $config += ['upgrade_price_mode' => 0, 'allow_downgrade' => 1, 'allow_flow_upgrade' => 1];
        // 财务会用配额重新计算启用标记。固定 NAT 商品选 VPC 时，沿用原版自动规划，不能让买家误选独立网络。
        if ($config['support_vpc_network'] && $cloud->fixedNatAclLimit() > 0) {
            $config['nat_acl_limit'] = $cloud->fixedNatAclLimit();
            $config['nat_acl_limit_enable'] = 1;
            $config['default_nat_acl'] = 1;
        }
        $payload = [
            'config' => $config, 'data_center' => $centers, 'line' => [], 'recommend_config' => [],
            'image_group' => $groups, 'image' => $images, 'option' => [], 'duration' => [], 'price' => [],
        ];
        $this->appendOptions($payload, $page, ['cpu' => 0, 'memory' => 1, 'system_disk' => 6, 'data_disk' => 7]);
        $packages = [];
        $diskPrices = [];
        foreach ($page['data_center'][0]['city'] as $city) {
            $names = [];
            foreach ($city['area'] as $area) {
                // 同城可用区在原版快速配置页合并成一组套餐，买家只看得到套餐名称。
                if (count($city['area']) > 1) {
                    $name = trim($area['name']);
                    if ($name === '' || isset($names[$name])) {
                        throw new BusinessException('同城套餐缺少可区分的可用区名称');
                    }
                    $names[$name] = true;
                    $area['name_prefix'] = $name.' · ';
                }
                if ($custom) {
                    [$packages[$area['id']], $diskPrices] = $this->customPricing($cloud, $user, $page, $area, $images);
                }
                $this->appendLine($payload, $cloud, $area);
                if (! $custom) {
                    $package = $area['recommend_config'][0];
                    $package['name'] = mb_substr(($area['name_prefix'] ?? '').$package['name'], 0, 255);
                    $package['id'] = $package['line_id'] = $area['id'];
                    $payload['recommend_config'][] = $package;
                    $packages[$area['id']] = $this->pricing($cloud, $user, $area['line'][0]['id'], $images);
                }
            }
        }
        $optionIds = array_column($payload['option'], 'id');
        if (count($optionIds) !== count(array_unique($optionIds))) {
            throw new BusinessException('财务配置项编号重复');
        }
        $pricing = $this->appendPricing($payload, $packages, V10CatalogService::cycles($cloud->product));

        if ($custom) {
            // 财务的选配价用 price.rel_type=0 且 rel_id 指向 option.id，不能写入套餐价。
            $id = max(array_column($payload['price'], 'id'));
            foreach (V10CatalogService::cycles($cloud->product) as $months => $cycle) {
                $payload['price'][] = [
                    'id' => ++$id, 'rel_type' => 0, 'rel_id' => $page['data_disk'][0]['id'],
                    'duration_id' => $months, 'price' => $diskPrices[$cycle],
                ];
            }
        }

        return [$payload, $pricing];
    }

    private function appendLine(array &$payload, V10CloudOptions $cloud, array $area): void
    {
        if (count($area['line']) !== 1 || count($area['recommend_config']) !== $payload['config']['only_sale_recommend_config']) {
            throw new BusinessException('本地代理线路与套餐配置不一致');
        }
        $line = $area['line'][0];
        $specs = $cloud->line($line['id']);
        if (empty($specs['bw'])) {
            throw new BusinessException('套餐缺少带宽配置');
        }

        // 站内报价使用原线路号，导出时各表按区域编号关联，避免把组合线路号写入财务的整数列。
        $line['id'] = $area['id'];
        foreach (['ip', 'ipv6', 'defence'] as $key) {
            $line[$key.'_enable'] = (int) ! empty($specs[$key]);
        }
        $payload['config']['ipv6_num_enable'] = $line['ipv6_enable'];
        $payload['line'][] = $line;
        $this->appendOptions($payload, $specs, ['bw' => 2, 'ip' => 5, 'ipv6' => 9, 'defence' => 4], $line['id']);
    }

    /** 单区域固定计算规格，数据盘从零开始按 GB 计费。两个网络共用同一套价表。 */
    private function customPricing(V10CloudOptions $cloud, User $user, array $page, array $area, array $images): array
    {
        $disk = $page['data_disk'][0] ?? [];
        $line = $area['line'][0]['id'];
        $specs = $cloud->line($line);
        if (! $images || count($page['data_disk']) !== 1 || $disk['type'] !== 'step'
            || $disk['min_value'] !== 0 || $disk['step'] !== 1 || $disk['max_value'] < 1
            || ! empty($specs['ip']) || ! empty($specs['ipv6']) || ! empty($specs['defence'])) {
            throw new BusinessException('本地代理数据盘或线路选配暂不支持');
        }
        $input = ['line_id' => $line, 'data_center_id' => $area['id'], 'data_disk' => [['size' => 0]]];
        foreach (['cpu' => $page['cpu'], 'memory' => $page['memory'], 'system_disk' => $page['system_disk'], 'bw' => $specs['bw']] as $key => $rows) {
            if (count($rows) !== 1 || $rows[0]['type'] !== 'radio') {
                throw new BusinessException('本地代理自选数据盘要求其余规格固定');
            }
            $input[$key] = $key === 'system_disk' ? ['size' => $rows[0]['value']] : $rows[0]['value'];
        }
        $pricing = $this->pricing($cloud, $user, $line, $images, $input);
        $image = [$images[0]];
        if ($page['config']['support_vpc_network']
            && $this->pricing($cloud, $user, $line, $image, $input + ['network_type' => 'vpc']) !== $pricing) {
            throw new BusinessException('财务本地代理无法区分网络价格');
        }

        // 只导出一个连续区间。用站内实价反算单价，拒绝折后分位不能精确表示的配置。
        $input['data_disk'][0]['size'] = 1;
        $one = $this->pricing($cloud, $user, $line, $image, $input);
        $input['data_disk'][0]['size'] = $disk['max_value'];
        $full = $this->pricing($cloud, $user, $line, $image, $input);
        $unit = [];
        foreach ($pricing as $cycle => $base) {
            $extra = Money::subtract($one[$cycle], $base);
            if ($extra < 0 || ! Money::equals(Money::add($base, $extra * $disk['max_value']), $full[$cycle])) {
                throw new BusinessException('数据盘单价与站内折后报价不一致');
            }
            $unit[$cycle] = Money::format($extra);
        }

        return [$pricing, $unit];
    }

    /** @param  array<int, array<string, string>>  $packages */
    private function appendPricing(array &$payload, array $packages, array $cycles): array
    {
        $pricing = reset($packages);
        $ratios = $this->durationRatios($pricing);
        foreach ($packages as $prices) {
            // 原版换周期时按全商品共用的比例换算历史价。各区域不能各用一套比例。
            if ($this->durationRatios($prices) !== $ratios) {
                throw new BusinessException('各区域套餐的周期比例不一致');
            }
            if (reset($prices) < reset($pricing)) {
                $pricing = $prices;
            }
        }
        foreach ($cycles as $months => $cycle) {
            $payload['duration'][] = [
                'id' => $months, 'name' => BillingCycle::label($cycle), 'num' => $months, 'unit' => 'month',
                'ratio' => $ratios[$cycle],
                'price_factor' => 1, 'is_default' => (int) ($payload['duration'] === []), 'price' => $pricing[$cycle],
            ];
            // 原版未找到基础价行时回退到周期起价。多区域显式置零，按所选套餐取整价，避免加价逐项截断。
            $payload['price'][] = [
                'id' => $months, 'rel_type' => 0, 'rel_id' => 0, 'duration_id' => $months,
                'price' => count($packages) === 1 ? $pricing[$cycle] : '0.00',
            ];
        }
        if (count($packages) > 1) {
            $id = max(array_keys($cycles));
            foreach ($packages as $packageId => $prices) {
                foreach ($cycles as $months => $cycle) {
                    $payload['price'][] = [
                        'id' => ++$id, 'rel_type' => 1, 'rel_id' => $packageId, 'duration_id' => $months,
                        'price' => $prices[$cycle],
                    ];
                }
            }
        }

        return $pricing;
    }

    private function appendOptions(array &$payload, array $rows, array $types, int $lineId = 0): void
    {
        foreach ($types as $key => $type) {
            foreach ($rows[$key] ?? [] as $row) {
                unset($row['customfield'], $row['disk_limit']);
                if ($lineId && count($payload['data_center']) > 1) {
                    // 财务的 option 表在商品内按上游编号映射。不同线路复用同一个带宽档位时须分别编号。
                    $row['id'] = 1000000000 + crc32($lineId.':'.$type.':'.$row['id']) % 1000000000;
                }
                $payload['option'][] = $row + ['rel_type' => $type, 'rel_id' => $lineId];
            }
        }
    }

    /** 财务同步强制校验周期比例，换周期沿用两档比例的商。按分约分，保留季付等周期的真实折扣。 */
    private function durationRatios(array $pricing): array
    {
        $cents = array_map(static fn (string $price): int => (int) str_replace('.', '', $price), $pricing);
        $divisor = 0;
        foreach ($cents as $amount) {
            while ($amount > 0) {
                [$divisor, $amount] = [$amount, $divisor % $amount];
            }
        }
        // 两版财务只接收 0.01 至 9999.99，超出精确表达范围时不导出该商品。
        $largest = intdiv(max($cents), $divisor);
        if ($largest > 999999) {
            throw new BusinessException('商品周期比例超出财务支持范围');
        }
        $scale = $largest >= 10000 ? 100 : 1;

        return array_map(static fn (int $amount): string => Money::format(intdiv($amount, $divisor) / $scale), $cents);
    }

    private function pricing(V10CloudOptions $cloud, User $user, int $line, array $images, array $input = []): array
    {
        $product = $cloud->product;
        $input = $input ?: ['recommend_config_id' => $line];
        $pricing = [];
        foreach ($images as $image) {
            $selection = $cloud->selection($input + ['image_id' => $image['id']]);
            [$config] = $this->options->selection($product, ['configoption' => $selection], nativeCloud: true);
            foreach (V10CatalogService::cycles($product) as $cycle) {
                $quote = $this->checkout->quote($product, $cycle, $config);
                if ((float) ($quote['setup_fee'] ?? 0) > 0) {
                    throw new BusinessException('暂不支持带初装费的本地代理套餐');
                }
                $priced = $this->checkout->priceQuoteForUser($product, $user, $quote);
                $price = Money::format($priced['amount']);
                if ((float) $price <= 0 || (isset($pricing[$cycle]) && $price !== $pricing[$cycle])) {
                    throw new BusinessException('暂不支持该套餐的镜像价格');
                }
                $pricing[$cycle] = $price;
            }
        }
        if (! $pricing) {
            throw new BusinessException('套餐缺少可用镜像或计费周期');
        }

        return $pricing;
    }

    public static function productUid(int $id): string
    {
        return hash('sha256', 'finance:mf_cloud:product:'.$id);
    }

    /** 原版加价后回传本地摘要和上游版本。版本须覆盖代理实价、公开配置和内部映射，排除预扣库存变动。 */
    public static function declaration(V10CloudOptions $cloud, array $payload): array
    {
        $product = $cloud->product;
        $hash = self::digest($payload);
        $mapping = self::digest([
            $hash, $product->config_options,
            $product->upstreamBindings->whereStrict('status', 1)->sortBy('id')->map(
                static fn ($binding): array => $binding->only(['id', 'supplier_plugin_binding_id', 'provision_policy_json'])
            )->values()->all(),
        ]);

        return [
            'product_uid' => self::productUid((int) $product->id),
            'config_version' => 1 + (int) hexdec(substr($mapping, 0, 8)) % 2000000000,
            'config_hash' => $hash,
        ];
    }

    /** 与财务 normalizeSnapshot 一致，排序对象的键，保留列表原序。 */
    public static function digest(array $payload): string
    {
        return hash('sha256', json_encode(self::sorted($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function sorted(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sorted($value);
            }
        }

        return $data;
    }
}
