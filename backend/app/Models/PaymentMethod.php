<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 支付方式展示目录（用户端「微信」「支付宝」的唯一真源）。
 *
 * `method_key` 是本行标识，同时就是传给上游的 `payment_type`；
 * 用户端展示名、图标、第二行说明全在这里配置，插件名不再出现在用户面前。
 *
 * 只影响展示：支付、回调、退款、验签都不读这张表。
 */
class PaymentMethod extends Model
{
    protected $fillable = [
        'method_key', 'display_name', 'icon', 'description', 'enabled', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
