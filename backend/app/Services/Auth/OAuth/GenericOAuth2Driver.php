<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

/**
 * 通用 OAuth2 驱动。
 *
 * 给「只提供授权/令牌/用户信息三个地址」的服务商用（自建 Gitea、自建 GitLab、
 * 各类国产 OAuth2 平台）。与 OIDC 的差别：不强制 id_token、不用 sub 字段，
 * 用户标识按常见键名兜底。
 */
class GenericOAuth2Driver extends AbstractOAuth2Driver
{
    /**
     * @return array<int, string>
     */
    protected function uidFields(): array
    {
        return ['id', 'uid', 'user_id', 'openid', 'unionid', 'sub', 'account'];
    }

    protected function supportsPkce(): bool
    {
        // 通用实现里不少服务商不支持 PKCE，带上 code_challenge 反而会被拒
        return false;
    }
}
