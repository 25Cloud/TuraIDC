<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Supplier;

/** 库存来自同一份目录快照，传入整组商品编号不会触发逐商品请求。 */
interface ProvidesCatalogStockSnapshot extends ProvidesConsoleCatalog
{
    /** @param  list<int>  $ids */
    public function fetchBatchProductStocks(Supplier $supplier, array $ids, int $chunkSize = 8): array;
}
