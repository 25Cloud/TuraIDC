<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiKeyUsageLog;
use App\Services\OpenApi\ApiAlerts;
use App\Services\OpenApi\ApiKeyUsageLogService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 开放接口认证前审计兜底。
 *
 * 路由级 throttle:open-api 与 throttle:open-api-write 跑在 api.key 认证之前，
 * 触发 429 时 AuthenticateApiKey 不会被调用，原有审计链路看不到这些请求。
 * 本中间件位于 WAF 之后、路由 throttle 之前：WAF 拦截直接短路，不会产生审计写入；
 * 其余提前返回的响应若没有由 AuthenticateApiKey 标记已审计，则补记一行未归属日志。
 *
 * 这里不解析 Bearer、不读取请求体或查询串、不触碰 api_keys.last_used_at，
 * 仅记录方法、路径、状态码、业务码、来源 IP、耗时与请求编号等既有审计元数据。
 */
final class AuditOpenApi
{
    public function __construct(
        private readonly ApiKeyUsageLogService $logs,
        private readonly ApiAlerts $alerts,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v2/open/*')) {
            return $next($request);
        }

        $startedAt = microtime(true);
        $response = $next($request);

        // 已进入认证中间件的请求由 AuthenticateApiKey 记录；避免重复审计。
        if ($request->attributes->has('open_api_audited')) {
            return $response;
        }

        $requestId = $this->resolveRequestId($request);
        // 与后续可能执行的 LogOperation 使用同一请求头/属性，让响应头与日志可对齐。
        $request->headers->set('X-Request-Id', $requestId);
        $response->headers->set('X-Request-Id', $requestId);

        try {
            $entry = $this->logs->record(
                0,
                0,
                (string) $request->method(),
                (string) $request->path(),
                $response->getStatusCode(),
                (string) $request->ip(),
                (int) round((microtime(true) - $startedAt) * 1000),
                ApiKeyUsageLog::CHANNEL_OPEN_API,
                $requestId,
                $this->safeBusinessCode($response),
            );

            if ($response->getStatusCode() === 429) {
                $this->alerts->platformLimit($entry);
            }
        } catch (Throwable $exception) {
            // 审计/告警失败绝不能改变原本的 429 或其它响应。
            Log::warning('[open-api] 鉴权前审计写入失败', [
                'request_id' => $requestId,
                'error' => $exception::class,
            ]);
        }

        return $response;
    }

    /**
     * 与 LogOperation / AuthenticateApiKey 现有的请求编号规则保持一致：
     * 先取属性中的编号、再取请求头，trim 后为空才生成 ULID，并按 mb_substr 截断到 64。
     */
    private function resolveRequestId(Request $request): string
    {
        $requestId = trim((string) ($request->attributes->get('request_id')
            ?: $request->headers->get('X-Request-Id', '')));

        if ($requestId === '') {
            $requestId = (string) Str::ulid();
        }

        $requestId = mb_substr($requestId, 0, 64);
        $request->attributes->set('request_id', $requestId);

        return $requestId;
    }

    /**
     * 只读取 JSON 响应体顶层 code；读取失败一律回落 null，不能影响原响应。
     */
    private function safeBusinessCode(Response $response): ?int
    {
        if (! $response instanceof JsonResponse) {
            return null;
        }

        try {
            $payload = $response->getData(true);
            $code = is_array($payload) ? ($payload['code'] ?? null) : null;

            if (is_int($code)) {
                return $code;
            }

            return is_numeric($code) ? (int) $code : null;
        } catch (Throwable) {
            return null;
        }
    }
}
