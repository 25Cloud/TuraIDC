<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\V2\Passkey\PasskeyLoginOptionsRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyLoginRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyRegisterRequest;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\AuthService;
use App\Services\Auth\WebAuthn\WebAuthnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 客户端 Passkey（WebAuthn）。
 *
 * 与 Admin\V2\PasskeyController 同构：请求校验、challenge 一次性、断言校验全在
 * WebAuthnService 与 FormRequest 里，这里只做「取当前身份 → 调服务 → 包响应」。
 *
 * 登录入口免鉴权（此时还没有 token），自助管理挂在登录态下且不限权限——
 * 管自己的账号安全属于个人设置，和改密码同级。
 */
final class PasskeyController extends Controller
{
    public function __construct(
        private readonly WebAuthnService $webAuthn,
        private readonly AuthService $authService,
    ) {}

    /** 当前客户的 Passkey 列表 */
    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);

        return $this->success([
            'items' => $this->webAuthn->listCredentials(UserTwoFactor::TYPE_CLIENT, (int) $user->id),
        ]);
    }

    /** 添加 Passkey 第一步：下发注册挑战 */
    public function registerOptions(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);

        return $this->success(
            $this->webAuthn->createRegistrationOptions(
                UserTwoFactor::TYPE_CLIENT,
                (int) $user->id,
                (string) ($user->email ?? $user->phone ?? ('user-'.$user->id)),
                (string) ($user->nickname ?? $user->display_name ?? ''),
            )
        );
    }

    /** 添加 Passkey 第二步：校验 attestation 并落库 */
    public function register(PasskeyRegisterRequest $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $validated = $request->validated();

        $credential = $this->webAuthn->register(
            UserTwoFactor::TYPE_CLIENT,
            (int) $user->id,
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
        $user = $this->currentUser($request);

        $this->webAuthn->deleteCredential(UserTwoFactor::TYPE_CLIENT, (int) $user->id, $credential);

        return $this->success(null, 'Passkey 已删除');
    }

    /** 无密码登录第一步：按账号（邮箱/手机号）下发 allowCredentials 挑战（免鉴权） */
    public function loginOptions(PasskeyLoginOptionsRequest $request): JsonResponse
    {
        return $this->success(
            $this->webAuthn->createLoginOptions(
                UserTwoFactor::TYPE_CLIENT,
                (string) $request->validated()['username'],
            )
        );
    }

    /** 无密码登录第二步：校验断言并签发正式会话（免鉴权） */
    public function login(PasskeyLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $credential = $this->webAuthn->verifyLogin(UserTwoFactor::TYPE_CLIENT, [
            'challenge_token' => (string) $validated['challenge_token'],
            'user_id' => (int) $validated['user_id'],
            'credential_id' => (string) $validated['credential_id'],
            'client_data_json' => (string) $validated['client_data_json'],
            'authenticator_data' => (string) $validated['authenticator_data'],
            'signature' => (string) $validated['signature'],
        ]);

        return $this->success(
            $this->authService->clientLoginWithPasskey(
                (int) $credential->user_id,
                (string) $request->ip(),
                $request->userAgent(),
            ),
            '登录成功',
        );
    }

    private function currentUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
