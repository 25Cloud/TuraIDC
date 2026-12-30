<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\ZjmfUpstream\ZjmfUpstreamService;
use App\Support\UpstreamJwt;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * 财务本地代理原版详情页会并发登录：未验证请求沿用每分钟 20 次的
 * 共享额度；同一来源、同一用户名近期成功登录后，在固定 120 秒窗口内
 * 使用单独的突发额度。标记只保存账号编号，不缓存密码、密码哈希或 JWT，
 * 也不以密码派生值作为缓存键；每次登录仍由控制器完整验密并重新检查
 * 账号策略、出口 IP、有效期和本地商品授权。
 */
final class ThrottleLocalProxyLogin
{
    private const VERIFIED_TTL = 120;

    public function __construct(
        private readonly ThrottleRequests $original,
        private readonly RateLimiter $limiter,
        private readonly Repository $cache,
        private readonly ZjmfUpstreamService $upstream,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $this->upstream->jwtKey('local');
        $ip = (string) $request->ip();
        $marker = $this->marker($request, $ip, $key);
        if ($marker === null) {
            return $this->original->handle($request, $next, 20, 1);
        }

        $verifiedId = (int) $this->cache->get($marker, 0);
        if ($verifiedId === 0) {
            $response = $this->original->handle($request, $next, 20, 1);
        } else {
            $this->reserveVerifiedAttempt($verifiedId, $ip);
            $response = $next($request);
        }

        $accountId = $this->successfulAccount($response, $key);
        if ($verifiedId !== 0 && $verifiedId !== $accountId) {
            // 登录失败、凭据轮换、授权撤销或账号映射变化后，不再使用先前的额外额度。
            $this->cache->forget($marker);
            $response = $this->original->handle($request, static fn () => $response, 20, 1);
        }

        if ($accountId > 0 && $accountId !== $verifiedId) {
            // 固定短窗口，持续成功登录不延长同一条成功记录的生命周期。
            $this->cache->add($marker, $accountId, self::VERIFIED_TTL);
        }

        return $response;
    }

    /**
     * 缓存键只含本地协议密钥下的 IP+用户名 HMAC；不做密码相关缓存。
     * 同一账号可用 API 用户名或邮箱分别取得短期突发额度，但账号/IP 与总 IP
     * 配额仍按成功后的账号编号严格限制。
     */
    private function marker(Request $request, string $ip, string $key): ?string
    {
        $username = $request->input('username');
        $password = $request->input('password');
        if ($key === '' || $ip === '' || ! $this->upstream->enabled()
            || ! is_string($username) || ! is_string($password)
            || trim($username) === '' || $password === ''
            || strlen($username) > 1020) {
            return null;
        }

        return 'zjmf:local:login:verified:'.hash_hmac(
            'sha256',
            'local-login:'.serialize([$ip, trim($username)]),
            $key
        );
    }

    private function reserveVerifiedAttempt(int $accountId, string $ip): void
    {
        $prefix = 'zjmf:local:login:';
        $limits = [
            [$prefix.'burst:'.$accountId.':'.$ip, 24, 5],
            [$prefix.'account:'.$accountId.':'.$ip, 60, 60],
            [$prefix.'ip:'.$ip, 96, 60],
        ];

        foreach ($limits as [$key, $max]) {
            if ($this->limiter->tooManyAttempts($key, $max)) {
                throw new ThrottleRequestsException;
            }
        }

        // 以递增后的计数为准，防止多个并发请求同时看到同一份剩余额度。
        foreach ($limits as [$key, $max, $seconds]) {
            if ($this->limiter->hit($key, $seconds) > $max) {
                throw new ThrottleRequestsException;
            }
        }
    }

    private function successfulAccount(Response $response, string $key): int
    {
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return 0;
        }

        $result = $response->getData(true);
        if (($result['status'] ?? null) !== 200 || ! is_string($result['jwt'] ?? null)) {
            return 0;
        }

        // 只从本站刚签发的 local 登录响应取账号编号，不采信请求携带的身份。
        return (int) (UpstreamJwt::decode($result['jwt'], $key)['uid'] ?? 0);
    }
}
