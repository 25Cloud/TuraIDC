<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * 团队可见范围。
 *
 * 解决一个具体问题：现有所有客户端查询都是 `where('user_id', $userId)`，
 * 子账户登录后只能看到自己名下（空）的资源，看不到主账号的服务与账单。
 *
 * 本服务提供「可见用户 ID 集合」，把单值条件改成 `whereIn`。
 *
 * 三条安全约束：
 *
 * 1. **写操作不在此列**。下单、支付、退款、改配置一律要求「资源归属者本人」，
 *    不能因为加入团队就让成员能动主账号的钱。见 assertCanOperate()。
 *
 * 2. **只认 active 状态**。pending（未接受邀请）与 disabled（已停用）的成员
 *    不获得任何可见范围，避免「邀请即授权」。
 *
 * 3. **缓存 60 秒但主动失效**。团队成员变动频繁度低，缓存能省掉每个列表查询
 *    的一次 JOIN；但接受/移除/停用时必须立即清缓存，否则被移除的成员还能看 60 秒。
 */
class TeamScopeService
{
    private const CACHE_TTL_SECONDS = 60;

    /**
     * 当前用户可见的用户 ID 集合（含自己）。
     *
     * @return array<int, int>
     */
    public function visibleUserIds(User $user): array
    {
        $cacheKey = 'team:visible:'.$user->id;

        /** @var array<int, int> $ids */
        $ids = Cache::remember(
            $cacheKey,
            now()->addSeconds(self::CACHE_TTL_SECONDS),
            function () use ($user): array {
                // 我作为 active 成员加入的主账号列表
                $ownerIds = TeamMember::query()
                    ->where('member_user_id', (int) $user->id)
                    ->where('status', TeamMember::STATUS_ACTIVE)
                    ->pluck('owner_user_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                return array_values(array_unique(array_merge([(int) $user->id], $ownerIds)));
            }
        );

        return $ids;
    }

    /**
     * 当前用户是否在「主账号视角」下操作（即作为子账户访问他人资源）。
     */
    public function isActingAsMember(User $user): bool
    {
        return count($this->visibleUserIds($user)) > 1;
    }

    /**
     * 我作为成员加入的主账号列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function ownersFor(User $user): array
    {
        return TeamMember::query()
            ->with(['owner:id,email,nickname,phone'])
            ->where('member_user_id', (int) $user->id)
            ->where('status', TeamMember::STATUS_ACTIVE)
            ->get()
            ->map(static function (TeamMember $member): array {
                $owner = $member->owner;

                return [
                    'owner_user_id' => (int) $member->owner_user_id,
                    'owner_nickname' => $owner instanceof User ? (string) $owner->nickname : '',
                    'owner_email' => $owner instanceof User ? (string) $owner->email : '',
                    'role' => (string) $member->role,
                    'role_label' => $member->roleLabel(),
                ];
            })
            ->all();
    }

    /**
     * 判断某个资源归属者是否对当前用户可见。
     *
     * 用于详情/操作接口的归属校验：列表用 whereIn 过滤，
     * 详情必须单独判断，否则构造一个别人的 ID 就能越权读到。
     */
    public function canAccessOwner(User $user, int $ownerUserId): bool
    {
        return in_array($ownerUserId, $this->visibleUserIds($user), true);
    }

    /**
     * 断言当前用户对该资源有某个操作权限。
     *
     * 这是子账户安全的核心闸门：
     * - 资源归属自己 → 全部放行（主账号对自己的资源有完整权限）；
     * - 资源归属主账号，自己是成员 → 按角色动作集判断；
     * - 写操作（order.create / payment.pay / refund.apply / service.operate）
     *   对成员一律拒绝，除非角色明确包含该动作。
     */
    public function assertCanOperate(User $user, int $ownerUserId, string $action): void
    {
        if ((int) $user->id === $ownerUserId) {
            return;
        }

        $membership = TeamMember::query()
            ->where('owner_user_id', $ownerUserId)
            ->where('member_user_id', (int) $user->id)
            ->where('status', TeamMember::STATUS_ACTIVE)
            ->first();

        if (! $membership instanceof TeamMember) {
            throw new \App\Exceptions\BusinessException('无权访问该资源');
        }

        if (! $membership->can($action)) {
            throw new \App\Exceptions\BusinessException('当前角色无权执行该操作');
        }
    }

    /**
     * 清某个用户的可见范围缓存。
     *
     * 成员关系变化时必须调用：接受邀请、移除成员、停用、改角色。
     * 不清的话被移除的人还能继续看到资源直到缓存过期。
     */
    public function forgetCache(int $userId): void
    {
        Cache::forget('team:visible:'.$userId);
    }

    /**
     * 清某个主账号下所有成员的缓存。
     */
    public function forgetCacheForOwner(int $ownerUserId): void
    {
        $memberIds = TeamMember::query()
            ->where('owner_user_id', $ownerUserId)
            ->pluck('member_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        foreach ($memberIds as $memberId) {
            $this->forgetCache($memberId);
        }

        $this->forgetCache($ownerUserId);
    }
}
