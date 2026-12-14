<?php

declare(strict_types=1);

namespace App\Services\Auth\TwoFactor;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 两步验证登录挑战（challenge）的一次性凭证。
 *
 * 设计要点（与「中间件事后拦截」的分野）：
 * - 密码校验通过后**不签发**正式 token，只发一个 5 分钟有效的随机挑战号；
 * - user_id 只存在于缓存值里，接口从不接受请求体传入的 user_id —— 否则
 *   攻击者只要拿到一个 challenge_token 就能指定任意账号换 token；
 * - 消费用 pull（取出即删），一次有效，重放拿不到第二次；
 * - 绑定 User-Agent 指纹：挑战是在哪台浏览器发起的，就只认那台浏览器完成验证。
 *
 * 缓存选择与 AuthService::issueAdminLoginAsCode 一致（redis_volatile），
 * 它不会因为业务缓存被 flush 而误伤，也不会把挑战号落库。
 */
class LoginChallengeService
{
    /** 挑战有效期（秒）：留够用户找手机、输验证码的时间，又短到不足以被慢慢爆破 */
    public const TTL_SECONDS = 300;

    private const CACHE_PREFIX = '2fa:challenge:';

    private const STORE = 'redis_volatile';

    /** 可用验证方式，前端据此渲染「验证码 / 恢复码」切换 */
    public const METHODS = ['totp', 'recovery'];

    private const LOGIN_METHODS = ['password', 'code', 'social', 'register'];

    /**
     * 签发挑战。
     *
     * @return array{challenge_token: string, methods: list<string>, expires_at: string, expires_in: int}
     */
    public function issue(
        string $userType,
        int $userId,
        string $loginMethod,
        string $ip = '',
        ?string $userAgent = null,
    ): array {
        $token = Str::random(64);
        $userAgentHash = $this->hashUserAgent($userAgent);

        Cache::store(self::STORE)->put($this->cacheKey($token), [
            'user_type' => $userType,
            'user_id' => $userId,
            'login_method' => in_array($loginMethod, self::LOGIN_METHODS, true) ? $loginMethod : 'password',
            'ip' => $ip !== '' ? $ip : null,
            'ua_hash' => $userAgentHash !== '' ? $userAgentHash : null,
            'created_at' => now()->format('Y-m-d H:i:s'),
            // 显式记截止时间：缓存 TTL 与响应里给前端的 expires_at 必须同源，避免两处各算一遍
            'expires_at' => now()->addSeconds(self::TTL_SECONDS)->format('Y-m-d H:i:s'),
        ], now()->addSeconds(self::TTL_SECONDS));

        return [
            'challenge_token' => $token,
            'methods' => self::METHODS,
            'expires_at' => now()->addSeconds(self::TTL_SECONDS)->toIso8601String(),
            'expires_in' => self::TTL_SECONDS,
        ];
    }

    /**
     * 解析挑战（校验身份类型与 UA 绑定，但不消费）。
     *
     * 一次性语义以「成功换出 token」为准：验证码输错时挑战保留，用户可以直接重试，
     * 不必回到第一步重输密码；校验通过后调用方必须调 forget() 作废挑战，
     * 此后重放一律失败。
     *
     * @return array{user_type: string, user_id: int, login_method: string, ip: ?string, created_at: string}|null
     */
    public function resolve(string $token, string $userType, ?string $userAgent = null): ?array
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        $payload = Cache::store(self::STORE)->get($this->cacheKey($token));
        if (! is_array($payload)) {
            return null;
        }

        // 身份类型必须一致：客户端挑战不能拿去换管理端 token
        if ((string) ($payload['user_type'] ?? '') !== $userType) {
            return null;
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            return null;
        }

        // UA 绑定：签发侧记了就必须对上，且交换侧为空一律拒绝（否则攻击者
        // 截获挑战号后发一个不带 User-Agent 的请求即可绕过绑定）。
        // 签发侧为空说明那次登录请求本身没带 UA（脚本化调用），无从绑定，维持放行。
        $issuedUaHash = trim((string) ($payload['ua_hash'] ?? ''));
        if ($issuedUaHash !== '') {
            $currentUaHash = $this->hashUserAgent($userAgent);
            if ($currentUaHash === '' || ! hash_equals($issuedUaHash, $currentUaHash)) {
                return null;
            }
        }

        return [
            'user_type' => $userType,
            'user_id' => $userId,
            'login_method' => (string) ($payload['login_method'] ?? 'password'),
            'ip' => isset($payload['ip']) ? (string) $payload['ip'] : null,
            'created_at' => (string) ($payload['created_at'] ?? ''),
        ];
    }

    /**
     * 只读读取挑战（不消费）。
     *
     * 唯一用途：两步验证恢复流程（邮箱/手机验证码找回）需要核对「挑战对应的
     * 账号绑定邮箱/手机」来发送恢复验证码。恢复验证成功走 forget() 显式作废，
     * 恢复失败不消费——挑战本身不构成任何访问能力，重放只有在成功后才可能。
     *
     * UA 绑定同样校验：恢复入口的攻击面与登录第二步一致。
     */
    public function peek(string $token, string $userType, ?string $userAgent = null): ?array
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        $payload = Cache::store(self::STORE)->get($this->cacheKey($token));
        if (! is_array($payload)) {
            return null;
        }

        if ((string) ($payload['user_type'] ?? '') !== $userType) {
            return null;
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            return null;
        }

        $issuedUaHash = trim((string) ($payload['ua_hash'] ?? ''));
        if ($issuedUaHash !== '') {
            $currentUaHash = $this->hashUserAgent($userAgent);
            if ($currentUaHash === '' || ! hash_equals($issuedUaHash, $currentUaHash)) {
                return null;
            }
        }

        return [
            'user_type' => $userType,
            'user_id' => $userId,
            'login_method' => (string) ($payload['login_method'] ?? 'password'),
        ];
    }

    /**
     * 作废挑战。只有在验证通过、即将签发正式 token 时调用：
     * 这之后同一个 challenge_token 的任何请求都拿不到第二次机会。
     */
    public function forget(string $token): void
    {
        $token = trim($token);
        if ($token === '') {
            return;
        }

        Cache::store(self::STORE)->forget($this->cacheKey($token));
    }

    /**
     * UA 指纹：归一化空白与大小写后哈希，避免同一浏览器因大小写差异被误判。
     */
    public function hashUserAgent(?string $userAgent): string
    {
        $normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $userAgent), 'UTF-8')) ?? '';

        return $normalized !== '' ? hash('sha256', $normalized) : '';
    }

    private function cacheKey(string $token): string
    {
        return self::CACHE_PREFIX.sha1($token);
    }
}
