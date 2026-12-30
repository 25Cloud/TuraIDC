<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Constants\InvoiceStatus;
use App\Models\ApiKey;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\UserNotification;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Webhook 事件采集与投递。
 *
 * 采用定时轮询现有模型/表的最小事件源（不改核心业务钩子）：
 *   batch.finished       → open_api_batches.finished_at（按订阅所属 key）
 *   invoice.paid         → invoices.status=paid 的 paid_at
 *   service.created      → services.created_at
 *   notification.created → user_notifications.created_at
 * 只投递事件标识与资源编号/时间，不携带通知正文、账单明细或服务敏感快照。
 *
 * 投递语义：同一订阅/事件/资源唯一去重；封存 event_id 跨重试不变；自动重试仅对
 * 业务事件最多 3 次（1/5 分钟退避），人工 retry 允许累计到 5 次；超时/异常保留
 * unknown 语义不自动重放；暂停/撤销/撤权后 queued 立即取消。
 */
final class OpenWebhookDispatcher
{
    /**
     * claim 完成（delivery 已置 sending）之后、出站前触发的内部生命周期事件。
     * payload 只含 hook_id/delivery_id/attempts，供观测与并发测试注入暂停/撤销。
     */
    public const BEFORE_SEND_EVENT = 'open-api.webhook.before-send';

    private const HOOKS = OpenWebhookService::HOOKS;

    private const DELIVERIES = OpenWebhookService::DELIVERIES;

    public function __construct(
        private readonly OpenAutomationAccess $access,
        private readonly OpenWebhookTransport $transport,
    ) {}

    /**
     * @return array{0: Builder, 1: string}
     */
    private function source(object $hook, string $event): array
    {
        [$query, $time] = match ($event) {
            'batch.finished' => [DB::table('open_api_batches')->where('api_key_id', (int) $hook->api_key_id), 'finished_at'],
            'invoice.paid' => [Invoice::query()->where('status', InvoiceStatus::PAID)->toBase(), 'paid_at'],
            'service.created' => [Service::query()->toBase(), 'created_at'],
            'notification.created' => [UserNotification::query()->toBase(), 'created_at'],
            default => throw new \InvalidArgumentException('未知订阅事件'),
        };

        return [$query->where('user_id', (int) $hook->user_id), $time];
    }

    private function enabledKey(object $hook): ?ApiKey
    {
        $key = $this->access->current($hook, 'webhook_manage', 'write');
        if (! $key) {
            return null;
        }
        $events = json_decode((string) $hook->events, true, 8, JSON_THROW_ON_ERROR);
        foreach ($events as $event) {
            $scope = is_string($event) ? (OpenWebhookService::EVENTS[$event] ?? null) : null;
            if ($scope === null || ! $this->access->allows($key, $scope)) {
                return null;
            }
        }

        return $key;
    }

    private function suspend(int $id): void
    {
        DB::table(self::HOOKS)->where('id', $id)->where('status', '!=', 'revoked')->update([
            'status' => 'paused',
            'enabled_at' => null,
            'cursors' => null,
            'updated_at' => now(),
        ]);
        OpenWebhookService::cancelPending($id);
    }

    /**
     * 扫描所有 active 订阅的新事件；游标保留 2 分钟重叠窗口接收晚提交事务，
     * 投递唯一索引 + 同订阅/事件/资源查重确保不重复入队。
     */
    public function collect(): void
    {
        $ids = DB::table(self::HOOKS)
            ->where('status', 'active')
            ->orderBy('checked_at')
            ->orderBy('id')
            ->limit(50)
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id): void {
                $hook = OpenAutomationAccess::record(
                    DB::table(self::HOOKS)->where('status', 'active')->lockForUpdate(),
                    (int) $id
                );
                if (! $hook) {
                    return;
                }
                if (! $this->enabledKey($hook)) {
                    $this->suspend((int) $id);

                    return;
                }
                $cursors = json_decode((string) ($hook->cursors ?? '{}'), true, 8, JSON_THROW_ON_ERROR);
                $until = now()->toDateTimeString();
                foreach (json_decode((string) $hook->events, true, 8, JSON_THROW_ON_ERROR) as $event) {
                    [$query, $time] = $this->source($hook, (string) $event);
                    $table = $query->from;
                    $rows = $query
                        ->where($time, '>', $hook->enabled_at)
                        ->where($time, '>=', $cursors[$event] ?? $hook->enabled_at)
                        ->where($time, '<=', $until)
                        ->whereNotExists(fn ($sub) => $sub->selectRaw('1')
                            ->from(self::DELIVERIES.' as sent')
                            ->where('sent.webhook_id', (int) $id)
                            ->where('sent.event', (string) $event)
                            ->whereColumn('sent.resource_id', $table.'.id'))
                        ->orderBy($time)
                        ->orderBy('id')
                        ->limit(50)
                        ->get(['id', $time]);
                    foreach ($rows as $row) {
                        OpenWebhookService::enqueue(
                            (int) $id,
                            (string) $event,
                            (int) $row->id,
                            (string) $row->{$time}
                        );
                    }
                    if ($rows->count() < 50) {
                        $cursors[$event] = now()->subMinutes(2)->toDateTimeString();
                    }
                }
                DB::table(self::HOOKS)->where('id', (int) $id)->update([
                    'checked_at' => now(),
                    'cursors' => json_encode($cursors, JSON_THROW_ON_ERROR),
                ]);
            });
        }
    }

    /**
     * @return array{0: object, 1: object, 2: bool}|null
     */
    private function claim(object $candidate): ?array
    {
        return DB::transaction(function () use ($candidate): ?array {
            $hook = OpenAutomationAccess::record(
                DB::table(self::HOOKS)->lockForUpdate(),
                (int) $candidate->webhook_id
            );
            $row = OpenAutomationAccess::record(
                DB::table(self::DELIVERIES)
                    ->where('status', 'queued')
                    ->where('next_attempt_at', '<=', now())
                    ->lockForUpdate(),
                (int) $candidate->id
            );
            if (! $row || ! $hook) {
                return null;
            }
            $verify = $row->event === 'webhook.verify';
            $valid = $verify ? $hook->status === 'pending' : $hook->status === 'active';
            if (! $this->enabledKey($hook)) {
                $this->suspend((int) $hook->id);

                return null;
            }
            if ($valid && $row->resource_id !== null) {
                [$query, $time] = $this->source($hook, (string) $row->event);
                $valid = $query->where('id', (int) $row->resource_id)
                    ->where($time, $row->occurred_at)
                    ->exists();
            }
            if (! $valid || (int) $row->attempts >= 5) {
                DB::table(self::DELIVERIES)->where('id', (int) $row->id)->update([
                    'status' => 'cancelled',
                    'next_attempt_at' => null,
                    'updated_at' => now(),
                ]);

                return null;
            }
            $row->attempts = (int) $row->attempts + 1;
            DB::table(self::DELIVERIES)->where('id', (int) $row->id)->update([
                'status' => 'sending',
                'attempts' => $row->attempts,
                'next_attempt_at' => null,
                'updated_at' => now(),
            ]);

            return [$hook, $row, $verify];
        });
    }

    private function dispatch(object $candidate): void
    {
        $claim = $this->claim($candidate);
        if (! $claim) {
            return;
        }
        [$hook, $row, $verify] = $claim;
        Event::dispatch(self::BEFORE_SEND_EVENT, [
            'hook_id' => (int) $row->webhook_id,
            'delivery_id' => (int) $row->id,
            'attempts' => (int) $row->attempts,
        ]);

        // 出站前再次读取并锁住当前订阅/投递：若并发 pause/revoke/撤权已改变状态，
        // 不调用 transport，且把仍处 sending 的投递确定性置 cancelled（不自动重排）。
        $preflight = $this->preflight($row);
        if ($preflight === null) {
            return;
        }
        [$hook, $row] = $preflight;
        $body = json_encode([
            'event_id' => $row->event_id,
            'event' => $row->event,
            'webhook_id' => (int) $row->webhook_id,
            'resource_id' => $row->resource_id === null ? null : (int) $row->resource_id,
            'occurred_at' => $row->occurred_at,
        ], JSON_THROW_ON_ERROR);
        try {
            $result = $this->transport->send(
                (string) $hook->endpoint,
                $body,
                (string) $row->event_id,
                Crypt::decryptString((string) $hook->signing_key),
                $verify
            );
            [$status, $sent] = $result;
            $outcome = (string) $result[2];
        } catch (Throwable) {
            // 超时/连接失败/SSRF 复核异常/解密异常等均属于结果未知，终态 unknown，
            // 不得进入自动退避队列，避免接收端已处理但被重复发送。
            [$status, $sent, $outcome] = [null, false, OpenWebhookTransport::OUTCOME_UNKNOWN];
        }
        DB::transaction(function () use ($hook, $row, $verify, $status, $sent, $outcome): void {
            $fresh = OpenAutomationAccess::record(
                DB::table(self::HOOKS)->lockForUpdate(),
                (int) $hook->id
            );
            // Fork 文档口径：失败后等待 1 和 5 分钟自动重试，含手动重试最多 5 次。
            // 即自动尝试最多 3 次（首次 + 两次退避），人工 retry 补到 5 次上限。
            // 仅明确 HTTP 非 2xx 可自动重排；unknown/failed 均为终态。
            $retry = ! $sent
                && $outcome === OpenWebhookTransport::OUTCOME_HTTP_ERROR
                && $row->resource_id !== null
                && (int) $row->attempts < 3;
            $finalStatus = $sent
                ? 'delivered'
                : ($retry
                    ? 'queued'
                    : ($outcome === OpenWebhookTransport::OUTCOME_UNKNOWN ? 'unknown' : 'failed'));
            $updated = DB::table(self::DELIVERIES)
                ->where('id', (int) $row->id)
                ->where('status', 'sending')
                ->where('attempts', (int) $row->attempts)
                ->update([
                    'status' => $finalStatus,
                    'http_status' => $status,
                    'next_attempt_at' => $retry ? now()->addMinutes((int) $row->attempts === 1 ? 1 : 5) : null,
                    'updated_at' => now(),
                ]);
            if ($updated && $verify && $sent && $fresh
                && $fresh->status === 'pending') {
                DB::table(self::HOOKS)->where('id', (int) $hook->id)->update([
                    'status' => 'active',
                    'enabled_at' => now(),
                    'checked_at' => null,
                    'cursors' => null,
                    'updated_at' => now(),
                ]);
            }
        });
    }

    /**
     * 出站前一致性复核：锁住当前投递与订阅行，确认投递仍是同一 attempt 的 sending、
     * 订阅状态未被暂停/撤销、签名密钥仍存在、当前密钥 scope/账号/白名单仍有效。
     * 已暂停/撤销/撤权时不发请求，并把 sending 投递置 cancelled，不自动重排。
     *
     * @return array{0: object, 1: object}|null [当前 hook, 当前 delivery]
     */
    private function preflight(object $row): ?array
    {
        return DB::transaction(function () use ($row): ?array {
            $hook = OpenAutomationAccess::record(
                DB::table(self::HOOKS)->lockForUpdate(),
                (int) $row->webhook_id
            );
            $delivery = OpenAutomationAccess::record(
                DB::table(self::DELIVERIES)->lockForUpdate(),
                (int) $row->id
            );
            if (! $hook || ! $delivery) {
                return null;
            }
            if ($delivery->status !== 'sending' || (int) $delivery->attempts !== (int) $row->attempts) {
                // 并发 pause/revoke 的 cancelPending 已处理（cancelled），或无权限修改；不覆盖其状态。
                return null;
            }

            $verify = $delivery->event === 'webhook.verify';
            $statusAllowed = $verify ? $hook->status === 'pending' : $hook->status === 'active';
            $hasSecret = trim((string) ($hook->signing_key ?? '')) !== '';
            $keyValid = $this->enabledKey($hook) !== null;
            if ($statusAllowed && $hasSecret && $keyValid) {
                return [$hook, $delivery];
            }

            DB::table(self::DELIVERIES)
                ->where('id', (int) $delivery->id)
                ->where('status', 'sending')
                ->where('attempts', (int) $delivery->attempts)
                ->update(['status' => 'cancelled', 'next_attempt_at' => null, 'updated_at' => now()]);
            if (! in_array($hook->status, ['paused', 'revoked'], true)) {
                // 订阅仍 active/pending 但密钥权限/签名已不可用：暂停并取消其余 queued。
                $this->suspend((int) $hook->id);
            }

            return null;
        });
    }

    public function deliver(int $seconds = 20): void
    {
        $deadline = microtime(true) + $seconds;
        // 进程中断的 sending 已无法确认接收端是否处理，终态 unknown，不自动/人工重发。
        DB::table(self::DELIVERIES)
            ->where('status', 'sending')
            ->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'unknown', 'next_attempt_at' => null, 'updated_at' => now()]);

        $candidates = DB::table(self::DELIVERIES)
            ->where('status', 'queued')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'webhook_id']);
        foreach ($candidates as $candidate) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->dispatch($candidate);
        }
    }
}
