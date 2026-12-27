<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\ZjmfUpstream\DownstreamLifecycleService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 下游主控操作结果未知后的只读复核任务。
 *
 * 当暂停 / 恢复 / 删除已向主控下发但结果未知（超时、连接中断、无法确认状态）时，
 * DownstreamLifecycleService 会留下 zjmf_pending_lifecycle 标记并派发本任务：
 * 只读核对主控实际状态与待确认标记，确认成功则完成本地状态投影并清理标记；
 * 仍未知按有限退避重新入队。复核路径绝不重发 suspend / unsuspend / terminate
 * 等原始动作；标记已被新一轮操作替换、复核参数不匹配或绑定变更时放弃自动复核，
 * 保留标记供人工 / 下游处理。
 */
class ConfirmDownstreamLifecycleJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** 复核最多执行 5 次，之后保留待确认标记等待人工 / 下游复核 */
    public const MAX_ATTEMPTS = 5;

    /**
     * 退避计划（秒）：首次派发延迟 15 秒；其后每次复核仍未知时，
     * 按第 N 次运行取 DELAY_SECONDS[N]（30/60/120/300）退避。
     */
    public const DELAY_SECONDS = [15, 30, 60, 120, 300];

    public int $tries = self::MAX_ATTEMPTS;

    public function __construct(
        public int $serviceId,
        public string $requestId,
        public string $requestedAction = '',
        public string $markerHash = '',
        public string $requestedAt = '',
    ) {
        $this->afterCommit();
    }

    /** 首次派发延迟（秒）。 */
    public static function initialDelaySeconds(): int
    {
        return self::DELAY_SECONDS[0];
    }

    /** 第 $attempts 次运行后下一次复核的延迟（秒）；null 表示到达上限，不再重试。 */
    public function retryDelaySeconds(int $attempts): ?int
    {
        if ($attempts >= self::MAX_ATTEMPTS) {
            return null;
        }

        return self::DELAY_SECONDS[$attempts] ?? null;
    }

    public function handle(DownstreamLifecycleService $lifecycle): void
    {
        try {
            $done = $lifecycle->recheck($this->serviceId, $this->requestId, $this->requestedAction, $this->markerHash);
        } catch (Throwable $exception) {
            Log::warning('[zjmf-upstream] 下游主控操作复核失败', [
                'service_id' => $this->serviceId,
                'request_id' => $this->requestId,
                'requested_action' => $this->requestedAction,
                'attempt' => $this->attempts(),
                'message' => $exception->getMessage(),
            ]);
            $done = false;
        }

        if ($done) {
            return;
        }

        $delay = $this->retryDelaySeconds($this->attempts());
        if ($delay === null) {
            Log::warning('[zjmf-upstream] 下游主控操作复核到达上限，待确认标记保留，请人工或下游复核', [
                'service_id' => $this->serviceId,
                'request_id' => $this->requestId,
                'requested_action' => $this->requestedAction,
                'requested_at' => $this->requestedAt,
            ]);

            return;
        }

        $this->release($delay);
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('[zjmf-upstream] 下游主控操作复核任务失败，待确认标记保留', [
            'service_id' => $this->serviceId,
            'request_id' => $this->requestId,
            'requested_action' => $this->requestedAction,
            'message' => $exception->getMessage(),
        ]);
    }
}
