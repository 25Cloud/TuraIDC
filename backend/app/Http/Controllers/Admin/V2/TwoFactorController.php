<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\TwoFactor\DisableRequest;
use App\Http\Requests\Client\V2\TwoFactor\EnableRequest;
use App\Http\Requests\Client\V2\TwoFactor\RegenerateRecoveryCodesRequest;
use App\Http\Requests\Client\V2\TwoFactor\VerifyLoginRequest;
use App\Http\Resources\Admin\V2\AdminAuthSessionResource;
use App\Models\AdminUser;
use App\Models\UserTwoFactor;
use App\Services\Auth\AuthService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\System\OperationLogService;
use App\Support\OptionalFeature;
use Illuminate\Http\Request;

/**
 * 管理端两步验证接口。
 *
 * 与 Client\V2\TwoFactorController 同构（验证逻辑全在 TwoFactorService），
 * 额外提供超管重置通道：管理员手机丢失且恢复码也用完时，由持 staff.manage
 * 权限的人重置，并强制写审计日志。
 *
 * 表单校验复用客户端那套 Request：字段与规则完全一致，
 * 抄两份只会带来「改了一边忘另一边」的漂移。
 */
class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TwoFactorService $twoFactorService,
        private readonly AuthService $authService,
        private readonly OperationLogService $operationLogService,
    ) {}

    public function status(Request $request)
    {
        return $this->success(
            $this->twoFactorService->statusFor(
                UserTwoFactor::TYPE_ADMIN,
                (int) $request->user()->id,
            )
        );
    }

    public function setup(Request $request)
    {
        $adminId = (int) $request->user()->id;

        $result = $this->twoFactorService->setup(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: $adminId,
            accountName: $this->twoFactorService->accountNameFor(UserTwoFactor::TYPE_ADMIN, $adminId),
            issuer: $this->twoFactorService->issuerName(),
            ip: (string) $request->ip(),
        );

        return $this->success($result, '请用验证器 App 扫描二维码');
    }

    public function enable(EnableRequest $request)
    {
        $data = $request->validated();

        $this->twoFactorService->enable(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: (int) $request->user()->id,
            setupToken: (string) $data['setup_token'],
            code: (string) $data['code'],
            ip: (string) $request->ip(),
        );

        return $this->success(null, '两步验证已开启');
    }

    public function disable(DisableRequest $request)
    {
        $this->twoFactorService->disable(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: (int) $request->user()->id,
            password: (string) $request->validated()['password'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
        );

        // 关闭会吊销该管理员全部 token（含调用本接口的会话），提示里必须说清要重新登录
        return $this->success(null, '两步验证已关闭，请重新登录');
    }

    public function regenerate(RegenerateRecoveryCodesRequest $request)
    {
        $codes = $this->twoFactorService->regenerateRecoveryCodes(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: (int) $request->user()->id,
            password: (string) $request->validated()['password'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
        );

        return $this->success(['recovery_codes' => $codes], '恢复码已重新生成');
    }

    public function verifyLogin(VerifyLoginRequest $request)
    {
        $result = $this->authService->verifyTwoFactorLogin(
            userType: UserTwoFactor::TYPE_ADMIN,
            challengeToken: (string) $request->validated()['challenge_token'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
            userAgent: $request->userAgent(),
        );

        // 与 /login 成功时同构：管理端前端只认 token + admin（+ features）
        return $this->success([
            ...AdminAuthSessionResource::make($result)->resolve(),
            'features' => OptionalFeature::map(),
        ], '登录成功');
    }

    /**
     * 超管重置指定管理员的两步验证（权限 staff.manage）。
     *
     * 重置后立刻吊销该管理员的全部 token：否则「被盗号 → 管理员重置 2FA」
     * 这条处置链只挡住新登录，已经签发的会话仍然有效，等于没处置。
     * 审计必须落库：这是「绕过第二因素」的通道，事后必须能查到是谁、对谁、什么时候做的。
     */
    public function resetStaff(Request $request, AdminUser $staff)
    {
        $operator = $request->user();
        $staffId = (int) $staff->id;

        $this->twoFactorService->resetFor(UserTwoFactor::TYPE_ADMIN, $staffId);
        $this->twoFactorService->revokeTokens(UserTwoFactor::TYPE_ADMIN, $staffId);

        $this->operationLogService->write(
            userId: (int) $operator->id,
            userType: 'admin',
            action: 'admin.staff.two_factor.reset',
            module: 'auth',
            targetId: $staffId,
            detail: [
                'staff_id' => $staffId,
                'staff_username' => (string) $staff->username,
                // 与代登录一致：显式标注这次处置跳过了 2FA 校验，便于事后审计对账
                'two_factor_skipped' => true,
                'tokens_revoked' => true,
            ],
            ipAddress: (string) $request->ip(),
        );

        return $this->success(null, '已重置该管理员的两步验证，其登录状态已全部失效');
    }
}
