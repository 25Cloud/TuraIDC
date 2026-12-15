<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Ticket extends Model
{
    protected $fillable = [
        'user_id', 'department', 'subject', 'priority',
        'status', 'service_id', 'assignee_id', 'close_reason',
        'satisfaction_rating', 'satisfaction_comment', 'rated_at', 'rating_invited_at',
    ];

    protected function casts(): array
    {
        return [
            'satisfaction_rating' => 'integer',
            'rated_at' => 'datetime',
            'rating_invited_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function replies(): HasMany
    {
        return $this->hasMany(TicketReply::class);
    }

    /**
     * @return BelongsTo<AdminUser, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'assignee_id');
    }

    public function upstreamBinding(): HasOne
    {
        return $this->hasOne(TicketUpstreamBinding::class);
    }

    public function upstreamDeliveryLogs(): HasMany
    {
        return $this->hasMany(TicketUpstreamDeliveryLog::class);
    }

    public function scopeOpen($query)
    {
        return $query->whereIn('status', [0, 1, 2]);
    }
}
