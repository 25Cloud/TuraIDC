<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * 合同实例。
 *
 * content 存渲染后的正文快照：模板后续被改或被删，已签合同的内容必须保持原样，
 * 否则签过的合同会"变"，法律上不可接受。
 *
 * @property int $id
 * @property string $contract_no
 * @property int $user_id
 * @property int|null $template_id
 * @property string $title
 * @property string $content
 * @property string $amount
 * @property string $currency
 * @property string $status
 * @property string $sign_method
 * @property string $signed_file_path
 * @property Carbon|null $signed_at
 * @property string $signed_by
 * @property int|null $admin_signed_by
 * @property Carbon|null $effective_at
 * @property Carbon|null $expires_at
 * @property string $remark
 * @property string $void_reason
 * @property Carbon|null $voided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Contract extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SIGNED = 'signed';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUS_VOIDED = 'voided';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_DRAFT => '草稿',
        self::STATUS_PENDING => '待签署',
        self::STATUS_SIGNED => '已签署',
        self::STATUS_ARCHIVED => '已归档',
        self::STATUS_VOIDED => '已作废',
    ];

    public const SIGN_OFFLINE = 'offline';

    public const SIGN_ONLINE = 'online';

    /**
     * @var array<string, string>
     */
    public const SIGN_METHOD_LABELS = [
        self::SIGN_OFFLINE => '线下盖章',
        self::SIGN_ONLINE => '线上确认',
    ];

    protected $fillable = [
        'contract_no',
        'user_id',
        'template_id',
        'title',
        'content',
        'amount',
        'currency',
        'status',
        'sign_method',
        'signed_file_path',
        'signed_at',
        'signed_by',
        'admin_signed_by',
        'effective_at',
        'expires_at',
        'remark',
        'void_reason',
        'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'template_id' => 'integer',
            'amount' => 'decimal:2',
            'admin_signed_by' => 'integer',
            'signed_at' => 'datetime',
            'effective_at' => 'datetime',
            'expires_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ContractTemplate::class, 'template_id');
    }

    /**
     * 生成合同编号。前缀 CT 与账单（INV/IV）区分开。
     */
    public static function generateContractNo(): string
    {
        return 'CT'.now()->format('YmdHis').str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[(string) $this->status] ?? (string) $this->status;
    }

    public function signMethodLabel(): string
    {
        return self::SIGN_METHOD_LABELS[(string) $this->sign_method] ?? (string) $this->sign_method;
    }

    public function isSigned(): bool
    {
        return in_array((string) $this->status, [self::STATUS_SIGNED, self::STATUS_ARCHIVED], true);
    }

    /**
     * 状态机：只允许这些流转。
     */
    public function canTransitionTo(string $target): bool
    {
        $current = (string) $this->status;

        return match ($current) {
            self::STATUS_DRAFT => in_array($target, [self::STATUS_PENDING, self::STATUS_VOIDED], true),
            self::STATUS_PENDING => in_array($target, [self::STATUS_SIGNED, self::STATUS_DRAFT, self::STATUS_VOIDED], true),
            self::STATUS_SIGNED => in_array($target, [self::STATUS_ARCHIVED, self::STATUS_VOIDED], true),
            self::STATUS_ARCHIVED => $target === self::STATUS_VOIDED,
            // 已作废是终态
            default => false,
        };
    }
}
