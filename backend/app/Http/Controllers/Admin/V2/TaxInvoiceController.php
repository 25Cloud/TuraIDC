<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\TaxInvoice\IssueTaxInvoiceRequest;
use App\Http\Requests\Admin\V2\TaxInvoice\ListTaxInvoiceApplicationsRequest;
use App\Http\Requests\Admin\V2\TaxInvoice\RejectTaxInvoiceApplicationRequest;
use App\Http\Requests\Admin\V2\TaxInvoice\ShipTaxInvoiceRequest;
use App\Http\Requests\Admin\V2\TaxInvoice\VoidTaxInvoiceRequest;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Services\Finance\AdminTaxInvoiceService;
use App\Support\AdminPrivacy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端开票管理。
 *
 * 权限用 invoice.manage：开票直接产生税务票据，比账单查看（invoice.list）
 * 敏感得多，不能沿用只读权限。
 */
class TaxInvoiceController extends Controller
{
    public function __construct(
        private readonly AdminTaxInvoiceService $service,
    ) {}

    /**
     * 申请列表。
     */
    public function applications(ListTaxInvoiceApplicationsRequest $request): JsonResponse
    {
        $paginator = $this->service->paginate(
            $request->validated(),
            (int) ($request->validated()['page_size'] ?? 20)
        );

        $list = array_map(
            fn (InvoiceApplication $application): array => $this->summaryPayload($application),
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
    public function show(Request $request, int $application): JsonResponse
    {
        $record = $this->service->detail($application);

        // 邮箱与手机号属隐私字段，与订单列表同口径走 privacy.view_raw。
        // 开票审核需要看抬头与税号，但不等于能读用户联系方式。
        $privacy = AdminPrivacy::fromRequest($request);

        $owner = $record->user;

        $invoices = $record->items->map(static function ($item): array {
            $invoice = $item->invoice;

            return [
                'invoice_id' => (int) $item->invoice_id,
                'invoice_no' => $invoice instanceof Invoice ? (string) $invoice->invoice_no : '',
                'amount' => (string) $item->amount,
                'paid_at' => $invoice instanceof Invoice
                    ? optional($invoice->paid_at)->format('Y-m-d H:i:s')
                    : null,
            ];
        })->all();

        $taxInvoices = $record->taxInvoices->map(static fn (TaxInvoice $tax): array => [
            'id' => (int) $tax->id,
            'tax_invoice_no' => (string) $tax->tax_invoice_no,
            'invoice_code' => (string) $tax->invoice_code,
            'amount' => (string) $tax->amount,
            'status' => (string) $tax->status,
            'status_label' => $tax->statusLabel(),
            'file_path' => (string) $tax->file_path,
            'voided_at' => optional($tax->voided_at)->format('Y-m-d H:i:s'),
            'void_reason' => (string) $tax->void_reason,
        ])->all();

        return $this->success([
            'application' => $this->summaryPayload($record) + [
                'title_snapshot' => $record->title_snapshot,
                'remark' => (string) $record->remark,
                'express_company' => (string) $record->express_company,
                'express_no' => (string) $record->express_no,
                'user' => [
                    'id' => $owner instanceof User ? (int) $owner->id : 0,
                    'email' => $owner instanceof User ? $privacy->email((string) $owner->email) : '',
                    'nickname' => $owner instanceof User ? (string) $owner->nickname : '',
                    'phone' => $owner instanceof User ? $privacy->phone((string) $owner->phone) : '',
                ],
            ],
            'invoices' => $invoices,
            'tax_invoices' => $taxInvoices,
        ]);
    }

    /**
     * 审核通过。
     */
    public function approve(Request $request, int $application): JsonResponse
    {
        $record = $this->service->approve($application, (int) $request->user()->id);

        return $this->success([
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
        ], '已审核通过');
    }

    /**
     * 驳回。
     */
    public function reject(RejectTaxInvoiceApplicationRequest $request, int $application): JsonResponse
    {
        $record = $this->service->reject(
            $application,
            (int) $request->user()->id,
            (string) $request->validated()['reason']
        );

        return $this->success([
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
        ], '已驳回');
    }

    /**
     * 开具发票。
     */
    public function issue(IssueTaxInvoiceRequest $request, int $application): JsonResponse
    {
        $taxInvoice = $this->service->issue(
            $application,
            (int) $request->user()->id,
            $request->validated()
        );

        return $this->success([
            'id' => (int) $taxInvoice->id,
            'tax_invoice_no' => (string) $taxInvoice->tax_invoice_no,
        ], '发票已开具');
    }

    /**
     * 标记寄出。
     */
    public function ship(ShipTaxInvoiceRequest $request, int $application): JsonResponse
    {
        $record = $this->service->ship(
            $application,
            (int) $request->user()->id,
            $request->validated()
        );

        return $this->success([
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
        ], '已标记寄出');
    }

    /**
     * 作废发票。
     *
     * 方法名用 voidTaxInvoice 而不是 void：`void` 虽是合法的 PHP 方法名，
     * 但在控制器里出现一个叫 void 的 action 极易与返回类型混淆。
     */
    public function voidTaxInvoice(VoidTaxInvoiceRequest $request, int $taxInvoice): JsonResponse
    {
        $record = $this->service->voidTaxInvoice(
            $taxInvoice,
            (int) $request->user()->id,
            (string) $request->validated()['reason']
        );

        return $this->success([
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
        ], '发票已作废');
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryPayload(InvoiceApplication $application): array
    {
        return [
            'id' => (int) $application->id,
            'application_no' => (string) $application->application_no,
            'user_id' => (int) $application->user_id,
            'company_name' => (string) ($application->title_snapshot['company_name'] ?? ''),
            'tax_no' => (string) ($application->title_snapshot['tax_no'] ?? ''),
            'invoice_kind' => (string) $application->invoice_kind,
            'invoice_kind_label' => $application->kindLabel(),
            'amount' => (string) $application->amount,
            'status' => (string) $application->status,
            'status_label' => $application->statusLabel(),
            'reject_reason' => (string) $application->reject_reason,
            'invoice_count' => count($application->invoice_ids),
            'created_at' => optional($application->created_at)->format('Y-m-d H:i:s'),
            'reviewed_at' => optional($application->reviewed_at)->format('Y-m-d H:i:s'),
            'issued_at' => optional($application->issued_at)->format('Y-m-d H:i:s'),
        ];
    }
}
