<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * 发票票种。
 *
 * 命名用 invoice_kind 而不是 invoice_type：项目里 InvoiceType 已被账单类型
 * （新购/续费/充值等）占用，两者语义完全不同，混用会让代码极难读。
 */
final class InvoiceKind
{
    /** 增值税普通发票（纸质） */
    public const NORMAL = 'normal';

    /** 增值税专用发票（纸质，可抵扣进项税） */
    public const SPECIAL = 'special';

    /** 电子普通发票 */
    public const ELECTRONIC = 'electronic';

    /**
     * @var array<string, string>
     */
    public const LABELS = [
        self::NORMAL => '增值税普通发票',
        self::SPECIAL => '增值税专用发票',
        self::ELECTRONIC => '电子普通发票',
    ];

    /**
     * 需要邮寄信息的票种（纸质票）。
     *
     * @var array<int, string>
     */
    public const PAPER_KINDS = [
        self::NORMAL,
        self::SPECIAL,
    ];

    /**
     * 需要完整抬头信息（开户行/账号/地址/电话）的票种。
     *
     * @var array<int, string>
     */
    public const REQUIRES_FULL_TITLE = [
        self::SPECIAL,
    ];

    public static function label(string $kind): string
    {
        return self::LABELS[$kind] ?? $kind;
    }

    public static function isPaper(string $kind): bool
    {
        return in_array($kind, self::PAPER_KINDS, true);
    }

    public static function requiresFullTitle(string $kind): bool
    {
        return in_array($kind, self::REQUIRES_FULL_TITLE, true);
    }
}
