<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 支付渠道对账批次。
 *
 * 一批 = 一次导入的渠道结算单 + 与本地 payments 的比对结果。
 */
class PaymentReconciliation extends Model
{
    protected $fillable = [
        'gateway_key',
        'period_start',
        'period_end',
        'source',
        'file_name',
        'file_sha256',
        'format',
        'channel_rows',
        'local_rows',
        'matched_rows',
        'amount_mismatch_rows',
        'channel_only_rows',
        'local_only_rows',
        'channel_total_amount',
        'local_total_amount',
        'diff_total_amount',
        'status',
        'operator',
        'trace_id',
        'remark',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'channel_rows' => 'integer',
            'local_rows' => 'integer',
            'matched_rows' => 'integer',
            'amount_mismatch_rows' => 'integer',
            'channel_only_rows' => 'integer',
            'local_only_rows' => 'integer',
            'channel_total_amount' => 'decimal:2',
            'local_total_amount' => 'decimal:2',
            'diff_total_amount' => 'decimal:2',
        ];
    }

    /** @return HasMany<PaymentReconciliationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PaymentReconciliationItem::class, 'reconciliation_id');
    }

    /** 差异总数：三类之和 */
    public function mismatchCount(): int
    {
        return $this->amount_mismatch_rows + $this->channel_only_rows + $this->local_only_rows;
    }

    /** 匹配率（按渠道行数算；账单单边行也算未匹配） */
    public function matchRate(): float
    {
        if ($this->channel_rows <= 0) {
            return 0.0;
        }

        return round($this->matched_rows / $this->channel_rows * 100, 2);
    }
}
