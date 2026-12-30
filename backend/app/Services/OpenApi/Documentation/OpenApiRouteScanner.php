<?php

declare(strict_types=1);

namespace App\Services\OpenApi\Documentation;

use App\Http\Middleware\AuthenticateApiKey;
use Illuminate\Support\Facades\Route;

/**
 * 从 main 当前真实 /api/v2/open 路由扫描公开 API 操作清单。
 *
 * 只收录同时满足 GET/POST、实际挂载 api.key（非 console 模式）的开放路由；
 * 不读取 docs 文件，不包含 fork 私有全集或内部管理/上游路由。
 */
final class OpenApiRouteScanner
{
    private const PREFIX = 'api/v2/open/';

    /** @var array<string, string> */
    private const SUMMARY = [
        'GET /api/v2/open/products' => '查询在售商品列表',
        'GET /api/v2/open/products/{product}' => '查询商品详情',
        'GET /api/v2/open/products/{product}/quotes' => '获取单个商品报价',
        'GET /api/v2/open/products/{product}/purchase-options' => '查询商品选购选项',
        'GET /api/v2/open/products/batch-purchase-options' => '查询批量商品选购选项',
        'GET /api/v2/open/products/reference-prices' => '查询商品参考价',
        'GET /api/v2/open/products/batch-quotes' => '批量获取商品报价',
        'GET /api/v2/open/orders' => '查询订单列表',
        'GET /api/v2/open/orders/{invoice}' => '查询订单详情',
        'POST /api/v2/open/orders' => '创建订单',
        'POST /api/v2/open/orders/{invoice}/pay' => '余额支付订单',
        'GET /api/v2/open/services' => '查询实例列表',
        'GET /api/v2/open/services/{service}' => '查询实例详情',
        'POST /api/v2/open/services/{service}/power' => '提交实例电源操作',
        'POST /api/v2/open/services/{service}/renew' => '续费实例',
        'GET /api/v2/open/balance' => '查询账户余额',
        'GET /api/v2/open/tickets' => '查询工单列表',
        'POST /api/v2/open/tickets' => '创建工单',
        'GET /api/v2/open/batches' => '查询批量任务列表',
        'POST /api/v2/open/batches/power' => '提交批量电源任务',
        'GET /api/v2/open/webhooks' => '查询 Webhook 订阅列表',
        'POST /api/v2/open/webhooks/create' => '创建 Webhook 订阅',
        'GET /api/v2/open/keys/self' => '查询当前密钥信息',
        'POST /api/v2/open/keys/self/disable' => '停用当前密钥',
    ];

    /** @var array<string, array<string, string>> */
    private const CATEGORY_LABELS = [
        'products' => ['zh-CN' => '商品', 'en' => 'Products', 'zh-TW' => '商品', 'zh-HK' => '商品'],
        'orders' => ['zh-CN' => '订单', 'en' => 'Orders', 'zh-TW' => '訂單', 'zh-HK' => '訂單'],
        'services' => ['zh-CN' => '实例', 'en' => 'Services', 'zh-TW' => '實例', 'zh-HK' => '實例'],
        'batches' => ['zh-CN' => '批量任务', 'en' => 'Batch tasks', 'zh-TW' => '批量任務', 'zh-HK' => '批量任務'],
        'webhooks' => ['zh-CN' => 'Webhook', 'en' => 'Webhooks', 'zh-TW' => 'Webhook', 'zh-HK' => 'Webhook'],
        'tickets' => ['zh-CN' => '工单', 'en' => 'Tickets', 'zh-TW' => '工單', 'zh-HK' => '工單'],
        'finance' => ['zh-CN' => '财务', 'en' => 'Finance', 'zh-TW' => '財務', 'zh-HK' => '財務'],
        'keys' => ['zh-CN' => '密钥', 'en' => 'API keys', 'zh-TW' => '密鑰', 'zh-HK' => '密鑰'],
        'general' => ['zh-CN' => '其他', 'en' => 'General', 'zh-TW' => '其他', 'zh-HK' => '其他'],
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public function scan(): array
    {
        $routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            if (! str_starts_with($uri, self::PREFIX)) {
                continue;
            }
            $methods = array_values(array_intersect($route->methods(), ['GET', 'POST']));
            if ($methods === []) {
                continue;
            }
            $scope = $this->apiKeyScope($route->gatherMiddleware());
            if ($scope === false) {
                continue;
            }
            foreach ($methods as $method) {
                $path = '/'.$uri;
                $action = $this->normalizedAction($route->getActionName());
                $routes[] = [
                    'operation_id' => $this->operationId($method, $path),
                    'method' => $method,
                    'path' => $path,
                    'scope' => $scope === '' ? null : $scope,
                    'category_code' => $this->categoryCode($path),
                    'source_hash' => hash('sha256', $method.'|'.$path.'|'.($scope ?: '').'|'.$action),
                    'source_meta' => [
                        'action' => $action,
                        'scope' => $scope === '' ? null : $scope,
                    ],
                    'summary' => self::SUMMARY[$method.' '.$path] ?? ($method === 'GET' ? '查询 ' : '提交 ').$path,
                    'description' => $this->description($method, $path, $scope === '' ? '' : $scope),
                ];
            }
        }
        usort($routes, static fn (array $a, array $b): int => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);
        foreach ($routes as $index => &$item) {
            $item['sort_order'] = $index + 1;
        }
        unset($item);

        return $routes;
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function categoryLabels(): array
    {
        return self::CATEGORY_LABELS;
    }

    /**
     * @param  array<int, string>  $middlewares
     * @return string|false 空串表示仅认证不校验 scope；false 表示不是可发布开放接口路由
     */
    private function apiKeyScope(array $middlewares): string|false
    {
        foreach ($middlewares as $middleware) {
            if (! str_starts_with($middleware, 'api.key') && ! str_starts_with($middleware, AuthenticateApiKey::class)) {
                continue;
            }
            $colon = strpos($middleware, ':');
            if ($colon === false) {
                return '';
            }
            $params = explode(',', substr($middleware, $colon + 1));
            if (in_array('console', $params, true)) {
                return false;
            }
            $domain = trim((string) $params[0]);
            $level = trim((string) ($params[1] ?? 'read'));

            return $domain !== '' ? $domain.':'.$level : '';
        }

        return false;
    }

    private function operationId(string $method, string $path): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(substr($path, strlen('/api/v2/open/')))), '-');

        return 'open-'.strtolower($method).'-'.($slug !== '' ? $slug : 'root');
    }

    /**
     * 归一化路由 handler：控制器路由保留完整 Controller@method 供变更检测；
     * Closure 只记录固定字符串，绝不写入闭包对象 id/序列化随机值。
     */
    private function normalizedAction(string $action): string
    {
        $action = ltrim(trim($action), '\\');
        if ($action === '' || $action === 'Closure') {
            return 'Closure';
        }

        return $action;
    }

    private function categoryCode(string $path): string
    {
        return match (true) {
            str_starts_with($path, '/api/v2/open/products') => 'products',
            str_starts_with($path, '/api/v2/open/orders') => 'orders',
            str_starts_with($path, '/api/v2/open/batches'),
            $path === '/api/v2/open/services/batch-status' => 'batches',
            str_starts_with($path, '/api/v2/open/webhooks') => 'webhooks',
            str_starts_with($path, '/api/v2/open/services') => 'services',
            str_starts_with($path, '/api/v2/open/tickets') => 'tickets',
            str_starts_with($path, '/api/v2/open/balance'),
            str_starts_with($path, '/api/v2/open/finance') => 'finance',
            str_starts_with($path, '/api/v2/open/keys') => 'keys',
            default => 'general',
        };
    }

    private function description(string $method, string $path, string $scope): string
    {
        $access = $scope !== '' ? "需要密钥具备 {$scope} 权限。" : '需要有效 API 密钥。';
        $effect = $method === 'GET'
            ? '只读查询；请勿在此接口提交修改类参数。'
            : '会修改账户资源或创建账单，调用前请核对参数并遵守幂等/确认要求。';

        return "调用开放接口 {$method} {$path}。{$access}{$effect}";
    }
}
