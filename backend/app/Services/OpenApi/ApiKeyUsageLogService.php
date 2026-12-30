<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Support\SqlLike;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * 两条对客 API 链路的共用调用审计。
 *
 * 开放接口（/api/v2/open）与魔方财务对接（/api/v2/zjmf）协议不同，但「谁在什么时间
 * 从哪个 IP 调了哪个路径、结果如何」是同一种事实，因此共用一张表，用 channel 区分归属。
 */
class ApiKeyUsageLogService
{
    /** 洞察样本硬上限：最近 24 小时最多读取 1000 条明细（不把大表排序装载进内存）。 */
    public const INSIGHT_SAMPLE_LIMIT = 1000;

    /** 洞察路由排行条数上限。 */
    private const INSIGHT_ROUTE_LIMIT = 20;

    /** 洞察告警明细条数上限。 */
    private const INSIGHT_ALERT_LIMIT = 20;

    /** 导出硬上限：无论 page_size/导出参数如何，最多 1000 行。 */
    public const EXPORT_LIMIT = 1000;

    /** 正常分页硬上限。 */
    public const PAGE_SIZE_MAX = 100;

    public function record(
        int $apiKeyId,
        int $userId,
        string $method,
        string $path,
        int $statusCode,
        string $ip,
        int $durationMs,
        string $channel = ApiKeyUsageLog::CHANNEL_OPEN_API,
        ?string $requestId = null,
        ?int $businessCode = null,
    ): ApiKeyUsageLog {
        $requestId = $requestId === null ? null : trim($requestId);
        $requestId = $requestId === null || $requestId === '' ? null : mb_substr($requestId, 0, 64);

        // 继续用 forceCreate 写入审计元数据，保持旧调用方无需感知新增的可空列；
        // 返回日志模型供认证链路在同一行上补充告警事件（alert_event）。
        return ApiKeyUsageLog::query()->forceCreate([
            'api_key_id' => $apiKeyId,
            'user_id' => $userId,
            'channel' => $channel,
            'method' => $method,
            'path' => mb_substr($path, 0, 250),
            'status_code' => $statusCode,
            'ip' => $ip,
            'duration_ms' => max($durationMs, 0),
            'request_id' => $requestId,
            'business_code' => $businessCode,
            'created_at' => now(),
        ]);
    }

    /**
     * 在同一行审计记录上补充报价结果统计（不保存请求/响应原文、配置值或上游消息）。
     *
     * 独立方法而非扩展 record() 参数，保持既有调用方及测试替身签名兼容。
     *
     * @param  array{quote_items?: int|null, quote_failed?: int|null, quote_reason?: string|null}  $outcome
     */
    public function attachQuoteOutcome(ApiKeyUsageLog $entry, array $outcome): void
    {
        if ($outcome === []) {
            return;
        }

        $values = $outcome;
        // 部分 MySQL 5.7 环境首个时间戳列隐式带 ON UPDATE，显式保留原请求时间。
        $createdAt = $entry->getRawOriginal('created_at');
        if ($createdAt !== null) {
            $values['created_at'] = $createdAt;
        }

        ApiKeyUsageLog::query()->whereKey($entry->getKey())->update($values);

        foreach ($outcome as $column => $value) {
            $entry->setAttribute($column, $value);
        }
    }

    /**
     * 单个 API 密钥的只读调用报告。
     *
     * 口径：
     *   - 范围固定为 channel=open_api + api_key_id + user_id（三方同时限定，避免错配日志串号）；
     *   - trend 固定展示本密钥最近 7 个自然日概览，不受明细筛选/翻页影响；
     *   - insights 固定取最近 24 小时最近 1000 条有界样本，按路由聚合 calls/P95/错误码；
     *   - 明细列表只输出审计元数据（IP/耗时/request_id/business_code/quote 结果/告警事件），
     *     绝不返回请求体、响应体、Authorization/令牌、查询串或其它账号数据；
     *   - export=true 时只返回最多 1000 行明细（page=1, page_size=1000），控制器据此输出 CSV。
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function report(ApiKey $key, array $filters): array
    {
        $export = ! empty($filters['export']);
        $page = $export ? 1 : max((int) ($filters['page'] ?? 1), 1);
        $pageSize = $export
            ? self::EXPORT_LIMIT
            : min(max((int) ($filters['page_size'] ?? 50), 1), self::PAGE_SIZE_MAX);

        $query = $this->filteredQuery($key, $filters);
        $total = (int) (clone $query)->count();
        $rows = (clone $query)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $pageSize)
            ->get($this->detailColumns());

        return [
            'list' => $rows->map(fn (ApiKeyUsageLog $row): array => $this->presentDetail($row))->all(),
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'trend' => $this->trend($key),
            'insights' => $export ? null : $this->insights($key),
        ];
    }

    /**
     * 导出最多 1000 行明细为 CSV 文本（含表头与 UTF-8 BOM）。
     *
     * 所有单元格经过公式注入防护：以 = + - @、制表符、回车或前导空白后跟公式字符的
     * 内容前加单引号，使电子表格按普通文本显示而不是执行；绝不导出请求/响应原文。
     *
     * @param  array<string, mixed>  $filters
     */
    public function exportCsv(ApiKey $key, array $filters): string
    {
        $rows = $this->filteredQuery($key, $filters)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::EXPORT_LIMIT)
            ->get($this->detailColumns());
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, [
            'created_at', 'request_id', 'method', 'path', 'status_code', 'business_code',
            'duration_ms', 'ip', 'quote_items', 'quote_failed', 'quote_reason', 'alert_event',
        ], ',', '"', '');
        foreach ($rows as $row) {
            $item = $this->presentDetail($row);
            fputcsv($stream, array_map(
                fn (mixed $value): string => $this->csvSafeCell($value),
                [
                    $item['created_at'], $item['request_id'], $item['method'], $item['path'],
                    $item['status_code'], $item['business_code'], $item['duration_ms'], $item['ip'],
                    $item['quote_items'], $item['quote_failed'], $item['quote_reason'], $item['alert_event'],
                ]
            ), ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv === false ? '' : $csv;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ApiKeyUsageLog>
     */
    private function filteredQuery(ApiKey $key, array $filters): Builder
    {
        $query = ApiKeyUsageLog::query()
            ->where('channel', ApiKeyUsageLog::CHANNEL_OPEN_API)
            ->where('api_key_id', (int) $key->id)
            ->where('user_id', (int) $key->user_id);

        if (isset($filters['from']) && $filters['from'] !== '') {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['from'])->startOfDay());
        }
        if (isset($filters['to']) && $filters['to'] !== '') {
            $query->where('created_at', '<', Carbon::parse((string) $filters['to'])->startOfDay()->addDay());
        }
        if (isset($filters['business_code']) && $filters['business_code'] !== '') {
            $query->where('business_code', (int) $filters['business_code']);
        }
        if (isset($filters['request_id']) && trim((string) $filters['request_id']) !== '') {
            $query->where('request_id', trim((string) $filters['request_id']));
        }
        if (isset($filters['path']) && trim((string) $filters['path']) !== '') {
            // 审计 path 存的是不带前导斜杠的路由路径；子串筛选转义 LIKE 通配符。
            $query->where('path', 'like', SqlLike::contains(ltrim(trim((string) $filters['path']), '/')));
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $status = trim((string) $filters['status']);
            if ($status === 'errors') {
                $query->where('status_code', '>=', 400);
            } elseif (preg_match('/\A([1-5])xx\z/i', $status, $matches) === 1) {
                $min = (int) $matches[1] * 100;
                $query->whereBetween('status_code', [$min, $min + 99]);
            } elseif (preg_match('/\A[1-5][0-9]{2}\z/', $status) === 1) {
                $query->where('status_code', (int) $status);
            }
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    private function detailColumns(): array
    {
        return [
            'id', 'created_at', 'request_id', 'method', 'path', 'status_code', 'business_code',
            'duration_ms', 'ip', 'quote_items', 'quote_failed', 'quote_reason', 'alert_event',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDetail(ApiKeyUsageLog $log): array
    {
        return [
            'id' => (int) $log->id,
            'created_at' => $log->created_at->format('Y-m-d H:i:s'),
            'request_id' => $log->request_id === null ? null : (string) $log->request_id,
            'method' => (string) $log->method,
            'path' => (string) $log->path,
            'status_code' => (int) $log->status_code,
            'business_code' => $log->business_code === null ? null : (int) $log->business_code,
            'duration_ms' => (int) $log->duration_ms,
            'ip' => (string) $log->ip,
            'quote_items' => $log->quote_items === null ? null : (int) $log->quote_items,
            'quote_failed' => $log->quote_failed === null ? null : (int) $log->quote_failed,
            'quote_reason' => $log->quote_reason === null ? null : (string) $log->quote_reason,
            'alert_event' => $log->alert_event === null ? null : (string) $log->alert_event,
        ];
    }

    /**
     * 固定最近 7 个自然日（含今天）的按日概览，空日补零。
     *
     * @return list<array<string, mixed>>
     */
    private function trend(ApiKey $key): array
    {
        $today = now()->startOfDay();
        $daily = $this->baseQuery($key)
            ->where('created_at', '>=', $today->copy()->subDays(6))
            ->toBase()
            ->selectRaw(
                'DATE(created_at) AS day, COUNT(*) AS calls, '
                .'SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) AS failures, '
                .'AVG(duration_ms) AS latency'
            )
            ->groupBy('day')
            ->get()
            ->keyBy(static fn ($row): string => (string) $row->day);

        $trend = [];
        for ($offset = 6; $offset >= 0; $offset--) {
            $day = $today->copy()->subDays($offset)->toDateString();
            $row = $daily->get($day);
            $calls = (int) ($row->calls ?? 0);
            $failures = (int) ($row->failures ?? 0);
            $trend[] = [
                'day' => $day,
                'calls' => $calls,
                'failures' => $failures,
                'success_rate' => $calls > 0 ? round(100 * ($calls - $failures) / $calls, 2) : null,
                'avg_ms' => $calls > 0 ? (int) round((float) ($row->latency ?? 0)) : null,
            ];
        }

        return $trend;
    }

    /**
     * 最近 24 小时有界样本洞察：路由 calls/P95/错误码、告警、缺少的读权限。
     * 不生成套餐/账单履约状态等业务推断（那些属于账单/财务域）。
     *
     * @return array<string, mixed>
     */
    private function insights(ApiKey $key): array
    {
        $since = now()->subHours(24);
        $base = $this->baseQuery($key)->where('created_at', '>=', $since);
        $sample = (clone $base)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::INSIGHT_SAMPLE_LIMIT)
            ->get(['method', 'path', 'duration_ms', 'status_code']);

        $groups = [];
        foreach ($sample as $row) {
            $path = '/'.ltrim((string) $row->path, '/');
            $normalized = (string) preg_replace(
                '~(?<=/)(?:[0-9]+|[a-f0-9-]{36})(?=/|$)~i',
                '{id}',
                $path
            );
            $route = strtoupper((string) $row->method).' '.$normalized;
            $groups[$route]['times'][] = (int) $row->duration_ms;
            if ((int) $row->status_code >= 400) {
                $status = (int) $row->status_code;
                $groups[$route]['errors'][$status] = ($groups[$route]['errors'][$status] ?? 0) + 1;
            }
        }

        $ranking = [];
        foreach ($groups as $route => $group) {
            $times = $group['times'];
            sort($times, SORT_NUMERIC);
            $calls = count($times);
            $errors = $group['errors'] ?? [];
            arsort($errors);
            $ranking[] = [
                'route' => $route,
                'calls' => $calls,
                'p95' => $times[(int) ceil($calls * 0.95) - 1],
                'errors' => $errors,
                'failures' => array_sum($errors),
            ];
        }
        usort($ranking, static fn (array $a, array $b): int => $b['calls'] <=> $a['calls'] ?: strcmp($a['route'], $b['route']));

        $alerts = (clone $base)
            ->whereNotNull('alert_event')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::INSIGHT_ALERT_LIMIT)
            ->get(['id', 'alert_event', 'request_id', 'created_at'])
            ->map(static fn (ApiKeyUsageLog $row): array => [
                'id' => (int) $row->id,
                'event' => (string) $row->alert_event,
                'request_id' => $row->request_id === null ? null : (string) $row->request_id,
                'time' => $row->created_at->format('Y-m-d H:i:s'),
            ])->all();

        return [
            'window_hours' => 24,
            'sample_limit' => self::INSIGHT_SAMPLE_LIMIT,
            'sample' => $sample->count(),
            'ranking' => array_slice($ranking, 0, self::INSIGHT_ROUTE_LIMIT),
            'alerts' => $alerts,
            'missing' => $this->missingReadScopes($key),
        ];
    }

    /**
     * @return Builder<ApiKeyUsageLog>
     */
    private function baseQuery(ApiKey $key): Builder
    {
        return ApiKeyUsageLog::query()
            ->where('channel', ApiKeyUsageLog::CHANNEL_OPEN_API)
            ->where('api_key_id', (int) $key->id)
            ->where('user_id', (int) $key->user_id);
    }

    /**
     * @return list<string>
     */
    private function missingReadScopes(ApiKey $key): array
    {
        $scopes = is_array($key->scopes) ? $key->scopes : [];
        $missing = [];
        foreach (ApiKeyService::SCOPE_DOMAINS as $domain) {
            if (in_array($domain, ApiKeyService::AUTOMATION_WRITE_SCOPES, true)) {
                continue;
            }
            $granted = $scopes[$domain] ?? null;
            if (in_array($domain, ApiKeyService::AUTOMATION_READ_SCOPES, true)) {
                $hasRead = $granted === 'read';
            } else {
                // 旧五域仍遵循 write 蕴含 read；例如 orders:write 不提示缺少 orders 读权限。
                $hasRead = in_array($granted, ['read', 'write'], true);
            }
            if (! $hasRead) {
                $missing[] = $domain;
            }
        }

        return $missing;
    }

    private function csvSafeCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $text = (string) $value;
        if ($text !== '' && preg_match('/\A[=+\-@\t\r]|\A\s+[=+\-@]/', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }
}
