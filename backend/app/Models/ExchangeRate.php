<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 汇率记录。
 *
 * 只新增不覆盖：账单锁汇依赖历史汇率回溯，
 * 覆盖旧记录会让历史账单的换算依据消失。
 *
 * @property int $id
 * @property string $base_code
 * @property string $quote_code
 * @property string $rate
 * @property string $source
 * @property Carbon|null $effective_at
 * @property Carbon|null $fetched_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ExchangeRate extends Model
{
    public const SOURCE_API = 'api';

    public const SOURCE_MANUAL = 'manual';

    /**
     * @var array<string, string>
     */
    public const SOURCE_LABELS = [
        self::SOURCE_API => '接口拉取',
        self::SOURCE_MANUAL => '手工录入',
    ];

    protected $fillable = [
        'base_code',
        'quote_code',
        'rate',
        'source',
        'effective_at',
        'fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:6',
            'effective_at' => 'datetime',
            'fetched_at' => 'datetime',
        ];
    }

    public function sourceLabel(): string
    {
        return self::SOURCE_LABELS[(string) $this->source] ?? (string) $this->source;
    }
}
