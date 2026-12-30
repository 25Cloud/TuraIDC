<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\Service;

/** 只接受原版图表选择的指标和秒级时间，设备编号一律从已绑定的主机解析。 */
final class LocalProxyMetricsService
{
    public function __construct(private readonly LocalProxyRuntime $runtime) {}

    public function read(Service $service, string $action, array $query): array
    {
        $params = $this->parameters($action, $query);
        $key = $action.':'.hash('sha256', serialize($params));
        $data = $this->runtime->resource($service, $key, function ($runtime, $supplier, $hostId, $jwt) use ($action, $params): array {
            if (! is_callable([$runtime, 'getLocalProxyResource'])) {
                throw new BusinessException('当前主控不支持财务图表');
            }

            return $runtime->getLocalProxyResource($supplier, (int) $hostId, $action, $params, $jwt);
        });

        return ['status' => 200, 'msg' => '请求成功', 'data' => $data];
    }

    private function parameters(string $action, array $query): array
    {
        if (! in_array($action, ['chart', 'flow', 'flow_data'], true)
            || array_intersect(array_keys($query), ['node_id', 'kvm', 'kvm_ifname', 'dev_name', 'select', 'host_id'])) {
            throw new BusinessException('监控请求参数不正确');
        }
        if ($action === 'flow') {
            return [];
        }
        $now = now()->timestamp;
        $start = $query['start_time'] ?? null;
        $end = $query['end_time'] ?? $now;
        foreach ([$start, $end] as $time) {
            if ((! is_int($time) && ! is_string($time)) || ! preg_match('/^[1-9][0-9]{0,9}$/D', (string) $time)) {
                throw new BusinessException('请使用秒级时间戳');
            }
        }
        if ($start >= $end || $end > $now + 60 || $end - $start > 8 * 86400) {
            throw new BusinessException('监控时间范围不正确');
        }
        $params = ['start_time' => (int) $start, 'end_time' => (int) $end];
        if ($action === 'chart') {
            if (! in_array($query['type'] ?? null, ['cpu', 'memory', 'bw', 'disk_io'], true)) {
                throw new BusinessException('监控指标不正确');
            }
            $params['type'] = $query['type'];
        }

        return $params;
    }
}
