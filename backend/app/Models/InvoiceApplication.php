<?php

namespace App\Models;

use App\Constants\InvoiceApplicationStatus;
use App\Constants\InvoiceKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 开票申请单。
 *
 * 注意与 Invoice 的区别：**Invoice 是账单，本模型是开票申请**。
 * 账单记录应收/实付，本模型记录「用户要求把这些账单开成一张票」。
 *
 * @property int $id
 * @property string $application_no
 * @property int $user_id
 * @property int|null $invoice_title_id
 * @property array<string, mixed> $title_snapshot
 * @property string $invoice_kind
 * @property string $amount
 * @property string $currency
 * @property array<int, int> $invoice_ids
 * @property string $status
 * @property string $reject_reason
 * @property string $express_company
 * @property string $express_no
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $issued_at
 * @property string $remark
 * @property string $trace_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class InvoiceApplication extends Model
{
    protected $fillable = [
        'application_no',
        'user_id',
        'invoice_title_id',
        'title_snapshot',
        'invoice_kind',
        'amount',
        'currency',
        'invoice_ids',
        'status',
        'reject_reason',
        'express_company',
        'express_no',
        'reviewed_by',
        'reviewed_at',
        'issued_at',
        'remark',
        'trace_id',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'invoice_title_id' => 'integer',
            'title_snapshot' => 'array',
            'invoice_ids' => 'array',
            'amount' => 'decimal:2',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
            'issued_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<InvoiceApplicationItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceApplicationItem::class, 'application_id');
    }

    /**
     * @return HasMany<TaxInvoice, $this>
     */
    public function taxInvoices(): HasMany
    {
        return $this->hasMany(TaxInvoice::class, 'application_id');
    }

    /**
     * 生成申请单号。
     *
     * 前缀 IV 与账单号（OrderInvoiceNoGenerator 生成的）区分开：
     * 客服与财务看到单号前缀就能判断这是开票申请还是账单，避免在工单里互相问错。
     */
    public static function generateApplicationNo(): string
    {
        return 'IV'.now()->format('YmdHis').str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
    }

    public function statusLabel(): string
    {
        return InvoiceApplicationStatus::label((string) $this->status);
    }

    public function kindLabel(): string
    {
        return InvoiceKind::label((string) $this->invoice_kind);
    }
}
