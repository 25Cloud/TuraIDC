<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\OAuth\ExchangeOAuthCodeRequest;
use App\Http\Requests\Client\V2\OAuth\StartOAuthRequest;
use App\Models\OAuthProvider;
use App\Services\Auth\OAuth\OAuthLoginService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 配置驱动的第三方登录。
 *
 * 与既有的插件式 /auth/social/{channel}/* 并存：插件走插件，配置表走这里。
 * 回调不直接带 token 回前端，而是 302 到控制台并只带一个一次性 exchange code，
 * 由前端用 XHR 换取正式 token——URL 会进浏览器历史、Referer 与日志。
 */
class OAuthController extends Controller
{
    public function __construct(private readonly OAuthLoginService $oauthLoginService) {}

    /**
     * 登录页第三方按钮的数据来源：只回启用且配齐凭据的，草稿不露脸。
     */
    public function providers(): JsonResponse
    {
        try {
            $list = OAuthProvider::query()
                ->enabled()
                ->ordered()
                ->get()
                ->filter(fn (OAuthProvider $provider): bool => $provider->isConfigured())
                ->values()
                ->map(fn (OAuthProvider $provider): array => [
                    'code' => $provider->code,
                    'name' => $provider->name,
                    'driver' => $provider->driver,
                    'icon' => $provider->icon,
                    'auto_register' => (bool) $provider->auto_register,
                ])->all();
        } catch (\Throwable $exception) {
            // 临时诊断：把真实异常原样抛出，PHPUnit 失败输出会带完整消息，定位后移除
            throw new \RuntimeException('OAUTH-DEBUG: '.$exception->getMessage(), 0, $exception);
        }

        return $this->success(['list' => $list]);
    }

    public function start(StartOAuthRequest $request, string $provider): JsonResponse
    {
        $user = $request->user();
        $intent = (string) ($request->validated('intent') ?? 'login');

        try {
            $result = $this->oauthLoginService->start(
                $provider,
                [
                    'intent' => $intent,
                    // 绑定意图必须来自已登录用户；登录意图下这里恒为 null
                    // 显式判空而不是 ?->id ?? 0：公开路由下未登录是合法状态，
                    // 写成 nullsafe + null coalesce 组合会触发 PHPStan 的冗余告警。
                    'user_id' => $intent === 'bind' && $user !== null ? (int) $user->id : null,
                    'redirect_to' => (string) ($request->validated('redirect_to') ?? ''),
                ],
                $this->oauthLoginService->callbackUrl(),
            );
        } catch (BusinessException $exception) {
            // 未配置/已禁用的提供商：422 让前端提示「该方式暂不可用」，
            // 而不是把服务端故障（真异常）混进来。
            return $this->error(42200, $exception->getMessage());
        }

        return $this->success($result);
    }

    /**
     * 服务商回调。这里必须返回浏览器跳转（而不是 JSON），
     * 因为调用方是第三方服务商的整页重定向，不是 XHR。
     */
    public function callback(Request $request): RedirectResponse
    {
        $state = (string) $request->query('state', '');
        $code = (string) $request->query('code', '');
        $error = (string) $request->query('error', '');

        $consoleUrl = rtrim((string) config('idc.client_console_url', ''), '/');

        if ($error !== '') {
            // 用户在服务商页面点了拒绝：回到登录页并带上错误原因
            return redirect()->away($consoleUrl.'/login?social_error='.rawurlencode($error));
        }

        if ($code === '' || $state === '') {
            return redirect()->away($consoleUrl.'/login?social_error=missing_code');
        }

        try {
            $result = $this->oauthLoginService->handleCallback(
                $code,
                $state,
                (string) $request->ip(),
                $request->userAgent(),
            );
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->away($consoleUrl.'/login?social_error=exchange_failed');
        }

        // 绑定流程发起时带了 redirect_to：回发起页（个人中心），code 仍走一次性 exchange
        $redirectTo = (string) ($result['redirect_to'] ?? '');

        if ($redirectTo !== '' && str_starts_with($redirectTo, '/')) {
            return redirect()->away(
                $consoleUrl.$redirectTo.'?social_exchange='.rawurlencode($result['code'])
            );
        }

        return redirect()->away(
            $consoleUrl.'/login?social_exchange='.rawurlencode($result['code'])
        );
    }

    public function exchange(ExchangeOAuthCodeRequest $request): JsonResponse
    {
        return $this->success(
            $this->oauthLoginService->exchange((string) $request->validated('code'))
        );
    }
}
