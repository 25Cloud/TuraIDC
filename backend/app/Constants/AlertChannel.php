<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * 告警通道标识。
 *
 * 与 AlertLevel 分开：通道会随接入方增加（企微/钉钉/飞书之后可能还有短信、
 * Telegram），与级别是两个正交维度，混在一个常量类里会让边界模糊。
 */
final class AlertChannel
{
    public const WECOM = 'wecom';

    public const DINGTALK = 'dingtalk';

    public const FEISHU = 'feishu';

    /**
     * @var array<string, string>
     */
    public const LABELS = [
        self::WECOM => '企业微信',
        self::DINGTALK => '钉钉',
        self::FEISHU => '飞书',
    ];

    /**
     * 通道 → 设置项 webhook 地址键名。
     *
     * @var array<string, string>
     */
    public const URL_KEYS = [
        self::WECOM => 'webhook_wecom',
        self::DINGTALK => 'webhook_dingtalk',
        self::FEISHU => 'webhook_feishu',
    ];

    public static function label(string $channel): string
    {
        return self::LABELS[$channel] ?? $channel;
    }

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return array_keys(self::LABELS);
    }
}
