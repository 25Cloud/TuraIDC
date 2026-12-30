<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 下游（魔方财务）绑定：上游开通/状态变更后回推下游回调地址。
 *
 * @property array<string, mixed>|null $payload
 */
class ZjmfUpstreamBinding extends Model
{
    protected $fillable = [
        'user_id', 'invoice_id', 'service_id',
        'downstream_url', 'downstream_token', 'downstream_id',
        'domain', 'payload',
    ];

    protected function casts(): array
    {
        return [
            'downstream_id' => 'integer',
            'payload' => 'array',
        ];
    }

    /** 财务选择 V10 的原生供应商订单（区别于旧基址上 V10 作为下游的 v10 绑定）。 */
    public function isFinanceUsingV10(): bool
    {
        return ($this->payload['downstream_system_type'] ?? null) === 'finance'
            && ($this->payload['upstream_protocol'] ?? null) === 'v10';
    }

    public function isFinanceLocal(): bool
    {
        return ($this->payload['downstream_system_type'] ?? null) === 'finance'
            && ($this->payload['upstream_protocol'] ?? null) === 'local';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
