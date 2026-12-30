<?php

namespace App\Providers;

use App\Listeners\HeartbeatTaskTimedOutListener;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\ProductDiscountGroup;
use App\Models\SecondProductGroup;
use App\Models\Setting;
use App\Models\ThirdProductGroup;
use App\Services\Auth\Contracts\TwoFactorAuthenticator;
use App\Services\Auth\LegacyPasswordVerifier;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Automation\Heartbeat\HeartbeatTaskRegistry;
use App\Services\Finance\AgentDiscountService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\OpenApi\OpenApiConfig;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductSpecHighlightService;
use App\Services\ProductCatalog\SiteCatalogCacheInvalidator;
use App\Services\System\UploadedAssetReferenceService;
use App\Services\ZjmfUpstream\UpstreamCatalogCache;
use App\Support\DatabaseSchema;
use App\Support\Waf\PayloadScanner;
use Carbon\CarbonInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * 收敛数据库连接并注册若干单例。
     *
     * 连接部分把 database.connections 收敛到 mysql，防止误用其他驱动；
     * 但队列若被配置到独立连接（DB_QUEUE_CONNECTION），必须把该连接一并保留，
     * 否则 Schema::connection() 找不到连接，QueueDrainService 会误判为
     * jobs 表缺失并跳过消费，导致队列静默停摆。
     */
    public function register(): void
    {
        $connections = (array) config('database.connections', []);
        $keptConnections = ['mysql' => (array) ($connections['mysql'] ?? [])];

        // 队列被配置到独立连接时（.env.example 里公开的 DB_QUEUE_CONNECTION），必须保留该连接定义。
        // 否则连接名在 config 中已被抹掉，Schema::connection() 抛异常，QueueDrainService 判为
        // jobs 表缺失并跳过消费；而本部署没有常驻 worker、queue:drain 是唯一消费者，
        // 结果是"填了一个文档里公开的合法配置项 → 队列整体静默停摆"。
        $queueConnection = trim((string) config('queue.connections.database.connection', ''));
        if ($queueConnection !== '' && $queueConnection !== 'mysql' && isset($connections[$queueConnection])) {
            $keptConnections[$queueConnection] = (array) $connections[$queueConnection];
        }

        config([
            'database.default' => 'mysql',
            'database.connections' => $keptConnections,
        ]);

        $this->app->singleton(UploadedAssetReferenceService::class);
        $this->app->singleton(
            LegacyPasswordVerifier::class,
            fn (): LegacyPasswordVerifier => new LegacyPasswordVerifier($this->app->tagged('auth.legacy_password_verifiers'))
        );

        // 两步验证：无状态服务，注册为 singleton 即可（密钥与计数都落库/落缓存，
        // 不依赖实例状态）。登录链路按契约注入，单测可以换掉实现。
        $this->app->singleton(TwoFactorService::class);
        $this->app->bind(TwoFactorAuthenticator::class, TwoFactorService::class);
        // 任务注册表跨请求/跨 Job 复用：避免每个心跳 Job 重复扫描全部 Provider（插件清单、任务类实例化、契约校验）。
        $this->app->singleton(HeartbeatTaskRegistry::class);

        // 绑定投影与商品显示名解析器都自带行级记忆化，但此前每个调用点都 app()/new 出新实例，
        // 缓存从未跨行生效。实测客户端服务列表（12 行/页）因此产生 508 次查询，
        // 其中 service_upstream_bindings 96 次、products.custom_display_name 60 次（仅 1 个不同商品）。
        // 注册为 singleton 后缓存才真正生效；写入侧已在 ServiceUpstreamBindingWriter 内做失效。
        $this->app->singleton(PluginBindingResolver::class);
        $this->app->singleton(ProductDisplayNameResolver::class);
        $this->app->singleton(ProductSpecHighlightService::class);
        // 请求级单例：AgentDiscountService 内部缓存同一请求的代理组与折扣矩阵，
        // 目录页一次渲染 200 张商品卡时把 ~400 条 SQL 压到 2 条。
        // 必须用 scoped 而不是 singleton——长驻 queue worker / Octane 下 singleton
        // 会把上一个用户的代理组残留给下一个请求，造成折扣串号。
        $this->app->scoped(AgentDiscountService::class);

        // WAF 引擎：规则库与限额从配置注入而非在类内读 config()，这样引擎既可
        // 单测也可在别处复用。singleton 让配置只解析一次，避免每个请求重复拷贝。
        $this->app->singleton(
            PayloadScanner::class,
            static fn ($app): PayloadScanner => new PayloadScanner((array) $app['config']->get('waf', []))
        );
    }

    public function boot(): void
    {
        $this->loadSiteNameFromSettings();
        $this->registerOpenApiRateLimiter();
        $this->registerZjmfUpstreamRateLimiter();
        $this->registerTwoFactorRateLimiter();

        // 心跳任务超时被杀时，Worker 在 SIGKILL 前同步派发 JobTimedOut；
        // 监听器把运行台账收敛为 retrying/failed，避免队列重试被状态 CAS 永久拒绝。
        Event::listen(JobTimedOut::class, HeartbeatTaskTimedOutListener::class);

        // DatabaseSchema 把「表/列是否存在」按进程记忆化，**连 false 也缓存**。
        // 迁移刚建出来的表，若在同一进程里此前被判过一次「不存在」，就会一直读到过期的否定结论
        // （常驻的 php-fpm / queue worker 尤其危险）。迁移一结束立刻清掉这份缓存。
        Event::listen(MigrationsEnded::class, static function (): void {
            DatabaseSchema::resetCache();
        });

        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $accessToken, bool $isValid): bool {
            if (! $isValid) {
                return false;
            }

            $idleTimeout = max((int) config('sanctum.idle_timeout', 0), 0);
            if ($idleTimeout <= 0) {
                return true;
            }

            $lastActiveAt = $accessToken->last_used_at ?? $accessToken->created_at;
            if (! $lastActiveAt instanceof CarbonInterface) {
                return true;
            }

            if ($lastActiveAt->lt(now()->subSeconds($idleTimeout))) {
                $accessToken->delete();

                return false;
            }

            return true;
        });

        $this->invalidateCatalogCacheOnCatalogChanges();
    }

    /**
     * 注册开放接口的限流器，落实后台可配的 open_api.rate_limit（默认 60/分钟）。
     *
     * 此前该值只在后台读写、没有任何中间件执行它 —— 等于设了限速却不生效。
     * 按来源 IP 计数：限流跑在 api.key 认证之前，认证前拿不到密钥；而攻击面正是
     * "任意 Bearer 头即可触发认证入口"，IP 恰是未认证攻击者唯一的可计量维度。
     * 阈值从 OpenApiConfig 每次读取（settings 表），管理员改动即时生效。
     * 超限统一走 bootstrap/app.php 里 ThrottleRequestsException 的中文 429 渲染。
     */
    private function registerOpenApiRateLimiter(): void
    {
        RateLimiter::for('open-api', function (Request $request) {
            $perMinute = app(OpenApiConfig::class)->rateLimitPerMinute();

            return Limit::perMinute($perMinute)->by((string) $request->ip());
        });

        // 写接口（下单/余额支付/电源/续费/重装）单独收紧：这些端点涉及真实扣费
        // 与不可逆操作，默认阈值低于全局读阈值，管理员可通过 open_api.write_rate_limit 调整。
        RateLimiter::for('open-api-write', function (Request $request) {
            $perMinute = app(OpenApiConfig::class)->writeRateLimitPerMinute();

            return Limit::perMinute($perMinute)->by((string) $request->ip());
        });
    }

    /**
     * 注册魔方财务上游链路（/api/v2/zjmf）业务接口的限流器。
     *
     * 此前只有登录端点 throttle:20,1，zjmf.upstream 分组内的业务接口（cart/settle、
     * host/renew、dcim/crack_pass、apply_credit 等扣费与不可逆写操作）完全无限流，
     * 与开放接口「全局 + 写接口」两级限流的设计不对称。
     *
     * 计数维度用「登录账号 + 来源 IP」：业务请求已通过 JWT 解析出对接账号，
     * 按账号计数可避免同一出口 IP 后的多账号互相挤占配额，也能精确限制单个
     * 魔方财务站点的高频异常调用；IP 作为附加维度兜底账号维度防不住的场景。
     * 阈值直接取 open_api.rate_limit / write_rate_limit（同一份后台配置），
     * 不再为上游链路单独开一套设置项。
     */
    private function registerZjmfUpstreamRateLimiter(): void
    {
        RateLimiter::for('zjmf-upstream-api', function (Request $request) {
            $perMinute = app(OpenApiConfig::class)->rateLimitPerMinute();
            $accountId = (int) $request->attributes->get('zjmf_upstream_user')?->id;

            // V10/local 的读取与财务旧协议分开计数，避免批量选配或目录读取挤占旧协议配额。
            $prefix = match (true) {
                $request->is('api/v2/zjmf/v10/*') => 'zjmf-v10:',
                $request->is('api/v2/zjmf/local/*') => 'zjmf-local:',
                default => 'zjmf:',
            };

            return Limit::perMinute($perMinute)->by($prefix.$accountId.':'.$request->ip());
        });

        RateLimiter::for('zjmf-upstream-write', function (Request $request) {
            $perMinute = app(OpenApiConfig::class)->writeRateLimitPerMinute();
            $accountId = (int) $request->attributes->get('zjmf_upstream_user')?->id;

            return Limit::perMinute($perMinute)->by('zjmf-write:'.$accountId.':'.$request->ip());
        });
    }

    /**
     * 注册两步验证登录校验端点的命名限流器。
     *
     * 这个端点免鉴权（它本来就是登录链路的一环），POST 体里带 challenge_token，
     * 因此必须按来源 IP 限流：不挡的话，一个拿到密码的攻击者可以在此无限试 6 位码，
     * 把 user_two_factors 上的「5 次锁 5 分钟」变成一个可被并发绕过的软限制。
     * 阈值与密码登录一致（5/分钟），对真人重输验证码绰绰有余，对脚本太慢。
     *
     * 客户与管理端分成两个命名限流器：两侧入口的暴露面不同，
     * 将来任一侧要单独收紧时不必改动另一侧。
     */
    private function registerTwoFactorRateLimiter(): void
    {
        RateLimiter::for('client-auth-2fa', function (Request $request) {
            return Limit::perMinute(5)->by('client-2fa:'.$request->ip());
        });

        RateLimiter::for('admin-auth-2fa', function (Request $request) {
            return Limit::perMinute(5)->by('admin-2fa:'.$request->ip());
        });

        // 两步验证自助恢复：发码 3/分钟/IP（短信轰炸防护），验证 10/分钟/IP
        // （用户手误有富余，又远低于爆破 6 位码所需的速率）。
        RateLimiter::for('client-2fa-recover', function (Request $request) {
            return Limit::perMinute(10)->by('2fa-recover:'.$request->ip());
        });
    }

    /**
     * 从数据库 settings 表加载管理员设置的站点名称，覆盖 config('app.name')。
     *
     * 全新部署时 .env 还没有数据库配置，Schema::hasTable() 会直接抛 QueryException，
     * provider boot 失败 → 整个应用起不来 → /install 安装向导也就永远进不去。
     * 因此这里必须吞掉全部异常（不只是「表不存在」），与 InstallService::isInstalled()
     * 的处理口径保持一致：站点名读不到就退回 config 默认值，不影响应用启动。
     */
    private function loadSiteNameFromSettings(): void
    {
        try {
            if (! Schema::hasTable('settings')) {
                return;
            }

            $siteName = trim((string) Setting::getValue('basic', 'site_name', ''));
        } catch (Throwable) {
            return;
        }

        if ($siteName === '') {
            return;
        }

        // 同时覆盖 app.name 与 idc.site_name：工单/账单/订单通知等服务的站点名
        // 读的是 idc.site_name（config 默认值恒存在，fallback 参数永远不会生效），
        // 只覆盖 app.name 会让它们永远显示 env 里的默认品牌，后台改名对它们无效。
        config(['app.name' => $siteName, 'idc.site_name' => $siteName]);
    }

    /**
     * 商品/分组/折扣组的任何增删改都主动失效商品目录缓存。
     *
     * 清理动作全部委托给 SiteCatalogCacheInvalidator——它是这件事的唯一所有者。
     * 这里只额外 bump 魔方财务上游的商品目录缓存（infos/all）：那是「我们对外暴露的
     * 上游目录」，与站内目录缓存不是同一份数据。
     *
     * 此前本方法自己 redispatch 了一份清理清单（清标签、清券树），与 invalidator 漏的
     * 步骤不一样：invalidator 不清标签，本方法不清版本号。管理端保存商品走
     * Product::withoutEvents()，模型事件不触发，于是只剩 invalidator 那条链，
     * 标签缓存就永远清不掉，官网卡片最长 300 秒展示旧描述。
     */
    private function invalidateCatalogCacheOnCatalogChanges(): void
    {
        $flush = function (): void {
            app(SiteCatalogCacheInvalidator::class)->flush();
            // 魔方财务上游的商品目录缓存（infos/all）跟着一起失效，
            // 否则下游最长要等 60 秒 TTL 才能看到改价/改库存。
            UpstreamCatalogCache::bump();
        };

        foreach ([
            Product::class,
            FirstProductGroup::class,
            SecondProductGroup::class,
            ThirdProductGroup::class,
            ProductDiscountGroup::class,
        ] as $model) {
            $model::saved($flush);
            $model::deleted($flush);
        }
    }
}
