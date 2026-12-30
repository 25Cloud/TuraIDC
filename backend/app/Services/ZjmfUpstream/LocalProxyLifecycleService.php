<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\System\OperationLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

final class LocalProxyLifecycleService
{
    public const CANCEL_TYPES = ['Immediate', 'Endofbilling'];

    private const CANCEL_REQUEST = 'zjmf_local_cancel_request';

    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly DownstreamLifecycleService $lifecycle,
        private readonly OperationLogService $logs,
    ) {}

    public function execute(User $user, int $id, string $action, array $data): array
    {
        $this->access->assertEnabled();
        if ($action === 'cancel') {
            return $this->requestCancellation($user, $id, $data);
        }
        if (! in_array($action, ['suspend', 'unsuspend'], true)) {
            throw new BusinessException('不支持该生命周期操作');
        }

        [$service, $binding] = $this->access->resolve($user, $id);
        $order = $service->order;
        if (! $order instanceof Order || (int) $order->status !== OrderStatus::COMPLETED) {
            throw new BusinessException('主机尚未完成开通');
        }
        $target = (int) $service->status === ServiceStatus::ACTIVE
            ? $this->access->controllerTarget($service)
            : $this->access->bindingTarget($service);
        $this->assertCurrentBinding($user, $id, $service, $binding, $target);
        $result = $this->lifecycle->execute($user, $id, $action, $data,
            fn () => $this->assertCurrentBinding($user, $id, $service, $binding, $target));
        if ($result['status'] !== 200 && $this->confirmDelayedAction($service, $action)) {
            $result = ['status' => 200, 'msg' => $action === 'suspend' ? '暂停成功' : '解除暂停成功'];
        }
        if ($result['status'] === 200) {
            LocalProxyRuntime::invalidate($id);
            $result['data'] = ['domainstatus' => $action === 'suspend' ? 'Suspended' : 'Active'];
        }

        return $result;
    }

    /** 出站前在事务内重查原购买单、当前自动续费单、真实主控行与解析器账号完全一致。 */
    private function assertCurrentBinding(User $user, int $id, Service $original, ZjmfUpstreamBinding $binding, array $target): void
    {
        DB::transaction(function () use ($user, $id, $original, $binding, $target): void {
            app(PluginBindingResolver::class)->forgetService($id);
            [$current, $bound] = $this->access->resolve($user, $id, lock: true);
            $state = is_array($current->provision_data ?? null) ? $current->provision_data : [];
            $currentTarget = (int) $current->status === ServiceStatus::ACTIVE
                ? $this->access->controllerTarget($current)
                : $this->access->bindingTarget($current);
            if ((int) $current->status !== (int) $original->status
                || (int) $current->order_id !== (int) $original->order_id
                || (int) $current->product_id !== (int) $original->product_id
                || (int) $bound->id !== (int) $binding->id || (int) $bound->invoice_id !== (int) $binding->invoice_id
                || (string) $bound->downstream_url !== (string) $binding->downstream_url
                || (string) $bound->downstream_token !== (string) $binding->downstream_token
                || ($bound->payload['identity'] ?? null) !== ($binding->payload['identity'] ?? null)
                || (string) ($state['upstream_host_id'] ?? '') !== (string) $target['host_id']
                || (int) ($state['supplier_id'] ?? 0) !== (int) $target['supplier_id']
                || $currentTarget !== $target) {
                throw new BusinessException('实例绑定已变化，未提交操作');
            }
        });
    }

    /** 原版仅在 200 时更新本地状态。短暂等待已受理的原指令，超时仍由原队列复查，绝不重新发指令。 */
    private function confirmDelayedAction(Service $service, string $action): bool
    {
        $pending = $service->fresh()?->provision_data['zjmf_pending_lifecycle'] ?? [];
        if (! is_array($pending) || ($pending['action'] ?? null) !== $action || empty($pending['id'])) {
            return false;
        }

        $expected = $action === 'suspend' ? ServiceStatus::SUSPENDED : ServiceStatus::ACTIVE;
        try {
            foreach ([1, 2] as $delay) {
                Sleep::for($delay)->seconds();
                if ($this->lifecycle->recheck((int) $service->id, (string) $pending['id'], $action)) {
                    $current = $this->access->revalidate($service);

                    return (int) $current->status === $expected
                        && ! DownstreamLifecycleService::hasPendingOperation($current);
                }
            }
        } catch (\Throwable) {
            // 绑定变化、主控超时均保留原响应。
        }

        return false;
    }

    private function requestCancellation(User $user, int $id, array $data): array
    {
        $type = (string) $data['type'];
        $reason = trim((string) $data['reason']);
        $service = DB::transaction(function () use ($user, $id, $type, $reason): ?Service {
            [$current] = $this->access->resolve($user, $id, true);
            $order = $current->order;
            if (! $order instanceof Order || (int) $order->status !== OrderStatus::COMPLETED
                || ! in_array((int) $current->status, [ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED], true)) {
                throw new BusinessException('服务当前状态不支持申请退订');
            }

            // 两种退订方式都只登记申请；重试不覆盖首笔，也不触发退款或主控删除。
            $provision = is_array($current->provision_data ?? null) ? $current->provision_data : [];
            if (isset($provision[self::CANCEL_REQUEST])) {
                return null;
            }
            $provision[self::CANCEL_REQUEST] = [
                'type' => $type,
                'reason' => $reason,
                'requested_at' => now()->getTimestamp(),
            ];
            $current->provision_data = $provision;
            if (! $current->save()) {
                throw new BusinessException('退订申请未能保存，请稍后重试');
            }

            return $current;
        });

        if ($service) {
            $this->logs->writeServiceConsoleLog($service, 'service.console.cancel_request', [
                'category' => 'zjmf',
                'summary' => '财务本地代理提交退订申请',
                'type' => $type,
                'reason' => $reason,
            ]);
        }

        return ['status' => 200, 'msg' => '退订申请已提交，等待处理', 'data' => []];
    }
}
