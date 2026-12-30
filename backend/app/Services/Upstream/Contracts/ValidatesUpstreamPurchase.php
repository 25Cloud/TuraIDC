<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Product;
use App\Models\Supplier;

/** 在本站报价和结算时拒绝无法向上游交付的周期或选配，不修改本站售价。 */
interface ValidatesUpstreamPurchase
{
    public function validatePurchase(Supplier $supplier, Product $product, string $billingCycle, array $config, int $quantity): void;
}
