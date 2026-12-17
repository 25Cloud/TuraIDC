<?php

declare(strict_types=1);

namespace App\Services\System;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV 导出。
 *
 * 四个必须处理的细节，少一个就会出问题：
 *
 * 1. **UTF-8 BOM**。不加 BOM，Excel 打开中文 CSV 全是乱码。
 *    这是国内运营最常见的投诉，不是可选项。
 *
 * 2. **流式输出**。用 `chunk()` 逐批写而不是先 `get()` 全量再拼字符串：
 *    订单表几万行时全量加载会把 PHP 内存打爆（项目 memory_limit 是 1024M，
 *    但一次导出 10 万行订单仍可能撑不住）。
 *
 * 3. **字段白名单**。导出内容由调用方明确给出列定义，
 *    绝不 `toArray()` 整行倒出——那样会把密码哈希、密钥、内部 ID 一起导出去。
 *
 * 4. **CSV 注入防护**。以 `=` `+` `-` `@` 开头的单元格会被 Excel 当公式执行，
 *    用户昵称填 `=cmd|...` 就能在打开表格的运营电脑上执行命令。
 *    必须前置单引号转义。
 */
class CsvExporter
{
    /** 需要防护的公式起始字符 */
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * 生成 CSV 流式响应。
     *
     * @param  string  $filename  文件名（不含扩展名）
     * @param  array<int, array{key: string, title: string}>  $columns  列定义：key 取数、title 表头
     * @param  iterable<int, mixed>  $rows  数据源，支持生成器/游标/chunk 回调
     */
    public function stream(string $filename, array $columns, iterable $rows): StreamedResponse
    {
        $safeName = $this->safeFilename($filename);

        return response()->streamDownload(function () use ($columns, $rows): void {
            $handle = fopen('php://output', 'wb');

            if ($handle === false) {
                return;
            }

            // UTF-8 BOM：Excel 靠它识别编码，否则中文全乱码
            fwrite($handle, "\xEF\xBB\xBF");

            // 表头
            fputcsv($handle, array_map(static fn (array $col): string => (string) $col['title'], $columns));

            foreach ($rows as $row) {
                $line = [];
                foreach ($columns as $column) {
                    $line[] = $this->sanitize($this->valueOf($row, (string) $column['key']));
                }
                fputcsv($handle, $line);
            }

            fclose($handle);
        }, $safeName.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * 从行里取值。
     *
     * 支持数组与对象（Eloquent 模型 / stdClass），支持点号取嵌套。
     */
    private function valueOf(mixed $row, string $key): string
    {
        $value = data_get($row, $key);

        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '是' : '否';
        }

        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }

    /**
     * CSV 注入防护。
     *
     * Excel / WPS 会把以 = + - @ 开头的单元格当公式执行，
     * 前置一个单引号让它变成纯文本。制表符与回车同理。
     */
    private function sanitize(string $value): string
    {
        if ($value === '') {
            return '';
        }

        foreach (self::FORMULA_PREFIXES as $prefix) {
            if (str_starts_with($value, $prefix)) {
                return "'".$value;
            }
        }

        return $value;
    }

    /**
     * 文件名安全化：去掉路径分隔符与控制字符，
     * 防止 `../../` 之类的构造让浏览器把文件存到意外位置。
     */
    private function safeFilename(string $filename): string
    {
        $cleaned = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]/u', '', $filename) ?? '';

        return $cleaned === '' ? 'export' : mb_substr($cleaned, 0, 80);
    }
}
