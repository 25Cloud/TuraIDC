<?php

namespace App\Models;

use App\Models\Concerns\EnsuresTraceId;
use App\Models\Concerns\NormalizesTraceId;
use App\Support\UserBalanceCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AccountTransaction extends Model
{
    use EnsuresTraceId, NormalizesTraceId;

    protected $fillable = [
        'user_id',
        'account_type',
        'event_type',
        'change_amount',
        'currency',
        'balance_after',
        'source_type',
        'source_id',
        'origin_type',
        'origin_id',
        'remark',
        'operator',
        'trace_id',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'change_amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'source_id' => 'integer',
            'origin_id' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function rechargeRecord(): HasOne
    {
        return $this->hasOne(RechargeRecord::class);
    }

    protected static function booted(): void
    {
        // 资金流水是账本，不允许改金额或删除。
        //
        // 此前这里没有任何写入保护，行可以被 update / delete —— 一旦发生，
        // 账本就无法自证未被改动，审计时第一个问题就答不上来。
        // 记错只能冲正（新增一笔反向流水），不能改历史。
        //
        // 注意：这只拦 Eloquent 层，query builder 的批量 update/delete 绕得过去。
        // 真正的保证来自 ReconcileAccountBalanceCommand 的账实校验与备份，
        // 这里是第一道也是最常被误触的一道。
        static::updating(function (self $transaction): void {
            throw new \LogicException(
                '资金流水不允许修改（account_transactions #'.$transaction->getKey().'）。'
                .'记错请新增一笔冲正流水，不要改历史记录。'
            );
        });

        static::deleting(function (self $transaction): void {
            throw new \LogicException(
                '资金流水不允许删除（account_transactions #'.$transaction->getKey().'）。'
                .'如需冲销请新增反向流水。'
            );
        });

        static::saved(function (self $transaction): void {
            UserBalanceCache::forget((int) $transaction->user_id);
        });

        static::deleted(function (self $transaction): void {
            UserBalanceCache::forget((int) $transaction->user_id);
        });
    }
}
