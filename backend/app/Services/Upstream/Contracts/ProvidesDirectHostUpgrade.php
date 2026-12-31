<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Order;
use App\Models\Service;
use App\Models\Supplier;

/** 按本地商品选号、上游直扣差价的规格升级。 */
interface ProvidesDirectHostUpgrade extends ProvidesConsoleRuntime
{
    public function upgradeOptions(Service $service, Supplier $supplier, string $id): array;

    public function quoteUpgrade(Service $service, Supplier $supplier, string $id, int $productId, string $cycle): array;

    public function fulfillUpgrade(Service $service, Supplier $supplier, string $id, Order $order): void;
}
