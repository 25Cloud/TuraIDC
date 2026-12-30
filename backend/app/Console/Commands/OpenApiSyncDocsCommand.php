<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use Illuminate\Console\Command;

/**
 * 扫描 main 当前真实 /api/v2/open 路由，同步到 API 文档草稿。
 * 只写草稿，不发布；发布需管理员显式操作。
 */
final class OpenApiSyncDocsCommand extends Command
{
    protected $signature = 'openapi:sync-docs {--dry-run : 只预览路由差异，不写入草稿}';

    protected $description = '扫描开放接口路由并同步 API 文档草稿';

    public function handle(OpenApiDocumentationService $docs): int
    {
        if ($this->option('dry-run')) {
            $result = $docs->scanPreview();
            $this->line('路由总数：'.$result['routes']);
            foreach ($result['counts'] as $name => $count) {
                $this->line($name.'：'.$count);
            }

            return self::SUCCESS;
        }
        $result = $docs->syncDraft();
        $this->line(sprintf(
            '草稿已同步：revision=%d，新增=%d，变更=%d，缺失=%d，路由总数=%d',
            $result['revision'],
            $result['inserted'],
            $result['changed'],
            $result['missing'],
            $result['total']
        ));

        return self::SUCCESS;
    }
}
