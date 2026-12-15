<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Models\CreditRecord;
use App\Models\User;
use App\Services\Finance\CreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端信用额度。
 *
 * 授信是风控决策，只有管理员能调整。权限用 user.manage：
 * 改额度直接影响用户可赊账的金额，属资金相关高权限。
 */
class CreditController extends Controller
{
    public function __construct(
        private readonly CreditService $service,
    ) {}

    /**
     * 查看某用户的信用状况。
     */
    public function status(int $user): JsonResponse
    {
        $record = User::query()->find($user);
        abort_if($record === null, 404, '用户不存在');

        return $this->success($this->service->statusFor($record));
    }

    /**
     * 调整授信额度。
     */
    public function adjust(Request $request, int $user): JsonResponse
    {
        $validated = $request->validate([
            'credit_limit' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'remark' => ['nullable', 'string', 'max:255'],
        ], [
            'credit_limit.required' => '请填写授信额度',
            'credit_limit.numeric' => '授信额度必须是数字',
            'credit_limit.min' => '授信额度不能为负数',
        ]);

        $record = User::query()->find($user);
        abort_if($record === null, 404, '用户不存在');

        $this->service->adjustLimit(
            $record,
            (string) $validated['credit_limit'],
            (string) $request->user()->username,
            (string) ($validated['remark'] ?? '')
        );

        return $this->success($this->service->statusFor($record), '授信额度已更新');
    }

    /**
     * 某用户的信用流水。
     */
    public function records(Request $request, int $user): JsonResponse
    {
        $record = User::query()->find($user);
        abort_if($record === null, 404, '用户不存在');

        $paginator = $this->service->paginateRecords(
            $record,
            ['type' => (string) $request->query('type', '')],
            (int) $request->query('page_size', 20)
        );

        $list = array_map(static function (CreditRecord $item): array {
            return [
                'id' => (int) $item->id,
                'type' => (string) $item->type,
                'type_label' => $item->typeLabel(),
                'amount' => (string) $item->amount,
                'used_after' => (string) $item->used_after,
                'invoice_id' => $item->invoice_id,
                'remark' => (string) $item->remark,
                'operator' => (string) $item->operator,
                'created_at' => optional($item->created_at)->format('Y-m-d H:i:s'),
            ];
        }, $paginator->items());

        return $this->success([
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }
}
