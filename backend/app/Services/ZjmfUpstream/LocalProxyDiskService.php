<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Service;

/** 原版会删除本次未返回的磁盘。不接受残缺列表，也不从套餐容量推算实际磁盘。 */
final class LocalProxyDiskService
{
    public function __construct(private readonly LocalProxyRuntime $runtime) {}

    public function read(Service $service): array
    {
        $data = $this->runtime->resource($service, 'disk', function ($runtime, $supplier, $hostId, $jwt) use ($service): array {
            $response = $runtime->getHostDetail($supplier, $hostId, $jwt);
            $raw = $this->runtime->verifiedHost($response, (int) $hostId);

            return ['list' => $this->rows($service, $raw['disk'] ?? null)];
        });

        return ['status' => 200, 'msg' => '请求成功', 'data' => $data];
    }

    private function rows(Service $service, mixed $disks): array
    {
        $invalid = new BusinessException('主控磁盘列表不完整');
        if (! is_array($disks) || ! array_is_list($disks) || $disks === []) {
            throw $invalid;
        }
        $system = null;
        $data = [];
        $ids = [];
        foreach ($disks as $disk) {
            if (! is_array($disk)) {
                throw $invalid;
            }
            $type = $disk['type'] ?? null;
            $remote = $disk['id'] ?? null;
            $size = $disk['size'] ?? null;
            if (! in_array($type, ['system', 'data'], true)
                || (! is_int($remote) && ! is_string($remote)) || (int) $remote < 1 || (string) (int) $remote !== (string) $remote
                || ! is_numeric($size) || (int) $size < 1 || (float) $size !== (float) (int) $size) {
                throw $invalid;
            }

            // 财务以整数匹配同一主机的磁盘。本级编号与顺序、扩容后的容量无关。
            $id = (hexdec(substr(hash('sha256', "local-disk:{$service->id}:{$remote}"), 0, 8)) & 0x7FFFFFFF);
            if (! $id || isset($ids[$id]) || ($type === 'system' && $system !== null)) {
                throw $invalid;
            }
            $ids[$id] = true;
            $status = $disk['status'] ?? null;
            $row = [
                'id' => $id, 'type2' => $type, 'size' => (int) $size,
                'name' => $type === 'system' ? '系统盘' : '数据盘',
                'status' => in_array($status, [0, 1, '0', '1'], true) ? (int) $status : 3,
            ];
            if ($type === 'system') {
                $system = $row;
            } else {
                $data[] = $row;
            }
        }

        $order = $service->order;
        $requested = $service->provision_data['requested_config']['data_disk_size']
            ?? ($order instanceof Order && is_array($order->config_snapshot ?? null) ? ($order->config_snapshot['data_disk_size'] ?? 0) : 0);
        if ($system === null || array_sum(array_column($data, 'size')) < (int) $requested) {
            throw $invalid;
        }

        return [$system, ...$data];
    }
}
