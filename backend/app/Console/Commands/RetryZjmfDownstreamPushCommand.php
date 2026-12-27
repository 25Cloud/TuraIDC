<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\ZjmfUpstreamBinding;
use App\Services\ZjmfUpstream\DownstreamDelivery;
use Illuminate\Console\Command;

final class RetryZjmfDownstreamPushCommand extends Command
{
    protected $signature = 'zjmf:retry-push {--binding= : 指定待补发的绑定编号，允许人工重试}';

    protected $description = '补发已到重试时间的魔方下游状态通知';

    public function handle(): int
    {
        $option = $this->option('binding');
        $manual = $option !== null;
        if ($manual && (! ctype_digit((string) $option) || (int) $option <= 0)) {
            $this->error('绑定编号须为正整数');

            return self::FAILURE;
        }

        $key = 'payload->'.DownstreamDelivery::KEY.'->';
        $query = ZjmfUpstreamBinding::query()
            ->whereNotNull('service_id')
            ->where('downstream_url', '!=', '');
        if ($manual) {
            $query->whereKey((int) $option)->whereIn($key.'status', ['retry', 'manual']);
        } else {
            $query->where($key.'status', 'retry')->where($key.'next_at', '<=', now()->getTimestamp());
        }

        $count = 0;
        foreach ($query->orderBy($key.'next_at')->orderBy('id')->limit(100)->get() as $binding) {
            $rawPayload = $binding->getAttribute('payload');
            $payload = is_array($rawPayload) ? $rawPayload : [];
            $record = is_array($payload[DownstreamDelivery::KEY] ?? null) ? $payload[DownstreamDelivery::KEY] : [];
            $type = (string) ($record['type'] ?? '');
            $event = (string) ($record['event'] ?? '');
            if ($type === '' || $event === '') {
                continue;
            }

            PushServiceToZjmfDownstreamJob::dispatch(
                (int) $binding->service_id,
                $type,
                $event,
                (int) $binding->id,
                $manual
            );
            $count++;
        }

        $this->info("已提交 {$count} 个补发任务");

        return self::SUCCESS;
    }
}
