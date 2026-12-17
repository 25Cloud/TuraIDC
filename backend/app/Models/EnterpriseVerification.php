<?php

namespace App\Models;

use App\Casts\LegacyEncrypted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 企业实名认证。
 *
 * @property int $id
 * @property int $user_id
 * @property string $company_name
 * @property string $credit_code
 * @property string $legal_person
 * @property string $legal_person_id_cipher
 * @property string $contact_name
 * @property string $contact_phone
 * @property string $license_path
 * @property string $status
 * @property string $reject_reason
 * @property string $provider_key
 * @property array<string, mixed>|null $provider_response
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $verified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EnterpriseVerification extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_PENDING => '待审核',
        self::STATUS_APPROVED => '已通过',
        self::STATUS_REJECTED => '已驳回',
    ];

    protected $fillable = [
        'user_id',
        'company_name',
        'credit_code',
        'legal_person',
        'legal_person_id_cipher',
        'contact_name',
        'contact_phone',
        'license_path',
        'status',
        'reject_reason',
        'provider_key',
        'provider_response',
        'reviewed_by',
        'reviewed_at',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'legal_person_id_cipher' => LegacyEncrypted::class,
            'provider_response' => 'array',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[(string) $this->status] ?? (string) $this->status;
    }

    public function isApproved(): bool
    {
        return (string) $this->status === self::STATUS_APPROVED;
    }
}
