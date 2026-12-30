<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Services\Notification\UserNotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 开放接口最小可靠告警。
 *
 * 只处理两件事：
 *   1. 同一把密钥连续收到 3 次 5xx 时记为异常并发送一次站内提醒；
 *   2. 该密钥随后出现 2xx 成功响应时记为恢复，并对已送达的异常提醒发送恢复提醒。
 *
 * 4xx 与 429 是中性事件：既不计入连续服务端失败，也不触发恢复，避免限流被误当成
 * 服务恢复；3xx 同样不视为恢复。计数、异常/恢复状态按 user_id + api_key_id 隔离，
 * 状态切换放在非阻塞缓存锁内。失败提醒只有成功送达后才记录已通知与 30 分钟冷却；
 * 投递失败时后续 5xx 仍可在锁与冷却保护下重试。所有缓存、数据库与通知异常都在本类内吞掉，
 * 告警失败绝不影响调用方的 API 响应。
 */
final class ApiAlerts
{
    private const KIND_SERVER = 'server';

    private const FAILURE_THRESHOLD = 3;

    /** 站内提醒重复发送冷却（秒） */
    private const COOLDOWN_SECONDS = 1800;

    /** 连续失败计数 / 异常状态最长保留时间（秒） */
    private const STATE_SECONDS = 86400;

    /** 状态切换锁有效期（秒） */
    private const LOCK_SECONDS = 10;

    private const PLATFORM_LIMIT_KEY = 'open:alerts:platform:limit:cooldown';

    public function __construct(private readonly UserNotificationService $notifications) {}

    /**
     * 鉴权前平台限流只记录告警日志，按 30 分钟冷却避免被刷屏；
     * 未认证请求没有归属账号，因此不发个人站内信，也不作为任何密钥的恢复信号。
     */
    public function platformLimit(?ApiKeyUsageLog $entry = null): void
    {
        try {
            if (! Cache::add(self::PLATFORM_LIMIT_KEY, true, self::COOLDOWN_SECONDS)) {
                return;
            }

            Log::warning('[open-api] 鉴权前平台限流触发', [
                'request_id' => $entry?->request_id,
            ]);
        } catch (Throwable $exception) {
            Log::warning('[open-api] 平台限流告警失败', ['error' => $exception::class]);
        }
    }

    /**
     * 在已认证的开放接口调用写入审计后调用。
     */
    public function observe(ApiKey $key, int $status, ?ApiKeyUsageLog $entry = null): void
    {
        if ((int) $key->id <= 0 || (int) $key->user_id <= 0) {
            return;
        }

        try {
            if ($status >= 500) {
                $this->onServerFailure($key, $entry);
            } elseif ($status >= 200 && $status < 300) {
                $this->onServerSuccess($key, $entry);
            }
            // 其它状态（含 429）保持中性：不累计失败，也不清除异常或发送恢复通知。
        } catch (Throwable $exception) {
            Log::warning('[open-api] 告警状态处理失败', [
                'key_id' => (int) $key->id,
                'error' => $exception::class,
            ]);
        }
    }

    private function onServerFailure(ApiKey $key, ?ApiKeyUsageLog $entry): void
    {
        $prefix = $this->statePrefix($key);
        $countKey = $prefix.':failures';

        Cache::add($countKey, 0, self::STATE_SECONDS);
        $count = (int) Cache::increment($countKey);
        if ($count < self::FAILURE_THRESHOLD) {
            return;
        }

        // 非阻塞锁：并发达到阈值时只让一个请求切换状态/发通知，其余请求不等待。
        Cache::lock($prefix.':lock', self::LOCK_SECONDS)->get(function () use ($key, $prefix, $countKey, $entry): void {
            // 计数在锁外自增，可能与并发成功请求交错：拿到锁后必须重新核对计数，
            // 防止成功已清零后滞后的失败回调仍切换异常状态并误发告警。
            if ((int) Cache::get($countKey) < self::FAILURE_THRESHOLD) {
                return;
            }

            if (! Cache::has($prefix.':active')) {
                Cache::put($prefix.':active', true, self::STATE_SECONDS);
                $this->markEntry($entry, self::KIND_SERVER);
            }

            // 本轮异常提醒已成功送达；冷却期内以及已通知后都不重复发送。
            if (Cache::has($prefix.':notified') || Cache::has($prefix.':cooldown')) {
                return;
            }

            if ($this->sendNotification($key, self::KIND_SERVER, false)) {
                Cache::put($prefix.':notified', true, self::STATE_SECONDS);
                Cache::put($prefix.':cooldown', true, self::COOLDOWN_SECONDS);
            }
        });
    }

    private function onServerSuccess(ApiKey $key, ?ApiKeyUsageLog $entry): void
    {
        $prefix = $this->statePrefix($key);
        if (! Cache::has($prefix.':active') && ! Cache::has($prefix.':failures')) {
            return;
        }

        Cache::lock($prefix.':lock', self::LOCK_SECONDS)->get(function () use ($key, $prefix, $entry): void {
            $wasActive = (bool) Cache::pull($prefix.':active');
            Cache::forget($prefix.':failures');

            if (! $wasActive) {
                return;
            }

            $this->markEntry($entry, self::KIND_SERVER.'_recovered');

            // 只有异常提醒确实送达过，恢复时才补发对应的恢复提醒。
            if (! Cache::pull($prefix.':notified')) {
                return;
            }

            $this->sendNotification($key, self::KIND_SERVER.'_recovered', true);
        });
    }

    private function statePrefix(ApiKey $key): string
    {
        return 'open:alerts:'.(int) $key->user_id.':'.(int) $key->id.':'.self::KIND_SERVER;
    }

    private function sendNotification(ApiKey $key, string $event, bool $recovered): bool
    {
        $title = $recovered ? '开放 API 已恢复' : '开放 API 异常提醒';
        $detail = $recovered
            ? '接口连续返回服务端错误的告警已解除。'
            : '接口连续返回服务端错误，请查看 API 监控中的调用记录。';

        try {
            $notification = $this->notifications->create(
                (int) $key->user_id,
                'open_api',
                $title,
                'API 密钥 #'.(int) $key->id.' '.$detail,
                '/client/api-keys?tab=monitor',
                ['event' => $event, 'key_id' => (int) $key->id],
            );

            return $notification !== null;
        } catch (Throwable $exception) {
            Log::warning('[open-api] 告警站内信写入失败', [
                'event' => $event,
                'key_id' => (int) $key->id,
                'error' => $exception::class,
            ]);

            return false;
        }
    }

    private function markEntry(?ApiKeyUsageLog $entry, string $event): void
    {
        if ($entry === null) {
            return;
        }

        try {
            $values = ['alert_event' => $event];
            // 部分 MySQL 5.7 环境首个时间戳列可能隐式带 ON UPDATE，显式保留调用时间。
            $createdAt = $entry->getRawOriginal('created_at');
            if ($createdAt !== null) {
                $values['created_at'] = $createdAt;
            }

            ApiKeyUsageLog::query()->whereKey($entry->id)->update($values);
            $entry->setAttribute('alert_event', $event);
        } catch (Throwable $exception) {
            Log::warning('[open-api] 告警事件落库失败', [
                'event' => $event,
                'error' => $exception::class,
            ]);
        }
    }
}
