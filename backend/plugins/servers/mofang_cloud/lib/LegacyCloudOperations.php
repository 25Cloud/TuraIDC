<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\MofangCloud\Lib;

use Illuminate\Support\Facades\Log;

/**
 * 魔方云老版本接口（legacy `/v1`）能力实现。
 *
 * 协议细节来自智简魔方财务 3.7.6 的 `app/common/logic/DcimCloud.php`（见
 * `C:\Windows\Temp\mfcloud-research\old-api-contract.md`），要点：
 *
 * - 详情字段通常在顶层、列表在 `data` 里（NAT 另有 `nat_host_ip`），状态接口也可能带 `data` 信封；
 * - `status` 字段含义随端点而变：写在业务响应里是「成功标志」(`success`)，写在
 *   `/clouds/{id}/status` 里是「云主机运行状态」(`on`/`off`/…)，两者不能混用；
 * - 救援、重装和改密保留 HTTP 202 受理语义，另行检查业务拒绝和二次验证；
 *   电源回执可以没有业务状态，实际电源状态以查询结果为准；
 *   改密回执没有明确结果时，只读核对同一实例的密码记录；
 *   重装也接受 `200`，回执未给出结果时只读核对重装任务；
 *   暂停/恢复只认 `status === "success"`；NAT/安全组这类写操作还接受 `200`；
 * - 删机特殊：`DELETE /clouds/{id}` 返回 HTTP 404 也算删除成功（实例已不存在）。
 *
 * 失败一律抛 {@see CloudApiException}（消息面向用户可读），不返回半成品结构。
 */
final class LegacyCloudOperations implements CloudOperations
{
    /** 老接口「成功」标志：字符串 success（少数端点用数字 200） */
    private const STATUS_SUCCESS = 'success';

    /** 老接口成功标志的另一形态（NAT/安全组等写操作允许 200） */
    private const STATUS_OK = 200;

    private const GB_DIVISOR = 1073741824;

    public function __construct(
        private readonly CloudApiClient $client,
    ) {
        if ($client->mode() !== CloudApiMode::Legacy) {
            throw new CloudApiException(
                '智简魔方云老版本能力实现只能搭配老版本客户端（当前代际：'.$client->mode()->label().'）',
                null,
                $client->mode()
            );
        }
    }

    public function mode(): CloudApiMode
    {
        return CloudApiMode::Legacy;
    }

    public function hostDetail(int $hostId): array
    {
        $body = $this->client->request('GET', '/clouds/'.$hostId);
        $status = strtolower($this->string($body['status'] ?? ''));
        $code = $this->string($body['code'] ?? $status);
        if (in_array($code, ['400', '401', '403', '404', '410'], true)) {
            throw new CloudApiException($this->failureMessage($body, '获取实例详情失败'), (int) $code, CloudApiMode::Legacy);
        }

        return [
            'id' => (int) ($body['id'] ?? $hostId),
            'domain' => $this->string($body['hostname'] ?? ''),
            'domainstatus' => in_array($status, ['deleted', 'recycle'], true) ? 'deleted' : $this->mapStatus($status),
            'dedicatedip' => $this->string($body['mainip'] ?? ''),
            'assignedips' => $this->assignedIps($body),
            'username' => $this->string($body['osuser'] ?? ''),
            'password' => $this->string($body['rootpassword'] ?? ''),
            'port' => (int) ($body['port'] ?? 0),
            'os' => $this->string($body['system'] ?? ''),
            // 老接口详情不含已用流量与套餐名，留空交由平台自行补齐，不臆造
            'bwusage' => 0.0,
            'bwlimit' => (int) ($body['traffic_quota'] ?? 0),
            'bwlimit_included' => (int) ($body['tmp_traffic'] ?? 0),
            'cpu' => (int) ($body['cpu'] ?? 0),
            'memory' => (int) ($body['memory'] ?? 0),
            'disk' => $this->disks($body['disk'] ?? []),
            'node_id' => (int) ($body['node_id'] ?? 0),
            'kvmid' => $this->string($body['kvmid'] ?? ''),
            'product_name' => $this->string($body['product_name'] ?? ''),
            'created_at' => $this->string($body['create_time'] ?? ''),
            'expires_at' => $this->string($body['expires_at'] ?? ''),
            'rescue' => (int) ($body['rescue'] ?? 0),
            'iso' => $this->string($body['iso'] ?? ''),
            'bootorder' => $this->string($body['bootorder'] ?? ''),
            'raw' => $body,
        ];
    }

    public function confirmedProvisionDetail(int $hostId): array
    {
        $host = $this->hostDetail($hostId);
        $raw = $host['raw'];
        if (! isset($raw['id']) || ! $this->consistentHost($raw, $hostId)) {
            return [];
        }
        if (in_array($host['domainstatus'], ['suspend', 'deleted'], true)) {
            return $host;
        }

        return in_array($raw['status'] ?? null, ['on', 'off'], true) && $this->noTask($raw) ? $host : [];
    }

    public function idlePower(int $hostId): ?string
    {
        $current = $this->hostStatus($hostId);
        $raw = $current['raw'];

        return in_array($current['status'], ['on', 'off'], true)
            && $this->consistentHost($raw, $hostId) && $this->noTask($raw) ? $current['status'] : null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function consistentHost(array $body, int $id): bool
    {
        if ($id < 1 || (isset($body['data']) && ! is_array($body['data']))) {
            return false;
        }
        foreach ([$body, is_array($body['data'] ?? null) ? $body['data'] : []] as $row) {
            if (! empty($row['error']) || ! empty($row['second_verify'])
                || ! in_array($row['code'] ?? '', ['', 200, '200'], true)
                || (array_key_exists('id', $row) && ! in_array($row['id'], [$id, (string) $id], true))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function noTask(array $body): bool
    {
        return empty($body['task']) && empty($body['task_name'])
            && empty($body['data']['task']) && empty($body['data']['task_name']);
    }

    public function hostStatus(int $hostId): array
    {
        $body = $this->client->request('GET', '/clouds/'.$hostId.'/status');

        // 老版状态接口既有平铺响应，也有 status=success、状态字段放在 data 的响应。
        $state = $this->isStrictSuccess($body) && is_array($body['data'] ?? null) ? $body['data'] : $body;
        $status = $this->mapStatus($state['status'] ?? '');
        $task = $this->string($state['task'] ?? '');
        $taskName = $this->string($state['task_name'] ?? '');
        $reinstalling = $status === 'task' && (
            in_array(strtolower($task), ['reinstall', 'rebuid', 'rebuild'], true)
            || str_contains($taskName, '重装')
        );

        return [
            'status' => $status,
            'task' => $task,
            'task_name' => $taskName,
            'reinstalling' => $reinstalling,
            'raw' => $body,
        ];
    }

    public function power(string $action, int $hostId): array
    {
        // 硬关是 hardoff、硬启是 hard_reboot —— 老接口没有下划线版本
        $endpoint = match (strtolower(trim($action))) {
            'on', 'start', 'boot', 'power_on' => 'on',
            'off', 'stop', 'shutdown', 'power_off' => 'off',
            'reboot', 'restart' => 'reboot',
            'hard_off', 'hardoff', 'force_off' => 'hardoff',
            'hard_reboot', 'hardreboot', 'force_restart' => 'hard_reboot',
            default => throw new CloudApiException(
                '不支持的电源操作：'.$action.'（仅支持 on / off / reboot / hard_off / hard_reboot）',
                null,
                CloudApiMode::Legacy
            ),
        };

        $body = $this->client->request('POST', '/clouds/'.$hostId.'/'.$endpoint);
        $status = $body['status'] ?? '';
        $code = $body['code'] ?? '';
        $unconfirmed = $status === '' && $code === '';
        $message = $this->string($body['msg'] ?? '') ?: $this->string($body['message'] ?? '');

        // 冲突标志、明确拒绝或二次验证不能被「无业务状态」的回执兜底吞成成功。
        try {
            $this->assertControlReceipt($body, '电源操作失败', 200);
        } catch (CloudApiException $exception) {
            throw new CloudApiException(
                $message ?: $this->failureMessage($body, '电源操作失败'),
                null,
                CloudApiMode::Legacy,
                explicitRejection: $exception->explicitRejection,
            );
        }

        // 旧版魔方财务客户端会替成功的 HTTP 回执补 success，主控原始响应可以不带此字段。
        if (! empty($body['error'])
            || ($status !== '' && ! in_array($this->string($status), [self::STATUS_SUCCESS, (string) self::STATUS_OK], true))
            || ($code !== '' && $this->string($code) !== (string) self::STATUS_OK)
            || ($unconfirmed && $message !== '')) {
            throw new CloudApiException($message ?: $this->failureMessage($body, '电源操作失败'), null, CloudApiMode::Legacy);
        }

        return [
            'ok' => true,
            'message' => $unconfirmed
                ? '电源指令已发送，主控未明确确认，请稍后查看实例状态'
                : ($message ?: '电源指令已提交，请稍后查看实例状态'),
            'raw' => $body,
        ];
    }

    public function vnc(int $hostId): array
    {
        $body = $this->client->request('POST', '/clouds/'.$hostId.'/vnc');

        // 主控可直接返回平铺的连接信息，但显式失败不能被地址字段覆盖。
        if ((array_key_exists('status', $body) && ! $this->isStrictSuccess($body))
            || (array_key_exists('code', $body) && $this->string($body['code']) !== (string) self::STATUS_OK)
            || ! empty($body['error'])
            || ! empty($body['second_verify'])
            || ! empty($body['data']['error'])
            || ! empty($body['data']['second_verify'])) {
            throw new CloudApiException($this->failureMessage($body, '获取 VNC 连接失败'), null, CloudApiMode::Legacy);
        }

        foreach (['vnc_url_https', 'vnc_url_http', 'vnc_url'] as $key) {
            $url = $this->string($body[$key] ?? '');
            if (filter_var($url, FILTER_VALIDATE_URL) === false
                || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['https', 'http', 'wss', 'ws'], true)) {
                continue;
            }

            return [
                'url' => $url,
                'token' => $this->string($body['token'] ?? ''),
                'pass' => $this->string($body['vnc_pass'] ?? ''),
                'raw' => $body,
            ];
        }

        throw new CloudApiException($this->failureMessage($body, '获取 VNC 连接失败'), null, CloudApiMode::Legacy);
    }

    public function resetPassword(int $hostId, #[\SensitiveParameter] string $password, string $username = '', bool $allowPending = false): array
    {
        // 老接口改密只收 password，没有 username 参数（传了也不认），故忽略 $username
        $response = $this->requestWithStatus('PUT', '/clouds/'.$hostId.'/password', [
            'password' => $password,
        ]);
        $body = $response['body'];

        if ($response['http_status'] === 202) {
            $this->assertControlReceipt($body, '主控未确认改密受理');
            $pending = ! $this->matchesRecordedPassword($hostId, $password);
            // 202 只是受理：未看到本实例已记录目标密码前，不能让上层缓存新密码。
            if ($pending && ! $allowPending) {
                throw new CloudApiException('重置密码指令已提交，请稍后刷新实例详情，勿重复提交', 202, CloudApiMode::Legacy);
            }

            return [
                'ok' => true,
                'message' => $pending ? '重置密码指令已提交' : '主控已记录新密码，请稍后登录验证',
                'raw' => $body,
                'password_pending' => $pending,
            ];
        }

        $status = $body['status'] ?? '';
        $code = $body['code'] ?? '';
        $needsCheck = $status === '' && $code === '';
        $message = $this->string($body['msg'] ?? '') ?: $this->string($body['message'] ?? '');

        if (! empty($body['error'])
            || ! empty($body['second_verify'])
            || ! empty($body['data']['error'])
            || ! empty($body['data']['second_verify'])
            || ! in_array($status, ['', self::STATUS_SUCCESS, self::STATUS_OK, '200'], true)
            || ! in_array($code, ['', self::STATUS_OK, '200'], true)
            || ($needsCheck && $message !== '')) {
            $rejected = ! empty($body['error']) || ! empty($body['second_verify']) || ! empty($body['data']['error']) || ! empty($body['data']['second_verify'])
                || in_array($status, ['error', 'failed', 'fail', 400, '400'], true)
                || in_array($code, [400, '400', 403, '403', 422, '422'], true);
            throw new CloudApiException($message ?: $this->failureMessage($body, '重置密码失败'), null, CloudApiMode::Legacy, explicitRejection: $rejected);
        }

        $this->assertControlReceipt($body, '主控未确认改密受理', $response['http_status']);

        // 上层收到成功回执后会缓存新密码。主控未给出结果时只核对一次，不重发改密指令。
        if ($needsCheck && ! $this->matchesRecordedPassword($hostId, $password)) {
            throw new CloudApiException('重置密码请求已发送，主控暂未确认，请稍后刷新实例详情，勿重复提交', null, CloudApiMode::Legacy);
        }

        return [
            'ok' => true,
            'message' => $needsCheck ? '主控已记录新密码，请稍后登录验证' : '重置密码指令已提交',
            'raw' => $body,
        ];
    }

    private function matchesRecordedPassword(int $hostId, #[\SensitiveParameter] string $password): bool
    {
        try {
            $host = $this->hostDetail($hostId);
        } catch (CloudApiException) {
            return false;
        }

        // 归一化详情会补齐缺失的 ID、去除密码两端的空白，核对时必须使用原始值。
        $raw = $host['raw'];

        return in_array($raw['id'] ?? null, [$hostId, (string) $hostId], true)
            && empty($raw['error']) && empty($raw['data']['error'])
            && empty($raw['second_verify']) && empty($raw['data']['second_verify'])
            && in_array($raw['code'] ?? '', ['', self::STATUS_OK, '200'], true)
            && (($raw['status'] ?? '') === '' || ! in_array($host['domainstatus'], ['unknown', 'deleted'], true))
            && trim($password, '*') !== ''
            && ! in_array(strtolower(trim($password)), ['hidden', 'masked', 'secret'], true)
            && ($raw['rootpassword'] ?? null) === $password;
    }

    public function reinstallOptions(int $hostId): array
    {
        $options = [];

        foreach ($this->imageList() as $item) {
            if ((int) ($item['status'] ?? 0) !== 1) {
                continue;
            }

            $options[] = [
                'id' => (int) ($item['id'] ?? 0),
                'name' => $this->string($item['name'] ?? ''),
                'group' => $this->imageGroup($item),
            ];
        }

        return $options;
    }

    public function reinstall(int $hostId, array $params): array
    {
        // 契约 §3.4：`os`/`port`/`format_data_disk`/`system_disk_size` 是真实字段，
        // password 与 partition_mode 老接口不收，只在返回里回传上游给的新密码
        $payload = [
            'os' => $this->string($params['os'] ?? $params['os_id'] ?? ''),
        ];

        $port = (int) ($params['port'] ?? 0);
        if ($port > 0 && $port <= 65535) {
            $payload['port'] = $port;
        }

        if (array_key_exists('format_data_disk', $params)) {
            $payload['format_data_disk'] = (int) $params['format_data_disk'];
        }

        if (isset($params['system_disk_size']) && $params['system_disk_size'] !== '') {
            $payload['system_disk_size'] = $params['system_disk_size'];
        }

        $response = $this->requestWithStatus('PUT', '/clouds/'.$hostId.'/reinstall', $payload);
        $body = $response['body'];
        $accepted = $response['http_status'] === 202;

        if ($accepted) {
            $this->assertControlReceipt($body, '主控未确认重装受理');
            $message = '重装系统指令已提交';
        } else {
            // 非 202 的明确业务拒绝、二次验证或冲突标志必须保留失败，不能用任务查询洗成成功。
            try {
                $this->assertControlReceipt($body, '重装失败', $response['http_status']);
            } catch (CloudApiException $exception) {
                throw new CloudApiException(
                    $this->failureMessage($body, '重装失败'),
                    null,
                    CloudApiMode::Legacy,
                    explicitRejection: $exception->explicitRejection,
                );
            }

            $status = $body['status'] ?? '';
            $code = $body['code'] ?? '';
            $statusText = $status === '' ? '' : $this->string($status);
            $codeText = $code === '' ? '' : $this->string($code);
            $messageText = $this->string($body['msg'] ?? $body['message'] ?? '');

            if ($this->isStrictSuccess($body)
                || $statusText === (string) self::STATUS_OK
                || $codeText === (string) self::STATUS_OK) {
                $message = '重装发起成功';
            } elseif ($statusText !== '' || $codeText !== '' || $messageText !== '') {
                throw new CloudApiException(
                    $this->failureMessage($body, '重装失败'),
                    null,
                    CloudApiMode::Legacy,
                    explicitRejection: $statusText !== '' || $codeText !== '' || $messageText !== '',
                );
            } else {
                // 回执没有明确结果时只查任务，不重发重装，也不把已有任务归因于本次请求。
                $message = '重装请求已发送，主控尚未确认，请稍后在实例页面查看状态';
                try {
                    if ($this->hostStatus($hostId)['reinstalling']) {
                        $message = '主控显示正在重装，可在实例页面查看状态';
                    }
                } catch (CloudApiException) {
                    // 状态读取失败时保留已发送的回执，由实例页面继续查询。
                }
            }
        }

        return [
            'ok' => true,
            'async_accepted' => $accepted,
            'message' => $message,
            // 上游重装后会返回新密码（data.password / data.user），平台要回写
            'password' => $this->string($body['data']['password'] ?? ($accepted ? ($body['password'] ?? '') : '')),
            'username' => $this->string($body['data']['user'] ?? ($accepted ? ($body['user'] ?? '') : '')),
            'raw' => $body,
        ];
    }

    public function rescue(int $hostId, string $system = 'linux', #[\SensitiveParameter] ?string $temporaryPassword = null): array
    {
        $system = trim($system);
        $exit = strtolower($system) === 'exit';
        $failure = $exit ? '退出救援系统失败' : '发起救援系统失败';
        $explicitPassword = $temporaryPassword !== null;

        if (! $exit) {
            if ($explicitPassword) {
                $type = match (strtolower(trim($system))) {
                    'windows', 'win', '2' => 2,
                    'linux', 'lin', '1' => 1,
                    default => throw new CloudApiException('不支持的救援系统类型', null, CloudApiMode::Legacy),
                };
                if (trim((string) $temporaryPassword) === '') {
                    throw new CloudApiException('请输入临时密码', null, CloudApiMode::Legacy);
                }
                $tempPass = $temporaryPassword;
            } else {
                // 允许 `linux:临时密码` 形式显式指定；不指定时随机生成并回传，因为老接口 temp_pass 必填
                [$type, $tempPass] = $this->rescueTarget($system);
            }
            $payload = ['type' => $type, 'temp_pass' => $tempPass];
        } else {
            $tempPass = '';
            $payload = [];
        }

        try {
            // `exit` 走退出救援（DELETE /clouds/{id}/rescue）
            $response = $this->requestWithStatus($exit ? 'DELETE' : 'POST', '/clouds/'.$hostId.'/rescue', $payload);
        } catch (CloudApiException $exception) {
            // 主控的错误文案可能回显临时密码，不把原异常或响应交给上层。
            throw new CloudApiException(
                $failure,
                $exception->httpCode(),
                CloudApiMode::Legacy,
                connectionFailed: $exception->connectionFailed,
                explicitRejection: $exception->explicitRejection,
            );
        }
        $body = $response['body'];
        $this->assertControlReceipt($body, $failure, $response['http_status']);
        if ($response['http_status'] !== 202 && ! $this->isStrictSuccess($body)
            && ! ($exit && in_array($body['status'] ?? null, [200, '200'], true))) {
            throw new CloudApiException($failure, null, CloudApiMode::Legacy);
        }

        if ($exit) {
            return [
                'ok' => true,
                'message' => '退出救援系统发起成功',
                'raw' => $body,
            ];
        }

        if ($explicitPassword) {
            // 调用方已持有用户提交的临时密码；响应和异常都不能再次回显或传播上游回包。
            return [
                'ok' => true,
                'message' => '发起救援系统成功',
                'raw' => $body,
            ];
        }

        return [
            'ok' => true,
            'message' => '发起救援系统成功（临时密码：'.$tempPass.'）',
            'password' => $tempPass,
            'raw' => $body,
        ];
    }

    public function cancelTask(int $hostId): array
    {
        throw new CloudApiException('智简魔方云老版本接口不支持取消任务', null, CloudApiMode::Legacy);
    }

    public function taskStatus(int $hostId): array
    {
        $status = $this->hostStatus($hostId);
        $task = $this->string($status['task'] ?? '');

        return [
            'running' => $task !== '',
            'task_type' => $this->taskType($task),
            'name' => $this->string($status['task_name'] ?? '') !== ''
                ? $this->string($status['task_name'])
                : $task,
            // 老接口不暴露进度百分比，只能给 0
            'progress' => 0,
            'step' => $this->string($status['task_name'] ?? ''),
            'error' => '',
            'raw' => $status['raw'] ?? [],
        ];
    }

    public function trafficUsage(int $hostId): array
    {
        $body = $this->client->request('GET', '/net_info', [], ['host_id' => $hostId]);

        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        $window = is_array($body['info']['30_day'] ?? null) ? $body['info']['30_day'] : [];

        $limit = (int) ($meta['traffic_quota'] ?? 0);
        $extra = (int) ($meta['tmp_traffic'] ?? 0);

        // traffic_type: 1=进 accept、2=出 send、3=双向 total（契约 §5.4）
        $usedBytes = match ((int) ($meta['traffic_type'] ?? 3)) {
            1 => $this->float($window['accept'] ?? 0),
            2 => $this->float($window['send'] ?? 0),
            default => $this->float($window['total'] ?? 0),
        };
        $used = round($usedBytes / self::GB_DIVISOR, 2);

        return [
            'used' => $used,
            'limit' => $limit,
            'extra' => $extra,
            'percent' => $limit > 0 ? round($used / $limit * 100, 2) : 0.0,
            // 老接口不给下次重置时间
            'reset_at' => '',
            'raw' => $body,
        ];
    }

    public function trafficChart(int $hostId, array $query): array
    {
        $params = [
            'type' => (int) ($query['type'] ?? 2),
            'start_time' => $this->millisecond($query['start_time'] ?? $query['start'] ?? 0),
            'end_time' => $this->millisecond($query['end_time'] ?? $query['end'] ?? 0),
            'unit' => $this->string($query['unit'] ?? 'GB'),
        ];

        $body = $this->client->request('GET', '/clouds/'.$hostId.'/flow_data', [], $params);

        $points = [];
        foreach ($this->rows($body) as $item) {
            $points[] = [
                'time' => $this->timestamp($item['time'] ?? 0),
                'in' => round($this->float($item['in'] ?? 0), 2),
                'out' => round($this->float($item['out'] ?? 0), 2),
            ];
        }

        return $points;
    }

    public function localProxyFlow(int $hostId): array
    {
        $body = $this->client->request('GET', '/net_info', [], ['host_id' => $hostId]);
        $this->assertMetricResponse($body);
        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        if (! is_numeric($meta['traffic_quota'] ?? null) || ! is_numeric($meta['tmp_traffic'] ?? 0)) {
            throw new CloudApiException('主控流量信息不完整', null, CloudApiMode::Legacy);
        }
        $limit = (float) $meta['traffic_quota'];
        $reset = $meta['flow_reset_time'] ?? null;

        return [
            'total' => $limit > 0 ? ($limit + (float) ($meta['tmp_traffic'] ?? 0)).' GB' : '-',
            'leave' => '-',
            'reset_flow_date' => is_string($reset) && $this->validFlowTime($reset) ? $reset : '-',
        ];
    }

    private function validFlowTime(string $time): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $time) === 1
            && date('Y-m-d H:i:s', (int) strtotime($time)) === $time;
    }

    private function assertMetricResponse(array $body, bool $hostDetail = false): void
    {
        if (! in_array($body['code'] ?? 200, [200, '200'], true) || ! empty($body['error'])
            || ! empty($body['second_verify']) || ! empty($body['data']['error']) || ! empty($body['data']['second_verify'])
            || ! in_array($body['status'] ?? 200, $hostDetail ? [200, '200', 'success', 'on', 'off', 'task', 'paused', 'wait_reboot'] : [200, '200', 'success'], true)) {
            throw new CloudApiException('主控未确认监控数据', null, CloudApiMode::Legacy);
        }
    }

    public function localProxyFlowData(int $hostId, array $query): array
    {
        $body = $this->client->request('GET', '/clouds/'.$hostId.'/flow_data', [], [
            'type' => 2, 'unit' => 'GB',
            'start_time' => $this->millisecond($query['start_time']),
            'end_time' => $this->millisecond($query['end_time']),
        ]);
        $this->assertMetricResponse($body);
        $rawUnit = $body['unit'] ?? 'GB';
        if ($rawUnit === null || $rawUnit === '') {
            $rawUnit = 'GB';
        }
        $unit = is_string($rawUnit) ? strtoupper(trim($rawUnit)) : '';
        $factor = match ($unit) {
            'GB' => 1.0,
            'MB' => 1 / 1024,
            'KB' => 1 / 1048576,
            'B' => 1 / self::GB_DIVISOR,
            'TB' => 1024.0,
            default => throw new CloudApiException('主控流量单位不受支持', null, CloudApiMode::Legacy),
        };
        if (! is_array($body['data'] ?? null) || ! array_is_list($body['data'])) {
            throw new CloudApiException('主控流量单位或数据格式不正确', null, CloudApiMode::Legacy);
        }
        $list = [];
        foreach ($body['data'] as $item) {
            if (! is_array($item)) {
                throw new CloudApiException('主控流量采样不完整', null, CloudApiMode::Legacy);
            }
            $time = $item['time'] ?? null;
            if (is_string($time) && $this->validFlowTime($time)) {
                $timestamp = $time;
            } elseif (is_int($time) || is_float($time) || (is_string($time) && ctype_digit(trim($time)))) {
                $seconds = (int) $time;
                if (is_float($time) && (! is_finite($time) || $time <= 0) || $seconds <= 0) {
                    throw new CloudApiException('主控流量采样时间无效', null, CloudApiMode::Legacy);
                }
                if ($seconds >= 1_000_000_000_000) {
                    $seconds = intdiv($seconds, 1000);
                }
                $timestamp = date('Y-m-d H:i:s', $seconds);
            } else {
                throw new CloudApiException('主控流量采样时间无效', null, CloudApiMode::Legacy);
            }
            $in = $item['in'] ?? null;
            $out = $item['out'] ?? null;
            if (! is_numeric($in) || ! is_numeric($out) || ! is_finite((float) $in) || ! is_finite((float) $out)
                || min((float) $in, (float) $out) < 0) {
                throw new CloudApiException('主控流量采样不完整', null, CloudApiMode::Legacy);
            }
            $inBytes = round((float) $in * self::GB_DIVISOR * $factor);
            $outBytes = round((float) $out * self::GB_DIVISOR * $factor);
            if (! is_finite($inBytes) || ! is_finite($outBytes) || $inBytes < 0 || $outBytes < 0
                || $inBytes > PHP_INT_MAX || $outBytes > PHP_INT_MAX) {
                throw new CloudApiException('主控流量采样超出支持范围', null, CloudApiMode::Legacy);
            }
            $list[] = [
                'time' => $timestamp,
                'in' => (int) $inBytes,
                'out' => (int) $outBytes,
            ];
        }

        return ['list' => $list];
    }

    public function localProxyChart(int $hostId, array $query): array
    {
        [$metric, $columns] = match ($query['type'] ?? null) {
            'cpu' => ['cpu', [1 => 'value']],
            'memory' => ['memory', [2 => 'total', 3 => 'used']],
            'disk_io' => ['disk', [1 => 'read_bytes', 2 => 'write_bytes', 3 => 'read_iops', 4 => 'write_iops']],
            'bw' => ['network', [1 => 'in_bw', 2 => 'out_bw']],
            default => throw new CloudApiException('主控不支持该监控类型', null, CloudApiMode::Legacy),
        };
        $rows = $this->statisticsRows($hostId, $metric, [
            'st' => $this->millisecond($query['start_time']),
            'et' => $this->millisecond($query['end_time']),
        ], true);
        $list = [];
        foreach ($rows as $item) {
            $point = is_array($item) ? $this->localProxyChartPoint($item, $columns) : null;
            if ($point !== null) {
                $list[] = $point;
            }
        }

        return ['list' => $list];
    }

    private function statisticsRows(int $hostId, string $metric, array $query, bool $verify = false): array
    {
        $detail = $this->client->request('GET', '/clouds/'.$hostId);
        if ($verify) {
            $this->assertMetricResponse($detail, true);
            if (! in_array($detail['id'] ?? null, [$hostId, (string) $hostId], true)) {
                throw new CloudApiException('主控实例不匹配', null, CloudApiMode::Legacy);
            }
        }
        $nodeId = (int) ($detail['node_id'] ?? 0);
        $kvmid = $this->string($detail['kvmid'] ?? '');
        if ($nodeId <= 0 || $kvmid === '') {
            throw new CloudApiException('缺少实例监控所需的节点或虚机编号', null, CloudApiMode::Legacy);
        }
        $params = [
            'node_id' => $nodeId, 'kvm' => $kvmid,
            'type' => match ($metric) {
                'disk' => 'disk_io',
                'network' => 'net_adapter',
                default => 'kvm_info',
            },
            'st' => $this->string($query['st'] ?? $query['start'] ?? ''),
            'et' => $this->string($query['et'] ?? $query['end'] ?? ''),
        ];
        if ($metric === 'disk') {
            $params['dev_name'] = $this->string($query['dev_name'] ?? $query['select'] ?? 'vda');
        }
        if ($metric === 'network') {
            $params['kvm_ifname'] = $this->string($query['kvm_ifname'] ?? $kvmid.'.0');
        }
        $body = $this->client->request('GET', '/statistics', [], $params);
        if ($verify) {
            $this->assertMetricResponse($body);
            if (! array_is_list($body) && (! is_array($body['data'] ?? null) || ! array_is_list($body['data']))) {
                throw new CloudApiException('主控监控数据格式错误', null, CloudApiMode::Legacy);
            }
        }

        return array_is_list($body) ? $body : $this->rows($body);
    }

    private function localProxyChartPoint(array $item, array $columns): ?array
    {
        $time = $this->timestamp($item[0] ?? 0);
        if ($time <= 0) {
            return null;
        }
        foreach (array_keys($columns) as $index) {
            if (! is_numeric($item[$index] ?? null) || ! is_finite((float) $item[$index]) || $item[$index] < 0) {
                return null;
            }
        }
        $point = ['time' => $time];
        foreach ($columns as $index => $name) {
            $point[$name] = $this->float($item[$index]);
        }

        return $point;
    }

    public function statistics(int $hostId, string $type, array $query): array
    {
        $detail = $this->client->request('GET', '/clouds/'.$hostId);
        $nodeId = (int) ($detail['node_id'] ?? 0);
        $kvmid = $this->string($detail['kvmid'] ?? '');
        if ($nodeId <= 0 || $kvmid === '') {
            throw new CloudApiException('缺少实例监控所需的节点或虚机编号', null, CloudApiMode::Legacy);
        }

        // 行形状：cpu/memory 走 kvm_info，disk 走 disk_io，network 走 net_adapter（契约 §4.3）
        $metric = match (strtolower(trim($type))) {
            'disk' => 'disk',
            'network', 'net', 'flow' => 'network',
            'memory', 'mem' => 'memory',
            default => 'cpu',
        };

        $params = [
            'node_id' => $nodeId,
            'kvm' => $kvmid,
            'type' => match ($metric) {
                'disk' => 'disk_io',
                'network' => 'net_adapter',
                default => 'kvm_info',
            },
            'st' => $this->string($query['st'] ?? $query['start'] ?? ''),
            'et' => $this->string($query['et'] ?? $query['end'] ?? ''),
        ];

        if ($metric === 'disk') {
            $params['dev_name'] = $this->string($query['dev_name'] ?? $query['select'] ?? 'vda');
        }

        if ($metric === 'network') {
            $params['kvm_ifname'] = $this->string($query['kvm_ifname'] ?? $kvmid.'.0');
        }

        $body = $this->client->request('GET', '/statistics', [], $params);

        $points = [];
        // 旧主控同时支持无信封的二维数组和包含 data 的对象。
        $rows = array_is_list($body) ? $body : $this->rows($body);
        foreach ($rows as $item) {
            if (! is_array($item)
                || ! is_numeric($item[$metric === 'memory' ? 2 : 1] ?? null)
                || ($metric !== 'cpu' && ! is_numeric($item[$metric === 'memory' ? 3 : 2] ?? null))) {
                continue;
            }
            $points[] = $this->statisticsPoint($metric, $item);
        }

        return $points;
    }

    public function suspend(int $hostId): array
    {
        // 平台触发暂停时给 other；老接口只接受 traffic / due / other（契约 §3.5）
        $body = $this->client->request('POST', '/clouds/'.$hostId.'/suspend', ['type' => 'other']);

        if (! $this->isStrictSuccess($body)) {
            // 失败时回查状态：已经是 suspend，或正在执行 suspend 任务，都算达成目标
            $status = $this->client->request('GET', '/clouds/'.$hostId.'/status');
            $current = $this->string($status['status'] ?? '');
            $task = $this->string($status['task'] ?? '');

            if ($current !== 'suspend' && $task !== 'suspend') {
                $this->assertStrictSuccess($body, '暂停失败');
            }
        }

        return [
            'ok' => true,
            'message' => '暂停成功',
            'raw' => $body,
        ];
    }

    public function unsuspend(int $hostId): array
    {
        $body = $this->client->request('POST', '/clouds/'.$hostId.'/unsuspend');

        if (! $this->isStrictSuccess($body)) {
            // 回查详情：只要不再是 suspend 就算解除成功
            $detail = $this->client->request('GET', '/clouds/'.$hostId);
            if ($this->string($detail['status'] ?? '') === 'suspend') {
                $this->assertStrictSuccess($body, '解除暂停失败');
            }
        }

        return [
            'ok' => true,
            'message' => '解除暂停成功',
            'raw' => $body,
        ];
    }

    public function terminate(int $hostId): array
    {
        try {
            $body = $this->client->request('DELETE', '/clouds/'.$hostId);
        } catch (CloudApiException $exception) {
            // 已明确不存在的实例按幂等成功处理，通用路由 404 仍报错。
            if ($this->isConfirmedMissingInstance($exception)) {
                return [
                    'ok' => true,
                    'message' => '删除成功',
                    'raw' => [],
                ];
            }

            throw $exception;
        }

        if (! $this->isStrictSuccess($body)) {
            // 部分主控已回收实例但未返回 success，只读回查，避免重复下发删除。
            try {
                $deleted = ($this->hostDetail($hostId)['domainstatus'] ?? '') === 'deleted';
            } catch (CloudApiException $exception) {
                // 保留复查时的连接错误，供调用方只读核对回收结果。
                if ($exception->connectionFailed) {
                    throw $exception;
                }
                $deleted = $this->isConfirmedMissingInstance($exception);
            }

            if (! $deleted) {
                $this->assertStrictSuccess($body, '删除失败');
            }
        }

        return [
            'ok' => true,
            'message' => '删除成功',
            'raw' => $body,
        ];
    }

    private function isConfirmedMissingInstance(CloudApiException $exception): bool
    {
        return $exception->confirmsMissingInstance()
            || ($exception->httpCode() === 404 && strcasecmp(trim($exception->getMessage()), 'Host not found') === 0);
    }

    public function mirrorOs(): array
    {
        $images = [];

        foreach ($this->imageList() as $item) {
            $images[] = [
                'id' => (int) ($item['id'] ?? 0),
                'name' => $this->string($item['name'] ?? ''),
                'group' => $this->imageGroup($item),
                'status' => (int) ($item['status'] ?? 0),
            ];
        }

        return $images;
    }

    public function areas(): array
    {
        $body = $this->client->request('GET', '/areas', [], ['sort' => 'asc', 'list_type' => 'all']);

        $areas = [];
        foreach ($this->rows($body) as $item) {
            $areas[] = [
                'id' => (int) ($item['id'] ?? 0),
                'name' => $this->string($item['name'] ?? ''),
                'country_code' => $this->string($item['country_code'] ?? ''),
            ];
        }

        return $areas;
    }

    public function securityGroups(int $hostId): array
    {
        $query = ['list_type' => 'all'];

        // hostId > 0：只列该实例归属客户的安全组（一个面板账号下可能挂着多个客户）
        // hostId <= 0：平台要的是「这个面板上我能看到的安全组」，不带 user 过滤。
        // 平台的安全组页是按服务打开的，拿不到具体实例时传 0；早前这里直接按 0 去查
        // /clouds/0，必然 404，等于原生安全组列表永远读不出来。
        if ($hostId > 0) {
            $detail = $this->client->request('GET', '/clouds/'.$hostId);
            $userId = (int) ($detail['user_id'] ?? 0);

            // 没有归属用户就不查（避免把上游全部安全组拉回来）
            if ($userId <= 0) {
                return [];
            }

            $query['user'] = $userId;
        }

        return $this->rows($this->client->request('GET', '/security_groups', [], $query));
    }

    public function natRules(int $hostId): array
    {
        $body = $this->client->request('GET', '/clouds/'.$hostId.'/nat_acl', [], ['list_type' => 'all']);
        // 空规则必须由主控明确返回。错误响应或无数据的回执不能用来判断某条规则已删除。
        if (! empty($body['error'])
            || (isset($body['status']) && ! in_array($body['status'], ['success', 200, '200'], true))
            || (isset($body['code']) && ! in_array($body['code'], [200, '200'], true))
            || ! is_array($body['data'] ?? null) || ! array_is_list($body['data'])) {
            throw new CloudApiException($this->failureMessage($body, '读取 NAT 转发失败'), null, CloudApiMode::Legacy);
        }
        $this->assertControlReceipt($body, '主控未确认 NAT 列表有效', 200);
        $this->assertNatHost($body, $hostId);
        $hostIp = $this->string($body['nat_host_ip'] ?? '');

        $rules = [];
        foreach ($body['data'] as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            if ((! is_string($id) && ! is_int($id))
                || (int) $id < 1 || (string) (int) $id !== (string) $id) {
                throw new CloudApiException('主控返回的 NAT 规则编号无效', null, CloudApiMode::Legacy);
            }
            $this->assertNatHost($item, $hostId);
            if (isset($rules[$id])) {
                throw new CloudApiException('主控返回的 NAT 规则编号重复', null, CloudApiMode::Legacy);
            }
            // 老接口把 NAT 出口 IP 放在列表外层，逐条补进去便于前端直接展示
            $item['nat_host_ip'] = $hostIp;
            $rules[$id] = $item;
        }

        return array_values($rules);
    }

    /** 老主控通常只在请求路径指定实例。返回归属时须逐项一致，规则自身的 id 不能当作实例编号。 */
    private function assertNatHost(array $row, int $hostId): void
    {
        foreach (['hostid', 'host_id', 'cloud_id'] as $key) {
            if (array_key_exists($key, $row) && ! in_array($row[$key], [$hostId, (string) $hostId], true)) {
                throw new CloudApiException('主控返回的 NAT 规则与当前实例不一致', null, CloudApiMode::Legacy);
            }
        }
    }

    public function createNatRule(int $hostId, array $payload): array
    {
        $body = $this->writeNatRule($hostId, 'POST', '/clouds/'.$hostId.'/nat_acl', $payload, []);

        return [
            'ok' => true,
            'message' => '创建成功',
            'raw' => $body,
        ];
    }

    public function deleteNatRule(int $hostId, int $ruleId): array
    {
        // hostid 放 query（契约 §3.10）；魔方财务那边的空值 bug 与本实现无关
        $body = $this->writeNatRule($hostId, 'DELETE', '/nat_acl/'.$ruleId, [], ['hostid' => $hostId]);

        return [
            'ok' => true,
            'message' => '删除成功',
            'raw' => $body,
        ];
    }

    private function writeNatRule(int $hostId, string $method, string $path, array $data, array $query): array
    {
        try {
            $body = $this->client->request($method, $path, $data, $query);
        } catch (CloudApiException $exception) {
            if ($exception->httpCode() !== null && $exception->httpCode() < 500) {
                throw $exception;
            }
            throw new CloudApiException('端口转发结果未确认，请刷新列表核对', $exception->httpCode(), CloudApiMode::Legacy);
        }
        if (! empty($body['error'])
            || ! in_array($body['code'] ?? '', ['', 200, '200'], true)
            || ! in_array($body['status'] ?? null, ['success', 200, '200'], true)) {
            $fallback = $method === 'POST' ? '创建 NAT 转发失败' : '删除 NAT 转发失败';
            throw new CloudApiException($this->failureMessage($body, $fallback), null, CloudApiMode::Legacy, explicitRejection: true);
        }
        $this->assertControlReceipt($body, '端口转发结果未确认，请刷新列表核对', 200);
        $this->assertNatHost($body, $hostId);
        if (is_array($body['data'] ?? null)) {
            $this->assertNatHost($body['data'], $hostId);
        }

        return $body;
    }

    /* ------------------------------ 开通 / 流量包 ------------------------------ */

    public function provision(array $params): array
    {
        // 老接口开通必须带 `client`（上游客户 ID）：先确保客户存在，再组装报文
        $clientId = $this->ensureUpstreamClient($params);
        if (! empty($params['require_new_client']) && is_callable($params['client_ready_callback'] ?? null)) {
            ($params['client_ready_callback'])($clientId, $this->string($params['client_username'] ?? ''));
        }

        $body = $this->client->request('POST', '/clouds', $this->provisionPayload($params, $clientId));

        // 开通成功的唯一凭据就是上游回的新主机 ID（契约 §7 取回流程）。
        // 契约写 status=success + data.id，但实测该上游创建成功时是无信封的 {"id":N}（与 /user/check 同款），
        // 不认的话实例已在上游建好，本地却当成失败，重试还会重复下单。
        $id = $body['data']['id'] ?? $body['id'] ?? null;
        $hostId = is_int($id) || is_string($id) ? (int) $id : 0;
        $explicitRejectedStatus = array_key_exists('status', $body)
            && ! in_array($body['status'], ['success', 200, '200'], true);
        if (! empty($params['local_purchase']) && (! $this->consistentHost($body, $hostId) || $explicitRejectedStatus)) {
            // 本地代理直接使用下游订单开通，没有上游账单可核对；回包编号不唯一/不合法时禁止当作实例回执。
            throw new CloudApiException(
                '开通回执缺少可信的实例编号，请人工核对原订单',
                null,
                CloudApiMode::Legacy,
                explicitRejection: $explicitRejectedStatus,
            );
        }
        $status = $body['status'] ?? null;
        $code = $body['code'] ?? null;
        $statusText = $status === null || $status === '' ? '' : $this->string($status);
        $codeText = $code === null || $code === '' ? '' : $this->string($code);
        $nested = is_array($body['data'] ?? null) ? $body['data'] : [];
        $explicitFailure = ! empty($body['error']) || ! empty($body['second_verify'])
            || ! empty($nested['error']) || ! empty($nested['second_verify'])
            || $this->hasRejectedControlFlag($body) || $this->hasRejectedControlFlag($nested)
            || ($status !== null && $status !== '' && ! in_array($statusText, [self::STATUS_SUCCESS, (string) self::STATUS_OK], true))
            || ($code !== null && $code !== '' && $codeText !== (string) self::STATUS_OK);
        $accepted = ! $explicitFailure && (
            $this->isStrictSuccess($body)
            || (int) ($status ?? 0) === self::STATUS_OK
            || $codeText === (string) self::STATUS_OK
            || ($statusText === '' && $codeText === '' && $hostId > 0)
        );

        if (! $accepted) {
            // 原始响应可能含密码/token 等敏感字段，只写脱敏摘要日志，不拼进用户可见消息。
            $this->logReceiptDigest('魔方云开通回执未通过校验', $body);
            throw new CloudApiException(
                $this->failureMessage($body, '开通失败：上游未返回成功标志'),
                null,
                CloudApiMode::Legacy,
                explicitRejection: $explicitFailure,
            );
        }

        if ($hostId <= 0) {
            $this->logReceiptDigest('魔方云开通回执缺少实例编号', $body);
            throw new CloudApiException(
                '开通失败：上游未返回云主机 ID',
                null,
                CloudApiMode::Legacy
            );
        }

        return [
            'ok' => true,
            'host_id' => $hostId,
            'message' => '开通成功',
            'raw' => $body,
        ];
    }

    public function buyFlowPacket(int $hostId, int $trafficGb): array
    {
        if ($trafficGb <= 0) {
            throw new CloudApiException('购买流量包失败：流量必须是正整数（GB）', null, CloudApiMode::Legacy);
        }

        // 老接口的「流量包」= 给实例加临时流量，单位 GB、整数增量（契约 §3.11）
        $body = $this->client->request('PUT', '/clouds/'.$hostId.'/temp_traffic', ['traffic' => $trafficGb]);
        $this->assertStrictSuccess($body, '流量包附加失败');

        return [
            'ok' => true,
            'message' => '流量包已附加到实例',
            'raw' => $body,
        ];
    }

    /* ------------------------------ 快照 / 备份 ------------------------------ */

    /** {@inheritDoc} */
    public function snapshots(int $hostId): array
    {
        $body = $this->client->request('GET', '/clouds/'.$hostId.'/snapshots', [], [
            'page' => 1,
            'per_page' => 9999,
        ]);

        // 列表只认严格 success（契约 §5.2 第一条），失败当空列表而不抛，避免整页报错
        if (! $this->isStrictSuccess($body)) {
            return [];
        }

        return $this->snapshotRows($body);
    }

    /** {@inheritDoc} */
    public function createSnapshot(int $hostId, array $params): array
    {
        $name = $this->string($params['name'] ?? '');
        if ($name === '') {
            throw new CloudApiException('创建快照失败：缺少快照名称', null, CloudApiMode::Legacy);
        }

        $type = strtolower($this->string($params['type'] ?? '')) ?: 'snap';
        if (! in_array($type, ['snap', 'backup'], true)) {
            throw new CloudApiException('创建快照失败：类型只支持 snap 或 backup', null, CloudApiMode::Legacy);
        }

        $diskId = (int) ($params['disk_id'] ?? 0);
        if ($diskId > 0) {
            // 调用方指定了磁盘：上游 `POST /disks/{id}/snapshots` 只看磁盘 ID，
            // 不校验它属于哪台实例，必须先确认它在本实例的磁盘里
            if (! in_array($diskId, $this->hostDiskIds($hostId), true)) {
                throw new CloudApiException('磁盘不属于该实例', null, CloudApiMode::Legacy);
            }
        } else {
            // 没指定磁盘就落到系统盘（契约 §3.8 的 `disks/{diskId}/snapshots` 是磁盘维度）
            $diskId = $this->systemDiskId($hostId);
        }

        if ($diskId <= 0) {
            throw new CloudApiException('创建快照失败：找不到系统盘，无法创建', null, CloudApiMode::Legacy);
        }

        $body = $this->client->request('POST', '/disks/'.$diskId.'/snapshots', [
            'type' => $type,
            'name' => $name,
        ]);
        $this->assertLooseSuccess($body, $type === 'backup' ? '创建备份失败' : '创建快照失败');

        return [
            'ok' => true,
            'message' => ($type === 'backup' ? '备份' : '快照').'任务已发起，请稍后查看',
            // 上游不一定回 ID：给不出就是 0，不伪造
            'snapshot_id' => (int) ($body['data']['id'] ?? $body['data']['snapshot_id'] ?? $body['id'] ?? 0),
            'raw' => $body,
        ];
    }

    /** {@inheritDoc} */
    public function deleteSnapshot(int $hostId, int $snapshotId): array
    {
        $this->assertOwnedSnapshot($hostId, $snapshotId);

        $body = $this->client->request('DELETE', '/snapshots/'.$snapshotId);
        $this->assertLooseSuccess($body, '删除快照失败');

        return [
            'ok' => true,
            'message' => '删除成功',
            'raw' => $body,
        ];
    }

    /** {@inheritDoc} */
    public function restoreSnapshot(int $hostId, int $snapshotId): array
    {
        $this->assertOwnedSnapshot($hostId, $snapshotId);

        // hostid 放 query：上游靠它校验快照归属（契约 §3.8）
        $body = $this->client->request('POST', '/snapshots/'.$snapshotId.'/restore', [], ['hostid' => $hostId]);
        $this->assertLooseSuccess($body, '回滚实例失败');

        return [
            'ok' => true,
            'message' => '回滚任务已发起，请稍后查看',
            'raw' => $body,
        ];
    }

    /* ------------------------------ ISO / 启动项 ------------------------------ */

    /** {@inheritDoc} */
    public function isoImages(int $hostId): array
    {
        $detail = $this->client->request('GET', '/clouds/'.$hostId);
        $nodeId = (int) ($detail['node_id'] ?? 0);

        if ($nodeId <= 0) {
            return [];
        }

        $body = $this->client->request('GET', '/node_isos', [], ['id' => $nodeId, 'type' => 'node']);

        return $this->isoRows($body);
    }

    /** {@inheritDoc} */
    public function mountIso(int $hostId, string $isoId): array
    {
        $isoId = $this->string($isoId);
        if ($isoId === '') {
            throw new CloudApiException('挂载 ISO 失败：缺少镜像 ID', null, CloudApiMode::Legacy);
        }

        $body = $this->client->request('POST', '/clouds/'.$hostId.'/iso', ['iso' => $isoId]);
        $this->assertLooseSuccess($body, '挂载 ISO 失败，请关机后重试');

        return [
            'ok' => true,
            'message' => 'ISO 挂载成功',
            'raw' => $body,
        ];
    }

    /** {@inheritDoc} */
    public function unmountIso(int $hostId): array
    {
        // 卸载要带「当前挂载的 ISO」；详情里没有就不带该字段，直接发卸载
        $detail = $this->client->request('GET', '/clouds/'.$hostId);
        $iso = $this->string($detail['iso'] ?? '');

        $body = $this->client->request('DELETE', '/clouds/'.$hostId.'/iso', $iso === '' ? [] : ['iso' => $iso]);
        $this->assertLooseSuccess($body, '卸载 ISO 失败');

        return [
            'ok' => true,
            'message' => 'ISO 卸载成功',
            'raw' => $body,
        ];
    }

    /** {@inheritDoc} */
    public function setBootOrder(int $hostId, string $order): array
    {
        $order = $this->string($order);
        if ($order === '') {
            throw new CloudApiException('设置启动项失败：缺少启动项参数', null, CloudApiMode::Legacy);
        }

        // disk / cdrom 是上游自己的枚举，原样透传
        $body = $this->client->request('PUT', '/clouds/'.$hostId, ['bootorder' => $order]);
        $this->assertLooseSuccess($body, '设置启动项失败');

        return [
            'ok' => true,
            'message' => '启动项已设置为 '.$order,
            'raw' => $body,
        ];
    }

    /* ------------------------------ 安全组写 ------------------------------ */

    /** {@inheritDoc} */
    public function securityRules(int $hostId, int $groupId): array
    {
        $this->assertOwnedSecurityGroup($hostId, $groupId);

        $body = $this->client->request('GET', '/security_groups/'.$groupId.'/rules', [], ['per_page' => 9999]);

        return $this->securityRuleRows($body);
    }

    /** {@inheritDoc} */
    public function createSecurityGroup(int $hostId, array $params): array
    {
        $name = $this->string($params['name'] ?? '');
        if ($name === '') {
            throw new CloudApiException('新建安全组失败：缺少安全组名称', null, CloudApiMode::Legacy);
        }

        $host = $this->hostOwnership($hostId);

        $body = $this->client->request('POST', '/security_groups', [
            'uid' => $host['user_id'],
            'name' => $name,
            'description' => $this->string($params['description'] ?? ''),
            'type' => $host['type'] === '' ? 'host' : $host['type'],
        ]);
        $this->assertLooseSuccess($body, '新建安全组失败');

        return [
            'ok' => true,
            'message' => '创建成功',
            'group_id' => (int) ($body['data']['id'] ?? $body['id'] ?? 0),
            'raw' => $body,
        ];
    }

    /** {@inheritDoc} */
    public function deleteSecurityGroup(int $hostId, int $groupId): array
    {
        $this->assertOwnedSecurityGroup($hostId, $groupId);

        $body = $this->client->request('DELETE', '/security_groups/'.$groupId);
        $this->assertLooseSuccess($body, '删除安全组失败');

        return [
            'ok' => true,
            'message' => '删除成功',
            'raw' => $body,
        ];
    }

    /** {@inheritDoc} */
    public function createSecurityRule(int $hostId, int $groupId, array $params): array
    {
        $this->assertOwnedSecurityGroup($hostId, $groupId);

        // 方向与协议是上游硬要求，缺了直接给可读提示；平台报文里不会带 action
        $payload = [];
        foreach (['direction', 'protocol'] as $key) {
            $value = $this->string($params[$key] ?? '');
            if ($value === '') {
                throw new CloudApiException('新建安全组规则失败：缺少 '.$key, null, CloudApiMode::Legacy);
            }

            $payload[$key] = $value;
        }

        // action 缺省补 accept：上游要求显式动作，但平台侧提交只有
        // id/direction/protocol/port/ip/description 六个键，永远不带 action
        $action = $this->string($params['action'] ?? '');
        $payload['action'] = $action === '' ? 'accept' : $action;

        // 其余字段「没给就不提交」，避免把上游已有值覆盖成空
        foreach (['port', 'ip', 'description', 'start_port', 'end_port', 'start_ip', 'end_ip'] as $key) {
            $value = $this->string($params[$key] ?? '');
            if ($value !== '') {
                $payload[$key] = $value;
            }
        }

        $priority = (int) ($params['priority'] ?? 0);
        if ($priority > 0) {
            $payload['priority'] = $priority;
        }

        $body = $this->client->request('POST', '/security_groups/'.$groupId.'/rules', $payload);
        $this->assertLooseSuccess($body, '新建安全组规则失败');

        return [
            'ok' => true,
            'message' => '创建成功',
            'rule_id' => (int) ($body['data']['id'] ?? $body['id'] ?? 0),
            'raw' => $body,
        ];
    }

    /** {@inheritDoc} */
    public function deleteSecurityRule(int $hostId, int $groupId, int $ruleId): array
    {
        $this->assertOwnedSecurityGroup($hostId, $groupId);

        // 规则必须真在这条组里：上游的删除端点只看规则 ID，不校验组
        $rules = $this->client->request('GET', '/security_groups/'.$groupId.'/rules', [], ['per_page' => 9999]);
        $ruleIds = array_map(
            static fn (array $item): int => (int) ($item['id'] ?? 0),
            $this->rows($rules)
        );

        if (! in_array($ruleId, $ruleIds, true)) {
            throw new CloudApiException('安全组规则不属于该安全组', null, CloudApiMode::Legacy);
        }

        $body = $this->client->request('DELETE', '/security_group_rules/'.$ruleId);
        $this->assertLooseSuccess($body, '删除安全组规则失败');

        return [
            'ok' => true,
            'message' => '删除成功',
            'raw' => $body,
        ];
    }

    /** {@inheritDoc} */
    public function applySecurityGroup(int $hostId, int $groupId): array
    {
        $this->assertOwnedSecurityGroup($hostId, $groupId);

        $body = $this->client->request('POST', '/security_groups/'.$groupId.'/links', [
            'cloud' => $hostId,
            'type' => 1,
        ]);
        $this->assertLooseSuccess($body, '应用安全组失败');

        return [
            'ok' => true,
            'message' => '应用成功',
            'raw' => $body,
        ];
    }

    /* -------------------------------- 改配 -------------------------------- */

    /** {@inheritDoc} */
    public function changeConfig(int $hostId, array $params): array
    {
        $applied = [];
        $raw = [];

        // 1) 主机属性与带宽共用一份报文，连发 `PUT /clouds/{id}` 与 `PUT /clouds/{id}/bw`（契约 §3.6）
        $main = $this->onlySpecified([
            'cpu' => $params['cpu'] ?? null,
            'memory' => $params['memory'] ?? null,
            'traffic_quota' => $params['flow'] ?? null,
            'snap_num' => $params['snap_num'] ?? null,
            'backup_num' => $params['backup_num'] ?? null,
            'in_bw' => $params['in_bw'] ?? null,
            'out_bw' => $params['out_bw'] ?? null,
        ]);

        if ($main !== []) {
            $raw = $this->client->request('PUT', '/clouds/'.$hostId, $main);
            $this->assertLooseSuccess($raw, '改配失败（主机属性）');

            $raw = $this->client->request('PUT', '/clouds/'.$hostId.'/bw', $main);
            $this->assertLooseSuccess($raw, '改配失败（带宽）');

            foreach (['cpu', 'memory', 'flow', 'snap_num', 'backup_num', 'in_bw', 'out_bw'] as $key) {
                if ($this->isSpecified($params[$key] ?? null)) {
                    $applied[] = $key;
                }
            }
        }

        // 2) 附加 IPv4 数量 / 地址组
        $ip = $this->onlySpecified([
            'num' => $params['ip_num'] ?? null,
            'ip_group' => $params['ip_group'] ?? null,
        ]);

        if ($ip !== []) {
            $raw = $this->client->request('PUT', '/clouds/'.$hostId.'/ip', $ip);
            $this->assertLooseSuccess($raw, '改配失败（IP 数量）');

            foreach (['ip_num', 'ip_group'] as $key) {
                if ($this->isSpecified($params[$key] ?? null)) {
                    $applied[] = $key;
                }
            }
        }

        // 3) 附加 IPv6 数量
        if ($this->isSpecified($params['ipv6_num'] ?? null)) {
            $raw = $this->client->request('PUT', '/clouds/'.$hostId.'/ipv6', ['num' => (int) $params['ipv6_num']]);
            $this->assertLooseSuccess($raw, '改配失败（IPv6 数量）');
            $applied[] = 'ipv6_num';
        }

        // 4) 数据盘：有盘就扩容，没有就新建（契约 §3.7）
        if ((int) ($params['disk_size'] ?? 0) > 0) {
            $raw = $this->resizeOrCreateDataDisk($hostId, (int) ($params['disk_id'] ?? 0), (int) $params['disk_size']);
            $applied[] = 'disk_size';
        }

        if ($applied === []) {
            throw new CloudApiException('改配失败：没有可提交的变更项', null, CloudApiMode::Legacy);
        }

        return [
            'ok' => true,
            'message' => '改配已提交',
            'applied' => $applied,
            'raw' => $raw,
        ];
    }

    /* ------------------------------- 内部辅助 ------------------------------- */

    /**
     * 确保实例归属的上游客户存在，返回其 `client`（上游用户 ID）。
     *
     * 取 ID 的顺序：
     * 1. `config_options.client` / `client_id` 已给出 → 直接用（平台侧已经建过客户）；
     * 2. `client_username` 查上游已存在 → 复用 `data.id`；
     * 3. 不存在则 `POST /user` 建档，再回查一次拿 ID（契约 §3.3：建档接口不回 ID，
     *    魔方财务也是「建档 → `/user/check` 取 id」两步）；
     * 4. `client_username` 为空且配置项也没有 → 抛异常，绝不盲发。
     *
     * `rid`（资源包）只有代理商账号（`account_type=agent`）的建档才需要，取不到就跳过。
     *
     * @param  array<string, mixed>  $params
     */
    private function ensureUpstreamClient(array $params): int
    {
        $config = is_array($params['config_options'] ?? null) ? $params['config_options'] : [];
        $isolated = ! empty($params['require_new_client']);

        $explicit = (int) ($config['client'] ?? $config['client_id'] ?? 0);
        if ($explicit > 0) {
            if ($isolated) {
                throw new CloudApiException('独立 VPC 订单禁止指定主控客户', null, CloudApiMode::Legacy);
            }

            return $explicit;
        }

        $username = $this->string($params['client_username'] ?? '');
        if ($username === '') {
            throw new CloudApiException(
                '无法确定实例归属的上游客户：缺少 client_username，配置项里也没有 client',
                null,
                CloudApiMode::Legacy
            );
        }
        if ($isolated && preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $username) !== 1) {
            throw new CloudApiException('独立 VPC 客户名无效', null, CloudApiMode::Legacy);
        }
        $savedId = (int) ($params['isolated_client_id'] ?? 0);
        if ($isolated && $savedId > 0) {
            $verified = $this->findUpstreamClientId($username, true);
            if ($verified !== $savedId) {
                throw new CloudApiException('原订单独立客户归属不一致，禁止复用', null, CloudApiMode::Legacy);
            }

            return $savedId;
        }

        $existing = $this->findUpstreamClientId($username, $isolated);
        if ($existing > 0) {
            if ($isolated) {
                throw new CloudApiException('独立 VPC 客户已存在，请核对原订单，禁止复用', null, CloudApiMode::Legacy);
            }

            return $existing;
        }

        // email / real_name 平台入参里没有，留空由上游接受，不编造
        $payload = [
            'username' => $username,
            'email' => '',
            'status' => 1,
            'real_name' => '',
            'password' => bin2hex(random_bytes(6)),
        ];

        if ($this->client->credentials()->agentAccount) {
            $rid = (int) ($config['rid'] ?? $config['resource_package'] ?? 0);
            if ($rid > 0) {
                $payload['rid'] = $rid;
            }
        }

        $profile = $this->client->request('POST', '/user', $payload);

        $created = $this->findUpstreamClientId($username, $isolated);
        if ($isolated) {
            $profileId = $profile['data']['id'] ?? $profile['id'] ?? $created;
            if (! in_array($profile['status'] ?? 200, [200, '200', 'success'], true)
                || ! empty($profile['error']) || ! empty($profile['second_verify'])
                || (is_int($profileId) || is_string($profileId)) && (int) $profileId !== $created
                || $created <= 0) {
                throw new CloudApiException('无法确认独立 VPC 客户归属', null, CloudApiMode::Legacy);
            }
        }
        if ($created <= 0) {
            throw new CloudApiException(
                '上游客户建档后仍查不到 ID（username='.$username.'）',
                null,
                CloudApiMode::Legacy
            );
        }

        return $created;
    }

    /**
     * 按用户名查上游客户 ID；查不到返回 0。
     *
     * 契约（`DcimCloud.php:2596`）用的是 `POST /user/check` 表单；同款接口在部分版本上只接受
     * GET query，所以仅对 404/405 回退一次 GET，其它错误照抛，不做无差别重试。
     */
    private function findUpstreamClientId(string $username, bool $strict = false): int
    {
        try {
            $body = $this->client->request('POST', '/user/check', ['username' => $username]);
        } catch (CloudApiException $exception) {
            if (! in_array($exception->httpCode(), [404, 405], true)) {
                throw $exception;
            }

            $body = $this->client->request('GET', '/user/check', [], ['username' => $username]);
        }

        // 契约写的是 data.id，但实测部分版本直接返回顶层 {"id":253}（查不到为 {"id":0}）。
        // 只认 data.id 会把「已存在」误判成「不存在」，转头重复建档并被上游以「用户名已存在」拒绝。
        $id = $body['data']['id'] ?? $body['id'] ?? null;
        if ($strict && ((! is_int($id) && ! is_string($id)) || (string) (int) $id !== (string) $id
            || (int) $id < 0 || ! empty($body['error']) || ! empty($body['second_verify'])
            || ! in_array($body['status'] ?? 200, [200, '200', 'success'], true))) {
            throw new CloudApiException('独立 VPC 客户查询结果不明确', null, CloudApiMode::Legacy);
        }

        return (int) $id;
    }

    /**
     * 按契约 §7 组装 `POST /clouds` 表单。
     *
     * 入参键是固定的（见 `CloudOperations::provision()` 的 docblock），这里只做两件事：
     * 1. 平台键 → 上游字段名：`os_id`→`os`、`disk`→`system_disk_size`、`bandwidth`→`in_bw`/`out_bw`、
     *    `flow`→`traffic_quota`、`password`→`rootpass`、`area_id`→`area`；
     * 2. 「值为 null / '' / 0 视为未指定」，未指定的键一个都不提交，剩下的交给上游默认值。
     *
     * §7 里平台没有对应入参的字段（`node`、`node_group`、`ip_group`、`network_type`、
     * `nat_acl_limit`、`snap_num`、`backup_num`、I/O 限速、`vpc` 等）只从 `config_options` 原样取，
     * 取不到就不发——契约里没有的字段绝不拼。
     *
     * `client`（上游客户 ID）不在这里推导：由 {@see ensureUpstreamClient()} 先算好再传进来，
     * 因为它是必填项，不能像可选字段那样「没有就不发」。
     *
     * @param  array<string, mixed>  $params
     * @param  int  $clientId  已确保存在的上游客户 ID
     * @return array<string, mixed>
     */
    private function provisionPayload(array $params, int $clientId): array
    {
        $config = is_array($params['config_options'] ?? null) ? $params['config_options'] : [];

        // 平台入参 → 契约 §7 字段名（bandwidth 同时写进/出带宽，与魔方财务开通同款）
        $payload = [
            'client' => $clientId,
            'hostname' => $this->string($params['hostname'] ?? ''),
            'rootpass' => $this->string($params['password'] ?? ''),
            'os' => $this->resolveImageId($params),
            'area' => $this->string($params['area_id'] ?? ''),
            'cpu' => (int) ($params['cpu'] ?? 0),
            'memory' => (int) ($params['memory'] ?? 0),
            'system_disk_size' => (int) ($params['disk'] ?? 0),
            'in_bw' => (int) ($params['bandwidth'] ?? 0),
            'out_bw' => (int) ($params['bandwidth'] ?? 0),
            'traffic_quota' => (int) ($params['flow'] ?? 0),
            'ip_num' => (int) ($params['ip_num'] ?? 0),
            'ipv6_num' => (int) ($params['ipv6_num'] ?? 0),
        ];

        foreach ([
            'node' => 'string', 'node_group' => 'string',
            'ip_group' => 'string', 'node_priority' => 'string', 'network_type' => 'string',
            'type' => 'string', 'nat_acl_limit' => 'int', 'nat_web_limit' => 'int',
            'snap_num' => 'int', 'backup_num' => 'int', 'gpu_num' => 'int',
            'advanced_cpu' => 'int', 'advanced_bw' => 'int', 'link_clone' => 'int',
            'cpu_limit' => 'int', 'cpu_model' => 'int', 'bind_mac' => 'int',
            'store' => 'int', 'port' => 'string', 'reset_flow_day' => 'int',
            'rid' => 'int', 'niccard' => 'int', 'vpc_name' => 'string',
        ] as $key => $kind) {
            if (! array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];
            if ($value === null || $value === '' || $value === 0) {
                continue;
            }

            if ($kind === 'int') {
                if (! is_numeric($value)) {
                    continue;
                }
                $payload[$key] = (int) $value;

                continue;
            }

            $payload[$key] = $this->string($value);
        }

        // 网卡型号只接受 1/2/3（契约 §7），其它值不发
        if (isset($payload['niccard']) && ! in_array((int) $payload['niccard'], [1, 2, 3], true)) {
            unset($payload['niccard']);
        }

        // 数据盘：契约形状（`[{size,store}]`）可原样给，否则用 data_disk_size 数值
        if (is_array($config['other_data_disk'] ?? null)) {
            $payload['other_data_disk'] = $config['other_data_disk'];
        } elseif ((int) ($config['data_disk_size'] ?? 0) > 0) {
            $payload['other_data_disk'] = [['size' => (int) $config['data_disk_size']]];
        }

        // 磁盘 IO 限速：四段逗号串（契约 §7）
        $this->applyDiskIoLimits($payload, 'system', $this->string($config['system_disk_io_limit'] ?? ''));
        $this->applyDiskIoLimits($payload, 'data', $this->string($config['data_disk_io_limit'] ?? ''));

        // 流量计费方向：显式 traffic_type 优先，其次 flow_way（in/out/all）
        if (isset($config['traffic_type']) && is_numeric($config['traffic_type'])) {
            $payload['traffic_type'] = (int) $config['traffic_type'];
        } elseif (isset($config['flow_way'])) {
            $payload['traffic_type'] = $this->trafficType($config['flow_way']);
        }

        // VPC：已经指定 vpc / vpc_name 就不查；否则挑一个挂载最少的网络（契约 §7）
        $networkType = $this->string($payload['network_type'] ?? '');
        $hasVpc = isset($config['vpc']) && $config['vpc'] !== '';
        if ($networkType === 'vpc' && ! empty($params['require_new_client'])
            && ($payload['nat_acl_limit'] ?? 0) > 0) {
            // 固定 NAT 的独立客户由主控自动规划网络，不提交本站 vpc_name，也不查可复用网络。
            unset($payload['vpc_name']);
        } elseif ($networkType === 'vpc' && ! $hasVpc && ! isset($payload['vpc_name']) && isset($payload['client'])) {
            $payload += $this->resolveVpc((int) $payload['client'], $payload);
        } elseif ($hasVpc) {
            $payload['vpc'] = $config['vpc'];
        }

        // 统一剔除「未指定」项：null / 空串 / 0 / 空数组都不提交
        return array_filter(
            $payload,
            static fn (mixed $value): bool => ! ($value === null || $value === '' || $value === 0 || $value === [])
        );
    }

    /**
     * `system_disk_io_limit` / `data_disk_io_limit` 是「读字节,写字节,读IOPS,写IOPS」四段逗号串
     * （契约 §7）。任一段为 0/空都按 0（不限）发送。
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyDiskIoLimits(array &$payload, string $scope, string $value): void
    {
        if (trim($value) === '') {
            return;
        }

        $parts = array_map(static fn (string $part): int => max((int) trim($part), 0), explode(',', $value));

        $payload[$scope.'_read_bytes_sec'] = $parts[0] ?? 0;
        $payload[$scope.'_write_bytes_sec'] = $parts[1] ?? 0;
        $payload[$scope.'_read_iops_sec'] = $parts[2] ?? 0;
        $payload[$scope.'_write_iops_sec'] = $parts[3] ?? 0;
    }

    /**
     * VPC 网络选择（契约 §7）：挑「挂载实例最少且 ≤250」的 VPC；都没有就让上游新建。
     *
     * @param  array<string, mixed>  $payload
     * @return array{vpc?: mixed, vpc_name?: string}
     */
    private function resolveVpc(int $client, array $payload): array
    {
        $query = ['user' => $client, 'sort' => 'desc', 'per_page' => 40, 'page' => 1];

        if ($this->string($payload['node'] ?? '') !== '') {
            $query['node'] = $payload['node'];
        } elseif ($this->string($payload['node_group'] ?? '') !== '') {
            $query['node_group'] = $payload['node_group'];
        } else {
            $query['area'] = $payload['area'] ?? '';
        }

        $body = $this->client->request('GET', '/vpc_networks', [], $query);

        $candidates = [];
        foreach ($this->rows($body) as $item) {
            $hosts = is_array($item['host'] ?? null) ? count($item['host']) : 0;
            if ($hosts <= 250) {
                $candidates[] = ['id' => $item['id'] ?? 0, 'hosts' => $hosts];
            }
        }

        if ($candidates === []) {
            return ['vpc_name' => 'VPC-'.bin2hex(random_bytes(4))];
        }

        usort($candidates, static fn (array $a, array $b): int => $a['hosts'] <=> $b['hosts']);

        return ['vpc' => $candidates[0]['id']];
    }

    /**
     * `flow_way` → 上游 `traffic_type`：in=1、out=2、all=3（契约 §7）。
     */
    private function trafficType(mixed $flowWay): int
    {
        return match ($this->string($flowWay)) {
            'in' => 1,
            'out' => 2,
            default => 3,
        };
    }

    /**
     * 开通用的上游镜像 ID。
     *
     * 入参带 `os_name`（适配器按商品配置项算出）时，按名称在上游可用镜像里换出真实 ID——
     * 迁移来的商品里系统选项的值是旧系统行号，不是上游镜像 ID。找不到就地报错，绝不拿行号盲发。
     * 没有 `os_name`（调用方直接给的就是上游镜像 ID）时原样透传。
     *
     * @param  array<string, mixed>  $params
     */
    private function resolveImageId(array $params): string
    {
        $osId = $this->string($params['os_id'] ?? '');
        $name = $this->string($params['os_name'] ?? '');
        if ($name === '') {
            return $osId;
        }

        $images = $this->imageList();

        // 迁移商品里 os_id 常是旧系统行号，但旧主控自建商品的 os_id 本来就是上游镜像 ID。
        // 标签与镜像名不一致很正常：只要 os_id 在上游镜像 ID 集合里就直接使用，不按名称重解析。
        if ($osId !== '') {
            foreach ($images as $item) {
                if ($this->string($item['id'] ?? '') === $osId) {
                    return $osId;
                }
            }
        }

        // os_id 不在集合里才按名称解析；仍找不到就地报错，绝不拿行号盲发。
        foreach ($images as $item) {
            // status=1 为可用；缺少该字段的版本按可用处理
            $available = ! array_key_exists('status', $item) || (int) $item['status'] === 1;

            if ($available && strcasecmp($this->string($item['name'] ?? ''), $name) === 0 && (int) ($item['id'] ?? 0) > 0) {
                return (string) (int) $item['id'];
            }
        }

        throw new CloudApiException(
            '开通失败：上游没有可用的镜像「'.$name.'」，请核对商品的系统选项与上游镜像是否对应',
            null,
            CloudApiMode::Legacy
        );
    }

    /**
     * `GET /image` 的镜像列表（列表在 `data` 里）。
     *
     * @return array<int, array<string, mixed>>
     */
    private function imageList(): array
    {
        $body = $this->client->request('GET', '/image', [], [
            'per_page' => 9999,
            'sort' => 'asc',
        ]);

        return $this->rows($body);
    }

    /**
     * 列表类响应的数据数组；`data` 不是数组时按空列表处理。
     *
     * @param  array<string, mixed>  $body
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $body): array
    {
        $rows = $body['data'] ?? [];

        if (! is_array($rows)) {
            return [];
        }

        $normalized = [];
        foreach ($rows as $item) {
            if (is_array($item)) {
                $normalized[] = $item;
            }
        }

        return $normalized;
    }

    /**
     * @param  mixed  $raw  上游 `disk` 数组
     * @return array<int, array{id:int, size:float, type:string}>
     */
    private function disks(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $disks = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }

            $disks[] = [
                'id' => (int) ($item['id'] ?? 0),
                'size' => round($this->float($item['size'] ?? 0), 2),
                'type' => $this->string($item['type'] ?? '') === 'data' ? 'data' : 'system',
            ];
        }

        return $disks;
    }

    /**
     * 附加 IP：`ip[].ipaddress`（`client_show_ip_remark=1` 时附 remark）+ `ipv6[].ipv6`，
     * 排除主 IP 并去重（契约 §4.1）。
     *
     * @param  array<string, mixed>  $body
     * @return array<int, string>
     */
    private function assignedIps(array $body): array
    {
        $mainIp = $this->string($body['mainip'] ?? '');
        $showRemark = (int) ($body['client_show_ip_remark'] ?? 0) === 1;

        $ips = [];
        foreach ((array) ($body['ip'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $address = $this->string($item['ipaddress'] ?? '');
            if ($address === '') {
                continue;
            }

            $remark = $this->string($item['remark'] ?? '');
            if ($showRemark && $remark !== '') {
                // 与魔方财务同款：备注里的半角逗号换成全角，避免和 IP 列表分隔符混淆
                $address .= '('.str_replace(',', '，', $remark).')';
            }

            $ips[] = $address;
        }

        foreach ((array) ($body['ipv6'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $address = $this->string($item['ipv6'] ?? '');
            if ($address !== '') {
                $ips[] = $address;
            }
        }

        $ips = array_values(array_unique(array_filter(
            $ips,
            static fn (string $value): bool => $value !== '' && $value !== $mainIp
        )));

        return $ips;
    }

    /**
     * 镜像分组名：`group.name` 优先，退回 `group_name`。
     *
     * @param  array<string, mixed>  $item
     */
    private function imageGroup(array $item): string
    {
        $group = is_array($item['group'] ?? null) ? $item['group'] : [];

        $name = $this->string($group['name'] ?? '');
        if ($name !== '') {
            return $name;
        }

        return $this->string($item['group_name'] ?? '');
    }

    /**
     * 老接口状态 → 平台状态串（契约 §5.1；两处状态字段共用同一张表）。
     *
     * `cold_migrate`/`hot_migrate` 归为 `task`：平台只关心「正在忙，别下指令」。
     */
    private function mapStatus(mixed $status): string
    {
        return match (strtolower($this->string($status))) {
            'on' => 'on',
            'off' => 'off',
            'suspend' => 'suspend',
            'wait_reboot' => 'wait_reboot',
            'task', 'cold_migrate', 'hot_migrate' => 'task',
            'paused' => 'paused',
            default => 'unknown',
        };
    }

    /**
     * 救援类型：`linux`→1、`windows`→2；支持 `linux:TempPass` 显式指定临时密码。
     *
     * @return array{0: int, 1: string}
     */
    private function rescueTarget(string $system): array
    {
        $pass = '';
        if (str_contains($system, ':')) {
            [$system, $pass] = explode(':', $system, 2);
            $pass = trim($pass);
        }

        $type = match (strtolower(trim($system))) {
            'windows', 'win', '2' => 2,
            'linux', 'lin', '1' => 1,
            default => throw new CloudApiException(
                '不支持的救援系统类型：'.$system.'（仅支持 linux / windows / exit）',
                null,
                CloudApiMode::Legacy
            ),
        };

        if ($pass === '') {
            // 老接口 temp_pass 必填，平台侧没有该入参，这里生成一个并随返回一起给出
            $pass = 'Rc'.bin2hex(random_bytes(5));
        }

        return [$type, $pass];
    }

    /**
     * 任务名 → 任务类型（0 重装 / 1 救援 / 2 改密 / 3 硬件采集，未知按 0）。
     *
     * 老接口只给任务名，没有类型字段，只能靠关键词猜；猜不到时给 0 而不是 3，
     * 避免把「不认识的任务」误报成硬件采集。
     */
    private function taskType(string $task): int
    {
        $task = strtolower($task);

        if ($task === '') {
            return 0;
        }

        if (str_contains($task, 'reinstall') || str_contains($task, 'rebuid') || str_contains($task, 'rebuild')) {
            return 0;
        }

        if (str_contains($task, 'rescue')) {
            return 1;
        }

        if (str_contains($task, 'password') || str_contains($task, 'passwd')) {
            return 2;
        }

        if (str_contains($task, 'hardware') || str_contains($task, 'collect') || str_contains($task, 'hw')) {
            return 3;
        }

        return 0;
    }

    /**
     * 监控行的取值列（契约 §4.3）：cpu→[0][1]、disk/network→[1][2]、memory→[2][3]。
     *
     * @param  array<int, mixed>  $item
     * @return array{time:int, value:float, value2?:float}
     */
    private function statisticsPoint(string $type, array $item): array
    {
        $time = $this->timestamp($item[0] ?? 0);

        if ($type === 'cpu') {
            return [
                'time' => $time,
                'value' => round($this->float($item[1] ?? 0), 2),
            ];
        }

        if ($type === 'memory') {
            return [
                'time' => $time,
                'value' => round($this->float($item[2] ?? 0), 2),
                'value2' => round($this->float($item[3] ?? 0), 2),
            ];
        }

        return [
            'time' => $time,
            'value' => round($this->float($item[1] ?? 0), 2),
            'value2' => round($this->float($item[2] ?? 0), 2),
        ];
    }

    /**
     * 暂停/恢复/删机/流量包：只认字符串 `success`（契约 §5.2）。
     *
     * @param  array<string, mixed>  $body
     */
    private function assertStrictSuccess(array $body, string $fallbackMessage): void
    {
        if ($this->isStrictSuccess($body)) {
            return;
        }

        throw new CloudApiException($this->failureMessage($body, $fallbackMessage), null, CloudApiMode::Legacy);
    }

    /**
     * NAT/安全组类写操作：`success` 或 `200` 都算成功（契约 §5.2）。
     *
     * @param  array<string, mixed>  $body
     */
    private function assertLooseSuccess(array $body, string $fallbackMessage): void
    {
        if ($this->isStrictSuccess($body) || (int) ($body['status'] ?? 0) === self::STATUS_OK) {
            return;
        }

        throw new CloudApiException($this->failureMessage($body, $fallbackMessage), null, CloudApiMode::Legacy);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function isStrictSuccess(array $body): bool
    {
        return $this->string($body['status'] ?? '') === self::STATUS_SUCCESS;
    }

    /**
     * 旧主控控制类回执的受理检查。
     *
     * HTTP 202 可能只给任务标识或空响应；明确拒绝、冲突标志或二次验证时，202 也不算受理。
     *
     * @param  array<string, mixed>  $body
     */
    private function assertControlReceipt(array $body, string $failure, int $httpStatus = 202): void
    {
        $statuses = $httpStatus === 202 ? ['', 'success', 'accepted', 200, '200', 202, '202'] : ['', 'success', 200, '200'];
        $codes = $httpStatus === 202 ? ['', 200, '200', 202, '202'] : ['', 200, '200'];

        foreach ([$body, is_array($body['data'] ?? null) ? $body['data'] : []] as $part) {
            if ($this->hasRejectedControlFlag($part)
                || ! empty($part['error']) || ! empty($part['second_verify'])
                || ! in_array($part['status'] ?? '', $statuses, true)
                || ! in_array($part['code'] ?? '', $codes, true)) {
                $explicitRejection = $this->hasExplicitFalseControlFlag($part)
                    || ! empty($part['error']) || ! empty($part['second_verify'])
                    || in_array($part['status'] ?? '', ['error', 'failed', 'fail'], true);
                throw new CloudApiException($failure, $httpStatus, CloudApiMode::Legacy, explicitRejection: $explicitRejection);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private function hasExplicitFalseControlFlag(array $part): bool
    {
        foreach (['success', 'accepted', 'ok'] as $flag) {
            if (array_key_exists($flag, $part) && in_array($part[$flag], [false, 0, '0', 'false'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private function hasRejectedControlFlag(array $part): bool
    {
        foreach (['success', 'accepted', 'ok'] as $flag) {
            if (array_key_exists($flag, $part) && ! in_array($part[$flag], [true, 1, '1', 'true'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @return array{http_status: int, body: array<string, mixed>}
     */
    private function requestWithStatus(string $method, string $path, array $payload = [], array $query = []): array
    {
        if ($this->client instanceof LegacyCloudClient) {
            return $this->client->requestWithStatus($method, $path, $payload, $query);
        }

        return ['http_status' => 200, 'body' => $this->client->request($method, $path, $payload, $query)];
    }

    /**
     * 原始响应的脱敏摘要：只有长度、哈希与顶层键名，绝不回显字段值。
     *
     * 异常消息面向用户，上游原始响应可能带密码、token、内网地址等敏感字段，
     * 这里只产出可用于排障对照的指纹，写入 warning 日志。
     *
     * @param  array<string, mixed>  $body
     * @return array{body_length: int, body_sha1: string, body_keys: string}
     */
    private function receiptDigest(array $body): array
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'body_length' => is_string($json) ? mb_strlen($json) : 0,
            'body_sha1' => is_string($json) ? sha1($json) : '',
            'body_keys' => implode(',', array_map(
                static fn (mixed $key): string => (string) $key,
                array_keys($body)
            )),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function logReceiptDigest(string $message, array $body): void
    {
        try {
            Log::warning($message, $this->receiptDigest($body));
        } catch (\Throwable) {
            // 诊断日志失败不能改变开通结果。
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function failureMessage(array $body, string $fallbackMessage): string
    {
        $message = $this->string($body['msg'] ?? $body['message'] ?? '');
        if ($message !== '') {
            return $message;
        }

        $status = $this->string($body['status'] ?? '');

        return $status !== '' ? $fallbackMessage.'（上游返回 status='.$status.'）' : $fallbackMessage;
    }

    /**
     * 秒级时间戳 → 老接口要求的毫秒字符串（`秒 * 1000`）。
     */
    private function millisecond(mixed $value): string
    {
        if ($value === '' || $value === null) {
            return '';
        }

        $seconds = is_numeric($value) ? (int) $value : strtotime((string) $value);

        return $seconds > 0 ? (string) ($seconds * 1000) : '';
    }

    private function timestamp(mixed $value): int
    {
        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        $parsed = is_string($value) && $value !== '' ? strtotime($value) : false;

        return $parsed === false ? 0 : $parsed;
    }

    private function string(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    private function float(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    /* ------------------------------- 私有工具 ------------------------------- */

    /**
     * `null` / `''` / `0` 一律视为「本次不改这一项」。
     */
    private function isSpecified(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return ! (is_numeric($value) && (float) $value === 0.0);
    }

    /**
     * 过滤掉「未指定」的键；数值型值转 int，表单提交更干净。
     *
     * @param  array<string, mixed>  $map
     * @return array<string, mixed>
     */
    private function onlySpecified(array $map): array
    {
        $payload = [];

        foreach ($map as $key => $value) {
            if (! $this->isSpecified($value)) {
                continue;
            }

            $payload[$key] = is_numeric($value) ? (int) $value : (string) $value;
        }

        return $payload;
    }

    /**
     * 读实例详情里与授权相关的两件事：归属客户 ID 与实例类型。
     *
     * @return array{user_id: int, type: string}
     */
    private function hostOwnership(int $hostId): array
    {
        $detail = $this->client->request('GET', '/clouds/'.$hostId);

        return [
            'user_id' => (int) ($detail['user_id'] ?? 0),
            'type' => $this->string($detail['type'] ?? ''),
        ];
    }

    /**
     * 安全组归属校验：组必须在该实例归属客户的安全组全集里。
     *
     * 一个面板账号管着上游所有客户，只校验「组存在」等于放任跨客户操作，
     * 所以这里必须按客户过滤后再比对。
     */
    private function assertOwnedSecurityGroup(int $hostId, int $groupId): void
    {
        if ($groupId <= 0) {
            throw new CloudApiException('安全组 ID 无效', null, CloudApiMode::Legacy);
        }

        $host = $this->hostOwnership($hostId);
        if ($host['user_id'] <= 0) {
            throw new CloudApiException('无法确认实例归属的上游客户，已拒绝操作安全组', null, CloudApiMode::Legacy);
        }

        $body = $this->client->request('GET', '/security_groups', [], [
            'list_type' => 'all',
            'user' => $host['user_id'],
        ]);

        $ownedIds = array_map(
            static fn (array $item): int => (int) ($item['id'] ?? 0),
            $this->rows($body)
        );

        if (! in_array($groupId, $ownedIds, true)) {
            throw new CloudApiException('安全组不属于该实例归属的客户', null, CloudApiMode::Legacy);
        }
    }

    /**
     * 快照归属校验：快照必须在该实例自己的快照列表里。
     *
     * 上游用的是转售账号的管理凭据，`DELETE /snapshots/{id}` 只看快照 ID（自增），
     * 不校验它属于哪台实例；不先比对，任何租户都能按 ID 删别人的快照。
     * 列表拉取失败时 snapshots() 返回空列表，这里按「不属于」处理（失败即拒绝）。
     */
    private function assertOwnedSnapshot(int $hostId, int $snapshotId): void
    {
        $ownedIds = array_map(
            static fn (array $item): int => (int) ($item['id'] ?? 0),
            $this->snapshots($hostId)
        );

        if ($snapshotId <= 0 || ! in_array($snapshotId, $ownedIds, true)) {
            throw new CloudApiException('快照不属于该实例', null, CloudApiMode::Legacy);
        }
    }

    /**
     * 快照/备份列表归一化（契约 §3.8 的 9 个键）。
     *
     * @param  array<string, mixed>  $body
     * @return array<int, array<string, mixed>>
     */
    private function snapshotRows(array $body): array
    {
        $rows = [];

        foreach ($this->rows($body) as $item) {
            $type = strtolower($this->string($item['type'] ?? ''));

            $rows[] = [
                'id' => (int) ($item['id'] ?? 0),
                'name' => $this->string($item['name'] ?? ''),
                // 上游只给 snap / backup，其它值（历史数据）原样保留小写
                'type' => $type,
                'disk_id' => (int) ($item['diskid'] ?? $item['disk_id'] ?? 0),
                'disk_name' => $this->string($item['disk_remarks'] ?? $item['disk_name'] ?? ''),
                'size_gb' => round($this->float($item['size'] ?? $item['size_gb'] ?? 0), 2),
                'created_at' => $this->string($item['created_at'] ?? $item['create_time'] ?? ''),
                'status' => $this->string($item['status'] ?? ''),
                'raw' => $item,
            ];
        }

        return $rows;
    }

    /**
     * 安全组规则归一化：保留上游锁定标记（`lock`），不在这里删规则。
     *
     * @param  array<string, mixed>  $body
     * @return array<int, array<string, mixed>>
     */
    private function securityRuleRows(array $body): array
    {
        $rows = [];

        foreach ($this->rows($body) as $item) {
            $startPort = $this->string($item['start_port'] ?? '');
            $endPort = $this->string($item['end_port'] ?? '');
            $port = $this->string($item['port'] ?? '');

            if ($port === '' && $startPort !== '') {
                $port = $endPort !== '' && $endPort !== $startPort ? $startPort.'-'.$endPort : $startPort;
            }

            $ip = $this->string($item['ip'] ?? $item['start_ip'] ?? '');

            $rows[] = [
                'id' => (int) ($item['id'] ?? 0),
                'direction' => strtolower($this->string($item['direction'] ?? '')),
                'protocol' => strtolower($this->string($item['protocol'] ?? '')),
                'port' => $port,
                'ip' => $ip,
                'action' => strtolower($this->string($item['action'] ?? '')),
                'priority' => (int) ($item['priority'] ?? 0),
                'description' => $this->string($item['description'] ?? ''),
                'locked' => (int) ($item['lock'] ?? 0) === 1 ? 1 : 0,
                'raw' => $item,
            ];
        }

        return $rows;
    }

    /**
     * `GET /node_isos` 的响应是「分组 => info[]」两层结构，这里摊平成 `[['id','name']]`。
     *
     * @param  array<string, mixed>  $body
     * @return array<int, array{id: string, name: string}>
     */
    private function isoRows(array $body): array
    {
        $isos = [];

        foreach ($this->rows($body) as $group) {
            $items = $group['info'] ?? [];
            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $isos[] = [
                    'id' => (string) ($item['id'] ?? ''),
                    'name' => $this->string($item['name'] ?? ''),
                ];
            }
        }

        return $isos;
    }

    /**
     * 从实例详情里挑系统盘 ID（0 = 没找到）。
     */
    private function systemDiskId(int $hostId): int
    {
        $detail = $this->client->request('GET', '/clouds/'.$hostId);

        foreach ((array) ($detail['disk'] ?? []) as $disk) {
            if (! is_array($disk)) {
                continue;
            }

            if ($this->string($disk['type'] ?? '') === 'system') {
                return (int) ($disk['id'] ?? 0);
            }
        }

        return 0;
    }

    /**
     * 实例详情里全部磁盘（系统盘 + 数据盘）的 ID，用于校验调用方指定的磁盘归属。
     *
     * @return array<int, int>
     */
    private function hostDiskIds(int $hostId): array
    {
        $detail = $this->client->request('GET', '/clouds/'.$hostId);

        $ids = [];
        foreach ((array) ($detail['disk'] ?? []) as $disk) {
            if (! is_array($disk)) {
                continue;
            }

            $id = (int) ($disk['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * 数据盘扩容或新建：有数据盘就改容量，没有就用系统盘所在存储池新建一块。
     *
     * @return array<string, mixed> 最后一次上游响应
     */
    private function resizeOrCreateDataDisk(int $hostId, int $diskId, int $sizeGb): array
    {
        $detail = $this->client->request('GET', '/clouds/'.$hostId);
        $storeId = 0;
        $ownedDiskIds = [];

        foreach ((array) ($detail['disk'] ?? []) as $disk) {
            if (! is_array($disk)) {
                continue;
            }

            $type = $this->string($disk['type'] ?? '');
            $id = (int) ($disk['id'] ?? 0);
            if ($id > 0) {
                $ownedDiskIds[] = $id;
            }

            if ($diskId <= 0 && $type === 'data') {
                $diskId = $id;
            }

            if ($storeId <= 0 && $type === 'system') {
                $storeId = (int) ($disk['store_id'] ?? 0);
            }
        }

        // 调用方指定了磁盘时先校验归属：上游 `PUT /disks/{id}` 只看磁盘 ID，
        // 不校验它属于哪台实例，不校验就能改到别人的磁盘（扩容直通）。
        if ($diskId > 0 && ! in_array($diskId, $ownedDiskIds, true)) {
            throw new CloudApiException('磁盘不属于该实例', null, CloudApiMode::Legacy);
        }

        if ($diskId > 0) {
            $body = $this->client->request('PUT', '/disks/'.$diskId, ['size' => $sizeGb]);
            $this->assertLooseSuccess($body, '改配失败（数据盘扩容）');

            return $body;
        }

        // 系统盘也没带存储池 → 问上游要一份可用存储池
        if ($storeId <= 0) {
            $stores = $this->client->request('GET', '/clouds/'.$hostId.'/stores');
            $first = $this->rows($stores)[0] ?? [];
            $storeId = (int) ($first['id'] ?? 0);
        }

        if ($storeId <= 0) {
            throw new CloudApiException('找不到可用存储池，无法新建数据盘', null, CloudApiMode::Legacy);
        }

        $body = $this->client->request('POST', '/clouds/'.$hostId.'/disks', [
            'size' => $sizeGb,
            'store' => $storeId,
            'driver' => 'virtio',
        ]);
        $this->assertLooseSuccess($body, '改配失败（新建数据盘）');

        return $body;
    }
}
