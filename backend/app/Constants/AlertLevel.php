<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * 告警级别。
 */
final class AlertLevel
{
    public const INFO = 'info';

    public const WARNING = 'warning';

    public const CRITICAL = 'critical';

    /**
     * @var array<string, string>
     */
    public const LABELS = [
        self::INFO => '提示',
        self::WARNING => '警告',
        self::CRITICAL => '严重',
    ];

    public static function label(string $level): string
    {
        return self::LABELS[$level] ?? $level;
    }
}
