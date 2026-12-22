<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Models\OAuthProvider;

/**
 * 第三方登录驱动：只负责「协议怎么走」，不管「绑定哪个本地账号」。
 *
 * 现状三个驱动覆盖了绝大多数场景：
 * - github：GitHub 自己的 /user + /user/emails（不走 OIDC）
 * - oidc：标准 OpenID Connect（微软、Google、Keycloak、Authentik、Casdoor 等）
 * - oauth2：只给授权/令牌/用户信息三个地址的通用 OAuth2，字段名可在驱动里做兜底
 */
interface OAuthDriverInterface
{
    /**
     * 拼授权跳转地址。PKCE 只有 oidc/oauth2 用得上（GitHub 不支持）。
     */
    public function authorizationUrl(
        OAuthProvider $provider,
        string $redirectUri,
        string $state,
        string $codeVerifier = '',
    ): string;

    /**
     * 用授权码换令牌。
     *
     * @return array{access_token: string, refresh_token?: string, id_token?: string, raw: array<string, mixed>}
     */
    public function exchangeCode(
        OAuthProvider $provider,
        string $code,
        string $redirectUri,
        string $codeVerifier = '',
    ): array;

    /**
     * 用令牌取用户资料。
     *
     * `email_verified` 表示该邮箱已被上游服务商验证：只有为 true 时，登录服务才允许
     * 按邮箱认领同邮箱的本地账号；拿不准一律返回 false。
     *
     * @param  array{access_token: string, refresh_token?: string, id_token?: string, raw: array<string, mixed>}  $token
     * @return array{uid: string, nickname: string, email: string, email_verified: bool, avatar: string}
     */
    public function fetchProfile(OAuthProvider $provider, array $token): array;
}
