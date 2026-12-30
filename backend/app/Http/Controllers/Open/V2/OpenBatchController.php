<?php

declare(strict_types=1);

namespace App\Http\Controllers\Open\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Open\V2\OpenAutomationRequest;
use App\Models\ApiKey;
use App\Services\OpenApi\OpenBatchService;
use Illuminate\Http\JsonResponse;

/**
 * 开放接口批处理任务：状态只读、异步提交电源/自动续费/续费账单、查询与取消。
 */
final class OpenBatchController extends Controller
{
    public function __construct(private readonly OpenBatchService $batches) {}

    public function statuses(OpenAutomationRequest $request): JsonResponse
    {
        return $this->success(
            $this->batches->statuses($this->key($request), $request->validated())
        )->header('Cache-Control', 'private, no-store');
    }

    public function power(OpenAutomationRequest $request): JsonResponse
    {
        return $this->submit($request, 'batch_power');
    }

    public function autoRenew(OpenAutomationRequest $request): JsonResponse
    {
        return $this->submit($request, 'batch_auto_renew');
    }

    public function renew(OpenAutomationRequest $request): JsonResponse
    {
        return $this->submit($request, 'batch_renew_order');
    }

    public function batches(OpenAutomationRequest $request): JsonResponse
    {
        return $this->success(
            $this->batches->batches($this->key($request), $request->validated())
        )->header('Cache-Control', 'private, no-store');
    }

    public function batch(OpenAutomationRequest $request, int $batch): JsonResponse
    {
        return $this->success(
            $this->batches->batch($this->key($request), $batch)
        )->header('Cache-Control', 'private, no-store');
    }

    public function items(OpenAutomationRequest $request, int $batch): JsonResponse
    {
        return $this->success(
            $this->batches->items($this->key($request), $batch)
        )->header('Cache-Control', 'private, no-store');
    }

    public function cancel(OpenAutomationRequest $request, int $batch): JsonResponse
    {
        return $this->success(
            $this->batches->cancel(
                $this->key($request),
                $batch,
                (string) $request->validated('idempotency_key')
            )
        )->header('Cache-Control', 'private, no-store');
    }

    private function submit(OpenAutomationRequest $request, string $action): JsonResponse
    {
        return $this->success(
            $this->batches->submit(
                $this->key($request),
                $action,
                $request->validated(),
                (string) $request->ip()
            )
        )->header('Cache-Control', 'private, no-store');
    }

    private function key(OpenAutomationRequest $request): ApiKey
    {
        $key = $request->attributes->get('api_key');
        if (! $key instanceof ApiKey) {
            throw new BusinessException('需要 API 密钥', 40100, 401);
        }

        return $key;
    }
}
