<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\OAuth\SaveOAuthProviderRequest;
use App\Models\OAuthProvider;
use App\Services\System\OperationLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 第三方登录提供商配置。
 *
 * 只做 CRUD 与字段编排；协议细节在 App\Services\Auth\OAuth\* 驱动里。
 */
class OAuthProviderController extends Controller
{
    public function __construct(private readonly OperationLogService $operationLogService) {}

    public function index(): JsonResponse
    {
        $rows = OAuthProvider::query()->ordered()->get()->map(fn (OAuthProvider $provider): array => [
            'id' => (int) $provider->id,
            'code' => $provider->code,
            'name' => $provider->name,
            'driver' => $provider->driver,
            'enabled' => (bool) $provider->enabled,
            'client_id' => $provider->client_id,
            // 密钥只回「是否已配置」，绝不回显明文或密文
            'has_client_secret' => trim((string) $provider->client_secret_cipher) !== '',
            'auth_url' => $provider->auth_url,
            'token_url' => $provider->token_url,
            'userinfo_url' => $provider->userinfo_url,
            'scopes' => $provider->scopes,
            'issuer' => $provider->issuer,
            'auto_register' => (bool) $provider->auto_register,
            'email_claim_enabled' => (bool) $provider->email_claim_enabled,
            'sort_order' => (int) $provider->sort_order,
            'icon' => $provider->icon,
            'callback_url' => $this->callbackUrl(),
        ])->all();

        return $this->success([
            'list' => $rows,
            'callback_url' => $this->callbackUrl(),
        ]);
    }

    public function store(SaveOAuthProviderRequest $request): JsonResponse
    {
        $data = $request->validated();
        $secret = (string) ($data['client_secret'] ?? '');

        $provider = DB::transaction(function () use ($data, $secret): OAuthProvider {
            $provider = new OAuthProvider;
            $this->fill($provider, $data, $secret);
            $provider->save();

            return $provider;
        });

        $this->operationLogService->write(
            userId: (int) ($request->user()->id ?? 0),
            userType: 'admin',
            action: 'admin.oauth_provider.create',
            module: 'auth',
            targetId: (int) $provider->id,
            detail: ['code' => $provider->code, 'driver' => $provider->driver],
            ipAddress: (string) $request->ip(),
        );

        return $this->success(['id' => (int) $provider->id], '第三方登录配置已创建');
    }

    public function update(SaveOAuthProviderRequest $request, OAuthProvider $provider): JsonResponse
    {
        $data = $request->validated();
        $secret = (string) ($data['client_secret'] ?? '');

        DB::transaction(function () use ($provider, $data, $secret): void {
            $this->fill($provider, $data, $secret);
            $provider->save();
        });

        $this->operationLogService->write(
            userId: (int) ($request->user()->id ?? 0),
            userType: 'admin',
            action: 'admin.oauth_provider.update',
            module: 'auth',
            targetId: (int) $provider->id,
            detail: ['code' => $provider->code, 'driver' => $provider->driver],
            ipAddress: (string) $request->ip(),
        );

        return $this->success(['id' => (int) $provider->id], '第三方登录配置已保存');
    }

    public function destroy(Request $request, OAuthProvider $provider): JsonResponse
    {
        $code = $provider->code;
        $id = (int) $provider->id;

        // 只删配置，不动 user_social_bindings：历史绑定要留着，重新建同 code 的
        // 配置后用户还能直接登录回来。
        $provider->delete();

        $this->operationLogService->write(
            userId: (int) ($request->user()->id ?? 0),
            userType: 'admin',
            action: 'admin.oauth_provider.delete',
            module: 'auth',
            targetId: $id,
            detail: ['code' => $code],
            ipAddress: (string) $request->ip(),
        );

        return $this->success(null, '第三方登录配置已删除');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(OAuthProvider $provider, array $data, string $secret): void
    {
        $provider->code = strtolower(trim((string) $data['code']));
        $provider->name = trim((string) $data['name']);
        $provider->driver = (string) $data['driver'];
        $provider->enabled = (bool) ($data['enabled'] ?? false);
        $provider->client_id = trim((string) ($data['client_id'] ?? ''));
        $provider->auth_url = trim((string) ($data['auth_url'] ?? ''));
        $provider->token_url = trim((string) ($data['token_url'] ?? ''));
        $provider->userinfo_url = trim((string) ($data['userinfo_url'] ?? ''));
        $provider->scopes = trim((string) ($data['scopes'] ?? ''));
        $provider->issuer = trim((string) ($data['issuer'] ?? ''));
        $provider->auto_register = (bool) ($data['auto_register'] ?? true);
        $provider->email_claim_enabled = (bool) ($data['email_claim_enabled'] ?? false);
        $provider->sort_order = (int) ($data['sort_order'] ?? 0);
        $provider->icon = trim((string) ($data['icon'] ?? ''));

        // 空白密钥表示「保持原值」，避免编辑其它字段时把密钥清空
        if ($secret !== '') {
            $provider->client_secret_cipher = $secret;
        }
    }

    private function callbackUrl(): string
    {
        return rtrim((string) config('idc.public_api_url', config('app.url')), '/')
            .'/api/v2/client/auth/social/oauth/callback';
    }
}
