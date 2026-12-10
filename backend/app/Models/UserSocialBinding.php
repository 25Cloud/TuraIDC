<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 第三方登录绑定关系。
 *
 * 一行代表「某个本地账号在某渠道上绑了一个第三方身份」。
 * 登录判定只认这张表：绝不凭 social_uid 直接登入既有账号。
 */
class UserSocialBinding extends Model
{
    protected $table = 'user_social_bindings';

    protected $fillable = [
        'user_id', 'provider', 'channel', 'social_uid',
        'nickname', 'avatar', 'gender', 'location',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
