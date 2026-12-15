<?php

namespace App\Models;

use App\Constants\InvoiceKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * 发票抬头。
 *
 * @property int $id
 * @property int $user_id
 * @property string $title_type
 * @property string $company_name
 * @property string $tax_no
 * @property string $bank_name
 * @property string $bank_account
 * @property string $registered_address
 * @property string $registered_phone
 * @property string $receiver_email
 * @property bool $is_default
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class InvoiceTitle extends Model
{
    use SoftDeletes;

    public const TYPE_PERSONAL = 'personal';

    public const TYPE_COMPANY = 'company';

    protected $fillable = [
        'user_id',
        'title_type',
        'company_name',
        'tax_no',
        'bank_name',
        'bank_account',
        'registered_address',
        'registered_phone',
        'receiver_email',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'is_default' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isCompany(): bool
    {
        return (string) $this->title_type === self::TYPE_COMPANY;
    }

    /**
     * 抬头转快照，写入开票申请。
     *
     * 存全量字段而不是只存 ID：抬头后续被改/删，已提交申请的开票依据不能变，
     * 否则财务拿到的票面信息与申请时填的对不上。
     *
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'title_type' => (string) $this->title_type,
            'company_name' => (string) $this->company_name,
            'tax_no' => (string) $this->tax_no,
            'bank_name' => (string) $this->bank_name,
            'bank_account' => (string) $this->bank_account,
            'registered_address' => (string) $this->registered_address,
            'registered_phone' => (string) $this->registered_phone,
            'receiver_email' => (string) $this->receiver_email,
        ];
    }

    /**
     * 校验抬头是否满足指定票种要求。
     *
     * 返回缺失字段的中文名列表，空数组表示通过。
     * 用「返回缺失项」而不是抛异常：调用方要把缺失项拼成用户可读提示。
     *
     * @return array<int, string>
     */
    public function missingFieldsFor(string $invoiceKind): array
    {
        $missing = [];

        if (trim((string) $this->company_name) === '') {
            $missing[] = '单位名称';
        }

        if ($this->isCompany() && trim((string) $this->tax_no) === '') {
            $missing[] = '纳税人识别号';
        }

        if (InvoiceKind::requiresFullTitle($invoiceKind)) {
            if (trim((string) $this->bank_name) === '') {
                $missing[] = '开户银行';
            }
            if (trim((string) $this->bank_account) === '') {
                $missing[] = '银行账号';
            }
            if (trim((string) $this->registered_address) === '') {
                $missing[] = '注册地址';
            }
            if (trim((string) $this->registered_phone) === '') {
                $missing[] = '注册电话';
            }
        }

        // 电子票必须有收件邮箱，否则票开出来无处投递
        if ($invoiceKind === InvoiceKind::ELECTRONIC && trim((string) $this->receiver_email) === '') {
            $missing[] = '接收邮箱';
        }

        return $missing;
    }
}
