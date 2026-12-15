<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 开票申请与账单的关联项。
 *
 * @property int $id
 * @property int $application_id
 * @property int $invoice_id
 * @property string $amount
 */
class InvoiceApplicationItem extends Model
{
    protected $fillable = [
        'application_id',
        'invoice_id',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'application_id' => 'integer',
            'invoice_id' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<InvoiceApplication, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(InvoiceApplication::class, 'application_id');
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }
}
