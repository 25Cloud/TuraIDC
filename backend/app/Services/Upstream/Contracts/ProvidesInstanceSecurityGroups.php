<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Service;
use App\Models\Supplier;

/** 代理共用账号时只向已鉴权的实例提供资源，禁止按供应商全量枚举。 */
interface ProvidesInstanceSecurityGroups extends ProvidesConsoleRuntime
{
    public function instanceSecurityGroups(Service $service, Supplier $supplier, string $id): array;

    public function instanceSecurityAction(Service $service, Supplier $supplier, string $id, string $action, array $payload): array;
}
