<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\SocialLoginService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 第三方登录编排（配置驱动的通用 OAuth）。
 *
 * 分工：
 * - 本服务负责「状态机」：发起授权、回调校验、身份落库、登录意图分流；
 * - OAuthDriverInterface 负责「协议细节」；
 * - SocialLoginService 负责「绑定关系」（已有实现，直接复用，避免第二套真源）；
 * - AuthService::issueClientSession 负责「签发 token」，两步验证由它内部拦截。
 *
 * 关键安全约束：
 * 1. state 一次性消费（SocialLoginService::consumeState 用 pull）；
 * 2. PKCE verifier 只存在服务端缓存里，不经过浏览器；
 * 3. 回调后不直接把 token 塞进 URL，而是换一个 30 秒的一次性 exchange code，
 *    由前端用 XHR 换正式 token（URL 会进浏览器历史与 Referer）。
 */
class OAuthLoginService
{
    private const PKCE_CACHE_PREFIX = 'oauth:pkce:';

    private const EXCHANGE_CACHE_PREFIX = 'oauth:exchange:';

    private const EXCHANGE_TTL_SECONDS = 30;

    public function __construct(
        private readonly SocialLoginService $socialLoginService,
        private readonly AuthService $authService,
        private readonly OAuthDriverFactory $driverFactory,
    ) {}

    /**
     * 发起授权：返回前端该跳去的地址。
     *
     * @param  array{intent: string, user_id?: int|null, redirect_to?: string}  $context
     * @return array{url: string, state: string}
     */
    public function start(string $providerCode, array $context, string $callbackUrl): array
    {
        $provider = $this->resolveEnabledProvider($providerCode);
        $driver = $this->driverFactory->make($provider);

        // intent 是契约里的必填项，由调用方（控制器）固定传入
        $intent = (string) $context['intent'];

        // GitHub 不支持 PKCE，此时 verifier 留空，驱动自行忽略
        $codeVerifier = Str::random(64);

        $state = $this->socialLoginService->issueState($provider->code, $provider->code, [
            'intent' => $intent,
            'user_id' => $context['user_id'] ?? null,
        ]);

        Cache::put(
            self::PKCE_CACHE_PREFIX.sha1($state),
            [
                'code_verifier' => $codeVerifier,
                'redirect_to' => (string) ($context['redirect_to'] ?? ''),
            ],
            600
        );

        return [
            'url' => $driver->authorizationUrl($provider, $callbackUrl, $state, $codeVerifier),
            'state' => $state,
        ];
    }

    /**
     * 处理回调：换令牌、取资料、决定 登录/注册/绑定，最后发一次性 exchange code。
     *
     * redirect_to 只在绑定流程出现（回调 302 落回发起页），登录流程固定回登录页。
     *
     * @return array{action: string, code: string, token?: string, requires_2fa?: bool, challenge_token?: string, profile?: array<string, bool|string>, redirect_to?: string}
     */
    public function handleCallback(string $code, string $state, string $ip, ?string $userAgent): array
    {
        $statePayload = $this->socialLoginService->consumeState($state);
        $provider = $this->resolveEnabledProvider($statePayload['provider']);

        $pkce = Cache::pull(self::PKCE_CACHE_PREFIX.sha1($state));
        $codeVerifier = is_array($pkce) ? (string) ($pkce['code_verifier'] ?? '') : '';
        $redirectTo = is_array($pkce) ? (string) ($pkce['redirect_to'] ?? '') : '';

        $driver = $this->driverFactory->make($provider);
        $token = $driver->exchangeCode($provider, $code, $this->callbackUrl(), $codeVerifier);
        $profile = $driver->fetchProfile($provider, $token);

        $intent = $statePayload['intent'];

        // 绑定意图：把当前登录账号与该第三方身份关联，不签发新 token
        if ($intent === 'bind') {
            $userId = (int) ($statePayload['user_id'] ?? 0);
            $user = $userId > 0 ? User::query()->find($userId) : null;

            if (! $user instanceof User) {
                throw new BusinessException('绑定第三方账号需要先登录', 40100, 401);
            }

            $this->socialLoginService->bind($user, $provider->code, $provider->code, [
                'social_uid' => $profile['uid'],
                'nickname' => $profile['nickname'],
                'email' => $profile['email'],
                'avatar' => $profile['avatar'],
            ]);

            return ['action' => 'bound', 'code' => $this->issueExchangeCode(['action' => 'bound', 'user_id' => (int) $user->id])];
        }

        // 登录意图：先看这个第三方身份有没有绑过本地账号
        $boundUser = $this->socialLoginService->findBoundUser($provider->code, $provider->code, $profile['uid']);

        if (! $boundUser instanceof User) {
            // 没绑过：只有上游确认「邮箱已验证」**且**站长显式开启该服务商的
            // 「邮箱可信」开关，才能按邮箱认领同邮箱的本地账号 / 自动注册。
            // - 未验证的邮箱谁都能在上游填成别人的地址，直接认领等于任意账号接管；
            // - 部分服务商对 email_verified 的声明不可靠（漏填、写死 true、不强制验证邮箱），
            //   所以默认关闭，由站长按服务商逐个启用（生产默认值见迁移）。
            $emailTrusted = (bool) ($provider->email_claim_enabled ?? false);
            $emailVerified = $emailTrusted && $profile['email'] !== '' && $profile['email_verified'];
            $emailUnverified = $profile['email'] !== '' && ! $emailVerified;
            $boundUser = $emailVerified
                ? User::query()->where('email', $profile['email'])->first()
                : null;

            if ($boundUser instanceof User) {
                $this->socialLoginService->bind($boundUser, $provider->code, $provider->code, [
                    'social_uid' => $profile['uid'],
                    'nickname' => $profile['nickname'],
                    'email' => $profile['email'],
                    'avatar' => $profile['avatar'],
                ]);
            } elseif (! $provider->auto_register || $emailUnverified) {
                // 不允许自动注册，或邮箱未验证（自动建号会抢注他人邮箱）：
                // 把资料交给前端预填注册表单，用户补完资料再注册
                return [
                    'action' => 'register',
                    'code' => $this->issueExchangeCode([
                        'action' => 'register',
                        'provider' => $provider->code,
                        'profile' => $profile,
                    ]),
                    'profile' => $profile,
                ];
            } else {
                $boundUser = $this->registerFromProfile($provider, $profile);
            }
        }

        // 统一走既有会话签发：两步验证在这里被拦截，OAuth 无法绕过
        $session = $this->authService->issueClientSession($boundUser, $ip, $userAgent);

        // redirect_to 只在绑定流程里有意义：绑定完成后回到发起页（个人中心），
        // 登录流程固定回登录页消费 exchange code。
        if ($redirectTo !== '') {
            return [
                'action' => 'bound',
                'redirect_to' => $redirectTo,
                'code' => $this->issueExchangeCode(['action' => 'bound', 'user_id' => (int) $boundUser->id]),
            ];
        }

        return [
            'action' => isset($session['requires_2fa']) ? 'requires_2fa' : 'login',
            'code' => $this->issueExchangeCode([
                'action' => 'login',
                'user_id' => (int) $boundUser->id,
                'token' => (string) ($session['token'] ?? ''),
                // 与密码登录同构的会话载荷：前端 applySessionPayload 直接消费，
                // 不需要为了拿用户资料再多打一次 /auth/info
                'user' => $session['user'] ?? null,
                'requires_2fa' => (bool) ($session['requires_2fa'] ?? false),
                'challenge_token' => (string) ($session['challenge_token'] ?? ''),
            ]),
            'requires_2fa' => (bool) ($session['requires_2fa'] ?? false),
            'challenge_token' => (string) ($session['challenge_token'] ?? ''),
        ];
    }

    /**
     * 用一次性 exchange code 换正式结果（前端 XHR 调用，避免 token 出现在 URL）。
     *
     * @return array<string, mixed>
     */
    public function exchange(string $code): array
    {
        $payload = Cache::pull(self::EXCHANGE_CACHE_PREFIX.sha1(trim($code)));

        if (! is_array($payload)) {
            throw new BusinessException('登录凭据已失效，请重新发起第三方登录', 42200, 422);
        }

        return $payload;
    }

    /**
     * 回调地址固定由后端生成：redirect_uri 必须在服务商后台登记过，
     * 拼错一个斜杠就会 invalid_request，所以只允许一个来源。
     */
    public function callbackUrl(): string
    {
        return rtrim((string) config('idc.public_api_url', config('app.url')), '/')
            .'/api/v2/client/auth/social/oauth/callback';
    }

    /**
     * @param  array{uid: string, nickname: string, email: string, email_verified: bool, avatar: string}  $profile
     */
    private function registerFromProfile(OAuthProvider $provider, array $profile): User
    {
        if ($profile['email'] === '') {
            throw new BusinessException('第三方账号未提供邮箱，无法自动注册，请改用邮箱注册后绑定', 42200, 422);
        }

        $user = User::query()->create([
            'email' => $profile['email'],
            // 第三方登录不设可用密码：随机 32 字节，等价于「只能用第三方登录」
            'password' => Str::random(32),
            'nickname' => $profile['nickname'] !== '' ? $profile['nickname'] : $profile['email'],
            'status' => 1,
        ]);

        $this->socialLoginService->bind($user, $provider->code, $provider->code, [
            'social_uid' => $profile['uid'],
            'nickname' => $profile['nickname'],
            'email' => $profile['email'],
            'avatar' => $profile['avatar'],
        ]);

        return $user;
    }

    private function resolveEnabledProvider(string $code): OAuthProvider
    {
        $code = trim($code);

        $provider = $code !== ''
            ? OAuthProvider::query()->enabled()->where('code', $code)->first()
            : null;

        // 未启用或没配齐凭据都不该被用户端触发：给同一条提示，不泄漏配置细节
        if (! $provider instanceof OAuthProvider || ! $provider->isConfigured()) {
            throw new BusinessException('该第三方登录方式暂不可用', 42200, 422);
        }

        return $provider;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function issueExchangeCode(array $payload): string
    {
        $code = Str::random(48);

        Cache::put(self::EXCHANGE_CACHE_PREFIX.sha1($code), $payload, self::EXCHANGE_TTL_SECONDS);

        return $code;
    }
}
