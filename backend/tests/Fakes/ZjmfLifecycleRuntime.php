<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Models\Supplier;
use App\Services\Upstream\Contracts\ProvidesHostSuspension;
use App\Services\Upstream\Contracts\ProvidesHostTermination;
use RuntimeException;

final class ZjmfLifecycleRuntime implements ProvidesHostSuspension, ProvidesHostTermination
{
    public array $calls = [];

    public int $reads = 0;

    public int $boundId = 321;

    public int $returnedId = 321;

    public string $state = 'Active';

    public string $mode = 'immediate';

    public bool $supported = true;

    public ?\Closure $onRead = null;

    public function getHostDetail(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $this->reads++;
        if ($this->onRead !== null) {
            $callback = $this->onRead;
            $this->onRead = null;
            $callback($this);
        }

        return ['status' => 200, 'data' => ['host' => ['id' => $this->returnedId, 'domainstatus' => $this->state]]];
    }

    public function suspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->request('suspend', $hostId, 'Suspended');
    }

    public function unsuspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->request('unsuspend', $hostId, 'Active');
    }

    public function terminateHost(Supplier $supplier, int $hostId, string $reason = '', ?string $jwt = null): array
    {
        return $this->request('terminate', $hostId, 'Deleted');
    }

    private function request(string $action, int $hostId, string $target): array
    {
        $this->calls[] = [$action, $hostId];
        if ($this->mode === 'timeout') {
            throw new RuntimeException('模拟主控响应丢失');
        }
        if ($this->mode === 'reject') {
            return ['status' => 403];
        }
        if ($this->mode === 'immediate') {
            $this->state = $target;
        }

        return ['status' => 200];
    }
}
