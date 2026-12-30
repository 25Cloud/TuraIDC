<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Models\ApiKeyUsageLog;
use App\Models\User;
use App\Services\OpenApi\ApiKeyUsageLogService;
use App\Support\UpstreamJwt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 上游服务商 API 主服务（本系统被魔方财务作为上游对接）。
 *
 * 鉴权复用一个普通客户账号：控制台开启 api_open 并配置
 * api_username/api_password 后，魔方财务用该账号调 /zjmf_api_login 换 JWT。
 */
class ZjmfUpstreamService
{
    /** JWT 有效期（秒），对齐魔方财务 createJwt 的 7200 */
    public const JWT_TTL = 7200;

    public function __construct(
        private readonly UpstreamCredentialPolicy $policy,
        private readonly ApiKeyUsageLogService $logs,
        private readonly UpstreamApiCredentialService $credentials,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('services.zjmf_upstream.enabled', true);
    }

    /**
     * 各入站协议使用独立签名密钥：财务 3.x 沿用 app.key，V10/local 用 HKDF 派生，
     * 三种令牌不能互换，选配页令牌也不能访问传统财务或另一协议的支付/主机接口。
     */
    public function jwtKey(string $protocol = 'finance'): string
    {
        $key = (string) config('app.key');
        if (trim($key) === '' || $key === 'base64:') {
            return '';
        }

        return match ($protocol) {
            'finance' => $key,
            'v10' => (string) hash_hkdf('sha256', $key, 32, 'zjmf/v10'),
            'local' => (string) hash_hkdf('sha256', $key, 32, 'zjmf/local'),
            default => '',
        };
    }

    /**
     * 将 V10 会话绑定到财务服务器出口 IP 与当前凭据（不把 IP/密码哈希写进令牌）。
     */
    public function credentialTag(User $user, string $ip, string $protocol): string
    {
        $key = $this->jwtKey($protocol);
        if ($key === '' || $ip === '' || ! $user->api_password) {
            return '';
        }

        return hash_hmac('sha256', 'credential:'.$user->id.':'.$ip.':'.$user->api_password, $key);
    }

    /**
     * @param  string  $ip  调用方 IP，用于白名单判定（与鉴权中间件同一口径）
     * @return array<string, mixed> 失败返回 {status:400,msg}；财务成功返回顶层 jwt，V10 返回 data.jwt
     */
    public function login(string $username, string $password, string $ip = '', string $protocol = 'finance'): array
    {
        $key = $this->jwtKey($protocol);
        if (! $this->enabled() || $key === '') {
            return ['status' => 400, 'msg' => '上游 API 未开放'];
        }

        $username = trim($username);
        if ($username === '' || $password === '' || ($protocol !== 'finance' && $ip === '')) {
            return ['status' => 400, 'msg' => '鉴权失败'];
        }

        $user = User::query()
            ->where(function ($query) use ($username) {
                $query->where('api_username', $username)
                    ->orWhere('email', $username);
            })
            ->first();

        // 密码校验先于策略判定，避免把「账号是否存在/是否开启接入」暴露给未通过鉴权的调用方。
        if (! $user instanceof User || ! Hash::check($password, (string) $user->api_password)) {
            return ['status' => 400, 'msg' => '鉴权失败'];
        }

        // 与鉴权中间件共用同一份准入判定（见 UpstreamCredentialPolicy）：
        // 登录放行但中间件拒绝会形成「登录成功 → 每次请求 405 → 魔方财务强制重登 →
        // 再登录成功 → 再 405」的死循环，下游表现为对接持续 405。
        $path = match ($protocol) {
            'v10' => 'api/v2/zjmf/v10/api/v1/auth',
            'local' => 'api/v2/zjmf/local/zjmf_api_login',
            default => 'api/v2/zjmf/zjmf_api_login',
        };
        $reason = $this->policy->rejectionReason($user, $ip);
        if ($reason === '' && $protocol === 'local' && $this->policy->localProductIds($user) === []) {
            $reason = '未授权本地代理商品';
        }
        if ($reason !== '') {
            $this->recordLogin($user, $ip, 403, $path);
            Log::warning('[zjmf-upstream] 登录被拒', [
                'reason' => $reason,
                'user_id' => (int) $user->id,
                'ip' => $ip,
            ]);

            return ['status' => 400, 'msg' => '鉴权失败：'.$reason];
        }

        $now = time();
        $claims = [
            'uid' => (int) $user->id,
            'is_api' => 1,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + self::JWT_TTL,
        ];

        if (in_array($protocol, ['v10', 'local'], true)) {
            $claims['credential'] = $this->credentialTag($user, $ip, $protocol);
            // 同一秒、同一出口的两次协议登录必须是独立会话，供后续购物车/幂等隔离使用。
            $claims['jti'] = bin2hex(random_bytes(16));
        }
        $jwt = UpstreamJwt::encode($claims, $key);
        $this->credentials->touchLastUsed($user);
        $this->recordLogin($user, $ip, 200, $path);

        return ['status' => 200, 'msg' => '鉴权成功']
            + ($protocol === 'v10' ? ['data' => ['jwt' => $jwt]] : ['jwt' => $jwt]);
    }

    /**
     * 登录事件进审计：魔方链路此前没有任何调用留痕，出问题时无法回答
     * 「谁在哪个 IP 什么时候来换过 JWT」。
     */
    private function recordLogin(User $user, string $ip, int $statusCode, string $path): void
    {
        try {
            $this->logs->record(
                0,
                (int) $user->id,
                'POST',
                $path,
                $statusCode,
                $ip,
                0,
                ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM,
            );
        } catch (Throwable $exception) {
            Log::warning('[zjmf-upstream] 审计写入失败', ['error' => $exception->getMessage()]);
        }
    }
}
