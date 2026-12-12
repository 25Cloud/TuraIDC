<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerGroupDiscount extends Model
{
    protected $fillable = [
        'customer_group_id', 'product_discount_group_id', 'discount_rate',
    ];

    protected function casts(): array
    {
        return [
            'customer_group_id' => 'integer',
            'product_discount_group_id' => 'integer',
            'discount_rate' => 'decimal:2',
        ];
    }

    public function customerGroup(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class);
    }

    public function productDiscountGroup(): BelongsTo
    {
        return $this->belongsTo(ProductDiscountGroup::class);
    }
}
