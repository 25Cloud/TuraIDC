<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\OpenApi\OpenAutomationPruner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 清理超期的 OpenAPI 自动化终态历史（批次/投递）。
 *
 * 默认不传 --days 或传 0 时只做安全统计，不物理删除；--dry-run 只报告候选。
 * 只有显式 --days=N（N>0）且未 dry-run 时才删除；所有 queued/running/sending/
 * pending 及非终态 items 永不删除。发布/审计日志只含统计字段和 trace_id。
 */
final class OpenApiPruneAutomationCommand extends Command
{
    protected $signature = 'openapi:prune-automation
        {--days= : 保留天数；不传或 0 表示只统计不删除}
        {--dry-run : 仅计算候选，不物理删除}
        {--min-retention-days=0 : 事件防重窗口最小保留天数，有效保留=max(days,min)}';

    protected $description = '安全清理超期的 OpenAPI 自动化终态批次/投递历史';

    public function handle(OpenAutomationPruner $pruner): int
    {
        $days = $this->parseDaysOption($this->option('days'));
        $minRetentionDays = $this->parseDaysOption($this->option('min-retention-days') ?? '0');
        if ($days === null || $minRetentionDays === null) {
            $this->error('--days 与 --min-retention-days 必须是非负整数');

            return self::FAILURE;
        }

        $result = $pruner->prune(
            $days,
            (bool) $this->option('dry-run'),
            $minRetentionDays
        );
        $this->line(sprintf(
            '自动化历史清理完成：days=%d effective_days=%d dry_run=%s deleted_batches=%d deleted_deliveries=%d retained_batches=%d retained_deliveries=%d',
            (int) $result['days'],
            (int) $result['effective_days'],
            ($result['dry_run'] ?? false) ? 'true' : 'false',
            (int) $result['deleted_batches'],
            (int) $result['deleted_deliveries'],
            (int) $result['retained_batches'],
            (int) $result['retained_deliveries']
        ));
        if ($result['retain_all'] ?? false) {
            $this->line('未提供 --days，默认保留全部自动化历史，仅输出统计。');
        }
        Log::info('open_api_automation.prune', [
            'trace_id' => (string) Str::uuid(),
            'command' => 'openapi:prune-automation',
            'days' => (int) $result['days'],
            'effective_days' => (int) $result['effective_days'],
            'min_retention_days' => (int) $result['min_retention_days'],
            'dry_run' => (bool) $result['dry_run'],
            'retain_all' => (bool) $result['retain_all'],
            'deleted_batches' => (int) $result['deleted_batches'],
            'deleted_deliveries' => (int) $result['deleted_deliveries'],
            'deleted_total' => (int) $result['deleted_total'],
            'candidate_batches' => (int) $result['candidate_batches'],
            'candidate_deliveries' => (int) $result['candidate_deliveries'],
            'retained_batches' => (int) $result['retained_batches'],
            'retained_deliveries' => (int) $result['retained_deliveries'],
            'active_batches' => (int) $result['active_batches'],
            'active_deliveries' => (int) $result['active_deliveries'],
            'recent_terminal_deliveries' => (int) $result['recent_terminal_deliveries'],
        ]);

        return self::SUCCESS;
    }

    private function parseDaysOption(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return 0;
        }
        $value = trim((string) $raw);
        if ($value === '') {
            return 0;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
            return null;
        }

        return (int) $value;
    }
}
