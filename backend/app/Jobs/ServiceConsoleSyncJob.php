<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use App\Services\ZjmfUpstream\LocalProxyRuntime;
use App\Support\ManualServiceStatusOverride;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 实例详情异步同步任务
 *
 * 详情/运行时状态请求改为"本地快照优先"后，上游同步由本任务在后台完成：
 * 1. 拉取上游主机详情 + 运行时状态 + NAT 远程信息；
 * 2. 写回本地快照（services.provision_data / 关联快照表）；
 * 3. 对比同步前后快照签名，若信息发生变化写入 60 秒"变更标记"，
 *    前端下一次详情请求读取标记后提示用户刷新页面并自动更新。
 */
class ServiceConsoleSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public array $backoff = [10];

    /** @var array{host_id:int, provider_key:string, supplier_id:int, supplier_plugin_binding_id?:int|null, local_scope?:string}|null */
    public ?array $pendingProvision = null;

    /**
     * @param  array{host_id:int, provider_key:string, supplier_id:int, supplier_plugin_binding_id?:int|null, local_scope?:string}|null  $pendingProvision
     */
    public function __construct(public int $serviceId, public int $userId, ?array $pendingProvision = null)
    {
        $this->pendingProvision = $pendingProvision;
        if (isset($pendingProvision['local_scope'])) {
            $this->tries = 4;
        }
        // 使用默认业务队列，避免为单个任务引入新队列导致部署侧需要额外配置 worker
        $this->afterCommit();
    }

    /**
     * @return array<int, WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("job:console-sync:{$this->serviceId}"))
                ->releaseAfter(10)
                ->expireAfter(300),
        ];
    }

    public function handle(ServiceDetailService $detailService): void
    {
        $service = Service::query()
            ->with([
                'product:id,product_type,service_type_code,product_group_id,console_template,updated_at,config_options,pricing,purchase_requires',
                'product.productGroup.secondProductGroup.firstProductGroup',
                'product.supplier',
            ])
            ->where('id', $this->serviceId)
            ->where('user_id', $this->userId)
            ->first();

        if (! $service instanceof Service || ! $detailService->canManageService($service)) {
            return;
        }

        try {
            if (! $this->matchesPendingProvision($service)) {
                return;
            }

            if ($this->pendingProvision !== null) {
                $scope = $this->pendingProvision['local_scope'] ?? null;
                $service->loadMissing('order.invoice');
                $pendingOrder = $service->order;
                $invoice = $pendingOrder instanceof Order ? $pendingOrder->invoice : null;
                if ($scope !== null || ($invoice instanceof Invoice && DownstreamOrderIdentity::isLocalPurchase($invoice))) {
                    $runtime = app(LocalProxyRuntime::class);
                    if ($scope === null) {
                        $scope = $runtime->provisioningScope($service);
                    }
                    $current = $runtime->confirmProvisioning($service, (string) $scope);
                    if ((int) $current->status === ServiceStatus::ACTIVE) {
                        $this->markChanged($current);
                        $detailService->forgetDetailCaches($current);
                    } elseif ($this->attempts() < $this->tries) {
                        try {
                            if ($runtime->provisioningScope($current) === $scope) {
                                $this->release(60 * 2 ** max($this->attempts() - 1, 0));
                            }
                        } catch (BusinessException) {
                            // 原单、绑定或状态已变化：丢弃，不继续重试。
                        }
                    }

                    return;
                }

                $remote = $this->fetchPendingRemoteState($detailService, $service);
                $host = $remote['host'];
                if ((int) ($host['id'] ?? 0) !== (int) ($this->pendingProvision['host_id'] ?? 0)
                    || ! $this->upstreamInstanceIsReady($host)) {
                    return;
                }

                // 回源期间可能已人工改状态或改绑；仅在锁内复核之后回写开通结果。
                $service = DB::transaction(function () use ($detailService, $host): ?Service {
                    $current = Service::query()
                        ->where('id', $this->serviceId)
                        ->where('user_id', $this->userId)
                        ->lockForUpdate()
                        ->first();
                    if (! $current instanceof Service || ! $this->matchesPendingProvision($current)) {
                        return null;
                    }
                    $order = $this->processingOrder($current, true);
                    if (! $order instanceof Order) {
                        return null;
                    }

                    $this->syncRemoteSnapshot($detailService, $current, [
                        'host' => $host,
                        'runtime' => [],
                        'nat' => [],
                    ]);
                    $this->completeProcessingOrder($order, $current);

                    return $current->fresh() ?? $current;
                });
                if (! $service instanceof Service) {
                    return;
                }
            } else {
                $remote = $detailService->fetchRemoteState($service);
                if (! empty($remote['host']) || ! empty($remote['runtime']) || ! empty($remote['nat'])) {
                    $this->syncRemoteSnapshot($detailService, $service, $remote);
                }
            }

            $detailService->forgetDetailCaches($service);
        } catch (\Throwable $exception) {
            Log::warning('[实例详情] 异步同步任务失败', [
                'service_id' => $this->serviceId,
                'user_id' => $this->userId,
                'recheck_pending_provision' => $this->pendingProvision !== null,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * 延迟开通复查只在实例明确就绪时完成订单；task/off/paused/wait_reboot 等电源状态不算。
     *
     * @param  array<string, mixed>  $host
     */
    private function upstreamInstanceIsReady(array $host): bool
    {
        return in_array(strtolower(trim((string) ($host['domainstatus'] ?? ''))), ['active', 'on'], true);
    }

    private function matchesPendingProvision(Service $service): bool
    {
        if ($this->pendingProvision === null) {
            return true;
        }

        // 管理员已手工订正状态的实例不再由后台 pending 复查改写状态或自动完成订单。
        if (ManualServiceStatusOverride::forService($service) !== null) {
            return false;
        }

        if ((int) $service->status !== ServiceStatus::PENDING
            || trim((string) ($service->suspended_reason ?? '')) !== '') {
            return false;
        }

        $bindings = app(PluginBindingResolver::class);
        $pendingProvider = trim((string) ($this->pendingProvision['provider_key'] ?? ''));
        $pendingSupplierId = (int) ($this->pendingProvision['supplier_id'] ?? 0);
        $pendingHostId = (int) ($this->pendingProvision['host_id'] ?? 0);
        if ($pendingProvider === ''
            || $pendingSupplierId <= 0
            || $pendingHostId <= 0
            || trim((string) ($bindings->providerKeyForService($service) ?? '')) !== $pendingProvider
            || (int) ($bindings->supplierIdForService($service) ?? 0) !== $pendingSupplierId
            || trim((string) ($bindings->upstreamServiceIdForService($service) ?? '')) !== (string) $pendingHostId) {
            return false;
        }

        $pendingSupplierPluginBindingId = $this->pendingProvision['supplier_plugin_binding_id'] ?? null;
        if ($pendingSupplierPluginBindingId !== null
            && $this->currentSupplierPluginBindingId($service) !== (int) $pendingSupplierPluginBindingId) {
            return false;
        }

        return $this->processingOrder($service) instanceof Order;
    }

    private function currentSupplierPluginBindingId(Service $service): int
    {
        try {
            $binding = DB::table('service_upstream_bindings')
                ->where('service_id', (int) $service->id)
                ->orderByDesc('id')
                ->first(['supplier_plugin_binding_id']);

            return (int) ($binding->supplier_plugin_binding_id ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function processingOrder(Service $service, bool $lock = false): ?Order
    {
        $query = Order::query()
            ->where('service_id', (int) $service->id)
            ->where('type', OrderType::NEW)
            ->where('status', OrderStatus::PROCESSING);
        if ((int) ($service->order_id ?? 0) > 0) {
            $query->whereKey((int) $service->order_id);
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @return array{host: array<string, mixed>, runtime: array<string, mixed>, nat: array<string, mixed>}
     */
    private function fetchPendingRemoteState(ServiceDetailService $detailService, Service $service): array
    {
        $pendingProviderKey = trim((string) ($this->pendingProvision['provider_key'] ?? ''));
        $hostId = (int) ($this->pendingProvision['host_id'] ?? 0);
        $bindings = app(PluginBindingResolver::class);
        $supplier = $bindings->supplierForService($service);
        if (! $supplier instanceof Supplier) {
            throw new \RuntimeException('实例状态复查失败：供应商绑定不存在');
        }
        $supplier = $bindings->supplierWithRuntimeCredentials($supplier, true, $pendingProviderKey);
        $provider = app(ProviderResolver::class)->resolveForSupplier($supplier);
        if (! $provider->supports(ProvidesConsoleRuntime::class)) {
            throw new \RuntimeException('实例状态复查失败：当前供应商不支持实例控制');
        }
        $runtime = $provider->require(ProvidesConsoleRuntime::class, '当前供应商不支持实例控制');
        if (is_callable([$runtime, 'confirmedProvisionDetail'])) {
            $confirmed = $this->normalizeConfirmedProvisionDetail(
                $runtime->confirmedProvisionDetail($supplier, $hostId),
                $hostId
            );
            if ($confirmed === []) {
                // 主控未给出可信的实例号/空闲状态：维持待开通，不把 task/unknown 当完成。
                $confirmed = ['id' => $hostId, 'domainstatus' => 'unknown'];
            }

            return ['host' => $confirmed, 'runtime' => [], 'nat' => []];
        }

        $jwt = is_callable([$runtime, 'login']) ? (string) $runtime->login($supplier) : '';
        $response = is_callable([$runtime, 'getHostDetail'])
            ? $runtime->getHostDetail($supplier, $hostId, $jwt)
            : $runtime->get($supplier, "/v1/hosts/{$hostId}", $jwt);
        $detailService->assertSuccess($response, '读取主机详情', $pendingProviderKey);

        $payload = $detailService->extractPayload($response);
        $host = is_array($payload['host'] ?? null) ? $payload['host'] : $payload;

        return ['host' => $host, 'runtime' => [], 'nat' => []];
    }

    /**
     * 兼容两种驱动返回：直接主机数组，以及 `{status,msg,data:{host:...}}` 信封。
     *
     * 信封只接受成功状态且无 error/second_verify 的结果；实例号存在时必须与当前绑定一致。
     *
     * @return array<string, mixed>
     */
    private function normalizeConfirmedProvisionDetail(mixed $confirmed, int $hostId): array
    {
        if (! is_array($confirmed) || $confirmed === []) {
            return [];
        }

        $isEnvelope = is_array($confirmed['data'] ?? null)
            && (array_key_exists('host', $confirmed['data'])
                || array_key_exists('status', $confirmed)
                || array_key_exists('msg', $confirmed)
                || array_key_exists('code', $confirmed));
        if ($isEnvelope) {
            $status = $confirmed['status'] ?? $confirmed['code'] ?? 200;
            if (! in_array($status, [200, 1001, '200', 'success'], true)
                || ! empty($confirmed['error'])
                || ! empty($confirmed['second_verify'])
                || ! empty($confirmed['data']['error'])
                || ! empty($confirmed['data']['second_verify'])) {
                return [];
            }
            $data = $confirmed['data'];
            $host = is_array($data['host'] ?? null) ? $data['host'] : $data;
            if ($host === [] || array_is_list($host)) {
                return [];
            }
        } else {
            $host = is_array($confirmed['host'] ?? null) ? $confirmed['host'] : $confirmed;
            if ($host === [] || array_is_list($host)
                || ! empty($confirmed['error'])
                || ! empty($confirmed['second_verify'])
                || ! empty($confirmed['data']['error'])
                || ! empty($confirmed['data']['second_verify'])) {
                return [];
            }
        }

        if (array_key_exists('id', $host) && ! in_array($host['id'], [$hostId, (string) $hostId], true)) {
            return [];
        }

        return $host;
    }

    private function completeProcessingOrder(Order $order, Service $service): void
    {
        $updated = Order::query()
            ->whereKey((int) $order->id)
            ->where('status', OrderStatus::PROCESSING)
            ->where('type', OrderType::NEW)
            ->where('service_id', (int) $service->id)
            ->update([
                'status' => OrderStatus::COMPLETED,
                'service_snapshot' => json_encode([
                    'instance_id' => (int) $service->id,
                    'hostname' => (string) ($service->domain ?? ''),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ]);

        if ($updated > 0) {
            Log::info('[开通状态复查] 上游实例已激活，订单自动完成', [
                'order_id' => (int) $order->id,
                'service_id' => (int) $service->id,
                'order_no' => (string) $order->order_no,
            ]);
        }
    }

    /**
     * @param  array{host?: array<string, mixed>, runtime?: array<string, mixed>, nat?: array<string, mixed>}  $remote
     */
    private function syncRemoteSnapshot(ServiceDetailService $detailService, Service $service, array $remote): void
    {
        $before = $detailService->buildSnapshotSignature($service);
        $detailService->syncServiceFromRemote(
            $service,
            $remote['host'] ?? [],
            $remote['runtime'] ?? [],
            $remote['nat'] ?? []
        );
        $service->refresh();

        if ($before !== $detailService->buildSnapshotSignature($service)) {
            $this->markChanged($service);
        }
    }

    private function markChanged(Service $service): void
    {
        Cache::put(
            "service_console:changed:{$service->id}",
            now()->format('Y-m-d H:i:s'),
            now()->addSeconds(60)
        );
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('[实例详情] 异步同步任务异常退出', [
            'service_id' => $this->serviceId,
            'user_id' => $this->userId,
            'message' => $exception->getMessage(),
            'exception' => $exception::class,
        ]);
    }
}
