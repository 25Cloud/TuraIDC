<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\MofangCloud\Lib;

use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductUpstreamBinding;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\SupplierPluginBinding;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Upstream\Contracts\ProvidesBatchStatusSync;
use App\Services\Upstream\Contracts\ProvidesConsoleAccess;
use App\Services\Upstream\Contracts\ProvidesConsoleNetwork;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\Contracts\ProvidesConsoleSecurity;
use App\Services\Upstream\Contracts\ProvidesHostSuspension;
use App\Services\Upstream\Contracts\ProvidesHostTermination;
use App\Services\Upstream\Contracts\ProvidesOrderProvisioning;
use App\Services\Upstream\Contracts\ProvidesStatusSync;
use App\Services\Upstream\Contracts\UsesLocalRenewalBilling;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 魔方云能力门面：把平台要的方法名翻译成「按代际选出来的能力实现」。
 *
 * 平台只认 `['status' => 200, 'msg' => ..., 'data' => ...]` 这一套返回结构，
 * 一切代际差异（老版 `/v1` 与新版的字段、状态串、错误语义）都收敛在
 * `CloudOperations` 的两套实现里，本类不出现任何分支判断路径/字段。
 */
final class MofangCloudAdapter implements ProvidesBatchStatusSync, ProvidesConsoleAccess, ProvidesConsoleNetwork, ProvidesConsoleRuntime, ProvidesConsoleSecurity, ProvidesHostSuspension, ProvidesHostTermination, ProvidesOrderProvisioning, ProvidesStatusSync, UsesLocalRenewalBilling
{
    /** 控制台协议串 → 老接口的协议码（契约 §5.4：1=tcp、2=udp、3=tcp+udp） */
    private const NAT_PROTOCOLS = [
        'tcp' => 1,
        'udp' => 2,
        'tcp+udp' => 3,
    ];

    /** 提供给控制台的协议下拉项，顺序与上游语义一致 */
    private const NAT_PROTOCOL_OPTIONS = [
        ['value' => 'tcp', 'label' => 'TCP'],
        ['value' => 'udp', 'label' => 'UDP'],
        ['value' => 'tcp+udp', 'label' => 'TCP+UDP'],
    ];

    /**
     * @var array<int, CloudOperations>
     */
    private array $operationsCache = [];

    public function __construct(
        private readonly CloudClientFactory $clients,
    ) {}

    /**
     * 魔方云没有会话令牌（老版用 access-token、新版用请求签名，都在客户端内部维护），
     * 这里只回传代际标识，供平台把同一个「会话」贯穿一次请求链路。
     */
    public function login(Supplier $supplier): string
    {
        return 'mofang-cloud:'.$this->client($supplier)->mode()->value;
    }

    public function refreshJwt(Supplier $supplier): string
    {
        return $this->login($supplier);
    }

    /**
     * @return array<string, mixed>
     */
    public function getUserProfile(Supplier $supplier): array
    {
        $credentials = $this->client($supplier)->credentials();

        return [
            'status' => 200,
            'msg' => 'ok',
            'data' => [
                'mode' => $credentials->mode->value,
                'mode_label' => $credentials->mode->label(),
                'base_url' => $credentials->baseUrl,
                'account' => $credentials->account,
                'account_type' => $credentials->agentAccount ? 'agent' : 'admin',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getHostDetail(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->ok(['host' => $this->readHostForSync($this->operations($supplier), $hostId)]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getModuleStatus(Supplier $supplier, int $hostId, string $type = 'host', ?string $jwt = null): array
    {
        $status = $this->operations($supplier)->hostStatus($hostId);

        // 老版接口只提供当前任务，任务消失不能证明本次重装已完成。
        if ($type === 'reinstall' && array_key_exists('reinstalling', $status)) {
            if ($status['reinstalling']) {
                return $this->ok(['scope' => 'reinstall_task', 'status' => 'running', 'des' => '重装系统中']);
            }

            return $status['status'] === 'unknown'
                ? $this->ok(['scope' => 'reinstall_task', 'status' => 'unknown', 'des' => '主控暂未返回重装状态'])
                : $this->ok(['scope' => 'reinstall_task', 'status' => 'idle', 'des' => '主控当前没有正在执行的重装任务']);
        }

        if ($type === 'host' && ($status['reinstalling'] ?? false)) {
            $status['status'] = 'task';
            $status['des'] = '重装系统中';
        }

        unset($status['raw']);

        return $this->ok($status);
    }

    public function confirmedProvisionDetail(Supplier $supplier, int $hostId): array
    {
        return $this->operations($supplier)->confirmedProvisionDetail($hostId);
    }

    public function idlePower(Supplier $supplier, int $hostId): ?string
    {
        return $this->operations($supplier)->idlePower($hostId);
    }

    public function canSubmitDownstreamReinstall(Supplier $supplier, int $hostId): bool
    {
        return $this->operations($supplier)->idlePower($hostId) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function powerAction(Supplier $supplier, int $hostId, string $action, ?string $jwt = null): array
    {
        return $this->ok($this->operations($supplier)->power($action, $hostId));
    }

    /**
     * @return array<string, mixed>
     */
    public function getVncUrl(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->ok($this->operations($supplier)->vnc($hostId));
    }

    /**
     * @return array<string, mixed>
     */
    public function resetPassword(Supplier $supplier, int $hostId, string $password, ?string $jwt = null): array
    {
        return $this->ok($this->operations($supplier)->resetPassword($hostId, $password));
    }

    public function requiresReinstallPassword(Supplier $supplier): bool
    {
        return $this->operations($supplier)->mode() === CloudApiMode::Dcims;
    }

    /** 本地代理重装：旧主控只收 os/port/format_data_disk=0，由主控生成新密码，避免把请求密码当回执。 */
    public function submitDownstreamReinstall(Supplier $supplier, int $hostId, int $osId, int $port, #[\SensitiveParameter] ?string $password): array
    {
        $operations = $this->operations($supplier);
        $legacy = $operations->mode() === CloudApiMode::Legacy;
        throw_if($osId < 1 || $port < 1 || $port > 65535
            || ($legacy && $password !== null)
            || (! $legacy && trim((string) $password) === ''),
            new BusinessException('重装参数与主控不匹配', 42200));
        $receipt = $operations->reinstall($hostId, $legacy
            ? ['os_id' => $osId, 'port' => $port, 'format_data_disk' => 0]
            : ['os_id' => $osId, 'port' => $port, 'password' => $password, 'format_type' => 'first_partition']);
        $accepted = $legacy && ($receipt['async_accepted'] ?? null) === true;
        throw_unless($accepted || $this->confirmedSystemReceipt($receipt, $legacy, true),
            new CloudApiException('主控未确认重装受理', null, $legacy ? CloudApiMode::Legacy : CloudApiMode::Dcims));

        return $this->ok(array_intersect_key($receipt, ['password' => true, 'username' => true]));
    }

    public function submitDownstreamPasswordReset(Supplier $supplier, int $hostId, #[\SensitiveParameter] string $password): array
    {
        $operations = $this->operations($supplier);
        $receipt = $operations instanceof LegacyCloudOperations
            ? $operations->resetPassword($hostId, $password, allowPending: true)
            : $operations->resetPassword($hostId, $password);
        if ($operations instanceof LegacyCloudOperations && ($receipt['ok'] ?? null) === true && isset($receipt['password_pending'])) {
            return $this->ok(['password_pending' => (bool) $receipt['password_pending']]);
        }
        throw_unless($this->confirmedSystemReceipt($receipt, $operations->mode() === CloudApiMode::Legacy, false),
            new CloudApiException('主控未确认改密受理', null, $operations->mode()));

        return $this->ok([]);
    }

    private function confirmedSystemReceipt(#[\SensitiveParameter] array $receipt, bool $legacy, bool $reinstall): bool
    {
        $raw = $receipt['raw'] ?? [];
        if (($receipt['ok'] ?? null) !== true || ! is_array($raw)
            || ! empty($raw['error']) || ! empty($raw['data']['error'])
            || ! empty($raw['second_verify']) || ! empty($raw['data']['second_verify'])) {
            return false;
        }
        $status = $raw['status'] ?? '';
        $code = $raw['code'] ?? '';
        if (! in_array($status, ['', 'success', 200, '200'], true) || ! in_array($code, ['', 200, '200'], true)) {
            return false;
        }

        return $status !== '' || $code !== '' || ($legacy && ! $reinstall);
    }

    /**
     * 主架自动生成临时密码的救援入口；生成的密码只放 data，不进入日志/消息。
     *
     * @return array<string, mixed>
     */
    public function rescue(Supplier $supplier, int $hostId, string $system = 'linux', ?string $jwt = null): array
    {
        $result = $this->legacyRescueOperations($supplier)->rescue($hostId, $system);
        $password = trim((string) ($result['password'] ?? ''));

        return $this->ok(
            $password !== '' ? ['temporary_password' => $password] : [],
            $password !== '' ? '救援模式指令已提交' : '发起救援系统成功'
        );
    }

    public function rescueWithTemporaryPassword(Supplier $supplier, int $hostId, int $system, #[\SensitiveParameter] string $temporaryPassword): array
    {
        return $this->ok($this->legacyRescueOperations($supplier)->rescue($hostId, (string) $system, $temporaryPassword));
    }

    public function exitRescue(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->ok($this->legacyRescueOperations($supplier)->rescue($hostId, 'exit'));
    }

    private function legacyRescueOperations(Supplier $supplier): LegacyCloudOperations
    {
        $operations = $this->operations($supplier);
        throw_unless($operations instanceof LegacyCloudOperations, new BusinessException('当前上游不支持该救援操作', 42200));

        return $operations;
    }

    /**
     * 重装选项：平台要的是 `data.os[]` 里的 `os_id/name/group_name`，
     * 而两代魔方云给的镜像结构各不相同，这里统一摊平。
     *
     * @return array<string, mixed>
     */
    public function getReinstallOptions(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $options = $this->operations($supplier)->reinstallOptions($hostId);

        $os = [];
        $groups = [];
        foreach ($options as $option) {
            $osId = trim((string) ($option['id'] ?? ''));
            $name = trim((string) ($option['name'] ?? ''));
            if ($osId === '' || $name === '') {
                continue;
            }

            $groupName = trim((string) ($option['group'] ?? '')) ?: '默认分组';
            $os[] = [
                'os_id' => $osId,
                'name' => $name,
                'group_name' => $groupName,
            ];

            if (! isset($groups[$groupName])) {
                $groups[$groupName] = ['group_name' => $groupName, 'img' => ''];
            }
        }

        return $this->ok([
            'os' => $os,
            'os_group' => array_values($groups),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function reinstall(Supplier $supplier, int $hostId, string $osId, ?string $jwt = null): array
    {
        return $this->submitReinstall($supplier, $hostId, ['os_id' => $osId]);
    }

    public function reinstallWithPort(Supplier $supplier, int $hostId, string $osId, int $port, ?string $jwt = null): array
    {
        throw_if($port < 1 || $port > 65535, new BusinessException('远程端口不合法', 42200));

        return $this->submitReinstall($supplier, $hostId, ['os_id' => $osId, 'port' => $port, 'format_data_disk' => 0]);
    }

    private function submitReinstall(Supplier $supplier, int $hostId, array $params): array
    {
        $result = $this->operations($supplier)->reinstall($hostId, $params);

        $data = [];
        if (isset($result['password']) && trim((string) $result['password']) !== '') {
            $data['password'] = (string) $result['password'];
        }
        if (isset($result['username']) && trim((string) $result['username']) !== '') {
            $data['username'] = (string) $result['username'];
        }

        return $this->ok($data, trim((string) ($result['message'] ?? '')) ?: '重装系统指令已提交');
    }

    public function getSupportedModules(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        // 两代都能读取流量曲线；新版没有 CPU、内存统计端点。
        $modules = [[
            'type' => 'default',
            'function' => 'charts',
            'name' => '监控',
            'select' => [['value' => 'flow', 'label' => '流量']],
        ]];
        // 旧版魔方云有原生 /nat_acl 能力；新版接口不提供，不能对用户展示端口转发入口。
        if ($this->operations($supplier) instanceof LegacyCloudOperations) {
            $modules[] = [
                'type' => 'custom',
                'function' => 'nat_acl',
                'name' => 'NAT 转发',
                'select' => 'client_area',
            ];
        }

        return $this->ok(['list' => $modules]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMonitorChart(Supplier $supplier, int $hostId, array $query, ?string $jwt = null): array
    {
        throw_if(($query['type'] ?? 'flow') !== 'flow', new BusinessException('当前上游仅提供流量曲线', 42200));
        $operations = $this->operations($supplier);
        foreach (['start', 'end'] as $bound) {
            if (is_numeric($query[$bound] ?? null) && (int) $query[$bound] >= 1_000_000_000_000) {
                $query[$bound] = intdiv((int) $query[$bound], 1000);
            }
        }
        // 老版本用数值类型 2 查询 GB 数据；新版本曲线不提供单位，不猜测。
        $rows = $operations->trafficChart($hostId, [...$query, 'type' => 2, 'unit' => 'GB']);

        return $this->ok([
            'unit' => $operations instanceof LegacyCloudOperations ? 'GB' : '',
            'label' => ['流入', '流出'],
            'list' => [
                array_map(fn (array $row) => ['time' => $row['time'], 'value' => $row['in']], $rows),
                array_map(fn (array $row) => ['time' => $row['time'], 'value' => $row['out']], $rows),
            ],
        ]);
    }

    /** 实例性能使用毫秒时间和网卡采样，不能拿按 GB 汇总的用量当作带宽。 */
    public function getHostStatistics(Supplier $supplier, int $hostId, string $type, int $start, int $end): array
    {
        return $this->operations($supplier)->statistics($hostId, $type, ['start' => $start, 'end' => $end]);
    }

    public function getLocalProxyResource(
        Supplier $supplier,
        int $hostId,
        string $action,
        array $query = [],
        ?string $jwt = null,
    ): array {
        $operations = $this->operations($supplier);
        throw_unless(
            $operations instanceof LegacyCloudOperations,
            new BusinessException('当前主控不支持旧版财务监控接口', 42200),
        );

        return match ($action) {
            'chart' => $operations->localProxyChart($hostId, $query),
            'flow' => $operations->localProxyFlow($hostId),
            'flow_data' => $operations->localProxyFlowData($hostId, $query),
            default => throw new BusinessException('不支持的本地代理监控接口', 42200),
        };
    }

    /**
     * @param  array<array-key, mixed>  $queries
     * @return array<array-key, array{status_code:int, response:array<string, mixed>}>
     */
    public function getMonitorCharts(Supplier $supplier, int $hostId, array $queries, ?string $jwt = null): array
    {
        $charts = [];
        foreach ($queries as $key => $query) {
            $charts[$key] = ['status_code' => 200, 'response' => $this->getMonitorChart($supplier, $hostId, is_array($query) ? $query : [], $jwt)];
        }

        return $charts;
    }

    /**
     * @return array<string, mixed>
     */
    public function suspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->ok($this->operations($supplier)->suspend($hostId));
    }

    /**
     * @return array<string, mixed>
     */
    public function unsuspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->ok($this->operations($supplier)->unsuspend($hostId));
    }

    /**
     * @return array<string, mixed>
     */
    public function terminateHost(Supplier $supplier, int $hostId, string $reason = '', ?string $jwt = null): array
    {
        return $this->ok($this->operations($supplier)->terminate($hostId));
    }

    /**
     * 批量状态同步：逐台读详情 + 电源状态，形状与平台既有驱动一致。
     *
     * 详情读不到视为真故障（实例可能已被上游删除），整条判失败；
     * 电源状态是辅助信息，失败只降级为「仅同步详情」并带上 runtime_error。
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function syncServiceStatuses(Supplier $supplier, array $items, int $chunkSize = 10): array
    {
        $operations = $this->operations($supplier);
        $results = [];

        foreach ($items as $item) {
            $serviceId = (int) ($item['service_id'] ?? 0);
            $hostId = (int) ($item['host_id'] ?? 0);
            if ($serviceId <= 0 || $hostId <= 0) {
                continue;
            }

            try {
                $host = $this->readHostForSync($operations, $hostId);
            } catch (Throwable $exception) {
                $results[$serviceId] = ['error' => $exception->getMessage()];

                continue;
            }

            if (($host['domainstatus'] ?? '') === 'deleted') {
                $results[$serviceId] = ['host' => $host];

                continue;
            }

            $runtime = [];
            $runtimeError = null;

            try {
                $status = $operations->hostStatus($hostId);
                $runtime = [
                    'status' => (string) ($status['status'] ?? ''),
                    'des' => (string) ($status['task_name'] ?? ''),
                    'task' => (string) ($status['task'] ?? ''),
                ];
            } catch (Throwable $exception) {
                $runtimeError = $exception->getMessage();
            }

            $results[$serviceId] = [
                'host' => $host,
                'runtime' => $runtime,
                'runtime_error' => $runtimeError,
            ];
        }

        return ['services' => $results];
    }

    /**
     * 同步时只把明确确认的「实例不存在」当作已删除；空字段/上游占位值不往下发。
     *
     * @return array<string, mixed>
     */
    private function readHostForSync(CloudOperations $operations, int $hostId): array
    {
        try {
            $host = $operations->hostDetail($hostId);
        } catch (CloudApiException $exception) {
            if (! $exception->confirmsMissingInstance()) {
                throw $exception;
            }

            return ['id' => $hostId, 'domainstatus' => 'deleted'];
        }

        if (($host['domainstatus'] ?? '') === 'deleted') {
            if ((int) ($host['id'] ?? 0) !== $hostId) {
                throw new CloudApiException('主控返回的实例编号与绑定不一致，请核对绑定');
            }

            return ['id' => $hostId, 'domainstatus' => 'deleted'];
        }

        // 详情缺少登录信息时驱动会填空串和 0。同步时省略占位值，保留重装回执中的账号和端口。
        if (trim((string) ($host['username'] ?? '')) === '') {
            unset($host['username']);
        }
        if ((int) ($host['port'] ?? 0) === 0) {
            unset($host['port']);
        }

        return $host;
    }

    /**
     * 安全组列表：平台的安全组页会先看驱动有没有这个具名方法。
     *
     * @return array<string, mixed>
     */
    public function getSecurityGroups(Supplier $supplier, int $page = 1, int $limit = 9999, ?string $jwt = null): array
    {
        return $this->ok([
            'list' => $this->operations($supplier)->securityGroups(0),
        ]);
    }

    /* ------------------------------ 安全组写 ------------------------------ */

    /**
     * 安全组规则：平台的安全组页发现驱动有这个具名方法就走原生读，不再解析上游 HTML 模块。
     *
     * @return array<string, mixed>
     */
    public function getSecurityGroupRules(Supplier $supplier, int $groupId, int $hostId = 0, ?string $jwt = null): array
    {
        return $this->ok([
            'list' => $this->operations($supplier)->securityRules($hostId, $groupId),
        ]);
    }

    /**
     * 新建安全组：安全组挂在上游客户名下，必须靠 hostId 反查归属客户。
     *
     * @param  array<string, mixed>  $params  `name`、`description`、`host_id`
     * @return array<string, mixed>
     */
    public function createSecurityGroup(Supplier $supplier, array $params, ?string $jwt = null): array
    {
        $result = $this->ensureOk($this->operations($supplier)->createSecurityGroup(
            (int) ($params['host_id'] ?? 0),
            [
                'name' => trim((string) ($params['name'] ?? '')),
                'description' => trim((string) ($params['description'] ?? '')),
            ]
        ));

        return $this->ok(
            ['group_id' => (int) ($result['group_id'] ?? 0)],
            $this->successMessage($result, '安全组创建成功')
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteSecurityGroup(Supplier $supplier, int $groupId, int $hostId = 0, ?string $jwt = null): array
    {
        $result = $this->ensureOk($this->operations($supplier)->deleteSecurityGroup($hostId, $groupId));

        return $this->ok([], $this->successMessage($result, '安全组已删除'));
    }

    /**
     * @param  array<string, mixed>  $params  `direction`、`protocol`、`port`、`ip`、`description` 等
     * @return array<string, mixed>
     */
    public function createSecurityRule(Supplier $supplier, int $groupId, array $params, int $hostId = 0, ?string $jwt = null): array
    {
        unset($params['host_id']);
        $result = $this->ensureOk($this->operations($supplier)->createSecurityRule($hostId, $groupId, $params));

        return $this->ok(
            ['rule_id' => (int) ($result['rule_id'] ?? 0)],
            $this->successMessage($result, '安全组规则创建成功')
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteSecurityRule(Supplier $supplier, int $groupId, int $ruleId, int $hostId = 0, ?string $jwt = null): array
    {
        $result = $this->ensureOk($this->operations($supplier)->deleteSecurityRule($hostId, $groupId, $ruleId));

        return $this->ok([], $this->successMessage($result, '安全组规则已删除'));
    }

    /**
     * 应用安全组：签名与平台既有调用点保持一致（驱动 → 组 ID → 实例 ID → 会话）。
     *
     * @return array<string, mixed>
     */
    public function applySecurityGroup(Supplier $supplier, int $groupId, int $hostId = 0, ?string $jwt = null): array
    {
        $result = $this->ensureOk($this->operations($supplier)->applySecurityGroup($hostId, $groupId));

        return $this->ok([], $this->successMessage($result, '安全组已应用'));
    }

    /* ------------------------------ NAT 转发 ------------------------------ */

    /**
     * NAT 端口转发列表。
     *
     * 老接口的 `protocol` 是 1/2/3，控制台要的是 `tcp`/`udp`/`tcp+udp`（契约 §5.4），
     * 读写下都在本类做这一次翻译：上位层（`ServiceNatService`）只认字符串协议。
     *
     * @return array<string, mixed>
     */
    public function getNatRules(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $rows = $this->operations($supplier)->natRules($hostId);

        return $this->ok([
            'list' => array_values(array_map(fn (array $row): array => $this->normalizeNatRule($row), $rows)),
            'protocols' => self::NAT_PROTOCOL_OPTIONS,
            'can_create' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload  `name`、`ext_port`、`int_port`、`protocol`
     * @return array<string, mixed>
     */
    public function createNatRule(Supplier $supplier, int $hostId, array $payload, ?string $jwt = null): array
    {
        $protocol = strtolower(trim((string) ($payload['protocol'] ?? '')));
        if (! isset(self::NAT_PROTOCOLS[$protocol])) {
            throw new BusinessException('NAT 转发协议不在当前上游允许范围内', 42200);
        }

        $result = $this->ensureOk($this->operations($supplier)->createNatRule($hostId, array_filter([
            'name' => trim((string) ($payload['name'] ?? '')),
            'ext_port' => trim((string) ($payload['ext_port'] ?? '')),
            'int_port' => trim((string) ($payload['int_port'] ?? '')),
            'protocol' => self::NAT_PROTOCOLS[$protocol],
        ], static fn (mixed $value): bool => $value !== '')));

        return $this->ok([], $this->successMessage($result, '端口转发创建成功'));
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteNatRule(Supplier $supplier, int $hostId, int $ruleId, ?string $jwt = null): array
    {
        $result = $this->ensureOk($this->operations($supplier)->deleteNatRule($hostId, $ruleId));

        return $this->ok([], $this->successMessage($result, '端口转发已删除'));
    }

    /* ------------------------------ 快照 / 备份 ------------------------------ */

    /**
     * @return array<string, mixed>
     */
    public function getSnapshots(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->ok([
            'list' => $this->operations($supplier)->snapshots($hostId),
        ]);
    }

    /**
     * @param  array<string, mixed>  $params  `name`、`type`（snap|backup）、`disk_id`（可省）
     * @return array<string, mixed>
     */
    public function createSnapshot(Supplier $supplier, int $hostId, array $params, ?string $jwt = null): array
    {
        $type = strtolower(trim((string) ($params['type'] ?? 'snap')));
        if (! in_array($type, ['snap', 'backup'], true)) {
            throw new BusinessException('快照类型只能是快照（snap）或备份（backup）', 42200);
        }

        $name = trim((string) ($params['name'] ?? ''));
        if ($name === '') {
            throw new BusinessException('请填写快照名称', 42200);
        }

        $result = $this->ensureOk($this->operations($supplier)->createSnapshot($hostId, [
            'name' => $name,
            'type' => $type,
            'disk_id' => (int) ($params['disk_id'] ?? 0),
        ]));

        return $this->ok(
            ['snapshot_id' => (int) ($result['snapshot_id'] ?? 0)],
            $this->successMessage($result, $type === 'backup' ? '备份创建任务已提交' : '快照创建任务已提交')
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteSnapshot(Supplier $supplier, int $hostId, int $snapshotId, ?string $jwt = null): array
    {
        $result = $this->ensureOk($this->operations($supplier)->deleteSnapshot($hostId, $snapshotId));

        return $this->ok([], $this->successMessage($result, '删除任务已提交'));
    }

    /**
     * @return array<string, mixed>
     */
    public function restoreSnapshot(Supplier $supplier, int $hostId, int $snapshotId, ?string $jwt = null): array
    {
        $result = $this->ensureOk($this->operations($supplier)->restoreSnapshot($hostId, $snapshotId));

        return $this->ok([], $this->successMessage($result, '回滚任务已提交，实例数据将被覆盖，请稍后刷新查看'));
    }

    /* ------------------------------ ISO / 启动项 ------------------------------ */

    /**
     * ISO 面板数据：可选镜像 + 当前已挂载镜像 + 启动项。
     *
     * 当前挂载状态来自实例详情，`isoImages()` 只给可选列表，所以这里是两次上游调用；
     * 详情读不到不影响选镜像，降级为空串。
     *
     * @return array<string, mixed>
     */
    public function getIsoImages(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $operations = $this->operations($supplier);
        $images = $operations->isoImages($hostId);
        $detail = $this->safeDetail($operations, $hostId);

        return $this->ok([
            'list' => $images,
            'current_iso' => (string) ($detail['iso'] ?? ''),
            'bootorder' => (string) ($detail['bootorder'] ?? ''),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function mountIso(Supplier $supplier, int $hostId, string $isoId, ?string $jwt = null): array
    {
        $operations = $this->operations($supplier);
        $result = $this->ensureOk($operations->mountIso($hostId, $isoId));

        return $this->ok(
            ['host_detail' => $this->safeDetail($operations, $hostId)],
            $this->successMessage($result, 'ISO 已挂载，重启实例后生效')
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function unmountIso(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $operations = $this->operations($supplier);
        $result = $this->ensureOk($operations->unmountIso($hostId));

        return $this->ok(
            ['host_detail' => $this->safeDetail($operations, $hostId)],
            $this->successMessage($result, 'ISO 已卸载')
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function setBootOrder(Supplier $supplier, int $hostId, string $order, ?string $jwt = null): array
    {
        $order = strtolower(trim($order));
        if (! in_array($order, ['disk', 'cdrom'], true)) {
            throw new BusinessException('启动项只能设为硬盘优先（disk）或光驱优先（cdrom）', 42200);
        }

        $operations = $this->operations($supplier);
        $result = $this->ensureOk($operations->setBootOrder($hostId, $order));

        return $this->ok(
            ['host_detail' => $this->safeDetail($operations, $hostId)],
            $this->successMessage($result, '启动项已更新')
        );
    }

    /* ------------------------------ 改配 ------------------------------ */

    /**
     * 变更实例规格。
     *
     * 魔方云的实例没有「套餐」概念（开通报文就是显式的 cpu/内存/磁盘/带宽），
     * 所以改配只能按规格字段下发，不能像 zjmf 上游那样「换成另一个商品」。
     * 计费口径由平台在订单侧决定，本方法只负责把变更打到上游。
     *
     * @param  array<string, mixed>  $params  键见 `CloudOperations::changeConfig()`
     * @return array<string, mixed>
     */
    public function changeHostConfig(Supplier $supplier, int $hostId, array $params, ?string $jwt = null): array
    {
        $operations = $this->operations($supplier);
        $result = $this->ensureOk($operations->changeConfig($hostId, $params));

        return $this->ok([
            'applied' => is_array($result['applied'] ?? null) ? array_values($result['applied']) : [],
            'host_detail' => $this->safeDetail($operations, $hostId),
        ], $this->successMessage($result, '规格变更已提交'));
    }

    /**
     * 下单开通：驱动内完成「上游建实例 → 回读详情」，编排层只调这一个方法。
     *
     * @param  ?Service  $existingService  本地既有实例，用于幂等回查
     * @return array<string, mixed>
     */
    public function provisionOrder(Order $order, Supplier $supplier, ?Service $existingService = null): array
    {
        $product = $order->product;
        if (! $product instanceof Product) {
            throw new BusinessException('商品信息不存在，无法自动开通', 42200);
        }

        $operations = $this->operations($supplier);

        // 幂等：本地已经绑定过上游实例时只核实其存在，绝不重复下单。
        $localPurchase = $order->invoice && DownstreamOrderIdentity::isLocalPurchase($order->invoice);
        $existingHostId = (int) ($existingService?->provision_data['upstream_host_id'] ?? 0);
        if ($existingService instanceof Service && $existingHostId <= 0) {
            $existingHostId = (int) ($existingService->upstreamBinding?->upstream_service_id ?? 0);
        }

        if ($existingHostId > 0) {
            $detail = $localPurchase
                ? $this->localProvisionDetail($operations, $existingHostId)
                : $operations->hostDetail($existingHostId);

            return [
                'requested_host' => (string) (($existingService?->provision_data['requested_host'] ?? '') ?: ''),
                'upstream_host_ids' => [$existingHostId],
                'upstream_host_id' => $existingHostId,
                'host_detail' => $detail,
            ];
        }

        $params = $this->buildProvisionParams($order, $product, $supplier);
        $snapshot = is_array($order->config_snapshot ?? null) ? $order->config_snapshot : [];
        $isolated = $this->isIsolatedLocalOrder($existingService, $order, $snapshot);
        if ($isolated && $operations->mode() !== CloudApiMode::Legacy) {
            throw new BusinessException('当前主控不支持本地代理独立客户隔离开通，已停止开通', 42200);
        }
        // 下游本地代理订单没有供魔方云去重的请求号。发出创建请求前先写未确认标记，
        // 防止进程中断/丢响应后重启再次创建；只有人工核对后才能清除。
        $checkpoint = $localPurchase && $existingService instanceof Service && $existingService->exists;
        if ($checkpoint) {
            $state = is_array($existingService->provision_data ?? null) ? $existingService->provision_data : [];
            throw_if(! empty($state['upstream_provision_uncertain_at']),
                new ProvisionRetryNotAllowedException('上次魔方云开通结果未确认，请先人工核对'));
            if (! $isolated) {
                $state['upstream_provision_uncertain_at'] = now()->toDateTimeString();
                $state['upstream_provision_uncertain_reason'] = '魔方云创建请求尚未取得实例编号';
                $existingService->forceFill(['provision_data' => $state])->saveOrFail();
            }
        }
        if ($isolated && $existingService instanceof Service) {
            $name = $this->prepareIsolatedLocalClient($params, $existingService, $order, $snapshot, $supplier);
            $params['require_new_client'] = true;
            $params['client_username'] = $name;
            $params['client_ready_callback'] = function (int $clientId, string $username) use ($existingService, $order, $name): void {
                if ($username !== $name) {
                    throw new BusinessException('独立 VPC 客户名与订单不一致，已停止开通', 42200);
                }
                $this->saveIsolatedLocalClient($existingService, $order, $username, $clientId);
            };
        }
        $params['local_purchase'] = $localPurchase;

        try {
            $result = $operations->provision($params);
        } catch (Throwable $exception) {
            if ($isolated && $this->isExplicitRejection($exception)) {
                $this->clearHostUncertainCheckpoint($existingService, $order);
            }
            throw $exception;
        }
        if (($result['ok'] ?? false) !== true) {
            throw new BusinessException($this->messageOf($result), 42200);
        }

        $hostId = $result['host_id'] ?? 0;
        if ((string) $hostId === '' || (int) $hostId <= 0) {
            throw new BusinessException('上游未返回实例 ID，开通结果无法确认', 42200);
        }

        $hostId = (int) $hostId;
        if ($checkpoint) {
            $freshService = $existingService->fresh();
            $state = is_array($freshService?->provision_data ?? null) ? $freshService->provision_data : $state;
            $state['upstream_host_id'] = $hostId;
            unset($state['upstream_provision_uncertain_at'], $state['upstream_provision_uncertain_reason']);
            $existingService->forceFill(['provision_data' => $state])->saveOrFail();
        }
        $detail = [];

        try {
            // 刚开通的实例可能还在装系统，详情读不到不影响开通结果。
            $detail = $localPurchase
                ? $this->localProvisionDetail($operations, $hostId)
                : $operations->hostDetail($hostId);
        } catch (Throwable) {
            $detail = [];
        }

        return [
            'requested_host' => (string) ($params['hostname'] ?? ''),
            'upstream_host_ids' => [$hostId],
            'upstream_host_id' => $hostId,
            'host_detail' => $detail,
        ];
    }

    /**
     * 本地代理尚未确认的自动开通只接受主控明确稳定且已开机的实例；off/task/unknown
     * 或实例号不一致都返回空，由只读复查任务继续核对，避免把关机或创建中误判为已开通。
     *
     * @return array<string, mixed>
     */
    private function localProvisionDetail(CloudOperations $operations, int $hostId): array
    {
        try {
            $detail = $operations->confirmedProvisionDetail($hostId);
        } catch (Throwable) {
            return [];
        }
        if (! is_array($detail) || $detail === []
            || (int) ($detail['id'] ?? 0) !== $hostId
            || ! in_array(strtolower(trim((string) ($detail['domainstatus'] ?? ''))), ['on', 'active'], true)) {
            return [];
        }

        return $detail;
    }

    /**
     * 魔方云没有「主机名生成规则」这种上游配置，返回空载荷让平台回退本地规则。
     *
     * @return array<string, mixed>
     */
    public function getProductProvisionConfig(Supplier $supplier, int $productId): array
    {
        return ['status' => 200, 'msg' => 'ok', 'data' => []];
    }

    /**
     * 流量包购买：魔方云是「上游直接加量」，不产生上游账单，因此账单号恒为 0。
     *
     * @param  array<string, mixed>  $configOption
     * @return array<string, mixed>
     */
    public function purchaseTrafficPackage(
        Supplier $supplier,
        int $hostId,
        string $mode = 'flowpacket',
        array $configOption = [],
        int $flowPacketId = 0,
        string $rootUrl = '',
        ?string $jwt = null,
    ): array {
        $operations = $this->operations($supplier);
        $this->ok($operations->buyFlowPacket($hostId, $flowPacketId));

        $detail = [];
        try {
            $detail = $operations->hostDetail($hostId);
        } catch (Throwable) {
            $detail = [];
        }

        return [
            'upstream_invoice_id' => 0,
            'host_detail' => $detail,
        ];
    }

    /**
     * 只有已开启独立 VPC 开关的本地代理 VPC/固定 NAT 订单才拆分独立客户。
     * 校验原单/订单/发票/绑定归属，防止用其它订单的客户或伪造开通参数。
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function isIsolatedLocalOrder(?Service $existingService, Order $order, array $snapshot): bool
    {
        if (! $existingService instanceof Service || ! $existingService->exists) {
            return false;
        }
        $invoice = $order->invoice;
        if (! $invoice instanceof Invoice || ! DownstreamOrderIdentity::isLocalPurchase($invoice)) {
            return false;
        }
        $fixedNat = (int) ($snapshot['nat_acl_limit'] ?? 0) > 0 || ! empty($snapshot['default_nat_acl']);
        $vpc = ($snapshot['network_type'] ?? '') === 'vpc';
        if (! $vpc && ! $fixedNat) {
            return false;
        }
        if (config('services.zjmf_upstream.local_purchase_enabled') !== true
            || config('services.zjmf_upstream.local_vpc_enabled') !== true) {
            throw new BusinessException('本地代理 VPC/固定 NAT 开通未开启，已停止开通', 42200);
        }
        if ((int) $invoice->user_id !== (int) $order->user_id || (int) $invoice->order_id !== (int) $order->id
            || (int) $invoice->product_id !== (int) $order->product_id
            || (int) $invoice->service_id !== (int) $existingService->id
            || (int) $existingService->order_id !== (int) $order->id
            || (int) $existingService->user_id !== (int) $order->user_id) {
            throw new BusinessException('本地代理独立 VPC 订单归属不一致，已停止开通', 42200);
        }
        $binding = ZjmfUpstreamBinding::query()->where('invoice_id', (int) $invoice->id)
            ->where('service_id', (int) $existingService->id)->first();
        if (! $binding instanceof ZjmfUpstreamBinding || ! $binding->isFinanceLocal()
            || ! DownstreamOrderIdentity::bindingMatches($invoice, $binding)) {
            throw new BusinessException('本地代理独立 VPC 原购买绑定不一致，已停止开通', 42200);
        }
        if (array_intersect(['client', 'client_id', 'vpc'], array_keys($snapshot)) !== []) {
            throw new BusinessException('本地代理独立 VPC 订单禁止指定固定客户或网络', 42200);
        }
        if ($fixedNat) {
            if (! empty($snapshot['vpc_name'])) {
                throw new BusinessException('固定 NAT 订单必须由主控自动规划网络，不接受指定 vpc_name', 42200);
            }
        } elseif ($vpc && (! is_string($snapshot['vpc_name'] ?? null)
            || preg_match('/\AVPC-[a-f0-9]{16}\z/D', (string) $snapshot['vpc_name']) !== 1)) {
            throw new BusinessException('本地代理 VPC 缺少本站独立网络名称，已停止开通', 42200);
        }

        return true;
    }

    /** @return string 本订单唯一且稳定的独立客户名 */
    private function prepareIsolatedLocalClient(
        array &$params,
        Service $service,
        Order $order,
        array $snapshot,
        Supplier $supplier,
    ): string {
        $invoice = $order->invoice;
        if (! $invoice instanceof Invoice || ! DownstreamOrderIdentity::isLocalPurchase($invoice)) {
            throw new BusinessException('本地代理独立 VPC 原单不存在', 42200);
        }
        $username = $this->isolatedLocalClientUsername($order, $invoice, $supplier);
        $state = is_array($service->fresh()?->provision_data ?? null) ? $service->fresh()->provision_data : [];
        $marker = $state['local_upstream_client'] ?? null;
        if ($marker !== null) {
            if (! is_array($marker)
                || ! is_int($marker['client_id'] ?? null) || $marker['client_id'] < 1
                || ($marker['username'] ?? null) !== $username
                || (int) ($marker['order_id'] ?? 0) !== (int) $order->id
                || (int) ($marker['invoice_id'] ?? 0) !== (int) $invoice->id) {
                throw new BusinessException('原订单独立客户归属不一致，未继续开通', 42200);
            }
            $params['isolated_client_id'] = $marker['client_id'];
        }

        return $username;
    }

    private function isolatedLocalClientUsername(Order $order, Invoice $invoice, Supplier $supplier): string
    {
        $suffix = 'v'.substr(hash('sha256', (string) $invoice->idempotency_key.':'.(int) $order->id), 0, 16);
        $prefix = (string) $this->client($supplier)->credentials()->userPrefix;
        $username = substr($prefix, 0, max(0, 64 - strlen($suffix))).$suffix;
        if ($username === '' || preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $username) !== 1) {
            throw new BusinessException('无法生成独立 VPC 客户名', 42200);
        }

        return $username;
    }

    /** 在购买主机之前保存本订单已创建的独立客户 ID，并写入主机创建未确认 checkpoint。 */
    private function saveIsolatedLocalClient(
        Service $existingService,
        Order $order,
        #[\SensitiveParameter] string $username,
        int $clientId,
    ): void {
        if ($clientId < 1) {
            throw new BusinessException('独立 VPC 客户编号无效', 42200);
        }
        DB::transaction(function () use ($existingService, $order, $username, $clientId): void {
            $service = Service::query()->lockForUpdate()->find((int) $existingService->id);
            $invoice = Invoice::query()->where('order_id', (int) $order->id)
                ->where('user_id', (int) $order->user_id)->lockForUpdate()->first();
            if (! $service instanceof Service || ! $invoice instanceof Invoice
                || ! DownstreamOrderIdentity::isLocalPurchase($invoice)
                || (int) $invoice->service_id !== (int) $service->id
                || (int) $invoice->user_id !== (int) $order->user_id
                || (int) $service->order_id !== (int) $order->id
                || (int) $service->user_id !== (int) $order->user_id) {
                throw new BusinessException('独立 VPC 客户与订单绑定不一致，已停止开通', 42200);
            }
            $binding = ZjmfUpstreamBinding::query()->where('invoice_id', (int) $invoice->id)
                ->where('service_id', (int) $service->id)->lockForUpdate()->first();
            if (! $binding instanceof ZjmfUpstreamBinding || ! $binding->isFinanceLocal()
                || ! DownstreamOrderIdentity::bindingMatches($invoice, $binding)) {
                throw new BusinessException('独立 VPC 客户与原购买绑定不一致，已停止开通', 42200);
            }
            $state = is_array($service->provision_data ?? null) ? $service->provision_data : [];
            $marker = [
                'username' => $username, 'client_id' => $clientId,
                'order_id' => (int) $order->id, 'invoice_id' => (int) $invoice->id,
            ];
            $existingMarker = $state['local_upstream_client'] ?? null;
            if ($existingMarker !== null) {
                if (! is_array($existingMarker)
                    || ($existingMarker['username'] ?? null) !== $username
                    || (int) ($existingMarker['client_id'] ?? 0) !== $clientId
                    || (int) ($existingMarker['order_id'] ?? 0) !== (int) $order->id
                    || (int) ($existingMarker['invoice_id'] ?? 0) !== (int) $invoice->id) {
                    throw new BusinessException('原订单独立客户归属不一致，未继续开通', 42200);
                }
            } else {
                $state['local_upstream_client'] = $marker;
            }
            $state['upstream_provision_uncertain_at'] = now()->toDateTimeString();
            $state['upstream_provision_uncertain_reason'] = '魔方云创建请求尚未取得实例编号';
            $service->forceFill(['provision_data' => $state])->saveOrFail();
        });
    }

    /** 仅当主控明确拒绝创建主机（无实例副作用）时清除主机 checkpoint，保留本订单客户标记供重试复用。 */
    private function clearHostUncertainCheckpoint(?Service $existingService, Order $order): void
    {
        if (! $existingService instanceof Service || ! $existingService->exists) {
            return;
        }
        try {
            DB::transaction(function () use ($existingService, $order): void {
                $service = Service::query()->lockForUpdate()->find((int) $existingService->id);
                if (! $service instanceof Service || (int) $service->order_id !== (int) $order->id
                    || (int) $service->user_id !== (int) $order->user_id) {
                    return;
                }
                $state = is_array($service->provision_data ?? null) ? $service->provision_data : [];
                if (! isset($state['local_upstream_client'])) {
                    return;
                }
                unset($state['upstream_provision_uncertain_at'], $state['upstream_provision_uncertain_reason']);
                $service->forceFill(['provision_data' => $state])->saveOrFail();
            });
        } catch (Throwable) {
            // 清理失败保留原 unknown checkpoint，安全优先。
        }
    }

    private function isExplicitRejection(Throwable $exception): bool
    {
        $flags = get_object_vars($exception);

        return ($flags['explicitRejection'] ?? false) === true && ($flags['connectionFailed'] ?? false) !== true;
    }

    /**
     * 开通入参归一：把订单快照里的配置翻译成两代实现共用的键集合。
     *
     * 值缺失一律不传（`null` / `''` / `0` 视为未指定），避免把默认值当成用户选择发给上游。
     *
     * @return array<string, mixed>
     */
    private function buildProvisionParams(Order $order, Product $product, Supplier $supplier): array
    {
        $snapshot = is_array($order->config_snapshot ?? null) ? (array) $order->config_snapshot : [];
        // 隐藏的固定项（如「节点id」）下单页不会提交，却是上游开通必填；用户显式提交的值优先。
        $snapshot += self::hiddenFixedConfigDefaults($product->config_options);
        $userId = (int) ($order->user_id ?? 0);
        $prefix = $this->client($supplier)->credentials()->userPrefix;

        return array_filter([
            'product_id' => $this->resolveUpstreamProductId($product, $supplier),
            'hostname' => $this->stringValue($snapshot, ['hostname', 'host', 'domain']),
            'password' => $this->stringValue($snapshot, ['password', 'root_password', 'rootpass']),
            'os_id' => $this->stringValue($snapshot, ['os_id', 'os', 'image', 'mirror_os_id']),
            'os_name' => self::osImageName(
                $product->config_options,
                $this->stringValue($snapshot, ['os_id', 'os', 'image', 'mirror_os_id'])
            ),
            'area_id' => $this->intValue($snapshot, ['area_id', 'area', 'house_id']),
            'cpu' => $this->intValue($snapshot, ['cpu', 'cpu_num', 'cores']),
            'memory' => $this->intValue($snapshot, ['memory', 'memory_mb', 'ram']),
            'disk' => $this->intValue($snapshot, ['disk', 'disk_size', 'system_disk']),
            'bandwidth' => $this->intValue($snapshot, ['bandwidth', 'bwlimit', 'bw']),
            'flow' => $this->intValue($snapshot, ['flow', 'traffic', 'traffic_quota']),
            'ip_num' => $this->intValue($snapshot, ['ip_num', 'ipnum']),
            'ipv6_num' => $this->intValue($snapshot, ['ipv6_num', 'ipv6num']),
            'billing_cycle' => (string) ($order->billing_cycle ?? ''),
            'quantity' => max(1, (int) ($order->quantity ?? 1)),
            'client_username' => $userId > 0 ? $prefix.$userId : '',
            'client_user_id' => $userId,
            'config_options' => $snapshot,
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== 0 && $value !== []);
    }

    /**
     * 订单里选中的系统对应的镜像名称（如 `CentOS-7.6.1810-x64`）；对应不上返回空串。
     *
     * 迁移来的商品里，系统选项的 value 是旧系统的配置项行号（如 6234872），不是魔方云上的镜像 ID，
     * 直接提交上游会报「镜像ID错误」。名称才是两边共有的信息，开通时按它去上游镜像列表换出真实 ID。
     * 配置项里的 version 形如 `CentOS^CentOS-7.6.1810-x64`，取最后一个 `^` 之后的部分。
     */
    public static function osImageName(mixed $configOptions, string $selectedValue): string
    {
        $selectedValue = trim($selectedValue);
        if ($selectedValue === '' || ! is_array($configOptions)) {
            return '';
        }

        foreach ($configOptions as $group) {
            if (! is_array($group) || trim((string) ($group['submit_field'] ?? $group['field'] ?? '')) !== 'os') {
                continue;
            }

            foreach ((array) ($group['sub_items'] ?? $group['sub'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $matches = trim((string) ($item['value'] ?? '')) === $selectedValue
                    || trim((string) ($item['id'] ?? '')) === $selectedValue;
                if (! $matches) {
                    continue;
                }

                $label = trim((string) ($item['version'] ?? $item['option_name'] ?? ''));
                $caret = strrpos($label, '^');

                return trim($caret === false ? $label : substr($label, $caret + 1));
            }
        }

        return '';
    }

    /**
     * 从商品配置项里取出「隐藏且只有一个可选值」的项，作为开通参数的默认值（字段名 => 值）。
     *
     * 旧魔方财务用隐藏配置项给商品写死节点/区域等上游参数，下单页不展示也就不会提交。
     * 只取恰好一个未隐藏子项的分组：多个候选值时无法替用户决定，宁可不补，让上游报缺参。
     *
     * @return array<string, string>
     */
    public static function hiddenFixedConfigDefaults(mixed $configOptions): array
    {
        if (! is_array($configOptions)) {
            return [];
        }

        $defaults = [];
        foreach ($configOptions as $group) {
            if (! is_array($group) || ! filter_var($group['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $field = trim((string) ($group['submit_field'] ?? $group['field'] ?? ''));
            if ($field === '') {
                continue;
            }

            $candidates = [];
            foreach ((array) ($group['sub_items'] ?? $group['sub'] ?? []) as $item) {
                if (is_array($item) && ! filter_var($item['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $candidates[] = $item;
                }
            }

            if (count($candidates) !== 1) {
                continue;
            }

            $value = trim((string) ($candidates[0]['value'] ?? ''));
            if ($value !== '') {
                $defaults[$field] = $value;
            }
        }

        return $defaults;
    }

    private function resolveUpstreamProductId(Product $product, Supplier $supplier): int
    {
        $query = ProductUpstreamBinding::query()->where('product_id', (int) $product->id);
        $bindingIds = SupplierPluginBinding::query()
            ->where('supplier_id', (int) $supplier->id)
            ->pluck('id')
            ->all();

        if ($bindingIds !== []) {
            $query->whereIn('supplier_plugin_binding_id', $bindingIds);
        }

        return (int) ($query->orderByDesc('id')->value('upstream_product_id') ?? 0);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, string>  $keys
     */
    private function stringValue(array $snapshot, array $keys): string
    {
        foreach ($keys as $key) {
            $value = $snapshot[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, string>  $keys
     */
    private function intValue(array $snapshot, array $keys): int
    {
        foreach ($keys as $key) {
            $value = $snapshot[$key] ?? null;
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return 0;
    }

    private function operations(Supplier $supplier): CloudOperations
    {
        $supplierId = (int) $supplier->id;
        if (isset($this->operationsCache[$supplierId])) {
            return $this->operationsCache[$supplierId];
        }

        $client = $this->client($supplier);
        $operations = match ($client->mode()) {
            CloudApiMode::Legacy => new LegacyCloudOperations($client),
            CloudApiMode::Dcims => new DcimsCloudOperations($client),
        };

        $this->operationsCache[$supplierId] = $operations;

        return $operations;
    }

    /**
     * 能力实现统一返回 `['ok' => bool, 'message' => string, ...]`：
     * 失败直接抛出，成功则包装成平台约定的 `status/msg/data`。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ok(array $data, string $message = 'ok'): array
    {
        if (array_key_exists('ok', $data)) {
            if ($data['ok'] !== true) {
                throw new BusinessException($this->messageOf($data), 42200);
            }

            $message = $this->messageOf($data) ?: $message;
            $data = is_array($data['data'] ?? null) ? $data['data'] : [];
        }

        return [
            'status' => 200,
            'msg' => $message !== '' ? $message : 'ok',
            'data' => $data,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function messageOf(array $data): string
    {
        $message = trim((string) ($data['message'] ?? ''));

        return $message !== '' ? $message : '智简魔方云操作失败';
    }

    /**
     * 写操作的常见形状：成功时回一句面向用户的提示，失败时抛出。
     *
     * 与 {@see self::ok()} 的区别是「不吞掉上游字段」——调用方自己挑要回传的键，
     * 提示语单独取，避免把 `message` 和 `data` 搅在一起。
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function ensureOk(array $result): array
    {
        if (($result['ok'] ?? false) !== true) {
            throw new BusinessException($this->messageOf($result), 42200);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function successMessage(array $result, string $fallback): string
    {
        $message = trim((string) ($result['message'] ?? ''));

        return $message !== '' ? $message : $fallback;
    }

    /**
     * 读实例详情，失败时降级为空数组。
     *
     * 写操作成功后回读详情只是为了把最新状态带给控制台；
     * 详情读失败不能把「已经成功的操作」判成失败。
     *
     * @return array<string, mixed>
     */
    private function safeDetail(CloudOperations $operations, int $hostId): array
    {
        try {
            return $operations->hostDetail($hostId);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * 把上游 NAT 转发行归一成控制台口径（协议码 → 协议串）。
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeNatRule(array $row): array
    {
        $rawProtocol = $row['protocol'] ?? '';
        $code = is_numeric($rawProtocol) ? (int) $rawProtocol : self::NAT_PROTOCOLS[strtolower(trim((string) $rawProtocol))] ?? 0;

        $protocol = match ($code) {
            1 => 'tcp',
            2 => 'udp',
            3 => 'tcp+udp',
            default => strtolower(trim((string) $rawProtocol)),
        };

        $label = match ($protocol) {
            'tcp' => 'TCP',
            'udp' => 'UDP',
            'tcp+udp' => 'TCP+UDP',
            default => strtoupper($protocol),
        };

        $externalHost = trim((string) ($row['nat_host_ip'] ?? ''));
        $externalPort = trim((string) ($row['ext_port'] ?? ''));
        $externalAddress = match (true) {
            $externalHost !== '' && $externalPort !== '' => $externalHost.':'.$externalPort,
            $externalHost !== '' => $externalHost,
            default => $externalPort,
        };

        $id = (int) ($row['id'] ?? 0);
        $name = trim((string) ($row['name'] ?? ''));

        return [
            'id' => $id,
            'name' => $name,
            'external_address' => $externalAddress,
            'external_host' => $externalHost,
            'external_port' => $externalPort,
            'internal_port' => trim((string) ($row['int_port'] ?? '')),
            'protocol' => $protocol,
            'protocol_label' => $label,
            'can_delete' => $id > 0 && (! array_key_exists('can_delete', $row) || filter_var($row['can_delete'], FILTER_VALIDATE_BOOL)),
            // 兼容只提供默认名称的旧主控，同时保护明确标为默认的自定义名称规则。
            'is_default' => $name === '默认' || filter_var($row['is_default'] ?? false, FILTER_VALIDATE_BOOL),
        ];
    }

    private function client(Supplier $supplier): CloudApiClient
    {
        return $this->clients->make($supplier);
    }
}
