<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Exceptions\BusinessException;
use App\Models\Supplier;
use Carbon\CarbonImmutable;

final readonly class KuaikuaiEcsMonitor
{
    public const TYPES = ['cpu' => 'CPU 使用率', 'memory' => '内存使用率', 'disk' => '磁盘 I/O', 'network' => '网络读写'];

    public function __construct(private KuaikuaiEcsClient $client) {}

    public function charts(Supplier $supplier, string $id, array $queries): array
    {
        $first = reset($queries);
        $start = (int) ($first['start'] ?? 0);
        $end = (int) ($first['end'] ?? 0);
        throw_if($start <= 0 || $end <= $start || $end - $start > 31 * 86400000, new BusinessException('请选择不超过 31 天的监控时间范围'));
        foreach ($queries as $type => $query) {
            throw_if(! isset(self::TYPES[$type]) || $query['start'] !== $start || $query['end'] !== $end,
                new BusinessException('监控指标或时间范围无效'));
        }

        // 一个时间范围只查一次，按快快原始计量单位拆成图表，不把采样量误当作每秒速率。
        $rows = $this->client->request($supplier, 'instance/monitor', [
            'instance_id' => KuaikuaiEcsClient::instanceId($id),
            'start_date' => CarbonImmutable::createFromTimestampMs($start, 'Asia/Shanghai')->toDateTimeString(),
            'end_date' => CarbonImmutable::createFromTimestampMs($end, 'Asia/Shanghai')->toDateTimeString(),
        ]);
        $metrics = [
            'cpu' => ['%', ['CPU' => 'cpu_used']],
            'memory' => ['%', ['内存使用率' => 'used_percent']],
            'disk' => ['', ['读取' => 'disk_io_read', '写入' => 'disk_io_write']],
            'network' => ['KB', ['接收' => 'network_kbs_read', '发送' => 'network_kbs_write']],
        ];
        $series = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['timestamp'] ?? null)) {
                continue;
            }
            $time = strtotime($row['timestamp']);
            if ($time === false || $time < intdiv($start, 1000) || $time > intdiv($end, 1000)) {
                continue;
            }
            $total = $row['memory_kbs'] ?? null;
            $free = $row['memory_int_free_kbs'] ?? null;
            $row['used_percent'] = is_numeric($total) && $total > 0 && is_numeric($free) && $free >= 0 && $free <= $total
                ? round(($total - $free) * 100 / $total, 2) : null;
            foreach ($queries as $type => $_) {
                foreach ($metrics[$type][1] as $label => $field) {
                    $value = $row[$field] ?? null;
                    if (is_string($value)) {
                        $value = rtrim($value, '%');
                    }
                    if (is_numeric($value) && $value >= 0) {
                        $series[$type][$label][] = [$time * 1000, (float) $value];
                    }
                }
            }
        }
        $results = [];
        foreach ($queries as $type => $_) {
            $points = $series[$type] ?? [];
            $results[$type] = ['response' => ['status' => 200, 'data' => [
                'label' => array_keys($points), 'unit' => $metrics[$type][0], 'list' => array_values($points),
            ]]];
        }

        return $results;
    }
}
