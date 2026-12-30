<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiKeyUsageLog;
use App\Models\User;
use App\Services\OpenApi\ApiKeyUsageLogService;
use App\Services\ZjmfUpstream\UpstreamCredentialPolicy;
use App\Services\ZjmfUpstream\ZjmfUpstreamService;
use App\Support\IpAllowlistMatcher;
use App\Support\UpstreamJwt;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 上游服务商 API 认证：解析魔方财务透传的 Bearer JWT 并加载对应客户账号。
 *
 * 响应遵循魔方财务 commonCurl 约定：HTTP 层固定 200，业务状态放 body.status。
 * 401/403 语义不适用于本协议——jwt 失效返回 status=405 触发魔方财务强制重登。
 *
 * 逐请求的准入判定（账号状态 / 开关 / 有效期 / IP 白名单）委托给
 * UpstreamCredentialPolicy，与登录端点共用同一份判定。两边条件一旦不一致，
 * 就会出现「登录成功 → 业务请求 405 → 强制重登 → 再登录成功 → 再 405」的死循环。
 */
class EnsureZjmfUpstreamAuthenticated
{
    public function __construct(
        private readonly ZjmfUpstreamService $service,
        private readonly UpstreamCredentialPolicy $policy,
        private readonly ApiKeyUsageLogService $usageLogs,
    ) {}

    public function handle(Request $request, Closure $next, string $mode = 'required', string $protocol = 'finance'): Response
    {
        if (! $this->service->enabled()) {
            return $this->unauthorized($request, 'disabled', 0, '上游 API 未开放');
        }

        // V10 公开目录允许匿名读公开价；只要带了 Authorization 头（哪怕无效）就必须完整验签。
        if ($mode === 'catalog' && ! $request->headers->has('Authorization')) {
            return $next($request);
        }

        $claims = $this->resolveClaims($request, $protocol);
        if ($claims === []) {
            return $this->unauthorized($request, 'jwt_invalid', 0, 'JWT 无效或已过期');
        }

        $userId = (int) ($claims['uid'] ?? 0);
        $user = $userId > 0 ? User::query()->find($userId) : null;

        if (! $user instanceof User) {
            return $this->unauthorized($request, 'account_unavailable', $userId, '对接账号不可用');
        }

        if ($protocol !== 'finance') {
            $tag = $this->service->credentialTag($user, (string) $request->ip(), $protocol);
            if ($tag === '' || ! hash_equals($tag, (string) ($claims['credential'] ?? ''))) {
                return $this->unauthorized($request, 'credential_changed', $userId, 'JWT 无效或已过期');
            }
        }

        // JWT 有效期（约 2 小时）内策略可能被改动：关闭对接、凭据过期、IP 白名单收紧。
        // 因此每个请求都要重新判定，不能只在登录时判一次。
        $reason = $this->policy->rejectionReason($user, (string) $request->ip());
        if ($reason !== '') {
            return $this->unauthorized($request, 'policy_rejected', $userId, $reason);
        }

        if ($protocol === 'local') {
            $ids = $this->policy->localProductIds($user);
            if ($ids === []) {
                return $this->unauthorized($request, 'local_revoked', $userId, '未授权本地代理商品');
            }
            $request->attributes->set('zjmf_local_products', $ids);
        }

        $request->setUserResolver(fn () => $user);
        $request->attributes->set('zjmf_upstream_user', $user);

        if ($protocol === 'v10') {
            // V10 采购会话：必须是 32 位 hex jti，且当前出口 IP 命中凭据里**显式配置**的白名单
            // （精确 IP 或 CIDR，复用准入同一匹配器）。空白名单/仅账号准入不授予交易会话。
            $session = (string) ($claims['jti'] ?? '');
            if (preg_match('/^[a-f0-9]{32}$/D', $session)) {
                $allowlist = $this->policy->ipAllowlist($user);
                if ($allowlist !== [] && IpAllowlistMatcher::matchesAny((string) $request->ip(), $allowlist)) {
                    $request->attributes->set('zjmf_v10_purchase_session', $session);
                }
            }
        }

        $response = $next($request);
        $this->logUsage($request, $user, $response->getStatusCode());

        return $response;
    }

    /**
     * 业务请求审计：登录此前有留痕，业务端点没有——出问题时无法回答
     * 「谁在什么时候调了什么端点、结果如何」。与登录共用 channel=zjmf_upstream。
     */
    private function logUsage(Request $request, User $user, int $statusCode): void
    {
        try {
            $this->usageLogs->record(
                0,
                (int) $user->id,
                $request->method(),
                $request->path(),
                $statusCode,
                (string) $request->ip(),
                0,
                ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM,
            );
        } catch (\Throwable $exception) {
            Log::warning('[zjmf-upstream] 业务审计写入失败', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveClaims(Request $request, string $protocol): array
    {
        $header = trim((string) $request->header('Authorization', ''));
        if (! preg_match('/^Bearer\s+(\S+)$/iD', $header, $matches)) {
            return [];
        }

        $claims = UpstreamJwt::decode($matches[1], $this->service->jwtKey($protocol));

        return is_array($claims) ? $claims : [];
    }

    /**
     * 405 触发魔方财务强制重登；细分原因并记日志，供对接双方定位持续 405 的问题。
     */
    private function unauthorized(Request $request, string $reason, int $userId, string $message): Response
    {
        // 被拒调用同样留痕（安全审计最有价值的就是这部分）
        try {
            $this->usageLogs->record(0, $userId, $request->method(), $request->path(), 405, (string) $request->ip(), 0, ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM);
        } catch (\Throwable $exception) {
            Log::warning('[zjmf-upstream] 拒绝审计写入失败', ['error' => $exception->getMessage()]);
        }
        Log::warning('[zjmf-upstream] 鉴权拒绝', [
            'reason' => $reason,
            'user_id' => $userId,
            'ip' => (string) $request->ip(),
            'method' => $request->method(),
            'path' => $request->path(),
        ]);

        return response()->json(['status' => 405, 'msg' => $message], 200, ['Cache-Control' => 'private, no-store']);
    }
}
