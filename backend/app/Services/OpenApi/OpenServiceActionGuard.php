<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * OpenAPI 实例控制写操作统一保护：服务级互斥写锁 + API key 维度 24h 幂等占用 +
 * 审计上下文。所有危险动作（安全组/快照策略）必须经过这里，且不改变主业务服务。
 */
final class OpenServiceActionGuard
{
    /** 覆盖主服务+上游 HTTP 调用上限（含串行重授权/日志/多步请求），避免 TTL 提前过期并发重复写。 */
    public const LOCK_TTL_SECONDS = 300;

    private const LOCK_POLL_INTERVAL_MICROSECONDS = 100_000;

    private const LOCK_WAIT_SECONDS = 3.0;

    public function __construct(private readonly OpenAutomationAccess $access) {}

    /**
     * @template T
     *
     * @param  callable(User, ApiKey, array<string, mixed>): T  $callback
     * @return T
     */
    public function execute(Request $request, int $serviceId, string $idempotencyKey, string $action, callable $callback): mixed
    {
        $user = $request->attributes->get('api_key_user');
        $key = $request->attributes->get('api_key');
        if (! $user instanceof User || ! $key instanceof ApiKey) {
            throw new BusinessException('请先完成 API 密钥认证', 40100, 401);
        }
        $lockKey = sprintf('lock:open:service:%d:%d:actions', (int) $user->id, $serviceId);
        $resource = 'service:'.$serviceId;
        $lock = Cache::lock($lockKey, self::LOCK_TTL_SECONDS);
        if (! $this->acquire($lock)) {
            throw new BusinessException('实例操作处理中，请勿重复提交', 40900, 409);
        }
        try {
            // 幂等占用按 API key + 实例资源隔离：不同 key 使用相同幂等标识互不干扰，
            // 仍由上面的 user+service 写锁串行；同 key 同资源重放返回 409。
            $this->access->reserveIdempotency($key, $idempotencyKey, $resource);
            try {
                return $callback($user, $key, $this->context($request, $user, $key));
            } catch (OpenServiceRetryableException $exception) {
                // 只有明确未执行/明确业务拒绝的异常才释放幂等标识；
                // 未知、超时、502、回调内其它锁超时等保持占用，防止重复危险动作。
                $this->access->releaseIdempotency($key, $idempotencyKey, $resource);
                throw $exception;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * 手动轮询拿锁：只由本 guard 的获取失败映射 409，不 catch 回调内部的
     * LockTimeoutException/其它异常（由调用方按其原错误映射处理）。
     */
    private function acquire(Lock $lock): bool
    {
        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        do {
            if ($lock->get()) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(self::LOCK_POLL_INTERVAL_MICROSECONDS);
        } while (true);
    }

    /**
     * @return array<string, mixed>
     */
    private function context(Request $request, User $user, ApiKey $key): array
    {
        return [
            'open_api' => true,
            'actor_type' => 'client',
            'actor_user_id' => (int) $user->id,
            'actor_name' => 'API #'.(int) $key->id,
            'trace_id' => (string) $request->attributes->get('request_id', ''),
            'ip_address' => (string) $request->ip(),
        ];
    }
}
