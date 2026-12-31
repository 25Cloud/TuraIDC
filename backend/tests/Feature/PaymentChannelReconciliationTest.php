<?php

declare(strict_types=1);
// Portions Copyright © 2026 Hitmux LLC.

namespace Tests\Feature;

use App\Constants\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\PaymentReconciliationItem;
use App\Models\User;
use App\Services\Finance\ChannelReconciliationService;
use App\Services\Finance\Support\PaymentStatementParser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 支付渠道对账回归。
 *
 * 锁的是「对账结论的正确性」：四类差异必须被正确分派，不能互相串味。
 * 这类判定错了不会报错，只会让财务拿着错误的差异表去查账，所以逐类断言。
 */
class PaymentChannelReconciliationTest extends TestCase
{
    private string $periodStart = '2026-12-01 00:00:00';

    private string $periodEnd = '2026-12-10 23:59:59';

    private ?User $user = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanup();

        // payments.user_id 有外键（ON DELETE RESTRICT），必须有真实用户
        $suffix = bin2hex(random_bytes(4));
        $this->user = User::query()->create([
            'email' => 'recon-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'recon-'.$suffix,
        ]);
        $this->user->forceFill(['balance' => '0.00'])->save();
    }

    protected function tearDown(): void
    {
        $this->cleanup();

        if ($this->user !== null) {
            // 创建用户时会自动生成 user_accounts 行，且该表对 users 是 ON DELETE RESTRICT，
            // 不先清掉就删不掉用户
            DB::table('user_accounts')
                ->where('user_id', (int) $this->user->id)
                ->delete();

            $this->user->forceDelete();
            $this->user = null;
        }

        parent::tearDown();
    }

    /** 清干净本次测试产生的对账批次与支付记录，避免污染其它用例 */
    private function cleanup(): void
    {
        PaymentReconciliationItem::query()->delete();
        PaymentReconciliation::query()->delete();

        Payment::query()
            ->where('gateway_key', 'epay')
            ->where('trace_id', 'like', 'test:%')
            ->forceDelete();
    }

    private function createPayment(string $paymentNo, float $amount, ?string $tradeNo = null, string $paidAt = '2026-12-05 10:00:00'): Payment
    {
        $payment = new Payment;
        $payment->forceFill([
            'payment_no' => $paymentNo,
            'user_id' => (int) $this->user->id,
            'gateway_key' => 'epay',
            'trade_no' => $tradeNo,
            'amount' => number_format($amount, 2, '.', ''),
            'currency' => 'CNY',
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => $paidAt,
            'trace_id' => 'test:'.$paymentNo,
        ])->save();

        return $payment;
    }

    public function test_parser_maps_chinese_headers_and_cleans_amounts(): void
    {
        $csv = "商户订单号,交易号,金额,支付时间\n"
            ."PAY-1,TRADE-1,\"1,299.50\",2026-12-05 10:00:00\n"
            ."PAY-2,TRADE-2,¥88.00,2026-12-05 11:00:00\n";

        $parsed = $this->app->make(PaymentStatementParser::class)->parseCsv($csv);

        $this->assertCount(2, $parsed['rows']);
        $this->assertSame('PAY-1', $parsed['rows'][0]['payment_no']);
        $this->assertSame('TRADE-1', $parsed['rows'][0]['trade_no']);
        $this->assertSame(1299.5, $parsed['rows'][0]['amount']);
        $this->assertSame(88.0, $parsed['rows'][1]['amount']);
        $this->assertSame(0, $parsed['skipped']);
    }

    public function test_parser_skips_alipay_comment_lines_and_bom(): void
    {
        $csv = "\xEF\xBB\xBF#支付宝对账单\n"
            ."#说明行：金额单位为元\n"
            ."商户订单号,支付宝交易号,金额,支付时间\n"
            ."PAY-9,2026120100001,10.00,2026-12-05 09:00:00\n";

        $parsed = $this->app->make(PaymentStatementParser::class)->parseCsv($csv);

        $this->assertCount(1, $parsed['rows']);
        $this->assertSame('PAY-9', $parsed['rows'][0]['payment_no']);
    }

    public function test_parser_decodes_gbk_statements(): void
    {
        $utf8 = "商户订单号,金额\nPAY-GBK,20.00\n";
        $gbk = mb_convert_encoding($utf8, 'GB18030', 'UTF-8');

        $parsed = $this->app->make(PaymentStatementParser::class)->parseCsv($gbk);

        $this->assertSame('PAY-GBK', $parsed['rows'][0]['payment_no']);
        $this->assertSame(20.0, $parsed['rows'][0]['amount']);
    }

    public function test_parser_rejects_statement_without_recognizable_header(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->app->make(PaymentStatementParser::class)->parseCsv("foo,bar\n1,2\n");
    }

    public function test_reconcile_classifies_four_mismatch_types(): void
    {
        // 我方：一笔能对上、一笔金额不符、一笔渠道没有
        $this->createPayment('PAY-OK', 100.00, 'TRADE-OK');
        $this->createPayment('PAY-DIFF', 200.00, 'TRADE-DIFF');
        $this->createPayment('PAY-ORPHAN', 300.00, 'TRADE-ORPHAN');

        $rows = [
            ['payment_no' => 'PAY-OK', 'trade_no' => 'TRADE-OK', 'amount' => 100.00, 'paid_at' => '2026-12-05 10:00:00', 'fee' => null, 'error' => null, 'raw' => []],
            ['payment_no' => 'PAY-DIFF', 'trade_no' => 'TRADE-DIFF', 'amount' => 198.00, 'paid_at' => '2026-12-05 10:00:00', 'fee' => null, 'error' => null, 'raw' => []],
            // 渠道多出来的一笔：掉单
            ['payment_no' => 'PAY-MISSING', 'trade_no' => 'TRADE-MISSING', 'amount' => 50.00, 'paid_at' => '2026-12-06 10:00:00', 'fee' => null, 'error' => null, 'raw' => []],
            // 账单内重复
            ['payment_no' => 'PAY-OK', 'trade_no' => 'TRADE-OK', 'amount' => 100.00, 'paid_at' => '2026-12-05 10:00:00', 'fee' => null, 'error' => null, 'raw' => []],
        ];

        $result = $this->app->make(ChannelReconciliationService::class)->reconcile(
            gatewayKey: 'epay',
            periodStart: Carbon::parse($this->periodStart),
            periodEnd: Carbon::parse($this->periodEnd),
            statementRows: $rows,
            operator: 'tester',
        );

        $summary = $result['summary'];

        $this->assertSame(1, $summary['matched_rows']);
        $this->assertSame(1, $summary['amount_mismatch_rows']);
        $this->assertSame(1, $summary['channel_only_rows']);
        $this->assertSame(1, $summary['local_only_rows']);
        $this->assertSame(1, $summary['duplicate_rows']);

        $batch = $result['reconciliation'];
        $this->assertInstanceOf(PaymentReconciliation::class, $batch);
        $this->assertSame(3, $batch->local_rows);
        $this->assertSame(4, $batch->channel_rows);

        $items = PaymentReconciliationItem::query()->where('reconciliation_id', $batch->id)->get();
        $this->assertCount(4, $items);

        $byType = $items->keyBy('mismatch_type');

        $this->assertSame('PAY-DIFF', $byType[PaymentReconciliationItem::TYPE_AMOUNT_MISMATCH]->payment_no);
        $this->assertSame('-2.00', (string) $byType[PaymentReconciliationItem::TYPE_AMOUNT_MISMATCH]->diff_amount);
        $this->assertSame('PAY-MISSING', $byType[PaymentReconciliationItem::TYPE_CHANNEL_ONLY]->payment_no);
        $this->assertSame('PAY-ORPHAN', $byType[PaymentReconciliationItem::TYPE_LOCAL_ONLY]->payment_no);
        $this->assertSame('PAY-OK', $byType[PaymentReconciliationItem::TYPE_DUPLICATE]->payment_no);
    }

    public function test_reconcile_matches_by_trade_no_when_payment_no_differs(): void
    {
        // 渠道账单里的「商户订单号」缺失，但交易号能对上——不能因此判成单边
        $this->createPayment('PAY-T', 66.00, 'TRADE-T');

        $rows = [
            ['payment_no' => null, 'trade_no' => 'TRADE-T', 'amount' => 66.00, 'paid_at' => '2026-12-05 10:00:00', 'fee' => null, 'error' => null, 'raw' => []],
        ];

        $summary = $this->app->make(ChannelReconciliationService::class)->reconcile(
            gatewayKey: 'epay',
            periodStart: Carbon::parse($this->periodStart),
            periodEnd: Carbon::parse($this->periodEnd),
            statementRows: $rows,
        )['summary'];

        $this->assertSame(1, $summary['matched_rows']);
        $this->assertSame(0, $summary['channel_only_rows']);
        $this->assertSame(0, $summary['local_only_rows']);
    }

    public function test_reconcile_backfills_channel_fee_without_overwriting(): void
    {
        $payment = $this->createPayment('PAY-FEE', 100.00, 'TRADE-FEE');

        $rows = [
            ['payment_no' => 'PAY-FEE', 'trade_no' => 'TRADE-FEE', 'amount' => 100.00, 'paid_at' => '2026-12-05 10:00:00', 'fee' => 0.60, 'error' => null, 'raw' => []],
        ];

        $this->app->make(ChannelReconciliationService::class)->reconcile(
            gatewayKey: 'epay',
            periodStart: Carbon::parse($this->periodStart),
            periodEnd: Carbon::parse($this->periodEnd),
            statementRows: $rows,
        );

        $payment->refresh();
        $this->assertSame('0.60', (string) $payment->fee_amount);
        $this->assertSame('99.40', (string) $payment->settled_amount);

        // 第二次用不同手续费再对一次，不能覆盖已回填的值
        $rows[0]['fee'] = 9.99;
        $this->app->make(ChannelReconciliationService::class)->reconcile(
            gatewayKey: 'epay',
            periodStart: Carbon::parse($this->periodStart),
            periodEnd: Carbon::parse($this->periodEnd),
            statementRows: $rows,
        );

        $payment->refresh();
        $this->assertSame('0.60', (string) $payment->fee_amount);
    }

    public function test_reconcile_amount_hint_detects_fee_shaped_difference(): void
    {
        $this->createPayment('PAY-HINT', 100.00, 'TRADE-HINT');

        // 渠道到账 99.40，手续费 0.60 —— 差额正好等于手续费，应给出提示而不是笼统「金额不符」
        $rows = [
            ['payment_no' => 'PAY-HINT', 'trade_no' => 'TRADE-HINT', 'amount' => 99.40, 'paid_at' => '2026-12-05 10:00:00', 'fee' => 0.60, 'error' => null, 'raw' => []],
        ];

        $this->app->make(ChannelReconciliationService::class)->reconcile(
            gatewayKey: 'epay',
            periodStart: Carbon::parse($this->periodStart),
            periodEnd: Carbon::parse($this->periodEnd),
            statementRows: $rows,
        );

        $item = PaymentReconciliationItem::query()
            ->where('mismatch_type', PaymentReconciliationItem::TYPE_AMOUNT_MISMATCH)
            ->first();

        $this->assertNotNull($item);
        $this->assertStringContainsString('手续费', (string) $item->detail);
    }

    public function test_dry_run_does_not_persist_batch(): void
    {
        $payment = $this->createPayment('PAY-DRY', 10.00, 'TRADE-DRY');

        $result = $this->app->make(ChannelReconciliationService::class)->reconcile(
            gatewayKey: 'epay',
            periodStart: Carbon::parse($this->periodStart),
            periodEnd: Carbon::parse($this->periodEnd),
            statementRows: [
                ['payment_no' => 'PAY-DRY', 'trade_no' => 'TRADE-DRY', 'amount' => 10.00, 'paid_at' => '2026-12-05 10:00:00', 'fee' => 0.30, 'error' => null, 'raw' => []],
            ],
            dryRun: true,
        );

        $this->assertNull($result['reconciliation']);
        $this->assertSame(1, $result['summary']['matched_rows']);
        $this->assertSame(0, PaymentReconciliation::query()->count());
        $this->assertSame(0, PaymentReconciliationItem::query()->count());
        $this->assertNull($payment->fresh()->fee_amount);

        // 非 dryRun 才在事务内回填手续费
        $this->app->make(ChannelReconciliationService::class)->reconcile(
            gatewayKey: 'epay',
            periodStart: Carbon::parse($this->periodStart),
            periodEnd: Carbon::parse($this->periodEnd),
            statementRows: [
                ['payment_no' => 'PAY-DRY', 'trade_no' => 'TRADE-DRY', 'amount' => 10.00, 'paid_at' => '2026-12-05 10:00:00', 'fee' => 0.30, 'error' => null, 'raw' => []],
            ],
            dryRun: false,
        );

        $this->assertSame('0.30', number_format((float) $payment->fresh()->fee_amount, 2, '.', ''));
        $this->assertSame('9.70', number_format((float) $payment->fresh()->settled_amount, 2, '.', ''));
    }

    public function test_resolve_item_marks_resolved_once(): void
    {
        $batch = PaymentReconciliation::query()->create([
            'gateway_key' => 'epay',
            'period_start' => $this->periodStart,
            'period_end' => $this->periodEnd,
            'channel_rows' => 1,
            'local_rows' => 0,
            'matched_rows' => 0,
            'channel_only_rows' => 1,
        ]);

        $item = PaymentReconciliationItem::query()->create([
            'reconciliation_id' => $batch->id,
            'mismatch_type' => PaymentReconciliationItem::TYPE_CHANNEL_ONLY,
            'payment_no' => 'PAY-R',
            'channel_amount' => '10.00',
            'diff_amount' => '10.00',
        ]);

        $service = $this->app->make(ChannelReconciliationService::class);
        $resolved = $service->resolveItem((int) $item->id, '已确认是掉单，手工补记', 'tester');

        $this->assertNotNull($resolved);
        $this->assertTrue($resolved->isResolved());
        $this->assertSame('tester', $resolved->resolved_by);

        $firstResolvedAt = $resolved->resolved_at;

        // 二次标记不应改写结论与时间
        $again = $service->resolveItem((int) $item->id, '另一条备注', 'other');

        $this->assertNotNull($again);
        $this->assertSame($firstResolvedAt->toDateTimeString(), $again->resolved_at->toDateTimeString());
        $this->assertSame('已确认是掉单，手工补记', $again->resolve_note);
    }

    public function test_fee_summary_reports_coverage_and_net_amount(): void
    {
        $service = $this->app->make(ChannelReconciliationService::class);
        $start = Carbon::parse($this->periodStart);
        $end = Carbon::parse($this->periodEnd);

        // 库里可能已有其它测试留下的同期支付记录，因此断言增量而不是绝对值
        $before = $service->feeSummary($start, $end, 'epay')['totals'];

        $withFee = $this->createPayment('PAY-S1', 100.00, 'T-S1');
        $withFee->forceFill(['fee_amount' => '0.60', 'settled_amount' => '99.40'])->save();

        // 没有手续费的记录也要计入毛收入，覆盖率要能体现出来
        $this->createPayment('PAY-S2', 50.00, 'T-S2');

        $after = $service->feeSummary($start, $end, 'epay')['totals'];

        $this->assertSame(2, $after['payment_count'] - $before['payment_count']);
        $this->assertSame(
            150.0,
            round((float) $after['gross_amount'] - (float) $before['gross_amount'], 2)
        );
        $this->assertSame(
            0.6,
            round((float) $after['fee_amount'] - (float) $before['fee_amount'], 2)
        );
        $this->assertSame(
            149.4,
            round((float) $after['net_amount'] - (float) $before['net_amount'], 2)
        );

        // 新增两笔里只有一笔带手续费
        $newCount = $after['payment_count'] - $before['payment_count'];
        $newKnown = ($after['fee_coverage'] / 100 * $after['payment_count'])
            - ($before['fee_coverage'] / 100 * $before['payment_count']);
        $this->assertSame(1.0, round($newKnown, 2));
        $this->assertSame(2, $newCount);
    }
}
