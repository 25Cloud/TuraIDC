<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Models\Supplier;

final class KuaikuaiEcsSnapshots
{
    private ?array $diskMap = null;

    private ?string $systemDiskKey = null;

    public function __construct(
        private readonly KuaikuaiEcsClient $client,
        private readonly Supplier $supplier,
        private readonly string $id,
    ) {}

    private function disks(): array
    {
        if ($this->diskMap !== null) {
            return $this->diskMap;
        }
        $host = (new KuaikuaiEcsInstance($this->client))->detail($this->supplier, $this->id);
        $disks = [];
        $dataDisk = 0;
        foreach ($host['disks'] ?? [] as $disk) {
            $key = $disk['disk_identity'] ?? '';
            if (! is_string($key) || ! preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $key)) {
                continue;
            }
            $isSystem = (int) ($disk['disk_property'] ?? 0) === 1;
            $label = $isSystem ? '系统盘' : '数据盘 '.(++$dataDisk);
            $disks[$key] = ['key' => $key, 'name' => $label.' · '.(int) $disk['disk_size'].' GB', 'is_system' => $isSystem];
            if ($isSystem) {
                $this->systemDiskKey = $this->systemDiskKey === null ? $key : ($this->systemDiskKey === $key ? $key : '');
            }
        }

        return $this->diskMap = $disks;
    }

    private function disk(string $key): string
    {
        throw_unless(isset($this->disks()[$key]), new BusinessException('请选择当前实例的磁盘'));

        return $key;
    }

    /** 未指定磁盘时优先当前实例唯一系统盘，其次唯一磁盘；多盘无法唯一确认时要求显式选择。 */
    private function defaultDiskKey(): string
    {
        $disks = $this->disks();
        if ($this->systemDiskKey !== null && $this->systemDiskKey !== '' && isset($disks[$this->systemDiskKey])) {
            return $this->systemDiskKey;
        }
        throw_if(count($disks) !== 1, new BusinessException('请选择要创建快照的磁盘'));

        return (string) array_key_first($disks);
    }

    /** 每次都从实例详情取磁盘范围，不能将缺失的磁盘编号当成上游的全量查询。 */
    private function snapshots(): \Generator
    {
        foreach ($this->disks() as $key => $disk) {
            $read = 0;
            for ($page = 1; $page <= 100; $page++) {
                $result = $this->client->request($this->supplier, 'snapshot/list', ['disk_identity' => $key, 'page' => $page]);
                $rows = $result['list'] ?? null;
                throw_if(! is_array($rows) || (int) ($result['page'] ?? $page) !== $page, new BusinessException('快照分页数据异常'));
                foreach ($rows as $row) {
                    if (($row['disk_identity'] ?? null) === $key && (int) ($row['id'] ?? 0) > 0 && ! empty($row['snapshot_identity'])) {
                        yield $row;
                    }
                }
                $read += count($rows);
                if ($rows === [] || $read >= (int) ($result['total'] ?? $read)) {
                    break;
                }
            }
        }
    }

    public function panel(): array
    {
        $list = [];
        foreach ($this->snapshots() as $row) {
            $status = (int) ($row['status'] ?? 0);
            $list[] = [
                'id' => (int) $row['id'], 'name' => (string) ($row['snapshot_name'] ?? ''),
                'disk_name' => $this->disks()[$row['disk_identity']]['name'],
                'status' => [1 => '可用', 2 => '创建失败', 3 => '创建中', 4 => '回滚中'][$status] ?? '待确认',
                'created_at' => (string) ($row['created_time'] ?? ''), 'can_delete' => in_array($status, [1, 2], true), 'can_restore' => $status === 1,
            ];
        }

        return ['disks' => array_values($this->disks()), 'list' => $list];
    }

    public function create(array $data): void
    {
        throw_if(($data['type'] ?? '') !== 'snap', new BusinessException('当前实例只支持磁盘快照'));
        $rawDays = $data['keep_days'] ?? null;
        $days = $rawDays === null || $rawDays === '' ? 7 : (int) $rawDays;
        throw_if($days < 1 || $days > 365, new BusinessException('快照保留天数需在 1 至 365 天之间'));
        $diskKey = trim((string) ($data['disk_key'] ?? ''));
        $diskKey = $diskKey === '' ? $this->defaultDiskKey() : $this->disk($diskKey);
        $payload = ['disk_identity' => $diskKey, 'name' => $data['name'],
            'is_lasting' => 2, 'end_time' => now('Asia/Shanghai')->addDays($days)->toDateString()];
        $this->client->request($this->supplier, 'snapshot/add', $payload);
    }

    public function change(int $snapshotId, bool $restore): void
    {
        foreach ($this->snapshots() as $row) {
            if ((int) $row['id'] !== $snapshotId) {
                continue;
            }
            $payload = ['snapshot_identity' => $row['snapshot_identity']];
            $detail = $this->client->request($this->supplier, 'snapshot/detail', $payload);
            throw_if(($detail['instance_id'] ?? null) !== $this->id || ($detail['disk_identity'] ?? null) !== $row['disk_identity']
                || ($detail['snapshot_identity'] ?? null) !== $row['snapshot_identity'] || (int) ($detail['id'] ?? 0) !== $snapshotId
                || ! in_array((int) ($detail['status'] ?? 0), $restore ? [1] : [1, 2], true), new BusinessException('快照归属或状态已变化，无法操作'));
            $this->client->request($this->supplier, $restore ? 'snapshot/revert' : 'snapshot/delete', $payload);

            return;
        }
        throw new BusinessException('此实例没有对应的快照');
    }

    /**
     * @return array{missing: bool, policy: array<string, mixed>|null}
     */
    private function lookupPolicy(string $key): array
    {
        $result = $this->client->request($this->supplier, 'snapshot_tactics/list', ['tactics_identity' => $key]);
        $list = $result['list'] ?? null;
        throw_if(! is_array($list), new BusinessException('策略数据异常'));
        if ($list === []) {
            return ['missing' => true, 'policy' => null];
        }
        $item = $result['list'][0] ?? null;
        if (! is_array($item) || ($item['tactics_identity'] ?? null) !== $key || count($result['list']) !== 1) {
            return ['missing' => false, 'policy' => null];
        }
        $disks = [];
        foreach ($item['disk_details'] ?? [] as $disk) {
            if (($disk['instance_id'] ?? null) !== $this->id || ! isset($this->disks()[$disk['disk_identity'] ?? ''])) {
                return ['missing' => false, 'policy' => null];
            }
            $disks[] = $disk['disk_identity'];
        }
        if (count($disks) !== (int) ($item['disk_count'] ?? -1)) {
            return ['missing' => false, 'policy' => null];
        }

        return ['missing' => false, 'policy' => ['id' => $key, 'name' => (string) $item['tactics_name'], 'disks' => $disks,
            'hours' => array_map('intval', explode(',', $item['exec_hour'])), 'weekdays' => array_map('intval', explode(',', $item['exec_week'])),
            'keep_days' => (int) $item['keep_days'], 'overwrite' => (int) $item['is_auto_cover'] === 1]];
    }

    private function policy(string $key): ?array
    {
        return $this->lookupPolicy($key)['policy'];
    }

    /** 策略和归属校验复用一次磁盘详情，不枚举历史快照。 */
    public function policyPanel(Service $service): array
    {
        return ['policies' => $this->policies($service), 'disks' => array_values($this->disks())];
    }

    public function policies(Service $service): array
    {
        $resources = new KuaikuaiEcsResources($service, $this->supplier, $this->id);
        $policies = [];
        foreach ($resources->ids('policies') as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }
            try {
                $policy = $this->policy($key);
            } catch (BusinessException $exception) {
                if ($exception->getMessage() === '快快未找到对应资源') {
                    continue;
                }

                throw $exception;
            }
            if (is_array($policy)) {
                $policies[] = $policy;
            }
        }

        return $policies;
    }

    public function changePolicy(Service $service, array $data): void
    {
        $resources = new KuaikuaiEcsResources($service, $this->supplier, $this->id);
        $action = $data['action'];
        $id = (string) ($data['policy_id'] ?? '');
        $body = [];
        $disks = [];
        if ($action !== 'create') {
            throw_unless(in_array($id, $resources->ids('policies'), true), new BusinessException('无权管理此策略'));
            $lookup = $this->lookupPolicy($id);
            if ($lookup['missing']) {
                if ($action === 'delete') {
                    $resources->remember('policies', $id, true);

                    return;
                }
                throw new BusinessException('策略归属不明确，已停止操作');
            }
            $policy = $lookup['policy'] ?? throw new BusinessException('策略归属不明确，已停止操作');
            $disks = $policy['disks'];
            $body['tactics_identity'] = $id;
        }
        if ($action === 'delete') {
            throw_if($disks !== [], new BusinessException('请先取消策略与所有磁盘的关联'));
            try {
                $this->client->request($this->supplier, 'snapshot_tactics/delete', $body);
            } catch (BusinessException $exception) {
                // 上次删除已成功但本地清理失败：上游已不存在时允许重试直接清点本地。
                if ($exception->getMessage() !== '快快未找到对应资源') {
                    throw $exception;
                }
            }
            $resources->remember('policies', $id, true);

            return;
        }
        if (in_array($action, ['attach', 'detach'], true)) {
            $disk = $this->disk($data['disk_key']);
            $attach = $action === 'attach';
            if (in_array($disk, $disks, true) === $attach) {
                return;
            }
            $this->client->request($this->supplier, 'snapshot_tactics/associated_disk', $body + [
                'add_disk_list' => $attach ? $disk : '', 'del_disk_list' => $attach ? '' : $disk,
            ]);

            return;
        }
        throw_unless(in_array($action, ['create', 'update'], true), new BusinessException('无效的策略操作'));
        $body += ['tactics_name' => $data['name'], 'keep_days' => (int) $data['keep_days'], 'is_auto_cover' => $data['overwrite'] ? 1 : 2,
            'exec_week' => json_encode(array_values(array_map('intval', $data['weekdays'])), JSON_THROW_ON_ERROR),
            'exec_hours' => json_encode(array_values(array_map('intval', $data['hours'])), JSON_THROW_ON_ERROR)];
        $result = $this->client->request($this->supplier, $action === 'create' ? 'snapshot_tactics/add' : 'snapshot_tactics/update', $body);
        if ($action === 'create') {
            $id = $result['tactics_identity'] ?? '';
            throw_if(! is_string($id) || ! preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $id), new BusinessException('快快未确认策略编号，请核对上游'));
            throw_if($this->policy($id) === null, new BusinessException('策略创建结果归属未确认，请核对上游'));
            $resources->remember('policies', $id);
        }
    }
}
