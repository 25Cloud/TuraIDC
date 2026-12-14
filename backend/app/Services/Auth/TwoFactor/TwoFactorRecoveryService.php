<?php

declare(strict_types=1);

namespace App\Services\Auth\TwoFactor;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\LoginRiskControlService;
use App\Services\Auth\VerificationCodeService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SmsService;

/**
 * 两步验证的自助恢复：验证器应用与恢复码全部丢失时，客户可以用
 * 「绑定邮箱」或「绑定手机」收一次性验证码，核验通过即重置 2FA。
 *
 * 安全模型（与业界通用做法一致）：
 * - 恢复入口只在登录第二步的挑战有效期内可用（challenge_token + UA 绑定），
 *   而挑战本身只有在密码/验证码登录成功之后才会签发——攻击者至少要先过密码。
 * - 能收到该邮箱/手机的验证码 = 持有该身份的强凭据（邮箱/手机本身有各自的
 *   密码与验证码保护），因此核验通过即重置 2FA，等同于管理员重置：
 *   吊销全部 token 并发通知，用户重新用密码登录。
 * - 重置后立即作废当前挑战（forget），防止恢复完成后挑战被重放。
 * - 发码与验证端点各自限流，验证码 5-10 分钟一次性。
 */
class TwoFactorRecoveryService
{
    private const CODE_LENGTH_MIN = 100000;

    private const CODE_LENGTH_MAX = 999999;

    public function __construct(
        private readonly LoginChallengeService $loginChallengeService,
        private readonly TwoFactorService $twoFactorService,
        private readonly LoginRiskControlService $loginRiskControlService,
        private readonly VerificationCodeService $codeService,
        private readonly NotificationService $notificationService,
        private readonly SmsService $smsService,
        private readonly OperationLogService $operationLogService,
    ) {}

    public function sendEmailRecoveryCode(string $challengeToken, string $email, string $ip, ?string $userAgent): void
    {
        $user = $this->resolveChallengeUser($challengeToken, $ip, $userAgent);
        $bound = $this->boundEmail($user);

        if (! hash_equals($bound, strtolower(trim($email)))) {
            // 不泄漏「账号是否绑定了某个邮箱」：统一提示，攻击者无法探测绑定关系
            throw new BusinessException('该邮箱与本账号绑定信息不一致', 42200, 422);
        }

        $code = (string) random_int(self::CODE_LENGTH_MIN, self::CODE_LENGTH_MAX);

        try {
            $this->notificationService->sendEmailCode($bound, $code);
        } catch (\Throwable $exception) {
            report($exception);

            throw new BusinessException('邮件服务暂不可用，请稍后重试', 42200, 422);
        }

        $this->codeService->storeEmailCode((int) $user->id, $bound, $code);
    }

    public function verifyEmailRecovery(
        string $challengeToken,
        string $email,
        string $code,
        string $ip,
        ?string $userAgent,
    ): void {
        $user = $this->resolveChallengeUser($challengeToken, $ip, $userAgent);
        $bound = $this->boundEmail($user);

        if (! hash_equals($bound, strtolower(trim($email)))) {
            throw new BusinessException('该邮箱与本账号绑定信息不一致', 42200, 422);
        }

        if (! $this->codeService->verifyEmailCode((int) $user->id, $bound, trim($code))) {
            throw new BusinessException('邮箱验证码错误或已过期', 42200, 422);
        }

        $this->resetTwoFactor($user, 'email', $challengeToken, $ip);
    }

    public function sendPhoneRecoveryCode(string $challengeToken, string $phone, string $ip, ?string $userAgent): void
    {
        $user = $this->resolveChallengeUser($challengeToken, $ip, $userAgent);
        $bound = $this->boundPhone($user);

        if (! hash_equals($bound, trim($phone))) {
            throw new BusinessException('该手机号与本账号绑定信息不一致', 42200, 422);
        }

        $code = (string) random_int(self::CODE_LENGTH_MIN, self::CODE_LENGTH_MAX);

        try {
            $this->smsService->sendVerifyCode($bound, $code, ['purpose' => 'two_factor_recovery']);
        } catch (\Throwable $exception) {
            report($exception);

            throw new BusinessException('短信服务暂不可用，请稍后重试', 42200, 422);
        }

        $this->codeService->storePhoneCode((int) $user->id, $bound, $code);
    }

    public function verifyPhoneRecovery(
        string $challengeToken,
        string $phone,
        string $code,
        string $ip,
        ?string $userAgent,
    ): void {
        $user = $this->resolveChallengeUser($challengeToken, $ip, $userAgent);
        $bound = $this->boundPhone($user);

        if (! hash_equals($bound, trim($phone))) {
            throw new BusinessException('该手机号与本账号绑定信息不一致', 42200, 422);
        }

        if (! $this->codeService->verifyPhoneCode((int) $user->id, $bound, trim($code))) {
            throw new BusinessException('短信验证码错误或已过期', 42200, 422);
        }

        $this->resetTwoFactor($user, 'phone', $challengeToken, $ip);
    }

    /**
     * 恢复的最后一步：重置 2FA、吊销全部会话、作废挑战、审计并通知本人。
     *
     * 吊销全部 token 是刻意的：能通过恢复流程说明验证器已不可用，原有会话
     * 一并失效，用户重新用密码登录——这与管理员重置的行为保持一致。
     */
    private function resetTwoFactor(User $user, string $channel, string $challengeToken, string $ip): void
    {
        $this->twoFactorService->resetFor(UserTwoFactor::TYPE_CLIENT, (int) $user->id);
        $this->twoFactorService->revokeTokens(UserTwoFactor::TYPE_CLIENT, (int) $user->id);
        $this->loginChallengeService->forget($challengeToken);
        // 恢复成功等同一次成功登录：清掉该账号的 2FA 风控失败计数，
        // 用户重新用密码登录时不再被误伤。
        $this->loginRiskControlService->clearSuccessfulLogin(UserTwoFactor::TYPE_CLIENT.':'.$user->id, $ip);

        $this->operationLogService->write(
            userId: (int) $user->id,
            userType: 'client',
            action: 'client.two_factor.recover',
            module: 'auth',
            targetId: (int) $user->id,
            detail: ['channel' => $channel, 'ip' => $ip],
            ipAddress: $ip,
        );
    }

    /**
     * 从挑战解出待恢复的客户端账号。挑战过期/UA 不匹配一律拒绝。
     */
    private function resolveChallengeUser(string $challengeToken, string $ip, ?string $userAgent): User
    {
        $challenge = $this->loginChallengeService->peek($challengeToken, UserTwoFactor::TYPE_CLIENT, $userAgent);

        if ($challenge === null) {
            throw new BusinessException('两步验证挑战已过期，请重新登录', 41000, 410);
        }

        $user = User::query()->find((int) $challenge['user_id']);

        if (! $user instanceof User || (int) $user->status !== 1) {
            throw new BusinessException('账号不存在或已被禁用', 40300, 403);
        }

        return $user;
    }

    private function boundEmail(User $user): string
    {
        $email = strtolower(trim((string) $user->email));

        if ($email === '') {
            throw new BusinessException('账号未绑定邮箱，无法使用邮箱恢复', 42200, 422);
        }

        return $email;
    }

    private function boundPhone(User $user): string
    {
        $phone = trim((string) $user->phone);

        if ($phone === '') {
            throw new BusinessException('账号未绑定手机号，无法使用手机恢复', 42200, 422);
        }

        return $phone;
    }
}
