<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceUpstreamDeletionEvidence extends Model
{
    protected $table = 'service_upstream_deletion_evidence';

    protected $fillable = [
        'service_id',
        'service_upstream_binding_id',
        'provider_key',
        'supplier_id',
        'upstream_host_id',
        'upstream_status',
        'source',
        'confirmed_at',
        'invalidated_at',
        'invalidated_reason',
        'trace_id',
    ];

    protected function casts(): array
    {
        return [
            'service_id' => 'integer',
            'service_upstream_binding_id' => 'integer',
            'supplier_id' => 'integer',
            'confirmed_at' => 'datetime',
            'invalidated_at' => 'datetime',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function binding(): BelongsTo
    {
        return $this->belongsTo(ServiceUpstreamBinding::class, 'service_upstream_binding_id');
    }
}
