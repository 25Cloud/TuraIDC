<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\ApiKey\StoreApiKeyRequest;
use App\Http\Requests\Client\V2\ApiKey\UpdateApiKeyRequest;
use App\Http\Requests\OpenApi\UsageReportRequest;
use App\Models\ApiKey;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\ApiKeyUsageLogService;
use App\Services\OpenApi\ApiMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ApiKeyController extends Controller
{
    public function __construct(private readonly ApiKeyService $keys) {}

    public function index(Request $request): JsonResponse
    {
        $items = ApiKey::query()
            ->where('user_id', (int) $request->user()->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (ApiKey $key) => $this->present($key));

        return $this->success(['list' => $items]);
    }

    public function store(StoreApiKeyRequest $request): JsonResponse
    {
        $data = $request->validated();
        [$key, $plain] = $this->keys->createForUser(
            $request->user(),
            (string) $data['name'],
            (array) ($data['scopes'] ?? []),
            isset($data['expires_at']) && $data['expires_at'] !== '' ? (string) $data['expires_at'] : null,
            (array) ($data['ip_allowlist'] ?? []),
        );

        return $this->success([
            'key' => $this->present($key),
            'secret' => $plain,
            'secret_warning' => '密钥仅显示这一次，请立即妥善保存。',
        ], 'API 密钥创建成功');
    }

    public function update(UpdateApiKeyRequest $request, int $id): JsonResponse
    {
        $key = $this->findOwnedKey($request, $id);
        $updated = $this->keys->update($key, $request->validated());

        return $this->success(['key' => $this->present($updated)], 'API 密钥已更新');
    }

    public function setStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:enabled,disabled']]);
        $key = $this->findOwnedKey($request, $id);
        $status = $data['status'] === 'enabled' ? ApiKey::STATUS_ENABLED : ApiKey::STATUS_DISABLED;
        $key->forceFill(['status' => $status])->save();

        return $this->success(['key' => $this->present($key)], $status === ApiKey::STATUS_ENABLED ? '密钥已启用' : '密钥已停用');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $key = $this->findOwnedKey($request, $id);
        $key->delete();

        return $this->success([], 'API 密钥已删除');
    }

    /**
     * 当前登录用户本人的开放接口调用监控（只读）。
     *
     * 账号范围只取登录态；user_id 参数一律禁止（含空值），避免出现「看起来可传」的越权入口。
     */
    public function monitor(Request $request, ApiMonitor $monitor): JsonResponse
    {
        $filters = $request->validate([
            'days' => ['sometimes', 'integer', 'in:1,7,30'],
            'key_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'integer', 'between:400,599'],
            'user_id' => ['missing'],
        ]);

        return $this->success($monitor->forUser((int) $request->user()->id, $filters))
            ->header('Cache-Control', 'private, no-store');
    }

    public function usageLogs(UsageReportRequest $request, int $id, ApiKeyUsageLogService $logs): JsonResponse|Response
    {
        $key = $this->findOwnedKey($request, $id);
        $filters = $request->validated();
        if (! empty($filters['export'])) {
            return $this->usageCsvResponse($logs->exportCsv($key, $filters), (int) $key->id);
        }

        return $this->success($logs->report($key, $filters))
            ->header('Cache-Control', 'private, no-store');
    }

    private function usageCsvResponse(string $csv, int $keyId): Response
    {
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="api-key-'.$keyId.'-usage-logs-'.now()->format('YmdHis').'.csv"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function findOwnedKey(Request $request, int $id): ApiKey
    {
        $key = ApiKey::query()
            ->where('user_id', (int) $request->user()->id)
            ->find($id);

        if (! $key) {
            throw new BusinessException('API 密钥不存在', 40400, 404);
        }

        return $key;
    }

    private function present(ApiKey $key): array
    {
        return [
            'id' => (int) $key->id,
            'name' => (string) $key->name,
            'key_prefix' => (string) $key->key_prefix,
            'secret_last4' => (string) $key->secret_last4,
            'scopes' => is_array($key->scopes) ? $key->scopes : [],
            'expires_at' => $key->expires_at?->format('Y-m-d H:i:s'),
            'ip_allowlist' => is_array($key->ip_allowlist) ? $key->ip_allowlist : [],
            'status' => (string) $key->status,
            'last_used_at' => $key->last_used_at?->format('Y-m-d H:i:s'),
            'created_at' => $key->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
