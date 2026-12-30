<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 开发者控制台在线调试票据（只读 GET 白名单）。
 *
 * - 仅 debug_enabled=true 且 OpenAPI 开启时签发；
 * - 绑定 userId + keyId + 规范化模板路径 + 实际请求路径 + IP + 已发布 release + scope；
 * - 45 秒 TTL、单次消费（缓存互斥 pull）；
 * - 仅允许当前主树真实存在的只读 GET 操作白名单；写操作/未发布操作默认拒绝；
 * - 与 Round5 console 模式完全独立：console 忽略 Bearer，debug 票据不用于 console。
 */
final class DebugTicket
{
    public const PREFIX = 'debug.';

    public const TTL_SECONDS = 45;

    public function __construct(
        private readonly OpenApiDocumentationService $docs,
        private readonly OpenApiConfig $config,
        private readonly ApiKeyService $keys,
    ) {}

    /**
     * 从当前已发布 release 的公开 READ 操作动态派生可调试白名单。
     *
     * 仅 GET + scope 以 :read 结尾的公开 snapshot 操作；无 scope 的 GET 只允许
     * 已知只读的 keys/self。隐藏、未发布、写操作、内部管理/console 永远不会进入。
     * 至少存在已发布 release 才能签发（调用方先 currentRelease，无发布直接 404）。
     *
     * @return array<string, string> 模板 path => 密钥所需 scope domain（空串为仅认证）
     */
    public function allowedReads(?object $release = null): array
    {
        $release ??= $this->docs->currentRelease();
        $snapshot = $this->docs->snapshotOfRelease($release);
        $reads = [];
        foreach ((array) ($snapshot['operations'] ?? []) as $operation) {
            $method = strtoupper((string) ($operation['method'] ?? ''));
            $path = (string) ($operation['path'] ?? '');
            $scope = $operation['scope'] ?? null;
            if ($method !== 'GET'
                || preg_match('~\A/api/v2/open/[a-zA-Z0-9_{}-]+(?:/[a-zA-Z0-9_{}-]+)*\z~D', $path) !== 1) {
                continue;
            }
            if (is_string($scope) && str_ends_with($scope, ':read')) {
                $domain = substr($scope, 0, -5);
                if (preg_match('/\A[a-z][a-z0-9_]*\z/', $domain) === 1) {
                    $reads[$path] = $domain;
                }
            } elseif ($path === '/api/v2/open/keys/self' && ($scope === null || $scope === '')) {
                // 仅认证不校验业务 scope 的已知只读自身密钥查询。
                $reads[$path] = '';
            }
        }
        ksort($reads);

        return $reads;
    }

    /**
     * 将具体请求路径匹配到派生白名单模板（动态段仅允许正整数编号）。
     *
     * @param  array<string, string>|null  $reads
     * @return array{template: string, scope: string}|null
     */
    public function templateFor(string $path, ?array $reads = null): ?array
    {
        $reads ??= $this->allowedReads();
        foreach ($reads as $template => $scope) {
            $parts = preg_split('/\{[a-z_]+\}/', $template);
            if (! is_array($parts)) {
                continue;
            }
            $pattern = implode('[1-9][0-9]{0,17}', array_map(
                static fn (string $part): string => preg_quote($part, '~'),
                $parts
            ));
            if (preg_match('~\A'.$pattern.'\z~D', $path) === 1) {
                return ['template' => $template, 'scope' => $scope];
            }
        }

        return null;
    }

    /**
     * 登录用户 + 当前启用/未过期/scope/IP 合规的 API key + 当前已发布 release 一致时签发票据。
     */
    public function issue(int $userId, int $keyId, string $path, int $releaseNo, string $ip): string
    {
        if (! $this->config->enabled() || ! $this->config->debugEnabled()) {
            throw new BusinessException('开放接口在线调试未开启', 40300, 403);
        }
        if ($path === '' || $path[0] !== '/' || str_contains($path, '?') || str_contains($path, '#')) {
            throw new BusinessException('调试路径无效', 42200, 422);
        }
        $release = $this->docs->currentRelease();
        if ($releaseNo !== (int) $release->release_no) {
            throw new BusinessException('文档版本已变化，请刷新后重试', 40900, 409);
        }
        $reads = $this->allowedReads($release);
        $match = $this->templateFor($path, $reads);
        if (! $match) {
            throw new BusinessException('此接口未发布、已隐藏或不允许在线调试', 40300, 403);
        }

        $key = $this->keys->activeOwnedKey($userId, $keyId);
        if ($match['scope'] !== '') {
            $this->keys->assertScope($key, $match['scope'], 'read');
        }
        $this->keys->assertIpAllowed($key, $ip);

        $ticket = self::PREFIX.Str::random(48);
        $grant = [
            'template' => $match['template'],
            'scope' => $match['scope'],
            'userId' => $userId,
            'keyId' => $keyId,
            'path' => $path,
            'ip' => $ip,
            'release_id' => (int) $release->release_id,
            'release_no' => (int) $release->release_no,
        ];
        if (! Cache::put($this->cacheKey($ticket), $grant, self::TTL_SECONDS)) {
            throw new BusinessException('暂时无法授权在线调试', 50300, 503);
        }

        return $ticket;
    }

    /**
     * 认证中间件调用：原子消费票据并严格校验请求，返回仍有效的 ApiKey。
     */
    public function consume(string $ticket, Request $request, string $domain, string $level): ApiKey
    {
        $cacheKey = $this->cacheKey($ticket);
        $grant = Cache::lock($cacheKey.':use', 10)->get(fn () => Cache::pull($cacheKey));
        $path = '/'.$request->path();
        $routeTemplate = $request->route()?->uri();
        $currentRelease = null;
        try {
            $currentRelease = $this->docs->currentRelease();
        } catch (BusinessException) {
            // 发布版本消失/未发布视为票据失效。
        }
        $currentReads = $currentRelease ? $this->allowedReads($currentRelease) : [];
        $grantTemplate = is_array($grant) ? (string) ($grant['template'] ?? '') : '';
        if (! is_array($grant)
            || $request->getRealMethod() !== 'GET' || ! $request->isMethod('GET')
            || ! $this->config->enabled() || ! $this->config->debugEnabled()
            || ($grant['template'] ?? null) !== (is_string($routeTemplate) ? '/'.$routeTemplate : null)
            || ($grant['path'] ?? null) !== $path
            || ($grant['ip'] ?? null) !== $request->ip()
            || ($grant['scope'] ?? null) !== $domain
            || $level !== 'read'
            || ($currentReads[$grantTemplate] ?? '__missing__') !== $domain
            || ! $currentRelease
            || (int) ($grant['release_id'] ?? 0) !== (int) $currentRelease->release_id) {
            throw new BusinessException('调试授权已失效，请重新发送请求', 40100, 401);
        }
        try {
            return $this->keys->activeOwnedKey((int) $grant['userId'], (int) $grant['keyId']);
        } catch (BusinessException) {
            throw new BusinessException('调试授权已失效，请重新发送请求', 40100, 401);
        }
    }

    private function cacheKey(string $ticket): string
    {
        return 'open-api:debug:'.hash('sha256', $ticket);
    }
}
