<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\LegacyEncrypted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 两步验证（TOTP）绑定记录。
 *
 * user_type + user_id 是唯一身份键：客户走 users、管理员走 admin_users，
 * 两套账号体系共用同一份验证逻辑，因此不能用单一外键。
 *
 * @property string $user_type
 * @property int $user_id
 * @property Carbon|null $enabled_at
 * @property Carbon|null $last_used_at
 * @property int $failed_attempts
 * @property Carbon|null $locked_until
 */
class UserTwoFactor extends Model
{
    public const TYPE_CLIENT = 'client';

    public const TYPE_ADMIN = 'admin';

    /** 连续验证失败多少次进入锁定 */
    public const MAX_FAILED_ATTEMPTS = 5;

    /** 锁定时长（分钟） */
    public const LOCK_MINUTES = 5;

    /** 恢复码数量 */
    public const RECOVERY_CODE_COUNT = 10;

    protected $fillable = [
        'user_type',
        'user_id',
        'secret_cipher',
        'enabled_at',
        'last_used_at',
        'failed_attempts',
        'locked_until',
    ];

    // 密钥密文不进 JSON：任何一次误 var_dump / 接口回显都不该带出可用的 TOTP 种子
    protected $hidden = ['secret_cipher'];

    protected function casts(): array
    {
        return [
            'secret_cipher' => LegacyEncrypted::class,
            'enabled_at' => 'datetime',
            'last_used_at' => 'datetime',
            'locked_until' => 'datetime',
            'failed_attempts' => 'integer',
        ];
    }

    /**
     * @param  Builder<UserTwoFactor>  $query
     * @return Builder<UserTwoFactor>
     */
    public function scopeForIdentity(Builder $query, string $userType, int $userId): Builder
    {
        return $query->where('user_type', $userType)->where('user_id', $userId);
    }

    /**
     * @return HasMany<UserTwoFactorRecoveryCode, $this>
     */
    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(UserTwoFactorRecoveryCode::class, 'user_id', 'user_id')
            ->where('user_type', $this->user_type);
    }

    public function isEnabled(): bool
    {
        return $this->enabled_at !== null;
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
