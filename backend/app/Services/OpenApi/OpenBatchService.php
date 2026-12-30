<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\Provisioning\ServiceRenewService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * 开放接口批处理任务。
 *
 * 只负责队列编排、逐台认领与隔离：电源、自动续费、续费账单全部调用
 * main 既有控制台/续费公开服务；本服务不直接改余额、不调用支付、不修改核心模型。
 * 后台执行前重新读取密钥/账号/实例归属与权限，撤权或过期后不再继续。
 */
final class OpenBatchService
{
    private const TABLE = 'open_api_batches';

    public function __construct(
        private readonly OpenAutomationAccess $access,
        private readonly ServicePowerService $power,
        private readonly ServiceRenewService $renew,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{list: list<array<string, mixed>>}
     */
    public function statuses(ApiKey $key, array $input): array
    {
        $ids = array_values(array_unique(array_map('intval', explode(',', (string) $input['service_ids']))));
        $rows = Service::query()
            ->where('user_id', (int) $key->user_id)
            ->whereIn('id', $ids)
            ->get(['id', 'status', 'expires_at', 'auto_renew'])
            ->keyBy('id');

        $list = [];
        foreach ($ids as $id) {
            $service = $rows->get($id);
            $list[] = [
                'service_id' => $id,
                'available' => $service !== null,
                'status' => $service?->status,
                'expires_at' => $service?->expires_at !== null
                    ? Carbon::parse((string) $service->expires_at)->toIso8601String()
                    : null,
                'auto_renew' => $service?->auto_renew,
            ];
        }

        return ['list' => $list];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submit(ApiKey $key, string $action, array $input, string $ip): array
    {
        $this->access->reserveIdempotency($key, (string) $input['idempotency_key']);

        return DB::transaction(function () use ($key, $action, $input, $ip): array {
            ApiKey::query()->whereKey((int) $key->id)->lockForUpdate()->firstOrFail();
            $ids = array_values(array_map('intval', (array) $input['service_ids']));
            if (Service::query()->where('user_id', (int) $key->user_id)->whereIn('id', $ids)->count() !== count($ids)) {
                OpenAutomationAccess::missing();
            }
            if (OpenAutomationAccess::owned(self::TABLE, $key)->whereNull('finished_at')->exists()) {
                throw new BusinessException('当前密钥已有未完成任务', 40900, 409);
            }

            $argument = match ($action) {
                'batch_power' => (string) $input['action'],
                'batch_auto_renew' => (string) $input['auto_renew'],
                'batch_renew_order' => (string) $input['billing_cycle'],
                default => throw new BusinessException('未知批量操作'),
            };
            $items = array_map(
                static fn (int $id): array => ['service_id' => $id, 'status' => 'pending', 'invoice_id' => null],
                $ids
            );
            $id = (int) DB::table(self::TABLE)->insertGetId([
                'api_key_id' => (int) $key->id,
                'user_id' => (int) $key->user_id,
                'action' => $action,
                'argument' => $argument,
                'ip_address' => $ip,
                'items' => json_encode($items, JSON_THROW_ON_ERROR),
                'status' => 'queued',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->batch($key, $id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(object $row): array
    {
        $items = json_decode((string) $row->items, true, 32, JSON_THROW_ON_ERROR);
        $counts = array_fill_keys(['pending', 'running', 'accepted', 'failed', 'unknown', 'cancelled'], 0);
        foreach ($items as $item) {
            $state = (string) ($item['status'] ?? '');
            if (isset($counts[$state])) {
                $counts[$state]++;
            }
        }

        return [
            'batch_id' => (int) $row->id,
            'action' => (string) $row->action,
            'argument' => (string) $row->argument,
            'status' => (string) $row->status,
            'total' => count($items),
            'counts' => $counts,
            'created_at' => $row->created_at,
            'finished_at' => $row->finished_at,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function batches(ApiKey $key, array $input): array
    {
        return OpenAutomationAccess::page(
            OpenAutomationAccess::owned(self::TABLE, $key),
            $input,
            $this->summary(...)
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function batch(ApiKey $key, int $batch): array
    {
        $row = OpenAutomationAccess::record(OpenAutomationAccess::owned(self::TABLE, $key), $batch)
            ?? OpenAutomationAccess::missing();

        return $this->summary($row);
    }

    /**
     * @return array{batch_id: int, list: list<array<string, mixed>>}
     */
    public function items(ApiKey $key, int $batch): array
    {
        $row = OpenAutomationAccess::record(OpenAutomationAccess::owned(self::TABLE, $key), $batch)
            ?? OpenAutomationAccess::missing();

        return ['batch_id' => $batch, 'list' => json_decode((string) $row->items, true, 32, JSON_THROW_ON_ERROR)];
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(ApiKey $key, int $batch, string $idempotencyKey): array
    {
        $this->access->reserveIdempotency($key, $idempotencyKey);

        return DB::transaction(function () use ($key, $batch): array {
            $row = OpenAutomationAccess::record(
                OpenAutomationAccess::owned(self::TABLE, $key)->lockForUpdate(),
                $batch
            ) ?? OpenAutomationAccess::missing();
            $items = json_decode((string) $row->items, true, 32, JSON_THROW_ON_ERROR);
            if (! in_array('pending', array_column($items, 'status'), true)) {
                throw new BusinessException('没有可取消的待执行项', 40900, 409);
            }
            foreach ($items as $index => $item) {
                if (($item['status'] ?? '') === 'pending') {
                    $items[$index]['status'] = 'cancelled';
                }
            }
            $this->save($batch, $items);

            return $this->batch($key, $batch);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function save(int $id, array $items): void
    {
        $states = array_column($items, 'status');
        $active = in_array('pending', $states, true) || in_array('running', $states, true);
        DB::table(self::TABLE)->where('id', $id)->update([
            'items' => json_encode($items, JSON_THROW_ON_ERROR),
            'status' => $active ? 'running' : (in_array('cancelled', $states, true) ? 'cancelled' : 'finished'),
            'finished_at' => $active ? null : now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * 每次只认领一项，网络调用不占用数据库行锁。进程中断留下的 running 项
     * 超时后转 unknown 而不会自动重试，避免重复电源/续费危险操作。
     *
     * @return array{0: object, 1: int, 2: int}|null
     */
    private function claim(int $id): ?array
    {
        return DB::transaction(function () use ($id): ?array {
            $row = OpenAutomationAccess::record(
                DB::table(self::TABLE)->whereNull('finished_at')->lockForUpdate(),
                $id
            );
            if (! $row) {
                return null;
            }
            $items = json_decode((string) $row->items, true, 32, JSON_THROW_ON_ERROR);
            foreach ($items as $index => $item) {
                if (($item['status'] ?? '') === 'running') {
                    if ((string) $row->updated_at > now()->subMinutes(10)->toDateTimeString()) {
                        return null;
                    }
                    $items[$index]['status'] = 'unknown';

                    continue;
                }
                if (($item['status'] ?? '') === 'pending') {
                    $items[$index]['status'] = 'running';
                    $this->save($id, $items);

                    return [$row, (int) $index, (int) $item['service_id']];
                }
            }
            $this->save($id, $items);

            return null;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function execute(object $row, int $service): array
    {
        $key = $this->access->current($row, (string) $row->action, 'write', (string) $row->ip_address);
        $user = $key ? User::query()->where('status', 1)->find((int) $key->user_id) : null;
        $instance = Service::query()->where('user_id', (int) $row->user_id)->find($service);
        if (! $key || ! $user || ! $instance
            || ($row->action === 'batch_power' && (int) $instance->status !== ServiceStatus::ACTIVE)) {
            return ['status' => 'failed'];
        }

        $context = [
            'open_api' => true,
            'actor_type' => 'client',
            'actor_user_id' => (int) $row->user_id,
            'actor_name' => 'API #'.(int) $row->api_key_id,
            'trace_id' => (string) Str::uuid(),
            'ip_address' => (string) $row->ip_address,
            'batch_id' => (int) $row->id,
        ];

        if ($row->action === 'batch_power') {
            $this->power->powerActionForUser($user, $service, (string) $row->argument, $context);
        } elseif ($row->action === 'batch_auto_renew') {
            $lock = Cache::lock(
                sprintf('lock:client:service:%d:%d:%s', (int) $user->id, $service, sha1('renew_auto')),
                120
            );
            if (! $lock->get()) {
                return ['status' => 'failed'];
            }
            try {
                $this->renew->updateAutoRenewForUser($user, $service, (int) $row->argument, $context);
            } finally {
                $lock->release();
            }
        } elseif ($row->action === 'batch_renew_order') {
            // 只建未付续费账单，不调用 PaymentService；异常/已支付处理中由 reject 参数阻断。
            $invoice = $this->renew->createRenewInvoiceForUser(
                $user,
                $service,
                (string) $row->argument,
                0,
                $context,
                true
            );

            return ['status' => 'accepted', 'invoice_id' => (int) $invoice->id];
        } else {
            return ['status' => 'failed'];
        }

        return ['status' => 'accepted'];
    }

    public function drain(int $seconds = 20): void
    {
        $deadline = microtime(true) + $seconds;
        for ($round = 0; $round < 10; $round++) {
            $progress = false;
            $ids = DB::table(self::TABLE)
                ->whereIn('status', ['queued', 'running'])
                ->orderBy('updated_at')
                ->orderBy('id')
                ->limit(50)
                ->pluck('id');
            foreach ($ids as $id) {
                if (microtime(true) >= $deadline) {
                    return;
                }
                $claim = $this->claim((int) $id);
                if ($claim === null) {
                    continue;
                }
                $progress = true;
                [$row, $index, $service] = $claim;
                try {
                    $result = $this->execute($row, $service);
                } catch (Throwable) {
                    // 无法确认上游是否已受理时不重放，保留 unknown 供调用方核对。
                    $result = ['status' => 'unknown'];
                }
                DB::transaction(function () use ($id, $index, $result): void {
                    $fresh = OpenAutomationAccess::record(
                        DB::table(self::TABLE)->lockForUpdate(),
                        (int) $id
                    );
                    if (! $fresh) {
                        return;
                    }
                    $items = json_decode((string) $fresh->items, true, 32, JSON_THROW_ON_ERROR);
                    if (($items[$index]['status'] ?? '') === 'running') {
                        $items[$index] = $result + $items[$index];
                        $this->save((int) $id, $items);
                    }
                });
            }
            if (! $progress) {
                break;
            }
        }
    }
}
