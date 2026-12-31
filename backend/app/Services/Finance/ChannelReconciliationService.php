<?php

declare(strict_types=1);
// Portions Copyright © 2026 Hitmux LLC.

namespace App\Services\Finance;

use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\PaymentReconciliationItem;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 支付渠道对账。
 *
 * 解决的问题：此前只有「内部」一致性检查（账单↔订单、网关分布），
 * 从来没有拿我方 `payments` 与渠道结算单核对过。于是渠道掉单（用户付了、
 * 回调没到）、我方漏记/多记、渠道手续费后到账金额不一致，全都发现不了。
 *
 * 比对口径：
 *  - 只比 `payments.status = SUCCESS` 且 `paid_at` 落在对账区间内的记录；
 *  - 金额容差 0.01（与回调金额校验一致）；
 *  - 先按 payment_no 匹配，匹配不到再按 trade_no 兜底（渠道单号也可能是一致的）。
 *
 * 差异只落「对不上」的行：正常匹配占绝大多数，全量落库没有查询价值。
 */
class ChannelReconciliationService
{
    /** 金额容差：与 PaymentService 回调金额校验保持一致 */
    private const AMOUNT_TOLERANCE = 0.01;

    /**
     * 导入渠道结算单并与本地支付记录比对。
     *
     * @param  array<int, array<string, mixed>>  $statementRows  解析后的账单行
     * @return array{reconciliation: ?PaymentReconciliation, summary: array<string, mixed>}
     */
    public function reconcile(
        string $gatewayKey,
        Carbon $periodStart,
        Carbon $periodEnd,
        array $statementRows,
        string $source = 'file',
        ?string $fileName = null,
        ?string $fileSha256 = null,
        string $format = 'generic',
        ?string $operator = null,
        bool $dryRun = false,
    ): array {
        $gatewayKey = PaymentGatewayCode::normalize($gatewayKey);

        $localByPaymentNo = [];
        $localByTradeNo = [];
        $localRows = [];
        $localCount = 0;
        $localTotal = 0.0;

        Payment::query()
            ->select(['id', 'payment_no', 'trade_no', 'amount', 'paid_at', 'fee_amount'])
            ->where('gateway_key', $gatewayKey)
            ->where('status', PaymentStatus::SUCCESS)
            ->whereBetween('paid_at', [$periodStart, $periodEnd])
            ->orderBy('id')
            ->chunkById(500, function ($payments) use (&$localByPaymentNo, &$localByTradeNo, &$localRows, &$localCount, &$localTotal): void {
                foreach ($payments as $payment) {
                    $row = [
                        'id' => (int) $payment->id,
                        'payment_no' => (string) $payment->payment_no,
                        'trade_no' => $payment->trade_no !== null ? (string) $payment->trade_no : null,
                        'amount' => round((float) $payment->amount, 2),
                        'paid_at' => optional($payment->paid_at)->toDateTimeString(),
                        'fee_amount' => $payment->fee_amount,
                    ];

                    $localRows[$row['id']] = $row;
                    $localByPaymentNo[$row['payment_no']] = $row;
                    if ($row['trade_no'] !== null && $row['trade_no'] !== '') {
                        $localByTradeNo[$row['trade_no']] = $row;
                    }
                    $localCount++;
                    $localTotal += (float) $payment->amount;
                }
            }, 'id');

        $matchedLocalIds = [];
        $items = [];
        $feeBackfills = [];
        $channelTotal = 0.0;
        $matchedRows = 0;
        $duplicateSeen = [];

        foreach ($statementRows as $row) {
            $paymentNo = $this->nullIfBlank($row['payment_no'] ?? null);
            $tradeNo = $this->nullIfBlank($row['trade_no'] ?? null);
            $channelAmount = $this->toFloat($row['amount'] ?? null);

            if ($channelAmount !== null) {
                $channelTotal += $channelAmount;
            }

            // 账单内重复：同一单号出现多次，渠道导出重复。单独标出，不静默取一条
            $dedupeKey = $paymentNo ?? $tradeNo;
            if ($dedupeKey !== null && isset($duplicateSeen[$dedupeKey])) {
                $items[] = [
                    'mismatch_type' => PaymentReconciliationItem::TYPE_DUPLICATE,
                    'payment_no' => $paymentNo,
                    'trade_no' => $tradeNo,
                    'channel_amount' => $channelAmount,
                    'local_amount' => null,
                    'diff_amount' => 0,
                    'paid_at' => $row['paid_at'] ?? null,
                    'detail' => '同一单号在账单内重复出现（第 '.($duplicateSeen[$dedupeKey] + 1).' 次）',
                ];
                $duplicateSeen[$dedupeKey]++;

                continue;
            }

            if ($dedupeKey !== null) {
                $duplicateSeen[$dedupeKey] = 1;
            }

            $local = null;
            if ($paymentNo !== null) {
                $local = $localByPaymentNo[$paymentNo] ?? null;
            }

            if ($local === null && $tradeNo !== null) {
                $local = $localByTradeNo[$tradeNo] ?? null;
            }

            // 渠道单边：渠道有、我方无 —— 掉单或回调丢失
            if (! is_array($local)) {
                $items[] = [
                    'mismatch_type' => PaymentReconciliationItem::TYPE_CHANNEL_ONLY,
                    'payment_no' => $paymentNo,
                    'trade_no' => $tradeNo,
                    'channel_amount' => $channelAmount,
                    'local_amount' => null,
                    'diff_amount' => $channelAmount ?? 0,
                    'paid_at' => $row['paid_at'] ?? null,
                    'detail' => $row['error'] ?? '渠道有该笔，我方无对应支付记录',
                ];

                continue;
            }

            $matchedLocalIds[(int) $local['id']] = true;
            $localAmount = (float) $local['amount'];
            $diff = $channelAmount === null ? 0.0 : round($channelAmount - $localAmount, 2);

            // 金额不符：注意渠道「到账金额」通常已扣手续费，可能与订单应收不等。
            // 这类差异本身可能是正常的，所以 detail 里给出手续费线索，便于人工判断。
            if ($channelAmount !== null && abs($diff) > self::AMOUNT_TOLERANCE) {
                $fee = $this->toFloat($row['fee'] ?? null);
                $hint = $fee !== null && abs(round($localAmount - $fee - $channelAmount, 2)) <= self::AMOUNT_TOLERANCE
                    ? '差额等于渠道手续费，疑似到账口径差异'
                    : '金额不符，需核实';

                $items[] = [
                    'mismatch_type' => PaymentReconciliationItem::TYPE_AMOUNT_MISMATCH,
                    'payment_no' => (string) $local['payment_no'],
                    'trade_no' => $tradeNo ?? ($local['trade_no'] !== null ? (string) $local['trade_no'] : null),
                    'channel_amount' => $channelAmount,
                    'local_amount' => $localAmount,
                    'diff_amount' => $diff,
                    'paid_at' => $row['paid_at'] ?? $local['paid_at'],
                    'detail' => $hint,
                ];

                continue;
            }

            $matchedRows++;

            // 顺手回填手续费：记录待回填集合，仅在非 dry-run 时于事务内落库
            if (! $dryRun && $local['fee_amount'] === null) {
                $fee = $this->toFloat($row['fee'] ?? null);
                if ($fee !== null) {
                    $feeBackfills[(int) $local['id']] = [
                        'payment_id' => (int) $local['id'],
                        'fee' => $fee,
                    ];
                }
            }
        }

        $localTotal = round($localTotal, 2);

        // 我方单边：我方有、渠道无 —— 虚记或已退款未同步
        foreach ($localRows as $local) {
            if (isset($matchedLocalIds[(int) $local['id']])) {
                continue;
            }

            $items[] = [
                'mismatch_type' => PaymentReconciliationItem::TYPE_LOCAL_ONLY,
                'payment_no' => (string) $local['payment_no'],
                'trade_no' => $local['trade_no'] !== null ? (string) $local['trade_no'] : null,
                'channel_amount' => null,
                'local_amount' => (float) $local['amount'],
                'diff_amount' => round(-(float) $local['amount'], 2),
                'paid_at' => $local['paid_at'],
                'detail' => '我方有该笔，渠道结算单中未找到',
            ];
        }

        $countByType = array_count_values(array_map(
            static fn (array $item): string => $item['mismatch_type'],
            $items
        ));

        $summary = [
            'gateway_key' => $gatewayKey,
            'period_start' => $periodStart->toDateTimeString(),
            'period_end' => $periodEnd->toDateTimeString(),
            'channel_rows' => count($statementRows),
            'local_rows' => $localCount,
            'matched_rows' => $matchedRows,
            'amount_mismatch_rows' => $countByType[PaymentReconciliationItem::TYPE_AMOUNT_MISMATCH] ?? 0,
            'channel_only_rows' => $countByType[PaymentReconciliationItem::TYPE_CHANNEL_ONLY] ?? 0,
            'local_only_rows' => $countByType[PaymentReconciliationItem::TYPE_LOCAL_ONLY] ?? 0,
            'duplicate_rows' => $countByType[PaymentReconciliationItem::TYPE_DUPLICATE] ?? 0,
            'channel_total_amount' => number_format($channelTotal, 2, '.', ''),
            'local_total_amount' => number_format($localTotal, 2, '.', ''),
            'diff_total_amount' => number_format(round($channelTotal - $localTotal, 2), 2, '.', ''),
            'dry_run' => $dryRun,
        ];

        if ($dryRun) {
            return ['reconciliation' => null, 'summary' => $summary];
        }

        ksort($feeBackfills, SORT_NUMERIC);

        $reconciliation = DB::transaction(function () use (
            $summary, $items, $feeBackfills, $source, $fileName, $fileSha256, $format, $operator
        ): PaymentReconciliation {
            foreach (array_chunk(array_keys($feeBackfills), 500) as $paymentIdChunk) {
                $paymentsToBackfill = Payment::query()
                    ->whereIn('id', $paymentIdChunk)
                    ->whereNull('fee_amount')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id', 'amount', 'fee_amount', 'settled_amount']);

                foreach ($paymentsToBackfill as $paymentToBackfill) {
                    $feeItem = $feeBackfills[(int) $paymentToBackfill->id] ?? null;
                    if ($feeItem !== null) {
                        $this->backfillFee($paymentToBackfill, ['fee' => $feeItem['fee']]);
                    }
                }
            }

            $reconciliation = PaymentReconciliation::query()->create([
                'gateway_key' => $summary['gateway_key'],
                'period_start' => $summary['period_start'],
                'period_end' => $summary['period_end'],
                'source' => $source,
                'file_name' => $fileName,
                'file_sha256' => $fileSha256,
                'format' => $format,
                'channel_rows' => $summary['channel_rows'],
                'local_rows' => $summary['local_rows'],
                'matched_rows' => $summary['matched_rows'],
                'amount_mismatch_rows' => $summary['amount_mismatch_rows'],
                'channel_only_rows' => $summary['channel_only_rows'],
                'local_only_rows' => $summary['local_only_rows'],
                'channel_total_amount' => $summary['channel_total_amount'],
                'local_total_amount' => $summary['local_total_amount'],
                'diff_total_amount' => $summary['diff_total_amount'],
                'status' => 'completed',
                'operator' => $operator,
            ]);

            foreach (array_chunk($items, 500) as $chunk) {
                $rows = array_map(static fn (array $item): array => [
                    'reconciliation_id' => $reconciliation->id,
                    'mismatch_type' => $item['mismatch_type'],
                    'payment_no' => $item['payment_no'],
                    'trade_no' => $item['trade_no'],
                    'channel_amount' => $item['channel_amount'],
                    'local_amount' => $item['local_amount'],
                    'diff_amount' => $item['diff_amount'],
                    'paid_at' => $item['paid_at'],
                    'detail' => mb_substr((string) ($item['detail'] ?? ''), 0, 490),
                    'created_at' => now(),
                    'updated_at' => now(),
                ], $chunk);

                PaymentReconciliationItem::query()->insert($rows);
            }

            return $reconciliation;
        });

        return ['reconciliation' => $reconciliation, 'summary' => $summary];
    }

    /**
     * 回填渠道手续费与结算金额。
     *
     * 只填 NULL，不覆盖已有值：已有值代表某个渠道更权威的回报，
     * 用另一份账单覆盖会造成口径来回跳。
     *
     * @param  array<string, mixed>  $row
     */
    private function backfillFee(Payment $payment, array $row): void
    {
        $fee = $this->toFloat($row['fee'] ?? null);

        if ($fee === null || $payment->fee_amount !== null) {
            return;
        }

        $payment->forceFill([
            'fee_amount' => number_format($fee, 2, '.', ''),
            'settled_amount' => number_format(round((float) $payment->amount - $fee, 2), 2, '.', ''),
        ])->save();
    }

    /**
     * 渠道手续费与净收入汇总。
     *
     * 单独成一个视图而不是改既有报表：既有报表按「账单」聚合（一张账单可能余额 + 网关混合支付），
     * 而手续费是「网关支付」维度的事，混进同一个口径会让收入与净收入对不上账。
     *
     * `fee_coverage` 是手续费覆盖率——渠道不总是回传手续费，
     * 解析不到的记录净收入等同毛收入，这个比例提醒读者别把净收入当精确值。
     *
     * @return array<string, mixed>
     */
    public function feeSummary(Carbon $periodStart, Carbon $periodEnd, ?string $gatewayKey = null): array
    {
        // 用 DB::table 而不是 Payment::query()：这是纯聚合查询，不返回 Payment 实体，
        // 用模型查询会让聚合列变成「未定义属性」，也让 PHPStan 无法静态确认列名。
        $rows = DB::table('payments')
            ->where('status', PaymentStatus::SUCCESS)
            ->whereNull('deleted_at')
            ->when($gatewayKey !== null && trim($gatewayKey) !== '', function ($query) use ($gatewayKey): void {
                $query->where('gateway_key', PaymentGatewayCode::normalize($gatewayKey));
            })
            ->whereBetween('paid_at', [$periodStart, $periodEnd])
            ->selectRaw('gateway_key')
            ->selectRaw('COUNT(*) as payment_count')
            ->selectRaw('COALESCE(SUM(amount), 0) as gross_amount')
            ->selectRaw('COALESCE(SUM(fee_amount), 0) as fee_amount')
            ->selectRaw('SUM(CASE WHEN fee_amount IS NOT NULL THEN 1 ELSE 0 END) as fee_known_count')
            ->groupBy('gateway_key')
            ->get();

        $totalGross = 0.0;
        $totalFee = 0.0;
        $totalKnown = 0;
        $totalCount = 0;

        $list = $rows->map(function ($row) use (&$totalGross, &$totalFee, &$totalKnown, &$totalCount): array {
            $gross = round((float) $row->gross_amount, 2);
            $fee = round((float) $row->fee_amount, 2);
            $count = (int) $row->payment_count;
            $known = (int) $row->fee_known_count;

            $totalGross += $gross;
            $totalFee += $fee;
            $totalKnown += $known;
            $totalCount += $count;

            return [
                'gateway_key' => (string) $row->gateway_key,
                'gateway_label' => PaymentGatewayCode::label((string) $row->gateway_key),
                'payment_count' => $count,
                'gross_amount' => number_format($gross, 2, '.', ''),
                'fee_amount' => number_format($fee, 2, '.', ''),
                'net_amount' => number_format(round($gross - $fee, 2), 2, '.', ''),
                'fee_coverage' => $count > 0 ? round($known / $count * 100, 2) : 0.0,
            ];
        })->values()->all();

        return [
            'period_start' => $periodStart->toDateTimeString(),
            'period_end' => $periodEnd->toDateTimeString(),
            'gateways' => $list,
            'totals' => [
                'payment_count' => $totalCount,
                'gross_amount' => number_format($totalGross, 2, '.', ''),
                'fee_amount' => number_format($totalFee, 2, '.', ''),
                'net_amount' => number_format(round($totalGross - $totalFee, 2), 2, '.', ''),
                'fee_coverage' => $totalCount > 0 ? round($totalKnown / $totalCount * 100, 2) : 0.0,
            ],
        ];
    }

    /**
     * 标记差异行已处理。
     */
    public function resolveItem(int $itemId, string $note, ?string $operator = null): ?PaymentReconciliationItem
    {
        $item = PaymentReconciliationItem::query()->find($itemId);

        if ($item === null) {
            return null;
        }

        if ($item->isResolved()) {
            return $item;
        }

        $item->forceFill([
            'resolved_at' => now(),
            'resolved_by' => $operator,
            'resolve_note' => mb_substr($note, 0, 490),
        ])->save();

        return $item;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateBatches(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        return PaymentReconciliation::query()
            ->when(($filters['gateway_key'] ?? '') !== '', fn ($query) => $query->where('gateway_key', $filters['gateway_key']))
            ->when(($filters['start_date'] ?? '') !== '', fn ($query) => $query->where('period_end', '>=', $filters['start_date']))
            ->when(($filters['end_date'] ?? '') !== '', fn ($query) => $query->where('period_start', '<=', $filters['end_date'].' 23:59:59'))
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function batchDetail(int $batchId, array $filters = []): ?array
    {
        $batch = PaymentReconciliation::query()->find($batchId);

        if ($batch === null) {
            return null;
        }

        $items = $batch->items()
            ->when(($filters['mismatch_type'] ?? '') !== '', fn ($query) => $query->where('mismatch_type', $filters['mismatch_type']))
            ->when(($filters['resolved'] ?? '') === 'unresolved', fn ($query) => $query->whereNull('resolved_at'))
            ->when(($filters['resolved'] ?? '') === 'resolved', fn ($query) => $query->whereNotNull('resolved_at'))
            ->orderByRaw("FIELD(mismatch_type, 'channel_only', 'amount_mismatch', 'local_only', 'duplicate')")
            ->orderBy('id')
            ->get();

        return [
            'batch' => [
                'id' => (int) $batch->id,
                'gateway_key' => (string) $batch->gateway_key,
                'gateway_label' => PaymentGatewayCode::label((string) $batch->gateway_key),
                'period_start' => optional($batch->period_start)->toDateTimeString(),
                'period_end' => optional($batch->period_end)->toDateTimeString(),
                'source' => (string) $batch->source,
                'file_name' => $batch->file_name,
                'format' => (string) $batch->format,
                'channel_rows' => (int) $batch->channel_rows,
                'local_rows' => (int) $batch->local_rows,
                'matched_rows' => (int) $batch->matched_rows,
                'amount_mismatch_rows' => (int) $batch->amount_mismatch_rows,
                'channel_only_rows' => (int) $batch->channel_only_rows,
                'local_only_rows' => (int) $batch->local_only_rows,
                'channel_total_amount' => (string) $batch->channel_total_amount,
                'local_total_amount' => (string) $batch->local_total_amount,
                'diff_total_amount' => (string) $batch->diff_total_amount,
                'match_rate' => $batch->matchRate(),
                'created_at' => optional($batch->created_at)->toDateTimeString(),
                'operator' => $batch->operator,
            ],
            'items' => $items->map(static fn (PaymentReconciliationItem $item): array => [
                'id' => (int) $item->id,
                'mismatch_type' => (string) $item->mismatch_type,
                'mismatch_type_label' => $item->labelOf((string) $item->mismatch_type),
                'payment_no' => $item->payment_no,
                'trade_no' => $item->trade_no,
                'channel_amount' => $item->channel_amount,
                'local_amount' => $item->local_amount,
                'diff_amount' => (string) $item->diff_amount,
                'paid_at' => optional($item->paid_at)->toDateTimeString(),
                'detail' => $item->detail,
                'resolved_at' => optional($item->resolved_at)->toDateTimeString(),
                'resolved_by' => $item->resolved_by,
                'resolve_note' => $item->resolve_note,
            ])->values()->all(),
        ];
    }

    /** @return array<int, array{value: string, label: string}> */
    public function gatewayOptions(): array
    {
        return array_map(
            static fn (string $gateway): array => ['value' => $gateway, 'label' => PaymentGatewayCode::label($gateway)],
            PaymentGatewayCode::thirdPartyGateways()
        );
    }

    private function nullIfBlank(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function toFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? round((float) $value, 2) : null;
    }
}
