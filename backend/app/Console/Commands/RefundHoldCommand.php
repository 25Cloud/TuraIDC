<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceRefundHold;
use App\Services\Finance\ServiceRefundHoldService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 查看/人工释放退款持久 hold。
 *
 * release 必须同时提供 --confirm 与 --reason，并至少指定 --invoice/--order/--service 之一，
 * 禁止无范围全量释放；释放只置 active_flag=NULL 保留历史审计行。
 */
class RefundHoldCommand extends Command
{
    protected $signature = 'refund:holds
        {action=list : list 或 release}
        {--invoice= : 账单ID}
        {--order= : 订单ID}
        {--service= : 服务ID}
        {--reason= : 释放原因（release 必填）}
        {--confirm : 确认释放（release 必填）}';

    protected $description = '查看或人工释放退款期间 active hold（release 必须 --confirm 与 --reason）';

    public function handle(ServiceRefundHoldService $holds): int
    {
        $action = strtolower(trim((string) $this->argument('action')));
        if (! in_array($action, ['list', 'release'], true)) {
            $this->error('action 仅支持 list 或 release');

            return self::FAILURE;
        }

        $filters = [];
        foreach (['invoice', 'order', 'service'] as $field) {
            $raw = $this->option($field);
            if ($raw === null || $raw === '') {
                continue;
            }
            $text = trim((string) $raw);
            if (! ctype_digit($text) || (int) $text <= 0) {
                $this->error("--{$field} 必须是正整数");

                return self::FAILURE;
            }
            $filters[$field] = (int) $text;
        }

        if ($action === 'list') {
            return $this->listHolds($filters);
        }

        if (! $this->option('confirm')) {
            $this->error('释放 hold 必须显式传入 --confirm');

            return self::FAILURE;
        }
        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('释放 hold 必须提供 --reason');

            return self::FAILURE;
        }
        if ($filters === []) {
            $this->error('释放 hold 必须至少指定 --invoice、--order 或 --service 之一');

            return self::FAILURE;
        }

        $query = $this->activeQuery($filters);
        $matched = $query->orderBy('id')->get();
        if ($matched->isEmpty()) {
            $this->info('没有匹配的 active hold，无需释放。');

            return self::SUCCESS;
        }

        $ids = $matched->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $released = $holds->releaseForAttempt($ids, $reason);
        $traceId = (string) Str::uuid();
        $actor = trim((string) (getenv('USERNAME') ?: getenv('USER') ?: 'artisan'));

        Log::warning('[退款hold人工释放]', [
            'actor' => $actor !== '' ? $actor : 'artisan',
            'actor_channel' => 'artisan',
            'trace_id' => $traceId,
            'filters' => $filters,
            'hold_ids' => $ids,
            'released_count' => $released,
            'reason' => mb_substr($reason, 0, 120),
        ]);

        $this->info(sprintf(
            '已释放 %d 个 active hold（hold_ids=%s），审计 trace_id=%s。',
            $released,
            implode(',', $ids),
            $traceId
        ));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $filters
     */
    private function listHolds(array $filters): int
    {
        $rows = $this->activeQuery($filters)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $this->info('无 active 退款 hold。');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Service', 'Order', 'Invoice', 'Reason', 'Trace', 'Created By', 'Created At'],
            $rows->map(static fn (ServiceRefundHold $hold): array => [
                (int) $hold->id,
                (int) $hold->service_id === 0 ? '-' : (int) $hold->service_id,
                $hold->order_id !== null ? (int) $hold->order_id : '-',
                (int) $hold->invoice_id,
                (string) $hold->reason,
                (string) ($hold->trace_id ?? '-'),
                (string) ($hold->created_by ?? '-'),
                $hold->created_at?->format('Y-m-d H:i:s') ?? '-',
            ])->all()
        );

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $filters
     */
    private function activeQuery(array $filters)
    {
        $query = ServiceRefundHold::query()
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->whereNull('released_at');

        if (isset($filters['invoice'])) {
            $query->where('invoice_id', $filters['invoice']);
        }
        if (isset($filters['order'])) {
            $query->where('order_id', $filters['order']);
        }
        if (isset($filters['service'])) {
            $service = Service::query()->find($filters['service']);
            if (! $service instanceof Service) {
                return $query->whereRaw('1 = 0');
            }
            $serviceId = (int) $service->id;
            $orderId = (int) ($service->order_id ?? 0);
            $invoiceIds = Invoice::query()
                ->where(function ($query) use ($serviceId, $orderId, $service): void {
                    $query->where('service_id', $serviceId);
                    if ($orderId > 0) {
                        $query->orWhere('order_id', $orderId);
                    }
                    if ((int) ($service->invoice_id ?? 0) > 0) {
                        $query->orWhere('id', (int) $service->invoice_id);
                    }
                })
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $query->where(function ($query) use ($serviceId, $orderId, $invoiceIds): void {
                $query->where('service_id', $serviceId);
                $query->orWhere(function ($primary) use ($orderId, $invoiceIds): void {
                    $primary->where('service_id', 0);
                    $primary->where(function ($scope) use ($orderId, $invoiceIds): void {
                        if ($orderId > 0) {
                            $scope->where('order_id', $orderId);
                        }
                        if ($invoiceIds !== []) {
                            $orderId > 0 ? $scope->orWhereIn('invoice_id', $invoiceIds) : $scope->whereIn('invoice_id', $invoiceIds);
                        }
                        if ($orderId <= 0 && $invoiceIds === []) {
                            $scope->whereRaw('1 = 0');
                        }
                    });
                });
            });
        }

        return $query;
    }
}
