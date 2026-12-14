<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;

/**
 * 按 provider.driver 选驱动。
 *
 * 驱动都是无状态服务，直接 new 即可（不注入容器，避免每次调用都重新解析依赖）。
 */
class OAuthDriverFactory
{
    public function make(OAuthProvider $provider): OAuthDriverInterface
    {
        return match ($provider->driver) {
            OAuthProvider::DRIVER_GITHUB => new GithubDriver,
            OAuthProvider::DRIVER_OIDC => new OidcDriver,
            OAuthProvider::DRIVER_OAUTH2 => new GenericOAuth2Driver,
            default => throw new BusinessException('第三方登录驱动不受支持：'.$provider->driver, 42200, 422),
        };
    }
}
