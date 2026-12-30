<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** 互斥锁保护并发操作。原版财务重试可能在锁释放后才到，出站前另行持久化一次性请求。 */
final class LocalProxyControlAttempt
{
    private const TABLE = 'zjmf_local_control_requests';

    private const REINSTALL_SECONDS = 120;

    private const REPEAT_SECONDS = 5;

    private const SENSITIVE_UNKNOWN_SECONDS = 120;

    private readonly string $requestHash;

    private readonly string $intentHash;

    private ?int $claimId = null;

    public function __construct(
        private readonly Service $service,
        private readonly ZjmfUpstreamBinding $binding,
        private readonly array $target,
        private readonly string $action,
        #[\SensitiveParameter] mixed $key,
        #[\SensitiveParameter] array $parameters = [],
    ) {
        if ($key !== null && (! is_string($key) || strlen($key) > 255 || preg_match('/[\x00-\x1f\x7f]/', $key))) {
            throw new BusinessException('控制请求编号无效');
        }
        $key = trim((string) $key);
        $scope = [(int) $service->user_id, (int) $service->id, $action];
        // 空键没有长期身份，仅靠下方同机短窗口保护。请求编号不依赖应用密钥，轮换后仍阻止重放。
        $this->requestHash = hash('sha256', serialize([$scope, $key !== '' ? $key : random_bytes(32)]));
        $this->intentHash = hash_hmac('sha256', serialize([
            'zjmf:local:control', $scope, $service->order_id, $service->product_id, $binding->id,
            $binding->invoice_id, $binding->payload['identity'], $target, $parameters,
        ]), (string) Crypt::getKey());
    }

    public function claimed(): bool
    {
        return $this->claimId !== null;
    }

    /** 调用前必须通过当前权限、原购买单和主控绑定校验。 */
    public function replay(): ?array
    {
        $row = DB::table(self::TABLE)->where('request_hash', $this->requestHash)->first();
        if (! $row) {
            $reason = $this->recentConflict();

            return $reason === null ? null : ['status' => 409, 'msg' => $reason, 'data' => []];
        }
        if (! hash_equals((string) $row->intent_hash, $this->intentHash)) {
            return ['status' => 409, 'msg' => '控制请求编号已用于其他参数或绑定，未重复提交', 'data' => []];
        }

        return $row->receipt === null
            ? ['status' => 409, 'msg' => '原控制请求结果待核实，请查看主机状态，勿重复提交', 'data' => []]
            : json_decode((string) $row->receipt, true, flags: JSON_THROW_ON_ERROR);
    }

    /** 原版财务每次点击都可能生成新编号。重装窗口中所有控制写入都会被拦截，因此只需读最后一条。 */
    private function recentConflict(bool $lock = false): ?string
    {
        $last = DB::table(self::TABLE)->where('service_id', $this->service->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->orderByDesc('id')->first();
        if (! $last) {
            return null;
        }
        if ($last->action === 'reinstall' && $last->created_at > now()->subSeconds(self::REINSTALL_SECONDS)->toDateTimeString()) {
            return '刚提交过重装，请先核对实例状态，未重复提交';
        }
        $repeatSeconds = in_array($this->action, ['reset_password', 'rescue', 'rescue_exit'], true)
            || str_starts_with($this->action, 'nat_')
            ? self::SENSITIVE_UNKNOWN_SECONDS
            : self::REPEAT_SECONDS;
        $recentSameIntent = DB::table(self::TABLE)->where('service_id', $this->service->id)
            ->where('intent_hash', $this->intentHash)
            ->where('created_at', '>', now()->subSeconds($repeatSeconds)->toDateTimeString())
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($recentSameIntent) {
            return '短时间内已提交同一操作，请先核对实例状态';
        }

        return null;
    }

    /** 只在最后一次校验通过、即将发出控制指令时调用。事务中不访问主控。 */
    public function claim(Supplier $supplier, int|string $hostId): void
    {
        $attributes = $supplier->getAttributes();
        if ((int) $supplier->id !== $this->target['supplier_id'] || (string) $hostId !== $this->target['host_id']
            || ($attributes['api_url'] ?? null) !== ($this->target['account']['base_url'] ?? '')
            || (string) ($attributes['api_username'] ?? '') !== ($this->target['account']['account_name'] ?? '')) {
            throw new BusinessException('主控绑定已变化，未提交操作');
        }
        $this->claimId = DB::transaction(function (): int {
            $access = app(LocalProxyAccess::class);
            $access->assertControlEnabled();
            $id = (int) $this->service->id;
            $owner = $this->service->user;
            if (! $owner instanceof User || (int) $owner->id !== (int) $this->service->user_id) {
                throw new BusinessException('主机归属已变化，未提交操作');
            }
            [$current, $binding] = $access->resolve($owner, $id, lock: true);
            app(PluginBindingResolver::class)->forgetService($id);
            if ($current->order_id !== $this->service->order_id || $current->product_id !== $this->service->product_id
                || ! $binding->is($this->binding) || (int) $binding->invoice_id !== (int) $this->binding->invoice_id
                || ($binding->payload['identity'] ?? null) !== ($this->binding->payload['identity'] ?? null)
                || $access->controllerTarget($current) !== $this->target) {
                throw new BusinessException('原主机或主控绑定已变化，未提交操作');
            }

            // 另一请求可能在预检期间完成。锁定服务行后再次读最新记录。
            if (($reason = $this->recentConflict(lock: true)) !== null) {
                throw new BusinessException($reason);
            }

            // 同键并发即使同时通过 replay 查询，唯一索引也只允许一方出站。
            return DB::table(self::TABLE)->insertGetId([
                'service_id' => $id, 'action' => $this->action, 'request_hash' => $this->requestHash,
                'intent_hash' => $this->intentHash, 'created_at' => now(),
            ]);
        });
    }

    /** 明确拒绝且未出站：释放预留并返回固定失败，同键可重新提交。 */
    public function rejected(string $message, int $status = 400): array
    {
        $receipt = ['status' => $status, 'msg' => $message, 'data' => []];
        if ($this->claimId !== null) {
            try {
                // 明确拒绝且没有副作用：释放出站前预留，同键修正后可以重新提交。
                DB::table(self::TABLE)->where('id', $this->claimId)->whereNull('receipt')->delete();
            } catch (\Throwable) {
                Log::warning('财务本地代理控制预留释放失败', ['request_id' => $this->claimId]);
            }
            $this->claimId = null;
        }

        return $receipt;
    }

    /** 仅保存本层固定的受理提示。严禁传入主控原始回包或请求参数。 */
    public function accepted(string $message, bool $operating = false, int $status = 200): array
    {
        $receipt = ['status' => $status, 'msg' => $message, 'data' => $operating ? ['power_status' => 'operating'] : []];
        try {
            DB::table(self::TABLE)->where('id', $this->claimId)->whereNull('receipt')
                ->update(['receipt' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
        } catch (\Throwable) {
            // 预留记录仍在。即使回执写入失败也不把已受理的操作误报为未提交。
            Log::warning('财务本地代理控制回执保存失败', ['request_id' => $this->claimId]);
        }

        return $receipt;
    }
}
