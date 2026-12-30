<?php

declare(strict_types=1);

namespace App\Http\Controllers\Open\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Open\V2\OpenAutomationRequest;
use App\Models\ApiKey;
use App\Services\OpenApi\OpenWebhookService;
use Illuminate\Http\JsonResponse;

/**
 * 开放接口 Webhook 订阅与投递查询/人工重试端点。
 */
final class OpenWebhookController extends Controller
{
    public function __construct(private readonly OpenWebhookService $webhooks) {}

    public function events(OpenAutomationRequest $request): JsonResponse
    {
        return $this->success(
            $this->webhooks->events($this->key($request))
        )->header('Cache-Control', 'private, no-store');
    }

    public function hooks(OpenAutomationRequest $request): JsonResponse
    {
        return $this->success(
            $this->webhooks->hooks($this->key($request), $request->validated())
        )->header('Cache-Control', 'private, no-store');
    }

    public function create(OpenAutomationRequest $request): JsonResponse
    {
        return $this->success(
            $this->webhooks->create($this->key($request), $request->validated())
        )->header('Cache-Control', 'private, no-store');
    }

    public function hook(OpenAutomationRequest $request, int $webhook): JsonResponse
    {
        return $this->success(
            $this->webhooks->hook($this->key($request), $webhook)
        )->header('Cache-Control', 'private, no-store');
    }

    public function verify(OpenAutomationRequest $request, int $webhook): JsonResponse
    {
        return $this->success(
            $this->webhooks->verify(
                $this->key($request),
                $webhook,
                (string) $request->validated('idempotency_key')
            )
        )->header('Cache-Control', 'private, no-store');
    }

    public function ping(OpenAutomationRequest $request, int $webhook): JsonResponse
    {
        return $this->success(
            $this->webhooks->ping(
                $this->key($request),
                $webhook,
                (string) $request->validated('idempotency_key')
            )
        )->header('Cache-Control', 'private, no-store');
    }

    public function pause(OpenAutomationRequest $request, int $webhook): JsonResponse
    {
        return $this->success(
            $this->webhooks->pause(
                $this->key($request),
                $webhook,
                (string) $request->validated('idempotency_key')
            )
        )->header('Cache-Control', 'private, no-store');
    }

    public function revoke(OpenAutomationRequest $request, int $webhook): JsonResponse
    {
        return $this->success(
            $this->webhooks->revoke(
                $this->key($request),
                $webhook,
                (string) $request->validated('idempotency_key')
            )
        )->header('Cache-Control', 'private, no-store');
    }

    public function deliveries(OpenAutomationRequest $request, int $webhook): JsonResponse
    {
        return $this->success(
            $this->webhooks->deliveries($this->key($request), $webhook, $request->validated())
        )->header('Cache-Control', 'private, no-store');
    }

    public function delivery(OpenAutomationRequest $request, int $webhook, int $delivery): JsonResponse
    {
        return $this->success(
            $this->webhooks->delivery($this->key($request), $webhook, $delivery)
        )->header('Cache-Control', 'private, no-store');
    }

    public function retry(OpenAutomationRequest $request, int $webhook, int $delivery): JsonResponse
    {
        return $this->success(
            $this->webhooks->retry(
                $this->key($request),
                $webhook,
                $delivery,
                (string) $request->validated('idempotency_key')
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
