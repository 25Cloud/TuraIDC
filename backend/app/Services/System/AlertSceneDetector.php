<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Constants\AlertLevel;
use App\Constants\AlertScene;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 告警场景检测器。
 *
 * 为什么单独一个类而不是把判断散落到各处：
 * - 阈值（积压多少算积压）需要集中可调，散落会让口径漂移；
 * - 检测逻辑本身要能被测试与手动触发（管理端「立即检查」），
 *   嵌在业务代码里就做不到。
 *
 * 与 AlertService 的分工：本类只判断「现在该不该告警」，
 * 发送、去重、开关全交给 AlertService。
 *
 * 所有检测方法都不抛异常：它们会被定时任务调用，
 * 一个检测项写错不应让整轮检测中断。
 */
class AlertSceneDetector
{
    public function __construct(
        private readonly AlertService $alertService,
    ) {}

    /**
     * 检测队列积压。
     *
     * 判定口径：`jobs` 表中「已可执行」（available_at <= now）的任务数超过阈值。
     * 只看总行数会误报——延时任务（重试退避、定时派发）本来就在表里躺着，
     * 它们不构成积压，真正危险的是「该跑却一直没被消费」的任务。
     *
     * @return array<string, mixed> 检测结果快照，供定时任务台账记录
     */
    public function checkQueueBacklog(int $threshold = 500): array
    {
        try {
            $connection = (string) config('queue.connections.database.connection') ?: config('database.default');
            $table = (string) config('queue.connections.database.table', 'jobs');

            if ($table === '' || ! Schema::connection($connection)->hasTable($table)) {
                return ['status' => 'skipped', 'reason' => 'jobs_table_missing'];
            }

            $pending = (int) DB::connection($connection)
                ->table($table)
                ->where('available_at', '<=', now()->getTimestamp())
                ->count();

            if ($pending <= $threshold) {
                return ['status' => 'ok', 'pending' => $pending, 'threshold' => $threshold];
            }

            $this->alertService->send(
                AlertScene::QUEUE_BACKLOG,
                AlertLevel::CRITICAL,
                '队列积压：'.$pending.' 个待执行任务',
                [
                    '待执行任务数' => $pending,
                    '告警阈值' => $threshold,
                    '说明' => '队列消费可能已停止，请检查 schedule:run 与 queue:drain 是否正常运行。',
                ],
                'queue'
            );

            return ['status' => 'alerted', 'pending' => $pending, 'threshold' => $threshold];
        } catch (Throwable $exception) {
            return ['status' => 'error', 'message' => $exception->getMessage()];
        }
    }

    /**
     * 检测最近一段时间内失败的开通尝试是否堆积。
     *
     * 判定口径：统计 `service_provision_attempts` 在窗口内状态为失败的记录数。
     * 单个失败是常态（上游抖动），短时间集中失败才说明上游或配置出了问题。
     *
     * @return array<string, mixed>
     */
    public function checkProvisionFailures(int $windowMinutes = 60, int $threshold = 10): array
    {
        try {
            if (! Schema::hasTable('service_provision_attempts')) {
                return ['status' => 'skipped', 'reason' => 'table_missing'];
            }

            $since = now()->subMinutes($windowMinutes);

            $failed = (int) DB::table('service_provision_attempts')
                ->where('created_at', '>=', $since)
                ->whereIn('status', ['failed', 'error'])
                ->count();

            if ($failed < $threshold) {
                return ['status' => 'ok', 'failed' => $failed, 'threshold' => $threshold];
            }

            $this->alertService->send(
                AlertScene::PROVISION_FAILED,
                AlertLevel::CRITICAL,
                '开通失败堆积：'.$windowMinutes.' 分钟内 '.$failed.' 次',
                [
                    '失败次数' => $failed,
                    '统计窗口' => $windowMinutes.' 分钟',
                    '告警阈值' => $threshold,
                    '说明' => '请检查上游供应商状态、余额与接口可用性。',
                ],
                'provision'
            );

            return ['status' => 'alerted', 'failed' => $failed, 'threshold' => $threshold];
        } catch (Throwable $exception) {
            return ['status' => 'error', 'message' => $exception->getMessage()];
        }
    }

    /**
     * 检测支付回调异常。
     *
     * 判定口径：`gateway_logs` 中窗口内标记为失败的回调数。
     * 回调验签失败可能是攻击，也可能是密钥配错——两者都需要立刻知道。
     *
     * @return array<string, mixed>
     */
    public function checkPaymentCallbackAnomaly(int $windowMinutes = 30, int $threshold = 5): array
    {
        try {
            if (! Schema::hasTable('gateway_logs')) {
                return ['status' => 'skipped', 'reason' => 'table_missing'];
            }

            $since = now()->subMinutes($windowMinutes);

            $failed = (int) DB::table('gateway_logs')
                ->where('created_at', '>=', $since)
                ->where(function ($query): void {
                    // 不同版本的表结构对失败标记的列名不完全一致，两种都覆盖。
                    $query->where('success', 0)->orWhere('status', 'failed');
                })
                ->count();

            if ($failed < $threshold) {
                return ['status' => 'ok', 'failed' => $failed, 'threshold' => $threshold];
            }

            $this->alertService->send(
                AlertScene::PAYMENT_CALLBACK_ANOMALY,
                AlertLevel::CRITICAL,
                '支付回调异常：'.$windowMinutes.' 分钟内 '.$failed.' 次',
                [
                    '异常次数' => $failed,
                    '统计窗口' => $windowMinutes.' 分钟',
                    '告警阈值' => $threshold,
                    '说明' => '可能是网关密钥配置错误或存在伪造回调，请检查支付网关日志。',
                ],
                'payment-callback'
            );

            return ['status' => 'alerted', 'failed' => $failed, 'threshold' => $threshold];
        } catch (Throwable $exception) {
            return ['status' => 'error', 'message' => $exception->getMessage()];
        }
    }

    /**
     * 检测定时任务连续失败。
     *
     * 判定口径：`schedule_task_runs` 中窗口内最终失败（非 retrying）的记录数。
     * 定时任务失败会导致续费提醒、到期暂停、账单生成等全部停摆，属于高危。
     *
     * @return array<string, mixed>
     */
    public function checkScheduleTaskFailures(int $windowMinutes = 60, int $threshold = 5): array
    {
        try {
            if (! Schema::hasTable('schedule_task_runs')) {
                return ['status' => 'skipped', 'reason' => 'table_missing'];
            }

            $since = now()->subMinutes($windowMinutes);

            $failed = (int) DB::table('schedule_task_runs')
                ->where('created_at', '>=', $since)
                ->where('status', 'failed')
                ->count();

            if ($failed < $threshold) {
                return ['status' => 'ok', 'failed' => $failed, 'threshold' => $threshold];
            }

            $this->alertService->send(
                AlertScene::SCHEDULE_TASK_FAILED,
                AlertLevel::WARNING,
                '定时任务失败：'.$windowMinutes.' 分钟内 '.$failed.' 次',
                [
                    '失败次数' => $failed,
                    '统计窗口' => $windowMinutes.' 分钟',
                    '告警阈值' => $threshold,
                    '说明' => '续费提醒、到期处理、账单生成等可能已停摆，请检查调度运行台账。',
                ],
                'schedule'
            );

            return ['status' => 'alerted', 'failed' => $failed, 'threshold' => $threshold];
        } catch (Throwable $exception) {
            return ['status' => 'error', 'message' => $exception->getMessage()];
        }
    }

    /**
     * 上游余额不足告警。
     *
     * 由 SupplierBalanceService 在跌破阈值时调用，因此不做重复检测，
     * 只负责转发给 AlertService（去重交给 AlertService 的 throttle）。
     *
     * @param  array<string, mixed>  $context
     */
    public function reportSupplierLowBalance(string $supplierName, int $supplierId, array $context = []): void
    {
        $this->alertService->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足：'.$supplierName,
            $context + [
                '供应商' => $supplierName,
                '说明' => '余额已跌破告警阈值，请及时充值，否则后续开通会失败。',
            ],
            'supplier:'.$supplierId
        );
    }

    /**
     * 上游余额不足导致开通失败。
     *
     * @param  array<string, mixed>  $context
     */
    public function reportProvisionFailed(string $supplierName, int $supplierId, array $context = []): void
    {
        $this->alertService->send(
            AlertScene::PROVISION_FAILED,
            AlertLevel::CRITICAL,
            '上游余额不足导致开通失败：'.$supplierName,
            $context + [
                '供应商' => $supplierName,
                '说明' => '用户已付款但服务未能开通，需尽快充值后重试开通或人工处理。',
            ],
            'supplier:'.$supplierId.':provision'
        );
    }

    /**
     * 执行全部周期性检测。
     *
     * 供定时任务调用。返回各项结果便于写进调度台账。
     *
     * @return array<string, mixed>
     */
    public function runAll(): array
    {
        return [
            'queue_backlog' => $this->checkQueueBacklog(),
            'provision_failures' => $this->checkProvisionFailures(),
            'payment_callback_anomaly' => $this->checkPaymentCallbackAnomaly(),
            'schedule_task_failures' => $this->checkScheduleTaskFailures(),
        ];
    }
}
