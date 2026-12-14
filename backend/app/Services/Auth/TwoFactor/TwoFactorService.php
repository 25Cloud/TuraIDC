<?php

declare(strict_types=1);

namespace App\Services\Auth\TwoFactor;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\UserTwoFactorRecoveryCode;
use App\Services\Auth\Contracts\TwoFactorAuthenticator;
use App\Services\Auth\LoginRiskControlService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * 两步验证的编排层：绑定 / 启用 / 关闭 / 重生成恢复码 / 登录校验。
 *
 * 管理端与客户端共用这一份实现，差异只在「身份从哪张表查密码」，
 * 由 user_type 决定（UserTwoFactor::TYPE_CLIENT / TYPE_ADMIN）。
 *
 * 纪律：本类所有异常消息与日志都不得出现 secret 或 otpauth URI。
 * 密钥明文只在 setup() 的返回值里出现一次。
 */
class TwoFactorService implements TwoFactorAuthenticator
{
    /** 绑定会话（setup_token）有效期（秒）：够扫二维码 + 输码，避免长期挂着的待确认记录 */
    public const SETUP_TOKEN_TTL_SECONDS = 600;

    private const SETUP_CACHE_PREFIX = '2fa:setup:';

    private const STORE = 'redis_volatile';

    public function __construct(
        private TotpService $totpService,
        private LoginRiskControlService $loginRiskControlService,
    ) {}

    /**
     * 当前两步验证状态（不含任何密钥材料）。
     *
     * @return array{enabled: bool, pending_setup: bool, enabled_at: ?string, last_used_at: ?string, recovery_codes_remaining: int, locked_until: ?string}
     */
    public function statusFor(string $userType, int $userId): array
    {
        $record = $this->findRecord($userType, $userId);
        $remaining = UserTwoFactorRecoveryCode::query()
            ->forIdentity($userType, $userId)
            ->unused()
            ->count();

        return [
            'enabled' => $record?->isEnabled() ?? false,
            // 已生成密钥但没用验证码确认过：登录不拦，前端提示「继续完成绑定」
            'pending_setup' => $record !== null && ! $record->isEnabled(),
            'enabled_at' => $record?->enabled_at?->format('Y-m-d H:i:s'),
            'last_used_at' => $record?->last_used_at?->format('Y-m-d H:i:s'),
            'recovery_codes_remaining' => (int) $remaining,
            'locked_until' => $record?->locked_until?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * 该身份是否已启用两步验证（登录链路据此决定是否签发正式 token）。
     */
    public function enabledFor(string $userType, int $userId): bool
    {
        try {
            return $this->findRecord($userType, $userId)?->isEnabled() ?? false;
        } catch (\Throwable) {
            // 表还没迁移完（滚动发布窗口）时不能把所有人挡在门外：
            // 读不到绑定记录一律视为「未启用」，与功能上线前的行为一致。
            return false;
        }
    }

    /**
     * 生成密钥与恢复码，进入「待确认」状态。
     *
     * 明文 secret 只在本次返回，之后库里只有密文。
     *
     * @return array{secret: string, otpauth_uri: string, recovery_codes: list<string>, setup_token: string, expires_in: int}
     */
    public function setup(
        string $userType,
        int $userId,
        string $accountName,
        string $issuer,
        ?string $ip = null,
    ): array {
        $existing = $this->findRecord($userType, $userId);
        if ($existing?->isEnabled()) {
            throw new BusinessException('两步验证已开启，如需更换验证器请先关闭两步验证', 42200, 422);
        }

        $secret = $this->totpService->generateSecret();
        $codes = $this->totpService->generateRecoveryCodes(UserTwoFactor::RECOVERY_CODE_COUNT);
        $hashes = array_map(fn (string $code): string => $this->totpService->hashRecoveryCode($code), $codes);

        DB::transaction(function () use ($userType, $userId, $secret, $hashes): void {
            $record = UserTwoFactor::query()
                ->forIdentity($userType, $userId)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                UserTwoFactor::query()->create([
                    'user_type' => $userType,
                    'user_id' => $userId,
                    'secret_cipher' => $secret,
                    'enabled_at' => null,
                    'failed_attempts' => 0,
                ]);
            } else {
                $record->update([
                    'secret_cipher' => $secret,
                    // 重新绑定必须回到未启用状态：只有真正用新密钥通过一次验证才算生效
                    'enabled_at' => null,
                    'last_used_at' => null,
                    'failed_attempts' => 0,
                    'locked_until' => null,
                ]);
            }

            // 作废旧恢复码再插入新码：旧的明文可能已经被截图/写纸，绝不能让两批码同时有效
            UserTwoFactorRecoveryCode::query()->forIdentity($userType, $userId)->delete();

            $now = now();
            $rows = [];
            foreach ($hashes as $hash) {
                $rows[] = [
                    'user_type' => $userType,
                    'user_id' => $userId,
                    'code_hash' => $hash,
                    'used_at' => null,
                    'created_at' => $now,
                ];
            }

            UserTwoFactorRecoveryCode::query()->insert($rows);
        });

        $setupToken = Str::random(64);
        Cache::store(self::STORE)->put($this->setupCacheKey($setupToken), [
            'user_type' => $userType,
            'user_id' => $userId,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ], now()->addSeconds(self::SETUP_TOKEN_TTL_SECONDS));

        return [
            'secret' => $secret,
            'otpauth_uri' => $this->totpService->otpauthUri($secret, $accountName, $issuer),
            'recovery_codes' => $codes,
            'setup_token' => $setupToken,
            'expires_in' => self::SETUP_TOKEN_TTL_SECONDS,
        ];
    }

    /**
     * 用 6 位验证码确认绑定，真正启用。
     */
    public function enable(
        string $userType,
        int $userId,
        string $setupToken,
        string $code,
        ?string $ip = null,
    ): void {
        $record = $this->findRecord($userType, $userId);
        if ($record === null) {
            throw new BusinessException('请先开始绑定两步验证', 42200, 422);
        }

        if ($record->isEnabled()) {
            throw new BusinessException('两步验证已开启', 42200, 422);
        }

        if (! $this->setupTokenMatches($userType, $userId, $setupToken)) {
            throw new BusinessException('绑定会话已过期，请重新开始绑定', 41000, 410);
        }

        $this->assertNotLocked($record, $userType, $userId);

        if (! $this->totpService->verifyCode((string) $record->secret_cipher, $code)) {
            $this->recordFailure($record, $userType, $userId, $ip);

            throw new BusinessException('验证码错误，请输入验证器 App 上当前显示的 6 位数字', 42200, 422);
        }

        $record->update([
            'enabled_at' => now(),
            'failed_attempts' => 0,
            'locked_until' => null,
            'last_used_at' => now(),
        ]);

        // 成功即作废绑定会话：同一个 setup_token 不能再次启用
        Cache::store(self::STORE)->forget($this->setupCacheKey($setupToken));
        $this->clearRiskControl($userType, $userId, $ip);
    }

    /**
     * 关闭两步验证。step-up：先验密码，再验当前验证码或恢复码。
     *
     * 关闭成功后吊销该身份的全部 Sanctum token：能关闭 2FA 就等于拿到过一次
     * 完整凭据，此时主动踢掉所有会话，让「疑似被入侵后关闭 2FA」无法悄悄生效。
     */
    public function disable(
        string $userType,
        int $userId,
        string $password,
        ?string $code,
        ?string $recoveryCode,
        ?string $ip = null,
    ): void {
        $record = $this->requireEnabled($userType, $userId);

        $this->assertPassword($userType, $userId, $password);
        $this->assertSecondFactor($record, $userType, $userId, $code, $recoveryCode, $ip);

        DB::transaction(function () use ($userType, $userId): void {
            UserTwoFactorRecoveryCode::query()->forIdentity($userType, $userId)->delete();
            UserTwoFactor::query()->forIdentity($userType, $userId)->delete();
        });

        $this->revokeTokens($userType, $userId);
    }

    /**
     * 重新生成恢复码（step-up 后整批替换）。
     *
     * @return list<string>
     */
    public function regenerateRecoveryCodes(
        string $userType,
        int $userId,
        string $password,
        ?string $code,
        ?string $recoveryCode,
        ?string $ip = null,
    ): array {
        $record = $this->requireEnabled($userType, $userId);

        $this->assertPassword($userType, $userId, $password);
        $this->assertSecondFactor($record, $userType, $userId, $code, $recoveryCode, $ip);

        $codes = $this->totpService->generateRecoveryCodes(UserTwoFactor::RECOVERY_CODE_COUNT);
        $hashes = array_map(fn (string $code): string => $this->totpService->hashRecoveryCode($code), $codes);

        DB::transaction(function () use ($userType, $userId, $hashes): void {
            UserTwoFactorRecoveryCode::query()->forIdentity($userType, $userId)->delete();

            $now = now();
            $rows = [];
            foreach ($hashes as $hash) {
                $rows[] = [
                    'user_type' => $userType,
                    'user_id' => $userId,
                    'code_hash' => $hash,
                    'used_at' => null,
                    'created_at' => $now,
                ];
            }

            UserTwoFactorRecoveryCode::query()->insert($rows);
        });

        return $codes;
    }

    /**
     * 登录第二步校验。
     *
     * 验证码或恢复码任一通过即成功；失败计数落在 user_two_factors 上（跨进程可靠），
     * 同时写一份风控计数用于账号+IP 维度的分布式爆破防护。
     */
    public function verifyForLogin(
        string $userType,
        int $userId,
        ?string $code,
        ?string $recoveryCode,
        ?string $ip = null,
    ): bool {
        $record = $this->findRecord($userType, $userId);
        if ($record === null || ! $record->isEnabled()) {
            return false;
        }

        $this->assertNotLocked($record, $userType, $userId);
        $this->assertNotRiskLocked($userType, $userId, $ip);

        return $this->verifySecondFactor($record, $userType, $userId, $code, $recoveryCode, $ip);
    }

    /**
     * 超管重置某管理员的 2FA（忘记验证器且恢复码也丢了时的兜底通道）。
     *
     * 只删绑定与恢复码，吊销 token 由调用方决定（重置后必须让该管理员的会话失效）。
     */
    public function resetFor(string $userType, int $userId): void
    {
        DB::transaction(function () use ($userType, $userId): void {
            UserTwoFactorRecoveryCode::query()->forIdentity($userType, $userId)->delete();
            UserTwoFactor::query()->forIdentity($userType, $userId)->delete();
        });
    }

    /**
     * 吊销该身份的全部 Sanctum token。
     */
    public function revokeTokens(string $userType, int $userId): void
    {
        $identity = $this->resolveIdentity($userType, $userId);
        $identity?->tokens()->delete();
    }

    /**
     * 该身份的登录账号名（写入验证器 App 的标签，仅展示用）。
     */
    public function accountNameFor(string $userType, int $userId): string
    {
        $identity = $this->resolveIdentity($userType, $userId);

        if ($identity instanceof AdminUser) {
            return trim((string) $identity->username);
        }

        if ($identity instanceof User) {
            $email = trim((string) $identity->email);
            if ($email !== '') {
                return $email;
            }

            $phone = trim((string) $identity->phone);

            return $phone !== '' ? $phone : 'user-'.$userId;
        }

        return $userType.'-'.$userId;
    }

    /**
     * 验证器 App 里显示的发行方名称（站点名）。
     *
     * AppServiceProvider 会把 settings.basic.site_name 覆盖到 idc.site_name / app.name；
     * 两者都空时兜底成产品名，避免二维码里出现空标签。
     */
    public function issuerName(): string
    {
        $siteName = trim((string) config('idc.site_name', ''));
        if ($siteName === '') {
            $siteName = trim((string) config('app.name', ''));
        }

        return $siteName !== '' ? $siteName : 'TuraIDC';
    }

    /**
     * 校验 6 位码或恢复码；恢复码一次性（CAS 置 used_at，RowsAffected == 1 才算成功）。
     */
    private function assertSecondFactor(
        UserTwoFactor $record,
        string $userType,
        int $userId,
        ?string $code,
        ?string $recoveryCode,
        ?string $ip,
    ): void {
        $this->assertNotLocked($record, $userType, $userId);
        $this->assertNotRiskLocked($userType, $userId, $ip);

        if (! $this->verifySecondFactor($record, $userType, $userId, $code, $recoveryCode, $ip)) {
            throw new BusinessException('验证码错误或已过期', 42200, 422);
        }
    }

    private function verifySecondFactor(
        UserTwoFactor $record,
        string $userType,
        int $userId,
        ?string $code,
        ?string $recoveryCode,
        ?string $ip,
    ): bool {
        $normalizedCode = trim((string) $code);
        $normalizedRecovery = trim((string) $recoveryCode);

        if ($normalizedCode === '' && $normalizedRecovery === '') {
            // 什么都没填不计数：那是表单误触，不是验证失败
            return false;
        }

        $valid = false;

        if ($normalizedCode !== '') {
            $valid = $this->totpService->verifyCode((string) $record->secret_cipher, $normalizedCode);
        }

        if (! $valid && $normalizedRecovery !== '') {
            $valid = $this->consumeRecoveryCode($userType, $userId, $normalizedRecovery);
        }

        if (! $valid) {
            $this->recordFailure($record, $userType, $userId, $ip);

            return false;
        }

        $record->update([
            'failed_attempts' => 0,
            'locked_until' => null,
            'last_used_at' => now(),
        ]);
        $this->clearRiskControl($userType, $userId, $ip);

        return true;
    }

    /**
     * 恢复码一次性消费：先在未使用的码里找匹配，再用 whereNull(used_at) 做 CAS。
     */
    private function consumeRecoveryCode(string $userType, int $userId, string $code): bool
    {
        $records = UserTwoFactorRecoveryCode::query()
            ->forIdentity($userType, $userId)
            ->unused()
            ->get(['id', 'code_hash']);

        if ($records->isEmpty()) {
            return false;
        }

        $index = $this->totpService->verifyRecoveryCode($code, $records->pluck('code_hash')->all());
        if ($index === null) {
            return false;
        }

        $target = $records->get($index);
        if ($target === null) {
            return false;
        }

        // CAS：并发下同一个恢复码只允许一个请求把它置为已用
        $affected = UserTwoFactorRecoveryCode::query()
            ->whereKey($target->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        return $affected === 1;
    }

    private function recordFailure(
        UserTwoFactor $record,
        string $userType,
        int $userId,
        ?string $ip,
    ): void {
        $attempts = (int) $record->failed_attempts + 1;
        $payload = ['failed_attempts' => $attempts];

        if ($attempts >= UserTwoFactor::MAX_FAILED_ATTEMPTS) {
            // 锁定时把计数归零：locked_until 过期后用户应重新拥有完整的一轮尝试机会，
            // 否则第 6 次失败会立刻再次锁定，等于永久锁死。
            $payload = [
                'failed_attempts' => 0,
                'locked_until' => now()->addMinutes(UserTwoFactor::LOCK_MINUTES),
            ];
        }

        $record->update($payload);

        $this->loginRiskControlService->recordFailedAttempt(
            $this->riskAccountKey($userType, $userId),
            $ip,
            $this->riskScope($userType),
        );
    }

    private function clearRiskControl(string $userType, int $userId, ?string $ip): void
    {
        $this->loginRiskControlService->clearSuccessfulLogin(
            $this->riskAccountKey($userType, $userId),
            $ip,
            $this->riskScope($userType),
        );
    }

    private function assertNotLocked(UserTwoFactor $record, string $userType, int $userId): void
    {
        $record->refresh();

        if ($record->isLocked()) {
            throw new BusinessException(
                sprintf('验证码错误次数过多，请 %d 分钟后再试', UserTwoFactor::LOCK_MINUTES),
                42900,
                429
            );
        }
    }

    /**
     * 账号+IP 维度的分布式爆破防护。账号维度交给 DB 锁定（跨进程可靠），
     * 这里只按「账号+IP」计数，避免攻击者用一个 IP 反复试同一账号。
     */
    private function assertNotRiskLocked(string $userType, int $userId, ?string $ip): void
    {
        if ($this->loginRiskControlService->isLoginLocked(
            $this->riskAccountKey($userType, $userId),
            $ip,
            false,
            $this->riskScope($userType),
        )) {
            throw new BusinessException('验证尝试过于频繁，请稍后再试', 42900, 429);
        }
    }

    private function riskScope(string $userType): string
    {
        return $userType === UserTwoFactor::TYPE_ADMIN
            ? LoginRiskControlService::SCOPE_ADMIN_TWO_FACTOR
            : LoginRiskControlService::SCOPE_CLIENT_TWO_FACTOR;
    }

    private function riskAccountKey(string $userType, int $userId): string
    {
        return $userType.':'.$userId;
    }

    private function assertPassword(string $userType, int $userId, string $password): void
    {
        if (trim($password) === '') {
            throw new BusinessException('请输入登录密码', 42200, 422);
        }

        $identity = $this->resolveIdentity($userType, $userId);
        if (! $identity instanceof User && ! $identity instanceof AdminUser) {
            throw new BusinessException('账号不存在', 40400, 404);
        }

        $stored = (string) $identity->password;

        // 非 bcrypt（旧站迁移密码等）一律视为密码错误，绝不交给 Hash::check 抛 500
        if (! $this->isBcryptHash($stored) || ! Hash::check($password, $stored)) {
            throw new BusinessException('登录密码错误', 42200, 422);
        }
    }

    private function isBcryptHash(string $stored): bool
    {
        return str_starts_with($stored, '$2y$')
            || str_starts_with($stored, '$2a$')
            || str_starts_with($stored, '$2b$');
    }

    private function requireEnabled(string $userType, int $userId): UserTwoFactor
    {
        $record = $this->findRecord($userType, $userId);

        if ($record === null || ! $record->isEnabled()) {
            throw new BusinessException('当前账号未开启两步验证', 42200, 422);
        }

        return $record;
    }

    private function findRecord(string $userType, int $userId): ?UserTwoFactor
    {
        return UserTwoFactor::query()->forIdentity($userType, $userId)->first();
    }

    private function resolveIdentity(string $userType, int $userId): User|AdminUser|null
    {
        return $userType === UserTwoFactor::TYPE_ADMIN
            ? AdminUser::query()->find($userId)
            : User::query()->find($userId);
    }

    private function setupTokenMatches(string $userType, int $userId, string $setupToken): bool
    {
        $token = trim($setupToken);
        if ($token === '' || strlen($token) > 128) {
            return false;
        }

        $payload = Cache::store(self::STORE)->get($this->setupCacheKey($token));
        if (! is_array($payload)) {
            return false;
        }

        return (string) ($payload['user_type'] ?? '') === $userType
            && (int) ($payload['user_id'] ?? 0) === $userId;
    }

    private function setupCacheKey(string $token): string
    {
        return self::SETUP_CACHE_PREFIX.sha1($token);
    }
}
