<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 两步验证恢复码。
 *
 * 只保存 bcrypt 哈希；验证时逐条 Hash::check 匹配，
 * 命中后用 used_at 的 CAS 更新保证「一次性」。
 */
class UserTwoFactorRecoveryCode extends Model
{
    protected $table = 'user_two_factor_recovery_codes';

    /**
     * 恢复码写入后只会被置 used_at，没有 updated_at 语义；
     * 关掉自动时间戳，避免 Eloquent 在 update() 时追加不存在的列。
     */
    public $timestamps = false;

    protected $fillable = [
        'user_type',
        'user_id',
        'code_hash',
        'used_at',
        'created_at',
    ];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<UserTwoFactorRecoveryCode>  $query
     * @return Builder<UserTwoFactorRecoveryCode>
     */
    public function scopeForIdentity(Builder $query, string $userType, int $userId): Builder
    {
        return $query->where('user_type', $userType)->where('user_id', $userId);
    }

    /**
     * @param  Builder<UserTwoFactorRecoveryCode>  $query
     * @return Builder<UserTwoFactorRecoveryCode>
     */
    public function scopeUnused(Builder $query): Builder
    {
        return $query->whereNull('used_at');
    }
}
