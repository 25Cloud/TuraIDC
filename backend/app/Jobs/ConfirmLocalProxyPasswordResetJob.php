<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\ZjmfUpstream\LocalProxySystemService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** 只复查已受理的改密或重装，不携带凭据，也不重发控制指令。 */
final class ConfirmLocalProxyPasswordResetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    // 覆盖旧主控的登录、读请求和鉴权刷新，仍短于队列的最小重试间隔。
    public int $timeout = 200;

    private const RETRY_DELAYS = [30, 60, 120, 120];

    public function __construct(public int $userId, public int $serviceId, public string $requestId)
    {
        $this->afterCommit();
    }

    public function handle(LocalProxySystemService $system): void
    {
        try {
            if ($system->recheckPassword($this->userId, $this->serviceId, $this->requestId)) {
                return;
            }
        } catch (Throwable) {
            // 主控错误可能复述连接信息，不把原始异常交给日志或失败队列。
        }

        $delay = self::RETRY_DELAYS[$this->attempts() - 1] ?? null;
        if ($delay !== null) {
            $this->release($delay);
        }
    }
}
