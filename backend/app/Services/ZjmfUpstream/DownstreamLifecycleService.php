<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\System\OperationLogService;
use App\Services\Upstream\Contracts\ProvidesHostSuspension;
use App\Services\Upstream\Contracts\ProvidesHostTermination;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 下游（魔方财务）暂停 / 恢复 / 删除指令的主控编排。
 *
 * 下游把 status=200 一律视为成功并立即改写本地主机状态，因此对可控上游实例
 * 必须先向真实主控下发并核对实际状态，确认后才更新本地；超时或响应不明时保留
 * 待确认标记并返回 400，同一操作的重试只读核对，绝不重复下发不可逆动作。
 *
 * 纯本地面板（没有可控上游能力）保留原有的本地状态管理行为。
 */
final class DownstreamLifecycleService
{
    private const PENDING = 'zjmf_pending_lifecycle';

    private const TARGETS = [
        'suspend' => ServiceStatus::SUSPENDED,
        'unsuspend' => ServiceStatus::ACTIVE,
        'terminate' => ServiceStatus::CANCELLED,
    ];

    private const PENDING_MESSAGE = '主控操作结果待确认，请稍后查询原实例';

    public function __construct(
        private readonly ServiceDetailService $detail,
        private readonly PluginBindingResolver $bindings,
        private readonly OperationLogService $logs,
    ) {}

    public static function hasPendingOperation(Service $service): bool
    {
        $provisionData = is_array($service->provision_data ?? null) ? $service->provision_data : [];

        return isset($provisionData[self::PENDING]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status:int,msg:string}
     */
    public function execute(User $user, int $serviceId, string $action, array $data = []): array
    {
        $type = $data['type'] ?? 'Immediate';
        if ($action === 'terminate' && (! is_string($type) || strcasecmp(trim($type), 'Immediate') !== 0)) {
            return ['status' => 400, 'msg' => '仅支持立即删除，请核对删除方式'];
        }

        $reason = $data['reason'] ?? '';
        if (! is_string($reason) || mb_strlen($reason) > 200) {
            return ['status' => 400, 'msg' => '操作原因须为不超过 200 字的文本'];
        }
        $reason = trim($reason);

        // expired 是到期欠费停机的保留标记：写入后会同时锁死 unsuspend 与自动取消链路，
        // 下游传来的同名词必须转义存储（与纯本地路径保持同一口径）。
        if ($reason === Service::SUSPENDED_REASON_EXPIRED) {
            $reason = 'downstream_expired';
        }

        try {
            if (! $this->process((int) $user->id, $serviceId, $action, $reason)) {
                return ['status' => 400, 'msg' => self::PENDING_MESSAGE];
            }

            return ['status' => 200, 'msg' => match ($action) {
                'suspend' => '暂停成功',
                'unsuspend' => '解除暂停成功',
                'terminate' => '已删除',
                default => '操作成功',
            }];
        } catch (BusinessException $exception) {
            return ['status' => 400, 'msg' => $exception->getMessage()];
        } catch (Throwable $exception) {
            Log::warning('[zjmf-upstream] 下游实例操作失败', [
                'service_id' => $serviceId,
                'action' => $action,
                'message' => $exception->getMessage(),
            ]);

            return ['status' => 400, 'msg' => '无法确认实例状态，请稍后复查'];
        }
    }

    private function process(int $userId, int $serviceId, string $action, string $reason): bool
    {
        $lock = Cache::lock("lock:service:console-action:{$serviceId}", 180);
        if (! $lock->get()) {
            throw new BusinessException('该实例的上一个控制台操作还在处理中，请稍后再试');
        }

        try {
            $service = Service::query()->with('product')->where('user_id', $userId)->find($serviceId);
            if (! $service instanceof Service || ! isset(self::TARGETS[$action])) {
                throw new BusinessException('服务不存在或指令无效');
            }

            $provisionData = is_array($service->provision_data ?? null) ? $service->provision_data : [];
            $pending = is_array($provisionData[self::PENDING] ?? null) ? $provisionData[self::PENDING] : null;
            if ($pending !== null && ($pending['action'] ?? null) !== $action) {
                throw new BusinessException('前一次主控操作尚未确认，请先复查');
            }

            $identity = $this->identity($service);
            if ($identity === null) {
                if ($pending !== null || ! $this->localPanel($service)) {
                    throw new BusinessException('实例绑定已变更或缺少有效的主控绑定，请人工核对');
                }

                return $this->finishLocal($service, $action, $reason);
            }

            if ($pending !== null) {
                $original = is_array($pending['identity'] ?? null) ? $pending['identity'] : [];
                ksort($original);
                if ($original !== $identity) {
                    throw new BusinessException('实例绑定已变更，请人工核对原操作');
                }
            }

            $this->checkStatus($service, $action);

            [$runtime, $supplier, $hostId, $jwt] = $this->detail->resolveUpstreamContext($service);
            if (! is_int($hostId) || $hostId <= 0
                || (int) $supplier->id !== (int) $identity['supplier_id']
                || (string) $hostId !== (string) $identity['upstream_host_id']
                || ! is_callable([$runtime, 'getHostDetail'])) {
                throw new BusinessException('无法核实主控实例绑定');
            }

            $state = $this->readState($runtime, $supplier, $hostId, $jwt);
            if ($state === self::TARGETS[$action]) {
                return $this->finish($service, $action, (string) ($pending['reason'] ?? $reason), $identity, $pending);
            }
            if ($pending !== null) {
                // 已有待确认标记：只读核对，不重复下发同一动作。
                return false;
            }
            if (in_array($state, [ServiceStatus::PENDING, ServiceStatus::CANCELLED], true)
                || (int) $service->status === self::TARGETS[$action]
                || ($action !== 'terminate' && $state !== (int) $service->status)) {
                throw new BusinessException('主控状态与当前操作不符，请刷新实例后重试');
            }

            $supported = $action === 'terminate'
                ? $runtime instanceof ProvidesHostTermination
                : $runtime instanceof ProvidesHostSuspension || is_callable([$runtime, 'put']);
            if (! $supported) {
                throw new BusinessException('当前主控未提供该操作');
            }

            // 出站前先持久化待确认标记：超时、进程中断或响应丢失后，同一操作
            // 的重试只能按该标记只读核对，不能再向主控下发第二次。
            $pending = [
                'id' => bin2hex(random_bytes(16)),
                'action' => $action,
                'identity' => $identity,
                'reason' => $reason,
                'requested_at' => now()->toDateTimeString(),
            ];
            $this->change($service, $identity, null, $pending);

            try {
                $response = $action === 'terminate'
                    ? $runtime->terminateHost($supplier, $hostId, $reason !== '' ? $reason : '下游请求立即删除', $jwt)
                    : $this->requestSuspension($runtime, $supplier, $hostId, $jwt, $action);
            } catch (Throwable $exception) {
                // 连接中断/超时不代表主控未收到请求，保留待确认标记，不能据此判失败后重发。
                Log::warning('[zjmf-upstream] 下游主控操作待复查', [
                    'service_id' => $serviceId,
                    'action' => $action,
                    'message' => $exception->getMessage(),
                ]);

                return false;
            }

            $missing = $action === 'terminate' && ($response['already_terminated'] ?? false) === true;
            $code = (int) ($response['status'] ?? $response['code'] ?? 0);
            $secondVerify = $this->detail->extractSecondVerify($response);
            if (! $missing && (($code >= 400 && $code < 500 && $code !== 408) || $secondVerify !== [])) {
                // 明确的业务拒绝/二次验证：主控没有受理该动作，撤销待确认标记以允许修正后重试。
                $this->change($service, $identity, $pending, null);
                throw new BusinessException('主控拒绝操作或需要额外验证，请核对实例');
            }

            if (! $missing && $this->readState($runtime, $supplier, $hostId, $jwt) !== self::TARGETS[$action]) {
                return false;
            }

            return $this->finish($service, $action, $reason, $identity, $pending);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requestSuspension(object $runtime, Supplier $supplier, int $hostId, ?string $jwt, string $action): array
    {
        if ($action !== 'suspend' && $action !== 'unsuspend') {
            throw new BusinessException('无效的暂停操作');
        }

        if ($runtime instanceof ProvidesHostSuspension) {
            return $action === 'suspend'
                ? $runtime->suspendHost($supplier, $hostId, $jwt)
                : $runtime->unsuspendHost($supplier, $hostId, $jwt);
        }

        return $runtime->put($supplier, "/v1/hosts/{$hostId}/module/{$action}", [], $jwt);
    }

    private function readState(object $runtime, Supplier $supplier, int $hostId, ?string $jwt): int
    {
        $response = $runtime->getHostDetail($supplier, $hostId, $jwt);
        $this->detail->assertSuccess(is_array($response) ? $response : [], '读取主控状态');
        $data = $this->detail->extractPayload(is_array($response) ? $response : []);
        $host = is_array($data['host'] ?? null) ? $data['host'] : $data;
        if ((string) ($host['id'] ?? '') !== (string) $hostId) {
            throw new BusinessException('主控返回的实例编号不匹配');
        }

        return match (strtolower(trim((string) ($host['domainstatus'] ?? '')))) {
            'active', 'on', 'off' => ServiceStatus::ACTIVE,
            'suspend', 'suspended' => ServiceStatus::SUSPENDED,
            'deleted' => ServiceStatus::CANCELLED,
            'expired' => ServiceStatus::EXPIRED,
            default => ServiceStatus::PENDING,
        };
    }

    /**
     * 主控实例身份：供应商 + 上游主机号 + 驱动键。待确认操作期间绑定变化即拒绝继续。
     *
     * @return array{supplier_id:int,upstream_host_id:string,provider_key:string}|null
     */
    private function identity(Service $service): ?array
    {
        $this->bindings->forgetService((int) $service->id);
        $hostId = $this->bindings->upstreamServiceIdForService($service);
        $supplierId = $this->bindings->supplierIdForService($service);
        $product = $service->product;
        if ($supplierId === null && $product instanceof Product) {
            $supplierId = $this->bindings->supplierIdForProduct($product);
        }
        if ($hostId === null || trim($hostId) === '' || $supplierId === null || $supplierId <= 0) {
            return null;
        }

        $identity = [
            'supplier_id' => (int) $supplierId,
            'upstream_host_id' => trim($hostId),
            'provider_key' => (string) ($this->bindings->providerKeyForService($service) ?? ''),
        ];
        ksort($identity);

        return $identity;
    }

    /**
     * 仅当服务既没有绑定任何可控上游、也没有上游痕迹时才视为纯本地面板。
     */
    private function localPanel(Service $service): bool
    {
        $this->bindings->forgetService((int) $service->id);
        $product = $service->product;
        if ($this->bindings->supplierIdForService($service) !== null) {
            return false;
        }
        if ($product instanceof Product) {
            if ($this->bindings->supplierIdForProduct($product) !== null) {
                return false;
            }
            if ((int) ($product->supplier_id ?? 0) > 0) {
                return false;
            }
        }
        if ($this->bindings->upstreamServiceIdForService($service) !== null) {
            return false;
        }
        if (trim((string) ($this->bindings->providerKeyForService($service) ?? '')) !== '') {
            return false;
        }

        $provisionData = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        foreach (['upstream_host_id', 'upstream_host_ids', 'supplier_id', 'provider_key'] as $key) {
            if (array_key_exists($key, $provisionData) && $provisionData[$key] !== null && $provisionData[$key] !== '' && $provisionData[$key] !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * 可控上游实例的状态前置校验（纯本地路径不走这里，保留原有判定）。
     */
    private function checkStatus(Service $service, string $action): void
    {
        $status = (int) $service->status;
        if ($action === 'unsuspend'
            && ((string) $service->suspended_reason === Service::SUSPENDED_REASON_EXPIRED || $service->isExpired())) {
            throw new BusinessException('服务因到期欠费停机，请续费后由系统自动恢复');
        }
        if ($action !== 'terminate' && ! in_array($status, [ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED], true)) {
            throw new BusinessException('服务当前状态不支持该操作');
        }
    }

    /**
     * 纯本地面板：保持原有的本地状态管理行为（不触碰任何上游）。
     */
    private function finishLocal(Service $service, string $action, string $reason): bool
    {
        if ($action === 'suspend') {
            if ((int) $service->status === ServiceStatus::SUSPENDED) {
                return true;
            }
            if ((int) $service->status !== ServiceStatus::ACTIVE) {
                throw new BusinessException('服务当前状态不支持暂停');
            }

            $service->forceFill([
                'status' => ServiceStatus::SUSPENDED,
                'suspended_reason' => $reason !== '' ? $reason : null,
            ])->save();
            $this->dispatchPush($service, 'suspend');

            return true;
        }

        if ($action === 'unsuspend') {
            if ((int) $service->status !== ServiceStatus::SUSPENDED) {
                throw new BusinessException('服务当前状态不支持解除暂停');
            }
            if ((string) $service->suspended_reason === Service::SUSPENDED_REASON_EXPIRED) {
                throw new BusinessException('服务因到期欠费停机，请续费后由系统自动恢复');
            }

            $service->forceFill([
                'status' => ServiceStatus::ACTIVE,
                'suspended_reason' => null,
            ])->save();
            $this->dispatchPush($service, 'unsuspend');

            return true;
        }

        $service->forceFill([
            'status' => ServiceStatus::CANCELLED,
            'suspended_reason' => $reason !== '' ? $reason : null,
        ])->save();
        $this->dispatchPush($service, 'terminate');

        return true;
    }

    private function finish(Service $service, string $action, string $reason, array $identity, ?array $pending): bool
    {
        if ($pending === null && (int) $service->status === self::TARGETS[$action]) {
            return true;
        }

        $this->change($service, $identity, $pending, null, $action, $reason);
        $this->dispatchPush($service, $action);

        try {
            $this->logs->writeServiceConsoleLog($service, 'service.console.'.$action, [
                'category' => 'zjmf',
                'summary' => '下游实例操作已确认',
                'reason' => $reason,
                'host_id' => $identity['upstream_host_id'] ?? null,
            ]);
        } catch (Throwable $exception) {
            Log::warning('[zjmf-upstream] 下游实例操作日志写入失败', [
                'service_id' => (int) $service->id,
                'action' => $action,
                'message' => $exception->getMessage(),
            ]);
        }
        $this->detail->forgetDetailCaches($service);

        return true;
    }

    private function dispatchPush(Service $service, string $action): void
    {
        try {
            PushServiceToZjmfDownstreamJob::dispatch((int) $service->id, $action);
        } catch (Throwable $exception) {
            Log::warning('[zjmf-upstream] 下游状态通知派发失败', [
                'service_id' => (int) $service->id,
                'action' => $action,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * 每次写入都重新检查归属、状态、绑定与待确认编号；网络调用不占用行锁。
     */
    private function change(
        Service $service,
        ?array $identity,
        ?array $expected,
        ?array $next,
        ?string $action = null,
        string $reason = '',
    ): void {
        DB::transaction(function () use ($service, $identity, $expected, $next, $action, $reason): void {
            $current = Service::query()
                ->with('product')
                ->where('user_id', $service->user_id)
                ->lockForUpdate()
                ->findOrFail($service->id);
            $data = is_array($current->provision_data ?? null) ? $current->provision_data : [];
            if ($this->identity($current) !== $identity
                || ($data[self::PENDING]['id'] ?? null) !== ($expected['id'] ?? null)
                || (int) $current->status !== (int) $service->status
                || (string) $current->suspended_reason !== (string) $service->suspended_reason) {
                throw new BusinessException('实例状态或绑定已变更，请复查');
            }

            unset($data[self::PENDING]);
            if ($next !== null) {
                $this->checkStatus($current, (string) $next['action']);
                $data[self::PENDING] = $next;
            }
            if ($action !== null) {
                $this->checkStatus($current, $action);
                $current->status = self::TARGETS[$action];
                $current->suspended_reason = $action === 'unsuspend' || $reason === '' ? null : $reason;
            }
            $current->provision_data = $data;
            if (! $current->save()) {
                throw new BusinessException('实例状态未能保存，请复查');
            }
            $service->setRawAttributes($current->getAttributes(), true);
        });
    }
}
