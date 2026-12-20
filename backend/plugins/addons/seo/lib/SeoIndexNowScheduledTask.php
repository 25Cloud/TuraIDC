<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\Seo\Lib;

use App\Services\Automation\Heartbeat\Contracts\ScheduledTask;
use App\Services\Automation\Heartbeat\Data\TaskContext;
use App\Services\Automation\Heartbeat\ScheduleRule;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use Illuminate\Support\Facades\Log;

/**
 * 每小时的 IndexNow 增量提交。
 *
 * 走插件清单声明（info.extra.scheduled_tasks），核心不需要知道这个插件装没装：
 * 插件停用时任务自动消失，不会留下每天「命令不存在」的失败记录。
 */
final class SeoIndexNowScheduledTask implements ScheduledTask
{
    public const KEY = 'addons-seo-indexnow';

    public const DOMAIN = 'addons';

    public const SLUG = 'seo';

    public function __construct(
        private readonly PluginRuntimeRegistry $registry,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'SEO 收录加速（IndexNow 增量提交）';
    }

    public function description(): string
    {
        return '扫描最近变更的商品与公告/帮助页面，把规范地址推送给 IndexNow 参与引擎（Bing / Yandex / Seznam 等）。';
    }

    public function category(): string
    {
        return '功能扩展';
    }

    public function triggers(): array
    {
        // 4 个心跳 ≈ 1 小时；搜索引擎侧本来也不需要更细
        return [ScheduleRule::everyTicks(4)];
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(TaskContext $context): array
    {
        try {
            $result = $this->registry->execute(self::DOMAIN, self::SLUG, 'seo.indexnow.submit', [
                'mode' => 'recent',
            ], $context->toLogContext());
        } catch (\Throwable $exception) {
            // 插件被停用时 registry 会抛「插件未安装或未启用」，此时任务本身也不该存在，
            // 这里只记录不抛出，避免污染调度失败记录
            Log::warning('[插件] SEO IndexNow 跳过：'.$exception->getMessage());

            return ['skipped' => true, 'reason' => mb_substr($exception->getMessage(), 0, 120)];
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];

        return [
            'submitted' => (int) ($data['submitted'] ?? 0),
            'ok' => (bool) ($data['ok'] ?? false),
            'mode' => (string) ($data['mode'] ?? 'recent'),
            'source' => $context->source,
        ];
    }

    public function queue(): string
    {
        return (string) config('queue.turaidc_schedule_queue', 'automation');
    }

    public function timeout(): int
    {
        return 300;
    }

    public function lockTtlSeconds(): int
    {
        return 600;
    }

    public function manualTriggerable(): bool
    {
        return true;
    }
}
