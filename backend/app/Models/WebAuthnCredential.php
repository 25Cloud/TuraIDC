<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Passkey（WebAuthn）凭证。
 *
 * user_type + user_id 与 UserTwoFactor 同口径：一个身份可挂多条凭证
 * （手机 / 笔记本 / 安全密钥），每条对应一台认证器。
 *
 * @property string $user_type
 * @property int $user_id
 * @property string $credential_id
 * @property string $credential_hash
 * @property string $public_key
 * @property int $sign_count
 * @property string|null $aaguid
 * @property string $label
 * @property array<int, string>|null $transports
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 */
class WebAuthnCredential extends Model
{
    // 显式表名：Laravel 的复数化会把 WebAuthnCredential 拼成 web_authn_credentials，
    // 与迁移建表名 webauthn_credentials 不一致
    protected $table = 'webauthn_credentials';

    protected $fillable = [
        'user_type',
        'user_id',
        'credential_id',
        'credential_hash',
        'public_key',
        'sign_count',
        'aaguid',
        'label',
        'transports',
        'last_used_at',
    ];

    // 公钥与凭证 ID 不进 JSON 回显：接口只要列表元数据
    protected $hidden = ['public_key', 'credential_id', 'credential_hash'];

    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'transports' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<WebAuthnCredential>  $query
     * @return Builder<WebAuthnCredential>
     */
    public function scopeForIdentity(Builder $query, string $userType, int $userId): Builder
    {
        return $query->where('user_type', $userType)->where('user_id', $userId);
    }
}
