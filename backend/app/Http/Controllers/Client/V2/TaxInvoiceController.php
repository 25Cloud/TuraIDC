<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\TaxInvoice\ApplyTaxInvoiceRequest;
use App\Http\Requests\Client\V2\TaxInvoice\ListTaxInvoiceApplicationsRequest;
use App\Http\Requests\Client\V2\TaxInvoice\StoreInvoiceTitleRequest;
use App\Http\Requests\Client\V2\TaxInvoice\UpdateInvoiceTitleRequest;
use App\Models\InvoiceApplication;
use App\Services\Finance\TaxInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 用户端开票中心。
 *
 * 注意命名：本控制器处理的是**税务发票**（开票），
 * 与 InvoiceController（账单）是两件完全不同的事。
 */
class TaxInvoiceController extends Controller
{
    public function __construct(
        private readonly TaxInvoiceService $service,
    ) {}

    /**
     * 可开票账单列表。
     */
    public function availableInvoices(Request $request): JsonResponse
    {
        return $this->success($this->service->availableInvoices($request->user()));
    }

    /**
     * 抬头列表。
     */
    public function titles(Request $request): JsonResponse
    {
        return $this->success(['list' => $this->service->titles($request->user())]);
    }

    /**
     * 新增抬头。
     */
    public function storeTitle(StoreInvoiceTitleRequest $request): JsonResponse
    {
        $title = $this->service->createTitle($request->user(), $request->validated());

        return $this->success(['id' => (int) $title->id], '发票抬头已保存');
    }

    /**
     * 修改抬头。
     */
    public function updateTitle(UpdateInvoiceTitleRequest $request, int $title): JsonResponse
    {
        $this->service->updateTitle($request->user(), $title, $request->validated());

        return $this->success(null, '发票抬头已更新');
    }

    /**
     * 删除抬头。
     */
    public function destroyTitle(Request $request, int $title): JsonResponse
    {
        $this->service->deleteTitle($request->user(), $title);

        return $this->success(null, '发票抬头已删除');
    }

    /**
     * 提交开票申请。
     */
    public function apply(ApplyTaxInvoiceRequest $request): JsonResponse
    {
        $application = $this->service->apply(
            $request->user(),
            $request->validated(),
            ['trace_id' => (string) $request->header('X-Trace-Id', '')]
        );

        return $this->success([
            'id' => (int) $application->id,
            'application_no' => (string) $application->application_no,
            'amount' => (string) $application->amount,
            'status' => (string) $application->status,
            'status_label' => $application->statusLabel(),
        ], '开票申请已提交');
    }

    /**
     * 我的开票申请列表。
     */
    public function applications(ListTaxInvoiceApplicationsRequest $request): JsonResponse
    {
        $paginator = $this->service->paginateForUser(
            $request->user(),
            $request->validated(),
            (int) ($request->validated()['page_size'] ?? 20)
        );

        $list = array_map(
            fn (InvoiceApplication $application): array => $this->applicationPayload($application),
            $paginator->items()
        );

        return $this->success([
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /**
     * 申请详情。
     */
    public function applicationDetail(Request $request, int $application): JsonResponse
    {
        // 用 user_id 条件而不是先查再判权限：不向调用方暴露「这个 ID 存在但不属于你」
        $record = InvoiceApplication::query()
            ->where('user_id', (int) $request->user()->id)
            ->find($application);

        abort_if($record === null, 404, '开票申请不存在');

        return $this->success([
            'application' => $this->applicationPayload($record) + [
                'title_snapshot' => $record->title_snapshot,
                'invoice_ids' => $record->invoice_ids,
                'remark' => (string) $record->remark,
                'express_company' => (string) $record->express_company,
                'express_no' => (string) $record->express_no,
            ],
        ]);
    }

    /**
     * 取消申请。
     */
    public function cancel(Request $request, int $application): JsonResponse
    {
        $record = $this->service->cancel(
            $request->user(),
            $application,
            ['trace_id' => (string) $request->header('X-Trace-Id', '')]
        );

        return $this->success([
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
        ], '申请已取消');
    }

    /**
     * @return array<string, mixed>
     */
    private function applicationPayload(InvoiceApplication $application): array
    {
        return [
            'id' => (int) $application->id,
            'application_no' => (string) $application->application_no,
            'invoice_kind' => (string) $application->invoice_kind,
            'invoice_kind_label' => $application->kindLabel(),
            'amount' => (string) $application->amount,
            'status' => (string) $application->status,
            'status_label' => $application->statusLabel(),
            'reject_reason' => (string) $application->reject_reason,
            'created_at' => optional($application->created_at)->format('Y-m-d H:i:s'),
            'issued_at' => optional($application->issued_at)->format('Y-m-d H:i:s'),
        ];
    }
}
