<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use App\Services\OpenApi\SdkBuilder;
use App\Services\System\OperationLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 管理端 API 文档最小工作台：草稿读取/扫描/同步、编辑公开摘要、发布/回滚/列表、构建 SDK。
 * 单独的 open_api_docs.view / edit / publish 权限与操作审计。
 */
final class OpenApiDocsController extends Controller
{
    public function __construct(
        private readonly OpenApiDocumentationService $docs,
        private readonly OperationLogService $audit,
    ) {}

    public function state(): JsonResponse
    {
        return $this->success($this->docs->state())->header('Cache-Control', 'private, no-store');
    }

    public function scan(): JsonResponse
    {
        return $this->success($this->docs->scanPreview())->header('Cache-Control', 'private, no-store');
    }

    public function sync(Request $request): JsonResponse
    {
        $result = $this->docs->syncDraft();
        $this->recordAudit($request, 'openapi.docs.sync', $result['revision'], $result);

        return $this->success($result, '文档草稿已同步')->header('Cache-Control', 'private, no-store');
    }

    public function operation(Request $request, int $operation): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'summary' => ['sometimes', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'visibility' => ['sometimes', 'in:visible,hidden'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
        ]);
        $this->requireAny($data, ['summary', 'description', 'visibility', 'sort_order']);
        $result = $this->docs->editOperation($operation, $data, (int) $data['revision']);
        $this->recordAudit($request, 'openapi.docs.operation.update', $operation, [
            'operation_id' => (string) $result['operation_id'],
            'visibility' => (string) $result['visibility'],
            'sort_order' => (int) $result['sort_order'],
            'revision' => (int) $result['revision'],
        ]);

        return $this->success($result, '文档操作已更新')->header('Cache-Control', 'private, no-store');
    }

    public function category(Request $request, string $code): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'labels' => ['sometimes', 'array'],
            'labels.*' => ['string', 'max:200'],
            'enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
        ]);
        $this->requireAny($data, ['labels', 'enabled', 'sort_order']);
        $result = $this->docs->editCategory($code, $data, (int) $data['revision']);
        $this->recordAudit($request, 'openapi.docs.category.update', (int) ($result['id'] ?? 0), [
            'code' => (string) $result['code'],
            'enabled' => (bool) $result['enabled'],
            'sort_order' => (int) $result['sort_order'],
            'labels' => array_keys((array) ($result['labels'] ?? [])),
            'revision' => (int) $result['revision'],
        ]);

        return $this->success($result, '文档分类已更新')->header('Cache-Control', 'private, no-store');
    }

    public function publish(Request $request): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $adminId = (int) $request->user()->id;
        $result = $this->docs->publish(
            (int) $data['revision'],
            (string) ($data['reason'] ?? ''),
            $adminId > 0 ? $adminId : null
        );
        $this->recordAudit($request, 'openapi.docs.publish', (int) $result['release_id'], [
            'release_no' => (int) $result['release_no'],
            'checksum' => (string) $result['checksum'],
            'operations' => (int) $result['snapshot_operations'],
        ]);

        return $this->success($result, 'API 文档已发布')->header('Cache-Control', 'private, no-store');
    }

    public function rollback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'release_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $adminId = (int) $request->user()->id;
        $result = $this->docs->rollback(
            (int) $data['release_id'],
            (string) ($data['reason'] ?? ''),
            $adminId > 0 ? $adminId : null
        );
        $this->recordAudit($request, 'openapi.docs.rollback', (int) $result['release_id'], [
            'release_no' => (int) $result['release_no'],
            'reason' => (string) ($data['reason'] ?? ''),
        ]);

        return $this->success($result, 'API 文档版本已切换')->header('Cache-Control', 'private, no-store');
    }

    public function releases(): JsonResponse
    {
        return $this->success(['list' => $this->docs->releases()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function release(int $id): JsonResponse
    {
        return $this->success($this->docs->releaseDetail($id))
            ->header('Cache-Control', 'private, no-store');
    }

    public function sdk(Request $request, SdkBuilder $builder): JsonResponse
    {
        $release = $this->docs->currentRelease();
        $bundle = $builder->build($release, true);
        $this->recordAudit($request, 'openapi.docs.sdk.build', (int) $release->release_id, [
            'release_no' => (int) $release->release_no,
            'checksum' => (string) $release->checksum,
            'operations' => (int) $bundle['operations'],
        ]);

        return $this->success($bundle)->header('Cache-Control', 'private, no-store');
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function recordAudit(Request $request, string $action, int $targetId, array $detail): void
    {
        $this->audit->write(
            userId: (int) $request->user()->id,
            userType: 'admin',
            action: $action,
            module: 'open_api_docs',
            targetId: $targetId > 0 ? $targetId : null,
            detail: $detail + ['operator' => (string) ($request->user()->username ?? '')],
            ipAddress: (string) $request->ip(),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    private function requireAny(array $data, array $keys): void
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                return;
            }
        }
        throw ValidationException::withMessages(['payload' => '至少需要提供一个可更新字段']);
    }
}
