<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Constants\PaymentGatewayCode;
use App\Models\PaymentReconciliation;
use App\Services\Finance\ChannelReconciliationService;
use App\Services\Finance\Support\PaymentStatementParser;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * 支付渠道对账。
 *
 * 输入是渠道商户后台导出的结算单（CSV/TSV），与本地 `payments` 三向比对：
 * 金额不符、渠道单边（掉单）、我方单边（虚记/已退款未同步）。
 *
 * 用法：
 *   php artisan finance:reconcile-payment-channel --gateway=epay \
 *     --from=2026-12-01 --to=2026-12-10 --file=/tmp/epay-20261201-20261210.csv
 *
 * 先跑 --dry-run 看匹配率，确认口径对得上再正式入库。
 */
class ReconcilePaymentChannelCommand extends Command
{
    protected $signature = 'finance:reconcile-payment-channel
        {--gateway= : 渠道标识（epay / alipay / wxpay 等，见支付网关配置）}
        {--from= : 对账区间起，如 2026-12-01}
        {--to= : 对账区间止，如 2026-12-10（含当天）}
        {--file= : 渠道结算单文件路径（CSV / TSV）}
        {--format=generic : 解析器标识，仅用于记录来源格式}
        {--dry-run : 只比对不入库}
        {--force : 忽略同一份结算单已导入过的检查}
        {--json : 以 JSON 输出结果}';

    protected $description = '导入支付渠道结算单，与本地支付记录比对，输出差异批次';

    public function handle(
        ChannelReconciliationService $reconciliationService,
        PaymentStatementParser $parser,
    ): int {
        $gateway = PaymentGatewayCode::normalize(trim((string) $this->option('gateway')));
        $file = trim((string) $this->option('file'));
        $fromRaw = trim((string) $this->option('from'));
        $toRaw = trim((string) $this->option('to'));

        if ($gateway === '' || $file === '' || $fromRaw === '' || $toRaw === '') {
            $this->error('必须提供 --gateway、--from、--to、--file');

            return self::FAILURE;
        }

        if (! is_file($file) || ! is_readable($file)) {
            $this->error("结算单不可读：{$file}");

            return self::FAILURE;
        }

        try {
            $periodStart = Carbon::parse($fromRaw)->startOfDay();
            $periodEnd = Carbon::parse($toRaw)->endOfDay();
        } catch (\Throwable) {
            $this->error('--from / --to 不是合法日期');

            return self::FAILURE;
        }

        if ($periodStart->greaterThan($periodEnd)) {
            $this->error('--from 不能晚于 --to');

            return self::FAILURE;
        }

        $content = (string) file_get_contents($file);
        $sha256 = hash('sha256', $content);

        if (! (bool) $this->option('force')) {
            $existing = PaymentReconciliation::query()->where('file_sha256', $sha256)->first();

            if ($existing !== null) {
                $this->warn("同一份结算单已导入过（批次 #{$existing->id}，{$existing->created_at}）。如需重导请加 --force");

                return self::FAILURE;
            }
        }

        try {
            $parsed = $parser->parseCsv($content, (string) $this->option('format'));
        } catch (\Throwable $exception) {
            $this->error('解析结算单失败：'.$exception->getMessage());

            return self::FAILURE;
        }

        $result = $reconciliationService->reconcile(
            gatewayKey: $gateway,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            statementRows: $parsed['rows'],
            source: 'file',
            fileName: basename($file),
            fileSha256: $sha256,
            format: (string) $this->option('format'),
            operator: 'artisan',
            dryRun: (bool) $this->option('dry-run'),
        );

        $summary = $result['summary'];
        $summary['skipped_rows'] = $parsed['skipped'];
        $summary['batch_id'] = $result['reconciliation']?->id;

        if ((bool) $this->option('json')) {
            $this->line(json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info("渠道：{$gateway}（".PaymentGatewayCode::label($gateway).'）');
        $this->info("区间：{$summary['period_start']} ~ {$summary['period_end']}");
        $this->line('账单行数：'.$summary['channel_rows'].'（跳过脏行 '.$parsed['skipped'].'）');
        $this->line('我方笔数：'.$summary['local_rows']);
        $this->line('匹配：'.$summary['matched_rows']);

        $this->newLine();
        $this->line('差异：');
        $this->line('  金额不符：'.$summary['amount_mismatch_rows']);
        $this->line('  渠道单边（疑似掉单）：'.$summary['channel_only_rows']);
        $this->line('  我方单边（疑似虚记）：'.$summary['local_only_rows']);
        $this->line('  账单内重复：'.$summary['duplicate_rows']);

        $this->newLine();
        $this->line('渠道合计：'.$summary['channel_total_amount']);
        $this->line('我方合计：'.$summary['local_total_amount']);
        $this->line('差额：'.$summary['diff_total_amount']);

        $mismatchTotal = $summary['amount_mismatch_rows'] + $summary['channel_only_rows']
            + $summary['local_only_rows'] + $summary['duplicate_rows'];

        if ($mismatchTotal > 0) {
            $this->warn("存在 {$mismatchTotal} 条差异，请在后台「财务 → 渠道对账」逐条核实。");
        } else {
            $this->info('本次对账无差异。');
        }

        if ((bool) $this->option('dry-run')) {
            $this->comment('--dry-run：未写入数据库');
        } else {
            $this->info('已写入批次 #'.$summary['batch_id']);
        }

        return self::SUCCESS;
    }
}
