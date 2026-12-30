<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Exceptions\BusinessException;
use App\Models\Supplier;
use Carbon\CarbonImmutable;

final readonly class KuaikuaiEcsInstance
{
    public function __construct(private KuaikuaiEcsClient $client) {}

    public function detail(Supplier $supplier, string $instanceId): array
    {
        $instanceId = KuaikuaiEcsClient::instanceId($instanceId);
        $data = $this->client->request($supplier, 'instance/info', ['instance_id' => $instanceId]);
        throw_if(($data['instance_id'] ?? null) !== $instanceId, new BusinessException('快快实例详情与绑定编号不一致'));

        return $data;
    }

    public function host(Supplier $supplier, array $data): array
    {
        $status = (int) ($data['status'] ?? 0);
        $ips = array_values(array_unique(array_filter([
            $this->ip($data['ip'] ?? null), $this->ip($data['ipv6'] ?? null),
        ])));
        $expiresAt = self::expiry($data['end_time'] ?? null);
        $host = [
            'id' => $data['instance_id'],
            'domainstatus' => match ($status) {
                1, 8 => 'Pending',
                2, 3, 4, 5, 10, 11, 12, 13 => $expiresAt !== null && $ips !== [] ? 'Active' : 'unknown',
                6 => 'Expired',
                7 => 'Deleted',
                default => 'unknown',
            },
            'dedicatedip' => $ips[0] ?? '',
            'assignedips' => $ips,
            'internalip' => $this->ip($data['intranet_ip'] ?? null),
            'username' => (string) ($data['username'] ?? ''),
            'os' => (string) ($data['system_name'] ?? ''),
            'nextduedate' => $expiresAt,
            'config_option' => $this->specs($data),
        ];
        $encrypted = $data['pwd'] ?? '';
        if (is_string($encrypted) && $encrypted !== '') {
            $password = $this->client->decryptPassword($supplier, $encrypted);
            if ($password !== null) {
                $host['password'] = $password;
            }
        }

        return $host;
    }

    public function runtime(array $data, string $type = 'host'): array
    {
        $status = (int) ($data['status'] ?? 0);
        if ($type === 'reinstall' && $status === 10) {
            return ['status' => 'process', 'des' => '重装处理中', 'scope' => 'reinstall_task'];
        }

        [$state, $label] = match ($status) {
            1 => ['process', '创建中'],
            2 => ['starting', '启动中'],
            3 => ['stopping', '停止中'],
            4 => ['on', '运行中'],
            5 => ['off', '已关机'],
            6 => ['off', '已到期'],
            7 => ['off', '已回收'],
            8 => ['failed', '创建失败，请核对上游订单'],
            9 => ['error', '实例异常'],
            10 => ['process', '重装中'],
            11, 12 => ['process', '快照任务处理中'],
            13 => ['unknown', '临时解封'],
            default => ['unknown', '状态待确认'],
        };

        return ['status' => $state, 'des' => $label, 'scope' => 'host'];
    }

    public static function expiry(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?$/D', $value) !== 1) {
            return null;
        }
        $format = strlen($value) === 10 ? 'Y-m-d' : 'Y-m-d H:i:s';
        $date = CarbonImmutable::createFromFormat('!'.$format, $value, 'Asia/Shanghai');
        if (! $date instanceof CarbonImmutable || $date->format($format) !== $value) {
            return null;
        }

        // 详情只返回日期时按当日结束记录；续费接口要求有秒级到期时间。
        return ($format === 'Y-m-d' ? $date->endOfDay() : $date)->timestamp;
    }

    private function ip(mixed $value): string
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : '';
    }

    private function specs(array $data): array
    {
        $values = ['cpu' => $data['cpu_num'] ?? null, 'bw' => $data['bandwidth'] ?? null];
        foreach ((array) ($data['disks'] ?? []) as $disk) {
            if ((int) ($disk['disk_property'] ?? 0) === 1) {
                $values['system_disk_size'] = $disk['disk_size'] ?? null;
                break;
            }
        }
        // 实例详情的内存单位标注与示例不一致；首期保留已交付订单中的内存规格。
        $result = [];
        foreach ($values as $field => $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $result[] = ['field' => $field, 'name' => $field, 'value' => (string) $value];
            }
        }

        return $result;
    }
}
