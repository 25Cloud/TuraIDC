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
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * 本地代理运行状态与原单开通确认适配器。运行快照只缓存原版需要的最小字段；
 * 电源过渡态按动作代次和主控稳定态核销，旧轮询结果不得覆盖新动作。
 */
final class LocalProxyRuntime
{
    private const SNAPSHOT_SECONDS = 5;

    private const POLL_SECONDS = 90;

    private const RESCUE_RECHECK_WINDOW = 10;

    private const RESCUE_RECHECK_DELAYS = [1, 2, 3];

    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly ServiceDetailService $console,
        private readonly PluginBindingResolver $bindings,
    ) {}

    private static function scope(Service $service, array $target): string
    {
        return hash('sha256', serialize([$service->user_id, $service->order_id, $service->product_id, $target]));
    }

    public static function invalidate(int $serviceId): void
    {
        self::recordAction($serviceId, []);
    }

    public static function trackPasswordReset(Service $service, array $target, ?string $requestId = null): void
    {
        self::recordAction((int) $service->id, [
            'scope' => self::scope($service, $target),
            'reset' => true,
            'check' => $requestId,
            'was_on' => ($service->provision_data['runtime_status'] ?? null) === 'on',
        ]);
    }

    public static function trackRescue(Service $service, array $target, bool $exit): void
    {
        self::recordAction((int) $service->id, [
            'scope' => self::scope($service, $target),
            'rescue' => $exit ? 0 : 1,
        ]);
    }

    private static function recordAction(int $serviceId, array $action): void
    {
        // 已受理的指令不可因缓存失败误报为未提交。旧请求即使稍后写回，也只影响旧版本。
        try {
            Cache::put(self::revisionKey($serviceId), [
                'nonce' => bin2hex(random_bytes(8)), 'at' => now()->timestamp,
            ] + $action, 120);
        } catch (Throwable $error) {
            Log::warning('财务本地代理运行状态缓存刷新失败', ['service_id' => $serviceId, 'exception' => $error::class]);
        }
    }

    private static function revisionKey(int $serviceId): string
    {
        return "zjmf:local:{$serviceId}:revision";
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

    public function snapshot(Service $service, bool $remoteInfo = false): array
    {
        return $this->readSnapshot($service, remoteInfo: $remoteInfo);
    }

    public function powerStatus(Service $service): array
    {
        $snapshot = $this->readSnapshot($service, $this->pendingPower($service), polling: true);

        return $snapshot['power'] ?? self::power(null);
    }

    public function reconcilePendingPower(Service $service): void
    {
        $pending = $this->pendingPower($service);
        if ($pending !== null) {
            $this->readSnapshot($service, $pending, fresh: true);
        }
    }

    private function readSnapshot(
        Service $service,
        ?array $pending = null,
        bool $fresh = false,
        bool $polling = false,
        bool $remoteInfo = false,
    ): array {
        $key = $remoteInfo ? 'remote_info' : ($pending === null ? 'host' : 'power');

        return $this->read($service, $key, self::SNAPSHOT_SECONDS, function (
            object $runtime, $supplier, $hostId, $jwt, array $target, mixed $revision
        ) use ($service, $pending, $remoteInfo): array {
            // 刚提交重启时，首轮 on 可能仍是指令执行前的状态。至少等一个 Snapshot 周期后再采信。
            $earlyReboot = ($pending['status'] ?? null) === 'rebooting'
                && $pending['requestedAt'] > now()->subSeconds(self::SNAPSHOT_SECONDS)->toDateTimeString();
            $action = is_array($revision) && ($revision['scope'] ?? null) === self::scope($service, $target) ? $revision : [];
            $age = now()->timestamp - ($action['at'] ?? 0);
            $reset = isset($action['reset']) && $age < self::POLL_SECONDS;
            $recentPower = $pending !== null
                && $pending['requestedAt'] > now()->subSeconds(self::POLL_SECONDS)->toDateTimeString();
            $read = fn () => $this->verifiedHost($runtime->getHostDetail($supplier, (int) $hostId, $jwt), (int) $hostId);
            $raw = $read();
            $rescue = self::rescueFlag($raw);
            if ($remoteInfo && isset($action['rescue']) && $rescue !== null && $rescue !== $action['rescue']) {
                $rescue = $this->recheckRescue((int) $service->id, $action, $rescue, $read);
            }
            $power = self::power($raw['status'] ?? '');
            if ($pending !== null && in_array($power['status'], ['on', 'off'], true)) {
                $stable = false;
                if (! $earlyReboot && $power['status'] === $pending['expected']) {
                    try {
                        $stable = $this->persistStablePower($service, $pending, $target, $revision, $power);
                    } catch (Throwable) {
                        // 查询期间改绑或权限变化时不能核销待确认动作，也不能把旧稳定态返回给原版。
                        $stable = false;
                    }
                }
                if ($earlyReboot || $power['status'] !== $pending['expected'] || ! $stable) {
                    // 指令可能还没开始，或查询途中绑定/动作已变。不要让原版停止轮询。
                    $power = self::power($recentPower ? 'operating' : null);
                }
            } elseif ($reset && $pending === null && in_array($power['status'], ['on', 'off'], true)
                && ($age < self::SNAPSHOT_SECONDS || ($age < 30 && ($action['was_on'] ?? false) && $power['status'] === 'off')
                    || (isset($action['check']) && LocalProxySystemService::awaitingPassword((int) $service->id, (string) $action['check'])))) {
                $power = self::power('operating');
            }

            return [
                'power' => $power,
                'private_ip' => $this->privateIp($raw),
                'rescue' => $rescue,
            ];
        }, fresh: $fresh, polling: $polling);
    }

    private function recheckRescue(int $id, array $action, int $confirmed, callable $read): int
    {
        $deadline = ($action['at'] ?? 0) + self::RESCUE_RECHECK_WINDOW;
        foreach (self::RESCUE_RECHECK_DELAYS as $delay) {
            if (now()->timestamp + $delay >= $deadline || Cache::get(self::revisionKey($id)) !== $action) {
                break;
            }
            Sleep::for($delay)->seconds();
            if (now()->timestamp >= $deadline || Cache::get(self::revisionKey($id)) !== $action) {
                break;
            }
            try {
                $flag = self::rescueFlag($read());
            } catch (Throwable $error) {
                Log::info('财务本地代理救援复查未确认', ['service_id' => $id, 'exception' => $error::class]);
                break;
            }
            if ($flag === null) {
                break;
            }
            if ($flag === $action['rescue'] && Cache::get(self::revisionKey($id)) === $action) {
                return $flag;
            }
        }

        return $confirmed;
    }

    /** 保持 5 秒快照缓存；电源过渡态由调用方传入 pending 并轮询核销。 */
    private function pendingPower(Service $service): ?array
    {
        $state = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $action = $state['last_power_action'] ?? null;
        $requestedAt = $state['last_power_action_requested_at'] ?? null;
        [$status, $expected] = match ($action) {
            'on' => ['starting', 'on'],
            'off', 'hard_off' => ['stopping', 'off'],
            'reboot', 'hard_reboot' => ['rebooting', 'on'],
            default => [null, null],
        };
        if ($status === null || ($state['runtime_status'] ?? null) !== $status
            || ! is_string($requestedAt) || trim($requestedAt) === '') {
            return null;
        }

        return compact('action', 'requestedAt', 'status', 'expected');
    }

    private function persistStablePower(Service $service, array $pending, array $target, mixed $revision, array $power): bool
    {
        $id = (int) $service->id;
        // 与控制台电源/重装共用动作锁，但不在取主控详情时占用它。
        $lock = Cache::lock("lock:service:console-action:{$id}", 120);
        if (! $lock->get()) {
            return false;
        }

        try {
            return DB::transaction(function () use ($id, $service, $pending, $target, $revision, $power): bool {
                $current = Service::query()->lockForUpdate()->find($id);
                if (! $current instanceof Service || $current->user_id !== $service->user_id
                    || $current->order_id !== $service->order_id || $current->product_id !== $service->product_id
                    || $this->pendingPower($current) !== $pending
                    || $this->access->controllerTarget($current) !== $target
                    || Cache::get(self::revisionKey($id)) !== $revision) {
                    return false;
                }
                $this->bindings->forgetService($id);
                $provision = is_array($current->provision_data ?? null) ? $current->provision_data : [];
                $provision['runtime_status'] = $power['status'];
                $provision['runtime_description'] = $power['desc'];
                $current->forceFill(['provision_data' => $provision])->save();
                app(ServiceUpstreamBindingWriter::class)->syncServiceState($current, null, $provision);
                $this->bindings->forgetService($id);

                return true;
            });
        } finally {
            $lock->release();
        }
    }

    public function usage(Service $service): array
    {
        $empty = ['cpu_usage' => '-', 'memory_usage' => -1];
        if ($this->snapshot($service) === []) {
            return $empty;
        }
        $metrics = $this->read($service, 'usage', 30, function ($runtime, $supplier, $hostId): array {
            $end = now()->getTimestampMs();
            $start = $end - 600_000;
            $metrics = [];
            if (! is_callable([$runtime, 'getHostStatistics'])) {
                return $metrics;
            }
            foreach (['cpu', 'memory'] as $type) {
                $rows = $runtime->getHostStatistics($supplier, $hostId, $type, $start, $end);
                $latest = collect($rows)->whereBetween('time', [intdiv($start, 1000), intdiv($end, 1000)])->sortByDesc('time')->first();
                if (! is_array($latest)) {
                    continue;
                }
                $value = $latest['value'] ?? -1;
                if ($type === 'cpu' && $value >= 0 && $value <= 100) {
                    $metrics['cpu_usage'] = round($value, 2);
                }
                $used = $latest['value2'] ?? -1;
                if ($type === 'memory' && $value > 0 && $used >= 0 && $used <= $value) {
                    $metrics['memory_usage'] = round(100 * $used / $value, 2);
                }
            }

            return $metrics;
        });

        return $metrics + $empty;
    }

    /** 资源列表会写入财务本地表。失败不得缓存为空列表，返回前再次确认请求期间没有改绑。 */
    public function resource(Service $service, string $key, callable $callback): array
    {
        $target = $this->access->controllerTarget($service);
        $data = $this->read($service, 'resource:'.$key, 10, function ($runtime, $supplier, $hostId, $jwt) use ($callback): array {
            return $callback($runtime, $supplier, $hostId, $jwt);
        });
        if ($data === []) {
            throw new BusinessException('主控未确认资源数据，请稍后重试');
        }
        $this->bindings->forgetService((int) $service->id);
        $current = $this->access->revalidate($service);
        if ($this->access->controllerTarget($current) !== $target) {
            throw new BusinessException('实例绑定已变化，请刷新后重试');
        }

        return $data;
    }

    private function read(
        Service $service,
        string $key,
        int $ttl,
        callable $callback,
        bool $fresh = false,
        bool $polling = false,
    ): array {
        $target = null;
        try {
            $target = $this->access->controllerTarget($service);
            $revision = Cache::get(self::revisionKey((int) $service->id));
            $hash = hash('sha256', serialize([
                $target, $service->order_id, $service->user_id, $service->updated_at?->format('U.u'),
                $service->provision_data['last_power_action_requested_at'] ?? null,
                $service->provision_data['last_power_action'] ?? null,
                $service->provision_data['runtime_status'] ?? null,
                $revision,
            ]));
            $cacheKey = "zjmf:local:{$service->id}:{$key}:{$hash}";
            $cached = $fresh ? null : Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
            $fetch = function () use ($service, $target, $revision, $callback): array {
                [$runtime, $supplier, $hostId, $jwt] = $this->console->resolveUpstreamContext($service);
                if ((int) $supplier->id !== $target['supplier_id'] || (string) $hostId !== $target['host_id']) {
                    throw new BusinessException('实例绑定已变化');
                }

                return $callback($runtime, $supplier, $hostId, $jwt, $target, $revision);
            };

            // 原版并行请求详情、状态和用量。拿锁后重查缓存，避免并发多次向主控取相同的详情。
            return Cache::lock($cacheKey.':lock', 30)->block(4, fn () => $fresh ? $fetch() : Cache::remember($cacheKey, $ttl, $fetch));
        } catch (Throwable $error) {
            Log::info('财务本地代理暂未取得运行数据', ['service_id' => $service->id, 'type' => $key, 'exception' => $error::class]);

            $connectionFailed = (get_object_vars($error)['connectionFailed'] ?? false) === true;
            if ($polling && isset($target) && ($error instanceof LockTimeoutException || $connectionFailed)) {
                $pending = $this->pendingPower($service);
                if ($pending !== null && $pending['requestedAt'] > now()->subSeconds(self::POLL_SECONDS)->toDateTimeString()) {
                    return ['power' => self::power('operating')];
                }
            }

            return [];
        }
    }

    private function privateIp(array $raw): string
    {
        if (($raw['network_type'] ?? '') !== 'vpc') {
            return '';
        }
        foreach ((array) ($raw['network'] ?? []) as $nic) {
            if ((int) ($nic['vpc'] ?? 0) <= 0) {
                continue;
            }
            foreach ((array) ($nic['ipaddress'] ?? []) as $address) {
                $ip = $address['ipaddress'] ?? '';
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    && IpUtils::checkIp($ip, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'])) {
                    return $ip;
                }
            }
        }

        return '';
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
