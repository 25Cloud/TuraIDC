<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Models\Service;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\Supplier\AdminSupplierBalanceNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * PENDING 服务对账：
 *
 * 生产上有大量 status=0 的服务实例停在 PENDING，归因三类：
 * 1. 订单已取消但服务从未跟进置 CANCELLED（纯脏数据，批量收敛）；
 * 2. 订单已支付但服务 PENDING（收了钱没交付，必须逐个回查上游补交付或转人工）；
 * 3. 订单 PROCESSING 且服务有上游绑定的（开通竞态：上游可能已建机）。
 *
 * 本命令只做两类写操作：
 * - 分类一：订单 CANCELLED 且无任何上游绑定/checkpoint 的服务 → CANCELLED；
 * - 分类二/三：把带上游绑定的 PENDING 服务交给 ServiceStatusSyncService 回查上游，
 *   上游 Active 则照常升 ACTIVE 并回填 expires_at，上游没有则保持 PENDING 留待人工。
 * dry-run（默认）只输出分类与清单，不做任何写操作。
 */
class ReconcilePendingServicesCommand extends Command
{
    protected $signature = 'services:reconcile-pending
        {--execute : 执行写操作；缺省 dry-run 只报告}
        {--limit=500 : 每轮最多处理多少条 PENDING 服务}
        {--service-ids= : 逗号分隔的服务 ID，仅处理指定服务}';

    protected $description = '对账 PENDING 服务实例：收敛已取消订单的孤儿服务，回查带上游绑定的付费服务';

    public function handle(ServiceStatusSyncService $statusSyncService, AdminSupplierBalanceNotifier $notifier): int
    {
        $query = Service::query()
            ->where('status', ServiceStatus::PENDING)
            ->orderBy('id');

        $idsRaw = trim((string) $this->option('service-ids'));
        if ($idsRaw !== '') {
            $ids = array_filter(array_map('intval', explode(',', $idsRaw)));
            if ($ids === []) {
                $this->error('--service-ids 参数格式错误');

                return self::INVALID;
            }
            $query->whereIn('id', $ids);
        }

        $services = $query->limit(max(1, (int) $this->option('limit')))->get();

        if ($services->isEmpty()) {
            $this->info('没有需要对账的 PENDING 服务');

            return self::SUCCESS;
        }

        $orderStatuses = DB::table('orders')
            ->whereIn('id', $services->pluck('order_id')->filter()->unique()->values()->all())
            ->pluck('status', 'id');

        $hasUpstreamBinding = DB::table('service_upstream_bindings')
            ->whereIn('service_id', $services->pluck('id')->all())
            ->whereNotNull('upstream_service_id')
            ->where('upstream_service_id', '<>', '')
            ->pluck('service_id')
            ->flip();

        $orphans = [];
        $needsUpstreamVerdict = [];

        foreach ($services as $service) {
            $orderStatus = (int) ($orderStatuses[$service->order_id] ?? -1);
            $bound = $hasUpstreamBinding->has($service->id)
                || $this->provisionDataHasUpstreamCheckpoint($service);

            // 订单已终结（已取消 / 已退款）且从未走到上游建机：服务只是悬挂，直接收敛。
            // 手工退款（走余额加款、不走退款接口）留下的订单同样会落在这里。
            if (in_array($orderStatus, [OrderStatus::CANCELLED, OrderStatus::REFUNDED], true) && ! $bound) {
                $orphans[] = $service;
                continue;
            }

            if (in_array($orderStatus, [OrderStatus::PAID, OrderStatus::PROCESSING], true)) {
                $needsUpstreamVerdict[] = $service;
            }
        }

        $this->line(sprintf(
            'PENDING 总数 %d：已终结订单（取消/退款）孤儿 %d 条；需回查上游 %d 条（付费 %d / 开通中 %d）',
            $services->count(),
            count($orphans),
            count($needsUpstreamVerdict),
            count(array_filter($needsUpstreamVerdict, fn (Service $s) => (int) $orderStatuses[$s->order_id] === OrderStatus::PAID)),
            count(array_filter($needsUpstreamVerdict, fn (Service $s) => (int) $orderStatuses[$s->order_id] === OrderStatus::PROCESSING)),
        ));

        if ($orphans !== []) {
            $this->line('-- 已取消订单孤儿清单 --');
            foreach (array_slice($orphans, 0, 20) as $service) {
                $this->line('  svc=' . $service->id . ' order=' . $service->order_id);
            }
        }

        if ($needsUpstreamVerdict !== []) {
            $this->line('-- 需回查上游清单 --');
            foreach ($needsUpstreamVerdict as $service) {
                $this->line('  svc=' . $service->id . ' order=' . $service->order_id . '/' . $orderStatuses[$service->order_id]);
            }
        }

        $execute = (bool) $this->option('execute');

        if (! $execute) {
            $this->warn('dry-run：未做任何写操作。确认无误后加 --execute 执行。');

            return self::SUCCESS;
        }

        if ($orphans !== []) {
            $orphanIds = array_map(fn (Service $s) => (int) $s->id, $orphans);
            Service::query()->whereIn('id', $orphanIds)->update([
                'status' => ServiceStatus::CANCELLED,
                'updated_at' => now(),
            ]);
            Log::info('[服务对账] 已取消订单的孤儿 PENDING 服务批量置为 CANCELLED', [
                'service_ids' => $orphanIds,
            ]);
            $this->info('孤儿服务已置 CANCELLED：' . count($orphanIds));
        }

        $manualCount = count($needsUpstreamVerdict);

        if ($manualCount > 0) {
            $summary = $statusSyncService->syncServices(new EloquentCollection($needsUpstreamVerdict));
            Log::info('[服务对账] 带上游绑定的付费/开通中服务已回查上游', $summary);
            $this->line(sprintf(
                '上游回查完成：scanned=%d synced=%d failed=%d skipped=%d',
                $summary['scanned'],
                $summary['synced'],
                $summary['failed'],
                $summary['skipped'],
            ));

            // 只有「存在需人工关注」时才发管理员提醒：全绿不打扰，孤儿自动收敛不算事。
            $failedCount = (int) ($summary['failed'] ?? 0);
            if ($manualCount > 0 || $failedCount > 0) {
                try {
                    $notifier->notifyServiceReconcile([
                        'orphan_count' => count($orphans),
                        'manual_count' => $manualCount,
                        'failed_count' => $failedCount,
                    ]);
                } catch (\Throwable $exception) {
                    Log::warning('[服务对账] 管理员提醒发送失败', ['message' => $exception->getMessage()]);
                }
            }
        }

        return self::SUCCESS;
    }

    private function provisionDataHasUpstreamCheckpoint(Service $service): bool
    {
        $data = $service->provision_data;

        if (! is_array($data)) {
            $decoded = json_decode((string) $data, true);
            $data = is_array($decoded) ? $decoded : [];
        }

        return (int) ($data['upstream_invoice_id'] ?? 0) > 0
            || (int) ($data['upstream_host_id'] ?? 0) > 0
            || (int) ($data['upstream_service_id'] ?? 0) > 0;
    }
}