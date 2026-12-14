<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * OpenID Connect 驱动。
 *
 * 站长只填 issuer（例如 https://login.microsoftonline.com/<tenant>/v2.0）时，
 * 三个端点从 /.well-known/openid-configuration 自动发现并缓存一小时；
 * 也可以直接填 auth/token/userinfo 三个地址覆盖发现结果。
 */
class OidcDriver extends AbstractOAuth2Driver
{
    private const DISCOVERY_CACHE_SECONDS = 3600;

    /**
     * @return array<int, string>
     */
    protected function uidFields(): array
    {
        // sub 是 OIDC 规范里唯一保证稳定且不可变的用户标识
        return ['sub', 'oid'];
    }

    protected function resolveAuthorizationEndpoint(OAuthProvider $provider): string
    {
        if (trim($provider->auth_url) !== '') {
            return parent::resolveAuthorizationEndpoint($provider);
        }

        return $this->discover($provider)['authorization_endpoint'];
    }

    protected function resolveTokenEndpoint(OAuthProvider $provider): string
    {
        if (trim($provider->token_url) !== '') {
            return parent::resolveTokenEndpoint($provider);
        }

        return $this->discover($provider)['token_endpoint'];
    }

    protected function resolveUserinfoEndpoint(OAuthProvider $provider): string
    {
        if (trim($provider->userinfo_url) !== '') {
            return parent::resolveUserinfoEndpoint($provider);
        }

        return $this->discover($provider)['userinfo_endpoint'];
    }

    /**
     * 拉取并缓存 OIDC 发现文档。
     *
     * @return array{authorization_endpoint: string, token_endpoint: string, userinfo_endpoint: string}
     */
    private function discover(OAuthProvider $provider): array
    {
        $issuer = rtrim(trim($provider->issuer), '/');

        if ($issuer === '') {
            throw new BusinessException('三方登录未配置端点，也未填 issuer，无法自动发现', 42200, 422);
        }

        $cacheKey = 'oauth:discovery:'.sha1($issuer);

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['authorization_endpoint'])) {
            return $cached;
        }

        $response = Http::acceptJson()->timeout(self::HTTP_TIMEOUT_SECONDS)
            ->get($issuer.'/.well-known/openid-configuration');

        if (! $response->successful()) {
            throw new BusinessException('读取 OIDC 发现文档失败，请检查 issuer 是否正确', 42200, 422);
        }

        $data = $response->json();

        if (! is_array($data)
            || ! isset($data['authorization_endpoint'], $data['token_endpoint'], $data['userinfo_endpoint'])) {
            throw new BusinessException('OIDC 发现文档缺少必要端点', 42200, 422);
        }

        $resolved = [
            'authorization_endpoint' => (string) $data['authorization_endpoint'],
            'token_endpoint' => (string) $data['token_endpoint'],
            'userinfo_endpoint' => (string) $data['userinfo_endpoint'],
        ];

        Cache::put($cacheKey, $resolved, self::DISCOVERY_CACHE_SECONDS);

        return $resolved;
    }
}
