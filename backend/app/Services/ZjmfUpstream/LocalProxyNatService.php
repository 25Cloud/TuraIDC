<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceNatService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use Illuminate\Support\Facades\Log;

final class LocalProxyNatService
{
    private const PROTOCOLS = [1 => 'tcp', 2 => 'udp', 3 => 'tcp+udp'];

    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly ServiceNatService $nat,
        private readonly PluginBindingResolver $bindings,
    ) {}

    public function execute(User $user, int $id, string $method, array $data, mixed $key = null): array
    {
        $attempt = null;
        try {
            if (! in_array($method, ['GET', 'POST', 'DELETE'], true)) {
                throw new BusinessException('不支持该端口转发操作');
            }
            if ($method === 'GET') {
                $this->access->assertEnabled();
            } else {
                $this->access->assertControlEnabled();
            }
            [$service, $binding] = $this->access->resolve($user, $id);
            $target = $this->access->controllerTarget($service);
            $limit = $this->natLimit($service);
            if ($limit === null || $limit <= 0) {
                throw new BusinessException('当前主机未开通端口转发');
            }
            $verify = function (Supplier $supplier, int|string $hostId, array $context) use ($user, $service, $target, $limit): Service {
                $this->bindings->forgetService((int) $service->id);
                $current = $this->access->host($user, (int) $service->id);
                $currentLimit = $this->natLimit($current);
                if (($context['mode'] ?? '') !== 'native'
                    || (int) $supplier->id !== $target['supplier_id']
                    || (string) $hostId !== $target['host_id']
                    || $current->order_id !== $service->order_id
                    || $currentLimit !== $limit
                    || $this->access->controllerTarget($current) !== $target) {
                    throw new BusinessException('实例或供应商账号绑定已变化，请刷新后重试');
                }

                return $current;
            };

            if ($method === 'GET') {
                [, $supplier, $hostId, , $context] = $this->nat->resolveNatAclContext($service, true);
                $verify($supplier, $hostId, $context);
                $list = $this->list($context['list'] ?? []);

                return ['status' => 200, 'msg' => '请求成功', 'data' => ['list' => $list, 'count' => count($list)]];
            }

            $params = $method === 'DELETE' ? [(int) $data['nat_acl_id']] : [
                $data['name'], (int) $data['int_port'], (int) ($data['ext_port'] ?? 0), (int) $data['protocol'],
            ];
            $attempt = new LocalProxyControlAttempt($service, $binding, $target, 'nat_'.$method, $key, $params);
            if (($prior = $attempt->replay()) !== null) {
                return $prior;
            }
            if ($method === 'DELETE') {
                $rule = (int) $data['nat_acl_id'];
                $this->nat->deleteNatForwardingForUser($user, $id, $rule, beforeWrite: function (Supplier $supplier, int|string $hostId, array $context) use ($verify, $rule, $attempt): void {
                    $verify($supplier, $hostId, $context);
                    $rows = collect($context['list'] ?? [])->whereStrict('id', $rule);
                    $row = $rows->first();
                    if ($rows->count() !== 1 || ! is_array($row) || empty($row['can_delete']) || ! empty($row['is_default'])) {
                        throw new BusinessException('转发规则不存在或不可删除');
                    }
                    $attempt->claim($supplier, $hostId);
                });

                return $attempt->accepted('端口转发删除成功');
            }

            $form = [
                'name' => $data['name'],
                'int_port' => $data['int_port'],
                'protocol' => self::PROTOCOLS[(int) $data['protocol']],
            ];
            if ((int) ($data['ext_port'] ?? 0) > 0) {
                $form['ext_port'] = $data['ext_port'];
            }
            $this->nat->createNatForwardingForUser($user, $id, $form, beforeWrite: function (Supplier $supplier, int|string $hostId, array $context) use ($verify, $attempt, $limit): void {
                $verify($supplier, $hostId, $context);
                if (empty($context['can_create']) || count($context['list'] ?? []) >= $limit) {
                    throw new BusinessException('当前主机不允许添加端口转发或已达配额');
                }
                $attempt->claim($supplier, $hostId);
            });

            return $attempt->accepted('端口转发创建成功');
        } catch (\Throwable $exception) {
            if ($attempt instanceof LocalProxyControlAttempt && $attempt->claimed()) {
                $flags = get_object_vars($exception);
                $hasPluginFlags = array_key_exists('explicitRejection', $flags) || array_key_exists('connectionFailed', $flags);
                $explicit = $hasPluginFlags
                    ? (($flags['explicitRejection'] ?? false) === true && ($flags['connectionFailed'] ?? false) !== true)
                    : $exception instanceof BusinessException;
                if ($explicit) {
                    $message = $hasPluginFlags
                        ? '主控明确拒绝端口转发操作，未执行'
                        : (trim($exception->getMessage()) ?: '端口转发请求被拒绝，未执行');

                    return $attempt->rejected($message);
                }

                return ['status' => 409, 'msg' => '端口转发结果未确认，请刷新列表核对', 'data' => []];
            }
            if ($exception instanceof BusinessException) {
                return ['status' => 400, 'msg' => $exception->getMessage(), 'data' => []];
            }
            Log::warning('[魔方财务] 本地代理端口转发异常', ['service_id' => $id, 'exception' => $exception::class]);

            return ['status' => 400, 'msg' => $method === 'GET' ? '读取端口转发失败，请稍后重试' : '端口转发结果未确认，请刷新列表核对', 'data' => []];
        }
    }

    private function list(array $rules): array
    {
        $ordered = collect($rules)->sortBy(static fn (array $row): int => ! empty($row['is_default']) ? 2 : (! empty($row['can_delete']) ? 0 : 1));

        return $ordered->values()->map(static fn (array $row): array => [
            'id' => (int) ($row['id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'ip' => (string) ($row['external_address'] ?? ''),
            'int_port' => (string) ($row['internal_port'] ?? ''),
            'protocol' => array_search((string) ($row['protocol'] ?? ''), self::PROTOCOLS, true) ?: 0,
        ])->all();
    }

    private function natLimit(Service $service): ?int
    {
        $order = $service->order;
        $orderLimit = $order instanceof Order && is_array($order->config_snapshot ?? null)
            ? ($order->config_snapshot['nat_acl_limit'] ?? null) : null;
        $limit = $orderLimit ?? $service->provision_data['requested_config']['nat_acl_limit'] ?? null;

        return filter_var($limit, FILTER_VALIDATE_INT) !== false ? (int) $limit : null;
    }
}
