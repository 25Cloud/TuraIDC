<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 本地代理运行状态与原单开通确认的只读适配器。
 * Phase2A 仅提供稳定运行状态、详情所需的最小快照与只读开通确认，不包含电源/重装/监控等写控制。
 */
final class LocalProxyRuntime
{
    private const SNAPSHOT_SECONDS = 5;

    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly ServiceDetailService $console,
        private readonly PluginBindingResolver $bindings,
    ) {}

    private static function scope(Service $service, array $target): string
    {
        return hash('sha256', serialize([$service->user_id, $service->order_id, $service->product_id, $target]));
    }

    public function provisioningScope(Service $service): string
    {
        $service->loadMissing('order.invoice');
        $target = $this->access->provisioningTarget($service);

        return self::scope($service, $target);
    }

    /**
     * 只复查原已付新购单的主控实例，不重新下单或支付。仅当主控明确返回同一实例号且
     * 稳定开机（on/active、无任务）时写回 ACTIVE 并完成原订单；off/task/unknown 保持 PENDING。
     */
    public function confirmProvisioning(Service $service, ?string $expectedScope = null): Service
    {
        $id = (int) $service->id;
        try {
            $service->loadMissing('order.invoice');
            if ($expectedScope !== null) {
                $service = $this->access->revalidate($service);
            }
            $target = $this->access->provisioningTarget($service);
            $scope = self::scope($service, $target);
            if (($expectedScope !== null && $scope !== $expectedScope)
                || ! Cache::add('zjmf:local:provision:'.$id.':'.$scope, true, 5)) {
                return $service;
            }

            $this->bindings->forgetService($id);
            [$runtime, $supplier, $hostId] = $this->console->resolveUpstreamContext($service);
            if ((int) $supplier->id !== $target['supplier_id'] || (string) $hostId !== $target['host_id']
                || ! is_callable([$runtime, 'confirmedProvisionDetail'])) {
                return $service;
            }
            $host = $this->directHost($runtime->confirmedProvisionDetail($supplier, (int) $hostId));
            $power = strtolower(trim((string) ($host['domainstatus'] ?? '')));
            if ($host === [] || (int) ($host['id'] ?? 0) !== (int) $hostId || ! in_array($power, ['on', 'active'], true)) {
                return $service;
            }

            $completed = DB::transaction(function () use ($service, $id, $target, $host, $power): bool {
                $current = $this->access->revalidate($service, true);
                $order = Order::query()->lockForUpdate()->find((int) $current->order_id);
                if (! $order instanceof Order || $order->type !== OrderType::NEW
                    || (int) $order->status !== OrderStatus::PROCESSING || (int) $order->service_id !== $id
                    || $this->access->provisioningTarget($current) !== $target) {
                    return false;
                }
                $binding = ServiceUpstreamBinding::query()->whereKey((int) $target['binding_id'])->lockForUpdate()->first();
                if (! $binding instanceof ServiceUpstreamBinding) {
                    return false;
                }
                $this->bindings->forgetService($id);
                $this->console->syncServiceFromRemote($current, $host, ['status' => $power, 'des' => self::power($power)['desc']]);
                $current->refresh();
                if ((int) $current->status !== ServiceStatus::ACTIVE) {
                    return false;
                }
                $order->forceFill([
                    'status' => OrderStatus::COMPLETED,
                    'service_snapshot' => json_encode([
                        'instance_id' => (int) $current->id,
                        'hostname' => (string) ($current->domain ?? ''),
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ])->save();

                return true;
            });
            if (! $completed && ! $service->exists) {
                return $service;
            }

            return $this->access->revalidate($service->fresh() ?? $service);
        } catch (Throwable $error) {
            Log::info('财务本地代理未能确认原开通状态', [
                'service_id' => $id,
                'exception' => $error::class,
            ]);

            try {
                return $this->access->revalidate($service->fresh() ?? $service);
            } catch (Throwable) {
                return $service;
            }
        }
    }

    public function snapshot(Service $service): array
    {
        try {
            $target = $this->access->controllerTarget($service);
            $hash = hash('sha256', serialize([
                $target, (int) $service->id, $service->updated_at?->format('U.u'),
                $service->provision_data['upstream_status'] ?? null,
                $service->provision_data['runtime_status'] ?? null,
            ]));
            $key = 'zjmf:local:host:'.(int) $service->id.':'.$hash;

            return Cache::lock($key.':lock', 30)->block(4, fn () => Cache::remember($key, self::SNAPSHOT_SECONDS, function () use ($service, $target): array {
                [$runtime, $supplier, $hostId, $jwt] = $this->console->resolveUpstreamContext($service);
                if ((int) $supplier->id !== $target['supplier_id'] || (string) $hostId !== $target['host_id']) {
                    throw new BusinessException('实例绑定已变化');
                }
                $raw = $this->verifiedHost($runtime->getHostDetail($supplier, (int) $hostId, $jwt), (int) $hostId);

                return [
                    'power' => self::power($raw['status'] ?? ''),
                    'rescue' => self::rescueFlag($raw) ?? 0,
                ];
            }));
        } catch (Throwable $error) {
            Log::info('财务本地代理暂未取得运行数据', ['service_id' => $service->id, 'exception' => $error::class]);

            return [];
        }
    }

    public function powerStatus(Service $service): array
    {
        $snapshot = $this->snapshot($service);

        return $snapshot['power'] ?? self::power(null);
    }

    public function verifiedHost(array $response, int $hostId): array
    {
        $this->console->assertSuccess($response, '读取实例状态');
        $raw = $response['data']['host']['raw'] ?? [];
        if (! is_array($raw) || ! in_array($raw['id'] ?? null, [$hostId, (string) $hostId], true)) {
            throw new BusinessException('主控返回的实例编号不匹配');
        }
        if (! in_array($raw['code'] ?? '', ['', 200, '200'], true) || ! empty($raw['error'])
            || ! empty($raw['data']['error']) || ! empty($raw['second_verify']) || ! empty($raw['data']['second_verify'])) {
            throw new BusinessException('主控未确认实例状态');
        }

        return $raw;
    }

    /** @return array<string, mixed> */
    private function directHost(mixed $response): array
    {
        if (! is_array($response) || $response === []) {
            return [];
        }
        if (isset($response['data']) && is_array($response['data'])) {
            if (! in_array($response['status'] ?? null, [200, 1001, '200', 'success'], true)
                || ! empty($response['error']) || ! empty($response['second_verify'])
                || ! empty($response['data']['error']) || ! empty($response['data']['second_verify'])) {
                return [];
            }
            $response = $response['data'];
        }
        $host = is_array($response['host'] ?? null) ? $response['host'] : $response;
        if ($host === [] || array_is_list($host) || ! empty($response['error']) || ! empty($response['second_verify'])) {
            return [];
        }

        return $host;
    }

    public static function power(mixed $status): array
    {
        return match (is_string($status) ? strtolower(trim($status)) : '') {
            'on', 'running' => ['status' => 'on', 'desc' => '已开机'],
            'off', 'stopped' => ['status' => 'off', 'desc' => '已关机'],
            'fault', 'error' => ['status' => 'fault', 'desc' => '故障'],
            // 原版默认主题只在 operating 时继续轮询；查不到状态时仍返回未知，避免无限刷新。
            'starting', 'stopping', 'rebooting', 'task', 'wait_reboot', 'operating' => ['status' => 'operating', 'desc' => '操作中'],
            default => ['status' => 'pending', 'desc' => '暂未获取电源状态'],
        };
    }

    private static function rescueFlag(array $raw): ?int
    {
        return match ($raw['rescue'] ?? null) {
            1, '1', true => 1,
            0, '0', false => 0,
            default => null,
        };
    }
}
