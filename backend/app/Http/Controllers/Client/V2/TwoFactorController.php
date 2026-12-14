<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\TwoFactor\DisableRequest;
use App\Http\Requests\Client\V2\TwoFactor\EnableRequest;
use App\Http\Requests\Client\V2\TwoFactor\RegenerateRecoveryCodesRequest;
use App\Http\Requests\Client\V2\TwoFactor\VerifyLoginRequest;
use App\Models\UserTwoFactor;
use App\Services\Auth\AuthService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use Illuminate\Http\Request;

/**
 * 客户侧两步验证接口。
 *
 * 与 Admin\V2\TwoFactorController 同构：验证逻辑全在 TwoFactorService，
 * 控制器只负责「取当前身份 → 调服务 → 包响应」，不写任何校验分支。
 */
class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TwoFactorService $twoFactorService,
        private readonly AuthService $authService,
    ) {}

    /**
     * 当前账号的两步验证状态（不含密钥材料）。
     */
    public function status(Request $request)
    {
        return $this->success(
            $this->twoFactorService->statusFor(
                UserTwoFactor::TYPE_CLIENT,
                (int) $request->user()->id,
            )
        );
    }

    /**
     * 开始绑定：生成密钥与 10 个恢复码。
     *
     * 明文 secret 只在本次响应里出现，之后库里只有密文；响应不回显任何二次可取的密钥。
     */
    public function setup(Request $request)
    {
        $userId = (int) $request->user()->id;

        $result = $this->twoFactorService->setup(
            userType: UserTwoFactor::TYPE_CLIENT,
            userId: $userId,
            accountName: $this->twoFactorService->accountNameFor(UserTwoFactor::TYPE_CLIENT, $userId),
            issuer: $this->twoFactorService->issuerName(),
            ip: (string) $request->ip(),
        );

        return $this->success($result, '请用验证器 App 扫描二维码');
    }

    /**
     * 用 6 位验证码确认绑定。
     */
    public function enable(EnableRequest $request)
    {
        $data = $request->validated();

        $this->twoFactorService->enable(
            userType: UserTwoFactor::TYPE_CLIENT,
            userId: (int) $request->user()->id,
            setupToken: (string) $data['setup_token'],
            code: (string) $data['code'],
            ip: (string) $request->ip(),
        );

        return $this->success(null, '两步验证已开启');
    }

    /**
     * 关闭两步验证（密码 + 验证码/恢复码 step-up）。
     */
    public function disable(DisableRequest $request)
    {
        $this->twoFactorService->disable(
            userType: UserTwoFactor::TYPE_CLIENT,
            userId: (int) $request->user()->id,
            password: (string) $request->validated()['password'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
        );

        // 关闭会吊销该账号全部 token（含调用本接口的会话），提示里必须说清要重新登录
        return $this->success(null, '两步验证已关闭，请重新登录');
    }

    /**
     * 重新生成恢复码（整批替换，旧码立即作废）。
     */
    public function regenerate(RegenerateRecoveryCodesRequest $request)
    {
        $codes = $this->twoFactorService->regenerateRecoveryCodes(
            userType: UserTwoFactor::TYPE_CLIENT,
            userId: (int) $request->user()->id,
            password: (string) $request->validated()['password'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
        );

        return $this->success(['recovery_codes' => $codes], '恢复码已重新生成');
    }

    /**
     * 登录第二步：凭 challenge_token + 验证码（或恢复码）换正式 token。
     *
     * 免鉴权（此时还没有正式 token）。challenge_token 是一次性凭证，
     * 服务端从缓存里解出 user_id，绝不接受请求体传入的身份。
     */
    public function verifyLogin(VerifyLoginRequest $request)
    {
        $result = $this->authService->verifyTwoFactorLogin(
            userType: UserTwoFactor::TYPE_CLIENT,
            challengeToken: (string) $request->validated()['challenge_token'],
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->success($result, '登录成功');
    }
}
