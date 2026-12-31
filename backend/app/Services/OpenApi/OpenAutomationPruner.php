<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * OpenAPI 自动化历史记录安全清理。
 *
 * 安全边界：
 * - 批次必须 status 为终态、finished_at 非空且超期、updated_at 非空且超期，
 *   并且 JSON items 全部为终态（accepted/failed/unknown/cancelled）；queued/running
 *   或含 pending/running item 的批次永不删除；
 * - 投递必须 status 为终态 delivered/failed/cancelled/unknown 且最近更新时间超期；
 *   queued/sending/pending 永不删除；
 * - 默认不删或 dry-run；只有显式 --days>0 且未 dry-run 才物理删除；
 * - 有效保留天数 = max(--days, --min-retention-days)，为事件 event_id 防重窗口提供可配置下限；
 * - 不触碰 open_api_webhooks、API key、账单/服务等其它表；不涉及 Payment。
 */
final class OpenAutomationPruner
{
    public const TERMINAL_BATCH_STATUSES = ['finished', 'completed', 'cancelled', 'failed'];

    public const TERMINAL_ITEM_STATUSES = ['accepted', 'failed', 'unknown', 'cancelled'];

    public const TERMINAL_DELIVERY_STATUSES = ['delivered', 'failed', 'cancelled', 'unknown'];

    /**
     * @return array<string, mixed>
     */
    public function prune(int $days, bool $dryRun = false, int $minRetentionDays = 0): array
    {
        $days = max($days, 0);
        $minRetentionDays = max($minRetentionDays, 0);
        $effectiveDays = $days > 0 ? max($days, $minRetentionDays) : 0;
        $deleteEnabled = $days > 0 && ! $dryRun;
        $resultDryRun = $dryRun || $days <= 0;

        return DB::transaction(function () use ($days, $minRetentionDays, $effectiveDays, $deleteEnabled, $resultDryRun): array {
            $cutoff = $effectiveDays > 0 ? now()->subDays($effectiveDays) : null;
            $totalBatches = (int) DB::table('open_api_batches')->count();
            $totalDeliveries = (int) DB::table('open_api_deliveries')->count();
            $terminalDeliveries = (int) DB::table('open_api_deliveries')
                ->whereIn('status', self::TERMINAL_DELIVERY_STATUSES)->count();
            $activeBatches = (int) DB::table('open_api_batches')
                ->where(function ($query): void {
                    $query->whereNotIn('status', self::TERMINAL_BATCH_STATUSES)
                        ->orWhereNull('finished_at');
                })->count();
            $activeDeliveries = (int) DB::table('open_api_deliveries')
                ->whereNotIn('status', self::TERMINAL_DELIVERY_STATUSES)->count();

            $batchIds = [];
            $deliveryIds = [];
            if ($cutoff !== null) {
                $batchQuery = DB::table('open_api_batches')
                    ->whereIn('status', self::TERMINAL_BATCH_STATUSES)
                    ->whereNotNull('finished_at')
                    ->where('finished_at', '<', $cutoff)
                    ->where(function ($query) use ($cutoff): void {
                        $query->whereNull('updated_at')->orWhere('updated_at', '<', $cutoff);
                    });
                if ($deleteEnabled) {
                    $batchQuery->lockForUpdate();
                }
                foreach ($batchQuery->get(['id', 'status', 'finished_at', 'updated_at', 'items']) as $row) {
                    if (! $this->allItemsTerminal((string) $row->items)) {
                        continue;
                    }
                    $batchIds[] = (int) $row->id;
                }

                $deliveryQuery = DB::table('open_api_deliveries')
                    ->whereIn('status', self::TERMINAL_DELIVERY_STATUSES)
                    ->where(function ($query) use ($cutoff): void {
                        $query->where('updated_at', '<', $cutoff)
                            ->orWhere(function ($sub) use ($cutoff): void {
                                $sub->whereNull('updated_at')->where('created_at', '<', $cutoff);
                            });
                    });
                if ($deleteEnabled) {
                    $deliveryQuery->lockForUpdate();
                }
                foreach ($deliveryQuery->get(['id']) as $row) {
                    $deliveryIds[] = (int) $row->id;
                }
            }

            $deletedBatches = 0;
            $deletedDeliveries = 0;
            if ($deleteEnabled) {
                foreach (array_chunk($batchIds, 500) as $chunk) {
                    $deletedBatches += DB::table('open_api_batches')
                        ->whereIn('id', $chunk)
                        ->whereIn('status', self::TERMINAL_BATCH_STATUSES)
                        ->delete();
                }
                foreach (array_chunk($deliveryIds, 500) as $chunk) {
                    $deletedDeliveries += DB::table('open_api_deliveries')
                        ->whereIn('id', $chunk)
                        ->whereIn('status', self::TERMINAL_DELIVERY_STATUSES)
                        ->delete();
                }
            }

            return [
                'days' => $days,
                'effective_days' => $effectiveDays,
                'min_retention_days' => $minRetentionDays,
                'dry_run' => $resultDryRun,
                'retain_all' => $days <= 0,
                'candidate_batches' => count($batchIds),
                'candidate_deliveries' => count($deliveryIds),
                'deleted_batches' => $deletedBatches,
                'deleted_deliveries' => $deletedDeliveries,
                'deleted_total' => $deletedBatches + $deletedDeliveries,
                'retained_batches' => $totalBatches - $deletedBatches,
                'retained_deliveries' => $totalDeliveries - $deletedDeliveries,
                'active_batches' => $activeBatches,
                'active_deliveries' => $activeDeliveries,
                'terminal_deliveries' => $terminalDeliveries,
                'recent_terminal_deliveries' => max(0, $terminalDeliveries - count($deliveryIds)),
            ];
        });
    }

    private function allItemsTerminal(string $json): bool
    {
        try {
            $items = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }
        if (! is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (! is_array($item)
                || ! in_array((string) ($item['status'] ?? ''), self::TERMINAL_ITEM_STATUSES, true)) {
                return false;
            }
        }

        return true;
    }
}
