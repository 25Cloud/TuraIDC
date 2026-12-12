<?php

declare(strict_types=1);

namespace App\Services\Upstream\Drivers\HostingPanelApi;

use App\Exceptions\BusinessException;
use App\Models\Supplier;
use App\Services\Upstream\Contracts\ProvidesConsoleAccess;
use App\Services\Upstream\Contracts\ProvidesConsoleCatalog;
use App\Services\Upstream\Contracts\ProvidesConsoleNetwork;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\Contracts\ProvidesConsoleSecurity;
use App\Services\Upstream\Contracts\ProvidesHostSuspension;
use App\Services\Upstream\Contracts\ProvidesProvisioning;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\Contracts\ProvidesScheduledAuthRefresh;
use App\Services\Upstream\Contracts\ProvidesStatusSync;
use App\Services\Upstream\Contracts\ProvidesSupplierBalance;
use App\Services\Upstream\Drivers\HostingPanelApi\Concerns\HandlesApiConfigOptions;
use App\Services\Upstream\Drivers\HostingPanelApi\Concerns\HandlesCatalogNormalization;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\Support\CloudConfigTemplate;
use App\Services\Upstream\Support\WebSessionCookieParser;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class HostingPanelApiTransport implements ProvidesConsoleAccess, ProvidesConsoleCatalog, ProvidesConsoleNetwork, ProvidesConsoleRuntime, ProvidesConsoleSecurity, ProvidesHostSuspension, ProvidesProvisioning, ProvidesRenewal, ProvidesScheduledAuthRefresh, ProvidesStatusSync, ProvidesSupplierBalance
{
    use HandlesApiConfigOptions, HandlesCatalogNormalization;

    private const DEFAULT_JWT_CACHE_TTL_SECONDS = 1800;

    private const MIN_JWT_CACHE_TTL_SECONDS = 300;

    private const MAX_JWT_CACHE_TTL_SECONDS = 7200;

    private const DNS_CACHE_TTL_SECONDS = 300;

    private const DEFAULT_DNS_RESOLVER_TIMEOUT_SECONDS = 3;

    /**
     * 单个上游请求的硬上限（秒）。
     *
     * 线上曾把 idc.hosting_panel_api.timeout 配成 900 秒，而上游日志里确实出现过
     * 182 秒、138 秒级别的调用。问题在于 php-fpm 的 request_terminate_timeout 只有
     * 100 秒：上游一旦卡住，PHP worker 会被占满整整 100 秒再被强杀，200 个 worker
     * 只需 200 个这样的请求就足以让整站 502。
     *
     * 上游正常响应在 2 秒量级，60 秒已经能覆盖全部慢响应；超过 60 秒基本就是对方
     * 挂了，早点失败让用户重试要好过拖死 worker。所以这里做硬钳制，配置文件写多大
     * 都不会超过本值。
     */
    private const MAX_REQUEST_TIMEOUT_SECONDS = 60;

    /**
     * 上游响应日志的分级阈值（毫秒）。
     *
     * 定时任务每天对本类发起数万次调用，每次都在 INFO 级别写完整响应摘要，
     * 实测把生产 laravel.log 顶到 1.2GB 单文件（占日志体积的绝大部分），
     * 既拖慢写盘也让真正的错误淹没在噪声里。现在：
     * - 2xx 且耗时低于该阈值：降到 debug（生产 LOG_LEVEL=info 时不落盘）；
     * - 4xx/5xx 或耗时超过该阈值：升级为 warning 并保留完整响应摘要。
     * 排查「上游到底返回了什么」时把 LOG_LEVEL 调成 debug 即可恢复全量。
     */
    private const SLOW_UPSTREAM_LOG_MS = 2000;

    /**
     * 边缘网关频次限制的业务错误码。
     *
     * 与普通接口失败（50000）分开，批量同步据此判定"该供应商本轮熔断"——
     * 限流期间继续逐台重试只会延长封禁窗口。
     */
    public const ERROR_EDGE_RATE_LIMITED = 42900;

    private const CONFIG_OPTION_FIELD_MAP = [
        1 => null,
        2 => null,
        3 => null,
        4 => 'ip_num',
        5 => 'os',
        6 => 'cpu',
        7 => 'cpu',
        8 => 'memory',
        9 => 'memory',
        10 => 'bw',
        11 => 'bw',
        12 => 'area',
        13 => 'system_disk_size',
        14 => 'system_disk_size',
        // 15 是 QuantityStage（数量-阶段计费），属于区间型，不能当无意义项。
        15 => 'quantity',
        16 => 'cpu',
        17 => 'memory',
        18 => 'bw',
        19 => 'system_disk_size',
        // 20 是 RadioLevelLinkAge（单选框-层级联动），交给 option_name 判定具体字段。
        20 => null,
    ];

    private const RANGE_OPTION_TYPES = [4, 7, 9, 11, 14, 15, 16, 17, 18, 19];

    /**
     * option_type 无法区分同义字段时的显示名兜底别名（键为小写关键词）。
     *
     * option_type 1/2/3 是通用下拉/单选/是非，CPU、内存等字段同样可能用这些
     * 通用编号建项，只能靠 option_name 的 key 或显示名判定。命中顺序按定义
     * 顺序，先具体后宽泛，避免「上行带宽」被「带宽」抢先匹配。
     */
    private const CONFIG_OPTION_FIELD_ALIASES = [
        '处理器' => 'cpu',
        '核心' => 'cpu',
        'cpu' => 'cpu',
        '内存' => 'memory',
        'ram' => 'memory',
        'memory' => 'memory',
        '上行' => 'out_bw',
        '下行' => 'in_bw',
        '带宽' => 'bw',
        '流量' => 'flow_limit',
        '系统盘' => 'system_disk_size',
        '数据盘' => 'data_disk_size',
        '硬盘' => 'system_disk_size',
        '存储' => 'system_disk_size',
        '数据中心' => 'area',
        '机房' => 'area',
        '操作系统' => 'os',
        '系统' => 'os',
        'ip数量' => 'ip_num',
        'ip个数' => 'ip_num',
        'ip' => 'ip_num',
    ];

    private const CONFIG_PRICING_CYCLE_MAP = [
        'hour' => 'hour',
        'day' => 'day',
        'ontrial' => 'ontrial',
        'monthly' => 'monthly',
        'quarterly' => 'quarterly',
        'semiannually' => 'semiannually',
        'annually' => 'annually',
        'biennially' => 'biennially',
        'triennially' => 'triennially',
        'fourly' => 'fourly',
        'fively' => 'fively',
        'sixly' => 'sixly',
        'sevenly' => 'sevenly',
        'eightly' => 'eightly',
        'ninely' => 'ninely',
        'tenly' => 'tenly',
        'onetime' => 'one_time',
        'one_time' => 'one_time',
    ];

    /**
     * api/product/proinfo 批量库存查询的单批 id 数。
     *
     * 实测上游对 pids 在 10/50/100/200 个时都精确返回全量。200 个 id 的查询串约 2.4KB，
     * 距 Nginx 默认 8KB 请求行上限仍有三倍余量；放大到 500 个会逼近 6KB，商品最多的上游
     * 600+ 个一次传完则接近或超出上限，有被网关截断的风险。也不能沿用 /v1 路径的
     * chunkSize=8：那会把批量查询的请求量放大 25 倍。
     */
    private const PROINFO_STOCK_QUERY_CHUNK_SIZE = 200;

    private array $serviceConfig;

    public function __construct(
        private readonly ?WebSessionCookieParser $webSessionCookieParser = null,
    ) {
        $defaultConfig = config('idc.hosting_panel_api', []);
        $this->serviceConfig = [
            'user_agent' => (string) ($defaultConfig['user_agent'] ?? 'mozilla/5.0 (compatible; msie 5.01; windows nt 5.0)'),
            'ssl_verify' => $this->normalizeBoolean($defaultConfig['ssl_verify'] ?? true),
            'ca_bundle' => (string) ($defaultConfig['ca_bundle'] ?? ''),
            'allowed_hosts' => array_values(array_filter(array_map(
                static fn (string $item): string => strtolower(trim($item)),
                explode(',', (string) ($defaultConfig['allowed_hosts'] ?? ''))
            ))),
            'jwt_cache_store' => trim((string) ($defaultConfig['jwt_cache_store'] ?? 'redis')) ?: 'redis',
            'dns_resolver_timeout' => max(
                (int) ($defaultConfig['dns_resolver_timeout'] ?? self::DEFAULT_DNS_RESOLVER_TIMEOUT_SECONDS),
                1
            ),
            'timeout' => min(max((int) ($defaultConfig['timeout'] ?? 30), 1), self::MAX_REQUEST_TIMEOUT_SECONDS),
            'connect_timeout' => min(max((int) ($defaultConfig['connect_timeout'] ?? 10), 1), self::MAX_REQUEST_TIMEOUT_SECONDS),
        ];
    }

    /**
     * 使用供应商 API 账号登录上游主机面板，获取 JWT。
     */
    public function login(Supplier $supplier): string
    {
        $cacheKey = $this->jwtCacheKey($supplier);
        $cachedJwt = trim((string) $this->jwtCache()->get($cacheKey, ''));

        if ($cachedJwt !== '') {
            return $cachedJwt;
        }

        $startedAt = microtime(true);
        $response = $this->loginResponse($supplier);
        $jwt = trim((string) ($response['jwt'] ?? ''));

        if ($jwt === '') {
            $this->safeLog('warning', '[主机面板接口] JWT响应缺少会话', [
                'supplier_id' => $supplier->id,
                'response' => $this->summarizeLogResponse($response),
            ]);

            throw new BusinessException('供应商接口认证失败，请检查接口配置', 42200);
        }

        $ttlSeconds = $this->resolveJwtCacheTtlSeconds($jwt);
        $this->jwtCache()->put($cacheKey, $jwt, now()->addSeconds($ttlSeconds));

        $this->safeLog('info', '[主机面板接口] JWT缓存写入', [
            'supplier_id' => $supplier->id,
            'cache_store' => $this->serviceConfig['jwt_cache_store'],
            'ttl_seconds' => $ttlSeconds,
            'duration_ms' => $this->elapsedMilliseconds($startedAt),
        ]);

        return $jwt;
    }

    /**
     * 强制刷新 JWT（忽略缓存，重新登录上游）。
     */
    public function refreshJwt(Supplier $supplier): string
    {
        $cacheKey = $this->jwtCacheKey($supplier);
        $this->jwtCache()->forget($cacheKey);

        $startedAt = microtime(true);
        $response = $this->loginResponse($supplier);
        $jwt = trim((string) ($response['jwt'] ?? ''));

        if ($jwt === '') {
            $this->safeLog('warning', '[主机面板接口] JWT刷新响应缺少会话', [
                'supplier_id' => $supplier->id,
                'response' => $this->summarizeLogResponse($response),
            ]);

            throw new BusinessException('供应商接口认证刷新失败，请稍后重试', 42200);
        }

        $ttlSeconds = $this->resolveJwtCacheTtlSeconds($jwt);
        $this->jwtCache()->put($cacheKey, $jwt, now()->addSeconds($ttlSeconds));

        $this->safeLog('info', '[主机面板接口] JWT强制刷新', [
            'supplier_id' => $supplier->id,
            'cache_store' => $this->serviceConfig['jwt_cache_store'],
            'ttl_seconds' => $ttlSeconds,
            'duration_ms' => $this->elapsedMilliseconds($startedAt),
        ]);

        return $jwt;
    }

    /**
     * 使用供应商 API 账号登录上游主机面板，返回完整响应体。
     */
    public function loginResponse(Supplier $supplier): array
    {
        // 密钥缺省即拒绝：账号或密钥为空时上游登录必然失败，与其等上游返回
        // 认证错误再转译，不如在出口处直接给出可定位的中文提示。
        if (trim((string) $supplier->api_username) === '' || trim((string) $supplier->api_key) === '') {
            throw new BusinessException('供应商接口账号或密钥未配置，请先补全供应商凭据', 42200);
        }

        return $this->request($supplier, 'POST', '/v1/login_api', [
            'account' => (string) $supplier->api_username,
            'password' => (string) $supplier->api_key,
        ]);
    }

    /**
     * 获取上游账号基础资料。
     */
    public function getUserProfile(Supplier $supplier): array
    {
        $response = $this->get($supplier, '/v1/user', $this->login($supplier));
        $data = $response['data'] ?? null;

        if (! is_array($data) || ! isset($data['client']) || ! is_array($data['client'])) {
            throw new BusinessException((string) ($response['msg'] ?? '获取会员基础资料失败'), 42200);
        }

        return $data;
    }

    /**
     * 获取上游账号余额。
     */
    public function getBalance(Supplier $supplier): array
    {
        $response = $this->getUserProfile($supplier);
        $client = $response['client'];

        return [
            'balance' => (string) ($client['credit'] ?? '0.00'),
            'client' => $client,
            'country' => is_array($response['country'] ?? null) ? $response['country'] : [],
        ];
    }

    public function getHostRenewInfo(Supplier $supplier, int $hostId, ?string $billingCycle = null): array
    {
        $jwt = $this->login($supplier);
        $query = [];

        if ($billingCycle !== null && trim($billingCycle) !== '') {
            $query['billingcycle'] = trim($billingCycle);
        }

        return $this->get($supplier, "/v1/hosts/{$hostId}/renew", $jwt, $query);
    }

    public function renewHost(Supplier $supplier, int $hostId, string $billingCycle): array
    {
        $jwt = $this->login($supplier);

        return $this->post($supplier, "/v1/hosts/{$hostId}/renew", [
            'billingcycle' => trim($billingCycle),
        ], $jwt);
    }

    public function getHostDetail(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->get($supplier, "/v1/hosts/{$hostId}", $resolvedJwt);
    }

    /**
     * 暂停上游主机（模块功能 suspend）。
     */
    public function suspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->put($supplier, "/v1/hosts/{$hostId}/module/suspend", [], $resolvedJwt);
    }

    /**
     * 解除暂停上游主机（模块功能 unsuspend）。
     */
    public function unsuspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->put($supplier, "/v1/hosts/{$hostId}/module/unsuspend", [], $resolvedJwt);
    }

    public function getHostUpgradeConfigOptions(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);
        $response = $this->get($supplier, "/v1/hosts/{$hostId}/actions/upgradeconfig", $resolvedJwt);
        $payload = $this->extractResponsePayload($response);

        return [
            'response' => $response,
            'payload' => $payload,
            'currency' => is_array($payload['currency'] ?? null) ? $payload['currency'] : [],
            'options' => $this->normalizeHostUpgradeConfigOptions(
                is_array($payload['host'] ?? null) ? $payload['host'] : []
            ),
        ];
    }

    public function previewHostConfigUpgrade(Supplier $supplier, int $hostId, array $configOption, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->post($supplier, "/v1/hosts/{$hostId}/actions/upgradeconfig", [
            'configoption' => $configOption,
        ], $resolvedJwt);
    }

    public function checkoutHostConfigUpgrade(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->post($supplier, "/v1/hosts/{$hostId}/actions/upgradeconfig/checkout", [], $resolvedJwt);
    }

    public function getHostUpgradePromoPreview(Supplier $supplier, int $hostId, string $promoCode, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->put($supplier, "/v1/hosts/{$hostId}/actions/upgradeconfig/promo", [
            'promo_code' => trim($promoCode),
        ], $resolvedJwt);
    }

    public function removeHostUpgradePromoCode(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->request($supplier, 'DELETE', "/v1/hosts/{$hostId}/actions/upgradeconfig/promo", [], $resolvedJwt);
    }

    public function getHostUpgradeOptions(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->get($supplier, "/v1/hosts/{$hostId}/actions/upgrade", $resolvedJwt);
    }

    public function previewHostUpgrade(Supplier $supplier, int $hostId, int $productId, string $billingCycle, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->post($supplier, "/v1/hosts/{$hostId}/actions/upgrade", [
            'product_id' => $productId,
            'billingcycle' => trim($billingCycle),
        ], $resolvedJwt);
    }

    public function applyHostUpgradePromoCode(Supplier $supplier, int $hostId, string $promoCode, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->put($supplier, "/v1/hosts/{$hostId}/actions/upgrade/promo", [
            'promo_code' => trim($promoCode),
        ], $resolvedJwt);
    }

    public function checkoutHostUpgrade(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);

        return $this->post($supplier, "/v1/hosts/{$hostId}/actions/upgrade/checkout", [], $resolvedJwt);
    }

    /**
     * 通过上游客户端面板的 servicedetail?action=flowpacket 页面购买流量包。
     * 部分上游仍保留 /dcim/buy_flow_packet 接口，因此页面动作失败时保留旧接口回退。
     */
    public function buyFlowPacket(Supplier $supplier, string $rootUrl, int $flowPacketId, int $hostId, ?string $jwt = null): array
    {
        $resolvedJwt = $jwt !== null && trim($jwt) !== '' ? trim($jwt) : '';
        $headers = [];

        if ($resolvedJwt === '') {
            $webSessionCookie = $this->resolveSupplierWebSessionCookie($supplier);
            if ($webSessionCookie !== '') {
                $headers[] = 'Cookie: '.$webSessionCookie;
            } else {
                $resolvedJwt = $this->login($supplier);
            }
        }

        $rootUrl = rtrim($rootUrl, '/');
        $payload = [
            'flow_packet_id' => $flowPacketId,
            'service_id' => $hostId,
            'id' => $hostId,
        ];

        $pageUrl = $rootUrl.'/servicedetail?'.http_build_query([
            'id' => $hostId,
            'action' => 'flowpacket',
        ]);

        $pageResponse = $this->post($supplier, $pageUrl, $payload, $resolvedJwt !== '' ? $resolvedJwt : null, $headers);
        if ((int) ($pageResponse['code'] ?? -1) === 0) {
            return $pageResponse;
        }

        $url = $rootUrl.'/dcim/buy_flow_packet';

        $legacyResponse = $this->post($supplier, $url, $payload, $resolvedJwt !== '' ? $resolvedJwt : null, $headers);
        if ((int) ($legacyResponse['code'] ?? -1) === 0) {
            return $legacyResponse;
        }

        return $pageResponse;
    }

    public function post(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
    {
        return $this->request($supplier, 'POST', $uri, $payload, $jwt, $headers, $query);
    }

    public function get(Supplier $supplier, string $uri, ?string $jwt = null, array $query = [], array $headers = []): array
    {
        return $this->request($supplier, 'GET', $uri, [], $jwt, $headers, $query);
    }

    public function getText(Supplier $supplier, string $uri, ?string $jwt = null, array $query = [], array $headers = []): string
    {
        return $this->requestText($supplier, 'GET', $uri, [], $jwt, $headers, $query);
    }

    public function parallelGet(Supplier $supplier, array $requests, ?string $jwt = null, array $headers = []): array
    {
        $baseUrl = $this->resolveSupplierBaseUrl($supplier);

        if ($baseUrl === '') {
            throw new BusinessException('供应商接口地址未配置', 42200);
        }

        $jwt = $jwt !== null && trim($jwt) !== ''
            ? trim($jwt)
            : $this->login($supplier);
        $requestHeaders = $this->buildHeaders($jwt, $headers);
        $headerMap = $this->buildHeaderMap($requestHeaders);
        $httpOptions = $this->buildHttpClientOptions();
        $requestsByAlias = [];

        foreach ($requests as $key => $request) {
            $rawAlias = is_string($key) ? $key : (string) ($request['key'] ?? $key);
            $alias = (string) $rawAlias;
            $query = is_array($request['query'] ?? null) ? $request['query'] : [];
            $urlsAlias = $this->normalizePoolAlias($alias);
            $requestsByAlias[$alias] = [
                'pool_alias' => $urlsAlias,
                'url' => $this->buildUrl($baseUrl, (string) ($request['uri'] ?? ''), $query),
                'connect_timeout' => max((int) ($request['connect_timeout'] ?? $this->serviceConfig['connect_timeout']), 1),
                // 批量请求允许调用方按请求覆盖超时，但同样受全局硬上限约束，
                // 避免某个调用点写出比 php-fpm request_terminate_timeout 更大的值。
                'timeout' => min(
                    max((int) ($request['timeout'] ?? $this->serviceConfig['timeout']), 1),
                    self::MAX_REQUEST_TIMEOUT_SECONDS
                ),
            ];
        }

        $startedAt = microtime(true);
        $responses = Http::pool(function (Pool $pool) use ($requestsByAlias, $headerMap, $httpOptions) {
            $pendingRequests = [];

            foreach ($requestsByAlias as $requestMeta) {
                $request = $pool->as($requestMeta['pool_alias'])
                    ->withHeaders($headerMap)
                    ->connectTimeout((int) $requestMeta['connect_timeout'])
                    ->timeout((int) $requestMeta['timeout'])
                    ->withOptions($httpOptions);

                if ($this->serviceConfig['user_agent'] !== '') {
                    $request = $request->withUserAgent($this->serviceConfig['user_agent']);
                }

                $pendingRequests[] = $request->get($requestMeta['url']);
            }

            return $pendingRequests;
        });

        $normalized = [];
        $errors = [];
        $statusCodes = [];

        foreach ($requestsByAlias as $alias => $requestMeta) {
            $response = $responses[$requestMeta['pool_alias']] ?? null;
            $decoded = [];
            $error = '';
            $status = 0;
            $contentType = '';

            if ($response instanceof Response) {
                $status = $response->status();
                $body = trim((string) $response->body(), "\xEF\xBB\xBF");
                $contentType = trim((string) $response->header('Content-Type', ''));
                $decoded = json_decode($body, true);

                if (! is_array($decoded)) {
                    $decoded = [];
                    $error = $this->buildInvalidJsonMessage($status, $contentType, $body);
                }
            } elseif ($response instanceof \Throwable) {
                $error = '并发请求连接失败：'.$response->getMessage();
            } else {
                $error = '并发请求未返回有效响应';
            }

            if ($status === 401 && $jwt !== null && trim($jwt) !== '') {
                $this->forgetJwtCache($supplier);
            }

            $normalized[$alias] = [
                'status_code' => $status,
                'response' => $decoded,
                'error' => $error,
                'content_type' => $contentType,
            ];
            $statusCodes[$alias] = $status;
            if ($error !== '') {
                $errors[$alias] = $error;
            }
        }

        $totalMs = $this->elapsedMilliseconds($startedAt);

        // 此前这里把状态码与错误收进 $statusCodes/$errors/$logContext 后直接丢弃，
        // 并发请求失败在日志里一点痕迹都没有（串行路径有「接口响应」兜底，并发没有）。
        // 现在只在出现错误或整批偏慢时记一条，正常快批不增加日志体积。
        if ($errors !== [] || $totalMs >= self::SLOW_UPSTREAM_LOG_MS) {
            $this->safeLog('warning', '[主机面板接口] 并发请求存在失败或整体偏慢', [
                'supplier_id' => $supplier->id,
                'count' => count($requestsByAlias),
                'duration_ms' => $totalMs,
                'status_codes' => $statusCodes,
                'error_count' => count($errors),
                'errors' => array_slice($errors, 0, 5, true),
            ]);
        }

        return $normalized;
    }

    private function normalizePoolAlias(string $alias): string
    {
        $trimmed = trim($alias);

        if ($trimmed === '') {
            return 'request_'.bin2hex(random_bytes(4));
        }

        return preg_match('/^\d+$/', $trimmed) === 1
            ? 'request_'.$trimmed
            : $trimmed;
    }

    public function put(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
    {
        return $this->request($supplier, 'PUT', $uri, $payload, $jwt, $headers, $query);
    }

    public function delete(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
    {
        return $this->request($supplier, 'DELETE', $uri, $payload, $jwt, $headers, $query);
    }

    public function requestText(
        Supplier $supplier,
        string $method,
        string $uri,
        array|string $payload = [],
        ?string $jwt = null,
        array $headers = [],
        array $query = []
    ): string {
        $baseUrl = $this->resolveSupplierBaseUrl($supplier);

        if ($baseUrl === '') {
            throw new BusinessException('供应商接口地址未配置', 42200);
        }

        $jwt = $this->resolveRequestJwt($supplier, $jwt, $uri, $headers);
        $method = strtoupper(trim($method));
        $url = $this->buildUrl(
            $baseUrl,
            $uri,
            $method === 'GET' ? array_merge($query, is_array($payload) ? $payload : []) : $query
        );
        $requestHeaders = $this->buildHeaders($jwt, $headers);
        $body = $this->buildRequestBody($method, $payload);

        $startedAt = microtime(true);
        $context = stream_context_create($this->buildContextOptions($method, $requestHeaders, $body));
        error_clear_last();
        $output = @file_get_contents($url, false, $context);
        $lastError = error_get_last();
        // $http_response_header 只在 HTTP 包装器真正建立连接后于当前作用域生成；
        // 连接被拒、DNS 解析失败、超时等情况下它根本不存在，裸 is_array() 会触发
        // "Undefined variable" 警告并被 Laravel 错误处理器转成 ErrorException，
        // 从而把真实网络错误（如 Could not resolve host）整个吞掉。
        $responseHeaders = is_array($http_response_header ?? null) ? $http_response_header : [];
        $httpCode = $this->resolveHttpCode($responseHeaders);

        if ($output === false) {
            $this->safeLog('error', '[主机面板接口] 文本接口请求失败', [
                'supplier_id' => $supplier->id,
                'method' => $method,
                'url' => $this->maskUrlForLog($url),
                'http_code' => $httpCode,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
                'error' => $lastError['message'] ?? 'unknown error',
            ]);

            throw new BusinessException('供应商接口请求失败，请稍后重试或联系管理员', 50000);
        }

        if ($this->shouldForgetJwtCacheForResponse($httpCode, null, $jwt)) {
            $this->forgetJwtCache($supplier);
        }

        $durationMs = $this->elapsedMilliseconds($startedAt);
        $this->logUpstreamResponse(
            '[主机面板接口] 文本接口响应',
            [
                'supplier_id' => $supplier->id,
                'method' => $method,
                'url' => $this->maskUrlForLog($url),
                'http_code' => $httpCode,
                'duration_ms' => $durationMs,
            ],
            $httpCode,
            $durationMs,
            fn (): mixed => $this->truncateLogValue(trim((string) $output, "\xEF\xBB\xBF")),
        );

        return (string) $output;
    }

    /**
     * 发送主机面板接口请求。
     */
    public function request(
        Supplier $supplier,
        string $method,
        string $uri,
        array|string $payload = [],
        ?string $jwt = null,
        array $headers = [],
        array $query = []
    ): array {
        // 写请求使 host/header 短缓存版本号失效（读实时性由 30 秒 TTL 兜底）；
        // 面板 HTML 拉取（/provision/custom/content）虽是 POST 但只读，不触发失效。
        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && ! str_contains($uri, '/provision/custom/content')) {
            $this->bumpHostHeaderGeneration($supplier);
        }

        return $this->requestWithMeta($supplier, $method, $uri, $payload, $jwt, $headers, $query)['response'];
    }

    /**
     * 发送主机面板接口请求，并返回响应头等元信息。
     *
     * @return array{response: array, headers: array<int, string>, http_code: int, content_type: string}
     */
    public function requestWithMeta(
        Supplier $supplier,
        string $method,
        string $uri,
        array|string $payload = [],
        ?string $jwt = null,
        array $headers = [],
        array $query = []
    ): array {
        $baseUrl = $this->resolveSupplierBaseUrl($supplier);

        if ($baseUrl === '') {
            throw new BusinessException('供应商接口地址未配置', 42200);
        }

        $jwt = $this->resolveRequestJwt($supplier, $jwt, $uri, $headers);
        $method = strtoupper(trim($method));
        $url = $this->buildUrl(
            $baseUrl,
            $uri,
            $method === 'GET' ? array_merge($query, is_array($payload) ? $payload : []) : $query
        );
        $requestHeaders = $this->buildHeaders($jwt, $headers);
        $body = $this->buildRequestBody($method, $payload);

        $startedAt = microtime(true);
        $context = stream_context_create($this->buildContextOptions($method, $requestHeaders, $body));
        error_clear_last();
        $output = @file_get_contents($url, false, $context);
        $lastError = error_get_last();
        // 连接失败时 $http_response_header 不存在，用 ?? null 兜住，理由同 requestText()。
        $responseHeaders = is_array($http_response_header ?? null) ? $http_response_header : [];
        $httpCode = $this->resolveHttpCode($responseHeaders);
        $contentType = $this->resolveHeaderValue($responseHeaders, 'Content-Type');

        // WAF 挑战页自动会话：部分上游（如 idcxl 系）在无 cookie 时返回
        // <script>document.cookie = 'xxx_token=...; path=/'</script> 形式的 JS 挑战页，
        // 携带该 cookie 重试一次即可正常返回 JSON。仅重试一次，避免死循环。
        // 重试前提收紧为“WAF 标记 + 典型状态码 + 幂等性”三重条件：
        // - extractChallengeCookie 命中 document.cookie 赋值语句（WAF JS 挑战页强特征，
        //   业务异常页不会携带该标记），说明请求被 WAF 拦截在业务处理之前；
        // - 状态码仅 200/403（挑战页典型响应），排除 4xx/5xx 业务错误页被误重放；
        // - 仅幂等方法（GET/HEAD/OPTIONS）可自动重试；POST/PUT/DELETE 等非幂等请求
        //   只在登录端点（如 /passport/login，重复登录幂等）且仍无会话时重试，
        //   避免续费/结算/流量包购买等写操作被重放造成重复扣款。
        $isIdempotentMethod = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
        $retryAllowed = $isIdempotentMethod || $this->isLoginEndpoint($uri);
        if ($output !== false
            && ! is_array(json_decode($output, true))
            && in_array($httpCode, [200, 403], true)
            && $this->looksLikeHtmlResponse((string) $output, $contentType)
            && ! $this->hasCookieHeader($requestHeaders)
            && $retryAllowed
        ) {
            $challengeCookie = $this->extractChallengeCookie((string) $output);
            if ($challengeCookie !== '') {
                $this->safeLog('info', '[主机面板接口] 检测到 WAF 挑战页，携带会话 cookie 重试', [
                    'supplier_id' => $supplier->id,
                    'method' => $method,
                    'url' => $this->maskUrlForLog($url),
                    'cookie_name' => $this->maskChallengeCookieName($challengeCookie),
                ]);

                $retryHeaders = [...$requestHeaders, 'Cookie: '.$challengeCookie];
                $retryContext = stream_context_create($this->buildContextOptions($method, $retryHeaders, $body));
                error_clear_last();
                $retryOutput = @file_get_contents($url, false, $retryContext);
                $retryHeadersRaw = is_array($http_response_header ?? null) ? $http_response_header : [];

                if ($retryOutput !== false) {
                    $output = $retryOutput;
                    $responseHeaders = $retryHeadersRaw;
                    $httpCode = $this->resolveHttpCode($responseHeaders);
                    $contentType = $this->resolveHeaderValue($responseHeaders, 'Content-Type');
                }
            }
        }

        if ($output === false) {
            $this->safeLog('error', '[主机面板接口] 接口请求失败', [
                'supplier_id' => $supplier->id,
                'method' => $method,
                'url' => $this->maskUrlForLog($url),
                'http_code' => $httpCode,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
                'error' => $lastError['message'] ?? 'unknown error',
            ]);

            throw new BusinessException('供应商接口请求失败，请稍后重试或联系管理员', 50000);
        }

        $output = trim($output, "\xEF\xBB\xBF");
        $decoded = json_decode($output, true);

        if ($this->shouldForgetJwtCacheForResponse($httpCode, $decoded, $jwt)) {
            $this->forgetJwtCache($supplier);
        }

        $durationMs = $this->elapsedMilliseconds($startedAt);
        $this->logUpstreamResponse(
            '[主机面板接口] 接口响应',
            [
                'supplier_id' => $supplier->id,
                'method' => $method,
                'url' => $this->maskUrlForLog($url),
                'http_code' => $httpCode,
                'duration_ms' => $durationMs,
            ],
            $httpCode,
            $durationMs,
            fn (): mixed => is_array($decoded) ? $this->summarizeLogResponse($decoded) : $this->truncateLogValue($output),
        );

        if (! is_array($decoded)) {
            // 阿里云 ESA / Tengine 系边缘网关会把超频请求伪装成 HTTP 200 + HTML，
            // 只在响应头写 x-tengine-error: denied by http_auto_ratelimit。
            // 必须单独识别：含糊的"异常页面"会让人误判成上游故障，而批量同步碰到它
            // 继续重试只会让封禁窗口不断续期。
            $edgeRateLimitMessage = $this->detectEdgeRateLimit($responseHeaders, $httpCode);

            if ($edgeRateLimitMessage !== null) {
                throw new BusinessException($edgeRateLimitMessage, self::ERROR_EDGE_RATE_LIMITED);
            }

            throw new BusinessException($this->buildInvalidJsonMessage($httpCode, $contentType, $output), 50000);
        }

        return [
            'response' => $decoded,
            'headers' => $responseHeaders,
            'http_code' => $httpCode,
            'content_type' => $contentType,
        ];
    }

    /**
     * 从 WAF JS 挑战页中提取会话 cookie（如 document.cookie = 'yxd_token=xxx; path=/'）。
     */
    private function extractChallengeCookie(string $body): string
    {
        if (preg_match("/document\.cookie\s*=\s*['\"]?([A-Za-z0-9_\-]+)=([^;'\"\s]+)/", $body, $matches) === 1) {
            $name = trim((string) $matches[1]);
            $value = trim((string) $matches[2]);

            if ($name !== '' && $value !== '') {
                return $name.'='.$value;
            }
        }

        return '';
    }

    private function maskChallengeCookieName(string $cookie): string
    {
        $name = strtok($cookie, '=') ?: 'cookie';

        return substr($name, 0, 2).'***'.substr($name, -2);
    }

    private function buildHeaders(?string $jwt, array $headers = []): array
    {
        $requestHeaders = [];

        if ($jwt !== null && trim($jwt) !== '' && ! $this->hasAuthorizationHeader($headers)) {
            $requestHeaders[] = 'authorization: JWT '.trim($jwt);
        }

        foreach ($headers as $header) {
            $header = trim((string) $header);
            if ($header !== '') {
                $requestHeaders[] = $header;
            }
        }

        return $requestHeaders;
    }

    private function hasAuthorizationHeader(array $headers): bool
    {
        foreach ($headers as $header) {
            if (preg_match('/^authorization\s*:/i', trim((string) $header)) === 1) {
                return true;
            }
        }

        return false;
    }

    private function buildRequestBody(string $method, array|string $payload): ?string
    {
        if ($method === 'GET') {
            return null;
        }

        if (is_array($payload)) {
            return http_build_query($payload);
        }

        return (string) $payload;
    }

    private function extractResponsePayload(array $response): array
    {
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    private function normalizeHostUpgradeConfigOptions(array $options): array
    {
        return collect($options)
            ->filter(fn ($item) => is_array($item))
            ->values()
            ->map(function (array $item, int $index) {
                $type = (int) ($item['option_type'] ?? 0);
                $name = trim((string) ($item['option_name'] ?? $item['name'] ?? ''));
                $nameParts = explode('|', $name, 2);
                $displayName = trim((string) (count($nameParts) > 1 ? $nameParts[1] : $name));
                $field = $this->resolveConfigOptionField(
                    $item,
                    self::CONFIG_OPTION_FIELD_MAP[$type] ?? null,
                    count($nameParts) > 1 ? trim($nameParts[0]) : '',
                    $displayName
                );
                $subOptions = $this->normalizeRemoteConfigSubOptions($item['sub'] ?? [], $type);
                $currentSubId = (int) ($item['subid'] ?? 0);
                $currentQty = is_numeric($item['qty'] ?? null) ? (int) $item['qty'] : null;
                $currentSub = $currentSubId > 0
                    ? collect($subOptions)->first(fn (array $sub) => (int) ($sub['id'] ?? 0) === $currentSubId)
                    : null;
                $sortOrder = (int) ($item['sort_order'] ?? $item['order'] ?? ($index + 1));

                return [
                    ...$item,
                    'id' => (int) ($item['id'] ?? $item['oid'] ?? 0),
                    'oid' => (int) ($item['oid'] ?? $item['id'] ?? 0),
                    'field' => $field,
                    'name' => $displayName !== '' ? $displayName : $name,
                    'option_name' => $name,
                    'option_type' => $type,
                    'current_sub_id' => $currentSubId > 0 ? $currentSubId : null,
                    'current_qty' => $currentQty,
                    'current_label' => trim((string) (
                        $item['suboption_name']
                        ?? $item['suboption_name_first']
                        ?? $currentSub['version']
                        ?? $currentSub['option_name']
                        ?? ''
                    )),
                    'qty_minimum' => (int) ($item['qty_minimum'] ?? 0),
                    'qty_maximum' => (int) ($item['qty_maximum'] ?? 0),
                    'qty_stage' => max(0, (int) ($item['qty_stage'] ?? 0)),
                    'unit' => trim((string) ($item['unit'] ?? '')),
                    'sort_order' => $sortOrder,
                    'order' => $sortOrder,
                    'sub' => $subOptions,
                ];
            })
            ->all();
    }

    private function buildContextOptions(string $method, array $headers, ?string $body): array
    {
        $sslVerify = $this->serviceConfig['ssl_verify'];
        $httpOptions = [
            'method' => $method,
            // 保留错误响应体，便于解析上游返回的 JSON 错误。
            'ignore_errors' => true,
            'timeout' => $this->serviceConfig['timeout'],
            'follow_location' => 0,
            'max_redirects' => 0,
        ];

        // User-Agent 走 per-request stream context，而不是 ini_set('user_agent')：
        // 那是进程级全局状态，长驻队列 worker 并发处理多个供应商请求时会互相覆盖。
        if (($this->serviceConfig['user_agent'] ?? '') !== '' && ! $this->hasUserAgentHeader($headers)) {
            $httpOptions['user_agent'] = (string) $this->serviceConfig['user_agent'];
        }

        if ($headers !== []) {
            $httpOptions['header'] = implode("\r\n", $headers);
        }

        if ($body !== null) {
            $httpOptions['content'] = $body;
        }

        $sslOptions = [
            'capture_peer_cert' => true,
            'verify_peer' => $sslVerify,
            'verify_peer_name' => $sslVerify,
        ];

        if ($sslVerify && $this->serviceConfig['ca_bundle'] !== '' && is_file($this->serviceConfig['ca_bundle'])) {
            $sslOptions['cafile'] = $this->serviceConfig['ca_bundle'];
        }

        return [
            'http' => $httpOptions,
            'ssl' => $sslOptions,
        ];
    }

    private function hasUserAgentHeader(array $headers): bool
    {
        foreach ($headers as $header) {
            if (stripos((string) $header, 'user-agent:') === 0) {
                return true;
            }
        }

        return false;
    }

    private function buildHeaderMap(array $headers): array
    {
        $headerMap = [];

        foreach ($headers as $header) {
            [$name, $value] = array_pad(explode(':', (string) $header, 2), 2, null);
            $name = trim((string) $name);
            $value = trim((string) $value);

            if ($name === '' || $value === '') {
                continue;
            }

            $headerMap[$name] = $value;
        }

        return $headerMap;
    }

    /**
     * 与 buildHttpClientOptions() 一致的 TLS/重定向口径，供插件 transport 里
     * 绕过本类发起的独立 Http 请求（如 ZjmfFinanceTransport 附件上传）复用，
     * 保证 ssl_verify / ca_bundle 配置在直传路径上同样生效。
     *
     * @return array<string, mixed>
     */
    public function httpClientOptions(): array
    {
        return $this->buildHttpClientOptions();
    }

    /**
     * 读取上游 host/header 载荷（中间层透传 module_button/module_client_area 等）。
     *
     * 上游魔方财务 GET /host/header 的 data 内含 module_* 与 host_data，
     * 这里原样上交 data，由调用方按键取用、缺失键自行回退本地。
     */
    public function getHostHeaderPayload(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        // 面板详情页（含下游魔方财务的 host/header 透传）每次打开都实时拉上游，
        // 是对接链路最大的流量热点；缓存 30 秒，任何写请求（post/put/delete）触发版本号失效。
        $key = $this->hostHeaderCacheKey($supplier, $hostId);

        return $this->jwtCache()->remember($key, 30, function () use ($supplier, $hostId, $jwt) {
            $response = $this->get($supplier, $this->resolveSupplierRootUrl($supplier).'/host/header', $jwt, ['host_id' => $hostId]);

            return is_array($response['data'] ?? null) ? $response['data'] : [];
        });
    }

    /**
     * 读取上游自定义面板 HTML（中间层透传自定义 tab 内容）。
     *
     * 魔方财务 POST /zjmf_api/provision/custom/content（表单 id/key/api_url/now_jwt），
     * 返回 {status, data:{html}}；api_url 是下游动作地址，上游渲染进 HTML 保持
     * 动作直达下游代理（多层透传链）。失败返回空串由调用方回退本地渲染。
     */
    public function fetchCustomModulePage(Supplier $supplier, int $hostId, string $moduleKey, ?string $jwt = null, string $apiUrl = ''): string
    {
        // 控制台面板轮询热点（审计 ×80）：内容只在管理员编辑自定义 tab 时变化，
        // 缓存 15 秒并沿用写请求版本号失效（post 内部 bump 会同时清掉本缓存）。
        $key = $this->customPageCacheKey($supplier, $hostId, $moduleKey);

        return $this->jwtCache()->remember($key, 15, function () use ($supplier, $hostId, $moduleKey, $jwt, $apiUrl) {
            $response = $this->request(
                $supplier,
                'POST',
                $this->resolveSupplierRootUrl($supplier).'/zjmf_api/provision/custom/content',
                [
                    'id' => $hostId,
                    'key' => $moduleKey,
                    'api_url' => $apiUrl,
                    'now_jwt' => (string) $jwt,
                ],
            );

            if ((int) ($response['status'] ?? 0) !== 200) {
                return '';
            }

            return trim((string) ($response['data']['html'] ?? ''));
        });
    }

    /**
     * 把下游提交的面板动作表单转发给上游（魔方财务 POST /provision/custom/{hostId}）。
     */
    public function submitCustomModuleAction(Supplier $supplier, string $endpoint, array $data, ?string $jwt = null): array
    {
        return $this->post($supplier, $endpoint, $data, $jwt);
    }

    /**
     * 供应商站点根地址（scheme://host[:port]），供魔方财务老协议端点（/host/header、
     * /provision/custom/*）拼接；api_url 中的路径前缀仅属于 v10 API。
     *
     * 必须是 public：上游插件（zjmf_finance 的 ZjmfFinanceTransport）以「组合」方式
     * 持有本类实例并转发调用，不是继承，拿不到 protected 权限。声明为 private 时，
     * 插件批量对接会在跨类作用域直接抛 `Error: Call to private method`，
     * 被插件运行时兜底成「插件执行失败」——现象是点「执行对接」必然报错。
     */
    public function resolveSupplierRootUrl(Supplier $supplier): string
    {
        $rawUrl = $this->resolveSupplierBaseUrl($supplier);

        $parts = parse_url(trim($rawUrl));
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return rtrim(trim($rawUrl), '/');
        }

        $rootUrl = $parts['scheme'].'://'.$parts['host'];
        if (isset($parts['port'])) {
            $rootUrl .= ':'.$parts['port'];
        }

        return $rootUrl;
    }

    /**
     * 供应商的接口地址：以插件绑定为准，`suppliers.api_url` 只是老库的兼容来源。
     *
     * 现状：新版把连接信息迁到 supplier_plugin_bindings 之后，`suppliers` 表里
     * 连 api_url 这一列都没有了。只读 `$supplier->api_url` 会永远拿到空串——
     * 现象就是列表接口能通（走 binding），但凡是拼 URL 的路径（配置项、执行对接）
     * 全都报「供应商接口地址未配置」。
     */
    private function resolveSupplierBaseUrl(Supplier $supplier): string
    {
        return $supplier->upstreamBaseUrl();
    }

    private function buildHttpClientOptions(): array
    {
        $verify = $this->serviceConfig['ssl_verify'];

        if ($verify && $this->serviceConfig['ca_bundle'] !== '' && is_file($this->serviceConfig['ca_bundle'])) {
            $verify = $this->serviceConfig['ca_bundle'];
        }

        return [
            'allow_redirects' => false,
            'verify' => $verify,
        ];
    }

    private function buildUrl(string $baseUrl, string $uri, array $query = []): string
    {
        $this->assertTrustedBaseUrl($baseUrl);

        $baseUrl = rtrim($baseUrl, '/');
        $uri = trim($uri);
        $basePath = trim((string) parse_url($baseUrl, PHP_URL_PATH));
        $normalizedBasePath = $basePath === '' ? '' : '/'.trim($basePath, '/');

        $url = preg_match('#^https?://#i', $uri)
            ? $uri
            : $baseUrl.'/'.ltrim($this->normalizeRelativeUri($uri, $normalizedBasePath), '/');

        if ($query === []) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query($query);
    }

    private function normalizeRelativeUri(string $uri, string $normalizedBasePath): string
    {
        $normalizedUri = '/'.ltrim($uri, '/');

        if ($normalizedBasePath === '' || $normalizedBasePath === '/') {
            return $normalizedUri;
        }

        if ($normalizedUri === $normalizedBasePath || str_starts_with($normalizedUri, $normalizedBasePath.'/')) {
            return substr($normalizedUri, strlen($normalizedBasePath)) ?: '/';
        }

        return $normalizedUri;
    }

    private function assertTrustedBaseUrl(string $baseUrl): void
    {
        $parsed = parse_url(trim($baseUrl));
        if (! is_array($parsed)) {
            throw new BusinessException('供应商接口地址格式不正确', 42200);
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parsed['host'] ?? '')));

        if ($scheme === '' || $host === '') {
            throw new BusinessException('供应商接口地址格式不正确', 42200);
        }

        if ($scheme !== 'https' && ! app()->environment('local')) {
            throw new BusinessException('供应商接口地址必须使用 HTTPS', 42200);
        }

        $shouldBypassLocalTestDns = $this->shouldBypassDnsLookupForLocalTestHost($host);
        $allowedHosts = (array) ($this->serviceConfig['allowed_hosts'] ?? []);
        if ($allowedHosts !== []) {
            $matched = collect($allowedHosts)->contains(
                fn (string $allowedHost): bool => $host === $allowedHost || str_ends_with($host, '.'.$allowedHost)
            );

            if (! $matched) {
                throw new BusinessException('供应商接口域名不在允许范围内', 42200);
            }
        }

        // 本地开发常通过代理把上游域名映射到保留地址；生产与测试环境仍保留 SSRF 防护。
        if ($shouldBypassLocalTestDns || app()->environment('local')) {
            return;
        }

        foreach ($this->resolveHostAddresses($host) as $ipAddress) {
            $publicIp = filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($publicIp === false) {
                throw new BusinessException('供应商接口地址禁止解析到内网或保留地址', 42200);
            }
        }
    }

    private function resolveHostAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        if ($this->shouldBypassDnsLookupForLocalTestHost($host)) {
            return ['127.0.0.1'];
        }

        // 域名本身是合法 Redis key 字符（允许 . 分隔），无需 md5
        $cacheKey = 'upstream:hosting_panel_api:dns:'.strtolower($host);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        $addresses = $this->lookupHostAddresses($host);
        Cache::put($cacheKey, $addresses, now()->addSeconds(self::DNS_CACHE_TTL_SECONDS));

        return $addresses;
    }

    /**
     * @return array<int, string>
     */
    protected function lookupHostAddresses(string $host): array
    {
        $addresses = [];

        try {
            $addresses = $this->runDnsLookupProcess($host, (int) $this->serviceConfig['dns_resolver_timeout']);
        } catch (\Throwable $e) {
            if ($e instanceof ProcessTimedOutException) {
                $this->safeLog('warning', '[主机面板接口] 异步DNS解析超时', ['host' => $host, 'message' => $e->getMessage()]);
            } else {
                $this->safeLog('warning', '[主机面板接口] 异步DNS解析失败', ['host' => $host, 'message' => $e->getMessage()]);
            }
        }

        if ($addresses === []) {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA);

            if (is_array($records)) {
                foreach ($records as $record) {
                    $ipAddress = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
                    if ($ipAddress !== '') {
                        $addresses[] = $ipAddress;
                    }
                }
            }
        }

        if ($addresses === []) {
            $fallback = @gethostbynamel($host);

            if (is_array($fallback)) {
                foreach ($fallback as $ipAddress) {
                    $ipAddress = (string) $ipAddress;
                    if ($ipAddress !== '') {
                        $addresses[] = $ipAddress;
                    }
                }
            }
        }

        throw_if($addresses === [], new BusinessException('无法解析供应商接口域名', 42200));

        return array_values(array_unique($addresses));
    }

    private function shouldBypassDnsLookupForLocalTestHost(string $host): bool
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return false;
        }

        if (app()->environment('local', 'testing')) {
            return str_ends_with($host, '.test')
                || str_ends_with($host, '.example.test')
                || str_ends_with($host, '.localhost');
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    protected function runDnsLookupProcess(string $host, int $timeoutSeconds): array
    {
        $phpBinary = trim((string) PHP_BINARY);
        if ($phpBinary === '') {
            return [];
        }

        $script = <<<'PHP'
$host = (string) ($argv[1] ?? '');
$addresses = [];

if ($host !== '') {
    $records = @dns_get_record($host, DNS_A + DNS_AAAA);

    if (is_array($records)) {
        foreach ($records as $record) {
            $ipAddress = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            if ($ipAddress !== '') {
                $addresses[] = $ipAddress;
            }
        }
    }

    if ($addresses === []) {
        $fallback = @gethostbynamel($host);
        if (is_array($fallback)) {
            foreach ($fallback as $ipAddress) {
                $ipAddress = (string) $ipAddress;
                if ($ipAddress !== '') {
                    $addresses[] = $ipAddress;
                }
            }
        }
    }
}

echo json_encode(array_values(array_unique($addresses)));
PHP;

        $process = new Process([$phpBinary, '-r', $script, $host]);
        $process->setTimeout(max($timeoutSeconds, 1));
        $process->run();

        if (! $process->isSuccessful()) {
            return [];
        }

        $decoded = json_decode((string) $process->getOutput(), true);
        if (! is_array($decoded)) {
            return [];
        }

        return collect($decoded)
            ->filter(fn ($ipAddress) => is_string($ipAddress) && trim($ipAddress) !== '')
            ->values()
            ->all();
    }

    private function maskUrlForLog(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return '[upstream-url]';
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'].'://' : '';
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = ! empty($parts['path']) ? '/***' : '';
        $query = ! empty($parts['query']) ? '?***' : '';

        return $scheme.substr($host, 0, 2).'***'.substr($host, -2).$port.$path.$query;
    }

    private function resolveHttpCode(array $responseHeaders): int
    {
        foreach ($responseHeaders as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', (string) $header, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return 0;
    }

    private function resolveHeaderValue(array $responseHeaders, string $headerName): string
    {
        $normalizedHeaderName = strtolower(trim($headerName));

        foreach ($responseHeaders as $header) {
            $line = trim((string) $header);
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            if (strtolower(trim($name)) === $normalizedHeaderName) {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * 识别边缘网关（阿里云 ESA / Tengine 系）的频次限制响应。
     *
     * 这类网关在超频时会返回 HTTP 200 + HTML，只在响应头写
     * `x-tengine-error: denied by http_auto_ratelimit`；也有节点走标准 429。
     * 若不单独识别，上层只会拿到含糊的「异常页面」，且批量同步每轮重试都在给
     * 封禁窗口续期——必须让调用方据这个错误码跳过本轮。
     */
    private function detectEdgeRateLimit(array $responseHeaders, int $httpCode): ?string
    {
        $tengineError = strtolower($this->resolveHeaderValue($responseHeaders, 'x-tengine-error'));

        if (str_contains($tengineError, 'ratelimit') || str_contains($tengineError, 'rate_limit')) {
            return '上游站点边缘网关触发自动频次限制（ESA ratelimit），本次请求被拦截：请让上游把出口 IP 加入频次控制例外名单，或降低请求频率';
        }

        if ($httpCode === 429) {
            return '上游站点返回 429 频次限制，本次请求被拦截：请让上游放行出口 IP 或降低请求频率';
        }

        return null;
    }

    private function buildInvalidJsonMessage(int $httpCode, string $contentType, string $body): string
    {
        $contentType = trim($contentType);
        $body = trim($body);

        if ($body === '') {
            return $httpCode > 0
                ? "供应商接口返回空响应（HTTP {$httpCode}）"
                : '供应商接口返回空响应';
        }

        if ($this->looksLikeHtmlResponse($body, $contentType)) {
            return $httpCode > 0
                ? "供应商接口返回异常页面，未解析到有效数据（HTTP {$httpCode}）"
                : '供应商接口返回异常页面，未解析到有效数据';
        }

        $contentTypeSuffix = $contentType !== '' ? "，Content-Type: {$contentType}" : '';

        return $httpCode > 0
            ? "供应商接口返回异常，未解析到有效数据（HTTP {$httpCode}{$contentTypeSuffix}）"
            : "供应商接口返回异常，未解析到有效数据{$contentTypeSuffix}";
    }

    private function looksLikeHtmlResponse(string $body, string $contentType = ''): bool
    {
        if ($contentType !== '' && str_contains(strtolower($contentType), 'text/html')) {
            return true;
        }

        $prefix = strtolower(ltrim($body));

        return str_starts_with($prefix, '<!doctype html')
            || str_starts_with($prefix, '<html')
            || str_starts_with($prefix, '<script')
            || str_starts_with($prefix, '<body');
    }

    private function sanitizeLogPayload(array|string $payload): array
    {
        if (is_array($payload)) {
            return $this->sanitizeLogArray($payload);
        }

        $decoded = json_decode($payload, true);
        if (is_array($decoded)) {
            return ['raw' => $this->sanitizeLogArray($decoded)];
        }

        return ['raw' => $this->sanitizeLogValue($payload)];
    }

    private function sanitizeLogArray(array $data): array
    {
        if (array_is_list($data)) {
            $preview = array_map(
                fn ($item) => is_array($item) ? $this->sanitizeLogArray($item) : $this->sanitizeLogValue($item),
                array_slice($data, 0, 6)
            );

            return [
                'count' => count($data),
                'preview' => $preview,
            ];
        }

        $sanitized = [];
        $index = 0;

        foreach ($data as $key => $value) {
            if ($index >= 20) {
                $sanitized['_truncated_keys'] = count($data) - 20;
                break;
            }

            $normalizedKey = strtolower((string) $key);

            if (in_array($normalizedKey, ['password', 'api_key', 'jwt', 'authorization'], true)) {
                $sanitized[$key] = '***';
                $index++;

                continue;
            }

            if (in_array($normalizedKey, ['author_url', 'pay_html'], true)) {
                $sanitized[$key] = '[omitted]';
                $index++;

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeLogArray($value);
                $index++;

                continue;
            }

            $sanitized[$key] = $this->sanitizeLogValue($value, (string) $key);
            $index++;
        }

        return $sanitized;
    }

    private function summarizeLogResponse(mixed $response): mixed
    {
        if (! is_array($response)) {
            return $this->sanitizeLogValue($response);
        }

        $summary = $this->sanitizeLogArray($response);

        $payload = is_array($response['data'] ?? null) ? $response['data'] : [];
        if ($payload !== [] && is_array($payload['list'] ?? null)) {
            $summary['chart_summary'] = [
                'chart_type' => trim((string) ($payload['chart_type'] ?? '')),
                'unit' => trim((string) ($payload['unit'] ?? '')),
                'labels' => $this->sanitizeLogArray(is_array($payload['label'] ?? null) ? $payload['label'] : [$payload['label'] ?? '']),
                'series_count' => count($payload['list']),
                'point_counts' => collect($payload['list'])
                    ->map(fn ($series) => is_array($series) ? count($series) : 0)
                    ->values()
                    ->all(),
            ];
        }

        return $summary;
    }

    private function sanitizeLogValue(mixed $value, ?string $field = null): mixed
    {
        $value = $this->truncateLogValue($value);

        return SensitiveDataSanitizer::sanitize($value, $field);
    }

    private function truncateLogValue(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return strlen($value) > 240
            ? substr($value, 0, 237).'...'
            : $value;
    }

    private function normalizeBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        return (bool) $value;
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private function resolveResponseDurationMs(mixed $response): ?int
    {
        if (! $response || ! method_exists($response, 'handlerStats')) {
            return null;
        }

        $stats = (array) $response->handlerStats();
        $seconds = $stats['total_time'] ?? null;

        return is_numeric($seconds) ? (int) round(((float) $seconds) * 1000) : null;
    }

    /**
     * host/header 短缓存的版本号键（supplier 级）：写请求自增即让该供应商全部
     * host/header 缓存键失配，不需要逐 host 清理，等 TTL 到期自然消失。
     */
    private function hostHeaderGenerationKey(Supplier $supplier): string
    {
        $providerKey = trim((string) ($supplier->provider_key ?? '')) ?: ProviderKey::HOSTING_PANEL_API;

        return "upstream:{$providerKey}:host_header_gen:".$supplier->id;
    }

    private function hostHeaderCacheKey(Supplier $supplier, int $hostId): string
    {
        $providerKey = trim((string) ($supplier->provider_key ?? '')) ?: ProviderKey::HOSTING_PANEL_API;
        $generation = (int) $this->jwtCache()->get($this->hostHeaderGenerationKey($supplier), 0);

        return "upstream:{$providerKey}:host_header:{$supplier->id}:gen{$generation}:{$hostId}";
    }

    private function bumpHostHeaderGeneration(Supplier $supplier): void
    {
        try {
            $generationKey = $this->hostHeaderGenerationKey($supplier);
            $this->jwtCache()->add($generationKey, 0, 86400);
            $this->jwtCache()->increment($generationKey);
        } catch (\Throwable $exception) {
            $this->safeLog('warning', '[主机面板接口] host/header 缓存版本号自增失败，缓存按 TTL 兜底', [
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function customPageCacheKey(Supplier $supplier, int $hostId, string $moduleKey): string
    {
        $providerKey = trim((string) ($supplier->provider_key ?? '')) ?: ProviderKey::HOSTING_PANEL_API;
        $generation = (int) $this->jwtCache()->get($this->hostHeaderGenerationKey($supplier), 0);

        return "upstream:{$providerKey}:custom_page:{$supplier->id}:gen{$generation}:{$hostId}:{$moduleKey}";
    }

    private function jwtCacheKey(Supplier $supplier): string
    {
        $providerKey = trim((string) ($supplier->provider_key ?? '')) ?: ProviderKey::HOSTING_PANEL_API;

        return "upstream:{$providerKey}:jwt:".$supplier->id;
    }

    private function jwtCache(): CacheRepository
    {
        $store = trim((string) ($this->serviceConfig['jwt_cache_store'] ?? 'redis'));

        try {
            return Cache::store($store !== '' ? $store : config('cache.default', 'redis'));
        } catch (\Throwable $exception) {
            $this->safeLog('warning', '[主机面板接口] JWT缓存仓库不可用，回退默认缓存仓库', [
                'store' => $store,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return Cache::store(config('cache.default', 'file'));
        }
    }

    private function shouldForgetJwtCacheForResponse(int $httpCode, mixed $decoded, ?string $jwt): bool
    {
        if ($jwt === null || trim($jwt) === '') {
            return false;
        }

        if ($httpCode === 401) {
            return true;
        }

        if (! is_array($decoded)) {
            return false;
        }

        $status = (int) ($decoded['status'] ?? $decoded['code'] ?? $decoded['status_code'] ?? 0);

        return $status === 401;
    }

    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            Log::log($level, $message, $context);
        } catch (\Throwable) {
        }
    }

    /**
     * 按响应状态与耗时决定上游响应日志的级别，详见 SLOW_UPSTREAM_LOG_MS 的说明。
     *
     * 摘要用闭包延迟构造：正常快响应根本不需要序列化那份几千字节的响应体，
     * 直接在 debug 分支跳过构造，顺带省掉一次 json 编码开销。
     *
     * @param  array<string, mixed>  $context
     * @param  callable():mixed  $summary
     */
    private function logUpstreamResponse(string $message, array $context, int $httpCode, int $durationMs, callable $summary): void
    {
        // http_code 为 0 说明连状态行都没拿到（连接失败/超时），必须留全量证据。
        if ($httpCode === 0 || $httpCode >= 400 || $durationMs >= self::SLOW_UPSTREAM_LOG_MS) {
            $context['response'] = $summary();

            $this->safeLog('warning', $message, $context);

            return;
        }

        $this->safeLog('debug', $message, $context);
    }

    private function forgetJwtCache(Supplier $supplier): void
    {
        $this->jwtCache()->forget($this->jwtCacheKey($supplier));
    }

    private function resolveRequestJwt(Supplier $supplier, ?string $jwt, string $uri, array $headers = []): ?string
    {
        $jwt = trim((string) $jwt);
        if ($jwt !== '') {
            return $jwt;
        }

        if ($this->isLoginEndpoint($uri)) {
            return null;
        }

        if ($this->hasCookieHeader($headers)) {
            return null;
        }

        return $this->login($supplier);
    }

    private function hasCookieHeader(array $headers): bool
    {
        foreach ($headers as $header) {
            if (str_starts_with(strtolower(trim((string) $header)), 'cookie:')) {
                return true;
            }
        }

        return false;
    }

    private function resolveSupplierWebSessionCookie(Supplier $supplier): string
    {
        return $this->webSessionCookieParser()->parse((string) ($supplier->notes ?? ''));
    }

    private function webSessionCookieParser(): WebSessionCookieParser
    {
        return $this->webSessionCookieParser ?? new WebSessionCookieParser;
    }

    private function isLoginEndpoint(string $uri): bool
    {
        $uri = strtolower(trim($uri));

        return $uri === '/v1/login_api'
            || str_contains($uri, '/v1/login_api?')
            || $uri === '/zjmf_api_login'
            || str_contains($uri, '/zjmf_api_login?');
    }

    private function resolveJwtCacheTtlSeconds(string $jwt): int
    {
        $payload = $this->decodeJwtPayload($jwt);
        $expiresAt = (int) ($payload['exp'] ?? 0);

        if ($expiresAt <= 0) {
            return self::DEFAULT_JWT_CACHE_TTL_SECONDS;
        }

        $ttlSeconds = $expiresAt - time() - 300;

        return max(
            self::MIN_JWT_CACHE_TTL_SECONDS,
            min($ttlSeconds, self::MAX_JWT_CACHE_TTL_SECONDS)
        );
    }

    private function decodeJwtPayload(string $jwt): array
    {
        $parts = explode('.', $jwt);

        if (count($parts) < 2) {
            return [];
        }

        $decoded = json_decode($this->decodeBase64Url($parts[1]), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function decodeBase64Url(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    private function supportsConfigTemplate(array $product): bool
    {
        return (new CloudConfigTemplate)->supports($product);
    }

    private function buildCloudConfigTemplate(array $product): array
    {
        return (new CloudConfigTemplate)->build($product);
    }
}
