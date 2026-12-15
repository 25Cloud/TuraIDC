<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * 运维告警场景与级别常量。
 *
 * 场景用常量而不是散落的字符串字面量：告警配置页的开关、去重锁键、
 * 台账筛选都依赖同一个值，任何一处拼错都会让开关静默失效。
 */
final class AlertScene
{
    /** 上游供应商余额跌破阈值 */
    public const SUPPLIER_LOW_BALANCE = 'supplier_low_balance';

    /** 上游余额不足导致开通失败 */
    public const PROVISION_FAILED = 'provision_failed';

    /** 队列积压超过阈值 */
    public const QUEUE_BACKLOG = 'queue_backlog';

    /** 支付回调验签或金额校验失败 */
    public const PAYMENT_CALLBACK_ANOMALY = 'payment_callback_anomaly';

    /** 定时任务连续失败 */
    public const SCHEDULE_TASK_FAILED = 'schedule_task_failed';

    /** 通道连通性测试（管理端「发送测试」按钮专用，不受场景开关约束） */
    public const CHANNEL_TEST = 'channel_test';

    /**
     * 场景 → 中文名称。
     *
     * @var array<string, string>
     */
    public const LABELS = [
        self::SUPPLIER_LOW_BALANCE => '上游余额不足',
        self::PROVISION_FAILED => '上游开通失败',
        self::QUEUE_BACKLOG => '队列积压',
        self::PAYMENT_CALLBACK_ANOMALY => '支付回调异常',
        self::SCHEDULE_TASK_FAILED => '定时任务失败',
        self::CHANNEL_TEST => '通道连通性测试',
    ];

    /**
     * 场景 → 设置项开关键名。
     *
     * 只有列在这里的场景才受后台开关控制；CHANNEL_TEST 永远不受开关约束，
     * 否则「关掉所有告警后想测通道」会变成死路。
     *
     * @var array<string, string>
     */
    public const SCENE_SWITCH_KEYS = [
        self::SUPPLIER_LOW_BALANCE => 'scene_supplier_low_balance_enabled',
        self::PROVISION_FAILED => 'scene_provision_failed_enabled',
        self::QUEUE_BACKLOG => 'scene_queue_backlog_enabled',
        self::PAYMENT_CALLBACK_ANOMALY => 'scene_payment_callback_anomaly_enabled',
        self::SCHEDULE_TASK_FAILED => 'scene_schedule_task_failed_enabled',
    ];

    public static function label(string $scene): string
    {
        return self::LABELS[$scene] ?? $scene;
    }

    public static function isValid(string $scene): bool
    {
        return array_key_exists($scene, self::LABELS);
    }
}
