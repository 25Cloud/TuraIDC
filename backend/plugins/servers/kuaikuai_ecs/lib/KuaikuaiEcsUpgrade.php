<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\Provisioning\ServiceRenewService;
use Illuminate\Support\Facades\DB;

final readonly class KuaikuaiEcsUpgrade
{
    public function __construct(
        private KuaikuaiEcsClient $client,
        private KuaikuaiEcsCatalog $catalog,
        private KuaikuaiEcsInstance $instance,
    ) {}

    public function options(Service $service, Supplier $supplier, string $id): array
    {
        return array_column($this->targets($service, $supplier, $id), 'option');
    }

    /** 只允许同一供应商、同线路机型且仅 CPU 和内存增大的在售商品。 */
    private function targets(Service $service, Supplier $supplier, string $id, ?int $targetId = null): array
    {
        $bindings = app(PluginBindingResolver::class);
        $cycle = (string) $service->billing_cycle;
        throw_if((int) $service->status !== ServiceStatus::ACTIVE || ! isset(BillingCycle::EXTENDED_MONTHS[$cycle])
            || $bindings->upstreamServiceIdForService($service) !== $id || $bindings->supplierIdForService($service) !== (int) $supplier->id,
            new BusinessException('当前实例不可升级'));
        throw_if(! empty($service->provision_data['direct_upgrade_pending']), new BusinessException('之前的升级结果待核实，请勿重复提交'));
        $renewService = app(ServiceRenewService::class);
        $unfinishedRenewals = Invoice::query()
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('status', InvoiceStatus::PAID)
            ->orderBy('id')
            ->get()
            ->contains(fn (Invoice $renewal): bool => ! $renewService->isRenewInvoiceFulfilled($renewal, $service));
        throw_if($unfinishedRenewals, new BusinessException('请先完成已付款的续费，再升级实例'));
        $current = $this->catalog->normalizeSpec($bindings->productBindingConfigForService($service)['purchase_spec'] ?? null);
        $detail = $this->instance->detail($supplier, $id);
        throw_if(! in_array((int) ($detail['status'] ?? 0), [4, 5], true)
            || (int) ($detail['cpu_num'] ?? 0) !== $current['cpu_num']
            || (int) ($detail['memory'] ?? 0) !== $current['memory'] * 1024,
            new BusinessException('请等待实例就绪并核对当前配置，已升级的实例需重启生效'));
        $supplierBinding = $bindings->supplierBindingProjection($supplier);
        $product = $service->product;
        throw_unless($product instanceof Product, new BusinessException('实例缺少在售商品信息'));
        $rows = Product::query()->onSale()->withVisibleProductGroupPath(ProductType::visibleValues())->toBase()
            ->join('product_upstream_bindings as binding', 'products.id', '=', 'binding.product_id')
            ->where('binding.supplier_plugin_binding_id', $supplierBinding['id'] ?? 0)
            ->where('binding.provider_key', 'kuaikuai_ecs')->where('binding.status', 1)
            ->where('products.product_group_id', $product->product_group_id)
            ->where('products.stock', '<>', 0)
            ->whereNotExists(fn ($q) => $q->select('newer.id')->from('product_upstream_bindings as newer')
                ->whereColumn('newer.product_id', 'products.id')->where('newer.status', 1)->whereColumn('newer.id', '>', 'binding.id'))
            ->when($targetId !== null, fn ($q) => $q->where('products.id', $targetId))
            ->select(['products.id', 'products.pricing', 'binding.id as binding_id', 'binding.upstream_product_id', 'binding.provision_policy_json'])
            ->orderBy('products.id')->cursor();
        $targets = [];
        foreach ($rows as $row) {
            $pricing = json_decode((string) $row->pricing, true);
            $policy = json_decode((string) $row->provision_policy_json, true)['product_config'] ?? [];
            $spec = $policy['purchase_spec'] ?? null;
            if (! is_array($spec) || (float) ($pricing[$cycle] ?? 0) <= 0) {
                continue;
            }
            $spec = $this->catalog->normalizeSpec($spec);
            if (array_diff_key(array_diff_assoc($current, $spec), ['cpu_num' => true, 'memory' => true]) !== []
                || $current === $spec || $spec['cpu_num'] < $current['cpu_num'] || $spec['memory'] < $current['memory']
                || $this->catalog->planId($spec) !== (int) $row->upstream_product_id) {
                continue;
            }
            $extra = $this->catalog->positiveMoney($service->provision_data['kuaikuai_option_cost'] ?? '0', '选配月价', true);
            $prices = [];
            foreach (BillingCycle::EXTENDED_MONTHS as $key => $months) {
                $enabled = (float) ($pricing[$key] ?? 0) > 0;
                $base = $enabled ? $this->catalog->positiveMoney($pricing[$key], '升级套餐售价') : 0;
                $prices[$key] = ['enabled' => $enabled, 'base_amount' => $enabled ? $this->catalog->formatMoney($base + $extra * $months) : null,
                    'manual_amount' => null, 'fixed_cycle_price' => true];
            }
            $targets[$row->id] = [
                'option' => ['product_id' => (int) $row->id, 'name' => "{$spec['cpu_num']} 核 / {$spec['memory']} GB",
                    'billing_cycles' => [$cycle], 'requires_restart' => true, 'renew_price' => $prices[$cycle]['base_amount']],
                'payload' => ['instance_id' => $id, 'cpu_num' => $spec['cpu_num'], 'memory' => $spec['memory']],
                'binding' => ['product_upstream_binding_id' => (int) $row->binding_id, 'upstream_product_id' => (int) $row->upstream_product_id],
                'prices' => $prices,
                'hash' => hash('sha256', json_encode([$supplier->id, $id, $service->user_id, $service->product_id, $current,
                    $row->id, $row->binding_id, $spec, $cycle, $prices], JSON_THROW_ON_ERROR)),
            ];
        }

        return $targets;
    }

    private function price(Supplier $supplier, array $target): string
    {
        $data = $this->client->request($supplier, 'query_price/upgrade', $target['payload']);

        return $this->catalog->formatMoney($this->catalog->positiveMoney($data['pay_price'] ?? null, '升级差价'));
    }

    public function quote(Service $service, Supplier $supplier, string $id, int $productId, string $cycle): array
    {
        throw_if($cycle !== (string) $service->billing_cycle, new BusinessException('升级时不能变更计费周期'));
        $target = $this->targets($service, $supplier, $id, $productId)[$productId] ?? throw new BusinessException('该配置不可升级');

        return $target['option'] + ['amount_total' => $this->price($supplier, $target), 'binding_hash' => $target['hash']];
    }

    public function fulfill(Service $service, Supplier $supplier, string $id, Order $order): void
    {
        $meta = $order->config_pricing_snapshot['meta'] ?? [];
        $productId = (int) ($meta['product_id'] ?? 0);
        $invoice = $order->invoice;
        throw_if(! $invoice instanceof Invoice || (int) $invoice->status !== InvoiceStatus::PAID || ! $invoice->paid_at
            || $invoice->type !== OrderType::UPGRADE || $order->type !== OrderType::UPGRADE || ($meta['kind'] ?? '') !== 'host_upgrade'
            || (int) $invoice->service_id !== (int) $service->id || (int) $invoice->user_id !== (int) $service->user_id
            || $invoice->paid_amount !== $order->amount || $invoice->amount !== $order->amount || $order->paid_amount !== $order->amount
            || ($meta['billing_cycle'] ?? null) !== $service->billing_cycle
            || ! in_array((int) $order->status, [OrderStatus::PAID, OrderStatus::PROCESSING], true)
            || (int) $service->user_id !== (int) $order->user_id || (int) $service->id !== (int) $order->service_id
            || ($meta['upstream_host_id'] ?? null) !== $id || empty($order->paid_at),
            new BusinessException('升级支付或实例绑定信息不符'));
        throw_if(! empty($order->config_snapshot['direct_upgrade_submitted_at']), new BusinessException('升级结果待核实，请勿重复扣费'));
        $target = $this->targets($service, $supplier, $id, $productId)[$productId] ?? throw new BusinessException('目标配置已变化');
        throw_if(($meta['quote']['binding_hash'] ?? null) !== $target['hash'], new BusinessException('升级商品或实例绑定已变化'));
        $price = $this->price($supplier, $target);
        throw_if($this->catalog->positiveMoney($price, '升级差价') > $this->catalog->positiveMoney($order->amount, '升级账单金额'),
            new BusinessException('最新升级差价已超账单金额，已停止扣费'));

        // 升级没有上游幂等键。发起前独立持久化，超时、崩溃和同一实例其他订单均不得重复扣费。
        DB::transaction(function () use ($order, $service): void {
            $order->forceFill(['config_snapshot' => ['direct_upgrade_submitted_at' => now()->toDateTimeString()] + (array) $order->config_snapshot])->save();
            $service->forceFill(['provision_data' => ['direct_upgrade_pending' => $order->id] + (array) $service->provision_data])->save();
        });
        $this->client->request($supplier, 'upgrade', $target['payload']);
        DB::transaction(function () use ($service, $target, $productId, $id): void {
            $service->refresh();
            $data = $target['binding'] + (array) $service->provision_data;
            unset($data['direct_upgrade_pending']);
            $data['upstream_host_id'] = $id;
            $data['requested_config'] = [
                'cpu' => $target['payload']['cpu_num'],
                'memory' => $target['payload']['memory'],
            ] + (array) ($data['requested_config'] ?? []);
            $service->forceFill(['product_id' => $productId, 'amount' => $target['prices'][$service->billing_cycle]['base_amount'],
                'locked_pricing' => $target['prices'], 'provision_data' => $data])->save();
            $product = Product::query()->findOrFail($productId);
            throw_if(! app(ServiceUpstreamBindingWriter::class)->syncServiceState($service, $product, $data),
                new BusinessException('升级后绑定保存失败，请核对上游结果'));
        });
    }

    /**
     * 管理员核实上游已升级成功后补齐本地结果；全程只读本地订单/商品/绑定，不调用上游 upgrade。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function reconcileSuccess(Service $service, Supplier $supplier, string $id, Order $order, array $data): array
    {
        $meta = (array) data_get($order->config_pricing_snapshot ?? [], 'meta', []);
        $productId = (int) ($meta['product_id'] ?? 0);
        $cycle = (string) $service->billing_cycle;
        throw_if($productId <= 0 || $productId !== (int) ($data['target_product_id'] ?? 0)
            || (int) ($meta['quote']['product_id'] ?? 0) !== $productId,
            new BusinessException('升级单目标商品不一致'));
        throw_if(($meta['billing_cycle'] ?? null) !== $cycle || ! isset(BillingCycle::EXTENDED_MONTHS[$cycle]),
            new BusinessException('升级单周期与实例不一致'));

        $service->loadMissing('product');
        $bindings = app(PluginBindingResolver::class);
        $originProductId = (int) $order->product_id;
        $alreadyTarget = (int) $service->product_id === $productId;
        if ($alreadyTarget) {
            // 插件已切换服务商品但外层订单提交前崩溃：用订单源商品重建原报价口径，核对半成功状态。
            throw_if($originProductId <= 0 || $originProductId === $productId,
                new BusinessException('升级单源商品信息缺失，禁止确认半成功状态'));
            $originProduct = Product::query()->find($originProductId);
            throw_unless($originProduct instanceof Product, new BusinessException('升级单源商品已不存在，禁止确认半成功状态'));
            $originBinding = $bindings->productPurchaseBinding($originProduct);
            $current = $this->catalog->normalizeSpec($originBinding['config']['purchase_spec'] ?? null);
            $productGroupId = (int) $originProduct->product_group_id;
        } else {
            throw_if($originProductId > 0 && (int) $service->product_id !== $originProductId,
                new BusinessException('服务商品与升级单源商品不一致'));
            $current = $this->catalog->normalizeSpec($bindings->productBindingConfigForService($service)['purchase_spec'] ?? null);
            $currentProduct = $service->product;
            throw_unless($currentProduct instanceof Product, new BusinessException('升级目标缺少当前商品信息'));
            $productGroupId = (int) $currentProduct->product_group_id;
        }
        $target = $this->reconcileTarget($service, $supplier, $id, $productId, $originProductId, $current, $productGroupId);
        throw_if(($meta['quote']['binding_hash'] ?? null) !== $target['hash'],
            new BusinessException('升级单目标规格/价格/绑定已变化，禁止确认成功'));
        $quoteAmount = $this->catalog->formatMoney($this->catalog->positiveMoney($meta['quote']['amount_total'] ?? null, '升级单报价'));
        $orderAmount = $this->catalog->formatMoney($this->catalog->positiveMoney($order->amount, '升级单金额'));
        throw_if($quoteAmount !== $orderAmount, new BusinessException('升级单金额与报价不一致'));
        $confirmedAmount = $this->catalog->formatMoney($this->catalog->positiveMoney($data['confirmed_amount'] ?? null, '确认金额'));
        throw_if($confirmedAmount !== $orderAmount, new BusinessException('确认金额与升级单不一致'));
        if ($alreadyTarget) {
            $requested = (array) ($service->provision_data['requested_config'] ?? []);
            $bindingRow = DB::table('service_upstream_bindings')
                ->where('service_id', (int) $service->id)
                ->where('upstream_service_id', $id)
                ->first(['product_upstream_binding_id', 'provider_key']);
            throw_if((string) $service->amount !== $target['prices'][$cycle]['base_amount']
                || (array) $service->locked_pricing != $target['prices']
                || (int) ($requested['cpu'] ?? 0) !== $target['payload']['cpu_num']
                || (int) ($requested['memory'] ?? 0) !== $target['payload']['memory']
                || $bindingRow === null
                || (int) ($bindingRow->product_upstream_binding_id ?? 0) !== $target['binding']['product_upstream_binding_id']
                || (string) ($bindingRow->provider_key ?? '') !== 'kuaikuai_ecs',
                new BusinessException('本地半成功状态的商品价格/规格/绑定与升级单不一致，禁止确认成功'));
        }

        DB::transaction(function () use ($service, $target, $productId, $id, $cycle): void {
            $service->refresh();
            $data = $target['binding'] + (array) $service->provision_data;
            unset($data['direct_upgrade_pending']);
            $data['upstream_host_id'] = $id;
            $data['requested_config'] = [
                'cpu' => $target['payload']['cpu_num'],
                'memory' => $target['payload']['memory'],
            ] + (array) ($data['requested_config'] ?? []);
            $service->forceFill([
                'product_id' => $productId,
                'amount' => $target['prices'][$cycle]['base_amount'],
                'locked_pricing' => $target['prices'],
                'provision_data' => $data,
            ])->save();
            $product = Product::query()->findOrFail($productId);
            throw_if(! app(ServiceUpstreamBindingWriter::class)->syncServiceState($service, $product, $data),
                new BusinessException('升级后绑定保存失败，请核对上游结果'));
        });

        return [
            'product_id' => $productId,
            'upstream_product_id' => $target['binding']['upstream_product_id'],
            'product_upstream_binding_id' => $target['binding']['product_upstream_binding_id'],
            'amount' => $target['prices'][$cycle]['base_amount'],
            'renew_pricing' => $target['prices'],
            'requested_config' => ['cpu' => $target['payload']['cpu_num'], 'memory' => $target['payload']['memory']],
        ];
    }

    /**
     * 与 targets() 相同的目标规格/价格/绑定摘要，但不查上游实例状态，供人工确认时核对升级单。
     *
     * @return array<string, mixed>
     */
    private function reconcileTarget(
        Service $service,
        Supplier $supplier,
        string $id,
        int $productId,
        int $originProductId,
        array $current,
        int $productGroupId,
    ): array {
        $bindings = app(PluginBindingResolver::class);
        $cycle = (string) $service->billing_cycle;
        $supplierBinding = $bindings->supplierBindingProjection($supplier);
        $row = Product::query()->toBase()
            ->join('product_upstream_bindings as binding', 'products.id', '=', 'binding.product_id')
            ->where('binding.supplier_plugin_binding_id', $supplierBinding['id'] ?? 0)
            ->where('binding.provider_key', 'kuaikuai_ecs')->where('binding.status', 1)
            ->where('products.id', $productId)
            ->where('products.product_group_id', $productGroupId)
            ->whereNotExists(fn ($q) => $q->select('newer.id')->from('product_upstream_bindings as newer')
                ->whereColumn('newer.product_id', 'products.id')->where('newer.status', 1)->whereColumn('newer.id', '>', 'binding.id'))
            ->select(['products.id', 'products.pricing', 'binding.id as binding_id', 'binding.upstream_product_id', 'binding.provision_policy_json'])
            ->first();
        throw_if($row === null, new BusinessException('升级目标商品或绑定已变化'));
        $pricing = json_decode((string) $row->pricing, true);
        $policy = json_decode((string) $row->provision_policy_json, true)['product_config'] ?? [];
        throw_if(! is_array($pricing) || ! is_array($policy['purchase_spec'] ?? null),
            new BusinessException('升级目标商品配置不完整'));
        $spec = $this->catalog->normalizeSpec($policy['purchase_spec']);
        throw_if((float) ($pricing[$cycle] ?? 0) <= 0, new BusinessException('升级目标周期价格无效'));
        throw_if(array_diff_key(array_diff_assoc($current, $spec), ['cpu_num' => true, 'memory' => true]) !== []
            || $current === $spec || $spec['cpu_num'] < $current['cpu_num'] || $spec['memory'] < $current['memory']
            || $this->catalog->planId($spec) !== (int) $row->upstream_product_id,
            new BusinessException('升级目标规格与升级单不一致'));
        $extra = $this->catalog->positiveMoney($service->provision_data['kuaikuai_option_cost'] ?? '0', '选配月价', true);
        $prices = [];
        foreach (BillingCycle::EXTENDED_MONTHS as $key => $months) {
            $enabled = (float) ($pricing[$key] ?? 0) > 0;
            $base = $enabled ? $this->catalog->positiveMoney($pricing[$key], '升级套餐售价') : 0;
            $prices[$key] = ['enabled' => $enabled,
                'base_amount' => $enabled ? $this->catalog->formatMoney($base + $extra * $months) : null,
                'manual_amount' => null, 'fixed_cycle_price' => true];
        }
        $hash = hash('sha256', json_encode([$supplier->id, $id, $service->user_id, $originProductId, $current,
            $row->id, $row->binding_id, $spec, $cycle, $prices], JSON_THROW_ON_ERROR));

        return [
            'option' => ['product_id' => (int) $row->id, 'name' => "{$spec['cpu_num']} 核 / {$spec['memory']} GB",
                'billing_cycles' => [$cycle], 'requires_restart' => true, 'renew_price' => $prices[$cycle]['base_amount']],
            'payload' => ['instance_id' => $id, 'cpu_num' => $spec['cpu_num'], 'memory' => $spec['memory']],
            'binding' => ['product_upstream_binding_id' => (int) $row->binding_id, 'upstream_product_id' => (int) $row->upstream_product_id],
            'prices' => $prices,
            'hash' => $hash,
        ];
    }
}
