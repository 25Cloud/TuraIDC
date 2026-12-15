<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Models\CreditRecord;
use App\Services\Finance\CreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 用户端信用额度（企业账期）。
 *
 * 只读为主：额度由管理员授予，用户只能查看额度与流水、发起还款。
 * 不允许用户自助提额——授信是风控决策，不是用户操作。
 */
class CreditController extends Controller
{
    public function __construct(
        private readonly CreditService $service,
    ) {}

    /**
     * 我的信用额度概况。
     */
    public function status(Request $request): JsonResponse
    {
        return $this->success($this->service->statusFor($request->user()));
    }

    /**
     * 信用额度流水。
     */
    public function records(Request $request): JsonResponse
    {
        $paginator = $this->service->paginateRecords(
            $request->user(),
            ['type' => (string) $request->query('type', '')],
            (int) $request->query('page_size', 20)
        );

        $list = array_map(static function (CreditRecord $record): array {
            return [
                'id' => (int) $record->id,
                'type' => (string) $record->type,
                'type_label' => $record->typeLabel(),
                'amount' => (string) $record->amount,
                'used_after' => (string) $record->used_after,
                'invoice_id' => $record->invoice_id,
                'remark' => (string) $record->remark,
                'created_at' => optional($record->created_at)->format('Y-m-d H:i:s'),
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
