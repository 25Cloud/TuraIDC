<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 币种定义。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $symbol
 * @property int $decimals
 * @property bool $is_base
 * @property bool $enabled
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Currency extends Model
{
    /** 默认本位币 */
    public const DEFAULT_BASE = 'CNY';

    protected $fillable = [
        'code',
        'name',
        'symbol',
        'decimals',
        'is_base',
        'enabled',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'decimals' => 'integer',
            'is_base' => 'boolean',
            'enabled' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * 金额格式化到该币种的小数位。
     *
     * JPY 这类 0 位小数的币种，直接按 2 位展示会多出 `.00`，
     * 且结算时会产生不存在的「分」。
     */
    public function formatAmount(mixed $value): string
    {
        $decimals = max(0, min((int) $this->decimals, 4));

        return number_format((float) $value, $decimals, '.', '');
    }
}
