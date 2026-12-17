<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Services\Finance\ContractService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 用户端合同查看。
 *
 * 只读：用户能看到与自己相关的已签署合同，不能创建或改状态。
 * 草稿与待签署属内部流程，不下发给用户。
 */
class ContractController extends Controller
{
    public function __construct(
        private readonly ContractService $service,
    ) {}

    /**
     * 我的合同列表。
     */
    public function index(Request $request): JsonResponse
    {
        $paginator = $this->service->paginateForUser(
            $request->user(),
            (int) $request->query('page_size', 20)
        );

        $list = array_map(static function (Contract $contract): array {
            return [
                'id' => (int) $contract->id,
                'contract_no' => (string) $contract->contract_no,
                'title' => (string) $contract->title,
                'amount' => (string) $contract->amount,
                'status' => (string) $contract->status,
                'status_label' => $contract->statusLabel(),
                'signed_at' => optional($contract->signed_at)->format('Y-m-d H:i:s'),
                'effective_at' => optional($contract->effective_at)->format('Y-m-d'),
                'expires_at' => optional($contract->expires_at)->format('Y-m-d'),
            ];
        }, $paginator->items());

        return $this->success([
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /**
     * 合同详情（含正文）。
     */
    public function show(Request $request, int $contract): JsonResponse
    {
        // 用 user_id 条件而不是先查再判权限：不向调用方暴露「存在但不属于你」
        $record = Contract::query()
            ->where('user_id', (int) $request->user()->id)
            ->whereIn('status', [Contract::STATUS_SIGNED, Contract::STATUS_ARCHIVED])
            ->find($contract);

        abort_if($record === null, 404, '合同不存在');

        return $this->success([
            'contract' => [
                'id' => (int) $record->id,
                'contract_no' => (string) $record->contract_no,
                'title' => (string) $record->title,
                'content' => (string) $record->content,
                'amount' => (string) $record->amount,
                'status' => (string) $record->status,
                'status_label' => $record->statusLabel(),
                'sign_method_label' => $record->signMethodLabel(),
                'signed_at' => optional($record->signed_at)->format('Y-m-d H:i:s'),
                'effective_at' => optional($record->effective_at)->format('Y-m-d'),
                'expires_at' => optional($record->expires_at)->format('Y-m-d'),
            ],
        ]);
    }
}
