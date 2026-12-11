<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\Finance\ImportPaymentReconciliationRequest;
use App\Http\Requests\Admin\V2\Finance\ListPaymentReconciliationRequest;
use App\Http\Requests\Admin\V2\Finance\ResolveReconciliationItemRequest;
use App\Http\Requests\Admin\V2\Finance\ShowPaymentReconciliationRequest;
use App\Http\Requests\Admin\V2\Finance\SummarizePaymentFeeRequest;
use App\Models\PaymentReconciliation;
use App\Services\Finance\ChannelReconciliationService;
use App\Services\Finance\Support\PaymentStatementParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * 后台支付渠道对账。
 *
 * 读操作挂 invoice.list，写操作（导入/标记已处理）挂 invoice.manage ——
 * 不新增权限码：权限常量没有统一清单，新增需要回填所有角色的权限。
 */
class PaymentReconciliationController extends Controller
{
    public function __construct(
        private readonly ChannelReconciliationService $reconciliationService,
        private readonly PaymentStatementParser $parser,
    ) {}

    /** 渠道下拉：对账只能针对已接入的第三方网关 */
    public function options(): JsonResponse
    {
        return $this->success(['gateways' => $this->reconciliationService->gatewayOptions()]);
    }

    public function index(ListPaymentReconciliationRequest $request): JsonResponse
    {
        // 用 $this->paginate() 走统一的分页包装（{list,total,page,page_size}）——
        // 直接 success() 一个 paginator 会输出 Laravel 原生形状，与其它财务列表接口不一致。
        return $this->paginate(
            $this->reconciliationService->paginateBatches($request->filters(), $request->perPage())
        );
    }

    public function show(ShowPaymentReconciliationRequest $request, int $id): JsonResponse
    {
        $detail = $this->reconciliationService->batchDetail($id, $request->filters());

        if ($detail === null) {
            return $this->error(40400, '对账批次不存在');
        }

        return $this->success($detail);
    }

    public function import(ImportPaymentReconciliationRequest $request): JsonResponse
    {
        $content = $request->hasFile('file')
            ? (string) file_get_contents($request->file('file')->getRealPath())
            : (string) $request->input('content', '');

        if (trim($content) === '') {
            return $this->error(42200, '结算单内容为空');
        }

        try {
            $parsed = $this->parser->parseCsv($content, (string) $request->input('format', 'generic'));
        } catch (\Throwable $exception) {
            return $this->error(42200, '解析结算单失败：'.$exception->getMessage());
        }

        $dryRun = $request->dryRun();
        $sha256 = hash('sha256', $content);

        if (! $dryRun) {
            $existing = PaymentReconciliation::query()->where('file_sha256', $sha256)->first();

            if ($existing !== null) {
                return $this->error(40900, "同一份结算单已导入过（批次 #{$existing->id}），如确需重导请改用命令行 --force");
            }
        }

        $result = $this->reconciliationService->reconcile(
            gatewayKey: (string) $request->input('gateway_key'),
            periodStart: Carbon::parse((string) $request->input('period_start'))->startOfDay(),
            periodEnd: Carbon::parse((string) $request->input('period_end'))->endOfDay(),
            statementRows: $parsed['rows'],
            source: 'file',
            fileName: $request->hasFile('file') ? $request->file('file')->getClientOriginalName() : null,
            fileSha256: $dryRun ? null : $sha256,
            format: (string) $request->input('format', 'generic'),
            operator: (string) ($request->user()->username ?? 'admin'),
            dryRun: $dryRun,
        );

        $summary = $result['summary'];
        $summary['skipped_rows'] = $parsed['skipped'];
        $summary['batch_id'] = $result['reconciliation']?->id;

        return $this->success($summary);
    }

    public function resolve(ResolveReconciliationItemRequest $request, int $id): JsonResponse
    {
        $item = $this->reconciliationService->resolveItem(
            $id,
            $request->note(),
            (string) ($request->user()->username ?? 'admin'),
        );

        if ($item === null) {
            return $this->error(40400, '差异记录不存在');
        }

        return $this->success([
            'id' => (int) $item->id,
            'resolved_at' => optional($item->resolved_at)->toDateTimeString(),
            'resolved_by' => $item->resolved_by,
            'resolve_note' => $item->resolve_note,
        ]);
    }

    public function feeSummary(SummarizePaymentFeeRequest $request): JsonResponse
    {
        return $this->success(
            $this->reconciliationService->feeSummary(
                $request->periodStart(),
                $request->periodEnd(),
                $request->gatewayKey(),
            )
        );
    }
}
