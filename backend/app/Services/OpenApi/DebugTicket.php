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

    /** 当前 main 真实只读 GET 开放接口白名单（模板 => 密钥所需 read scope；空串为仅认证）。 */
    public const READS = [
        '/api/v2/open/balance' => 'finance',
        '/api/v2/open/batches' => 'batches',
        '/api/v2/open/batches/{batch}' => 'batches',
        '/api/v2/open/batches/{batch}/items' => 'batches',
        '/api/v2/open/keys/self' => '',
        '/api/v2/open/orders' => 'orders',
        '/api/v2/open/orders/{invoice}' => 'orders',
        '/api/v2/open/products' => 'products',
        '/api/v2/open/products/batch-purchase-options' => 'products',
        '/api/v2/open/products/batch-quotes' => 'products',
        '/api/v2/open/products/reference-prices' => 'products',
        '/api/v2/open/products/{product}' => 'products',
        '/api/v2/open/products/{product}/purchase-options' => 'products',
        '/api/v2/open/products/{product}/quotes' => 'products',
        '/api/v2/open/services' => 'services',
        '/api/v2/open/services/batch-status' => 'batch_status',
        '/api/v2/open/services/{service}' => 'services',
        '/api/v2/open/services/{service}/flow-packages' => 'services',
        '/api/v2/open/services/{service}/reinstall-options' => 'services',
        '/api/v2/open/services/{service}/renewals' => 'services',
        '/api/v2/open/services/{service}/upgrades' => 'services',
        '/api/v2/open/tickets' => 'tickets',
        '/api/v2/open/tickets/{ticket}' => 'tickets',
        '/api/v2/open/tickets/{ticket}/replies' => 'tickets',
        '/api/v2/open/webhooks' => 'webhooks',
        '/api/v2/open/webhooks/events' => 'webhooks',
        '/api/v2/open/webhooks/{webhook}' => 'webhooks',
        '/api/v2/open/webhooks/{webhook}/deliveries' => 'deliveries',
        '/api/v2/open/webhooks/{webhook}/deliveries/{delivery}' => 'deliveries',
    ];

    public function __construct(
        private readonly OpenApiDocumentationService $docs,
        private readonly OpenApiConfig $config,
        private readonly ApiKeyService $keys,
    ) {}

    /**
     * 将具体请求路径匹配到白名单模板（动态段仅允许正整数编号）。
     *
     * @return array{template: string, scope: string}|null
     */
    public function templateFor(string $path): ?array
    {
        foreach (self::READS as $template => $scope) {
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
        $match = $this->templateFor($path);
        if (! $match) {
            throw new BusinessException('此接口不允许在线调试', 40300, 403);
        }
        $release = $this->docs->currentRelease();
        if ($releaseNo !== (int) $release->release_no) {
            throw new BusinessException('文档版本已变化，请刷新后重试', 40900, 409);
        }
        $operation = $this->docs->publishedOperation('GET', $match['template'], $release);
        if (! $operation) {
            throw new BusinessException('此接口尚未发布或不允许在线调试', 40300, 403);
        }
        $expectedScope = $match['scope'] === '' ? '' : $match['scope'].':read';
        if ((string) ($operation['scope'] ?? '') !== $expectedScope) {
            throw new BusinessException('此接口 scope 与调试白名单不一致', 40300, 403);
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
        if (! is_array($grant)
            || $request->getRealMethod() !== 'GET' || ! $request->isMethod('GET')
            || ! $this->config->enabled() || ! $this->config->debugEnabled()
            || ($grant['template'] ?? null) !== (is_string($routeTemplate) ? '/'.$routeTemplate : null)
            || ($grant['path'] ?? null) !== $path
            || ($grant['ip'] ?? null) !== $request->ip()
            || ($grant['scope'] ?? null) !== $domain
            || $level !== 'read'
            || (self::READS[$grant['template']] ?? null) !== $domain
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
