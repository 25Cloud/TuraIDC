<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;

final readonly class KuaikuaiEcsSecurity
{
    private const PROTOCOLS = [1 => 'TCP', 2 => 'UDP', 3 => 'ICMP', 4 => 'ALL'];

    private KuaikuaiEcsResources $resources;

    private int $line;

    public function __construct(
        private KuaikuaiEcsClient $client,
        Service $service,
        private Supplier $supplier,
        private string $id,
    ) {
        $this->resources = new KuaikuaiEcsResources($service, $supplier, $id);
        $this->line = (int) (app(PluginBindingResolver::class)->productBindingConfigForService($service)['purchase_spec']['line_id'] ?? 0);
        throw_if($this->line <= 0, new BusinessException('无法核对安全组所属线路'));
    }

    public function groups(): array
    {
        $host = (new KuaikuaiEcsInstance($this->client))->detail($this->supplier, $this->id);
        $active = (int) ($host['security_group_id'] ?? 0);
        $groups = [];
        $ids = $this->resources->ids('groups');
        if ($active > 0 && ! in_array((string) $active, $ids, true)) {
            $groups[] = ['id' => $active, 'name' => '当前安全组（只读）', 'description' => '请创建此实例专用的安全组，关机后再应用。',
                'is_applied' => true, 'can_view' => false, 'can_add_rule' => false, 'can_apply' => false, 'can_delete' => false];
        }
        foreach ($ids as $id) {
            $numericId = filter_var($id, FILTER_VALIDATE_INT);
            if ($numericId === false || $numericId <= 0) {
                continue;
            }
            try {
                $group = $this->detail($numericId);
            } catch (BusinessException $exception) {
                // 历史/异常本地记录（上游已删或归属不再匹配）不能让整个实例安全组面板失败。
                if ($exception->getMessage() === '快快未找到对应资源') {
                    $groups[] = ['id' => $numericId, 'name' => '安全组 #'.$numericId,
                        'description' => '上游已不存在，可删除清理本地记录', 'is_applied' => false,
                        'can_view' => true, 'can_add_rule' => false, 'can_apply' => false,
                        'apply_disabled' => true, 'can_delete' => true];
                }

                continue;
            }
            $applied = $active === (int) $id;
            $groups[] = ['id' => (int) $id, 'name' => (string) $group['group_name'], 'description' => (string) ($group['group_desc'] ?? ''),
                'is_applied' => $applied, 'can_view' => true, 'can_add_rule' => true, 'can_apply' => ! $applied,
                'apply_disabled' => (int) $host['status'] !== 5, 'can_delete' => ! $applied];
        }

        return ['module_key' => 'security_group', 'module_name' => '安全组', 'host_type' => 'instance', 'can_create' => true,
            'directions' => [['value' => 'in', 'label' => '入方向'], ['value' => 'out', 'label' => '出方向']],
            'protocols' => array_map(fn ($v) => ['value' => $v, 'label' => $v === 'ICMP' ? 'ICMP Echo (8)' : $v], array_values(self::PROTOCOLS)), 'groups' => $groups];
    }

    private function detail(int $groupId): array
    {
        throw_unless(in_array((string) $groupId, $this->resources->ids('groups'), true), new BusinessException('无权管理此安全组'));
        $data = $this->client->request($this->supplier, 'security_group/detail', ['group_id' => $groupId]);
        throw_if((int) ($data['group_id'] ?? 0) !== $groupId || (int) ($data['line_id'] ?? 0) !== $this->line
            || (int) ($data['is_default'] ?? 0) !== 2, new BusinessException('安全组归属未确认或为共享默认组'));

        return $data;
    }

    public function action(string $action, array $input): array
    {
        if ($action === 'createSecurityGroup') {
            $name = trim((string) $input['name']);
            throw_if($name === '' || mb_strlen($input['description']) > 128, new BusinessException('请填写组名，描述最多 128 个字符'));
            $created = $this->client->request($this->supplier, 'security_group/add', [
                'line_id' => $this->line, 'name' => $name, 'description' => $input['description'],
            ]);
            $groupId = filter_var($created['group_id'] ?? null, FILTER_VALIDATE_INT);
            throw_if($groupId <= 0, new BusinessException('快快未确认安全组编号，请先核对上游'));
            $verified = $this->client->request($this->supplier, 'security_group/detail', ['group_id' => $groupId]);
            throw_if((int) ($verified['group_id'] ?? 0) !== $groupId || (int) ($verified['line_id'] ?? 0) !== $this->line
                || (int) ($verified['is_default'] ?? 0) !== 2, new BusinessException('安全组创建结果归属未确认，请核对上游'));
            $this->resources->remember('groups', (string) $groupId);

            return [];
        }
        $groupId = (int) ($input['group'] ?? $input['id']);
        if ($action === 'delSecurityGroup') {
            return $this->deleteGroup($groupId);
        }
        $detail = $this->detail($groupId);
        $body = ['group_id' => $groupId];
        if ($action === 'showSecurityRules' || $action === 'delSecurityRule') {
            $rules = [];
            foreach (['ingress' => 'in', 'egress' => 'out'] as $field => $direction) {
                foreach ($detail[$field] ?? [] as $rule) {
                    $rules[] = ['id' => (int) $rule['rule_id'], 'direction' => $direction,
                        'protocol' => self::PROTOCOLS[(int) $rule['protocol']] ?? '', 'start_port' => $rule['start_port'] ?? '',
                        'end_port' => $rule['end_port'] ?? '', 'ip' => (string) $rule['cidr_list'],
                        'create_time' => (string) ($rule['created_date'] ?? '')];
                }
            }
            if ($action === 'showSecurityRules') {
                return ['list' => $rules];
            }
            throw_unless(in_array($input['id'], array_column($rules, 'id'), true), new BusinessException('安全组规则不属于此组'));
            $this->client->request($this->supplier, 'security_group/delete_rule', $body + ['rule_id' => $input['id']]);
        } elseif ($action === 'createSecurityRule') {
            $protocol = array_search($input['protocol'], self::PROTOCOLS, true);
            throw_if(! $protocol || ! in_array($input['direction'], ['in', 'out'], true), new BusinessException('安全组方向或协议无效'));
            $body += ['protocol' => $protocol, 'rule_type' => $input['direction'] === 'in' ? 1 : 2, 'cidr_list' => $input['ip']];
            if ($protocol <= 2) {
                throw_unless(preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/D', $input['port'], $parts), new BusinessException('请填写一个端口或连续端口范围'));
                $body += ['start_port' => (int) $parts[1], 'end_port' => (int) ($parts[2] ?? $parts[1])];
                throw_if($body['start_port'] < 1 || $body['end_port'] > 65535 || $body['start_port'] > $body['end_port'], new BusinessException('端口范围错误'));
            } elseif ($protocol === 3) {
                $body['icmp_type'] = 8;
            }
            $this->client->request($this->supplier, 'security_group/add_rule', $body);
        } else {
            $host = (new KuaikuaiEcsInstance($this->client))->detail($this->supplier, $this->id);
            throw_if((int) ($host['security_group_id'] ?? 0) === $groupId, new BusinessException('安全组正在使用'));
            if ($action === 'linkSecurityGroup') {
                throw_if((int) $host['status'] !== 5, new BusinessException('请先关闭实例再更换安全组'));
                $result = $this->client->request($this->supplier, 'security_group/add_instance', $body + ['instance_id' => $this->id]);
                throw_if(($result['instance_id'] ?? null) !== $this->id || (int) ($result['group_id'] ?? 0) !== $groupId,
                    new BusinessException('请核对安全组关联结果'));
            } else {
                throw new BusinessException('不支持此安全组操作');
            }
        }

        return [];
    }

    private function deleteGroup(int $groupId): array
    {
        throw_unless($groupId > 0 && in_array((string) $groupId, $this->resources->ids('groups'), true),
            new BusinessException('无权管理此安全组'));
        try {
            $detail = $this->client->request($this->supplier, 'security_group/detail', ['group_id' => $groupId]);
            throw_if((int) ($detail['group_id'] ?? 0) !== $groupId || (int) ($detail['line_id'] ?? 0) !== $this->line
                || (int) ($detail['is_default'] ?? 0) !== 2, new BusinessException('安全组归属未确认或为共享默认组'));
        } catch (BusinessException $exception) {
            if ($exception->getMessage() === '快快未找到对应资源') {
                // 上次删除已成功但本地清理失败：复核上游已不存在后补清本地记录并成功返回。
                $this->resources->remember('groups', (string) $groupId, true);

                return [];
            }

            throw $exception;
        }
        $host = (new KuaikuaiEcsInstance($this->client))->detail($this->supplier, $this->id);
        throw_if((int) ($host['security_group_id'] ?? 0) === $groupId, new BusinessException('安全组正在使用'));
        try {
            $this->client->request($this->supplier, 'security_group/delete', ['group_id' => $groupId]);
        } catch (BusinessException $exception) {
            if ($exception->getMessage() !== '快快未找到对应资源') {
                throw $exception;
            }
        }
        $this->resources->remember('groups', (string) $groupId, true);

        return [];
    }
}
