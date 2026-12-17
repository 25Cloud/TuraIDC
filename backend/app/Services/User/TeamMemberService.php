<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Exceptions\BusinessException;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 团队成员管理：邀请、接受、改角色、移除。
 *
 * 安全约束：
 * 1. **被邀请方必须已注册**。不支持影子账号——影子账号等于绕过实名与 2FA 造出一个新登录口。
 * 2. **邀请令牌只存哈希**。明文只在创建时返回一次，与 api_keys 的密钥纪律一致。
 * 3. **不能邀请自己、不能重复邀请**（含 pending）。
 * 4. **移除立即生效**。清 TeamScopeService 的可见范围缓存，否则被移除的人还能看 60 秒。
 */
class TeamMemberService
{
    /** 邀请有效期（天） */
    private const INVITE_EXPIRE_DAYS = 7;

    public function __construct(
        private readonly TeamScopeService $scope,
    ) {}

    /**
     * 邀请成员。
     *
     * @return array{member: TeamMember, invite_token: string}
     */
    public function invite(User $owner, string $email, string $role = TeamMember::ROLE_VIEWER): array
    {
        $email = strtolower(trim($email));
        throw_if($email === '', new BusinessException('请填写成员邮箱'));

        throw_if(
            ! array_key_exists($role, TeamMember::ROLE_LABELS),
            new BusinessException('角色不正确')
        );

        $member = User::query()->where('email', $email)->first();
        throw_if(
            $member === null,
            new BusinessException('该邮箱尚未注册，请让对方先注册账号')
        );

        throw_if(
            (int) $member->id === (int) $owner->id,
            new BusinessException('不能邀请自己')
        );

        return DB::transaction(function () use ($owner, $member, $role): array {
            $existing = TeamMember::query()
                ->where('owner_user_id', (int) $owner->id)
                ->where('member_user_id', (int) $member->id)
                ->lockForUpdate()
                ->first();

            throw_if(
                $existing instanceof TeamMember
                    && (string) $existing->status === TeamMember::STATUS_ACTIVE,
                new BusinessException('该用户已是团队成员')
            );

            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);

            $data = [
                'owner_user_id' => (int) $owner->id,
                'member_user_id' => (int) $member->id,
                'role' => $role,
                'status' => TeamMember::STATUS_PENDING,
                'invite_token_hash' => $hash,
                'invited_at' => now(),
                'accepted_at' => null,
                'expires_at' => now()->addDays(self::INVITE_EXPIRE_DAYS),
            ];

            // 复用原记录：unique(owner_user_id, member_user_id) 决定了同一对用户
            // 只能有一条记录。之前的邀请若已过期/被停用，重新邀请时更新而不是插新行。
            $record = $existing instanceof TeamMember
                ? tap($existing)->forceFill($data)
                : new TeamMember($data);

            $record->save();

            Log::info('[团队] 已发出成员邀请', [
                'owner_user_id' => (int) $owner->id,
                'member_user_id' => (int) $member->id,
                'role' => $role,
            ]);

            return ['member' => $record, 'invite_token' => $token];
        });
    }

    /**
     * 接受邀请。
     */
    public function accept(User $user, string $token): TeamMember
    {
        $token = trim($token);
        throw_if($token === '', new BusinessException('邀请令牌无效'));

        $hash = hash('sha256', $token);

        return DB::transaction(function () use ($user, $hash): TeamMember {
            $record = TeamMember::query()
                ->where('invite_token_hash', $hash)
                ->lockForUpdate()
                ->first();

            throw_if($record === null, new BusinessException('邀请不存在或已被使用'));

            // 只允许被邀请人自己接受：否则拿到链接的人都能加入
            throw_if(
                (int) $record->member_user_id !== (int) $user->id,
                new BusinessException('该邀请不属于当前账号')
            );

            throw_if(
                (string) $record->status === TeamMember::STATUS_ACTIVE,
                new BusinessException('邀请已接受，无需重复操作')
            );

            throw_if(
                $record->expires_at !== null && $record->expires_at->isPast(),
                new BusinessException('邀请已过期，请联系主账号重新邀请')
            );

            $record->forceFill([
                'status' => TeamMember::STATUS_ACTIVE,
                'accepted_at' => now(),
                // 接受后清掉令牌哈希：一次性使用，避免同一链接被反复利用
                'invite_token_hash' => '',
            ])->save();

            $this->scope->forgetCache((int) $user->id);

            Log::info('[团队] 成员已接受邀请', [
                'owner_user_id' => (int) $record->owner_user_id,
                'member_user_id' => (int) $user->id,
                'role' => (string) $record->role,
            ]);

            return $record;
        });
    }

    /**
     * 主账号查看成员列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function membersFor(User $owner): array
    {
        return TeamMember::query()
            ->with(['member:id,email,nickname,phone,status'])
            ->where('owner_user_id', (int) $owner->id)
            ->orderByDesc('id')
            ->get()
            ->map(static function (TeamMember $record): array {
                $member = $record->member;

                return [
                    'id' => (int) $record->id,
                    'member_user_id' => (int) $record->member_user_id,
                    'member_nickname' => $member instanceof User ? (string) $member->nickname : '',
                    'member_email' => $member instanceof User ? (string) $member->email : '',
                    'role' => (string) $record->role,
                    'role_label' => $record->roleLabel(),
                    'status' => (string) $record->status,
                    'status_label' => $record->statusLabel(),
                    'invited_at' => optional($record->invited_at)->format('Y-m-d H:i:s'),
                    'accepted_at' => optional($record->accepted_at)->format('Y-m-d H:i:s'),
                    'expires_at' => optional($record->expires_at)->format('Y-m-d H:i:s'),
                ];
            })
            ->all();
    }

    /**
     * 修改成员角色。
     */
    public function updateRole(User $owner, int $memberId, string $role): TeamMember
    {
        throw_if(
            ! array_key_exists($role, TeamMember::ROLE_LABELS),
            new BusinessException('角色不正确')
        );

        return DB::transaction(function () use ($owner, $memberId, $role): TeamMember {
            $record = $this->findOwned($owner, $memberId);

            $record->forceFill(['role' => $role])->save();

            $this->scope->forgetCache((int) $record->member_user_id);

            Log::info('[团队] 成员角色已变更', [
                'owner_user_id' => (int) $owner->id,
                'member_user_id' => (int) $record->member_user_id,
                'role' => $role,
            ]);

            return $record;
        });
    }

    /**
     * 移除成员。
     *
     * 直接删行而不是置 disabled：移除是明确的终止动作，
     * 保留记录会让 unique(owner, member) 挡住后续重新邀请。
     */
    public function remove(User $owner, int $memberId): void
    {
        DB::transaction(function () use ($owner, $memberId): void {
            $record = $this->findOwned($owner, $memberId);
            $memberUserId = (int) $record->member_user_id;

            $record->delete();

            // 立即清缓存：否则被移除的人还能看到主账号资源直到缓存过期
            $this->scope->forgetCache($memberUserId);

            Log::info('[团队] 成员已移除', [
                'owner_user_id' => (int) $owner->id,
                'member_user_id' => $memberUserId,
            ]);
        });
    }

    /**
     * 停用/启用成员（不删除，保留关系便于恢复）。
     */
    public function setStatus(User $owner, int $memberId, string $status): TeamMember
    {
        throw_if(
            ! array_key_exists($status, TeamMember::STATUS_LABELS),
            new BusinessException('状态不正确')
        );

        return DB::transaction(function () use ($owner, $memberId, $status): TeamMember {
            $record = $this->findOwned($owner, $memberId);

            $record->forceFill(['status' => $status])->save();

            $this->scope->forgetCache((int) $record->member_user_id);

            return $record;
        });
    }

    private function findOwned(User $owner, int $memberId): TeamMember
    {
        $record = TeamMember::query()
            ->where('owner_user_id', (int) $owner->id)
            ->find($memberId);

        throw_if($record === null, new BusinessException('团队成员不存在'));

        return $record;
    }
}
