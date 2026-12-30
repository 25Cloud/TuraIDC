<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 安全清理过期 missing 草稿操作。
 *
 * 默认（未传 --days 或 0）保留全部；只清理超期且 sync_state=missing 的草稿行。
 * 永不物理删除 api_doc_releases 发布版本、checksum 快照或发布历史。
 */
final class OpenApiPruneDocsCommand extends Command
{
    protected $signature = 'openapi:prune-docs
        {--days= : 仅清理超过该天数且处于 missing 的草稿操作；不传或 0 表示保留全部}';

    protected $description = '清理超期 missing 的 API 文档草稿操作（发布版本/历史永不删除）';

    public function handle(OpenApiDocumentationService $docs): int
    {
        $raw = $this->option('days');
        if ($raw === null || $raw === '') {
            $days = 0;
        } elseif (filter_var($raw, FILTER_VALIDATE_INT) === false || (int) $raw < 0) {
            $this->error('--days 必须是非负整数');

            return self::FAILURE;
        } else {
            $days = (int) $raw;
        }
        $result = $docs->pruneMissingDrafts($days);
        $this->line(sprintf(
            '文档草稿清理完成：days=%d，deleted=%d，revision=%d，retained_releases=%s',
            (int) $result['days'],
            (int) $result['deleted'],
            (int) $result['revision'],
            (string) $result['releases_retained']
        ));
        if ($result['retain_all'] ?? false) {
            $this->line('未指定 --days，已保留全部草稿与发布版本。');
        }
        // CLI 没有管理员 actor：写结构化审计日志（固定事件名+可关联 trace_id），
        // 仅记录清理统计，不写密钥、请求体或用户敏感信息。keep-all/0 也留痕但简洁。
        Log::info('open_api_docs.prune', [
            'trace_id' => (string) Str::uuid(),
            'command' => 'openapi:prune-docs',
            'days' => (int) $result['days'],
            'deleted' => (int) $result['deleted'],
            'revision' => (int) $result['revision'],
            'releases_kept' => (int) $result['releases_retained'],
            'releases_deleted' => 0,
            'retain_all' => (bool) ($result['retain_all'] ?? false),
        ]);

        return self::SUCCESS;
    }
}
