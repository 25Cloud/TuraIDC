<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * OpenAPI 自动化历史安全清理：默认不删/dry-run、只删超期终态、保护 active/queue/recent，
 * 有效保留窗口可配置，结构化审计日志只含统计与 trace_id。
 */
final class OpenApiAutomationPruneTest extends TestCase
{
    use DatabaseTransactions;

    /** @return list<string> */
    private function auditKeys(): array
    {
        return [
            'trace_id', 'command', 'days', 'effective_days', 'min_retention_days',
            'dry_run', 'retain_all', 'deleted_batches', 'deleted_deliveries', 'deleted_total',
            'candidate_batches', 'candidate_deliveries', 'retained_batches', 'retained_deliveries',
            'active_batches', 'active_deliveries', 'recent_terminal_deliveries',
        ];
    }

    public function test_default_without_days_deletes_nothing_and_logs_audit(): void
    {
        $old = now()->subDays(40)->toDateTimeString();
        $recent = now()->subDays(2)->toDateTimeString();
        $oldFinished = $this->insertBatch('finished', ['accepted', 'failed', 'unknown', 'cancelled'], $old, $old, $old);
        $oldCompleted = $this->insertBatch('completed', ['accepted'], $old, $old, $old);
        $oldCancelled = $this->insertBatch('cancelled', ['cancelled'], $old, $old, $old);
        $oldFailed = $this->insertBatch('failed', ['failed'], $old, $old, $old);
        $pendingItem = $this->insertBatch('finished', ['accepted', 'pending'], $old, $old, $old);
        $queued = $this->insertBatch('queued', ['pending'], null, $old, $old);
        $running = $this->insertBatch('running', ['running'], null, $old, $old);
        $recentBatch = $this->insertBatch('finished', ['accepted'], $recent, $recent, $recent);
        $noFinishedAt = $this->insertBatch('finished', ['accepted'], null, $old, $old);

        $oldDelivered = $this->insertDelivery('delivered', $old, $old);
        $oldFailedDelivery = $this->insertDelivery('failed', $old, $old);
        $oldCancelledDelivery = $this->insertDelivery('cancelled', $old, $old);
        $oldUnknown = $this->insertDelivery('unknown', $old, $old);
        $oldQueued = $this->insertDelivery('queued', $old, $old);
        $oldSending = $this->insertDelivery('sending', $old, $old);
        $recentDelivery = $this->insertDelivery('delivered', $recent, $recent);
        $recentActivityFailed = $this->insertDelivery('failed', now()->subHour()->toDateTimeString(), $old);
        $totalBatches = (int) DB::table('open_api_batches')->count();
        $totalDeliveries = (int) DB::table('open_api_deliveries')->count();

        Log::spy();
        $this->artisan('openapi:prune-automation')->assertSuccessful();

        $this->assertSame($totalBatches, (int) DB::table('open_api_batches')->count());
        $this->assertSame($totalDeliveries, (int) DB::table('open_api_deliveries')->count());
        foreach ([$oldFinished, $oldCompleted, $oldCancelled, $oldFailed, $pendingItem, $queued, $running, $recentBatch, $noFinishedAt] as $id) {
            $this->assertDatabaseHas('open_api_batches', ['id' => $id]);
        }
        foreach ([$oldDelivered, $oldFailedDelivery, $oldCancelledDelivery, $oldUnknown, $oldQueued, $oldSending, $recentDelivery, $recentActivityFailed] as $id) {
            $this->assertDatabaseHas('open_api_deliveries', ['id' => $id]);
        }
        Log::shouldHaveReceived('info', function (string $message, array $context) use ($totalBatches, $totalDeliveries): bool {
            return $message === 'open_api_automation.prune'
                && array_keys($context) === $this->auditKeys()
                && is_string($context['trace_id']) && preg_match('/\A[0-9a-f-]{36}\z/', $context['trace_id']) === 1
                && $context['command'] === 'openapi:prune-automation'
                && $context['days'] === 0
                && $context['effective_days'] === 0
                && $context['min_retention_days'] === 0
                && $context['dry_run'] === true
                && $context['retain_all'] === true
                && $context['deleted_batches'] === 0
                && $context['deleted_deliveries'] === 0
                && $context['deleted_total'] === 0
                && $context['candidate_batches'] === 0
                && $context['candidate_deliveries'] === 0
                && $context['retained_batches'] === $totalBatches
                && $context['retained_deliveries'] === $totalDeliveries
                && $context['active_batches'] === 3
                && $context['active_deliveries'] === 2;
        })->once();
    }

    public function test_explicit_dry_run_reports_candidates_without_deleting(): void
    {
        $old = now()->subDays(40)->toDateTimeString();
        $recent = now()->subDays(2)->toDateTimeString();
        $oldBatch = $this->insertBatch('finished', ['accepted', 'cancelled'], $old, $old, $old);
        $queuedBatch = $this->insertBatch('queued', ['pending'], null, $old, $old);
        $oldDelivery = $this->insertDelivery('delivered', $old, $old);
        $queuedDelivery = $this->insertDelivery('queued', $old, $old);
        $recentDelivery = $this->insertDelivery('delivered', $recent, $recent);
        $totalBatches = (int) DB::table('open_api_batches')->count();
        $totalDeliveries = (int) DB::table('open_api_deliveries')->count();

        Log::spy();
        $this->artisan('openapi:prune-automation', ['--days' => 30, '--dry-run' => true])->assertSuccessful();

        $this->assertSame($totalBatches, (int) DB::table('open_api_batches')->count());
        $this->assertSame($totalDeliveries, (int) DB::table('open_api_deliveries')->count());
        $this->assertDatabaseHas('open_api_batches', ['id' => $oldBatch]);
        $this->assertDatabaseHas('open_api_deliveries', ['id' => $oldDelivery]);
        $this->assertDatabaseHas('open_api_batches', ['id' => $queuedBatch]);
        $this->assertDatabaseHas('open_api_deliveries', ['id' => $queuedDelivery]);
        $this->assertDatabaseHas('open_api_deliveries', ['id' => $recentDelivery]);
        Log::shouldHaveReceived('info', function (string $message, array $context) use ($totalBatches, $totalDeliveries): bool {
            return $message === 'open_api_automation.prune'
                && array_keys($context) === $this->auditKeys()
                && $context['command'] === 'openapi:prune-automation'
                && $context['days'] === 30
                && $context['effective_days'] === 30
                && $context['dry_run'] === true
                && $context['retain_all'] === false
                && $context['candidate_batches'] === 1
                && $context['candidate_deliveries'] === 1
                && $context['deleted_batches'] === 0
                && $context['deleted_deliveries'] === 0
                && $context['deleted_total'] === 0
                && $context['retained_batches'] === $totalBatches
                && $context['retained_deliveries'] === $totalDeliveries;
        })->once();
    }

    public function test_explicit_days_deletes_only_expired_terminal_records_and_logs_audit(): void
    {
        $old = now()->subDays(40)->toDateTimeString();
        $recent = now()->subDays(2)->toDateTimeString();
        $expiredBatches = [
            $this->insertBatch('finished', ['accepted', 'failed', 'unknown', 'cancelled'], $old, $old, $old),
            $this->insertBatch('completed', ['accepted'], $old, $old, $old),
            $this->insertBatch('cancelled', ['cancelled'], $old, $old, $old),
            $this->insertBatch('failed', ['failed'], $old, $old, $old),
        ];
        $protectedBatches = [
            $this->insertBatch('finished', ['accepted', 'pending'], $old, $old, $old),
            $this->insertBatch('finished', ['accepted', 'running'], $old, $old, $old),
            $this->insertBatch('queued', ['pending'], null, $old, $old),
            $this->insertBatch('running', ['running'], null, $old, $old),
            $this->insertBatch('pending', ['pending'], $old, $old, $old),
            $this->insertBatch('finished', ['accepted'], $old, $recent, $recent),
            $this->insertBatch('finished', ['accepted'], $recent, $recent, $recent),
            $this->insertBatch('finished', ['accepted'], null, $old, $old),
        ];
        $expiredDeliveries = [
            $this->insertDelivery('delivered', $old, $old),
            $this->insertDelivery('failed', $old, $old),
            $this->insertDelivery('cancelled', $old, $old),
            $this->insertDelivery('unknown', $old, $old),
            $this->insertDelivery('delivered', null, $old),
        ];
        $protectedDeliveries = [
            $this->insertDelivery('queued', $old, $old),
            $this->insertDelivery('sending', $old, $old),
            $this->insertDelivery('pending', $old, $old),
            $this->insertDelivery('delivered', $recent, $recent),
            $this->insertDelivery('failed', now()->subHour()->toDateTimeString(), $old),
        ];
        $totalBatches = (int) DB::table('open_api_batches')->count();
        $totalDeliveries = (int) DB::table('open_api_deliveries')->count();
        $expectedDeletedBatches = 4;
        $expectedDeletedDeliveries = 5;

        Log::spy();
        $this->artisan('openapi:prune-automation', ['--days' => 30])->assertSuccessful();

        $this->assertSame($totalBatches - $expectedDeletedBatches, (int) DB::table('open_api_batches')->count());
        $this->assertSame($totalDeliveries - $expectedDeletedDeliveries, (int) DB::table('open_api_deliveries')->count());
        foreach ($expiredBatches as $id) {
            $this->assertDatabaseMissing('open_api_batches', ['id' => $id]);
        }
        foreach ($expiredDeliveries as $id) {
            $this->assertDatabaseMissing('open_api_deliveries', ['id' => $id]);
        }
        foreach ($protectedBatches as $id) {
            $this->assertDatabaseHas('open_api_batches', ['id' => $id]);
        }
        foreach ($protectedDeliveries as $id) {
            $this->assertDatabaseHas('open_api_deliveries', ['id' => $id]);
        }
        $this->assertSame(3, (int) DB::table('open_api_batches')->whereIn('status', ['queued', 'running', 'pending'])->count());
        $this->assertSame(3, (int) DB::table('open_api_deliveries')->whereIn('status', ['queued', 'sending', 'pending'])->count());
        Log::shouldHaveReceived('info', function (string $message, array $context) use (
            $totalBatches,
            $totalDeliveries,
            $expectedDeletedBatches,
            $expectedDeletedDeliveries
        ): bool {
            return $message === 'open_api_automation.prune'
                && array_keys($context) === $this->auditKeys()
                && is_string($context['trace_id']) && preg_match('/\A[0-9a-f-]{36}\z/', $context['trace_id']) === 1
                && $context['command'] === 'openapi:prune-automation'
                && $context['days'] === 30
                && $context['effective_days'] === 30
                && $context['min_retention_days'] === 0
                && $context['dry_run'] === false
                && $context['retain_all'] === false
                && $context['deleted_batches'] === $expectedDeletedBatches
                && $context['deleted_deliveries'] === $expectedDeletedDeliveries
                && $context['deleted_total'] === $expectedDeletedBatches + $expectedDeletedDeliveries
                && $context['candidate_batches'] === $expectedDeletedBatches
                && $context['candidate_deliveries'] === $expectedDeletedDeliveries
                && $context['retained_batches'] === $totalBatches - $expectedDeletedBatches
                && $context['retained_deliveries'] === $totalDeliveries - $expectedDeletedDeliveries
                && $context['active_batches'] === 4
                && $context['active_deliveries'] === 3
                && $context['recent_terminal_deliveries'] === 2;
        })->once();
    }

    public function test_min_retention_window_is_configurable_and_protects_recent_event_ids(): void
    {
        $age = now()->subDays(10)->toDateTimeString();
        $batchId = $this->insertBatch('finished', ['accepted'], $age, $age, $age);
        $deliveryId = $this->insertDelivery('delivered', $age, $age);

        // 有效保留窗口 = max(days=3, min=15) = 15 天：10 天前的终态仍保留，保护 event_id 防重窗口。
        $this->artisan('openapi:prune-automation', ['--days' => 3, '--min-retention-days' => 15])->assertSuccessful();
        $this->assertDatabaseHas('open_api_batches', ['id' => $batchId]);
        $this->assertDatabaseHas('open_api_deliveries', ['id' => $deliveryId]);

        // 下限设为 0 后按 --days=3 实际清理 10 天前的终态。
        $this->artisan('openapi:prune-automation', ['--days' => 3, '--min-retention-days' => 0])->assertSuccessful();
        $this->assertDatabaseMissing('open_api_batches', ['id' => $batchId]);
        $this->assertDatabaseMissing('open_api_deliveries', ['id' => $deliveryId]);
        $this->assertSame(0, (int) DB::table('open_api_batches')->count());
        $this->assertSame(0, (int) DB::table('open_api_deliveries')->count());
    }

    public function test_invalid_arguments_and_zero_days_delete_nothing(): void
    {
        $old = now()->subDays(40)->toDateTimeString();
        $batchId = $this->insertBatch('finished', ['accepted'], $old, $old, $old);
        $deliveryId = $this->insertDelivery('delivered', $old, $old);

        $this->artisan('openapi:prune-automation', ['--days' => '-1'])->assertFailed();
        $this->artisan('openapi:prune-automation', ['--days' => 'not-a-number'])->assertFailed();
        $this->artisan('openapi:prune-automation', ['--days' => 30, '--min-retention-days' => '-2'])->assertFailed();
        $this->assertDatabaseHas('open_api_batches', ['id' => $batchId]);
        $this->assertDatabaseHas('open_api_deliveries', ['id' => $deliveryId]);

        $this->artisan('openapi:prune-automation', ['--days' => 0])->assertSuccessful();
        $this->assertDatabaseHas('open_api_batches', ['id' => $batchId]);
        $this->assertDatabaseHas('open_api_deliveries', ['id' => $deliveryId]);
    }

    /**
     * @param  list<string>  $itemStatuses
     */
    private function insertBatch(string $status, array $itemStatuses, ?string $finishedAt, ?string $updatedAt, ?string $createdAt = null): int
    {
        $items = [];
        foreach ($itemStatuses as $index => $itemStatus) {
            $items[] = ['service_id' => $index + 1, 'status' => $itemStatus, 'invoice_id' => null];
        }

        return (int) DB::table('open_api_batches')->insertGetId([
            'user_id' => 99001,
            'api_key_id' => 99001,
            'action' => 'batch_power',
            'argument' => 'on',
            'ip_address' => '203.0.113.10',
            'status' => $status,
            'items' => json_encode($items, JSON_THROW_ON_ERROR),
            'finished_at' => $finishedAt,
            'created_at' => $createdAt ?? now(),
            'updated_at' => $updatedAt,
        ]);
    }

    private function insertDelivery(string $status, ?string $updatedAt, ?string $createdAt = null): int
    {
        return (int) DB::table('open_api_deliveries')->insertGetId([
            'webhook_id' => 99001,
            'event_id' => (string) Str::uuid(),
            'event' => 'invoice.paid',
            'resource_id' => random_int(1000000, 999999999),
            'occurred_at' => $createdAt ?? now(),
            'status' => $status,
            'attempts' => 0,
            'http_status' => null,
            'next_attempt_at' => $status === 'queued' ? now()->subHour() : null,
            'created_at' => $createdAt ?? now(),
            'updated_at' => $updatedAt,
        ]);
    }
}
