<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;
use Illuminate\Support\Facades\Http;

/**
 * GitHub OAuth 驱动。
 *
 * GitHub 不走 OIDC，也没有 PKCE：授权码换令牌后，身份在 /user，邮箱要单独打
 * /user/emails 才能拿到（/user.email 常常是 null，取决于用户是否公开邮箱）。
 */
class GithubDriver implements OAuthDriverInterface
{
    private const AUTHORIZE_URL = 'https://github.com/login/oauth/authorize';

    private const TOKEN_URL = 'https://github.com/login/oauth/access_token';

    private const API_BASE = 'https://api.github.com';

    private const TIMEOUT_SECONDS = 15;

    public function authorizationUrl(
        OAuthProvider $provider,
        string $redirectUri,
        string $state,
        string $codeVerifier = '',
    ): string {
        $query = http_build_query([
            'client_id' => $provider->client_id,
            'redirect_uri' => $redirectUri,
            'scope' => trim($provider->scopes) !== '' ? trim($provider->scopes) : 'read:user user:email',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        // 允许站长覆盖授权域（GitHub Enterprise）
        $base = trim($provider->auth_url) !== '' ? trim($provider->auth_url) : self::AUTHORIZE_URL;

        return $base.(str_contains($base, '?') ? '&' : '?').$query;
    }

    public function exchangeCode(
        OAuthProvider $provider,
        string $code,
        string $redirectUri,
        string $codeVerifier = '',
    ): array {
        $response = Http::asForm()
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->post(trim($provider->token_url) !== '' ? trim($provider->token_url) : self::TOKEN_URL, [
                'client_id' => $provider->client_id,
                'client_secret' => (string) $provider->client_secret_cipher,
                'code' => $code,
                'redirect_uri' => $redirectUri,
            ]);

        if (! $response->successful()) {
            throw new BusinessException('GitHub 换取访问令牌失败，请稍后重试', 42200, 422);
        }

        $data = $response->json();

        if (! is_array($data) || ! isset($data['access_token']) || (string) $data['access_token'] === '') {
            throw new BusinessException('GitHub 返回的访问令牌无效', 42200, 422);
        }

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => '',
            'id_token' => '',
            'raw' => $data,
        ];
    }

    public function fetchProfile(OAuthProvider $provider, array $token): array
    {
        $base = trim($provider->userinfo_url) !== '' ? rtrim(trim($provider->userinfo_url), '/') : self::API_BASE;

        $userResponse = Http::withToken($token['access_token'])
            ->acceptJson()
            ->withUserAgent('TuraIDC')
            ->timeout(self::TIMEOUT_SECONDS)
            ->get($base.'/user');

        if (! $userResponse->successful()) {
            throw new BusinessException('获取 GitHub 账号资料失败，请稍后重试', 42200, 422);
        }

        $user = $userResponse->json();

        if (! is_array($user) || ! isset($user['id'])) {
            throw new BusinessException('GitHub 账号资料格式异常', 42200, 422);
        }

        $email = strtolower(trim((string) ($user['email'] ?? '')));

        if ($email === '') {
            // 未公开邮箱时 /user.email 为 null，只有 /user/emails 能看到已验证的主邮箱
            $emailResponse = Http::withToken($token['access_token'])
                ->acceptJson()
                ->withUserAgent('TuraIDC')
                ->timeout(self::TIMEOUT_SECONDS)
                ->get($base.'/user/emails');

            if ($emailResponse->successful()) {
                $emails = $emailResponse->json();
                if (is_array($emails)) {
                    foreach ($emails as $row) {
                        if (is_array($row) && ($row['primary'] ?? false) && ($row['verified'] ?? false)) {
                            $email = strtolower(trim((string) ($row['email'] ?? '')));
                            break;
                        }
                    }
                }
            }
        }

        return [
            'uid' => (string) $user['id'],
            'nickname' => trim((string) ($user['name'] ?? '')) ?: (string) ($user['login'] ?? ''),
            'email' => $email,
            // GitHub 只允许把已验证邮箱设为公开邮箱，/user/emails 分支也只取 primary + verified，
            // 所以能拿到的邮箱都是已验证的
            'email_verified' => $email !== '',
            'avatar' => (string) ($user['avatar_url'] ?? ''),
        ];
    }
}
