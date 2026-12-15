<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\V2\Passkey\PasskeyLoginOptionsRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyLoginRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyRegisterOptionsRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyRegisterRequest;
use App\Http\Resources\Admin\V2\AdminAuthSessionResource;
use App\Models\AdminUser;
use App\Models\UserTwoFactor;
use App\Services\Auth\AuthService;
use App\Services\Auth\WebAuthn\WebAuthnService;
use App\Support\OptionalFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端 Passkey（WebAuthn）。
 *
 * 与 TwoFactorController 同层同口径：
 * - 自助管理（列表 / 添加 / 删除）挂在登录态下，不挂权限——任何管理员都
 *   能管自己的账号安全，与「改密码」一样属于个人设置。
 * - 登录入口免鉴权（此时还没有 token），challenge 一次性 + 限流。
 *
 * 登录语义：Passkey 断言通过即为完整认证（私钥 + 用户验证本身就是强因子），
 * 直接签发会话；已开 TOTP 的管理员仍可用「密码 + 验证码」登录，两条路并存。
 */
final class PasskeyController extends Controller
{
    public function __construct(
        private readonly WebAuthnService $webAuthn,
        private readonly AuthService $authService,
    ) {}

    /** 当前管理员的 Passkey 列表 */
    public function index(Request $request): JsonResponse
    {
        $admin = $this->currentAdmin($request);

        return $this->success([
            'items' => $this->webAuthn->listCredentials(UserTwoFactor::TYPE_ADMIN, (int) $admin->id),
        ]);
    }

    /** 添加 Passkey 第一步：下发注册挑战 */
    public function registerOptions(PasskeyRegisterOptionsRequest $request): JsonResponse
    {
        $admin = $this->currentAdmin($request);

        return $this->success(
            $this->webAuthn->createRegistrationOptions(
                UserTwoFactor::TYPE_ADMIN,
                (int) $admin->id,
                (string) $admin->username,
                (string) ($admin->nickname ?? ''),
            )
        );
    }

    /** 添加 Passkey 第二步：校验 attestation 并落库 */
    public function register(PasskeyRegisterRequest $request): JsonResponse
    {
        $admin = $this->currentAdmin($request);
        $validated = $request->validated();

        $credential = $this->webAuthn->register(
            UserTwoFactor::TYPE_ADMIN,
            (int) $admin->id,
            [
                'challenge_token' => (string) $validated['challenge_token'],
                'client_data_json' => (string) $validated['client_data_json'],
                'attestation_object' => (string) $validated['attestation_object'],
                'label' => $validated['label'] ?? null,
                'transports' => (array) ($validated['transports'] ?? []),
            ],
        );

        return $this->success([
            'credential' => [
                'id' => (int) $credential->id,
                'label' => (string) $credential->label,
                'created_at' => $credential->created_at?->toIso8601String(),
            ],
        ], 'Passkey 已添加');
    }

    /** 删除自己的某个 Passkey */
    public function destroy(Request $request, int $credential): JsonResponse
    {
        $admin = $this->currentAdmin($request);

        $this->webAuthn->deleteCredential(UserTwoFactor::TYPE_ADMIN, (int) $admin->id, $credential);

        return $this->success(null, 'Passkey 已删除');
    }

    /** 无密码登录第一步：按账号名下发 allowCredentials 挑战（免鉴权） */
    public function loginOptions(PasskeyLoginOptionsRequest $request): JsonResponse
    {
        return $this->success(
            $this->webAuthn->createLoginOptions(
                UserTwoFactor::TYPE_ADMIN,
                (string) $request->validated()['username'],
            )
        );
    }

    /** 无密码登录第二步：校验断言并签发正式会话（免鉴权） */
    public function login(PasskeyLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $credential = $this->webAuthn->verifyLogin(UserTwoFactor::TYPE_ADMIN, [
            'challenge_token' => (string) $validated['challenge_token'],
            'user_id' => (int) $validated['user_id'],
            'credential_id' => (string) $validated['credential_id'],
            'client_data_json' => (string) $validated['client_data_json'],
            'authenticator_data' => (string) $validated['authenticator_data'],
            'signature' => (string) $validated['signature'],
        ]);

        $result = $this->authService->adminLoginWithPasskey((int) $credential->user_id, (string) $request->ip());

        // 与 /login 成功时同构：管理端前端只认 token + admin（+ features）
        return $this->success([
            ...AdminAuthSessionResource::make($result)->resolve(),
            'features' => OptionalFeature::map(),
        ], '登录成功');
    }

    private function currentAdmin(Request $request): AdminUser
    {
        /** @var AdminUser $admin */
        $admin = $request->user();

        return $admin;
    }
}
