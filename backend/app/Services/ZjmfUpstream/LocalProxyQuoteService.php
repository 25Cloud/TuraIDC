<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Provisioning\ProvisionService;
use App\Services\Upstream\ProviderKey;
use App\Support\ProductConfigOptionPresenter;

/** 本地代理以该账号当前可同步的完整配置为准；旧价、隐藏选项和内部映射变更必须重新同步。 */
final class LocalProxyQuoteService
{
    public function __construct(
        private readonly V10CatalogService $catalog,
        private readonly LocalProxySnapshot $snapshots,
        private readonly V10CloudQuoteService $quotes,
        private readonly ProvisionService $provisioning,
        private readonly UpstreamCredentialPolicy $policy,
        private readonly PluginBindingResolver $bindings,
        private readonly LocalProxyVpcService $vpcs,
    ) {}

    public function cartItem(User $user, array $data, array $snapshot): array
    {
        [$cloud, $hash, $export] = $this->current($user, (int) $data['product_id'], $snapshot);
        $options = $data['config_options'];
        if (! $export['config']['only_sale_recommend_config']) {
            return $this->customCartItem($cloud, $user, $options, $export) + ['export_hash' => $hash];
        }

        $area = (int) ($options['recommend_config_id'] ?? 0);
        if ($area <= 0
            || (int) ($options['line_id'] ?? $area) !== $area || (int) ($options['data_center_id'] ?? $area) !== $area) {
            throw new BusinessException('商品套餐或区域与线路不一致');
        }
        $options['line_id'] = $options['recommend_config_id'] = $cloud->localLine($area);

        return $this->quotes->cartItem($cloud, $user, ['config_options' => $options, 'qty' => 1])
            + ['export_hash' => $hash];
    }

    public function checkItem(User $user, array $item, array $snapshot, bool $lock = false): void
    {
        [$cloud, $hash, $export] = $this->current($user, (int) ($item['product_id'] ?? 0), $snapshot, $lock);
        if (($item['export_hash'] ?? null) !== $hash) {
            throw new BusinessException('snapshot_stale');
        }
        if (! $lock && (int) $cloud->product->stock === 0) {
            throw new BusinessException('商品库存不足');
        }
        $this->quotes->checkCartItem($cloud->product, $item);
        if (! $export['config']['only_sale_recommend_config']) {
            $this->assertCustomFulfillable($cloud->product);
        }
    }

    /** 与余额扣减同一事务内复核原单、当前授权/配置/价格和开通参数，任何变化整笔回滚。 */
    public function checkPayment(Invoice $invoice, ZjmfUpstreamBinding $binding, ?string $localIdentity = null): void
    {
        if (LocalProxyRenewalService::owns($invoice)) {
            if ($localIdentity === null) {
                throw new BusinessException('请从财务本地代理支付续费原单');
            }
            app(LocalProxyRenewalService::class)->confirmPayment($invoice, $localIdentity);

            return;
        }
        $this->assertPaymentEnabled($invoice, $binding);
        $payload = $binding->payload;
        $user = User::query()->findOrFail($invoice->user_id);
        $item = $payload['item'] ?? [];
        if (! isset($item['product_id'], $item['billing_cycle'], $item['selection'], $item['config'], $payload['snapshot'])
            || (int) $item['product_id'] !== (int) $invoice->product_id || $item['billing_cycle'] !== $invoice->billing_cycle
            || ! in_array((int) $item['product_id'], $this->policy->localProductIds($user), true)) {
            throw new BusinessException('原账单与授权商品不一致');
        }
        foreach ($item['config'] as $key => $value) {
            if (($invoice->config_snapshot[$key] ?? null) !== $value) {
                throw new BusinessException('原账单配置已变更');
            }
        }
        // 结算时已经预扣，最后一台库存降为零也允许支付该账单。
        $this->checkItem($user, $item, $payload['snapshot'], true);
        $order = $invoice->order;
        $provision = $order instanceof Order && is_array($order->config_snapshot ?? null) ? $order->config_snapshot : [];
        foreach ($this->provisionFields($invoice, $item, $payload) as $key => $value) {
            if (($provision[$key] ?? null) !== $value || ! empty($provision['vpc'])) {
                throw new BusinessException('原订单开通参数已变更');
            }
        }
    }

    /** 固定 NAT 或 VPC 一律属于独立客户隔离订单，支付前必须同时开启采购和 VPC 两个开关。 */
    public function assertPaymentEnabled(Invoice $invoice, ZjmfUpstreamBinding $binding): void
    {
        $item = is_array($binding->payload['item'] ?? null) ? $binding->payload['item'] : [];
        if (! $this->isIsolatedItem($invoice, $item)) {
            return;
        }
        if (config('services.zjmf_upstream.local_purchase_enabled') !== true
            || config('services.zjmf_upstream.local_vpc_enabled') !== true) {
            throw new BusinessException('当前主控未提供独立客户隔离，本地代理暂不开放 VPC/固定 NAT 新购开通');
        }
    }

    /** 普通网络但含固定 NAT 配额（或固定 NAT 商品默认配额）同样必须隔离；经典普通订单不隔离。 */
    public function isIsolatedItem(Invoice $invoice, array $item): bool
    {
        $config = is_array($item['config'] ?? null) ? $item['config'] : [];
        if (($config['network_type'] ?? '') === 'vpc' || isset($item['local_vpc'])
            || (int) ($config['nat_acl_limit'] ?? 0) > 0 || ! empty($config['default_nat_acl'])) {
            return true;
        }
        $product = $invoice->product;
        if (! $product instanceof Product) {
            $product = Product::query()->find($invoice->product_id);
        }
        if (! $product instanceof Product) {
            return false;
        }
        try {
            $cloud = new V10CloudOptions($product, app(V10ProductOptions::class)->definitions($product));

            return $cloud->fixedNatAclLimit() > 0;
        } catch (BusinessException) {
            return false;
        }
    }

    /** 只补充本地代理开通所需字段，账单保留原报价选项；不能复用代理账户下其他买家的 VPC。 */
    public function provisionFields(Invoice $invoice, array $item, array $binding): array
    {
        $config = is_array($item['config'] ?? null) ? $item['config'] : [];
        $fields = [];
        if (isset($config['system_disk_size'])) {
            $fields['disk'] = (int) $config['system_disk_size'];
        }
        $network = $config['network_type'] ?? '';
        $fixedNat = (int) ($config['nat_acl_limit'] ?? 0) > 0;
        if ($network === 'vpc' || isset($item['local_vpc'])) {
            if (! empty($config['vpc'])) {
                throw new BusinessException('商品指定了固定网络，不能创建独立 VPC');
            }
            $reserved = ['client', 'client_id', 'vpc', 'vpc_name'];
            $product = $invoice->product;
            if (! $product instanceof Product) {
                throw new BusinessException('无法核实原商品的网络配置');
            }
            $optionNames = array_keys($config);
            foreach ((array) $product->config_options as $group) {
                if (is_array($group)) {
                    $optionNames[] = trim((string) ($group['submit_field'] ?? $group['field'] ?? ''));
                }
            }
            if (array_intersect($reserved, $optionNames)) {
                throw new BusinessException('商品指定了固定客户或网络，不能创建独立 VPC');
            }
        }
        if (isset($item['local_vpc'])) {
            if ($network !== 'vpc') {
                throw new BusinessException('原订单网络配置不一致');
            }
            $provisionedName = $this->vpcs->provisionName(
                $invoice, $item['local_vpc'], (string) $binding['identity'], (int) ($binding['snapshot']['config_version'] ?? 0),
            );
            if (! $fixedNat) {
                $fields['vpc_name'] = $provisionedName;
            }
            // 固定 NAT 商品仍先完成 claim/版本/identity 复核，仅省略 vpc_name 由主控自动规划。
        } elseif ($network === 'vpc' && ! $fixedNat) {
            $fields['vpc_name'] = 'VPC-'.substr(hash('sha256', (string) $invoice->idempotency_key), 0, 16);
        }

        return $fields;
    }

    private function customCartItem(V10CloudOptions $cloud, User $user, array $options, array $export): array
    {
        $page = $cloud->orderPage(false);
        if (! empty($options['recommend_config_id']) || ! empty($export['recommend_config'])) {
            throw new BusinessException('自定义商品不支持推荐套餐');
        }
        $area = (int) ($options['data_center_id'] ?? 0);
        $lines = array_column($export['line'], 'data_center_id', 'id');
        $areas = array_column($export['data_center'], 'id');
        if ($area <= 0 || (int) ($options['line_id'] ?? 0) !== $area
            || count($areas) !== 1 || (int) $areas[0] !== $area
            || count($export['line']) !== 1 || (int) ($lines[$area] ?? 0) !== $area) {
            throw new BusinessException('商品区域与线路不一致');
        }
        $network = $options['network_type'] ?? '';
        $vpc = (int) ($options['vpc']['id'] ?? 0);
        if (! in_array($network, ['normal', 'vpc'], true)
            || empty($page['config']['support_'.$network.'_network'])
            || empty($export['config']['support_'.$network.'_network'])
            || ($vpc && $network !== 'vpc') || ! empty($options['vpc']['ips'])
            || ! empty($options['vpc']['id']) && ! is_numeric($options['vpc']['id'])) {
            throw new BusinessException('网络类型不可用，仅支持自动分配 VPC');
        }
        unset($options['vpc']);

        $options['line_id'] = $cloud->localLine($area);
        $line = $cloud->line($options['line_id']);
        foreach (['cpu' => $page['cpu'], 'memory' => $page['memory'], 'bw' => $line['bw']] as $field => $rows) {
            $options[$field] = $this->fixedValue($rows, $options[$field] ?? null);
        }
        $options['system_disk']['size'] = $this->fixedValue($page['system_disk'], $options['system_disk']['size'] ?? null);
        $range = $page['data_disk'][0] ?? [];
        $disk = (int) ($options['data_disk'][0]['size'] ?? 0);
        if (count($page['data_disk']) !== 1 || ($range['type'] ?? '') !== 'step' || $range['min_value'] !== 0
            || $range['step'] <= 0 || $disk < 0 || $disk > $range['max_value'] || $disk % $range['step'] !== 0) {
            throw new BusinessException('商品数据盘超出可售范围或不支持按容量选配');
        }
        if (! empty($options['peak_defence'])) {
            throw new BusinessException('商品云主控不支持下发防护选配');
        }
        $options['data_disk'] = [['size' => $disk]];
        $this->assertCustomFulfillable($cloud->product);
        $item = $this->quotes->cartItem($cloud, $user, ['config_options' => $options, 'qty' => 1]);
        $config = $item['config'];
        $memory = $options['memory'] * ($page['config']['memory_unit'] === 'MB' ? 1 : 1024);
        $nat = (int) ($config['nat_acl_limit'] ?? 0);
        if (($config['network_type'] ?? null) !== $network || (int) ($config['data_disk_size'] ?? 0) !== $disk
            || (int) ($config['cpu'] ?? 0) !== $options['cpu']
            || (int) ($config['memory'] ?? $config['memory_mb'] ?? $config['ram'] ?? 0) !== $memory
            || (int) ($config['disk'] ?? $config['disk_size'] ?? $config['system_disk'] ?? $config['system_disk_size'] ?? 0) !== $options['system_disk']['size']
            || (int) ($config['bandwidth'] ?? $config['bwlimit'] ?? $config['bw'] ?? 0) !== $options['bw']
            || (int) ($export['config']['nat_acl_limit'] ?? $nat) !== $nat
            || (int) ($options['nat_acl_limit'] ?? $nat) !== $nat
            || (! empty($options['nat_acl_limit_enable']) && $nat <= 0)) {
            throw new BusinessException('商品规格无法映射至云主控');
        }
        if ($vpc) {
            $item['local_vpc'] = ['id' => $vpc, 'data_center_id' => $area];
        }

        return $item;
    }

    private function fixedValue(array $rows, mixed $submitted): int
    {
        $row = $rows[0] ?? [];
        if (count($rows) !== 1 || $row['min_value'] !== $row['max_value']
            || ($submitted !== null && (int) $submitted !== $row['min_value'])) {
            throw new BusinessException('商品固定规格不可用或与提交值不一致');
        }

        return (int) $row['min_value'];
    }

    private function assertCustomFulfillable(Product $product): void
    {
        // 新版 DCIMS 未实现这组开通参数。仅校验站内绑定，不探测主控或创建网络。
        $supplier = $this->bindings->supplierForProduct($product);
        $binding = $supplier ? $this->bindings->supplierBindingProjection($supplier) : [];
        $mode = strtolower(trim((string) ($binding['provider_config']['api_mode'] ?? '')));
        if (! $supplier || (int) $supplier->status !== 1 || (int) ($binding['status'] ?? 0) !== 1
            || ($binding['provider_key'] ?? null) !== ProviderKey::MOFANG_CLOUD_API
            || ! in_array($mode, ['', 'auto', 'legacy', 'v1', 'old', '376', '3.7.6'], true)
            || empty($binding['has_base_url']) || empty($binding['has_api_key']) || empty($binding['account_name'])) {
            throw new BusinessException('当前主控不支持该商品的自定义选配');
        }
        foreach (ProductConfigOptionPresenter::present($product->config_options) as $option) {
            $fields = [$option['submit_field'], $option['field'] ?? ''];
            if (array_intersect($fields, ['vpc', 'vpc_name', 'other_data_disk'])
                || (! empty($option['hidden']) && in_array('data_disk_size', $fields, true))) {
                throw new BusinessException('商品含有无法安全映射的网络或数据盘资源');
            }
        }
    }

    /** @return array{V10CloudOptions, string, array} */
    private function current(User $user, int $id, array $snapshot, bool $lock = false): array
    {
        LocalProxyAccess::assertPurchaseEnabled();
        $cloud = $this->catalog->localClouds([$id], $lock)->current();
        $cloud?->product->loadMissing('upstreamBindings.supplierPluginBinding');
        if (! $cloud || ! $this->provisioning->shouldAutoProvision($cloud->product)) {
            throw new BusinessException('该商品当前无法自动开通，请联系上游');
        }
        try {
            [$payload] = $this->snapshots->build($cloud, $user);
        } catch (BusinessException) {
            throw new BusinessException('snapshot_stale');
        }
        $current = LocalProxySnapshot::declaration($cloud, $payload);
        // 两版 declaredSnapshot 在 upstream 模式仍带加价后的本地哈希。只用上游宣告版本判断是否应重同步，
        // 加购后另存站内完整摘要，结算和付款都重新生成比对。未记录上游版本时必须连原始摘要也一致。
        if ($snapshot['product_uid'] !== $current['product_uid'] || $snapshot['config_version'] !== $current['config_version']
            || (($snapshot['config_version_source'] ?? '') !== 'upstream' && $snapshot['config_hash'] !== $current['config_hash'])) {
            throw new BusinessException('snapshot_stale');
        }

        return [$cloud, $current['config_hash'], $payload];
    }
}
