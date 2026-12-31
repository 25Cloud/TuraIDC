<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceRefundHold extends Model
{
    public const ACTIVE_FLAG = 1;

    protected $table = 'service_refund_holds';

    protected $fillable = [
        'service_id',
        'user_id',
        'order_id',
        'invoice_id',
        'reason',
        'trace_id',
        'created_by',
        'active_flag',
        'released_at',
        'release_reason',
    ];

    protected function casts(): array
    {
        return [
            'service_id' => 'integer',
            'user_id' => 'integer',
            'order_id' => 'integer',
            'invoice_id' => 'integer',
            'active_flag' => 'integer',
            'released_at' => 'datetime',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }
}
