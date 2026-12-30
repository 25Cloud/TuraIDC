<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\MofangCloud\Lib;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 魔方云老版本接口（legacy `/v1`）客户端。
 *
 * 逐条对齐魔方财务 3.7.6 的传输实现（`DcimCloud::basecurl/curl/login`）：
 * - 普通账号：`POST {url}/v1/login?a=a` 表单提交账号密码，响应体原文就是 token，去引号即用；
 * - 代理账号：`POST {url}/index.php?path=token`，取 `data.token`；
 * - 业务请求带 `access-token` 头，token 缓存 6 小时；
 * - 命中 401 时强制重登一次并重放当次请求（只重放一次，避免死循环）；
 * - 写操作用表单编码（`application/x-www-form-urlencoded`），不是 JSON；
 * - 响应体是平的：错误表现为顶层 `error` 字段，其余字段直接在顶层，列表在 `data` 里。
 */
final class LegacyCloudClient implements CloudApiClient
{
    public const CONTROL_RECEIPT_CONTEXT = 'mofang_cloud.control_operation_id';

    private const TOKEN_TTL_SECONDS = 21600;

    private const DEFAULT_TIMEOUT_SECONDS = 30;

    private const DEFAULT_CONNECT_TIMEOUT_SECONDS = 10;

    private readonly Closure $clock;

    public function __construct(
        private readonly CloudCredentials $credentials,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => hrtime(true);
    }

    public function mode(): CloudApiMode
    {
        return CloudApiMode::Legacy;
    }

    public function credentials(): CloudCredentials
    {
        return $this->credentials;
    }

    public function request(string $method, string $path, array $payload = [], array $query = []): array
    {
        return $this->requestWithStatus($method, $path, $payload, $query)['body'];
    }

    /**
     * 与 {@see self::request()} 相同，但把真实 HTTP 状态与响应体分开返回。
     *
     * 老主控的异步受理（202）、空体（204）与响应体里的同名字段不能混用：
     * 响应体写成 `status=202` 不能伪造 HTTP 202，HTTP 200 也不能被当成异步受理。
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public function requestWithStatus(string $method, string $path, array $payload = [], array $query = []): array
    {
        $method = strtoupper($method);
        $control = $this->controlReceiptContext($method, $path);
        for ($attempt = 1; ; $attempt++) {
            $receipt = $control === null ? null : $control + ['attempt' => $attempt];
            $phase = 'login';
            try {
                $token = $this->token(forceRefresh: $attempt > 1);
                $phase = 'command';
                $response = $this->dispatch($method, $path, $payload, $query, $token, $receipt);
            } catch (CloudApiException $exception) {
                $this->recordReceipt($receipt, $phase, $exception->connectionFailed ? 'connection_failed' : 'failed', $exception->httpCode());
                throw $exception;
            }

            if ($response->status() === 401 && $attempt === 1) {
                $this->recordReceipt($receipt, 'command', 'authentication_rejected', 401);
                $this->forgetToken();
                // 只有只读 GET 允许登录刷新后重发；所有非只读请求的 401 均不重放，
                // 避免 POST/PUT/DELETE 控制写指令在响应不明或网关返 401 时重复执行。
                if ($method !== 'GET') {
                    $message = $method === 'PUT' && str_ends_with($path, '/reinstall')
                        ? '重装请求鉴权失败，请先核对原实例'
                        : '写请求鉴权失败，请先核对实例状态';
                    throw new CloudApiException($message, 401, CloudApiMode::Legacy, explicitRejection: true);
                }

                continue;
            }

            return ['http_status' => $response->status(), 'body' => $this->decode($response, $receipt)];
        }
    }

    /**
     * 仅在调用方显式开启控制回执上下文时记录一次控制动作的传输结果。
     * 不记录路径、主机号、请求参数或任何回包字段，避免密码/临时密码旁路进日志。
     *
     * @return array{operation_id:string, command:string, method:string}|null
     */
    private function controlReceiptContext(string $method, string $path): ?array
    {
        if (! preg_match('~^/clouds/[1-9][0-9]*/(password|reinstall|rescue)$~D', $path, $match)) {
            return null;
        }
        $id = Context::getHidden(self::CONTROL_RECEIPT_CONTEXT);
        if (! is_string($id) || ! preg_match('/^[a-f0-9]{32}$/D', $id)) {
            return null;
        }
        $command = match ($method.' '.$match[1]) {
            'PUT password' => 'reset_password',
            'PUT reinstall' => 'reinstall',
            'POST rescue' => 'rescue',
            'DELETE rescue' => 'rescue_exit',
            default => null,
        };

        return $command === null ? null : ['operation_id' => $id, 'command' => $command, 'method' => $method];
    }

    /**
     * @param  array{operation_id:string, command:string, method:string, attempt?:int}|null  $context
     */
    private function recordReceipt(?array $context, string $phase, string $outcome, ?int $httpStatus): void
    {
        if ($context === null) {
            return;
        }
        try {
            Log::info('魔方云旧主控控制请求回执', $context + [
                'phase' => $phase,
                'outcome' => $outcome,
                'http_status' => $httpStatus,
            ]);
        } catch (\Throwable) {
            // 诊断失败不能改变控制指令的处理结果。
        }
    }

    /**
     * 登录换 access-token。
     */
    public function token(bool $forceRefresh = false): string
    {
        $cacheKey = $this->credentials->tokenCacheKey();
        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $token = $this->login();
        Cache::put($cacheKey, $token, self::TOKEN_TTL_SECONDS);

        return $token;
    }

    public function forgetToken(): void
    {
        Cache::forget($this->credentials->tokenCacheKey());
    }

    private function login(): string
    {
        try {
            if ($this->credentials->agentAccount) {
                $response = $this->http()->asForm()
                    ->timeout(self::DEFAULT_TIMEOUT_SECONDS)
                    ->post($this->url('/index.php', ['path' => 'token']), [
                        'username' => $this->credentials->account,
                        'password' => $this->credentials->secret,
                    ]);
            } else {
                $response = $this->http()->asForm()
                    ->timeout(self::DEFAULT_TIMEOUT_SECONDS)
                    ->post($this->url('/login', ['a' => 'a']), [
                        'username' => $this->credentials->account,
                        'password' => $this->credentials->secret,
                    ]);
            }
        } catch (ConnectionException) {
            throw new CloudApiException('无法连接智简魔方云管理系统，请稍后重试', null, CloudApiMode::Legacy, connectionFailed: true);
        }

        if ($response->status() === 404) {
            throw new CloudApiException(
                '无法连接智简魔方云管理系统，请检查智简魔方云访问地址是否填写正确（也可能是该地址用的是新版本接口，请把接口代际改成「新版本」）',
                404,
                CloudApiMode::Legacy
            );
        }

        if ($response->status() < 200 || $response->status() >= 300) {
            throw new CloudApiException(
                '智简魔方云登录失败：HTTP 状态码 '.$response->status(),
                $response->status(),
                CloudApiMode::Legacy
            );
        }

        $raw = trim($response->body());
        $decoded = json_decode($raw, true);

        // 代理账号返回 JSON，普通账号返回「带引号的 token 原文」。
        if (is_array($decoded)) {
            $token = $decoded['data']['token'] ?? $decoded['token'] ?? null;
            if (is_string($token) && trim($token) !== '') {
                return trim($token);
            }

            $message = $decoded['msg'] ?? $decoded['error'] ?? null;
            throw new CloudApiException(
                is_string($message) && $message !== '' ? $message : '智简魔方云登录失败：未返回 token',
                $response->status(),
                CloudApiMode::Legacy
            );
        }

        $token = trim($raw, "\" \t\n\r\0\x0B");
        if ($token === '') {
            throw new CloudApiException('智简魔方云登录失败：账号或密码错误', $response->status(), CloudApiMode::Legacy);
        }

        return $token;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     */
    private function dispatch(string $method, string $path, array $payload, array $query, string $token, ?array $receipt = null): Response
    {
        $headers = ['access-token' => $token];
        $url = $this->url($path, $query);
        $startedAt = ($this->clock)();
        $remaining = self::DEFAULT_TIMEOUT_SECONDS;
        // 所有非只读控制请求禁止跟随 3xx：307/308 会把同一写请求转发到未知目标。
        $withoutRedirects = $method !== 'GET';
        // 仅端口转发完整列表与流量概览允许建连前失败时只读重连一次，写操作绝不重放。
        $networkRead = $method === 'GET' && $payload === [] && match ($path) {
            '/net_info' => array_keys($query) === ['host_id'] && is_int($query['host_id']) && $query['host_id'] > 0,
            default => $query === ['list_type' => 'all'] && preg_match('~^/clouds/[1-9][0-9]*/nat_acl$~D', $path) === 1,
        };

        for ($attempt = 1; ; $attempt++) {
            try {
                if ($method === 'GET') {
                    return $this->http()
                        ->withHeaders($headers)
                        ->connectTimeout(self::DEFAULT_CONNECT_TIMEOUT_SECONDS)
                        ->timeout($remaining)
                        ->get($url);
                }

                $request = $this->http()
                    ->withHeaders($headers)
                    ->connectTimeout(self::DEFAULT_CONNECT_TIMEOUT_SECONDS)
                    ->timeout($remaining);
                if ($withoutRedirects) {
                    $request->withoutRedirecting();
                }

                return $request
                    ->withBody(http_build_query($payload), 'application/x-www-form-urlencoded')
                    ->send($method, $url);
            } catch (ConnectionException $exception) {
                $elapsedSeconds = (($this->clock)() - $startedAt) / 1_000_000_000;
                $remaining = self::DEFAULT_TIMEOUT_SECONDS - (int) ceil($elapsedSeconds);
                $retry = $attempt === 1
                    && $networkRead
                    && $remaining >= 2
                    && $this->failedBeforeConnect($method, $url, $exception);

                if (! $retry) {
                    throw new CloudApiException('智简魔方云连接中断或超时，请先核对实例状态', null, CloudApiMode::Legacy, connectionFailed: true);
                }
            }
        }
    }

    /**
     * 方法、目标和底层传输证据必须同时匹配。连接已建立、响应丢失或证据不全均不能重连。
     */
    private function failedBeforeConnect(string $method, string $url, ConnectionException $exception): bool
    {
        $cause = $exception->getPrevious();
        if (! $cause instanceof ConnectException
            || $cause->getRequest()->getMethod() !== $method
            || (string) $cause->getRequest()->getUri() !== $url) {
            return false;
        }
        $info = $cause->getHandlerContext();

        return in_array($info['errno'] ?? null, [7, 28], true)
            && ($info['request_size'] ?? null) === 0
            && in_array($info['size_upload'] ?? null, [0, 0.0], true)
            && ($info['http_code'] ?? null) === 0
            && ($info['redirect_count'] ?? null) === 0
            && in_array($info['connect_time'] ?? null, [0, 0.0], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response, ?array $receipt = null): array
    {
        $raw = $response->body();
        $httpStatus = $response->status();
        $empty = trim($raw) === '';

        // 老接口的写操作（如创建 NAT 转发）成功时会回 HTTP 204 / 空响应体，这不是错误：
        // 补成 `status=200` 的空体，让下游的「是否成功」判断照常通过；非 2xx 的空体仍按失败处理。
        if ($empty) {
            $this->recordReceipt($receipt, 'command', 'empty_body', $httpStatus);
            if ($response->successful()) {
                return ['status' => 200];
            }
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            if (! $empty) {
                $this->recordReceipt($receipt, 'command', 'invalid_json_body', $httpStatus);
            }
            throw new CloudApiException(
                '智简魔方云返回的不是有效 JSON（HTTP '.$httpStatus.'）',
                $httpStatus,
                CloudApiMode::Legacy
            );
        }

        $error = $decoded['error'] ?? null;
        if (is_string($error) && $error !== '') {
            $this->recordReceipt($receipt, 'command', 'error_body', $httpStatus);
            $explicitRejection = $response->successful()
                || ($httpStatus >= 400 && $httpStatus < 500 && ! in_array($httpStatus, [408, 425, 429], true));
            throw new CloudApiException($error, $httpStatus, CloudApiMode::Legacy, explicitRejection: $explicitRejection);
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            $this->recordReceipt($receipt, 'command', 'http_error', $httpStatus);
            $message = $decoded['msg'] ?? null;
            $explicitRejection = $httpStatus >= 400 && $httpStatus < 500
                && ! in_array($httpStatus, [408, 425, 429], true);

            throw new CloudApiException(
                is_string($message) && $message !== ''
                    ? $message
                    : '请求失败,HTTP状态码:'.$httpStatus,
                $httpStatus,
                CloudApiMode::Legacy,
                explicitRejection: $explicitRejection
            );
        }

        $this->recordReceipt($receipt, 'command', 'json_body', $httpStatus);

        return $decoded;
    }

    /**
     * 证书校验走平台默认策略：插件不关闭校验，也不自带 CA。
     */
    private function http(): PendingRequest
    {
        return Http::acceptJson();
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function url(string $path, array $query = []): string
    {
        $base = $this->credentials->baseUrl;

        $url = str_starts_with($path, '/index.php')
            ? $base.$path
            : $base.'/v1'.'/'.ltrim($path, '/');

        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query);
        }

        return $url;
    }
}
