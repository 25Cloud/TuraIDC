<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\User;
use App\Services\OpenApi\ApiAlerts;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\ApiKeyUsageLogService;
use App\Services\OpenApi\DebugTicket;
use App\Services\OpenApi\OpenApiConfig;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AuthenticateApiKey
{
    public function __construct(
        private readonly ApiKeyService $keys,
        private readonly ApiKeyUsageLogService $logs,
        private readonly OpenApiConfig $config,
    ) {}

    /**
     * 中间件参数为所需 scope，如 `api.key:services,write`；不传则仅认证不校验业务域。
     * 第三参数 `console` 仅由已登录的客户端开发者代理路由显式使用：
     * 不读取 Bearer，而是按登录态校验 consoleKey 归属，再复用同一 scope/IP/账号审计链路。
     */
    public function handle(Request $request, Closure $next, string $domain = '', string $level = 'read', string $mode = 'bearer'): Response
    {
        $startedAt = microtime(true);
        $ip = (string) $request->ip();
        $requestId = $this->resolveRequestId($request);
        $apiKey = null;

        try {
            if (! $this->config->enabled()) {
                throw new BusinessException('开放接口已关闭', 40300, 403);
            }

            if ($mode === 'console') {
                $loginUser = $request->user();
                if (! $loginUser instanceof User) {
                    throw new BusinessException('请先登录后操作控制台密钥', 40100, 401);
                }
                $key = $this->keys->activeOwnedKey((int) $loginUser->id, (int) $request->route('consoleKey'));
                // 控制台密钥编号仅用于认证归属，不进入后续 FormRequest/控制器业务参数。
                $request->route()->forgetParameter('consoleKey');
            } else {
                $secret = $this->extractBearerToken($request);
                $key = str_starts_with($secret, DebugTicket::PREFIX)
                    ? app(DebugTicket::class)->consume($secret, $request, $domain, $level)
                    : $this->keys->resolve($secret);
            }

            // 密钥一旦解析成功就作为归属：后续 scope / IP 白名单 / 账号状态拒绝
            // 仍属于这把有效密钥的调用，应计入该密钥与账号的审计，而不是丢进未归属。
            $apiKey = $key;

            if ($domain !== '' && $level !== '') {
                $this->keys->assertScope($key, $domain, $level);
            }
            $this->keys->assertIpAllowed($key, $ip);

            $user = User::query()->find((int) $key->user_id);
            if (! $user || (int) $user->status !== 1) {
                throw new BusinessException('密钥所属账号不可用', 40300, 403);
            }

            $request->attributes->set('api_key', $key);
            $request->attributes->set('api_key_user', $user);
            $request->setUserResolver(fn () => $user);

            $this->keys->touchLastUsed($key);

            $response = $next($request);
            $this->recordUsage(
                $apiKey,
                $request,
                $response->getStatusCode(),
                $ip,
                $startedAt,
                $requestId,
                $this->safeBusinessCode($response),
                $response,
            );

            return $response;
        } catch (BusinessException $exception) {
            $response = $exception->render();
            $this->recordUsage(
                $apiKey,
                $request,
                $response->getStatusCode(),
                $ip,
                $startedAt,
                $requestId,
                $exception->getErrorCode(),
                $response,
            );

            return $response;
        } catch (Throwable $exception) {
            // ValidationException / 429 / 5xx 等非业务异常也要进审计：否则无效密钥爆破
            // 与高频滥用只有限流计数兜底，usage 日志里完全不可见。记录后原样抛出，
            // 由全局异常处理器统一渲染响应。
            $this->recordUsage(
                $apiKey,
                $request,
                $this->statusCodeForException($exception),
                $ip,
                $startedAt,
                $requestId,
                $this->businessCodeForException($exception),
            );

            throw $exception;
        }
    }

    private function extractBearerToken(Request $request): string
    {
        $header = (string) $request->header('Authorization', '');
        if (preg_match('/Bearer\s+(.+)/i', $header, $matches)) {
            return trim($matches[1]);
        }

        return '';
    }

    /**
     * 请求编号与 LogOperation / 响应头 X-Request-Id 保持同一套解析规则，
     * 即使本中间件先于 LogOperation 执行也能拿到同一个编号。
     */
    private function resolveRequestId(Request $request): string
    {
        $requestId = trim((string) ($request->attributes->get('request_id')
            ?: $request->headers->get('X-Request-Id', '')));

        if ($requestId === '') {
            $requestId = (string) Str::ulid();
        }

        $requestId = mb_substr($requestId, 0, 64);
        $request->headers->set('X-Request-Id', $requestId);
        $request->attributes->set('request_id', $requestId);

        return $requestId;
    }

    /**
     * 只从 JSON 响应体读取顶层 `code`（0 成功 / 非 0 业务错误码）。
     * 提取失败一律回落 null，绝不能因为读取业务码影响原响应。
     */
    private function safeBusinessCode(Response $response): ?int
    {
        if (! $response instanceof JsonResponse) {
            return null;
        }

        try {
            $payload = $response->getData(true);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($payload) || ! array_key_exists('code', $payload)) {
            return null;
        }

        $code = $payload['code'];
        if (is_int($code)) {
            return $code;
        }

        return is_numeric($code) ? (int) $code : null;
    }

    private function statusCodeForException(Throwable $exception): int
    {
        if ($exception instanceof ValidationException) {
            return 422;
        }
        if ($exception instanceof ThrottleRequestsException) {
            return 429;
        }
        if ($exception instanceof AuthenticationException) {
            return 401;
        }
        if ($exception instanceof ModelNotFoundException) {
            return 404;
        }
        if ($exception instanceof HttpExceptionInterface) {
            return $exception->getStatusCode();
        }

        return 500;
    }

    private function businessCodeForException(Throwable $exception): ?int
    {
        if ($exception instanceof ValidationException) {
            return 42200;
        }
        if ($exception instanceof ThrottleRequestsException) {
            return 42900;
        }
        if ($exception instanceof AuthenticationException) {
            return 40100;
        }
        if ($exception instanceof ModelNotFoundException) {
            return 40400;
        }
        if ($exception instanceof HttpExceptionInterface) {
            return null;
        }

        return 50000;
    }

    private function recordUsage(
        ?ApiKey $key,
        Request $request,
        int $statusCode,
        string $ip,
        float $startedAt,
        string $requestId,
        ?int $businessCode,
        ?Response $response = null,
    ): void {
        // 只要进入认证中间件处理，无论成功、业务拒绝还是异常路径，都由这里负责审计；
        // 标记后外层 AuditOpenApi 不再重复补记。
        $request->attributes->set('open_api_audited', true);

        try {
            // 认证失败的请求没有可用密钥，用 0 哨兵落库：审计可见「谁在哪个 IP 打了哪个路径」，
            // 这是识别无效密钥爆破的唯一依据；正常请求带真实 key 归属。
            // 只记录审计元数据（含请求编号与业务码），不记录请求体、查询串或密钥明文。
            $outcome = $this->quoteOutcome($request, $statusCode, $response);
            $entry = $this->logs->record(
                $key ? (int) $key->id : 0,
                $key ? (int) $key->user_id : 0,
                (string) $request->method(),
                (string) $request->path(),
                $statusCode,
                $ip,
                (int) round((microtime(true) - $startedAt) * 1000),
                ApiKeyUsageLog::CHANNEL_OPEN_API,
                $requestId,
                $businessCode,
            );
            if ($outcome !== []) {
                $this->logs->attachQuoteOutcome($entry, $outcome);
            }
        } catch (Throwable $exception) {
            Log::warning('[open-api] 审计写入失败', ['error' => $exception->getMessage()]);

            return;
        }

        if ($key !== null && (int) $key->id > 0 && (int) $key->user_id > 0) {
            try {
                // 告警评估失败只记日志，不能影响已经完成的 API 响应。
                app(ApiAlerts::class)->observe($key, $statusCode, $entry);
            } catch (Throwable $exception) {
                Log::warning('[open-api] 告警评估失败', ['error' => $exception::class]);
            }
        }
    }

    /**
     * 只对报价端点提取有界的逐件统计/固定原因枚举，绝不落库请求配置或响应原文。
     *
     * - 批量 200：quote_items / quote_failed / quote_reason（多原因记 mixed）；
     * - 单件 422：仅 quote_reason（来自结构化诊断 data.reason）；
     * 其它请求返回空数组，审计字段保持 NULL。
     *
     * @return array{quote_items?: int|null, quote_failed?: int|null, quote_reason?: string|null}
     */
    private function quoteOutcome(Request $request, int $statusCode, ?Response $response): array
    {
        if (! $response instanceof JsonResponse) {
            return [];
        }

        $path = (string) $request->path();
        if ($path === 'api/v2/open/products/batch-quotes' && $statusCode === 200) {
            try {
                $payload = $response->getData(true);
            } catch (Throwable) {
                return [];
            }
            $items = is_array($payload) ? ($payload['data']['list'] ?? null) : null;
            if (! is_array($items)) {
                return [];
            }

            $failed = 0;
            $reasons = [];
            foreach ($items as $row) {
                if (! is_array($row) || ($row['available'] ?? false) !== true) {
                    $failed++;
                    $reason = is_array($row) ? ($row['reason'] ?? 'unavailable') : 'unavailable';
                    if (! is_string($reason) || ! in_array($reason, [
                        'invalid_cycle', 'missing_config', 'invalid_config', 'image_unavailable', 'unavailable',
                    ], true)) {
                        $reason = 'unavailable';
                    }
                    $reasons[$reason] = true;
                }
            }
            $reason = count($reasons) > 1 ? 'mixed' : (array_key_first($reasons) ?: null);
            $count = count($items);

            return [
                'quote_items' => $count > 0 ? $count : null,
                'quote_failed' => $count > 0 ? $failed : null,
                'quote_reason' => $reason,
            ];
        }

        if ($statusCode === 422 && preg_match('~^api/v2/open/products/[0-9]+/quotes$~', $path) === 1) {
            try {
                $payload = $response->getData(true);
            } catch (Throwable) {
                return [];
            }
            $reason = is_array($payload) ? ($payload['data']['reason'] ?? null) : null;
            if (is_string($reason) && in_array($reason, [
                'invalid_cycle', 'missing_config', 'invalid_config', 'image_unavailable', 'unavailable',
            ], true)) {
                return ['quote_reason' => $reason];
            }
        }

        return [];
    }
}
