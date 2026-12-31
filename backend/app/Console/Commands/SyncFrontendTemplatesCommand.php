<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\System\FrontendTemplateRuntimeService;
use App\Support\FrontendTemplateRegistry;
use Illuminate\Console\Command;

/**
 * 按后台全局配置同步前端运行时软链（可指定端）。
 *
 * 部署脚本在构建完全部模板后调用；后台保存模板设置时也会即时调用同一服务。
 */
class SyncFrontendTemplatesCommand extends Command
{
    protected $signature = 'frontend:templates:sync {surface? : 只同步指定端（www / console）}';

    protected $description = '按后台模板配置切换前端运行时 current 软链';

    public function handle(FrontendTemplateRuntimeService $runtime): int
    {
        $surface = $this->argument('surface');
        $surface = is_string($surface) && trim($surface) !== '' ? trim($surface) : null;

        try {
            $active = $runtime->sync($surface);
        } catch (\Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($active as $key => $templateId) {
            $this->line(sprintf('  %s: %s (%s)', $key, $templateId, $runtime->currentPath($key)));
        }

        $this->components->info('前端模板运行时软链已同步');

        return self::SUCCESS;
    }
}
