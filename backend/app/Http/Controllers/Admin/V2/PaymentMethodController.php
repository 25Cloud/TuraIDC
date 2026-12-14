<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\PaymentMethod\DeleteMethodRequest;
use App\Http\Requests\Admin\V2\PaymentMethod\ListMethodsRequest;
use App\Http\Requests\Admin\V2\PaymentMethod\SaveMethodRequest;
use App\Services\Integrations\Payments\PaymentMethodCatalogService;
use Illuminate\Http\JsonResponse;

/**
 * 支付方式展示目录（用户端看到的「支付宝」「微信」）。
 *
 * 薄层：校验在 Request，写入与投影在 Service。这里只管拼响应。
 * 与「支付渠道实例」（`/integration-plugins/{plugin}/channels`）的区别：
 * 那里配的是「钱从哪家上游进来」，这里配的是「用户在收银台看到什么」。
 */
class PaymentMethodController extends Controller
{
    public function __construct(
        private readonly PaymentMethodCatalogService $catalog,
    ) {}

    public function index(ListMethodsRequest $request): JsonResponse
    {
        return $this->success(['list' => $this->catalog->listForAdmin()]);
    }

    public function store(SaveMethodRequest $request): JsonResponse
    {
        $payload = $request->payload();

        return $this->success([
            'method' => $this->catalog->save(
                (string) $payload['method_key'],
                (string) $payload['display_name'],
                isset($payload['icon']) ? (string) $payload['icon'] : null,
                isset($payload['description']) ? (string) $payload['description'] : null,
                (bool) ($payload['enabled'] ?? true),
                (int) ($payload['sort_order'] ?? 0),
            ),
        ], '支付方式已保存');
    }

    public function update(SaveMethodRequest $request, string $paymentMethod): JsonResponse
    {
        $payload = $request->payload();

        return $this->success([
            'method' => $this->catalog->save(
                (string) $payload['method_key'],
                (string) $payload['display_name'],
                isset($payload['icon']) ? (string) $payload['icon'] : null,
                isset($payload['description']) ? (string) $payload['description'] : null,
                (bool) ($payload['enabled'] ?? true),
                (int) ($payload['sort_order'] ?? 0),
                (int) $paymentMethod,
            ),
        ], '支付方式已保存');
    }

    public function destroy(DeleteMethodRequest $request, string $paymentMethod): JsonResponse
    {
        $this->catalog->delete((int) $paymentMethod);

        return $this->success(null, '支付方式已删除');
    }

    /**
     * 「初始化默认两种方式」：只补缺失的 alipay / wxpay，不覆盖已改过的展示名。
     */
    public function initDefaults(ListMethodsRequest $request): JsonResponse
    {
        return $this->success(['list' => $this->catalog->ensureDefaults()], '已初始化默认支付方式');
    }
}
