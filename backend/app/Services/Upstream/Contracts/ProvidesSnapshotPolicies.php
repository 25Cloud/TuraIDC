<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Service;
use App\Models\Supplier;

interface ProvidesSnapshotPolicies extends ProvidesConsoleRuntime
{
    public function snapshotPolicies(Service $service, Supplier $supplier, string $id): array;

    public function changeSnapshotPolicy(Service $service, Supplier $supplier, string $id, array $data): void;
}
