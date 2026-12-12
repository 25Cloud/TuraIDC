<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 客户组：面向普通客户（无代理组用户）与未登录访客的折扣层级。
 *
 * 与代理组的差别只有一个：客户组有 is_default 标记。默认客户组兜底覆盖
 * 「未指派客户组的用户」和「未登录访客」，这就是「访客也能看到折扣价」的实现基础。
 */
class CustomerGroup extends Model
{
    protected $fillable = [
        'name', 'code', 'default_discount_rate', 'is_default', 'status', 'sort_order', 'remark',
    ];

    protected function casts(): array
    {
        return [
            'default_discount_rate' => 'float',
            'is_default' => 'boolean',
            'status' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /** @return HasMany<CustomerGroupDiscount, $this> */
    public function discounts(): HasMany
    {
        return $this->hasMany(CustomerGroupDiscount::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('status', 1);
    }
}
