<?php

declare(strict_types=1);

namespace App\Services\Auth\Contracts;

/**
 * 两步验证器契约。
 *
 * 登录链路（AuthService）只关心两个问题：
 * 「这个身份启没启用两步验证」「这组验证码/恢复码对不对」。
 * 用接口而不是具体类做构造注入，AuthService 的单测可以换成无 IO 的假实现。
 */
interface TwoFactorAuthenticator
{
    public function enabledFor(string $userType, int $userId): bool;

    public function verifyForLogin(
        string $userType,
        int $userId,
        ?string $code,
        ?string $recoveryCode,
        ?string $ip = null,
    ): bool;
}
