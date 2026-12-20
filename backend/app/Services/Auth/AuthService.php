<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\BusinessException;
use App\Jobs\SendClientLoginEmailAlertJob;
use App\Jobs\SendClientLoginFailureEmailAlertJob;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\Contracts\TwoFactorAuthenticator;
use App\Services\Auth\TwoFactor\LoginChallengeService;
use App\Services\Referral\ReferralService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\User\AdminRoleBridgeService;
use App\Support\AccountIdentifier;
use App\Support\SensitiveDataSanitizer;
use App\Support\TextSanitizer;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthService
{
    private const ADMIN_LOGIN_AS_CODE_TTL_SECONDS = 120;

    private const ADMIN_LOGIN_MAX_FAILED_ATTEMPTS = 5;

    private const ADMIN_LOGIN_FAILED_WINDOW_SECONDS = 1800;

    private const PASSWORD_TIMING_GUARD_HASH = '$2y$10$9i4SuhzLa07GghDFTutcTeB5w1sRFYJhPguXpXxeSElBVdggfyff2';

    private const CLIENT_LOGIN_COLUMNS = [
        'id',
        'email',
        'phone',
        'password',
        'nickname',
        'status',
        'login_email_alert',
        'login_notify',
        'login_location_alert',
        'password_change_alert',
        'phone_change_alert',
        'email_change_alert',
        'marketing_alert',
        'last_login_ip',
    ];

    public function __construct(
        private NotificationService $notificationService,
        private ReferralService $referralService,
        private OperationLogService $operationLogService,
        private AdminRoleBridgeService $adminRoleBridgeService,
        private LoginRiskControlService $loginRiskControlService,
        private LegacyPasswordVerifier $legacyPasswordVerifier,
        private TwoFactorAuthenticator $twoFactorAuthenticator,
        private LoginChallengeService $loginChallengeService,
    ) {}

    /**
     * 客户登录
     */
    public function clientLogin(string $account, string $password, string $ip, ?string $userAgent = null): array
    {
        $accountType = AccountIdentifier::detectType($account);
        if (! $accountType) {
            throw new BusinessException('请输入正确的邮箱或手机号', 42200, 422);
        }

        $normalizedAccount = AccountIdentifier::normalizeAccount($account);
        $user = $this->findClientByAccount($accountType, $normalizedAccount);

        // 旧站迁移账号（密码为 ###+MD5 等非 bcrypt 格式）不再支持直接登录，
        // 强制用户走“忘记密码”流程重置密码，避免 Hash::check 对非 bcrypt 抛 RuntimeException。
        if ($user instanceof User && ! $this->isBcryptHash((string) ($user->password ?? ''))) {
            throw new BusinessException('该账号为旧站迁移账号，请使用忘记密码重置密码', 40100, 422);
        }

        $needsPasswordRehash = false;
        $passwordValid = $user
            ? $this->verifyPassword($password, $user->password ?? '', $needsPasswordRehash)
            : Hash::check($password, self::PASSWORD_TIMING_GUARD_HASH);

        if (! $user) {
            throw new BusinessException('账号或密码错误', 40100, 422);
        }

        if (! $passwordValid) {
            throw new BusinessException('账号或密码错误', 40100, 422);
        }

        if ($user->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        $loginAt = now();

        // 与「改密即吊销全部 token」序列化，消除竞态。
        //
        // 上面的校验是无锁快照读：本次登录可能已用旧密码通过校验，随后管理员改密并
        // 吊销全部 token 的事务提交，而本次登录才执行 createToken——于是吊销之后又长出
        // 一个有效 token，「处置盗号」这条通道恰好失效。改密侧的 UPDATE users 虽然持有
        // 行锁，但拦不住无锁读。
        //
        // 锁住 users 行后重新读哈希再验一次即可闭合：改密事务先提交，这里读到新哈希、
        // 旧密码校验失败，登录被拒；本次登录先提交，改密事务的 tokens()->delete() 能看到
        // 并删掉刚签发的 token。两种交错都安全。
        //
        // 上面的校验保留不动——它让无效登录快速失败，不必进入事务与行锁，同时保住对
        // 不存在账号的时序防护（假 hash 比对）。
        $token = DB::transaction(function () use ($user, $password): ?string {
            $lockedUser = User::query()->lockForUpdate()->find((int) $user->id);

            if (! $lockedUser instanceof User) {
                throw new BusinessException('账号或密码错误', 40100, 422);
            }

            $rehashAfterLock = false;
            if (! $this->isBcryptHash((string) ($lockedUser->password ?? ''))
                || ! $this->verifyPassword($password, (string) ($lockedUser->password ?? ''), $rehashAfterLock)) {
                throw new BusinessException('账号或密码错误', 40100, 422);
            }

            if ((int) $lockedUser->status !== 1) {
                throw new BusinessException('账号已被禁用', 40300, 403);
            }

            // 两步验证：密码（含持锁复验）已全部通过，但不签发正式 token，
            // 只签发 5 分钟挑战，交给 verifyTwoFactorLogin 完成第二步。
            if ($this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, (int) $lockedUser->id)) {
                return null;
            }

            return $lockedUser->createToken('client-token')->plainTextToken;
        });

        if ($token === null) {
            return $this->issueClientTwoFactorChallenge((int) $user->id, 'password', $ip, $userAgent);
        }

        return $this->finalizeClientLogin(
            user: $user,
            ip: $ip,
            userAgent: $userAgent,
            token: $token,
            loginAt: $loginAt,
            passwordToRehash: $needsPasswordRehash ? $password : null,
        );
    }

    /**
     * 客户验证码登录
     */
    public function clientLoginByCode(string $account, string $code, string $ip, ?string $userAgent = null): array
    {
        $accountType = AccountIdentifier::detectType($account);
        if (! $accountType) {
            throw new BusinessException('请输入正确的邮箱或手机号', 42200, 422);
        }

        $normalizedAccount = AccountIdentifier::normalizeAccount($account);
        $user = $this->findClientByAccount($accountType, $normalizedAccount);

        if (! $user) {
            throw new BusinessException('账号或验证码错误', 40100, 422);
        }

        if ($user->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        // 两步验证：验证码通道同样受 2FA 约束——拿到短信/邮箱验证码只证明
        // 「持有该账号的联系方式」，并不等价于本人；正式 token 仍要过第二因素。
        if ($this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, (int) $user->id)) {
            return $this->issueClientTwoFactorChallenge((int) $user->id, 'code', $ip, $userAgent);
        }

        return $this->issueClientSessionToken($user, $ip, $userAgent);
    }

    /**
     * Passkey（WebAuthn）断言通过后的客户登录。
     *
     * 与管理员侧同口径：断言本身就意味着「持有私钥 + 完成用户验证」，是强因子，
     * 不再叠加 TOTP——否则用户绑了通行密钥反而还得多掏一次验证码，等于把更安全
     * 的方式做成更麻烦的方式。已开 2FA 的账号仍可用密码 + 验证码登录。
     *
     * @return array<string, mixed>
     */
    public function clientLoginWithPasskey(int $userId, string $ip, ?string $userAgent = null): array
    {
        $user = User::query()->find($userId);

        if (! $user instanceof User) {
            throw new BusinessException('账号不存在', 40400, 404);
        }

        if ((int) $user->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        return $this->issueClientSessionToken($user, $ip, $userAgent);
    }

    /**
     * 第三方登录通过后的签发。
     *
     * 与 clientLoginByCode 的尾部完全一致：都走 finishClientLoginAfterResponse
     * （登录通知、异地提醒、last_login 落库）并返回同一形状的载荷。
     * 抽出来是因为第三方登录已经完成了身份校验，不该再走密码或验证码路径。
     *
     * 第三方登录同样不豁免两步验证：聚合登录回调被伪造 / 第三方账号被盗
     * 时，2FA 是最后一道门。代登录（login-as）是唯一豁免通道，见
     * exchangeAdminLoginAsCode 的说明。
     *
     * 返回「已签发会话」或「两步验证挑战」两种载荷之一：
     * 调用方必须先判 `requires_2fa`，不能假定 `token` 一定可用。
     *
     * @return array<string, mixed>
     */
    public function issueClientSession(User $user, string $ip, ?string $userAgent = null): array
    {
        if ((int) $user->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        if ($this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, (int) $user->id)) {
            return $this->issueClientTwoFactorChallenge((int) $user->id, 'social', $ip, $userAgent);
        }

        return $this->issueClientSessionToken($user, $ip, $userAgent);
    }

    /**
     * @return array<string, mixed>
     */
    private function clientUserPayload(User $user, string $ip, string $loginAt): array
    {
        return [
            'id' => $user->id,
            'email' => (string) ($user->email ?? ''),
            'phone' => (string) ($user->phone ?? ''),
            'nickname' => $user->nickname,
            'display_name' => (string) ($user->display_name ?? ''),
            'login_email_alert' => (int) $user->login_email_alert,
            'login_notify' => (int) (($user->login_notify ?? null) ?? $user->login_email_alert),
            'login_location_alert' => (int) ($user->login_location_alert ?? 1),
            'password_change_alert' => (int) ($user->password_change_alert ?? 1),
            'phone_change_alert' => (int) ($user->phone_change_alert ?? 1),
            'email_change_alert' => (int) ($user->email_change_alert ?? 1),
            'marketing_alert' => (int) ($user->marketing_alert ?? 0),
            'cash_balance' => (string) $user->balance,
            'credit_limit' => (string) $user->credit_limit,
            'referral_frozen_balance' => (string) $user->referral_frozen_amount,
            'referral_available_balance' => (string) $user->referral_available_amount,
            'referral_pending_withdrawal_balance' => (string) $user->referral_withdrawing_amount,
            'referral_withdrawn_balance' => (string) $user->referral_withdrawn_amount,
            'last_login_at' => $loginAt,
            'last_login_ip' => $ip,
        ];
    }

    /**
     * 签发正式客户端 token 并统一走登录后副作用。
     *
     * 密码 / 验证码 / 第三方 / 两步验证四条登录路径在「正式 token」
     * 这一步的收尾完全一致，收敛到这里避免四处复制登录通知逻辑。
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    private function issueClientSessionToken(User $user, string $ip, ?string $userAgent): array
    {
        return $this->finalizeClientLogin(
            user: $user,
            ip: $ip,
            userAgent: $userAgent,
            token: $user->createToken('client-token')->plainTextToken,
            loginAt: now(),
        );
    }

    /**
     * @return array{token: string, user: array<string, mixed>}
     */
    private function finalizeClientLogin(
        User $user,
        string $ip,
        ?string $userAgent,
        string $token,
        CarbonInterface $loginAt,
        ?string $passwordToRehash = null,
    ): array {
        $this->finishClientLoginAfterResponse(
            userId: (int) $user->id,
            loginAt: $loginAt->format('Y-m-d H:i:s'),
            ip: $ip,
            email: trim((string) $user->email),
            displayName: (string) $user->display_name,
            userAgent: $userAgent,
            loginNotifyEnabled: (bool) (($user->login_notify ?? null) ?? $user->login_email_alert),
            loginLocationAlertEnabled: (bool) ($user->login_location_alert ?? true),
            previousIp: trim((string) ($user->last_login_ip ?? '')),
            passwordToRehash: $passwordToRehash,
        );

        return [
            'token' => $token,
            'user' => $this->clientUserPayload($user, $ip, $loginAt->format('Y-m-d H:i:s')),
        ];
    }

    /**
     * 已启用两步验证的客户端登录：不签发正式 token，只签发 5 分钟挑战。
     *
     * 响应与成功登录保持同构（token 字段留空），前端凭 requires_2fa 进入第二步；
     * user_id 只存在于挑战的缓存值里，接口不接受任何请求体传入的账号标识。
     *
     * @return array<string, mixed>
     */
    private function issueClientTwoFactorChallenge(int $userId, string $loginMethod, string $ip, ?string $userAgent): array
    {
        return $this->twoFactorChallengePayload(
            UserTwoFactor::TYPE_CLIENT,
            $userId,
            $loginMethod,
            $ip,
            $userAgent,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function twoFactorChallengePayload(
        string $userType,
        int $userId,
        string $loginMethod,
        string $ip,
        ?string $userAgent,
    ): array {
        $challenge = $this->loginChallengeService->issue($userType, $userId, $loginMethod, $ip, $userAgent);

        return [
            'requires_2fa' => true,
            'token' => '',
            'methods' => $challenge['methods'],
            'challenge_token' => $challenge['challenge_token'],
            'expires_at' => $challenge['expires_at'],
            'expires_in' => $challenge['expires_in'],
        ];
    }

    /**
     * 客户注册
     */
    public function clientRegister(array $data, string $ip): array
    {
        $accountType = AccountIdentifier::detectType((string) ($data['account'] ?? ''));
        if (! $accountType) {
            throw new BusinessException('请输入正确的邮箱或手机号', 42200, 422);
        }

        $account = AccountIdentifier::normalizeAccount((string) $data['account']);
        $email = AccountIdentifier::normalizeOptionalEmail((string) ($data['email'] ?? ''));
        $phone = AccountIdentifier::normalizeOptionalPhone((string) ($data['phone'] ?? ''));

        if ($accountType === 'email') {
            $email = $account;
        } else {
            $phone = $account;
        }

        $this->ensureUniqueClientEmail($email);
        $this->ensureUniqueClientPhone($phone);

        $storablePhone = $phone !== null && $phone !== '' ? $phone : null;

        $user = DB::transaction(function () use ($data, $ip, $email, $storablePhone) {
            $nickname = TextSanitizer::clean((string) ($data['nickname'] ?? ''));
            $normalizedNickname = $nickname !== '' ? $nickname : '';

            $user = User::create([
                'email' => $email,
                'password' => $data['password'],
                'phone' => $storablePhone,
                'nickname' => $normalizedNickname,
                'login_email_alert' => $email !== null ? 1 : 0,
                'last_login_at' => now(),
                'last_login_ip' => $ip,
            ]);

            $this->referralService->ensureReferralCode($user);
            $this->referralService->bindReferrer($user, $data['referral_code'] ?? null, [
                'ip' => $ip,
            ]);

            return $user->fresh() ?? $user;
        });

        if ($user->referrer_user_id) {
            $this->operationLogService->write(
                userId: $user->id,
                userType: 'client',
                action: 'client.register.referral_bound',
                module: 'referral',
                targetId: $user->id,
                detail: [
                    'referrer_user_id' => $user->referrer_user_id,
                    'referral_code' => $data['referral_code'] ?? '',
                ],
                ipAddress: $ip,
            );
        }

        $token = $user->createToken('client-token')->plainTextToken;

        // 注册是引导用户开启两步验证的最佳时机（刚注册、安全意识最强），
        // 前端据此在注册成功页/安全设置里高亮 2FA 入口。只做提示，不强制。
        return [
            'token' => $token,
            'two_factor_recommended' => true,
            'user' => [
                'id' => $user->id,
                'email' => (string) ($user->email ?? ''),
                'phone' => (string) ($user->phone ?? ''),
                'nickname' => $user->nickname,
                'display_name' => (string) ($user->display_name ?? ''),
                'cash_balance' => '0.00',
                'credit_limit' => '0.00',
                'referral_frozen_balance' => '0.00',
                'referral_available_balance' => '0.00',
                'referral_pending_withdrawal_balance' => '0.00',
                'referral_withdrawn_balance' => '0.00',
                'last_login_at' => now()->format('Y-m-d H:i:s'),
                'last_login_ip' => $ip,
            ],
        ];
    }

    public function notifyClientLoginFailureOnce(string $account, string $ip, ?string $userAgent = null): void
    {
        $accountType = AccountIdentifier::detectType($account);
        if (! $accountType) {
            return;
        }

        $normalizedAccount = AccountIdentifier::normalizeAccount($account);
        $user = $this->resolveClientForFailureAlert($accountType, $normalizedAccount);
        if (! $user) {
            return;
        }

        $email = trim((string) $user->email);
        if ($email === '' || ! (bool) $user->login_email_alert) {
            return;
        }

        if (! $this->loginRiskControlService->acquireFailureAlertLock($normalizedAccount)) {
            return;
        }

        $this->dispatchClientLoginFailureAlert(
            userId: (int) $user->id,
            email: $email,
            displayName: (string) $user->display_name,
            account: $normalizedAccount,
            attemptAt: now()->format('Y-m-d H:i:s'),
            ip: $ip,
            userAgent: $userAgent,
        );
    }

    public function findClientByAccount(string $accountType, string $account): ?User
    {
        if ($accountType === 'email') {
            return User::query()
                ->withReadAggregates()
                ->select(self::CLIENT_LOGIN_COLUMNS)
                ->where('email', AccountIdentifier::normalizeEmail($account))
                ->first();
        }

        $phone = AccountIdentifier::normalizePhone($account);
        $matches = User::query()
            ->withReadAggregates()
            ->select(self::CLIENT_LOGIN_COLUMNS)
            ->where('phone', $phone)
            ->limit(2)
            ->get();

        if ($matches->count() > 1) {
            throw new BusinessException('该手机号关联了多个账号，请联系客服处理', 42200, 422);
        }

        return $matches->first();
    }

    public function ensureUniqueClientEmail(?string $email, ?int $ignoreUserId = null): void
    {
        if ($email === null || $email === '') {
            return;
        }

        $query = User::query()->where('email', $email);
        if ($ignoreUserId !== null) {
            $query->where('id', '<>', $ignoreUserId);
        }

        if ($query->exists()) {
            throw new BusinessException('邮箱已被注册', 40900, 409);
        }
    }

    public function ensureUniqueClientPhone(?string $phone, ?int $ignoreUserId = null): void
    {
        if ($phone === null || $phone === '') {
            return;
        }

        $query = User::query()->where('phone', $phone);
        if ($ignoreUserId !== null) {
            $query->where('id', '<>', $ignoreUserId);
        }

        if ($query->exists()) {
            throw new BusinessException('手机号已被注册', 40900, 409);
        }
    }

    /**
     * 忘记密码流程重置客户密码，并吊销全部已签发 token。
     *
     * 原实现是裸的两条语句，各自 autocommit：UPDATE 提交后行锁即释放，delete 是独立
     * 语句，中间的窗口比 updateClientPassword 更宽。与登录侧的 lockForUpdate 配对后，
     * 「改密 + 吊销」成为一个不可分割的临界区，并发登录无法在吊销之后签出新 token。
     */
    public function resetClientPassword(User $user, string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);

            $lockedUser->update([
                'password' => $password,
            ]);
            $lockedUser->tokens()->delete();
        });
    }

    public function updateClientProfile(User $user, array $data, array $context = []): User
    {
        $nickname = TextSanitizer::clean((string) ($data['nickname'] ?? ''));
        $normalizedNickname = $nickname !== '' ? $nickname : null;
        $qq = isset($data['qq']) ? TextSanitizer::clean((string) $data['qq']) : null;
        $normalizedQq = $qq !== '' ? $qq : null;
        // 请求未携带 qq 时不能写库：否则 update 会把已保存的 QQ 号清空。
        // 只有显式传值才更新该字段（传空串仍然表示清除）。
        $hasQq = array_key_exists('qq', $data);

        return DB::transaction(function () use ($user, $normalizedNickname, $normalizedQq, $hasQq, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);

            $update = ['nickname' => $normalizedNickname];
            if ($hasQq) {
                $update['qq'] = $normalizedQq;
            }
            $lockedUser->update($update);

            $detail = ['nickname' => $normalizedNickname ?? ''];
            if ($hasQq) {
                // QQ 属于个人信息，操作日志只记录脱敏后的号码，避免原文落库
                $detail['qq'] = $this->maskQq($normalizedQq);
            }

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'profile.nickname.update',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail($detail, $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            return $this->refreshClientUser($lockedUser);
        });
    }

    /** QQ 号脱敏：保留前 2 位与末 1 位，其余打码，仅用于日志展示 */
    private function maskQq(?string $qq): string
    {
        $value = trim((string) $qq);
        if ($value === '') {
            return '';
        }

        $length = mb_strlen($value);
        if ($length <= 3) {
            return mb_substr($value, 0, 1).str_repeat('*', max($length - 1, 0));
        }

        return mb_substr($value, 0, 2).str_repeat('*', $length - 3).mb_substr($value, -1);
    }

    public function updateClientAlipayAccount(User $user, array $data, array $context = []): User
    {
        $realName = TextSanitizer::clean((string) ($data['real_name'] ?? ''));
        $account = AccountIdentifier::normalizePhone((string) ($data['account'] ?? ''));

        return DB::transaction(function () use ($user, $realName, $account, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $lockedUser->update([
                'alipay_real_name' => $realName,
                'alipay_account' => $account,
            ]);

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'profile.alipay.bind',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail([
                    'real_name' => $realName,
                    'account' => $account,
                ], $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            return $this->refreshClientUser($lockedUser);
        });
    }

    public function updateClientNotificationPreferences(User $user, array $data, array $context = []): User
    {
        $normalized = $this->normalizeNotificationPreferences($data);

        return DB::transaction(function () use ($user, $normalized, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $lockedUser->update($normalized);

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'profile.notification.update',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail($normalized, $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            return $this->refreshClientUser($lockedUser);
        });
    }

    public function updateClientPhone(User $user, string $phone, array $context = []): User
    {
        $normalizedPhone = AccountIdentifier::normalizePhone($phone);

        return DB::transaction(function () use ($user, $normalizedPhone, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $this->ensureUniqueClientPhone($normalizedPhone, (int) $lockedUser->id);
            $oldPhone = trim((string) ($lockedUser->phone ?? ''));
            $notificationEmail = trim((string) ($lockedUser->email ?? ''));
            $displayName = (string) $lockedUser->display_name;
            $alertEnabled = (bool) ($lockedUser->phone_change_alert ?? true);

            $lockedUser->update([
                'phone' => $normalizedPhone,
            ]);

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'security.phone.update',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail([
                    'phone' => $normalizedPhone,
                ], $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            $freshUser = $this->refreshClientUser($lockedUser);

            if ($alertEnabled && $notificationEmail !== '') {
                $this->dispatchPhoneChangedAlert(
                    email: $notificationEmail,
                    displayName: $displayName,
                    oldPhone: $oldPhone,
                    newPhone: $normalizedPhone,
                    changedAt: now()->format('Y-m-d H:i:s'),
                    ip: (string) ($context['ip_address'] ?? ''),
                    userAgent: $context['user_agent'] ?? null,
                );
            }

            return $freshUser;
        });
    }

    public function updateClientEmail(User $user, string $email, array $context = []): User
    {
        $normalizedEmail = AccountIdentifier::normalizeEmail($email);

        return DB::transaction(function () use ($user, $normalizedEmail, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $this->ensureUniqueClientEmail($normalizedEmail, (int) $lockedUser->id);
            $oldEmail = trim((string) ($lockedUser->email ?? ''));
            $displayName = (string) $lockedUser->display_name;
            $emailChangeAlertEnabled = (bool) ($lockedUser->email_change_alert ?? true);
            $loginNotifyEnabled = (bool) (($lockedUser->login_notify ?? null) ?? $lockedUser->login_email_alert);

            $lockedUser->update([
                'email' => $normalizedEmail,
                'login_email_alert' => $loginNotifyEnabled && $normalizedEmail !== '' ? 1 : 0,
            ]);

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'security.email.update',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail([
                    'email' => $normalizedEmail,
                ], $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            $freshUser = $this->refreshClientUser($lockedUser);

            if ($emailChangeAlertEnabled) {
                $this->dispatchEmailChangedAlert(
                    oldEmail: $oldEmail,
                    newEmail: $normalizedEmail,
                    displayName: $displayName,
                    changedAt: now()->format('Y-m-d H:i:s'),
                    ip: (string) ($context['ip_address'] ?? ''),
                    userAgent: $context['user_agent'] ?? null,
                );
            }

            return $freshUser;
        });
    }

    public function updateClientPassword(User $user, string $oldPassword, string $newPassword, array $context = []): void
    {
        DB::transaction(function () use ($user, $oldPassword, $newPassword, $context): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $notificationEmail = trim((string) ($lockedUser->email ?? ''));
            $displayName = (string) $lockedUser->display_name;
            $alertEnabled = (bool) ($lockedUser->password_change_alert ?? true);

            // 非 bcrypt 格式（旧站迁移密码等）一律视为无效，绝不交给 Hash::check，避免 500。
            if (! $this->isBcryptHash((string) $lockedUser->password)) {
                throw new BusinessException('原密码错误', 42200, 422);
            }

            if (! Hash::check($oldPassword, (string) $lockedUser->password)) {
                throw new BusinessException('原密码错误', 42200, 422);
            }

            $lockedUser->update([
                'password' => $newPassword,
            ]);

            $lockedUser->tokens()->delete();

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'security.password.update',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail([
                    'logout_all_tokens' => true,
                ], $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            if ($alertEnabled && $notificationEmail !== '') {
                $this->dispatchPasswordChangedAlert(
                    email: $notificationEmail,
                    displayName: $displayName,
                    changedAt: now()->format('Y-m-d H:i:s'),
                    ip: (string) ($context['ip_address'] ?? ''),
                    userAgent: $context['user_agent'] ?? null,
                );
            }
        });
    }

    /**
     * 管理员登录
     */
    public function adminLogin(string $username, string $password, string $ip, ?string $userAgent = null): array
    {
        if (! AdminUser::query()->exists()) {
            throw new BusinessException('后台管理员未初始化，请先执行数据初始化', 42200, 422);
        }

        $normalizedUsername = mb_strtolower(trim($username));
        $this->ensureAdminLoginNotLocked($normalizedUsername);

        $admin = AdminUser::query()
            ->with('role')
            ->where('username', $username)
            ->first();

        // 防止时序攻击：即使用户不存在也执行 Hash::check
        $passwordValid = $admin !== null
            ? Hash::check($password, (string) $admin->password)
            : Hash::check($password, self::PASSWORD_TIMING_GUARD_HASH);

        if ($admin === null || ! $passwordValid) {
            $this->recordAdminLoginFailure($normalizedUsername);

            throw new BusinessException('用户名或密码错误', 40100, 401);
        }

        if ($admin->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        $this->clearAdminLoginFailures($normalizedUsername);

        // 两步验证：密码已通过，但管理端是权限最高的入口，正式 token 必须等第二因素。
        // 挑战阶段不写 last_login、不写 admin.login 日志——那都是「真正登进来」的语义，
        // 第二步失败时不能留下「登录成功」的痕迹。
        if ($this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_ADMIN, (int) $admin->id)) {
            return $this->twoFactorChallengePayload(
                UserTwoFactor::TYPE_ADMIN,
                (int) $admin->id,
                'password',
                $ip,
                $userAgent,
            );
        }

        return $this->completeAdminLogin($admin, $ip);
    }

    /**
     * Passkey 登录的会话收尾（管理端）。
     *
     * 断言已在 WebAuthnService 校验通过（设备私钥签名 + 用户验证），这里只做
     * 与密码登录完全相同的收尾：last_login、角色同步、登录日志、签发 token。
     * 不叠加 TOTP 第二步——Passkey 本身是强因子，两条登录路径并存。
     */
    public function adminLoginWithPasskey(int $adminId, string $ip): array
    {
        $admin = AdminUser::query()->with('role')->find($adminId);

        if (! $admin instanceof AdminUser) {
            throw new BusinessException('账号不存在', 40400, 404);
        }

        if ((int) $admin->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        return $this->completeAdminLogin($admin, $ip);
    }

    /**
     * 管理员登录的收尾：last_login 落库、角色同步、登录日志、签发正式 token。
     *
     * 密码直登与两步验证第二步共用这一段——两处都意味着「密码 + （如启用的）第二因素」
     * 全部通过，收尾语义完全一致，不允许复制出两份。
     *
     * @return array{token: string, admin: array<string, mixed>}
     */
    private function completeAdminLogin(AdminUser $admin, string $ip): array
    {
        $admin->update([
            'last_login_at' => now(),
            'last_login_ip' => $ip,
        ]);
        $this->adminRoleBridgeService->syncPrimaryRole($admin);
        $admin->unsetRelation('roles');

        $this->operationLogService->write(
            userId: (int) $admin->id,
            userType: 'admin',
            action: 'admin.login',
            module: 'auth',
            targetId: (int) $admin->id,
            detail: [
                'admin_username' => (string) $admin->username,
                'admin_nickname' => (string) ($admin->nickname ?? ''),
                'role_name' => $admin->resolvedRoleLabel(),
            ],
            ipAddress: $ip,
        );

        $token = $admin->createToken('admin-token')->plainTextToken;

        return [
            'token' => $token,
            'admin' => [
                'id' => $admin->id,
                'username' => $admin->username,
                'nickname' => $admin->nickname,
                'email' => (string) ($admin->email ?? ''),
                'role' => $admin->resolvedRoleLabel(),
                'permissions' => $admin->resolvedPermissions(),
            ],
        ];
    }

    /**
     * 两步验证登录的第二步：校验挑战与验证码，通过后签发正式会话。
     *
     * 顺序是刻意的：先解析挑战（拿到 user_id，但**不消费**）→ 校验验证码 →
     * 通过后才作废挑战。反过来（先消费再验码）会让一次手误把 5 分钟的
     * 挑战作废，用户被迫回到第一步重输密码；而挑战号本身不构成任何访问能力，
     * 「验码成功才作废」不会放任何重放进来。
     */
    public function verifyTwoFactorLogin(
        string $userType,
        string $challengeToken,
        ?string $code,
        ?string $recoveryCode,
        string $ip,
        ?string $userAgent = null,
    ): array {
        if (! in_array($userType, [UserTwoFactor::TYPE_CLIENT, UserTwoFactor::TYPE_ADMIN], true)) {
            throw new BusinessException('验证请求无效', 42200, 422);
        }

        $challenge = $this->loginChallengeService->resolve($challengeToken, $userType, $userAgent);
        if ($challenge === null) {
            throw new BusinessException('验证会话已过期，请重新登录', 41000, 410);
        }

        $userId = (int) $challenge['user_id'];

        if (! $this->twoFactorAuthenticator->verifyForLogin($userType, $userId, $code, $recoveryCode, $ip)) {
            throw new BusinessException('验证码错误或已过期', 42200, 422);
        }

        if ($userType === UserTwoFactor::TYPE_ADMIN) {
            $admin = AdminUser::query()->with('role')->find($userId);
            if (! $admin instanceof AdminUser) {
                throw new BusinessException('账号不存在', 40400, 404);
            }

            if ($admin->status !== 1) {
                throw new BusinessException('账号已被禁用', 40300, 403);
            }

            $this->loginChallengeService->forget($challengeToken);

            return $this->completeAdminLogin($admin, $ip);
        }

        // 客户端签发同样要与「改密即吊销」串行：持锁复验可用性后再 createToken，
        // 否则两步验证的第二步会绕过 clientLogin 里的行锁窗口。
        $result = DB::transaction(function () use ($userId, $ip, $userAgent) {
            $lockedUser = User::query()->lockForUpdate()->find($userId);

            if (! $lockedUser instanceof User) {
                throw new BusinessException('账号不存在', 40400, 404);
            }

            if ((int) $lockedUser->status !== 1) {
                throw new BusinessException('账号已被禁用', 40300, 403);
            }

            if (! $this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, $userId)) {
                // 验证期间 2FA 被关闭（另一会话完成了解绑）：不再补发正式 token
                throw new BusinessException('该账号已关闭两步验证，请重新登录', 42200, 422);
            }

            return $this->issueClientSessionToken($lockedUser, $ip, $userAgent);
        });

        $this->loginChallengeService->forget($challengeToken);

        return $result;
    }

    public function issueAdminLoginAsCode(User $user, array $context = []): array
    {
        $this->ensureClientAvailable($user);

        $code = Str::random(64);
        $targetUrl = $this->resolveAdminLoginAsTargetUrl();
        $cacheKey = $this->buildAdminLoginAsCacheKey($code);
        $adminId = (int) ($context['admin_id'] ?? 0);
        $ipAddress = trim((string) ($context['ip_address'] ?? ''));
        $userAgentHash = $this->hashLoginAsUserAgent((string) ($context['user_agent'] ?? ''));

        Cache::store('redis_volatile')->put($cacheKey, [
            'user_id' => (int) $user->id,
            'admin_id' => $adminId > 0 ? $adminId : null,
            'issued_ip' => $ipAddress !== '' ? $ipAddress : null,
            'issued_user_agent_hash' => $userAgentHash !== '' ? $userAgentHash : null,
            'issued_at' => now()->format('Y-m-d H:i:s'),
        ], now()->addSeconds(self::ADMIN_LOGIN_AS_CODE_TTL_SECONDS));

        $this->operationLogService->write(
            userId: $adminId > 0 ? $adminId : null,
            userType: 'admin',
            action: 'admin.user.login_as.issue',
            module: 'auth',
            targetId: (int) $user->id,
            detail: [
                'client_user_id' => (int) $user->id,
                'expires_in_seconds' => self::ADMIN_LOGIN_AS_CODE_TTL_SECONDS,
            ],
            ipAddress: $ipAddress !== '' ? $ipAddress : null,
        );

        return [
            'login_code' => $code,
            'expires_in' => self::ADMIN_LOGIN_AS_CODE_TTL_SECONDS,
            'user' => [
                'id' => (int) $user->id,
                'email' => (string) $user->email,
                'nickname' => (string) $user->nickname,
            ],
            'target_url' => $targetUrl,
        ];
    }

    private function resolveAdminLoginAsTargetUrl(): string
    {
        $consoleUrl = $this->normalizeConfiguredUrl((string) config('app.client_console_url', ''));
        if ($consoleUrl === '') {
            throw new BusinessException('CLIENT_CONSOLE_URL 未配置，无法生成客户端代登录链接', 50000, 500);
        }

        $configuredAdminUrl = trim((string) config('app.admin_url', ''));
        $adminUrl = $this->normalizeConfiguredUrl($configuredAdminUrl);
        if ($configuredAdminUrl !== '' && $adminUrl === '') {
            throw new BusinessException('ADMIN_URL 配置无效，无法生成客户端代登录链接', 50000, 500);
        }

        if ($adminUrl !== '' && $this->sameUrlOrigin($consoleUrl, $adminUrl)) {
            throw new BusinessException('CLIENT_CONSOLE_URL 不能与 ADMIN_URL 指向同一个地址，无法生成客户端代登录链接', 50000, 500);
        }

        // $consoleUrl 已去掉结尾斜杠，base path（单域名部署时为 /console）会保留，
        // 这里追加后得到形如 https://example.com/console/client/login-as 的地址。
        return $consoleUrl.'/client/login-as';
    }

    /**
     * 规范化对外暴露的应用地址。
     *
     * 允许带路径：多域名部署写 https://console.example.com，
     * 单域名子路径部署写 https://example.com/console，两种都要能解析。
     * 早前这里把「带路径」一律判为非法，于是单域名部署下
     * CLIENT_CONSOLE_URL 被当成未配置，代登录链路直接报 500。
     *
     * 只拒绝真正无法定位应用的情形：非 http(s)、缺 host、带 user/pass/query/fragment。
     */
    private function normalizeConfiguredUrl(string $url): string
    {
        $normalized = trim($url);
        if ($normalized === '') {
            return '';
        }

        $parts = parse_url($normalized);
        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return '';
        }

        // 端口必须保留：本地开发与内网非标准端口部署（https://example.com:8443/console）
        // 丢掉端口会把代登录链接指到默认端口，登录页打不开。
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return $scheme.'://'.strtolower((string) $parts['host']).$port.$path;
    }

    /**
     * 判断两个地址是否指向同一个应用。
     *
     * 同源不代表同一个应用：单域名部署下控制台（/console）与管理端（/admin）
     * 本来就同源，靠 base path 区分，postMessage 的 event.origin 因此完全相同，
     * 前端靠 document.referrer 与事件来源窗口做二次校验。
     * 所以这里比 origin + base path，而不是只比 origin。
     */
    private function sameUrlOrigin(string $left, string $right): bool
    {
        $leftOrigin = $this->urlOrigin($left);
        $rightOrigin = $this->urlOrigin($right);

        if ($leftOrigin === '' || $leftOrigin !== $rightOrigin) {
            return false;
        }

        return $this->urlBasePath($left) === $this->urlBasePath($right);
    }

    private function urlBasePath(string $url): string
    {
        $path = rtrim((string) (parse_url($url, PHP_URL_PATH) ?: ''), '/');

        return $path;
    }

    private function urlOrigin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === '' || $host === '') {
            return '';
        }

        $port = (int) ($parts['port'] ?? 0);
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = 0;
        }

        return $scheme.'://'.$host.($port > 0 ? ':'.$port : '');
    }

    public function exchangeAdminLoginAsCode(string $code, string $ip, ?string $userAgent = null): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new BusinessException('代登录凭证不能为空', 42200, 422);
        }

        $payload = Cache::store('redis_volatile')->pull($this->buildAdminLoginAsCacheKey($code));
        if (! is_array($payload)) {
            throw new BusinessException('代登录凭证已失效，请重新发起', 41000, 410);
        }

        // IP 校验已移除：生产环境 Admin 端与 Client 端可能经过不同代理链，
        // IP 经常不一致；凭证本身已有 64 字符随机 + 单次消费 + 120s TTL 保护。

        $issuedUserAgentHash = trim((string) ($payload['issued_user_agent_hash'] ?? ''));
        $currentUserAgentHash = $this->hashLoginAsUserAgent((string) ($userAgent ?? ''));

        // 签发时记录了 UA 就必须能对上；**交换侧 UA 为空一律拒绝**。
        //
        // 原实现要求两侧都非空才比对（$issued !== '' && $current !== '' && ! hash_equals），
        // 而 issued 侧由管理员自己的请求写入、攻击者控制不了，攻击者能控制的只有交换侧：
        // 截获 code 后发一个不带 User-Agent 的请求，$current 为空串，整段绑定校验被跳过。
        // 也就是说这道防线对唯一会攻击它的人恰好失效。
        //
        // issued 为空（签发请求本身没带 UA，例如脚本化的管理端调用）时无从绑定，
        // 维持放行——该情形不受攻击者摆布，凭证本身仍有 64 字符随机 + 单次消费 + 120s TTL。
        if ($issuedUserAgentHash !== '') {
            if ($currentUserAgentHash === '' || ! hash_equals($issuedUserAgentHash, $currentUserAgentHash)) {
                throw new BusinessException('代登录环境校验失败，请在原浏览器窗口重新发起', 40300, 403);
            }
        }

        $user = User::query()->find((int) ($payload['user_id'] ?? 0));
        if (! $user) {
            throw new BusinessException('目标用户不存在', 40400, 404);
        }

        $this->ensureClientAvailable($user);

        // 代登录同样要与改密吊销序列化：凭证在改密之前签发、在吊销之后才被交换时，
        // 无锁路径会在「全部 token 已吊销」之后又签出一个 2 小时有效的代登录 token。
        $token = DB::transaction(function () use ($user) {
            $lockedUser = User::query()->lockForUpdate()->find((int) $user->id);

            if (! $lockedUser instanceof User) {
                throw new BusinessException('目标用户不存在', 40400, 404);
            }

            // 持锁后复查可用性：改密事务可能同时禁用了账号。
            $this->ensureClientAvailable($lockedUser);

            $lockedUser->tokens()->where('name', 'admin-login-as')->delete();

            return $lockedUser->createToken('admin-login-as', ['*'], now()->addHours(2));
        });

        $this->operationLogService->write(
            userId: (int) $user->id,
            userType: 'client',
            action: 'client.login_as.exchange',
            module: 'auth',
            targetId: (int) $user->id,
            detail: [
                'admin_id' => isset($payload['admin_id']) ? (int) $payload['admin_id'] : null,
                // 代登录是唯一豁免两步验证的登录通道（管理员已在管理端完成过 2FA/密码，
                // 代登录码本身是 64 字符随机 + 单次消费 + 120s TTL）。审计里必须显式标注
                // 这次登录跳过了 2FA，否则对账「为什么这个账号没走第二因素」时无从追查。
                'two_factor_skipped' => true,
            ],
            ipAddress: $ip !== '' ? $ip : null,
        );

        return [
            'token' => $token->plainTextToken,
            'user' => [
                'id' => (int) $user->id,
                'email' => (string) $user->email,
                'nickname' => (string) $user->nickname,
            ],
        ];
    }

    private function verifyPassword(string $plaintext, string $stored, bool &$needsPasswordRehash = false): bool
    {
        // 非 bcrypt 格式（旧站迁移密码等）一律视为无效，绝不交给 Hash::check，避免 500。
        if (! $this->isBcryptHash($stored)) {
            return false;
        }

        $legacyMatched = $this->legacyPasswordVerifier->verify($plaintext, $stored, $needsPasswordRehash);
        if ($legacyMatched !== null) {
            return $legacyMatched;
        }

        return Hash::check($plaintext, $stored);
    }

    /**
     * 判断是否为 bcrypt 哈希。旧站迁移密码（###+MD5 等）不属于 bcrypt，直接登录一律拒绝。
     */
    private function isBcryptHash(string $stored): bool
    {
        return str_starts_with($stored, '$2y$')
            || str_starts_with($stored, '$2a$')
            || str_starts_with($stored, '$2b$');
    }

    private function finishClientLoginAfterResponse(
        int $userId,
        string $loginAt,
        string $ip,
        string $email,
        string $displayName,
        ?string $userAgent,
        bool $loginNotifyEnabled,
        bool $loginLocationAlertEnabled,
        string $previousIp,
        ?string $passwordToRehash = null
    ): void {
        app()->terminating(function () use (
            $userId,
            $loginAt,
            $ip,
            $email,
            $displayName,
            $userAgent,
            $loginNotifyEnabled,
            $loginLocationAlertEnabled,
            $previousIp,
            $passwordToRehash
        ): void {
            $this->persistClientLoginState($userId, $loginAt, $ip, $passwordToRehash);

            if ($email !== '' && $loginNotifyEnabled) {
                $this->dispatchClientLoginEmailAlert($userId, $email, $displayName, $loginAt, $ip, $userAgent);
            }

            if (
                $email !== ''
                && $loginLocationAlertEnabled
                && $previousIp !== ''
                && $previousIp !== $ip
            ) {
                $this->dispatchClientLoginLocationAlert($userId, $email, $displayName, $loginAt, $ip, $previousIp, $userAgent);
            }
        });
    }

    private function persistClientLoginState(int $userId, string $loginAt, string $ip, ?string $passwordToRehash = null): void
    {
        try {
            $payload = [
                'last_login_at' => $loginAt,
                'last_login_ip' => $ip,
            ];

            if ($passwordToRehash !== null && $passwordToRehash !== '') {
                $payload['password'] = Hash::make($passwordToRehash);
            }

            User::query()
                ->whereKey($userId)
                ->update($payload);
        } catch (\Throwable $exception) {
            Log::warning('登录后更新用户登录状态失败', SensitiveDataSanitizer::sanitize([
                'user_id' => $userId,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    /**
     * 异步投递登录邮件提醒任务，避免 SMTP 同步阻塞登录响应
     */
    private function dispatchClientLoginEmailAlert(
        int $userId,
        string $email,
        string $displayName,
        string $loginAt,
        string $ip,
        ?string $userAgent
    ): void {
        // sync 队列驱动下降级为同步发送（开发环境兜底）
        if ((string) config('queue.default', 'sync') === 'sync') {
            try {
                $this->notificationService->sendLoginEmailAlertToAddress(
                    $email, $displayName, $loginAt, $ip, $userAgent
                );
            } catch (\Throwable $exception) {
                Log::warning('同步发送用户登录邮件提醒失败', SensitiveDataSanitizer::sanitize([
                    'user_id' => $userId,
                    'email' => $email,
                    'ip' => $ip,
                    'message' => $exception->getMessage(),
                ]));
            }

            return;
        }

        try {
            SendClientLoginEmailAlertJob::dispatch(
                userId: $userId,
                email: $email,
                displayName: $displayName,
                loginAt: $loginAt,
                ip: $ip,
                userAgent: $userAgent,
            );
        } catch (\Throwable $exception) {
            Log::warning('投递用户登录邮件提醒任务失败', SensitiveDataSanitizer::sanitize([
                'user_id' => $userId,
                'email' => $email,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchClientLoginFailureAlert(
        int $userId,
        string $email,
        string $displayName,
        string $account,
        string $attemptAt,
        string $ip,
        ?string $userAgent
    ): void {
        if ((string) config('queue.default', 'sync') === 'sync') {
            try {
                $this->notificationService->sendLoginFailureEmailAlertToAddress(
                    $email,
                    $displayName,
                    $account,
                    $attemptAt,
                    $ip,
                    $userAgent
                );
            } catch (\Throwable $exception) {
                Log::warning('同步发送用户登录失败提醒邮件失败', SensitiveDataSanitizer::sanitize([
                    'user_id' => $userId,
                    'email' => $email,
                    'account' => $account,
                    'ip' => $ip,
                    'message' => $exception->getMessage(),
                ]));
            }

            return;
        }

        try {
            SendClientLoginFailureEmailAlertJob::dispatch(
                userId: $userId,
                email: $email,
                displayName: $displayName,
                account: $account,
                attemptAt: $attemptAt,
                ip: $ip,
                userAgent: $userAgent,
            );
        } catch (\Throwable $exception) {
            Log::warning('投递用户登录失败提醒邮件任务失败', SensitiveDataSanitizer::sanitize([
                'user_id' => $userId,
                'email' => $email,
                'account' => $account,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchClientLoginLocationAlert(
        int $userId,
        string $email,
        string $displayName,
        string $loginAt,
        string $ip,
        string $previousIp,
        ?string $userAgent
    ): void {
        try {
            $this->notificationService->sendLoginLocationEmailAlertToAddress(
                $email,
                $displayName,
                $loginAt,
                $ip,
                $previousIp,
                $userAgent
            );
        } catch (\Throwable $exception) {
            Log::warning('发送用户异地登录提醒失败', SensitiveDataSanitizer::sanitize([
                'user_id' => $userId,
                'email' => $email,
                'ip' => $ip,
                'previous_ip' => $previousIp,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchPasswordChangedAlert(
        string $email,
        string $displayName,
        string $changedAt,
        string $ip,
        ?string $userAgent
    ): void {
        try {
            $this->notificationService->sendPasswordChangedEmailAlertToAddress(
                $email,
                $displayName,
                $changedAt,
                $ip,
                $userAgent
            );
        } catch (\Throwable $exception) {
            Log::warning('发送密码变更提醒失败', SensitiveDataSanitizer::sanitize([
                'email' => $email,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchPhoneChangedAlert(
        string $email,
        string $displayName,
        string $oldPhone,
        string $newPhone,
        string $changedAt,
        string $ip,
        ?string $userAgent
    ): void {
        try {
            $this->notificationService->sendPhoneChangedEmailAlertToAddress(
                $email,
                $displayName,
                $oldPhone,
                $newPhone,
                $changedAt,
                $ip,
                $userAgent
            );
        } catch (\Throwable $exception) {
            Log::warning('发送手机号变更提醒失败', SensitiveDataSanitizer::sanitize([
                'email' => $email,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchEmailChangedAlert(
        string $oldEmail,
        string $newEmail,
        string $displayName,
        string $changedAt,
        string $ip,
        ?string $userAgent
    ): void {
        try {
            $this->notificationService->sendEmailChangedEmailAlertToAddress(
                $oldEmail,
                $newEmail,
                $displayName,
                $changedAt,
                $ip,
                $userAgent
            );
        } catch (\Throwable $exception) {
            Log::warning('发送邮箱变更提醒失败', SensitiveDataSanitizer::sanitize([
                'old_email' => $oldEmail,
                'new_email' => $newEmail,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    /**
     * @return array<string, bool|int>
     */
    private function normalizeNotificationPreferences(array $data): array
    {
        $loginNotify = (bool) ($data['login_notify'] ?? $data['login_email_alert'] ?? false);

        return [
            'login_email_alert' => $loginNotify,
            'login_notify' => $loginNotify,
            'login_location_alert' => (bool) ($data['login_location_alert'] ?? true),
            'password_change_alert' => (bool) ($data['password_change_alert'] ?? true),
            'phone_change_alert' => (bool) ($data['phone_change_alert'] ?? true),
            'email_change_alert' => (bool) ($data['email_change_alert'] ?? true),
            'marketing_alert' => (bool) ($data['marketing_alert'] ?? false),
        ];
    }

    private function resolveClientForFailureAlert(string $accountType, string $account): ?User
    {
        try {
            return $this->findClientByAccount($accountType, $account);
        } catch (BusinessException $exception) {
            if ($exception->getErrorCode() !== 42200) {
                throw $exception;
            }

            Log::warning('登录失败提醒用户解析失败', SensitiveDataSanitizer::sanitize([
                'account_type' => $accountType,
                'account' => $account,
                'message' => $exception->getMessage(),
            ]));

            return null;
        }
    }

    private function ensureClientAvailable(User $user): void
    {
        if ((int) $user->status !== 1) {
            throw new BusinessException('该客户账号已被禁用，无法代登录', 40300, 403);
        }

        if (method_exists($user, 'trashed') && $user->trashed()) {
            throw new BusinessException('该客户账号不可用，无法代登录', 40300, 403);
        }
    }

    private function refreshClientUser(User $user): User
    {
        return $user->fresh() ?? $user;
    }

    private function buildClientAuthLogDetail(array $detail, array $context = []): array
    {
        $traceId = trim((string) ($context['trace_id'] ?? ''));
        if ($traceId !== '') {
            $detail['trace_id'] = $traceId;
        }

        $userAgent = trim((string) ($context['user_agent'] ?? ''));
        if ($userAgent !== '') {
            $detail['user_agent'] = $userAgent;
        }

        return $detail;
    }

    private function resolveContextIpAddress(array $context = []): ?string
    {
        $ipAddress = trim((string) ($context['ip_address'] ?? ''));

        return $ipAddress !== '' ? $ipAddress : null;
    }

    private function buildAdminLoginAsCacheKey(string $code): string
    {
        return 'auth:admin_login_as:'.hash('sha256', $code);
    }

    private function ensureAdminLoginNotLocked(string $normalizedUsername): void
    {
        $attempts = (int) Cache::store('redis_volatile')->get($this->adminLoginFailureKey($normalizedUsername), 0);

        if ($attempts >= self::ADMIN_LOGIN_MAX_FAILED_ATTEMPTS) {
            throw new BusinessException('登录失败次数过多，请 30 分钟后再试', 42900, 429);
        }
    }

    private function recordAdminLoginFailure(string $normalizedUsername): void
    {
        $key = $this->adminLoginFailureKey($normalizedUsername);
        $attempts = (int) Cache::store('redis_volatile')->increment($key, 1);
        Cache::store('redis_volatile')->put($key, $attempts, now()->addSeconds(self::ADMIN_LOGIN_FAILED_WINDOW_SECONDS));
    }

    private function clearAdminLoginFailures(string $normalizedUsername): void
    {
        Cache::store('redis_volatile')->forget($this->adminLoginFailureKey($normalizedUsername));
    }

    private function adminLoginFailureKey(string $normalizedUsername): string
    {
        return 'admin-login-fail:account:'.sha1($normalizedUsername);
    }

    private function hashLoginAsUserAgent(string $userAgent): string
    {
        $normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim($userAgent), 'UTF-8')) ?? '';

        return $normalized !== '' ? hash('sha256', $normalized) : '';
    }
}
