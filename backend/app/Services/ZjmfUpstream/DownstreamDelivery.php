<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\ServiceStatus;
use App\Models\Service;
use App\Models\ZjmfUpstreamBinding;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 下游状态通知的持久化投递状态机（写入 zjmf_upstream_bindings.payload 的 _zjmf_delivery）。
 *
 * - event 是派发时生成的单调事件序；每个绑定只保留最新事件，旧事件的重试一律跳过，
 *   避免旧 create/suspend 覆盖更新的 suspend/terminate。
 * - 发送前先把状态落成 retry + next_at，进程中断后仍可由补偿命令接手。
 * - 同一绑定用缓存锁串行，最终状态再在事务里按事件序比较后写入。
 */
final class DownstreamDelivery
{
    public const KEY = '_zjmf_delivery';

    /** 可重试失败的退避秒数；超过轮次后转人工补偿，不无限热循环。 */
    private const BACKOFF = [60, 300, 900];

    public static function eventId(): string
    {
        return sprintf('%020d', (int) (microtime(true) * 1000000)).bin2hex(random_bytes(4));
    }

    /**
     * 登记新事件；已有更新的事件则忽略，同一事件重复登记不重置重试状态。
     */
    public function register(Service $service, int $bindingId, string $type, string $event): void
    {
        $current = Service::query()->where('user_id', (int) $service->user_id)->find($service->id);
        if (! $current instanceof Service) {
            return;
        }

        $binding = ZjmfUpstreamBinding::query()
            ->where('service_id', (int) $current->id)
            ->where('user_id', (int) $current->user_id)
            ->find($bindingId);
        if (! $binding instanceof ZjmfUpstreamBinding) {
            return;
        }

        $identity = $this->identity($binding);
        DB::transaction(function () use ($binding, $current, $type, $event, $identity): void {
            $row = ZjmfUpstreamBinding::query()->lockForUpdate()->find($binding->id);
            if (! $row instanceof ZjmfUpstreamBinding || $this->identity($row) !== $identity) {
                return;
            }

            $rawPayload = $row->getAttribute('payload');
            $payload = is_array($rawPayload) ? $rawPayload : [];
            $state = is_array($payload[self::KEY] ?? null) ? $payload[self::KEY] : [];
            $last = (string) ($state['event'] ?? '');
            if ($last !== '' && strcmp($event, $last) <= 0) {
                return;
            }

            $record = [
                'event' => $event,
                'type' => $type,
                'status' => 'retry',
                'attempts' => 0,
                'next_at' => now()->getTimestamp(),
                'reason' => '',
                'target' => $identity,
                'snapshot' => $this->snapshot($current),
            ];

            $payload[self::KEY] = $this->mergeState($state, $record);
            $row->setAttribute('payload', $payload);
            $row->save();
        });
    }

    /**
     * 尝试投递指定事件；只有仍是最新且处于可重试状态的绑定才会真正出网。
     *
     * @param  Closure(Service, ZjmfUpstreamBinding, string): array{ok: bool, http_status: int, body: array<string, mixed>, retryable?: bool}  $send
     * @return array{attempted: bool, delivered: bool, status: string, retry_after: int|null}
     */
    public function attempt(
        Service $service,
        int $bindingId,
        string $type,
        string $event,
        bool $manual,
        Closure $send,
    ): array {
        /** @var array{attempted: bool, delivered: bool, status: string, retry_after: int|null} $result */
        $result = Cache::lock($this->lockName($bindingId), 60)->block(30, function () use ($service, $bindingId, $type, $event, $manual, $send): array {
            $current = Service::query()->where('user_id', (int) $service->user_id)->find($service->id);
            if (! $current instanceof Service) {
                return $this->noAttempt('missing_service');
            }

            $binding = ZjmfUpstreamBinding::query()
                ->where('service_id', (int) $current->id)
                ->where('user_id', (int) $current->user_id)
                ->find($bindingId);
            if (! $binding instanceof ZjmfUpstreamBinding) {
                return $this->noAttempt('missing_binding');
            }

            $rawPayload = $binding->getAttribute('payload');
            $payload = is_array($rawPayload) ? $rawPayload : [];
            $state = is_array($payload[self::KEY] ?? null) ? $payload[self::KEY] : [];
            $last = (string) ($state['event'] ?? '');
            if ($last === '' || strcmp($event, $last) !== 0) {
                return $this->noAttempt($last !== '' && strcmp($event, $last) < 0 ? 'stale' : 'unregistered');
            }
            if ((string) ($state['type'] ?? '') !== $type) {
                return $this->noAttempt('type_mismatch');
            }

            $status = (string) ($state['status'] ?? '');
            if (in_array($status, ['delivered', 'skipped'], true)) {
                return $this->noAttempt($status);
            }

            $now = now()->getTimestamp();
            if (! $manual) {
                if ($status !== 'retry') {
                    return $this->noAttempt($status);
                }
                $nextAt = (int) ($state['next_at'] ?? 0);
                if ($nextAt > $now) {
                    return [
                        'attempted' => false,
                        'delivered' => false,
                        'status' => 'retry',
                        'retry_after' => max(1, $nextAt - $now),
                    ];
                }
            } elseif (! in_array($status, ['retry', 'manual'], true)) {
                return $this->noAttempt($status);
            }

            $identity = $this->identity($binding);
            $snapshot = $this->snapshot($current);
            if (
                (string) ($state['target'] ?? '') !== $identity
                || ($state['snapshot'] ?? null) !== $snapshot
                || ! $this->matches($binding, $type, (int) $current->status)
                || ! $this->targetComplete($binding)
            ) {
                $record = [
                    'event' => $event,
                    'type' => $type,
                    'status' => 'skipped',
                    'attempts' => (int) ($state['attempts'] ?? 0),
                    'next_at' => null,
                    'reason' => '主机状态、到期时间或绑定已变化，或目标不完整',
                    'target' => $identity,
                    'snapshot' => $snapshot,
                    'v10_create_recheck' => false,
                ];
                $this->save($binding, $record);

                return $this->noAttempt('skipped');
            }

            // 先登记再发出：进程中断后记录仍是 retry + next_at，可由队列或补偿命令接手。
            $record = [
                'event' => $event,
                'type' => $type,
                'status' => 'retry',
                'attempts' => (int) ($state['attempts'] ?? 0) + 1,
                'next_at' => null,
                'reason' => '',
                'target' => $identity,
                'snapshot' => $snapshot,
                'v10_create_recheck' => (string) ($state['event'] ?? '') === $event && ! empty($state['v10_create_recheck']),
            ];
            $record = $this->failure($record, '未收到下游确认', true);
            if (! $this->save($binding, $record)) {
                return $this->noAttempt('conflict');
            }

            try {
                $sent = $send($current, $binding, $type);
                if ($sent['ok']) {
                    $record['status'] = 'delivered';
                    $record['next_at'] = null;
                    $record['reason'] = '';
                } else {
                    $http = (int) $sent['http_status'];
                    $body = $sent['body'];
                    $code = (int) ($body['status'] ?? 0);
                    $rawMessage = is_string($body['msg'] ?? null) ? $body['msg'] : '下游未受理';
                    $message = $rawMessage;
                    $message = $this->maskToken($message, (string) $binding->downstream_token);
                    $reason = sprintf('HTTP %d，业务码 %d，%s', $http, $code, $message);
                    $temporary = array_key_exists('retryable', $sent)
                        ? (bool) $sent['retryable']
                        : $this->isTemporary($http, $code);
                    // 财务选择 V10 的接收端可能已把主机置为 Active、再因旧状态返回业务码 400「更新失败」。
                    // 只允许同一条创建通知在退避内再确认一次，仍必须收到明确成功才算送达。
                    if (! $record['v10_create_recheck'] && $http === 200 && $code === 400
                        && $type === ZjmfDownstreamPushService::TYPE_CREATE
                        && $binding->isFinanceUsingV10() && $rawMessage === '更新失败') {
                        $record['v10_create_recheck'] = true;
                        $temporary = true;
                    }
                    $record = $this->failure($record, $reason, $temporary);
                }
            } catch (Throwable $exception) {
                $record = $this->failure(
                    $record,
                    $this->maskToken($exception->getMessage(), (string) $binding->downstream_token),
                    false
                );
                Log::warning('[zjmf-upstream] 下游状态投递异常', [
                    'binding_id' => $bindingId,
                    'event' => $event,
                    'type' => $type,
                    'message' => $this->maskToken($exception->getMessage(), (string) $binding->downstream_token),
                ]);
            }

            $saved = $this->save($binding, $record);

            return [
                'attempted' => true,
                'delivered' => $saved && $record['status'] === 'delivered',
                'status' => $record['status'],
                'retry_after' => $saved && $record['status'] === 'retry' && $record['next_at'] !== null
                    ? max(1, (int) $record['next_at'] - now()->getTimestamp())
                    : null,
            ];
        });

        return $result;
    }

    /**
     * 查询该事件仍待自动重试的绑定，返回下一次到期的剩余秒数（没有则 null）。
     */
    public function pendingRetryDelay(Service $service, string $event, ?int $bindingId = null): ?int
    {
        $bindings = ZjmfUpstreamBinding::query()
            ->where('service_id', (int) $service->id)
            ->where('user_id', (int) $service->user_id)
            ->where('downstream_url', '!=', '')
            ->when($bindingId !== null, fn ($query) => $query->whereKey($bindingId))
            ->get();

        $delay = null;
        $now = now()->getTimestamp();
        foreach ($bindings as $binding) {
            $rawPayload = $binding->getAttribute('payload');
            $payload = is_array($rawPayload) ? $rawPayload : [];
            $state = is_array($payload[self::KEY] ?? null) ? $payload[self::KEY] : [];
            if ((string) ($state['event'] ?? '') !== $event || (string) ($state['status'] ?? '') !== 'retry') {
                continue;
            }

            $remaining = max(1, (int) ($state['next_at'] ?? 0) - $now);
            $delay = $delay === null ? $remaining : min($delay, $remaining);
        }

        return $delay;
    }

    /**
     * 在投递锁内合并绑定字段与 payload 的购物车数据，保留投递状态等未知键。
     *
     * 结算等旁路写入不能整列覆盖 payload：_zjmf_delivery 可能正等待重试或已记录
     * 最新已送达事件。这里始终以锁内重新读取的行为准，且保留旧值优先于入参，
     * 避免旧实例/恶意 cart_data 把待重试状态擦掉或伪造。
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $payload
     */
    public function mergeBindingPayload(int $bindingId, array $attributes, array $payload): bool
    {
        return Cache::lock($this->lockName($bindingId), 60)->block(30, function () use ($bindingId, $attributes, $payload): bool {
            return DB::transaction(function () use ($bindingId, $attributes, $payload): bool {
                $row = ZjmfUpstreamBinding::query()->lockForUpdate()->find($bindingId);
                if (! $row instanceof ZjmfUpstreamBinding) {
                    return false;
                }

                $rawPayload = $row->getAttribute('payload');
                $current = is_array($rawPayload) ? $rawPayload : [];
                $incoming = $payload;
                unset($incoming[self::KEY]);

                $merged = array_replace($current, $incoming);
                if (array_key_exists(self::KEY, $current)) {
                    $merged[self::KEY] = $current[self::KEY];
                }

                $row->setAttribute('payload', $merged);
                foreach ($attributes as $key => $value) {
                    $row->setAttribute((string) $key, $value);
                }

                return (bool) $row->save();
            });
        });
    }

    /**
     * @return array{attempted: bool, delivered: bool, status: string, retry_after: null}
     */
    private function noAttempt(string $status): array
    {
        return [
            'attempted' => false,
            'delivered' => false,
            'status' => $status,
            'retry_after' => null,
        ];
    }

    private function lockName(int $bindingId): string
    {
        return "zjmf:delivery:{$bindingId}";
    }

    private function identity(ZjmfUpstreamBinding $binding): string
    {
        $identity = [
            (int) $binding->id,
            (int) $binding->user_id,
            (int) ($binding->service_id ?? 0),
            (string) $binding->downstream_url,
            (int) $binding->downstream_id,
            (string) $binding->downstream_token,
        ];
        if ($binding->isFinanceUsingV10()) {
            $identity[] = 'v10';
            $identity[] = $binding->payload['downstream_client_id'] ?? null;
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<int, mixed>
     */
    private function snapshot(Service $service): array
    {
        $expiresAt = $service->getAttribute('expires_at');

        return [
            (int) $service->status,
            (string) ($service->suspended_reason ?? ''),
            $expiresAt instanceof \DateTimeInterface ? $expiresAt->getTimestamp() : $expiresAt,
        ];
    }

    private function targetComplete(ZjmfUpstreamBinding $binding): bool
    {
        return rtrim(trim((string) $binding->downstream_url), '/') !== ''
            && (int) $binding->downstream_id > 0;
    }

    private function matches(ZjmfUpstreamBinding $binding, string $type, int $status): bool
    {
        if ($binding->isFinanceUsingV10()) {
            // 财务选择 V10：开通必须等主控确认 Active（create + Pending 会被记作开通失败）；
            // 管理员回收成功后的终止通知允许 CANCELLED。其他状态事件仍不向该方向发送。
            $clientId = $binding->payload['downstream_client_id'] ?? null;
            if (! is_int($clientId) || $clientId <= 0) {
                return false;
            }

            return match ($type) {
                ZjmfDownstreamPushService::TYPE_CREATE => $status === ServiceStatus::ACTIVE,
                ZjmfDownstreamPushService::TYPE_TERMINATE => $status === ServiceStatus::CANCELLED,
                default => false,
            };
        }

        return match ($type) {
            ZjmfDownstreamPushService::TYPE_CREATE => $status !== ServiceStatus::CANCELLED,
            ZjmfDownstreamPushService::TYPE_SUSPEND => in_array($status, [ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true),
            ZjmfDownstreamPushService::TYPE_UNSUSPEND => $status === ServiceStatus::ACTIVE,
            ZjmfDownstreamPushService::TYPE_TERMINATE => $status === ServiceStatus::CANCELLED,
            ZjmfDownstreamPushService::TYPE_RENEW => ! in_array($status, [ServiceStatus::PENDING, ServiceStatus::CANCELLED], true),
            '' => true,
            default => false,
        };
    }

    private function isTemporary(int $httpStatus, int $businessStatus): bool
    {
        if ($this->temporaryCode($httpStatus)) {
            return true;
        }

        return $httpStatus === 200 && $this->temporaryCode($businessStatus);
    }

    private function temporaryCode(int $code): bool
    {
        return in_array($code, [0, 408, 425, 429], true) || ($code >= 500 && $code < 600);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function failure(array $record, string $reason, bool $temporary): array
    {
        $delay = $temporary ? (self::BACKOFF[$record['attempts'] - 1] ?? null) : null;
        $record['status'] = $delay !== null ? 'retry' : 'manual';
        $record['next_at'] = $delay !== null ? now()->getTimestamp() + $delay : null;
        $record['reason'] = mb_substr($reason, 0, 500);

        return $record;
    }

    /**
     * 事务内按事件序写入，旧事件或目标/归属已变化的保存一律作废。
     *
     * @param  array<string, mixed>  $record
     */
    private function save(ZjmfUpstreamBinding $binding, array $record): bool
    {
        return DB::transaction(function () use ($binding, $record): bool {
            $row = ZjmfUpstreamBinding::query()->lockForUpdate()->find($binding->id);
            if (! $row instanceof ZjmfUpstreamBinding || $this->identity($row) !== (string) ($record['target'] ?? '')) {
                return false;
            }

            $rawPayload = $row->getAttribute('payload');
            $payload = is_array($rawPayload) ? $rawPayload : [];
            $state = is_array($payload[self::KEY] ?? null) ? $payload[self::KEY] : [];
            $currentEvent = (string) ($state['event'] ?? '');
            $recordEvent = (string) ($record['event'] ?? '');
            if ($currentEvent !== '' && strcmp($recordEvent, $currentEvent) < 0) {
                return false;
            }
            if (
                $currentEvent === $recordEvent
                && (string) ($state['status'] ?? '') === 'delivered'
                && (string) ($record['status'] ?? '') !== 'delivered'
            ) {
                return false;
            }

            $payload[self::KEY] = $this->mergeState($state, $record);
            $row->setAttribute('payload', $payload);

            return (bool) $row->save();
        });
    }

    /**
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function mergeState(array $previous, array $record): array
    {
        $deliveredEvent = is_string($previous['delivered_event'] ?? null) ? $previous['delivered_event'] : null;
        $deliveredType = is_string($previous['delivered_type'] ?? null) ? $previous['delivered_type'] : null;
        $deliveredAt = is_int($previous['delivered_at'] ?? null) ? $previous['delivered_at'] : null;
        $recordEvent = (string) ($record['event'] ?? '');
        if (
            (string) ($record['status'] ?? '') === 'delivered'
            && ($deliveredEvent === null || strcmp($recordEvent, $deliveredEvent) >= 0)
        ) {
            $deliveredEvent = $recordEvent;
            $deliveredType = (string) ($record['type'] ?? '');
            $deliveredAt = now()->getTimestamp();
        }

        $snapshot = $record['snapshot'] ?? [];

        return [
            'event' => $recordEvent,
            'type' => (string) ($record['type'] ?? ''),
            'status' => (string) ($record['status'] ?? ''),
            'attempts' => (int) ($record['attempts'] ?? 0),
            'next_at' => isset($record['next_at']) ? (int) $record['next_at'] : null,
            'reason' => (string) ($record['reason'] ?? ''),
            'target' => (string) ($record['target'] ?? ''),
            'snapshot' => is_array($snapshot) ? array_values($snapshot) : [],
            'v10_create_recheck' => (bool) ($record['v10_create_recheck'] ?? false),
            'delivered_event' => $deliveredEvent,
            'delivered_type' => $deliveredType,
            'delivered_at' => $deliveredAt,
        ];
    }

    private function maskToken(string $message, string $token): string
    {
        $token = trim($token);
        if ($token === '') {
            return $message;
        }

        return str_replace($token, '[redacted]', $message);
    }
}
