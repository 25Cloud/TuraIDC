<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;
use Illuminate\Support\Facades\Http;

/**
 * 标准 OAuth2 / OIDC 的公共流程。
 *
 * 子类只覆盖三处差异：是否用 PKCE、授权参数额外项、用户信息里的字段名。
 * 令牌与资料的 HTTP 交互都集中在这里，避免三个驱动各写一份 HttpClient 配置。
 */
abstract class AbstractOAuth2Driver implements OAuthDriverInterface
{
    /** 上游 OAuth 服务偶尔会慢，但超过 15 秒基本就是故障，早点失败让用户重试 */
    protected const HTTP_TIMEOUT_SECONDS = 15;

    public function authorizationUrl(
        OAuthProvider $provider,
        string $redirectUri,
        string $state,
        string $codeVerifier = '',
    ): string {
        $query = [
            'client_id' => $provider->client_id,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => trim($provider->scopes) !== '' ? trim($provider->scopes) : 'openid profile email',
            'state' => $state,
        ];

        if ($codeVerifier !== '' && $this->supportsPkce()) {
            $query['code_challenge'] = $this->codeChallenge($codeVerifier);
            $query['code_challenge_method'] = 'S256';
        }

        $query = array_merge($query, $this->extraAuthorizationParams($provider));
        $base = $this->resolveAuthorizationEndpoint($provider);
        $separator = str_contains($base, '?') ? '&' : '?';

        return $base.$separator.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(
        OAuthProvider $provider,
        string $code,
        string $redirectUri,
        string $codeVerifier = '',
    ): array {
        $payload = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $provider->client_id,
            'client_secret' => (string) $provider->client_secret_cipher,
        ];

        if ($codeVerifier !== '' && $this->supportsPkce()) {
            $payload['code_verifier'] = $codeVerifier;
        }

        $response = Http::asForm()
            ->acceptJson()
            ->timeout(self::HTTP_TIMEOUT_SECONDS)
            ->post($this->resolveTokenEndpoint($provider), $payload);

        if (! $response->successful()) {
            throw new BusinessException('第三方登录换取访问令牌失败，请稍后重试', 42200, 422);
        }

        $data = $response->json();

        if (! is_array($data) || ! isset($data['access_token']) || (string) $data['access_token'] === '') {
            throw new BusinessException('第三方登录返回的访问令牌无效', 42200, 422);
        }

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => isset($data['refresh_token']) ? (string) $data['refresh_token'] : '',
            'id_token' => isset($data['id_token']) ? (string) $data['id_token'] : '',
            'raw' => $data,
        ];
    }

    public function fetchProfile(OAuthProvider $provider, array $token): array
    {
        $userinfoUrl = $this->resolveUserinfoEndpoint($provider);

        $response = Http::withToken($token['access_token'])
            ->acceptJson()
            ->timeout(self::HTTP_TIMEOUT_SECONDS)
            ->get($userinfoUrl);

        if (! $response->successful()) {
            throw new BusinessException('获取第三方账号资料失败，请稍后重试', 42200, 422);
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new BusinessException('第三方账号资料格式异常', 42200, 422);
        }

        $uid = $this->pickFirst($data, $this->uidFields());
        if ($uid === '') {
            throw new BusinessException('第三方账号资料缺少唯一标识', 42200, 422);
        }

        return [
            'uid' => $uid,
            'nickname' => $this->pickFirst($data, $this->nicknameFields()),
            'email' => strtolower($this->pickFirst($data, $this->emailFields())),
            'email_verified' => $this->isEmailVerified($data),
            'avatar' => $this->pickFirst($data, $this->avatarFields()),
        ];
    }

    /** 是否启用 PKCE（GitHub 不支持，标准 OIDC 建议启用） */
    protected function supportsPkce(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    protected function extraAuthorizationParams(OAuthProvider $provider): array
    {
        return [];
    }

    /**
     * @return array<int, string>
     */
    abstract protected function uidFields(): array;

    /**
     * @return array<int, string>
     */
    protected function nicknameFields(): array
    {
        return ['name', 'preferred_username', 'nickname', 'login', 'username'];
    }

    /**
     * @return array<int, string>
     */
    protected function emailFields(): array
    {
        return ['email'];
    }

    /**
     * @return array<int, string>
     */
    protected function avatarFields(): array
    {
        return ['picture', 'avatar_url', 'avatar'];
    }

    protected function resolveAuthorizationEndpoint(OAuthProvider $provider): string
    {
        $url = trim($provider->auth_url);

        if ($url === '') {
            throw new BusinessException('第三方登录未配置授权地址', 42200, 422);
        }

        return $url;
    }

    protected function resolveTokenEndpoint(OAuthProvider $provider): string
    {
        $url = trim($provider->token_url);

        if ($url === '') {
            throw new BusinessException('第三方登录未配置令牌地址', 42200, 422);
        }

        return $url;
    }

    protected function resolveUserinfoEndpoint(OAuthProvider $provider): string
    {
        $url = trim($provider->userinfo_url);

        if ($url === '') {
            throw new BusinessException('第三方登录未配置用户信息地址', 42200, 422);
        }

        return $url;
    }

    /**
     * 按候选键名取第一个非空字符串值。
     *
     * 各家 OAuth2 的用户信息字段名并不统一（sub/id/user_id/uid），逐个兜底比
     * 让站长去记每家叫什么更实际。
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $fields
     */
    protected function pickFirst(array $data, array $fields): string
    {
        foreach ($fields as $field) {
            if (! isset($data[$field])) {
                continue;
            }

            $value = $data[$field];

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return '';
    }

    /**
     * 上游是否声明邮箱已验证：只认 email_verified 为 true / 1 / '1' / 'true'（大小写不敏感）。
     *
     * 字段缺失或写法不在此列（如 'yes'）一律按未验证处理——误判为已验证，
     * 就等于允许任何人用上游注册的别人邮箱接管对应的本地账号。
     *
     * @param  array<string, mixed>  $data
     */
    protected function isEmailVerified(array $data): bool
    {
        $value = $data['email_verified'] ?? null;

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true'], true);
    }

    /** PKCE 的 S256 challenge：base64url(sha256(verifier)) */
    protected function codeChallenge(string $codeVerifier): string
    {
        $hash = hash('sha256', $codeVerifier, true);

        return rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');
    }
}
