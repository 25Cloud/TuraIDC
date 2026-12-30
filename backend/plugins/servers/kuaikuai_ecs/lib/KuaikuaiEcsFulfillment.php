<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Support\VersionedJson;

final readonly class KuaikuaiEcsFulfillment
{
    public function __construct(
        private KuaikuaiEcsClient $client,
        private KuaikuaiEcsCatalog $catalog,
        private KuaikuaiEcsInstance $instance,
    ) {}

    public function validatePurchase(Supplier $supplier, Product $product, string $cycle, array $config, int $quantity): void
    {
        $this->purchaseBinding($supplier, $product, $cycle, $config, $quantity);
    }

    private function purchaseBinding(Supplier $supplier, Product $product, string $cycle, array $config, int $quantity): array
    {
        $months = $this->months($cycle);
        throw_if($quantity !== 1 || (float) ($product->pricing[$cycle] ?? 0) <= 0,
            new BusinessException('快快套餐未开放该计费周期或购买数量不为一台'));
        $binding = app(PluginBindingResolver::class)->productPurchaseBinding($product);
        throw_if($binding === null || $binding['supplier_id'] !== (int) $supplier->id,
            new BusinessException('快快套餐未正确对接'));
        $spec = $this->catalog->normalizeSpec($binding['config']['purchase_spec'] ?? null);
        throw_if((string) $this->catalog->planId($spec) !== $binding['upstream_product_id'],
            new BusinessException('快快套餐配置已变更，请重新对接商品'));
        $costLimit = $this->catalog->positiveMoney($binding['config']['max_monthly_cost'] ?? null, '快快商品月采购上限');

        $imageId = (string) ($config['os'] ?? '');
        foreach ((array) $product->config_options as $option) {
            if (($option['field'] ?? '') !== 'os') {
                continue;
            }
            foreach ((array) ($option['sub'] ?? []) as $image) {
                if ($imageId !== '' && (string) ($image['option_name_first'] ?? '') === $imageId && empty($image['hidden'])) {
                    $selection = (new KuaikuaiEcsOptions($this->catalog))->selection($spec, $config, (array) $product->config_options);

                    return $binding + ['spec' => $spec, 'months' => $months, 'cost_limit' => $costLimit * $months, 'selection' => $selection];
                }
            }
        }

        throw new BusinessException('请选择商品允许的快快公共镜像；尚未同步镜像的商品不能下单');
    }

    public function provision(Order $order, Supplier $supplier, ?Service $service): array
    {
        throw_if(! $service?->exists || ! $order->product instanceof Product,
            new BusinessException('缺少快快开通所需的订单或服务记录'));
        $binding = app(PluginBindingResolver::class);
        $state = (array) $service->provision_data;
        $boundId = $binding->upstreamServiceIdForService($service) ?? ($state['upstream_host_id'] ?? null);
        if ($boundId !== null && ! in_array((string) $boundId, ['', '0'], true)) {
            $boundSupplierId = $binding->supplierIdForService($service) ?? (int) ($state['supplier_id'] ?? 0);
            throw_if($boundSupplierId !== (int) $supplier->id, new ProvisionRetryNotAllowedException('已有上游实例与本次快快供应商不一致，请核对绑定'));

            return $this->result($supplier, KuaikuaiEcsClient::instanceId($boundId), $state);
        }
        throw_if(! empty($state['upstream_provision_uncertain_at']), new ProvisionRetryNotAllowedException('快快上次下单结果未确认，请先人工核对'));

        $config = array_diff_key(VersionedJson::withoutMeta($order->config_snapshot) ?? [], array_flip([
            'product_full_path', 'product_path_segments', 'first_product_group_name', 'second_product_group_name',
            'third_product_group_name', 'stock_reserved',
        ]));
        $purchaseBinding = $this->purchaseBinding($supplier, $order->product, (string) $order->billing_cycle, $config, (int) $order->quantity);
        throw_if(($order->config_pricing_snapshot['upstream_purchase_fingerprint'] ?? null) !== $purchaseBinding['fingerprint'],
            new ProvisionRetryNotAllowedException('订单未记录匹配的快快套餐绑定，禁止自动采购，请人工核对'));
        $imageId = (string) $config['os'];
        throw_if(! isset($this->catalog->images($supplier)[$imageId]), new BusinessException('所选公共镜像已不可用，请重新确认'));

        $spec = $purchaseBinding['spec'];
        $selection = $purchaseBinding['selection'];
        $purchase = $this->catalog->purchasePayload($selection['spec'], $selection['disks'], $purchaseBinding['months']);
        $optionCost = $selection['spec'] !== $spec || $selection['disks'] !== []
            ? $this->catalog->positiveMoney($order->config_pricing_snapshot['unit_config_amount'] ?? null, '订单选配金额', allowZero: true)
            : 0;
        throw_if($optionCost % $purchaseBinding['months'] !== 0, new BusinessException('快快选配金额无法按月核对'));
        $cost = $this->catalog->verifyPurchase($supplier, $spec, $purchaseBinding['cost_limit'] + $optionCost, $purchase, $config);
        $token = hash('sha256', 'kuaikuai-ecs:'.$supplier->id.':'.$order->id.':'.$order->order_no);
        $pinned = ['product_upstream_binding_id' => $purchaseBinding['id'], 'upstream_product_id' => (int) $purchaseBinding['upstream_product_id']];
        $this->checkpoint($service, [
            'supplier_id' => (int) $supplier->id,
            'upstream_provision_uncertain_at' => now()->toDateTimeString(),
            'upstream_provision_uncertain_reason' => '快快创建请求已进入提交阶段，结果待确认',
            'kuaikuai_quoted_cost' => $cost,
            'kuaikuai_option_cost' => $this->catalog->formatMoney(intdiv($optionCost, $purchaseBinding['months'])),
        ] + $pinned);

        try {
            $created = $this->client->request($supplier, 'buy', $purchase + [
                'mirror_type' => 1, 'mirror_id' => $imageId, 'client_token' => $token, 'allocate_intranet_ip' => $selection['intranet'],
            ]);
            throw_if(! array_is_list($created) || count($created) !== 1, new BusinessException('快快未返回唯一实例编号'));
            $id = KuaikuaiEcsClient::instanceId($created[0]);
        } catch (BusinessException $exception) {
            // 即使业务码报错，也不推断是否扣款；业务提示不包含上游原始请求或凭据。
            throw new ProvisionRetryNotAllowedException('快快开通结果待核实，已停止自动重试。'.$exception->getMessage());
        }
        $this->checkpoint($service, ['upstream_host_id' => $id, 'upstream_host_ids' => [$id]], confirmed: true);

        return $this->result($supplier, $id, $pinned);
    }

    public function validateRenewal(Supplier $supplier, Service $service, string $id, string $cycle): void
    {
        throw_if(! empty($service->provision_data['direct_upgrade_pending']), new BusinessException('升级结果待核实，暂停续费'));
        $payload = $this->renewPayload($id, $cycle);
        $config = app(PluginBindingResolver::class)->productBindingConfigForService($service);
        $costLimit = $this->catalog->positiveMoney($config['max_monthly_cost'] ?? null, '快快商品月采购上限');
        $optionCost = $this->catalog->positiveMoney($service->provision_data['kuaikuai_option_cost'] ?? '0.00', '快快实例选配金额', allowZero: true);
        $this->catalog->verifyCost($supplier, 'query_price/renew', $payload, ($costLimit + $optionCost) * $payload['months']);
    }

    public function renew(Supplier $supplier, string $id, string $cycle): array
    {
        $payload = $this->renewPayload($id, $cycle);
        $result = $this->client->request($supplier, 'renew', $payload);
        $end = $result['end_time'] ?? null;
        $dueAt = is_string($end) && strlen($end) === 19 ? KuaikuaiEcsInstance::expiry($end) : null;
        throw_if(($result['instance_id'] ?? null) !== $id || $dueAt === null || $dueAt <= now()->timestamp,
            new BusinessException('快快续费结果待核实：未确认对应实例的新到期时间，请勿重复续费'));

        return ['next_due_at' => $dueAt];
    }

    private function renewPayload(string $id, string $cycle): array
    {
        return ['instance_id' => KuaikuaiEcsClient::instanceId($id), 'months' => $this->months($cycle)];
    }

    private function months(string $cycle): int
    {
        return BillingCycle::EXTENDED_MONTHS[$cycle] ?? throw new BusinessException('快快不支持该计费周期');
    }

    private function result(Supplier $supplier, string $id, array $state): array
    {
        try {
            $detail = $this->instance->host($supplier, $this->instance->detail($supplier, $id));
        } catch (BusinessException) {
            // 创建已经受理；返回已知编号让平台建立绑定，由既有状态同步继续确认。
            $detail = ['id' => $id, 'domainstatus' => 'Pending'];
        }

        return ['upstream_host_id' => $id, 'upstream_host_ids' => [$id], 'host_detail' => $detail]
            + array_intersect_key($state, ['product_upstream_binding_id' => true, 'upstream_product_id' => true]);
    }

    private function checkpoint(Service $service, array $values, bool $confirmed = false): void
    {
        $data = array_replace((array) ($service->fresh()->provision_data ?? $service->provision_data), $values);
        if ($confirmed) {
            unset($data['upstream_provision_uncertain_at'], $data['upstream_provision_uncertain_reason']);
        }
        $service->forceFill(['provision_data' => $data])->save();
    }
}
