<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Contracts\Integrations\Social\SocialLoginProvider;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\SocialLoginPluginResolver;
use App\Services\Auth\SocialLoginService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 第三方登录（彩虹聚合登录）。
 *
 * 流程分三段，都在这里收口：
 *   providers → 登录页据此渲染按钮；
 *   redirect  → 拿 state 与跳转地址，把用户送出站；
 *   callback  → 校验 state、换用户信息、绑定或登录。
 *
 * 控制器只做参数整理与响应组装，账号语义全在 SocialLoginService。
 *
 * 依赖的是 SocialLoginProvider 接口而不是插件类：插件命名空间不在 composer autoload 里，
 * 静态分析期不可见，直接引用会让 PHPStan 把整片调用判为 unknown class。
 */
class SocialAuthController extends Controller
{
    public function __construct(
        private SocialLoginService $socialLoginService,
        private SocialLoginPluginResolver $pluginResolver,
        private AuthService $authService,
    ) {}

    /**
     * 当前站点启用了哪些第三方登录渠道。
     *
     * 未安装/未启用/未填凭据时返回空列表，前端整块不渲染——
     * 这样不会出现「按钮点下去只报配置错误」的体验。
     */
    public function providers(): JsonResponse
    {
        $provider = $this->optionalProvider();

        if (! $provider instanceof SocialLoginProvider || ! $provider->isEnabled()) {
            return $this->success(['providers' => [], 'auto_register' => false]);
        }

        $labels = $provider->channelLabels();
        $list = [];

        foreach ($provider->enabledChannels() as $channel) {
            $list[] = [
                'provider' => $provider->key(),
                'channel' => $channel,
                'label' => $labels[$channel] ?? $channel,
            ];
        }

        return $this->success([
            'providers' => $list,
            'auto_register' => $provider->autoRegisterEnabled(),
        ]);
    }

    /**
     * 发起第三方登录：返回跳转地址（前端自己 location.href）。
     *
     * 之所以不在这里 302 而是把地址交给前端，是因为这是 XHR 接口，
     * 浏览器不会跟随 XHR 的 302 到跨域站点；由前端跳转可控且便于报错提示。
     */
    public function redirect(Request $request, string $channel): JsonResponse
    {
        $provider = $this->requireProvider();

        $data = $request->validate([
            'redirect_uri' => ['required', 'string', 'max:512'],
        ]);

        $channel = strtolower(trim($channel));
        $state = $this->socialLoginService->issueState(
            $provider->key(),
            $channel,
            ['intent' => 'login']
        );

        $url = $provider->authorizeUrl($channel, (string) $data['redirect_uri'], $state);

        return $this->success([
            'redirect_url' => $url,
            'state' => $state,
        ]);
    }

    /**
     * 第三方回调。
     *
     * 安全要点（每一条都不可省）：
     *  1. state 必须存在且未过期（一次性消费）；
     *  2. 只用「绑定表」判定账号，不按昵称/头像猜；
     *  3. 未绑定的第三方身份不自动登入任何既有账号——auto_register 关闭时直接拒绝。
     */
    public function callback(Request $request): JsonResponse
    {
        $provider = $this->requireProvider();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:512'],
            'state' => ['required', 'string', 'max:128'],
        ]);

        $context = $this->socialLoginService->consumeState((string) $data['state']);

        if ($context['provider'] !== $provider->key()) {
            throw new BusinessException('第三方登录请求与当前插件不匹配', 42200, 422);
        }

        $channel = $context['channel'];

        // 换用户信息：这一步才真正和聚合服务交互，失败会抛业务异常。
        $profile = $provider->fetchUser($channel, (string) $data['code']);

        $user = $this->socialLoginService->findBoundUser(
            $provider->key(),
            $channel,
            $profile['social_uid']
        );

        if (! $user instanceof User) {
            // 未绑定：不自动登入任何账号。
            // 交给前端走「补填邮箱/手机号注册」或「先登录再绑定」，由 auto_register 决定可行性。
            return $this->success([
                'bound' => false,
                'auto_register' => $provider->autoRegisterEnabled(),
                'channel' => $channel,
                'nickname' => $profile['nickname'],
                'avatar' => $profile['avatar'],
                'social_uid' => $profile['social_uid'],
                'login_token' => null,
            ], '该第三方账号尚未绑定本站账号');
        }

        // 已绑定：用统一入口签发会话（登录通知、异地提醒、last_login 都走同一条路）。
        $result = $this->authService->issueClientSession(
            $user,
            (string) $request->ip(),
            $request->userAgent()
        );

        // 已启用两步验证：不签发 token，改发挑战。bound 仍为 true（第三方身份
        // 已核对通过），前端凭 requires_2fa 留在本页进入第二步，而不是误判成「未绑定」。
        if (($result['requires_2fa'] ?? false) === true) {
            return $this->success([
                'bound' => true,
                'auto_register' => $provider->autoRegisterEnabled(),
                'channel' => $channel,
                'nickname' => $profile['nickname'],
                'avatar' => $profile['avatar'],
                'social_uid' => $profile['social_uid'],
                'requires_2fa' => true,
                'login_token' => null,
                'challenge_token' => (string) ($result['challenge_token'] ?? ''),
                'methods' => (array) ($result['methods'] ?? []),
                'expires_at' => (string) ($result['expires_at'] ?? ''),
                'expires_in' => (int) ($result['expires_in'] ?? 0),
            ], '需要两步验证');
        }

        return $this->success([
            'bound' => true,
            'auto_register' => $provider->autoRegisterEnabled(),
            'channel' => $channel,
            'nickname' => $profile['nickname'],
            'avatar' => $profile['avatar'],
            'social_uid' => $profile['social_uid'],
            'login_token' => $result['token'],
            'user' => $result['user'],
        ], '登录成功');
    }

    /**
     * 已登录用户：绑定当前第三方身份。
     */
    public function bind(Request $request): JsonResponse
    {
        $provider = $this->requireProvider();
        $user = $this->requireUser($request);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:512'],
            'state' => ['required', 'string', 'max:128'],
        ]);

        $context = $this->socialLoginService->consumeState((string) $data['state']);

        if ($context['intent'] !== 'bind' || (int) ($context['user_id'] ?? 0) !== (int) $user->id) {
            throw new BusinessException('绑定请求校验失败，请重新发起', 42200, 422);
        }

        $profile = $provider->fetchUser($context['channel'], (string) $data['code']);

        $binding = $this->socialLoginService->bind($user, $provider->key(), $context['channel'], $profile);

        return $this->success([
            'channel' => (string) $binding->channel,
            'nickname' => (string) $binding->nickname,
        ], '绑定成功');
    }

    /**
     * 已登录用户：解绑。
     */
    public function unbind(Request $request, string $channel): JsonResponse
    {
        $provider = $this->optionalProvider();
        $user = $this->requireUser($request);

        $this->socialLoginService->unbind(
            $user,
            $provider instanceof SocialLoginProvider ? $provider->key() : SocialLoginPluginResolver::DEFAULT_PROVIDER,
            strtolower(trim($channel))
        );

        return $this->success(null, '已解绑');
    }

    /**
     * 已登录用户：当前绑定列表。
     */
    public function bindings(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);

        return $this->success(['bindings' => $this->socialLoginService->bindingsFor($user)]);
    }

    /**
     * 取插件实例；插件未安装时返回 null（供只读接口静默降级）。
     */
    private function optionalProvider(): ?SocialLoginProvider
    {
        try {
            return $this->pluginResolver->resolve();
        } catch (BusinessException) {
            return null;
        }
    }

    /**
     * @throws BusinessException
     */
    private function requireProvider(): SocialLoginProvider
    {
        $provider = $this->optionalProvider();

        if (! $provider instanceof SocialLoginProvider) {
            throw new BusinessException('本功能尚未开放，请联系站点管理员', 42200, 422);
        }

        if (! $provider->isEnabled()) {
            throw new BusinessException('本功能尚未开放，请联系站点管理员', 42200, 422);
        }

        return $provider;
    }

    /**
     * @throws BusinessException
     */
    private function requireUser(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new BusinessException('请先登录后操作', 40100, 401);
        }

        return $user;
    }
}
