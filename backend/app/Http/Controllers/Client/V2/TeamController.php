<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\Team\AcceptInviteRequest;
use App\Http\Requests\Client\V2\Team\InviteMemberRequest;
use App\Http\Requests\Client\V2\Team\UpdateMemberRequest;
use App\Services\User\TeamMemberService;
use App\Services\User\TeamScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 子账户（团队协作）。
 *
 * 两条视角：
 * - 主账号：管理成员（邀请/改角色/移除）；
 * - 成员：查看自己加入了哪些主账号、接受邀请。
 */
class TeamController extends Controller
{
    public function __construct(
        private readonly TeamMemberService $service,
        private readonly TeamScopeService $scope,
    ) {}

    /**
     * 我管理的成员列表（主账号视角）。
     */
    public function members(Request $request): JsonResponse
    {
        return $this->success([
            'list' => $this->service->membersFor($request->user()),
        ]);
    }

    /**
     * 我作为成员加入的主账号列表（成员视角）。
     */
    public function owners(Request $request): JsonResponse
    {
        return $this->success([
            'list' => $this->scope->ownersFor($request->user()),
        ]);
    }

    /**
     * 邀请成员。
     *
     * 返回的 invite_token 只在此处出现一次，前端需提示用户复制发给对方。
     */
    public function invite(InviteMemberRequest $request): JsonResponse
    {
        $result = $this->service->invite(
            $request->user(),
            (string) $request->validated()['email'],
            (string) ($request->validated()['role'] ?? 'viewer')
        );

        return $this->success([
            'id' => (int) $result['member']->id,
            'invite_token' => $result['invite_token'],
            'expires_at' => optional($result['member']->expires_at)->format('Y-m-d H:i:s'),
        ], '邀请已发出，请把邀请码发给对方');
    }

    /**
     * 接受邀请。
     */
    public function accept(AcceptInviteRequest $request): JsonResponse
    {
        $record = $this->service->accept(
            $request->user(),
            (string) $request->validated()['token']
        );

        return $this->success([
            'owner_user_id' => (int) $record->owner_user_id,
            'role' => (string) $record->role,
            'role_label' => $record->roleLabel(),
        ], '已加入团队');
    }

    /**
     * 修改成员角色。
     */
    public function update(UpdateMemberRequest $request, int $member): JsonResponse
    {
        $record = $this->service->updateRole(
            $request->user(),
            $member,
            (string) $request->validated()['role']
        );

        return $this->success([
            'role' => (string) $record->role,
            'role_label' => $record->roleLabel(),
        ], '角色已更新');
    }

    /**
     * 移除成员。
     */
    public function destroy(Request $request, int $member): JsonResponse
    {
        $this->service->remove($request->user(), $member);

        return $this->success(null, '成员已移除');
    }
}
