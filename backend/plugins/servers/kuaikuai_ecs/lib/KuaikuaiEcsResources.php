<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use Illuminate\Support\Facades\DB;

/** 快快代理级资源只有通过本站当前实例创建，并且绑定未变时才能操作。 */
final readonly class KuaikuaiEcsResources
{
    private string $scope;

    public function __construct(private Service $service, Supplier $supplier, string $id)
    {
        $bindings = app(PluginBindingResolver::class);
        throw_if((int) $service->status !== ServiceStatus::ACTIVE || $bindings->supplierIdForService($service) !== (int) $supplier->id
            || $bindings->upstreamServiceIdForService($service) !== $id, new BusinessException('当前实例不可操作'));
        $this->scope = hash('sha256', implode(':', [$service->user_id, $service->id, $supplier->id, $id]));
    }

    public function ids(string $key): array
    {
        return (array) ($this->service->provision_data['kuaikuai_resources'][$this->scope][$key] ?? []);
    }

    public function remember(string $key, string $id, bool $delete = false): void
    {
        DB::transaction(function () use ($key, $id, $delete): void {
            $service = Service::query()->where('user_id', $this->service->user_id)->lockForUpdate()->findOrFail($this->service->id);
            $data = (array) $service->provision_data;
            $ids = (array) ($data['kuaikuai_resources'][$this->scope][$key] ?? []);
            $data['kuaikuai_resources'][$this->scope][$key] = array_values($delete ? array_diff($ids, [$id]) : array_unique([...$ids, $id]));
            $service->forceFill(['provision_data' => $data])->save();
        });
    }
}
