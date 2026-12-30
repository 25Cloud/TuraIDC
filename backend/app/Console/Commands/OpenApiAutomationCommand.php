<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\OpenApi\OpenBatchService;
use App\Services\OpenApi\OpenWebhookDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * 开放接口批处理与 Webhook 的独立后台消费进程。
 *
 * 使用短封装命令独立运行，避免长批量任务阻塞心跳/常规队列；锁保证同一时刻
 * 只有一个 worker，任务/投递状态本身提供崩溃恢复与防重边界。
 */
final class OpenApiAutomationCommand extends Command
{
    protected $signature = 'open-api:automation';

    protected $description = '逐台执行开放接口批量任务，收集并投递已订阅事件';

    public function handle(OpenBatchService $batches, OpenWebhookDispatcher $hooks): int
    {
        $lock = Cache::lock('open:automation:worker', 600);
        if (! $lock->get()) {
            return self::SUCCESS;
        }

        try {
            $batches->drain();
            $hooks->collect();
            $hooks->deliver();
            Cache::put('open:automation:last-run', now()->toIso8601String(), 600);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
