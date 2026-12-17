<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 信用额度流水。
 *
 * 已用额度 = SUM(amount)，消费为正、还款为负。
 * 不单独存 credit_used 字段：流水可对账、可审计，字段式写法一旦漏更新就永久错账。
 *
 * @property int $id
 * @property int $user_id
 * @property string $type
 * @property string $amount
 * @property string $used_after
 * @property int|null $invoice_id
 * @property string $remark
 * @property string $trace_id
 * @property string $operator
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CreditRecord extends Model
{
    public const TYPE_CONSUME = 'consume';

    public const TYPE_REPAY = 'repay';

    public const TYPE_ADJUST = 'adjust';

    /**
     * @var array<string, string>
     */
    public const TYPE_LABELS = [
        self::TYPE_CONSUME => '信用消费',
        self::TYPE_REPAY => '还款',
        self::TYPE_ADJUST => '额度调整',
    ];

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'used_after',
        'invoice_id',
        'remark',
        'trace_id',
        'operator',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'amount' => 'decimal:2',
            'used_after' => 'decimal:2',
            'invoice_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[(string) $this->type] ?? (string) $this->type;
    }
}
