<?php

declare(strict_types=1);

namespace App\Services\Auth\WebAuthn;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\WebAuthnCredential;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;

/**
 * Passkey（WebAuthn）注册与认证。
 *
 * 为什么依赖 lbuchs/WebAuthn（MIT，纯 PHP）：WebAuthn 的 CBOR 解析、COSE
 * 公钥转换、attestation/assertion 签名校验都是密码学细节，手写等于自己造
 * 安全漏洞；这个库无框架依赖、单类实现，比 spomky-labs 全家桶轻。
 *
 * 两个关键约定：
 * - challenge 一次性：签发时写入缓存（5 分钟），验证时取出即删，重放拿不到
 *   第二次机会。
 * - 身份只由服务端解出：登录第一步按账号名查凭证，第二步用 user_id 校验
 *   凭证归属，客户端传来的账号标识只用于「找谁」。
 *
 * 本服务不签会话：assertion 通过后返回凭证归属，会话由 AuthService 收尾，
 * 与密码登录共用同一段 last_login / 登录日志 / token 签发逻辑。
 */
final class WebAuthnService
{
    /** challenge 缓存时长（秒） */
    private const CHALLENGE_TTL_SECONDS = 300;

    /**
     * 浏览器侧认证器弹窗的超时（秒）。
     *
     * 与 challenge 缓存时长分开：原来两处共用 300，等于让 Windows Hello / 安全密钥
     * 的弹窗挂满 5 分钟，用户看到的就是「点了没反应」，最后等来一个超时；服务端
     * 校验窗口不需要跟着缩短，一次性 challenge 该留多久还留多久。
     */
    private const AUTHENTICATOR_TIMEOUT_SECONDS = 60;

    /** Passkey 允许的 attestation 传输格式：我们不做 attestation 白名单校验 */
    private const ATTESTATION_FORMATS = ['none', 'android-key', 'android-safetynet', 'apple', 'fido-u2f', 'packed', 'tpm'];

    /** 每账号最多绑定的 Passkey 数量（防止无限绑定） */
    private const MAX_CREDENTIALS = 10;

    /**
     * 下发注册挑战（已登录用户添加 Passkey）。
     *
     * @return array{publicKey: array<string, mixed>, challenge_token: string}
     */
    public function createRegistrationOptions(string $userType, int $userId, string $username, string $displayName = ''): array
    {
        $this->assertCredentialQuota($userType, $userId);

        $excludeIds = WebAuthnCredential::query()
            ->forIdentity($userType, $userId)
            ->pluck('credential_id')
            ->map(fn ($id) => $this->decodeBase64Url((string) $id))
            ->filter()
            ->values()
            ->all();

        $webAuthn = $this->makeWebAuthn();

        $args = $webAuthn->getCreateArgs(
            $userId.':'.$username,
            $username,
            $displayName !== '' ? $displayName : $username,
            self::AUTHENTICATOR_TIMEOUT_SECONDS,
            true,   // resident key：支持无用户名登录
            true,   // 要求用户验证（生物识别 / PIN）
            null,
            $excludeIds,
        );

        return [
            'publicKey' => $args->publicKey,
            'challenge_token' => $this->storeChallenge($webAuthn->getChallenge()),
        ];
    }

    /**
     * 校验 attestation 并落库。
     *
     * @param  array<string, mixed>  $payload
     */
    public function register(string $userType, int $userId, array $payload): WebAuthnCredential
    {
        $challenge = $this->consumeChallenge((string) ($payload['challenge_token'] ?? ''));
        $webAuthn = $this->makeWebAuthn();

        try {
            $data = $webAuthn->processCreate(
                $this->decodeBase64Url((string) ($payload['client_data_json'] ?? '')),
                $this->decodeBase64Url((string) ($payload['attestation_object'] ?? '')),
                $challenge,
                true,
                true,
            );
        } catch (\Throwable $exception) {
            throw new BusinessException('Passkey 校验失败：'.$exception->getMessage(), 42200, 422);
        }

        $credentialIdBinary = $data->credentialId instanceof ByteBuffer
            ? $data->credentialId->getBinaryString()
            : (string) $data->credentialId;
        $credentialId = $this->encodeBase64Url($credentialIdBinary);
        $hash = hash('sha256', $credentialId);

        if (WebAuthnCredential::query()->where('credential_hash', $hash)->exists()) {
            throw new BusinessException('该 Passkey 已经绑定过了', 42200, 422);
        }

        $transports = collect((array) ($payload['transports'] ?? []))
            ->map(fn ($item) => strtolower(trim((string) $item)))
            ->filter(fn (string $item) => in_array($item, ['usb', 'nfc', 'ble', 'hybrid', 'internal'], true))
            ->unique()
            ->values()
            ->all();

        return WebAuthnCredential::query()->create([
            'user_type' => $userType,
            'user_id' => $userId,
            'credential_id' => $credentialId,
            'credential_hash' => $hash,
            'public_key' => (string) $data->credentialPublicKey,
            'sign_count' => max((int) $data->signatureCounter, 0),
            'aaguid' => Str::substr((string) $data->AAGUID, 0, 64) ?: null,
            'label' => Str::substr(trim((string) ($payload['label'] ?? '')), 0, 100),
            'transports' => $transports,
        ]);
    }

    /**
     * 无密码登录第一步：按账号名下发 allowCredentials 挑战。
     *
     * 账号不存在、没绑 Passkey、账号禁用都返回同一个错误：这个接口免鉴权，
     * 错误文案不能变成「这个账号有没有 Passkey」的探测器。
     *
     * @return array{publicKey: array<string, mixed>, challenge_token: string, user_id: int}
     */
    public function createLoginOptions(string $userType, string $identifier): array
    {
        $user = $this->findAuthUser($userType, $identifier);
        $credentials = $user === null
            ? collect()
            : WebAuthnCredential::query()->forIdentity($userType, (int) $user->id)->get();

        if ($user === null || $credentials->isEmpty()) {
            throw new BusinessException('该账号未绑定 Passkey', 42200, 422);
        }

        if ((int) $user->status !== 1) {
            throw new BusinessException('该账号未绑定 Passkey', 42200, 422);
        }

        $webAuthn = $this->makeWebAuthn();

        $args = $webAuthn->getGetArgs(
            $credentials->map(fn (WebAuthnCredential $credential) => $this->decodeBase64Url((string) $credential->credential_id))
                ->filter()
                ->values()
                ->all(),
            self::AUTHENTICATOR_TIMEOUT_SECONDS,
            true,
            true,
            true,
            true,
            true,
            true,
        );

        return [
            'publicKey' => $args->publicKey,
            'challenge_token' => $this->storeChallenge($webAuthn->getChallenge()),
            'user_id' => (int) $user->id,
        ];
    }

    /**
     * 校验 assertion。通过后返回凭证（其 user_id 即登录账号），并回写计数器。
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyLogin(string $userType, array $payload): WebAuthnCredential
    {
        $challenge = $this->consumeChallenge((string) ($payload['challenge_token'] ?? ''));

        $credential = WebAuthnCredential::query()
            ->forIdentity($userType, (int) ($payload['user_id'] ?? 0))
            ->where('credential_hash', hash('sha256', trim((string) ($payload['credential_id'] ?? ''))))
            ->first();

        if (! $credential instanceof WebAuthnCredential) {
            throw new BusinessException('Passkey 校验失败', 42200, 422);
        }

        $webAuthn = $this->makeWebAuthn();

        try {
            $webAuthn->processGet(
                $this->decodeBase64Url((string) ($payload['client_data_json'] ?? '')),
                $this->decodeBase64Url((string) ($payload['authenticator_data'] ?? '')),
                $this->decodeBase64Url((string) ($payload['signature'] ?? '')),
                (string) $credential->public_key,
                $challenge,
                (int) $credential->sign_count,
                true,
                true,
            );
        } catch (\Throwable $exception) {
            throw new BusinessException('Passkey 校验失败：'.$exception->getMessage(), 42200, 422);
        }

        $credential->forceFill([
            'sign_count' => max((int) $webAuthn->getSignatureCounter(), 0),
            'last_used_at' => now(),
        ])->save();

        return $credential;
    }

    /**
     * @return array<int, array{id: int, label: string, transports: array<int, string>, created_at: string|null, last_used_at: string|null}>
     */
    public function listCredentials(string $userType, int $userId): array
    {
        return WebAuthnCredential::query()
            ->forIdentity($userType, $userId)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (WebAuthnCredential $credential) => [
                'id' => (int) $credential->id,
                'label' => (string) $credential->label,
                'transports' => (array) ($credential->transports ?? []),
                'created_at' => $credential->created_at?->toIso8601String(),
                'last_used_at' => $credential->last_used_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    public function deleteCredential(string $userType, int $userId, int $credentialId): void
    {
        $deleted = WebAuthnCredential::query()
            ->forIdentity($userType, $userId)
            ->whereKey($credentialId)
            ->delete();

        if ($deleted === 0) {
            throw new BusinessException('Passkey 不存在', 40400, 404);
        }
    }

    public function hasCredentials(string $userType, int $userId): bool
    {
        return WebAuthnCredential::query()->forIdentity($userType, $userId)->exists();
    }

    private function assertCredentialQuota(string $userType, int $userId): void
    {
        $count = WebAuthnCredential::query()->forIdentity($userType, $userId)->count();

        if ($count >= self::MAX_CREDENTIALS) {
            throw new BusinessException('Passkey 数量已达上限（'.self::MAX_CREDENTIALS.' 个），请先删除不用的设备', 42200, 422);
        }
    }

    /**
     * 登录名解析：管理员按 username，客户按 username 或邮箱。
     */
    private function findAuthUser(string $userType, string $identifier): AdminUser|User|null
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        if ($userType === UserTwoFactor::TYPE_ADMIN) {
            return AdminUser::query()->where('username', $identifier)->first();
        }

        // 客户侧没有 username 列：登录标识就是邮箱或手机号（与 clientLogin 同口径）。
        // 之前这里按 username 查，客户侧一条请求都走不通——SQL 直接报未知列。
        return User::query()
            ->where('email', $identifier)
            ->orWhere('phone', $identifier)
            ->first();
    }

    private function makeWebAuthn(): WebAuthn
    {
        $rpName = trim((string) config('app.name')) !== '' ? (string) config('app.name') : 'TuraIDC';

        // 第四参数 useBase64UrlEncoding=true：challenge / credentialId 输出
        // base64url，前端 navigator.credentials 直接可用；服务端再按需解码。
        return new WebAuthn($rpName, $this->resolveRpId(), self::ATTESTATION_FORMATS, true);
    }

    /**
     * Passkey 的 rpId 必须是「发起认证的页面所在域名」，不是 API 域名。
     *
     * 本站管理端（admin.25y.cn）与 API（api.25y.cn）不同域：若按 request()->getHost()
     * 取 rpId，浏览器会因为 rp.id 不是当前页面 origin 的注册域而直接拒绝
     * （create/get 都抛 SecurityError），后端 origin 校验同样不过。
     * 浏览器的跨域请求一定带 Origin 头，以它的 host 为准；取不到再退回
     * 请求 host（同域部署或本地 e2e），最后退回 app.url。
     */
    private function resolveRpId(): string
    {
        $origin = trim((string) request()->headers->get('Origin', ''));

        if ($origin !== '' && $origin !== 'null') {
            $originHost = parse_url($origin, PHP_URL_HOST);
            if (is_string($originHost) && $originHost !== '') {
                return $originHost;
            }
        }

        $host = trim((string) request()->getHost());
        if ($host !== '') {
            return $host;
        }

        $fallback = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: '');

        return $fallback !== '' ? $fallback : 'localhost';
    }

    private function storeChallenge(ByteBuffer $challenge): string
    {
        $token = Str::random(48);
        Cache::put(
            $this->challengeCacheKey($token),
            base64_encode($challenge->getBinaryString()),
            self::CHALLENGE_TTL_SECONDS,
        );

        return $token;
    }

    /** 取出即删：一次挑战只能验证一次，重放拿不到第二次机会 */
    private function consumeChallenge(string $token): string
    {
        $token = trim($token);

        if ($token === '') {
            throw new BusinessException('缺少验证会话，请重试', 42200, 422);
        }

        $key = $this->challengeCacheKey($token);
        $cached = Cache::pull($key);

        if (! is_string($cached) || $cached === '') {
            throw new BusinessException('验证会话已过期，请重试', 41000, 410);
        }

        $binary = base64_decode($cached, true);

        if (! is_string($binary) || $binary === '') {
            throw new BusinessException('验证会话已过期，请重试', 41000, 410);
        }

        return $binary;
    }

    private function challengeCacheKey(string $token): string
    {
        return 'webauthn:challenge:'.hash('sha256', $token);
    }

    private function encodeBase64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function decodeBase64Url(string $encoded): string
    {
        $encoded = trim($encoded);

        if ($encoded === '') {
            return '';
        }

        $normalized = strtr($encoded, '-_', '+/');
        $normalized .= str_repeat('=', (4 - strlen($normalized) % 4) % 4);
        $decoded = base64_decode($normalized, true);

        return is_string($decoded) ? $decoded : '';
    }
}
