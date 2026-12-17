<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 站内信群发批次。
 *
 * @property int $id
 * @property string $title
 * @property string $content
 * @property array<string, mixed>|null $filters
 * @property array<int, int>|null $target_user_ids
 * @property int $target_count
 * @property int $sent_count
 * @property int $failed_count
 * @property string $status
 * @property bool $marketing
 * @property int|null $created_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string $error_message
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class BroadcastBatch extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SENDING = 'sending';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_PENDING => '待发送',
        self::STATUS_SENDING => '发送中',
        self::STATUS_DONE => '已完成',
        self::STATUS_FAILED => '失败',
    ];

    protected $fillable = [
        'title',
        'content',
        'filters',
        'target_user_ids',
        'target_count',
        'sent_count',
        'failed_count',
        'status',
        'marketing',
        'created_by',
        'started_at',
        'finished_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'target_user_ids' => 'array',
            'target_count' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'marketing' => 'boolean',
            'created_by' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[(string) $this->status] ?? (string) $this->status;
    }
}
