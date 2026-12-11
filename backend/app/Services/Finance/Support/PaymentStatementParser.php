<?php

declare(strict_types=1);

namespace App\Services\Finance\Support;

use Illuminate\Support\Carbon;

/**
 * 支付渠道结算单解析器。
 *
 * 各渠道导出格式差异很大（支付宝是 GBK + `#` 开头的说明行、易支付是 UTF-8、
 * 微信是带引号的 CSV），但比对逻辑只有一套，所以把差异全部收敛在这里：
 * 解析器只负责把任意结算单转成统一的四元组（payment_no / trade_no / amount / paid_at），
 * 比对层不关心数据从哪个渠道来。
 *
 * 列名匹配用别名表而不是固定下标：渠道随时会调整导出列顺序，按下标解析会静默错位。
 */
class PaymentStatementParser
{
    /**
     * 列别名。键是归一化后的字段名，值是可接受的表头写法（小写、去空格后比较）。
     *
     * 注意 `订单号` 的归属：易支付导出的「订单号」是商户单号（即我方 payment_no），
     * 而「交易号/平台订单号」才是渠道号。若某渠道口径相反，先改这张表再导，
     * 不要在下游用「猜」的。
     *
     * @var array<string, array<int, string>>
     */
    private const HEADER_ALIASES = [
        'payment_no' => [
            'out_trade_no', 'payment_no', 'merchant_order_no', '商户订单号', '商户单号', '订单号', '商户交易单号',
        ],
        'trade_no' => [
            'trade_no', 'transaction_id', 'channel_order_no', '渠道订单号', '交易号', '支付宝交易号',
            '平台订单号', '平台订单', '易支付订单号', '微信订单号', '流水号',
        ],
        'amount' => [
            'amount', 'total_amount', 'money', 'order_amount', '金额', '订单金额', '交易金额',
            '收入金额', '实收金额', '支付金额', '到账金额',
        ],
        'paid_at' => [
            'paid_at', 'pay_time', 'gmt_payment', 'created_at', '支付时间', '交易时间',
            '创建时间', '完成时间', '成功时间',
        ],
        'fee' => [
            'fee', 'poundage', 'channel_fee', '手续费', '商家手续费', '服务费', '渠道手续费',
        ],
    ];

    /**
     * 解析 CSV 结算单。
     *
     * @return array{rows: array<int, array{payment_no: ?string, trade_no: ?string, amount: ?float, paid_at: ?string, fee: ?float, raw: array<int, string>, error: ?string}>, skipped: int}
     */
    public function parseCsv(string $content, string $format = 'generic'): array
    {
        $content = $this->normalizeEncoding($content);

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $header = null;
        $indexes = [];
        $rows = [];
        $skipped = 0;

        foreach ($lines as $line) {
            $line = trim($line);

            // 支付宝对账单以 # 开头的说明行开头；空行也跳过
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $cells = $this->splitLine($line);

            if ($header === null) {
                $mapped = $this->mapHeader($cells);

                // 至少要认出「我方单号」和「金额」，否则这一行不是表头
                if (isset($mapped['payment_no'], $mapped['amount'])) {
                    $header = $cells;
                    $indexes = $mapped;
                }

                continue;
            }

            $row = $this->buildRow($cells, $indexes);

            // 整行都空（渠道导出常见尾部空行）不计入跳过，只计真正的脏行
            if ($row['payment_no'] === null && $row['trade_no'] === null && $row['amount'] === null) {
                continue;
            }

            if ($row['error'] !== null) {
                $skipped++;
            }

            $rows[] = $row;
        }

        if ($header === null) {
            throw new \RuntimeException('结算单缺少可识别的表头：至少需要「商户订单号」与「金额」两列');
        }

        return ['rows' => $rows, 'skipped' => $skipped];
    }

    /**
     * 编码归一化：支付宝导出默认 GBK，直接按 UTF-8 处理后中文列名会变成乱码，
     * 表头别名一个都匹配不上，表现为「结算单缺少可识别的表头」。
     */
    private function normalizeEncoding(string $content): string
    {
        // 去 UTF-8 BOM
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        // mb_convert_encoding 在 PHP 8 里始终返回 string，不会返回 false
        return mb_convert_encoding($content, 'UTF-8', 'GB18030');
    }

    /**
     * 拆一行 CSV：支持双引号包裹与双写转义。不用 str_getcsv 是为了同时兼容
     * 制表符分隔的导出（部分渠道提供 TSV）。
     *
     * @return array<int, string>
     */
    private function splitLine(string $line): array
    {
        $delimiter = substr_count($line, "\t") > substr_count($line, ',') ? "\t" : ',';

        $cells = str_getcsv($line, $delimiter, '"', '\\');

        return array_map(static fn ($cell): string => trim((string) $cell), $cells);
    }

    /**
     * 表头 → 下标映射。
     *
     * @param  array<int, string>  $cells
     * @return array<string, int>
     */
    private function mapHeader(array $cells): array
    {
        $mapped = [];

        foreach ($cells as $index => $cell) {
            $normalized = $this->normalizeHeader($cell);

            if ($normalized === '') {
                continue;
            }

            foreach (self::HEADER_ALIASES as $field => $aliases) {
                if (isset($mapped[$field])) {
                    continue;
                }

                if (in_array($normalized, $aliases, true)) {
                    $mapped[$field] = $index;

                    break;
                }
            }
        }

        return $mapped;
    }

    private function normalizeHeader(string $cell): string
    {
        $cell = trim($cell);

        // 去引号、全角空格、常见单位后缀
        $cell = str_replace(['"', '“', '”', "\u{3000}"], '', $cell);
        $cell = preg_replace('/\(.*?\)|（.*?）/u', '', $cell) ?? $cell;
        $cell = str_replace([' ', "\t"], '', $cell);

        return mb_strtolower($cell);
    }

    /**
     * @param  array<int, string>  $cells
     * @param  array<string, int>  $indexes
     * @return array{payment_no: ?string, trade_no: ?string, amount: ?float, paid_at: ?string, fee: ?float, raw: array<int, string>, error: ?string}
     */
    private function buildRow(array $cells, array $indexes): array
    {
        $pick = static fn (string $field): ?string => isset($indexes[$field])
            ? ($cells[$indexes[$field]] ?? null)
            : null;

        $paymentNo = $this->nullIfBlank($pick('payment_no'));
        $tradeNo = $this->nullIfBlank($pick('trade_no'));
        $amount = $this->parseAmount($pick('amount'));
        $fee = $this->parseAmount($pick('fee'));
        $paidAt = $this->parseDateTime($pick('paid_at'));

        $error = null;

        if ($paymentNo === null && $tradeNo === null) {
            $error = '缺少订单号与渠道交易号';
        } elseif ($amount === null) {
            $error = '金额无法解析';
        }

        return [
            'payment_no' => $paymentNo,
            'trade_no' => $tradeNo,
            'amount' => $amount,
            'paid_at' => $paidAt,
            'fee' => $fee,
            'raw' => array_map(static fn ($cell): string => (string) $cell, $cells),
            'error' => $error,
        ];
    }

    private function nullIfBlank(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** 金额清洗：去千分位、货币符号、全角数字，负数保留符号 */
    private function parseAmount(?string $value): ?float
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $value = str_replace(['¥', '￥', '$', ',', '，', ' '], '', $value);
        // 全角数字与符号转半角
        $value = mb_convert_kana($value, 'as', 'UTF-8');

        if (! is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    /**
     * 时间解析：渠道导出常见 `2026-12-11 10:00:00`、`2026/12/11 10:00`、`20261211100000`。
     * 解析失败返回 null 而不是抛错——时间缺失不应中断整批对账。
     */
    private function parseDateTime(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{14}$/', $value) === 1) {
            return Carbon::createFromFormat('YmdHis', $value)?->format('Y-m-d H:i:s');
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
