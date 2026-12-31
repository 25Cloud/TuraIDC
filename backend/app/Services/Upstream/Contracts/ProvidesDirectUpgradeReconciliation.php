<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Order;
use App\Models\Service;
use App\Models\Supplier;

/**
 * 直扣规格升级「结果不明」的人工核实入口。
 *
 * 实现方只允许在管理员明确确认上游已成功、且订单目标商品/价格/绑定与升级单一致后，
 * 本地补齐目标商品、续费价与绑定；不得再次调用上游升级或扣费接口。
 */
interface ProvidesDirectUpgradeReconciliation
{
    /**
     * @param  array<string, mixed>  $data  target_product_id / confirmed_amount / reason / upstream_result
     * @return array<string, mixed>
     */
    public function reconcileDirectUpgradeSuccess(Service $service, Supplier $supplier, string $hostId, Order $order, array $data): array;
}
