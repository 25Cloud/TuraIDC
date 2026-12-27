<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Service;
use App\Services\ZjmfUpstream\DownstreamDelivery;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * 向魔方财务下游推送服务状态（/api/host/sync）。
 *
 * 独立队列任务而不是在生命周期方法里同步请求：推送是旁路通知，
 * 下游不可达时不应拖慢开通/暂停/续费，也不应让主流程失败。
 *
 * HTTP 失败按绑定状态机持久化，可重试失败由本任务释放到队列按 60/300/900 秒退避，
 * 因此一个任务可以跨多次队列唤醒；超过轮次后转人工补偿，不再自动释放。
 */
class PushServiceToZjmfDownstreamJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 10;

    public int $timeout = 90;

    public int $backoff = 30;

    public ?string $event = null;

    public ?int $bindingId = null;

    public bool $manual = false;

    public function __construct(
        public int $serviceId,
        public string $type = '',
        ?string $event = null,
        ?int $bindingId = null,
        bool $manual = false,
    ) {
        $this->event = $event ?? DownstreamDelivery::eventId();
        $this->bindingId = $bindingId;
        $this->manual = $manual;
        $this->afterCommit();
    }

    public function handle(ZjmfDownstreamPushService $push): void
    {
        $service = Service::query()->find($this->serviceId);
        if (! $service instanceof Service) {
            return;
        }

        $event = $this->event ??= DownstreamDelivery::eventId();
        $push->pushForService($service, $this->type, $event, $this->bindingId, $this->manual);

        // HTTP 失败已被状态机持久化；只有仍处于 retry 的绑定才释放队列，避免热循环。
        $delay = $push->retryDelaySeconds($service, $event, $this->bindingId);
        if ($delay !== null) {
            $this->release(max(1, $delay));
        }
    }

    public function failed(\Throwable $exception): void
    {
        // 推送失败不影响主流程，仅留痕：下游仍可通过 host/header 主动同步兜底
        Log::warning('[zjmf-upstream] 下游状态推送任务失败', [
            'service_id' => $this->serviceId,
            'type' => $this->type,
            'message' => $exception->getMessage(),
        ]);
    }
}
