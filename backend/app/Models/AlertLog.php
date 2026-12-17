<?php

namespace App\Models;

use App\Constants\AlertLevel;
use App\Constants\AlertScene;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 运维告警发送台账。
 *
 * 属性类型显式声明：静态分析读不到新增表结构时会把日期列推断成 string，
 * 导致对 Carbon 方法的调用被误报。
 *
 * @property int $id
 * @property string $scene
 * @property string $level
 * @property string $title
 * @property array<string, mixed>|null $context
 * @property string $channel
 * @property bool $success
 * @property string $error_message
 * @property string $group_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AlertLog extends Model
{
    protected $fillable = [
        'scene',
        'level',
        'title',
        'context',
        'channel',
        'success',
        'error_message',
        'group_key',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'success' => 'boolean',
        ];
    }

    public function sceneLabel(): string
    {
        return AlertScene::label((string) $this->scene);
    }

    public function levelLabel(): string
    {
        return AlertLevel::label((string) $this->level);
    }
}
