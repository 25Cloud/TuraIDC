<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Webhook 订阅管理：创建/列出/验证/测试/暂停/撤销/投递查询/人工重试。
 *
 * 订阅归属 user_id + api_key_id；signing_key 只以加密串落库，创建响应返回一次明文。
 * 每把密钥最多 3 个未撤销订阅；暂停/撤销取消所有未完成投递，撤销同时清除签名密钥。
 * 验证只允许 pending 订阅；显式 paused 后不再投递，需撤销后重新创建订阅。
 */
final class OpenWebhookService
{
    /**
     * 事件 => 订阅时要求密钥具备的只读权限域（沿用 main 旧域或新增只读域）。
     * batch.finished 使用新增 batches:read；其余沿用 main 既有读权限，通知事件使用
     * 新增只读 notifications 域。
     */
    public const EVENTS = [
        'batch.finished' => 'batches',
        'invoice.paid' => 'orders',
        'service.created' => 'services',
        'notification.created' => 'notifications',
    ];

    public const HOOKS = 'open_api_webhooks';

    public const DELIVERIES = 'open_api_deliveries';

    private const MAX_LIVE_HOOKS = 3;

    public function __construct(
        private readonly OpenAutomationAccess $access,
        private readonly OpenWebhookTransport $transport,
    ) {}

    /**
     * @return array{list: list<array<string, mixed>>}
     */
    public function events(ApiKey $key): array
    {
        $list = [];
        foreach (self::EVENTS as $event => $scope) {
            $list[] = [
                'event' => $event,
                'scope' => $scope.':read',
                'allowed' => $this->access->allows($key, $scope),
            ];
        }

        return ['list' => $list];
    }

    /**
     * @param  list<string>  $events
     */
    private function requireEvents(ApiKey $key, array $events): void
    {
        foreach ($events as $event) {
            $scope = self::EVENTS[$event] ?? null;
            if ($scope === null || ! $this->access->allows($key, $scope)) {
                throw new BusinessException('缺少订阅事件对应的只读权限', 40300, 403);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(object $row): array
    {
        return [
            'webhook_id' => (int) $row->id,
            'status' => (string) $row->status,
            'host' => parse_url((string) $row->endpoint, PHP_URL_HOST),
            'events' => json_decode((string) $row->events, true, 8, JSON_THROW_ON_ERROR),
            'created_at' => $row->created_at,
            'enabled_at' => $row->enabled_at,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function hooks(ApiKey $key, array $input): array
    {
        return OpenAutomationAccess::page(
            OpenAutomationAccess::owned(self::HOOKS, $key),
            $input,
            $this->summary(...)
        );
    }

    private function find(ApiKey $key, int $id, bool $lock = false): object
    {
        $query = OpenAutomationAccess::owned(self::HOOKS, $key);
        if ($lock) {
            $query->lockForUpdate();
        }

        return OpenAutomationAccess::record($query, $id) ?? OpenAutomationAccess::missing();
    }

    /**
     * @return array<string, mixed>
     */
    public function hook(ApiKey $key, int $id): array
    {
        return $this->summary($this->find($key, $id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(ApiKey $key, array $input): array
    {
        $this->access->reserveIdempotency($key, (string) $input['idempotency_key']);
        $this->requireEvents($key, (array) $input['events']);
        $this->transport->validateEndpoint((string) $input['endpoint']);

        return DB::transaction(function () use ($key, $input): array {
            ApiKey::query()->whereKey((int) $key->id)->lockForUpdate()->firstOrFail();
            $live = OpenAutomationAccess::owned(self::HOOKS, $key)->where('status', '!=', 'revoked');
            if ($live->count() >= self::MAX_LIVE_HOOKS
                || (clone $live)->where('endpoint', (string) $input['endpoint'])->exists()) {
                throw new BusinessException('该地址已登记或当前密钥已达到 3 条订阅上限', 40900, 409);
            }
            $secret = bin2hex(random_bytes(32));
            $id = (int) DB::table(self::HOOKS)->insertGetId([
                'api_key_id' => (int) $key->id,
                'user_id' => (int) $key->user_id,
                'endpoint' => (string) $input['endpoint'],
                'signing_key' => Crypt::encryptString($secret),
                'events' => json_encode(array_values((array) $input['events']), JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 明文签名密钥只在创建响应返回这一次，列表/详情/投递接口永不再返回。
            return $this->hook($key, $id) + ['signing_key' => $secret];
        });
    }

    public static function enqueue(int $webhookId, string $event, ?int $resource = null, ?string $occurred = null): int
    {
        return (int) DB::table(self::DELIVERIES)->insertGetId([
            'webhook_id' => $webhookId,
            'event_id' => (string) Str::uuid(),
            'event' => $event,
            'resource_id' => $resource,
            'occurred_at' => $occurred ?? now(),
            'status' => 'queued',
            'next_attempt_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function control(ApiKey $key, int $webhookId, bool $verify, string $idempotencyKey): array
    {
        $this->access->reserveIdempotency($key, $idempotencyKey);

        return DB::transaction(function () use ($key, $webhookId, $verify): array {
            $row = $this->find($key, $webhookId, true);
            if (($verify && $row->status !== 'pending') || (! $verify && $row->status !== 'active')) {
                throw new BusinessException('当前订阅状态不允许此操作', 40900, 409);
            }
            $events = json_decode((string) $row->events, true, 8, JSON_THROW_ON_ERROR);
            $this->requireEvents($key, (array) $events);
            $event = $verify ? 'webhook.verify' : 'webhook.test';
            $last = DB::table(self::DELIVERIES)->where('webhook_id', $webhookId)->where('event', $event);
            if ((clone $last)->whereIn('status', ['queued', 'sending'])->exists()
                || (clone $last)->where('created_at', '>', now()->subMinute())->exists()) {
                throw new BusinessException('请稍后再发起验证或测试', 40900, 409);
            }

            return [
                'webhook_id' => $webhookId,
                'delivery_id' => self::enqueue($webhookId, $event),
                'status' => 'queued',
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function verify(ApiKey $key, int $webhook, string $idempotencyKey): array
    {
        return $this->control($key, $webhook, true, $idempotencyKey);
    }

    /**
     * @return array<string, mixed>
     */
    public function ping(ApiKey $key, int $webhook, string $idempotencyKey): array
    {
        return $this->control($key, $webhook, false, $idempotencyKey);
    }

    /**
     * @return array<string, mixed>
     */
    private function stop(ApiKey $key, int $id, bool $revoke, string $idempotencyKey): array
    {
        $this->access->reserveIdempotency($key, $idempotencyKey);

        return DB::transaction(function () use ($key, $id, $revoke): array {
            $row = $this->find($key, $id, true);
            if ($row->status === 'revoked') {
                throw new BusinessException('订阅已注销', 40900, 409);
            }
            $changes = [
                'status' => $revoke ? 'revoked' : 'paused',
                'enabled_at' => null,
                'cursors' => null,
                'updated_at' => now(),
            ];
            if ($revoke) {
                $changes['signing_key'] = null;
                $changes['endpoint'] = 'https://'.parse_url((string) $row->endpoint, PHP_URL_HOST);
            }
            DB::table(self::HOOKS)->where('id', $id)->update($changes);
            self::cancelPending($id);

            return ['webhook_id' => $id, 'status' => (string) $changes['status']];
        });
    }

    public static function cancelPending(int $webhookId): void
    {
        DB::table(self::DELIVERIES)
            ->where('webhook_id', $webhookId)
            ->whereIn('status', ['queued', 'sending', 'failed'])
            ->update(['status' => 'cancelled', 'next_attempt_at' => null, 'updated_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function pause(ApiKey $key, int $webhook, string $idempotencyKey): array
    {
        return $this->stop($key, $webhook, false, $idempotencyKey);
    }

    /**
     * @return array<string, mixed>
     */
    public function revoke(ApiKey $key, int $webhook, string $idempotencyKey): array
    {
        return $this->stop($key, $webhook, true, $idempotencyKey);
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(object $row): array
    {
        return [
            'delivery_id' => (int) $row->id,
            'webhook_id' => (int) $row->webhook_id,
            'event_id' => (string) $row->event_id,
            'event' => (string) $row->event,
            'resource_id' => $row->resource_id === null ? null : (int) $row->resource_id,
            'occurred_at' => $row->occurred_at,
            'status' => (string) $row->status,
            'attempts' => (int) $row->attempts,
            'http_status' => $row->http_status === null ? null : (int) $row->http_status,
            'next_attempt_at' => $row->next_attempt_at,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function deliveries(ApiKey $key, int $webhook, array $input): array
    {
        $this->find($key, $webhook);

        return OpenAutomationAccess::page(
            DB::table(self::DELIVERIES)->where('webhook_id', $webhook),
            $input,
            $this->receipt(...)
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function delivery(ApiKey $key, int $webhook, int $delivery): array
    {
        $this->find($key, $webhook);
        $row = OpenAutomationAccess::record(
            DB::table(self::DELIVERIES)->where('webhook_id', $webhook),
            $delivery
        ) ?? OpenAutomationAccess::missing();

        return $this->receipt($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function retry(ApiKey $key, int $webhook, int $delivery, string $idempotencyKey): array
    {
        $this->access->reserveIdempotency($key, $idempotencyKey);

        return DB::transaction(function () use ($key, $webhook, $delivery): array {
            $hook = $this->find($key, $webhook, true);
            $row = OpenAutomationAccess::record(
                DB::table(self::DELIVERIES)->where('webhook_id', $webhook)->lockForUpdate(),
                $delivery
            ) ?? OpenAutomationAccess::missing();
            if ($hook->status !== 'active' || $row->status !== 'failed'
                || ! isset(self::EVENTS[$row->event]) || (int) $row->attempts >= 5) {
                throw new BusinessException('仅可重试有效订阅下未达到上限的失败业务事件', 40900, 409);
            }
            $this->requireEvents($key, [(string) $row->event]);
            DB::table(self::DELIVERIES)->where('id', $delivery)->update([
                'status' => 'queued',
                'next_attempt_at' => now(),
                'updated_at' => now(),
            ]);

            return ['webhook_id' => $webhook, 'delivery_id' => $delivery, 'status' => 'queued'];
        });
    }
}
