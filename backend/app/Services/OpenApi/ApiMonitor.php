<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

/**
 * 开放接口只读监控汇总。
 *
 * 口径：
 *   - 仅统计自有开放接口链路（channel=open_api），魔方财务上游链路不计入；
 *   - 时间窗固定对齐自然日：1 天 = 今天 00:00 至今（按小时分桶），
 *     7/30 天 = 含今天在内的最近 7/30 个自然日（按日分桶）；
 *   - 调用量 / 失败数 / 429 / 5xx / 未归属 / 平均耗时由聚合查询精确计算，不受样本上限影响；
 *   - P95 与热门路由基于「最近 2000 条调用」的有界样本（sample 字段给出实际样本量），
 *     避免为求全量分位值在大表上做无界排序；慢调用取该样本里最慢的 10 条；
 *   - 客户端一律按登录态 user_id + channel 双重限定，并在密钥名回填时再次限定归属；
 *     管理端可自由筛选 user_id/key_id，但不返回邮箱、手机号、IP、密钥哈希等敏感字段。
 *
 * 所有查询均带 channel + created_at 条件（客户端/按密钥另有 user_id / api_key_id 条件），
 * 命中 (user_id, channel, created_at) / (channel, created_at) / api_key_id / created_at 索引，
 * 排序与明细则一律带 LIMIT；聚合仅作用于 WHERE 命中的时间窗行，不做全表扫描。
 */
final class ApiMonitor
{
    /** P95 / 热门路由 / 慢调用使用的最近调用样本上限 */
    public const SAMPLE_LIMIT = 2000;

    /** 最近失败明细条数上限 */
    private const RECENT_LIMIT = 20;

    /** 慢调用条数上限 */
    private const SLOW_LIMIT = 10;

    /** 状态 × 业务码分组条数上限 */
    private const CODES_LIMIT = 12;

    /** 热门密钥 / 用户 / 路由条数上限 */
    private const RANK_LIMIT = 10;

    /** 最近告警事件条数上限 */
    private const ALERTS_LIMIT = 10;

    /** 允许的时间窗（自然日） */
    public const ALLOWED_DAYS = [1, 7, 30];

    /**
     * 客户端监控：账号范围只来自登录态。
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function forUser(int $userId, array $filters): array
    {
        return $this->report($userId, $filters, false);
    }

    /**
     * 管理端监控：不传 user_id 表示全站开放接口调用。
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function forAdmin(array $filters): array
    {
        $userId = (int) ($filters['user_id'] ?? 0);

        return $this->report($userId > 0 ? $userId : null, $filters, true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function report(?int $userId, array $filters, bool $admin): array
    {
        $days = (int) ($filters['days'] ?? 1);
        if (! in_array($days, self::ALLOWED_DAYS, true)) {
            $days = 1;
        }
        $keyId = max((int) ($filters['key_id'] ?? 0), 0);
        $status = (int) ($filters['status'] ?? 0);

        $now = now();
        $start = $now->copy()->startOfDay()->subDays($days - 1);

        $query = ApiKeyUsageLog::query()
            ->where('channel', ApiKeyUsageLog::CHANNEL_OPEN_API)
            ->whereBetween('created_at', [$start, $now])
            ->when($userId !== null, fn (Builder $builder) => $builder->where('user_id', $userId))
            ->when($keyId > 0, fn (Builder $builder) => $builder->where('api_key_id', $keyId))
            ->when($status > 0, fn (Builder $builder) => $builder->where('status_code', $status));

        $trend = $this->trend((clone $query), $start, $now, $days);

        $sample = (clone $query)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::SAMPLE_LIMIT)
            ->get(['id', 'user_id', 'api_key_id', 'created_at', 'method', 'path', 'status_code', 'duration_ms', 'business_code', 'request_id']);

        $summary = $this->summary($trend, $sample);

        // 聚合结果不是完整的 ApiKeyUsageLog 行：走 toBase() 以 stdClass 返回，避免误按模型属性读取。
        $codes = (clone $query)->toBase()
            ->where('status_code', '>=', 400)
            ->selectRaw('status_code, business_code, COUNT(*) AS calls')
            ->groupBy('status_code', 'business_code')
            ->orderByDesc('calls')
            ->orderBy('status_code')
            ->orderBy('business_code')
            ->limit(self::CODES_LIMIT)
            ->get()
            ->map(fn ($row) => [
                'status' => (int) $row->status_code,
                'business' => $row->business_code === null ? null : (int) $row->business_code,
                'calls' => (int) $row->calls,
            ])->all();

        $recent = (clone $query)
            ->where('status_code', '>=', 400)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_LIMIT)
            ->get(['id', 'user_id', 'api_key_id', 'created_at', 'method', 'path', 'status_code', 'duration_ms', 'business_code', 'request_id'])
            ->map(fn (ApiKeyUsageLog $row) => $this->presentCall($row, $admin))
            ->all();

        $keys = $this->ranking((clone $query), 'api_key_id');
        $keys = $this->attachKeyNames($keys, $userId);

        // 告警事件独立于状态筛选：与既有调用统计一样限定渠道/时间窗/归属范围，
        // 避免客户端筛选某个状态码时把异常事件隐藏掉，也确保不回传其它账号的事件。
        $alerts = ApiKeyUsageLog::query()
            ->where('channel', ApiKeyUsageLog::CHANNEL_OPEN_API)
            ->whereBetween('created_at', [$start, $now])
            ->when($userId !== null, fn (Builder $builder) => $builder->where('user_id', $userId))
            ->when($keyId > 0, fn (Builder $builder) => $builder->where('api_key_id', $keyId))
            ->whereNotNull('alert_event')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::ALERTS_LIMIT)
            ->get(['id', 'api_key_id', 'alert_event', 'created_at'])
            ->map(fn (ApiKeyUsageLog $row) => [
                'id' => (int) $row->id,
                'key_id' => (int) $row->api_key_id,
                'event' => (string) $row->alert_event,
                'time' => $row->created_at->format('Y-m-d H:i:s'),
            ])->all();

        // 平台级鉴权前 429 只对管理端全站视图展示（不按用户/密钥筛选）。
        $limit = $admin && $userId === null && $keyId === 0
            ? $this->platformLimit($start, $now)
            : null;

        return [
            'trend' => $trend,
            'summary' => $summary,
            'codes' => $codes,
            'recent' => $recent,
            'slow' => $this->slowCalls($sample, $admin),
            'keys' => $keys,
            'users' => $admin ? $this->ranking((clone $query), 'user_id') : [],
            'routes' => $this->routes($sample),
            'days' => $days,
            'bucket' => $days === 1 ? 'hour' : 'day',
            'from' => $start->toDateString(),
            'as_of' => $now->format('Y-m-d H:i:s'),
            'timezone' => $now->getTimezone()->getName(),
            'sample_limit' => self::SAMPLE_LIMIT,
            'alerts' => $alerts,
            'limit' => $limit,
        ];
    }

    /**
     * 平台级鉴权前限流状态：最近一次未归属 429 的时间，以及在此之后是否已出现成功调用
     * 且静默超过 5 分钟。只对全站管理视图计算，用两条索引范围聚合，避免全量遍历。
     *
     * @return array{time: string, quiet: bool}|null
     */
    private function platformLimit(Carbon $start, Carbon $now): ?array
    {
        $base = fn () => ApiKeyUsageLog::query()
            ->where('channel', ApiKeyUsageLog::CHANNEL_OPEN_API)
            ->whereBetween('created_at', [$start, $now]);

        $lastLimitedAt = $base()
            ->where('api_key_id', 0)
            ->where('status_code', 429)
            ->max('created_at');

        if ($lastLimitedAt === null) {
            return null;
        }

        $lastSuccessAt = $base()
            ->whereBetween('status_code', [200, 299])
            ->max('created_at');

        $limitedAt = Carbon::parse((string) $lastLimitedAt);
        $lastSuccess = $lastSuccessAt !== null ? Carbon::parse((string) $lastSuccessAt) : null;

        return [
            'time' => $limitedAt->format('Y-m-d H:i:s'),
            'quiet' => $lastSuccess !== null
                && $lastSuccess->gt($limitedAt)
                && $limitedAt->copy()->addMinutes(5)->lte($now),
        ];
    }

    /**
     * 按小时（1 天窗）或按日（7/30 天窗）聚合，并补齐无调用的空桶。
     *
     * @return list<array<string, mixed>>
     */
    private function trend(Builder $query, Carbon $start, Carbon $now, int $days): array
    {
        $hourly = $days === 1;
        $bucketSql = $hourly ? 'HOUR(created_at)' : 'DATE(created_at)';

        $rows = $query->toBase()
            ->selectRaw(
                "{$bucketSql} AS bucket, COUNT(*) AS calls, COALESCE(SUM(duration_ms), 0) AS elapsed, "
                .'SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) AS failures, '
                .'SUM(CASE WHEN status_code = 429 THEN 1 ELSE 0 END) AS limited, '
                .'SUM(CASE WHEN status_code >= 500 THEN 1 ELSE 0 END) AS server_errors, '
                .'SUM(CASE WHEN api_key_id = 0 THEN 1 ELSE 0 END) AS unassigned'
            )
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn ($row) => (string) $row->bucket);

        $trend = [];
        $cursor = $start->copy();
        // 最多 30 天 × 24 小时远小于此上限，仅作防御性护栏，避免异常时间配置造成死循环。
        $guard = 0;
        while ($cursor->lessThanOrEqualTo($now) && $guard < 800) {
            $key = $hourly ? (string) $cursor->hour : $cursor->toDateString();
            $row = $rows->get($key);
            $calls = (int) ($row->calls ?? 0);
            $failures = (int) ($row->failures ?? 0);
            $elapsed = (int) ($row->elapsed ?? 0);

            $trend[] = [
                'label' => $cursor->format($hourly ? 'H:00' : 'm-d'),
                'bucket' => $cursor->format($hourly ? 'Y-m-d H:00' : 'Y-m-d'),
                'calls' => $calls,
                'failures' => $failures,
                'limited' => (int) ($row->limited ?? 0),
                'server_errors' => (int) ($row->server_errors ?? 0),
                'unassigned' => (int) ($row->unassigned ?? 0),
                'elapsed' => $elapsed,
                'avg_ms' => $calls > 0 ? (int) round($elapsed / $calls) : null,
                'success_rate' => $calls > 0 ? round(100 * ($calls - $failures) / $calls, 2) : null,
            ];

            $hourly ? $cursor->addHour() : $cursor->addDay();
            $guard++;
        }

        return $trend;
    }

    /**
     * @param  list<array<string, mixed>>  $trend
     * @param  EloquentCollection<int, ApiKeyUsageLog>  $sample
     * @return array<string, mixed>
     */
    private function summary(array $trend, EloquentCollection $sample): array
    {
        $calls = (int) array_sum(array_column($trend, 'calls'));
        $failures = (int) array_sum(array_column($trend, 'failures'));
        $elapsed = (int) array_sum(array_column($trend, 'elapsed'));

        // P95 只取最近 SAMPLE_LIMIT 条调用，避免大表上的无界排序；sample 字段给出实际样本量。
        $durations = $sample->pluck('duration_ms')->map(fn ($value) => (int) $value)->sort()->values();
        $sampleCount = $durations->count();
        $p95 = $sampleCount > 0 ? (int) $durations[(int) ceil($sampleCount * 0.95) - 1] : null;

        return [
            'calls' => $calls,
            'success' => max($calls - $failures, 0),
            'failures' => $failures,
            'success_rate' => $calls > 0 ? round(100 * ($calls - $failures) / $calls, 2) : null,
            'avg_ms' => $calls > 0 ? (int) round($elapsed / $calls) : null,
            'p95' => $p95,
            'sample' => $sampleCount,
            'limited' => (int) array_sum(array_column($trend, 'limited')),
            'server_errors' => (int) array_sum(array_column($trend, 'server_errors')),
            'unassigned' => (int) array_sum(array_column($trend, 'unassigned')),
        ];
    }

    /**
     * @param  list<array{id:int,calls:int,failures:int,name?:mixed,key_prefix?:mixed}>  $keys
     * @return list<array<string, mixed>>
     */
    private function attachKeyNames(array $keys, ?int $userId): array
    {
        if ($keys === []) {
            return [];
        }

        $names = ApiKey::withTrashed()
            ->whereIn('id', array_map(fn (array $row) => (int) $row['id'], $keys))
            // 客户端场景二次限定归属：即便日志表里出现异常数据，也不回填他人的密钥名/前缀。
            ->when($userId !== null, fn (Builder $builder) => $builder->where('user_id', $userId))
            ->get(['id', 'name', 'key_prefix'])
            ->mapWithKeys(fn (ApiKey $key) => [
                (int) $key->id => ['name' => (string) $key->name, 'key_prefix' => (string) $key->key_prefix],
            ])
            ->all();

        foreach ($keys as $index => $row) {
            $meta = $names[(int) $row['id']] ?? null;
            $keys[$index]['name'] = $meta['name'] ?? null;
            $keys[$index]['key_prefix'] = $meta['key_prefix'] ?? null;
        }

        return $keys;
    }

    /**
     * @return list<array{id:int,calls:int,failures:int}>
     */
    private function ranking(Builder $query, string $column): array
    {
        // 聚合同样走 toBase()：结果不是完整模型行，统一以 stdClass 读取聚合别名。
        return $query->toBase()
            ->where($column, '>', 0)
            ->select($column)
            ->selectRaw('COUNT(*) AS calls, SUM(CASE WHEN status_code >= 400 THEN 1 ELSE 0 END) AS failures')
            ->groupBy($column)
            ->orderByDesc('calls')
            ->orderBy($column)
            ->limit(self::RANK_LIMIT)
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->{$column},
                'calls' => (int) $row->calls,
                'failures' => (int) $row->failures,
            ])->all();
    }

    /**
     * @param  EloquentCollection<int, ApiKeyUsageLog>  $sample
     * @return list<array<string, mixed>>
     */
    private function slowCalls(EloquentCollection $sample, bool $admin): array
    {
        return $sample
            ->sortByDesc(fn (ApiKeyUsageLog $row) => (int) $row->duration_ms)
            ->take(self::SLOW_LIMIT)
            ->map(fn (ApiKeyUsageLog $row) => $this->presentCall($row, $admin))
            ->values()
            ->all();
    }

    /**
     * @param  EloquentCollection<int, ApiKeyUsageLog>  $sample
     * @return list<array<string, mixed>>
     */
    private function routes(EloquentCollection $sample): array
    {
        $groups = [];
        foreach ($sample as $row) {
            $path = '/'.ltrim((string) $row->path, '/');
            // 归一化纯数字段与 36 位 UUID 段：products/101/quotes → products/{id}/quotes。
            $normalized = (string) preg_replace('~(?<=/)(?:[0-9]+|[a-f0-9-]{36})(?=/|$)~i', '{id}', $path);
            $route = strtoupper((string) $row->method).' '.$normalized;

            $groups[$route] ??= ['route' => $route, 'calls' => 0, 'failures' => 0, 'elapsed' => 0];
            $groups[$route]['calls']++;
            $groups[$route]['failures'] += (int) $row->status_code >= 400 ? 1 : 0;
            $groups[$route]['elapsed'] += (int) $row->duration_ms;
        }

        $routes = array_values($groups);
        usort($routes, fn (array $a, array $b) => $b['calls'] <=> $a['calls'] ?: strcmp($a['route'], $b['route']));

        return array_map(fn (array $row) => [
            'route' => $row['route'],
            'calls' => $row['calls'],
            'failures' => $row['failures'],
            'elapsed' => $row['elapsed'],
            'avg_ms' => (int) round($row['elapsed'] / $row['calls']),
        ], array_slice($routes, 0, self::RANK_LIMIT));
    }

    /**
     * 明细投影：只输出调用元数据，不包含 IP、密钥哈希/后缀、邮箱、手机号或请求体。
     *
     * @return array<string, mixed>
     */
    private function presentCall(ApiKeyUsageLog $row, bool $admin): array
    {
        return [
            'id' => (int) $row->id,
            'key_id' => (int) $row->api_key_id,
            'time' => $row->created_at->format('Y-m-d H:i:s'),
            'method' => (string) $row->method,
            'path' => (string) $row->path,
            'status' => (int) $row->status_code,
            'business' => $row->business_code === null ? null : (int) $row->business_code,
            'request_id' => $row->request_id === null ? null : (string) $row->request_id,
            'ms' => (int) $row->duration_ms,
        ] + ($admin ? ['user_id' => (int) $row->user_id] : []);
    }
}
