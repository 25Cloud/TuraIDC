<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\Order\QuoteAdminOrderRequest;
use App\Http\Requests\Admin\V2\Order\StoreAdminOrderRequest;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\V2\AdminOrderService;
use App\Services\Finance\InvoiceV2QueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 后台代客下单。
 *
 * 与 `/orders`（只读列表）分开，写操作单独挂 `order.manage` 权限，
 * 避免「能看订单」的人顺手就能替客户建单。
 */
class AdminOrderController extends Controller
{
    public function __construct(
        private readonly AdminOrderService $orders,
        private readonly InvoiceV2QueryService $invoices,
    ) {}

    public function quote(QuoteAdminOrderRequest $request): JsonResponse
    {
        $data = $request->filters();
        $user = User::query()->findOrFail((int) $data['user_id']);

        return $this->success($this->orders->quote($user, $data, $this->adminContext($request)));
    }

    public function store(StoreAdminOrderRequest $request): JsonResponse
    {
        $data = $request->filters();
        $user = User::query()->findOrFail((int) $data['user_id']);

        $result = $this->orders->create($user, $data, $this->adminContext($request));

        return $this->success([
            'invoice' => $this->invoices->adminInvoiceDetail((int) $result['invoice']->id),
            'settled' => $result['settled'],
        ], $result['settled'] ? '代客下单成功，账单已入账' : '代客下单成功，账单已生成');
    }

    /**
     * @return array<string, mixed>
     */
    private function adminContext(Request $request): array
    {
        $admin = $request->user();

        return [
            'operator_id' => $admin !== null ? (int) $admin->id : 0,
            'operator_name' => $this->adminName($admin),
            'actor_type' => 'admin',
            'actor_user_id' => $admin !== null ? (int) $admin->id : 0,
            'actor_name' => $this->adminName($admin),
            'trace_id' => (string) $request->header('X-Request-Id', ''),
            'ip_address' => (string) $request->ip(),
        ];
    }

    private function adminName(?AdminUser $admin): string
    {
        if ($admin === null) {
            return 'admin';
        }

        foreach ([$admin->username, $admin->nickname, $admin->email] as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '') {
                return $value;
            }
        }

        return 'admin';
    }
}
