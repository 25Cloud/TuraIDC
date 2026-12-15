<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 团队成员（子账户）。
 *
 * @property int $id
 * @property int $owner_user_id
 * @property int $member_user_id
 * @property string $role
 * @property array<string, mixed>|null $permissions
 * @property string $status
 * @property string $invite_token_hash
 * @property Carbon|null $invited_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TeamMember extends Model
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_OPERATOR = 'operator';

    public const ROLE_VIEWER = 'viewer';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    /**
     * @var array<string, string>
     */
    public const ROLE_LABELS = [
        self::ROLE_ADMIN => '管理员',
        self::ROLE_OPERATOR => '操作员',
        self::ROLE_VIEWER => '只读',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_PENDING => '待接受',
        self::STATUS_ACTIVE => '已激活',
        self::STATUS_DISABLED => '已停用',
    ];

    /**
     * 角色 → 可执行的动作集合。
     *
     * 用「动作」而不是「页面」来定义权限：页面会随前端改版变化，
     * 动作语义稳定。写操作（下单/支付/退款）**不在任何角色的默认集合里**，
     * 那是主账号独占的——子账户能操作钱等于把企业资金交给员工。
     *
     * @var array<string, array<int, string>>
     */
    public const ROLE_ACTIONS = [
        self::ROLE_ADMIN => [
            'service.view', 'invoice.view', 'ticket.view', 'ticket.reply',
            'service.operate', 'team.manage',
        ],
        self::ROLE_OPERATOR => [
            'service.view', 'invoice.view', 'ticket.view', 'ticket.reply', 'service.operate',
        ],
        self::ROLE_VIEWER => [
            'service.view', 'invoice.view', 'ticket.view',
        ],
    ];

    protected $fillable = [
        'owner_user_id',
        'member_user_id',
        'role',
        'permissions',
        'status',
        'invite_token_hash',
        'invited_at',
        'accepted_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'owner_user_id' => 'integer',
            'member_user_id' => 'integer',
            'permissions' => 'array',
            'invited_at' => 'datetime',
            'accepted_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }

    public function roleLabel(): string
    {
        return self::ROLE_LABELS[(string) $this->role] ?? (string) $this->role;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[(string) $this->status] ?? (string) $this->status;
    }

    /**
     * 该成员是否有权执行某动作。
     */
    public function can(string $action): bool
    {
        if ((string) $this->status !== self::STATUS_ACTIVE) {
            return false;
        }

        $allowed = self::ROLE_ACTIONS[(string) $this->role] ?? [];

        return in_array($action, $allowed, true);
    }
}
