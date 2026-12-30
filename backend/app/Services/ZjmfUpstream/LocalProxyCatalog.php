<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Support\RichHtmlSanitizer;
use App\Support\TextSanitizer;

/** 财务本地代理只展示能生成完整快照的商品。列表与直接读取执行相同的检查。 */
final class LocalProxyCatalog
{
    public function __construct(
        private readonly V10CatalogService $catalog,
        private readonly LocalProxySnapshot $snapshots,
        private readonly ProductService $products,
    ) {}

    public function listing(User $user, array $ids): array
    {
        $groups = [];
        $count = 0;
        foreach ($this->exports($user, $ids) as $group => $data) {
            $groups[$group->id] ??= [
                'id' => (int) $group->id, 'name' => TextSanitizer::cleanHtml($group->name), 'products' => [],
            ];
            // 财务列表使用序列化的计费类型。详情则使用模块的预付费标识。
            $groups[$group->id]['products'][] = ['pay_type' => '{"pay_type":"recurring"}']
                + $data['product'] + $data['metadata'];
            $count++;
        }

        return ['products' => array_values($groups), 'count' => $count, 'currency' => 'CNY'];
    }

    /** 原版编辑页独立查询成本，必须与首次导入使用同一套账号权限和价格。 */
    public function configuration(User $user, array $ids, int $id): ?array
    {
        $data = $this->find($user, $ids, $id);
        if ($data === null) {
            return null;
        }

        return [
            'products' => ['pay_type' => '{"pay_type":"recurring"}'] + $data['product'],
            'product_pricings' => [$this->products->pricingRow($id, $data['pricing'], 0)],
            'flag' => 0, 'config_groups' => [], 'config_links' => [], 'customfields' => [], 'advanced' => [],
        ];
    }

    private function find(User $user, array $ids, int $id): ?array
    {
        if (! in_array($id, $ids, true)) {
            return null;
        }
        foreach ($this->exports($user, [$id]) as $data) {
            return $data;
        }

        return null;
    }

    public function detail(User $user, array $ids, int $id): ?array
    {
        $data = $this->find($user, $ids, $id);
        if ($data === null) {
            return null;
        }
        $metadata = $data['metadata'];

        return $metadata + [
            'product' => $data['product'], 'other_params' => $data['payload'],
            'product_pricings' => [['code' => 'CNY'] + $data['pricing']],
            'self_defined_field' => [], 'data_center_map_group' => [], 'upgrade_product' => [],
            'direct_upstream_node_id' => 0,
            'origin_binding' => [
                'source_type' => 'local', 'product_uid' => $metadata['product_uid'],
                'config_hash' => $metadata['config_hash'],
            ],
        ];
    }

    private function exports(User $user, array $ids): \Generator
    {
        foreach ($this->catalog->localClouds($ids) as $cloud) {
            try {
                [$payload, $pricing] = $this->snapshots->build($cloud, $user);
            } catch (BusinessException) {
                continue;
            }
            $model = $cloud->product;
            $id = (int) $model->id;
            $stock = (int) $model->stock;
            $product = [
                // 财务重同步缺少 hidden 会重新显示已隐藏的商品，联调时保持下架。
                'hidden' => 1,
                'id' => $id, 'name' => TextSanitizer::cleanHtml($model->custom_display_name) ?: '云服务器 #'.$id,
                'description' => RichHtmlSanitizer::sanitize((string) $model->description),
                'type' => 'dcimcloud', 'server_type' => 'mf_cloud', 'api_type' => 'normal',
                'pay_type' => 'recurring_prepayment', 'pay_method' => 'prepayment',
                'price' => (float) reset($pricing), 'cycle' => array_key_first($pricing), 'upstream_cycle' => '',
                'auto_setup' => 1, 'cancel_control' => 0, 'stock_control' => (int) ($stock >= 0), 'qty' => max(0, $stock),
            ];
            $metadata = [
                'is_local_proxy' => 1, 'allowed_proxy_modes' => ['local_proxy'], 'proxy_mode' => 'local_proxy',
                'local_proxy_module' => 'mf_cloud', 'module' => 'mf_cloud', 'source_type' => 'finance',
                'direct_upstream_product_id' => $id,
            ] + LocalProxySnapshot::declaration($cloud, $payload);

            yield $model->productGroup => compact('product', 'metadata', 'payload', 'pricing');
        }
    }
}
