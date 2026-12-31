<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\RefundHoldException;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\Finance\ServiceRefundHoldService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Provisioning\ProvisionService;
use App\Services\Upstream\Contracts\ProvidesConsoleCatalog;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;
use App\Services\Upstream\ProviderResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 上游开通失败孤儿单补偿。
 *
 * 孤儿单特征：service.status=PENDING（开通中）且 provision_data.provision_error 非空、
 * order.status=PROCESSING（已付款处理中），即"已付款未开通"且自动开通链路失败的单。
 *
 * 默认 dry-run：只扫描并告警，不自动重试。--execute 才对 retry_count 未超上限的
 * 孤儿单调用 ProvisionService::retryFailedProvision 重试。
 *
 * 安全说明：上游开通链路 provisionViaUpstream 为"清空购物车→加购→checkout→取 host_id"，
 * 缺少上游幂等键回查；若上次失败发生在 checkout 成功之后，自动重试存在重复开通风险。
 * 因此默认 dry-run + 人工 --execute，把重复开通的决策权交给管理员，由其先核实上游
 * 实际开通状态后再决定是否重试。彻底的幂等改造见审查报告 B-016 残留 P2。
 */
class RetryFailedProvisionCommand extends Command
{
    protected $signature = 'provision:retry-failed
        {--execute : 实际执行重试（默认仅扫描告警）}
        {--limit=50 : 单次最多处理孤儿单数量}
        {--max-retries=3 : 重试次数上限，超过只告警不再重试}
        {--report : 不重试，逐条回查上游真实状态并产出人工决策清单}';

    protected $description = '扫描上游开通失败的孤儿单并按上限重试，默认 dry-run 告警';

    public function handle(ProvisionService $provisionService): int
    {
        $execute = (bool) $this->option('execute');
        $limit = (int) $this->option('limit');
        $maxRetries = (int) $this->option('max-retries');

        $orphans = $this->findOrphans($limit);

        if ((bool) $this->option('report')) {
            $this->reportUpstreamVerdicts($orphans);

            return self::SUCCESS;
        }

        if ($orphans === []) {
            $this->info('未发现上游开通失败孤儿单。');

            return self::SUCCESS;
        }

        $this->warn(sprintf('发现 %d 个上游开通失败孤儿单（模式：%s）', count($orphans), $execute ? '执行重试' : 'dry-run 告警'));

        $rows = array_map(fn (Service $service): array => [
            'service_id' => $service->id,
            'order_id' => $service->order_id,
            'user_id' => $service->user_id,
            'retry_count' => (int) ($service->provision_data['retry_count'] ?? 0),
            'provision_error' => mb_substr((string) ($service->provision_data['provision_error'] ?? ''), 0, 60),
        ], $orphans);

        $this->table(['service_id', 'order_id', 'user_id', 'retry_count', 'provision_error'], $rows);

        $summary = [
            'scanned_at' => now()->toDateTimeString(),
            'mode' => $execute ? 'execute' : 'dry_run',
            'orphan_count' => count($orphans),
            'max_retries' => $maxRetries,
            'services' => $rows,
        ];

        // 用 error 而不是 warning：这些是「已付款但没开通」的单，属于必须有人处理的资金悬挂。
        // 之前写 warning，混在每天几万条日志里根本没人看得到——那 6 个孤儿单就是这么躺了两个月的。
        // dry-run 下同样记 error，只是不自动重试（自动重试可能在上游重复下单）。
        Log::error(
            $execute
                ? '[上游开通补偿] 发现上游开通失败孤儿单，开始按上限重试'
                : '[上游开通补偿] 发现上游开通失败孤儿单，当前仅告警未重试，需人工核实上游后决定重试或退款',
            $summary
        );

        if (! $execute) {
            $this->line('当前为 dry-run 模式，仅告警未自动重试。核实上游实际开通状态后，可用 --execute 手动触发重试。');

            return self::SUCCESS;
        }

        $retried = 0;
        $succeeded = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($orphans as $service) {
            $retryCount = (int) ($service->provision_data['retry_count'] ?? 0);

            if ($retryCount >= $maxRetries) {
                $skipped++;
                $this->line(sprintf('service_id=%d 已达重试上限 %d，跳过，需人工介入。', $service->id, $maxRetries));

                continue;
            }

            if (app(ServiceRefundHoldService::class)->activeHoldForProvision($service, (int) ($service->order_id ?? 0)) !== null) {
                $skipped++;
                $this->line(sprintf('service_id=%d 存在退款处理中 hold，跳过自动重试，等待人工释放。', $service->id));

                continue;
            }

            $retried++;
            try {
                $order = $service->order;
                if (! $order) {
                    $failed++;
                    $this->incrementRetryCount($service, '订单缺失');

                    continue;
                }

                $provisionService->retryFailedProvision($order);
                $succeeded++;
                $this->info(sprintf('service_id=%d 重试成功。', $service->id));
            } catch (RefundHoldException) {
                $retried--;
                $skipped++;
                $this->line(sprintf('service_id=%d 存在退款处理中 hold，跳过自动重试，等待人工释放。', $service->id));
            } catch (\Throwable $exception) {
                $failed++;
                $this->incrementRetryCount($service, $exception->getMessage());
                $this->error(sprintf('service_id=%d 重试失败：%s', $service->id, mb_substr($exception->getMessage(), 0, 120)));
            }
        }

        $this->info(sprintf('重试完成：尝试 %d，成功 %d，失败 %d，跳过 %d。', $retried, $succeeded, $failed, $skipped));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 扫描孤儿单：service 停在 PENDING、provision_error 非空、关联 order 处于 PROCESSING。
     */
    private function findOrphans(int $limit): array
    {
        return Service::query()
            ->where('status', ServiceStatus::PENDING)
            ->whereNotNull('order_id')
            ->whereHas('order', function ($query): void {
                $query->where('status', OrderStatus::PROCESSING);
            })
            ->whereNotNull(DB::raw("JSON_EXTRACT(provision_data, '$.provision_error')"))
            ->whereRaw("JSON_EXTRACT(provision_data, '$.provision_error') != ''")
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /**
     * --report：逐条回查孤儿单的上游真实状态，给出人审动作建议。
     *
     * - upstream-deleted：上游回 406「未找到该产品」等，实例已被供应商删除，
     *   自动重试会创建全新实例并扣供应商余额，补开还是退款必须人审；
     * - upstream-active：上游确认实例仍在运行，可交给状态同步照常升 ACTIVE；
     * - no-upstream：本地没有上游绑定（从未走到建机），按 provision_error 处置。
     */
    private function reportUpstreamVerdicts(array $orphans): void
    {
        $rows = [];

        foreach ($orphans as $service) {
            $binding = DB::table('service_upstream_bindings')
                ->where('service_id', (int) $service->id)
                ->whereNotNull('upstream_service_id')
                ->where('upstream_service_id', '<>', '')
                ->first();

            if (! $binding) {
                $rows[] = [
                    'service_id' => (int) $service->id,
                    'order_id' => (int) $service->order_id,
                    'user_id' => (int) $service->user_id,
                    'upstream_id' => '-',
                    'verdict' => 'no-upstream',
                    'action' => (string) ($service->provision_data['provision_error'] ?? '') !== ''
                        ? '按 provision_error 决定重试或退款'
                        : '人工核实',
                ];

                continue;
            }

            $verdict = 'upstream-unknown';
            $action = '人工核实';

            try {
                $supplierBinding = DB::table('supplier_plugin_bindings')
                    ->where('id', (int) $binding->supplier_plugin_binding_id)
                    ->first();

                $supplier = $supplierBinding
                    ? app(PluginBindingResolver::class)
                        ->supplierWithRuntimeCredentials(Supplier::query()->findOrFail((int) $supplierBinding->supplier_id))
                    : null;

                if ($supplier instanceof Supplier) {
                    // 3.8.0+ 上游没有 /v1/hosts：优先走能力对象的 getHostDetail（插件内部按版本选路），
                    // 老版本实现没有该方法时再退回 /v1/hosts。
                    $capability = app(ProviderResolver::class)
                        ->resolveForSupplier($supplier)
                        ->require(ProvidesConsoleCatalog::class, '该供应商不支持读取实例详情');

                    if (method_exists($capability, 'getHostDetail')) {
                        $detailPayload = $capability->getHostDetail($supplier, (int) $binding->upstream_service_id);
                        $host = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : $detailPayload;
                        $domainStatus = strtolower(trim((string) ($host['domainstatus'] ?? '')));

                        if ($domainStatus === '') {
                            $verdict = 'upstream-unknown';
                            $action = '上游未返回实例状态，人工核实';
                        } else {
                            $verdict = $domainStatus === 'active' ? 'upstream-active' : 'upstream-exists-'.$domainStatus;
                            $action = $domainStatus === 'active'
                                ? '可升 ACTIVE（交给状态同步）'
                                : '按上游状态处置（'.$domainStatus.'）';
                        }
                    } else {
                        $detail = app(HostingPanelApiTransport::class)
                            ->get($supplier, '/v1/hosts/'.(int) $binding->upstream_service_id, null);
                        $status = (int) ($detail['status'] ?? 0);

                        if ($status === 200) {
                            $domainStatus = strtolower(trim((string) ($detail['data']['host']['domainstatus'] ?? '')));
                            $verdict = $domainStatus === 'active' ? 'upstream-active' : 'upstream-exists-'.($domainStatus ?: 'unknown');
                            $action = $domainStatus === 'active' ? '可升 ACTIVE（交给状态同步）' : '按上游状态处置';
                        } elseif ($status === 406) {
                            $verdict = 'upstream-deleted';
                            $action = '退款候选（上游实例已不存在）';
                        }
                    }
                } else {
                    $action = '供应商绑定缺失，人工核实';
                }
            } catch (\Throwable $exception) {
                $message = $exception->getMessage();
                $notFound = str_contains($message, '404') || str_contains($message, '406') || str_contains($message, '未找到');
                $verdict = $notFound ? 'upstream-deleted' : 'upstream-unreachable';
                $action = $notFound
                    ? '退款候选（上游实例已不存在）'
                    : '上游不可达：'.mb_substr($message, 0, 50);
            }

            $rows[] = [
                'service_id' => (int) $service->id,
                'order_id' => (int) $service->order_id,
                'user_id' => (int) $service->user_id,
                'upstream_id' => (string) $binding->upstream_service_id,
                'verdict' => $verdict,
                'action' => $action,
            ];
        }

        $this->table(['service_id', 'order_id', 'user_id', 'upstream_id', 'verdict', 'action'], $rows);

        Log::info('[上游开通补偿] 孤儿单上游状态回查报告', ['rows' => $rows]);
    }

    private function incrementRetryCount(Service $service, string $errorMessage): void
    {
        $provisionData = (array) ($service->provision_data ?? []);
        $provisionData['retry_count'] = (int) ($provisionData['retry_count'] ?? 0) + 1;
        $provisionData['last_retry_at'] = now()->format('Y-m-d H:i:s');
        $provisionData['last_retry_error'] = mb_substr($errorMessage, 0, 200);

        $service->forceFill(['provision_data' => $provisionData])->save();
    }
}
