<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Constants\AlertChannel;
use App\Constants\AlertLevel;
use App\Constants\AlertScene;
use App\Models\AlertLog;
use App\Models\Setting;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * 运维告警配置与台账查询。
 *
 * 与 AlertService 的分工：AlertService 负责「发」，本类负责「配」和「看」。
 * 拆开是因为配置读取要处理敏感值掩码与保留语义（空值保留旧值），
 * 而发送路径必须保持轻量、不带任何后台管理逻辑。
 */
class AdminAlertService
{
    private const SETTING_GROUP = 'alert';

    /**
     * 配置项定义。
     *
     * 敏感项（webhook 地址、加签密钥）在输出时只回 configured 与掩码，
     * 与项目既有的密钥展示纪律一致（插件配置、供应商 api_key 同理）。
     *
     * @var array<string, array{key: string, label: string, type: string, default: mixed, secret: bool, description: string}>
     */
    private const DEFINITIONS = [
        'enabled' => [
            'key' => 'enabled',
            'label' => '启用运维告警',
            'type' => 'switch',
            'default' => false,
            'secret' => false,
            'description' => '总开关。关闭后所有场景告警都不发送，但「发送测试」仍可用。',
        ],
        'webhook_wecom' => [
            'key' => 'webhook_wecom',
            'label' => '企业微信 webhook 地址',
            'type' => 'password',
            'default' => '',
            'secret' => true,
            'description' => '群机器人地址，形如 https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=xxx。留空表示不启用该通道。',
        ],
        'webhook_dingtalk' => [
            'key' => 'webhook_dingtalk',
            'label' => '钉钉 webhook 地址',
            'type' => 'password',
            'default' => '',
            'secret' => true,
            'description' => '群机器人地址，形如 https://oapi.dingtalk.com/robot/send?access_token=xxx。留空表示不启用该通道。',
        ],
        'secret_dingtalk' => [
            'key' => 'secret_dingtalk',
            'label' => '钉钉加签密钥',
            'type' => 'password',
            'default' => '',
            'secret' => true,
            'description' => '机器人安全设置选「加签」时填写（以 SEC 开头）；选「自定义关键词」或「IP 白名单」时留空。',
        ],
        'webhook_feishu' => [
            'key' => 'webhook_feishu',
            'label' => '飞书 webhook 地址',
            'type' => 'password',
            'default' => '',
            'secret' => true,
            'description' => '群机器人地址，形如 https://open.feishu.cn/open-apis/bot/v2/hook/xxx。留空表示不启用该通道。',
        ],
        'secret_feishu' => [
            'key' => 'secret_feishu',
            'label' => '飞书加签密钥',
            'type' => 'password',
            'default' => '',
            'secret' => true,
            'description' => '机器人开启「签名校验」时填写；未开启时留空。',
        ],
        'scene_supplier_low_balance_enabled' => [
            'key' => 'scene_supplier_low_balance_enabled',
            'label' => '上游余额不足',
            'type' => 'switch',
            'default' => false,
            'secret' => false,
            'description' => '供应商上游余额跌破阈值时推送。',
        ],
        'scene_provision_failed_enabled' => [
            'key' => 'scene_provision_failed_enabled',
            'label' => '上游开通失败',
            'type' => 'switch',
            'default' => false,
            'secret' => false,
            'description' => '开通失败堆积或余额不足导致开通失败时推送。用户已付款却拿不到服务，建议开启。',
        ],
        'scene_queue_backlog_enabled' => [
            'key' => 'scene_queue_backlog_enabled',
            'label' => '队列积压',
            'type' => 'switch',
            'default' => false,
            'secret' => false,
            'description' => '待执行任务数超过阈值时推送，通常意味着队列消费已停止。',
        ],
        'scene_payment_callback_anomaly_enabled' => [
            'key' => 'scene_payment_callback_anomaly_enabled',
            'label' => '支付回调异常',
            'type' => 'switch',
            'default' => false,
            'secret' => false,
            'description' => '回调验签或金额校验失败次数超阈值时推送，可能是密钥配错或伪造回调。',
        ],
        'scene_schedule_task_failed_enabled' => [
            'key' => 'scene_schedule_task_failed_enabled',
            'label' => '定时任务失败',
            'type' => 'switch',
            'default' => false,
            'secret' => false,
            'description' => '定时任务失败次数超阈值时推送，续费提醒与到期处理可能已停摆。',
        ],
        'throttle_minutes' => [
            'key' => 'throttle_minutes',
            'label' => '重复告警间隔（分钟）',
            'type' => 'number',
            'default' => 5,
            'secret' => false,
            'description' => '同一场景同一对象在该时间窗内只推送一次，避免把群刷爆。',
        ],
        'timeout_seconds' => [
            'key' => 'timeout_seconds',
            'label' => '请求超时（秒）',
            'type' => 'number',
            'default' => 10,
            'secret' => false,
            'description' => 'webhook 请求超时。告警是旁路能力，超时不宜过长。',
        ],
    ];

    /**
     * 读取配置供管理端展示。
     *
     * 敏感项只回 configured 布尔值，不回原文——地址里带 key/access_token，
     * 一旦回显就等于把凭据交给任何能打开设置页的管理员。
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        $items = [];

        foreach (self::DEFINITIONS as $name => $definition) {
            $raw = Setting::getValue(self::SETTING_GROUP, $definition['key'], $definition['default']);

            if ($definition['secret']) {
                $items[] = [
                    'key' => $name,
                    'label' => $definition['label'],
                    'type' => $definition['type'],
                    'description' => $definition['description'],
                    'secret' => true,
                    'configured' => trim((string) $raw) !== '',
                    'value' => '',
                ];

                continue;
            }

            $items[] = [
                'key' => $name,
                'label' => $definition['label'],
                'type' => $definition['type'],
                'description' => $definition['description'],
                'secret' => false,
                'configured' => trim((string) $raw) !== '',
                'value' => $definition['type'] === 'switch'
                    ? in_array($raw, [true, 1, '1', 'true', 'on'], true)
                    : $raw,
            ];
        }

        return [
            'items' => $items,
            'channels' => $this->channelStatus(),
            'scenes' => $this->sceneStatus(),
        ];
    }

    /**
     * 保存配置。
     *
     * 敏感项遵循「空值保留、非空替换」：前端拿不到原文，提交空字符串时必须
     * 视为「不修改」，否则管理员每次保存都会把已配置的 webhook 清空。
     * 这是项目既有的配置保存纪律（见后端规范第 7 节）。
     *
     * @param  array<string, mixed>  $payload
     */
    public function save(array $payload): void
    {
        $values = [];

        foreach (self::DEFINITIONS as $name => $definition) {
            if (! array_key_exists($name, $payload)) {
                continue;
            }

            $value = $payload[$name];

            if ($definition['secret']) {
                $trimmed = trim((string) $value);
                // 空值 = 保留原值，不写入
                if ($trimmed === '') {
                    continue;
                }

                $values[$definition['key']] = $trimmed;

                continue;
            }

            if ($definition['type'] === 'switch') {
                $values[$definition['key']] = in_array($value, [true, 1, '1', 'true', 'on'], true) ? '1' : '0';

                continue;
            }

            // 非敏感项除 switch 外目前只有 number（重复间隔、超时）。
            // 用 is_numeric 兜底而不是无条件 (int)：万一以后加文本项，
            // 无条件的整数转换会把它静默写成 0。
            $values[$definition['key']] = is_numeric($value)
                ? (string) max(0, (int) $value)
                : trim((string) $value);
        }

        if ($values === []) {
            return;
        }

        Setting::setValues(self::SETTING_GROUP, $values);
        Setting::forgetCachedGroup(self::SETTING_GROUP);
    }

    /**
     * 告警台账分页。
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateLogs(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = AlertLog::query()->orderByDesc('id');

        $scene = trim((string) ($filters['scene'] ?? ''));
        if ($scene !== '' && AlertScene::isValid($scene)) {
            $query->where('scene', $scene);
        }

        $level = trim((string) ($filters['level'] ?? ''));
        if ($level !== '' && array_key_exists($level, AlertLevel::LABELS)) {
            $query->where('level', $level);
        }

        $channel = trim((string) ($filters['channel'] ?? ''));
        if ($channel !== '' && array_key_exists($channel, AlertChannel::LABELS)) {
            $query->where('channel', $channel);
        }

        // 只看失败：运维排查「告警为什么没收到」时的第一入口
        if (array_key_exists('success', $filters) && $filters['success'] !== '' && $filters['success'] !== null) {
            $query->where('success', in_array($filters['success'], [true, 1, '1', 'true'], true));
        }

        $startDate = trim((string) ($filters['start_date'] ?? ''));
        if ($startDate !== '') {
            $query->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
        }

        $endDate = trim((string) ($filters['end_date'] ?? ''));
        if ($endDate !== '') {
            $query->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
        }

        return $query->paginate($perPage);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function channelStatus(): array
    {
        $status = [];

        foreach (AlertChannel::all() as $channel) {
            $urlKey = AlertChannel::URL_KEYS[$channel] ?? '';
            $configured = $urlKey !== ''
                && trim((string) Setting::getValue(self::SETTING_GROUP, $urlKey, '')) !== '';

            $status[] = [
                'key' => $channel,
                'label' => AlertChannel::label($channel),
                'configured' => $configured,
            ];
        }

        return $status;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sceneStatus(): array
    {
        $status = [];

        foreach (AlertScene::SCENE_SWITCH_KEYS as $scene => $switchKey) {
            $status[] = [
                'key' => $scene,
                'label' => AlertScene::label($scene),
                'enabled' => in_array(
                    Setting::getValue(self::SETTING_GROUP, $switchKey, '0'),
                    [true, 1, '1', 'true', 'on'],
                    true
                ),
            ];
        }

        return $status;
    }
}
