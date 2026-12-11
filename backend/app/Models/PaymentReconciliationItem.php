<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 支付渠道对账差异行。
 *
 * 只记录对不上的行，语义见 migration 注释与 ChannelReconciliationService。
 */
class PaymentReconciliationItem extends Model
{
    public const TYPE_AMOUNT_MISMATCH = 'amount_mismatch';

    public const TYPE_CHANNEL_ONLY = 'channel_only';

    public const TYPE_LOCAL_ONLY = 'local_only';

    /** 同一订单号在账单里出现多次：渠道导出重复，必须先查清再处理，不能静默取一条 */
    public const TYPE_DUPLICATE = 'duplicate';

    protected $fillable = [
        'reconciliation_id',
        'mismatch_type',
        'payment_no',
        'trade_no',
        'channel_amount',
        'local_amount',
        'diff_amount',
        'paid_at',
        'detail',
        'resolved_at',
        'resolved_by',
        'resolve_note',
    ];

    protected function casts(): array
    {
        return [
            'channel_amount' => 'decimal:2',
            'local_amount' => 'decimal:2',
            'diff_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PaymentReconciliation, $this> */
    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(PaymentReconciliation::class, 'reconciliation_id');
    }

    /** @return array<string, string> */
    public static function typeLabels(): array
    {
        return [
            self::TYPE_AMOUNT_MISMATCH => '金额不符',
            self::TYPE_CHANNEL_ONLY => '渠道单边（疑似掉单）',
            self::TYPE_LOCAL_ONLY => '我方单边（疑似虚记或已退款）',
            self::TYPE_DUPLICATE => '账单内重复',
        ];
    }

    public static function labelOf(string $type): string
    {
        return self::typeLabels()[$type] ?? $type;
    }

    public function scopeUnresolved(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    public function isResolved(): bool
    {
        return $this->resolved_at !== null;
    }
}
