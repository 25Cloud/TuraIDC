<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 已开具的税务发票实体。
 *
 * 与 InvoiceApplication 的区别：申请是「用户想要票」，本模型是「票已经开出来了」。
 * 作废不物理删除——发票一经开出就有税务编号，删记录会让账实不符。
 *
 * @property int $id
 * @property int $application_id
 * @property int $user_id
 * @property string $tax_invoice_no
 * @property string $invoice_code
 * @property string $amount
 * @property string $currency
 * @property string $file_path
 * @property string $status
 * @property Carbon|null $voided_at
 * @property string $void_reason
 * @property int|null $voided_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TaxInvoice extends Model
{
    public const STATUS_VALID = 'valid';

    public const STATUS_VOIDED = 'voided';

    public const STATUS_RED_FLUSHED = 'red_flushed';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_VALID => '有效',
        self::STATUS_VOIDED => '已作废',
        self::STATUS_RED_FLUSHED => '已红冲',
    ];

    protected $fillable = [
        'application_id',
        'user_id',
        'tax_invoice_no',
        'invoice_code',
        'amount',
        'currency',
        'file_path',
        'status',
        'voided_at',
        'void_reason',
        'voided_by',
    ];

    protected function casts(): array
    {
        return [
            'application_id' => 'integer',
            'user_id' => 'integer',
            'amount' => 'decimal:2',
            'voided_at' => 'datetime',
            'voided_by' => 'integer',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(InvoiceApplication::class, 'application_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[(string) $this->status] ?? (string) $this->status;
    }

    public function isVoided(): bool
    {
        return in_array((string) $this->status, [self::STATUS_VOIDED, self::STATUS_RED_FLUSHED], true);
    }
}
