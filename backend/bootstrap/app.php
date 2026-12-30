<?php

use App\Exceptions\BusinessException;
use App\Http\Middleware\AppendSecurityHeaders;
use App\Http\Middleware\AuditOpenApi;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureAdminAuthenticated;
use App\Http\Middleware\EnsureClientAuthenticated;
use App\Http\Middleware\EnsureZjmfUpstreamAuthenticated;
use App\Http\Middleware\LogOperation;
use App\Http\Middleware\NormalizeZjmfUpstreamPath;
use App\Http\Middleware\RecordRequestTiming;
use App\Http\Middleware\SetJsonEncodingOptions;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TicketUpstreamUploadThrottle;
use App\Http\Middleware\VerifyAlipayCallbackSignature;
use App\Http\Middleware\VerifyCallbackSignature;
use App\Http\Middleware\VerifyPaymentCallbackSignature;
use App\Http\Middleware\VerifyTicketUpstreamCallbackSignature;
use App\Http\Middleware\VerifyTicketUpstreamUploadToken;
use App\Http\Middleware\WebApplicationFirewall;
use App\Support\ApiResponseBuilder;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Sentry\Laravel\Integration as SentryIntegration;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')
                ->prefix('api/v2/admin')
                ->group(base_path('routes/v2-admin.php'));

            Route::middleware('api')
                ->prefix('api/v2/client')
                ->group(base_path('routes/v2-client.php'));

            Route::middleware(['api', 'throttle:open-api'])
                ->prefix('api/v2/open')
                ->group(base_path('routes/v2-open.php'));

            Route::middleware('api')
                ->prefix('api/v2/zjmf')
                ->group(base_path('routes/v2-zjmf-upstream.php'));

        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // 反代信任：四端部署一律在反向代理之后（1Panel / 宝塔 / 宿主机 Nginx，
        // 见 docs/guide/deploy/）。此前未配置受信代理，Laravel 忽略
        // X-Forwarded-For，request()->ip() 取到的是反代或 Docker 网关地址
        // （容器部署下所有用户的 last_login_ip 都是 172.x.0.1）。影响不止审计：
        // ReferralService 的自荐风控以「注册 IP == 推荐人 last_login_ip」为拒绝条件，
        // 所有 IP 相同会让每一次推荐绑定都被判定为同 IP 而静默拒绝。
        // 只信任回环与 RFC1918 私有网段：文档化的部署形态里反代都与应用同机或同
        // Docker 网络，私有地址已覆盖；万一应用端口直接对外，公网来源的 XFF 也不会
        // 被采信，避免 IP 伪造。
        // 注意不要在此处调用 config()/env()：withMiddleware 闭包在配置与环境变量
        // 加载之前执行，取用会抛 “Class "config" does not exist”。
        // 不信任 X-Forwarded-Host：对外地址由 PublicUrl 依配置生成，无需依赖该头，
        // 信任它会引入 Host 头注入面。
        $middleware->trustProxies(
            at: [
                '127.0.0.1',
                '::1',
                '10.0.0.0/8',
                '172.16.0.0/12',
                '192.168.0.0/16',
                'fc00::/7',
            ],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // 魔方财务 zjmfCurl 带前导斜杠拼 path 会产生 /api/v2/zjmf//xxx 这类
        // 双斜杠路径；部分部署（Apache / merge_slashes off / artisan serve）
        // 不做折叠，路由直接 404。必须在路由解析前归一化，所以挂全局栈。
        $middleware->append(NormalizeZjmfUpstreamPath::class);

        $middleware->api(
            prepend: [
                // 计时放在最外层，才能覆盖 WAF、会话与业务逻辑的完整耗时；
                // 它只做两次 microtime()，不查库不解析 body。
                RecordRequestTiming::class,
                SetLocale::class,
                // WAF 放在靠前位置：可疑请求应在触及会话、认证与业务逻辑之前就被拒绝，
                // 既减少无谓开销，也避免攻击载荷进入更深的调用栈。
                WebApplicationFirewall::class,
                // 只补记认证中间件尚未记录就被提前返回的开放接口调用（典型是路由级
                // throttle:open-api 产生的 429）。必须位于 WAF 之后，WAF 拦截不落审计，
                // 避免攻击流量放大数据库写入；又必须早于路由中间件里的 throttle，
                // 才能在 429 响应返回时补上记录与请求编号。这里不解析 Bearer、不读请求体。
                AuditOpenApi::class,
                SetJsonEncodingOptions::class,
                EnsureFrontendRequestsAreStateful::class,
            ],
            append: [
                AppendSecurityHeaders::class,
                LogOperation::class,
            ]
        );

        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            return '/';
        });

        $middleware->validateCsrfTokens(except: [
            'api/*',
            'upload_image',
            // 安装向导运行于全新站点，session/cookie 域名与 HTTPS 可能尚未就绪，
            // 豁免 CSRF；防重放依赖安装锁（storage/app/install.lock）与限流。
            'install/*',
        ]);

        $middleware->alias([
            'permission' => CheckPermission::class,
            'ensure.admin' => EnsureAdminAuthenticated::class,
            'ensure.client' => EnsureClientAuthenticated::class,
            'api.key' => AuthenticateApiKey::class,
            'zjmf.upstream' => EnsureZjmfUpstreamAuthenticated::class,
            'log.operation' => LogOperation::class,
            'verify.alipay.callback' => VerifyAlipayCallbackSignature::class,
            'verify.payment.callback' => VerifyPaymentCallbackSignature::class,
            'verify.callback' => VerifyCallbackSignature::class,
            'verify.ticket.upstream.callback' => VerifyTicketUpstreamCallbackSignature::class,
            'verify.ticket.upstream.upload' => VerifyTicketUpstreamUploadToken::class,
            'ticket.upstream.upload.throttle' => TicketUpstreamUploadThrottle::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        SentryIntegration::handles($exceptions);

        // ZJMF 上游协议：HTTP 固定 200，业务状态放 body.status。
        // 魔方财务的 commonCurl 只在 HTTP 200 时解析 JSON 并识别 status=405（触发重登）；
        // 若这里返回 404/422/429/500，下游统一显示「请求失败,HTTP状态码:xxx」且不会重登，
        // 上游业务错误信息全部丢失。因此该前缀下所有异常都必须转成协议内响应。
        // 必须注册在通用 api/* 分支之前：异常回调按注册顺序匹配，先命中者生效。
        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/v2/zjmf/*')) {
                return null;
            }

            if ($exception instanceof AuthenticationException) {
                return response()->json(['status' => 405, 'msg' => '未登录或登录已过期'], 200);
            }

            if ($exception instanceof ValidationException) {
                $firstError = collect($exception->errors())->flatten()->first();

                return response()->json(['status' => 400, 'msg' => (string) ($firstError ?: '参数验证失败')], 200);
            }

            if ($exception instanceof ThrottleRequestsException) {
                return response()->json(['status' => 400, 'msg' => '请求过于频繁，请稍后再试'], 200);
            }

            if ($exception instanceof BusinessException) {
                return response()->json(['status' => 400, 'msg' => $exception->getMessage()], 200);
            }

            if ($exception instanceof NotFoundHttpException) {
                return response()->json(['status' => 400, 'msg' => '接口不存在'], 200);
            }

            Log::error('[zjmf-upstream] 未捕获异常', [
                'path' => $request->path(),
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return response()->json(['status' => 400, 'msg' => '上游处理异常，请稍后重试'], 200);
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponseBuilder::error(40100, '未登录或登录已过期', null, 401);
            }

            return null;
        });

        $exceptions->render(function (ValidationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponseBuilder::error(42200, '参数验证失败', [
                    'errors' => $exception->errors(),
                ], 422);
            }

            return null;
        });

        $exceptions->render(function (ModelNotFoundException $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponseBuilder::error(40400, '请求的资源不存在', null, 404);
            }

            return null;
        });

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponseBuilder::error(40400, '请求的接口不存在', null, 404);
            }

            return null;
        });

        // 限流触发统一返回中文 429 消息，避免 Symfony 默认英文文案。
        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if ($request->is('api/*')) {
                $response = ApiResponseBuilder::error(42900, '请求过于频繁，请稍后再试', null, 429);
                // 开放接口调用方依赖 Retry-After / X-RateLimit-* 决定退避节奏；
                // 通用中文 429 渲染不能把这些限流头吞掉。
                if ($request->is('api/v2/open/*')) {
                    $response->headers->add($exception->getHeaders());
                }

                return $response;
            }

            return null;
        });
        // 接住「意料之外」的异常。放在各具体处理器之后：它们对已知异常都已给出
        // 中文提示，这里只兜住剩下的。
        //
        // 不加这段时 Laravel 默认返回英文 {"message":"Server Error"}，而前端
        // errorMessage() 只信任含中文的消息，会把它掩码成「保存员工失败」这类通用
        // 文案——管理员既看不到原因，也拿不到排查线索。请求编号与响应头 X-Request-Id
        // 一致（由 LogOperation 中间件注入），可直接拿它去日志里定位。
        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*') || config('app.debug')) {
                // 调试模式保留 Laravel 默认的完整堆栈，不做遮蔽
                return null;
            }

            // 业务异常本身带可读中文（如「只有超级管理员可以指派超级管理员角色」、
            // 「不能停用最后一个超级管理员」），框架默认渲染会把 message 原样透出；
            // 这里必须放行，否则通用兜底会把这些具体提示覆盖掉。
            // Symfony 的 HTTP 异常同理：交回框架保持原有状态码，别把 403 变成 500。
            if ($exception instanceof BusinessException
                || $exception instanceof HttpExceptionInterface) {
                return null;
            }

            $requestId = trim((string) ($request->attributes->get('request_id')
                ?: $request->header('X-Request-Id', '')));

            Log::error('[api] 未处理异常', [
                'request_id' => $requestId,
                'method' => $request->method(),
                'path' => $request->path(),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            $message = $requestId !== ''
                ? "服务器内部错误，请联系管理员并提供请求编号：{$requestId}"
                : '服务器内部错误，请联系管理员';

            return ApiResponseBuilder::error(50000, $message, null, 500);
        });

        // 首次部署时允许执行生成密钥和 Composer 发现命令，其余场景仍强制要求 APP_KEY 已配置。

        if (empty(config('app.key'))) {
            $currentCommand = PHP_SAPI === 'cli'
                ? trim((string) ($_SERVER['argv'][1] ?? ''))
                : '';

            $allowedCommands = [
                'key:generate',
                'package:discover',
                'config:clear',
                'cache:clear',
                'optimize:clear',
            ];

            if (! in_array($currentCommand, $allowedCommands, true)) {
                // 全新部署的 Web 安装向导（/install）同样需要在 APP_KEY 未配置时放行，
                // 由 InstallService::ensureAppKey() 在安装流程内生成密钥。
                $requestPath = PHP_SAPI !== 'cli' ? (string) ($_SERVER['REQUEST_URI'] ?? '') : '';

                if (! str_starts_with($requestPath, '/install')) {
                    throw new RuntimeException('APP_KEY is not set. Run: php artisan key:generate');
                }
            }
        }

        // 生产环境强制 APP_DEBUG=false，防止异常堆栈泄漏数据库凭证等敏感信息。
        // 使用 config() 而非 env()，确保 config:cache 后仍能正确检测。
        if (config('app.env') === 'production' && config('app.debug') === true) {
            throw new RuntimeException('APP_DEBUG must be false in production.');
        }
    })->create();
