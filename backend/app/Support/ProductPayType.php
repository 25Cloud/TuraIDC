<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 商品付款类型（对齐魔方 pay_type 的可售形态语义）。
 *
 * pay_type 决定购买页的周期按钮集合：
 *   - recurring：周期订阅（沿用 RENEWABLE 周期与续费巡检）；
 *   - free：免费领取（free 周期、0 元，走零元账单直接收口链路）；
 *   - onetime：一次性买断（one_time 周期，价格取 pricing.one_time）；
 *   - day / hour：按天 / 按小时——枚举与校验就绪，但到期推进与续费口径
 *     待产品确认，购买页暂不开放。
 *
 * 未知值一律回落 recurring（安全默认，不改变存量商品行为）。
 */
class ProductPayType
{
    public const RECURRING = 'recurring';

    public const FREE = 'free';

    public const ONETIME = 'onetime';

    public const DAY = 'day';

    public const HOUR = 'hour';

    /** @return list<string> */
    public static function values(): array
    {
        return [self::RECURRING, self::FREE, self::ONETIME, self::DAY, self::HOUR];
    }

    /** 购买页当前开放的档位：free / onetime 链路已通，day/hour 待产品确认 */
    public static function purchasableTypes(): array
    {
        return [self::RECURRING, self::FREE, self::ONETIME];
    }

    public static function normalize(mixed $value): string
    {
        $value = trim((string) ($value ?? ''));

        return in_array($value, self::values(), true) ? $value : self::RECURRING;
    }

    public static function label(string $value): string
    {
        return match (self::normalize($value)) {
            self::FREE => '免费领取',
            self::ONETIME => '一次性买断',
            self::DAY => '按天计费',
            self::HOUR => '按小时计费',
            default => '周期订阅',
        };
    }
}
