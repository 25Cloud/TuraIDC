<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\ConfirmDownstreamLifecycleJob;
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
use App\Support\SensitiveDataSanitizer;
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
        return self::readPending($service) !== null;
    }

    /**
     * 待确认标记指纹：复核任务据此判断标记是否仍指向同一次操作。
     */
    public static function pendingMarkerHash(array $pending): string
    {
        return md5((string) json_encode(self::sortKeysDeep($pending), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status:int,msg:string}
     */
    public function execute(User $user, int $serviceId, string $action, array $data = [], ?callable $beforeWrite = null): array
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
            if (! $this->process((int) $user->id, $serviceId, $action, $reason, null, $beforeWrite)) {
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

    /**
     * 复核任务入口：确认成功返回 true（任务结束）。
     *
     * 标记已消失、已被新一轮操作替换（requestId / 动作 / 指纹不匹配）、标记损坏
     * 或绑定已变更时返回 true 放弃自动复核，保留标记供人工处理；结果未知返回
     * false（任务按退避重新入队）。复核路径绝不重发原始动作。
     */
    public function recheck(int $serviceId, string $requestId, string $expectedAction = '', string $expectedMarkerHash = ''): bool
    {
        $service = Service::query()->with('product')->find($serviceId);
        $pending = $service instanceof Service ? $this->readPending($service) : null;
        if (! $service instanceof Service || ! is_array($pending)) {
            return true; // 标记已消失（已完成或被清理）
        }

        if ((string) ($pending['id'] ?? '') !== $requestId) {
            return true; // 标记已被新一轮操作替换，旧任务放弃
        }
        if ($expectedAction !== '' && (string) ($pending['action'] ?? '') !== $expectedAction) {
            return true; // 动作与派发时不一致，标记已变更
        }
        if ($expectedMarkerHash !== '' && self::pendingMarkerHash($pending) !== $expectedMarkerHash) {
            return true; // 标记内容（原因/绑定等）已变更
        }
        if (! isset(self::TARGETS[(string) ($pending['action'] ?? '')])) {
            return true; // 标记损坏，保留给人工核对
        }

        $identity = $this->identity($service);
        if ($identity === null) {
            return true; // 绑定已移除，无法复核主控
        }
        $pendingIdentity = is_array($pending['identity'] ?? null) ? $pending['identity'] : [];
        ksort($pendingIdentity);
        if ($pendingIdentity !== $identity) {
            return true; // 绑定已变更，放弃自动复核
        }

        try {
            return $this->process((int) $service->user_id, $serviceId, '', '', $requestId);
        } catch (BusinessException $exception) {
            if ($this->isDefinitiveRejection($exception)) {
                // 确定性拒绝（能力缺失 / 状态不符 / 绑定变更等）：放弃自动复核，
                // 保留待确认标记供人工处理；只有结果未知才继续退避重试。
                Log::warning('[zjmf-upstream] 主控操作复核放弃自动确认', [
                    'service_id' => $serviceId,
                    'request_id' => $requestId,
                    'expected_action' => $expectedAction,
                    'message' => SensitiveDataSanitizer::sanitizeText($exception->getMessage()),
                ]);

                return true;
            }

            throw $exception;
        }
    }

    private function process(
        int $userId,
        int $serviceId,
        string $action,
        string $reason,
        ?string $requestId = null,
        ?callable $beforeWrite = null,
    ): bool {
        $lock = Cache::lock("lock:service:console-action:{$serviceId}", 180);
        if (! $lock->get()) {
            throw new BusinessException('该实例的上一个控制台操作还在处理中，请稍后再试');
        }

        $recheck = null;
        $recheckServiceId = 0;
        try {
            $service = Service::query()->with('product')->where('user_id', $userId)->find($serviceId);

            $pending = $service instanceof Service ? $this->readPending($service) : null;

            if ($requestId !== null) {
                if (! $service instanceof Service || ! is_array($pending) || (string) ($pending['id'] ?? '') !== $requestId) {
                    return true; // 标记已消失或已被替换：本轮复核结束，不再重试
                }
                $action = (string) ($pending['action'] ?? '');
                $reason = (string) ($pending['reason'] ?? '');
            }

            if (! $service instanceof Service || ! isset(self::TARGETS[$action])) {
                throw new BusinessException('服务不存在或指令无效');
            }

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
            if (! is_object($runtime) || ! is_int($hostId) || $hostId <= 0
                || (int) $supplier->id !== (int) $identity['supplier_id']
                || (string) $hostId !== (string) $identity['upstream_host_id']
                || ! is_callable([$runtime, 'getHostDetail'])) {
                throw new BusinessException('无法核实主控实例绑定');
            }

            try {
                $state = $this->readState($runtime, $supplier, $hostId, $jwt);
            } catch (Throwable $exception) {
                // 删除动作 + 只读详情明确缺失实例 = 主控已确认实例不存在：
                // 无论是否已有待确认标记都收口为 CANCELLED，绝不重发删除。
                // 暂停/恢复不能把「实例缺失」当成功，保持明确失败。
                if ($action === 'terminate' && $this->confirmsMissingInstance($exception)) {
                    return $this->finish($service, 'terminate', (string) ($pending['reason'] ?? $reason), $identity, $pending);
                }

                throw $exception;
            }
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
                : $this->supportsSuspension($runtime, $supplier, $hostId, $jwt);
            if (! $supported) {
                throw new BusinessException('当前主控未提供该操作');
            }

            // 通用本地代理等调用方可在最后一次出站复核当前真实绑定；默认不传则行为不变。
            if ($beforeWrite !== null) {
                $beforeWrite($service);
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
            $recheck = $pending;
            $recheckServiceId = (int) $service->id;

            $send = $action === 'terminate'
                ? function () use ($runtime, $supplier, $hostId, $reason, $jwt): array {
                    if (! $runtime instanceof ProvidesHostTermination) {
                        throw new BusinessException('当前主控未提供该操作');
                    }

                    return $runtime->terminateHost($supplier, $hostId, $reason !== '' ? $reason : '下游请求立即删除', $jwt);
                }
            : fn (): array => $this->requestSuspension($runtime, $supplier, $hostId, $jwt, $action);

            try {
                $response = $send();
            } catch (Throwable $exception) {
                // 上游同步明确「未下发/不支持」等确定性拒绝：请求没有执行（或主控明确拒绝），
                // 撤销待确认标记并回报真实原因；连接中断/超时等结果未知才保留标记重试。
                if ($this->isDefinitiveRejection($exception)) {
                    $this->change($service, $identity, $pending, null);
                    $recheck = null;

                    throw new BusinessException((string) $exception->getMessage() !== ''
                        ? $exception->getMessage()
                        : '主控明确拒绝该操作');
                }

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
                $recheck = null;
                throw new BusinessException('主控拒绝操作或需要额外验证，请核对实例');
            }

            if (! $missing) {
                $confirmed = false;
                try {
                    $confirmed = $this->readState($runtime, $supplier, $hostId, $jwt) === self::TARGETS[$action];
                } catch (Throwable $exception) {
                    if ($action === 'terminate' && $this->confirmsMissingInstance($exception)) {
                        // 删除已受理且主控详情明确缺失实例：视为已删除，收口本地状态。
                        $confirmed = true;
                    } else {
                        throw $exception;
                    }
                }
                if (! $confirmed) {
                    return false;
                }
            }

            $done = $this->finish($service, $action, $reason, $identity, $pending);
            if ($done) {
                $recheck = null;
            }

            return $done;
        } finally {
            $lock->release();
            if ($recheck !== null) {
                $this->dispatchRecheck($recheckServiceId, $recheck);
            }
        }
    }

    /**
     * 结果未知时派发只读复核任务：首次延迟 15 秒，任务内部按退避重试。
     */
    private function dispatchRecheck(int $serviceId, array $pending): void
    {
        try {
            ConfirmDownstreamLifecycleJob::dispatch(
                $serviceId,
                (string) ($pending['id'] ?? ''),
                (string) ($pending['action'] ?? ''),
                self::pendingMarkerHash($pending),
                (string) ($pending['requested_at'] ?? ''),
            )->delay(now()->addSeconds(ConfirmDownstreamLifecycleJob::initialDelaySeconds()));
        } catch (Throwable $exception) {
            Log::warning('[zjmf-upstream] 主控操作复核任务派发失败，待确认标记保留', [
                'service_id' => $serviceId,
                'request_id' => (string) ($pending['id'] ?? ''),
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readPending(Service $service): ?array
    {
        $provisionData = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $pending = $provisionData[self::PENDING] ?? null;

        return is_array($pending) ? $pending : null;
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private static function sortKeysDeep(array $value): array
    {
        ksort($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeysDeep($item);
            }
        }

        return $value;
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
        ['state' => $state, 'missing' => $missing] = $this->readInstanceState($runtime, $supplier, $hostId, $jwt);
        if ($missing) {
            throw new BusinessException('主控返回实例不存在或已被删除');
        }

        return $state;
    }

    /**
     * 只读主控实例状态；missing=true 表示详情明确缺失实例（HTTP 404/410 或
     * 「云主机不存在」类）。仅删除确认允许把「缺失实例」当作目标已达成。
     *
     * @return array{state:int, missing:bool}
     */
    private function readInstanceState(object $runtime, Supplier $supplier, int $hostId, ?string $jwt): array
    {
        try {
            $response = $runtime->getHostDetail($supplier, $hostId, $jwt);
        } catch (Throwable $exception) {
            if (! $this->confirmsMissingInstance($exception)) {
                throw $exception;
            }

            return ['state' => ServiceStatus::PENDING, 'missing' => true];
        }

        $code = (int) ($response['status'] ?? $response['code'] ?? 0);
        if ($code === 404 || $code === 410) {
            return ['state' => ServiceStatus::PENDING, 'missing' => true];
        }

        $this->detail->assertSuccess(is_array($response) ? $response : [], '读取主控状态');
        $data = $this->detail->extractPayload(is_array($response) ? $response : []);
        $host = is_array($data['host'] ?? null) ? $data['host'] : $data;
        if ((string) ($host['id'] ?? '') !== (string) $hostId) {
            throw new BusinessException('主控返回的实例编号不匹配');
        }

        $state = match (strtolower(trim((string) ($host['domainstatus'] ?? '')))) {
            'active', 'on', 'off' => ServiceStatus::ACTIVE,
            'suspend', 'suspended' => ServiceStatus::SUSPENDED,
            'deleted' => ServiceStatus::CANCELLED,
            'expired' => ServiceStatus::EXPIRED,
            default => ServiceStatus::PENDING,
        };

        return ['state' => $state, 'missing' => false];
    }

    /**
     * 暂停/恢复能力判定：具名契约（ProvidesHostSuspension）优先；通用 REST
     * 回退必须先确认该 runtime 的 get/put 是真实传输——占位实现（如高层协议
     * 上游）会在同步调用时抛「不支持」，必须判为「未提供」，不能落待确认
     * 标记、不能派发复核任务。
     */
    private function supportsSuspension(object $runtime, Supplier $supplier, int $hostId, ?string $jwt): bool
    {
        if ($runtime instanceof ProvidesHostSuspension) {
            return true;
        }
        if (! is_callable([$runtime, 'put']) || ! is_callable([$runtime, 'get'])) {
            return false;
        }

        try {
            // 只读探测通用 REST 详情回退路径（无副作用、幂等）；占位实现在此同步抛错。
            return is_array($runtime->get($supplier, "/v1/hosts/{$hostId}", $jwt));
        } catch (Throwable $exception) {
            if ($this->isDefinitiveRejection($exception)) {
                return false;
            }

            // 网络/鉴权/解析类失败无法判定能力：明确 400 且不落标记，
            // 不能谎称「未提供」。
            throw new BusinessException('无法确认主控是否支持该操作，请稍后重试');
        }
    }

    /**
     * 上游是否同步给出了确定性拒绝（操作未执行或被明确拒绝），而不是
     * 网络/超时类「结果未知」。消息判定保守：无法识别的一律按结果未知处理。
     */
    private function isDefinitiveRejection(Throwable $exception): bool
    {
        $message = mb_strtolower(trim($exception->getMessage()));
        if ($message === '' || $this->mentionsNetworkUncertainty($message)) {
            return false;
        }

        // 收窄口径：只认「明确能力不支持 / 明确未下发或未开启」，
        // 以及带拒绝语义的业务答复；任意含「错误/无效」的文本不再视为确定。
        foreach (['不支持', '未下发', '未开启', '未启用', '未提供', '不允许', '已变更', '无法核实', 'not supported', 'unsupported', 'not allowed'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        // 明确业务拒绝（上游已答复拒绝执行）：仍需排除网络/5xx 类不确定性。
        if (! $this->mentionsServerUncertainty($message)) {
            foreach (['禁止', '无权', '拒绝', '越权', '不符', 'denied', 'forbidden', 'refused'] as $needle) {
                if (str_contains($message, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function mentionsServerUncertainty(string $message): bool
    {
        foreach (['服务器内部错误', '服务内部错误', 'internal server error', 'bad gateway', 'service unavailable', 'gateway timeout', '网关错误', 'http状态码:5', '状态码:5', 'http 5'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function mentionsNetworkUncertainty(string $message): bool
    {
        foreach (['超时', 'timeout', 'timed out', '无法连接', '连接失败', '连接中断', '连接被拒绝', '拒绝连接', 'connection', 'cURL', 'curl', 'network', 'dns', 'resolve', 'ssl', 'certificate', 'reset by peer', '请求失败'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 异常是否明确表示「实例缺失」（404/410 或「云主机不存在」类）。
     * 仅用于删除确认：缺失即主控已确认实例不存在，绝不据此重发删除。
     */
    private function confirmsMissingInstance(Throwable $exception): bool
    {
        $message = mb_strtolower(trim($exception->getMessage()));
        if ($message === '') {
            return false;
        }

        foreach (['不存在', '已删除', '已被删除', 'not found', 'not exist', 'no such', 'http状态码:404', 'http状态码:410', 'http 404', 'http 410'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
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
