<?php

declare(strict_types=1);

namespace App\Constants;

use Carbon\Carbon;

/**
 * 计费周期的唯一真源。
 *
 * 收敛前，「周期 → 中文标签」在后端有 11 份副本、前端 6 份，「周期 → 月数」有 8 份，
 * 「周期 → 到期日推进」有 3 份。文案本身一致，但**覆盖范围**长期漂移：
 * 部分副本只认 monthly/quarterly/semiannually/annually，导致 yearly、onetime、free
 * 这些同样会落库的值在管理端服务详情、用户详情、官网与控制台订单详情里直接显示英文原文。
 * 别名（yearly / onetime / biannually）统一在 normalize() 里收口，各调用点不再各自兼容。
 */
final class BillingCycle
{
    public const MONTHLY = 'monthly';

    public const QUARTERLY = 'quarterly';

    public const SEMIANNUALLY = 'semiannually';

    public const ANNUALLY = 'annually';

    public const BIENNIALLY = 'biennially';

    public const TRIENNIALLY = 'triennially';

    public const ONE_TIME = 'one_time';

    public const FREE = 'free';

    /**
     * 试用（上游试用机）。
     *
     * 部分上游（如天理云 CDN）下发实例时 billing_cycle 直接给 'ontrial'，
     * 属于上游协议值而非本站下单枚举，因此不进 RENEWABLE。
     */
    public const ON_TRIAL = 'ontrial';

    /**
     * 历史别名 → 规范值。
     *
     * biannually 是早期前端的拼写错误（正确拼写为 semiannually），已落到部分历史数据里，
     * 只做读取兼容，不作为写入值。
     *
     * @var array<string, string>
     */
    public const ALIASES = [
        'onetime' => self::ONE_TIME,
        'one-time' => self::ONE_TIME,
        'yearly' => self::ANNUALLY,
        'biannually' => self::SEMIANNUALLY,
        'on_trial' => self::ON_TRIAL,
        'trial' => self::ON_TRIAL,
    ];

    /** @var array<string, string> */
    public const LABELS = [
        self::MONTHLY => '月付',
        self::QUARTERLY => '季付',
        self::SEMIANNUALLY => '半年付',
        self::ANNUALLY => '年付',
        self::BIENNIALLY => '两年付',
        self::TRIENNIALLY => '三年付',
        self::ONE_TIME => '一次性',
        self::FREE => '免费',
        self::ON_TRIAL => '试用机',
    ];

    /**
     * 周期对应的自然月数。一次性与免费不产生续期，记 0。
     *
     * @var array<string, int>
     */
    public const MONTHS = [
        self::MONTHLY => 1,
        self::QUARTERLY => 3,
        self::SEMIANNUALLY => 6,
        self::ANNUALLY => 12,
        self::BIENNIALLY => 24,
        self::TRIENNIALLY => 36,
        self::ONE_TIME => 0,
        self::FREE => 0,
        self::ON_TRIAL => 0,
    ];

    /**
     * 展示与排序用的规范顺序，由短到长。
     *
     * @var list<string>
     */
    public const ORDER = [
        self::MONTHLY,
        self::QUARTERLY,
        self::SEMIANNUALLY,
        self::ANNUALLY,
        self::BIENNIALLY,
        self::TRIENNIALLY,
        self::ONE_TIME,
        self::FREE,
        self::ON_TRIAL,
    ];

    /**
     * 支持下单与续费的周期白名单。
     *
     * 刻意窄于 LABELS：这是业务允许的取值集合（用于校验与下拉枚举），
     * 而 LABELS 是「任何已落库的值该怎么显示」。两者不可互相替代。
     *
     * @var list<string>
     */
    public const RENEWABLE = [
        self::MONTHLY,
        self::QUARTERLY,
        self::SEMIANNUALLY,
        self::ANNUALLY,
    ];

    /**
     * RENEWABLE 子集的「周期 => 标签」。
     *
     * 展开成常量表达式而非调用 labelsFor()，是因为 PHP 的 const 不允许函数调用，
     * 而各调用点需要的是 const（用于 match/array_key_exists 与类常量对外暴露）。
     * 逐项引用 LABELS，文案仍只有一处定义。
     *
     * @var array<string, string>
     */
    public const RENEWABLE_LABELS = [
        self::MONTHLY => self::LABELS[self::MONTHLY],
        self::QUARTERLY => self::LABELS[self::QUARTERLY],
        self::SEMIANNUALLY => self::LABELS[self::SEMIANNUALLY],
        self::ANNUALLY => self::LABELS[self::ANNUALLY],
    ];

    /**
     * RENEWABLE 子集的「周期 => 月数」。
     *
     * @var array<string, int>
     */
    public const RENEWABLE_MONTHS = [
        self::MONTHLY => self::MONTHS[self::MONTHLY],
        self::QUARTERLY => self::MONTHS[self::QUARTERLY],
        self::SEMIANNUALLY => self::MONTHS[self::SEMIANNUALLY],
        self::ANNUALLY => self::MONTHS[self::ANNUALLY],
    ];

    /** 多年付必须显式定价，普通上游仍按原四个周期生成价格。 */
    public const EXTENDED_MONTHS = self::RENEWABLE_MONTHS + [
        self::BIENNIALLY => self::MONTHS[self::BIENNIALLY],
        self::TRIENNIALLY => self::MONTHS[self::TRIENNIALLY],
    ];

    public const EXTENDED_LABELS = self::RENEWABLE_LABELS + [
        self::BIENNIALLY => self::LABELS[self::BIENNIALLY],
        self::TRIENNIALLY => self::LABELS[self::TRIENNIALLY],
    ];

    /**
     * 别名归一 + 去空白 + 转小写。无法识别时原样返回（保留原值便于排查脏数据）。
     */
    public static function normalize(?string $cycle): string
    {
        $normalized = strtolower(trim((string) $cycle));

        return self::ALIASES[$normalized] ?? $normalized;
    }

    /**
     * 周期 → 中文标签。未知值返回 $fallback；$fallback 为空串时回退到原始入参。
     */
    public static function label(?string $cycle, string $fallback = ''): string
    {
        $normalized = self::normalize($cycle);

        if (isset(self::LABELS[$normalized])) {
            return self::LABELS[$normalized];
        }

        if ($fallback !== '') {
            return $fallback;
        }

        return $normalized !== '' ? $normalized : '';
    }

    /**
     * 周期 → 月数。未知周期返回 null，便于调用方区分「0 个月」与「不认识」。
     */
    public static function months(?string $cycle): ?int
    {
        return self::MONTHS[self::normalize($cycle)] ?? null;
    }

    /**
     * 排序序号，值越小越靠前；未知周期排在所有已知周期之后。
     */
    public static function sortRank(?string $cycle): int
    {
        $index = array_search(self::normalize($cycle), self::ORDER, true);

        return $index === false ? count(self::ORDER) : $index;
    }

    /**
     * 按周期推进到期时间。未知周期与不产生续期的周期（一次性/免费）返回 null，
     * 由调用方决定兜底。
     *
     * 统一用 NoOverflow 变体：Carbon 的 addMonth()/addYear() 默认**允许溢出**，
     * 实测 2026-01-31 addMonth() 得到 2026-03-03、addMonths(3) 得到 2026-05-01，
     * 2024-02-29 addYear() 得到 2025-03-01。用在到期日上，「月付」会直接跳过 2 月，
     * 到期日每期向后漂移，账期与月份对不上。NoOverflow 夹到当月最后一天（2026-02-28）。
     *
     * 已知取舍：NoOverflow 不记忆原始锚定日，1 月 31 日续期为 2 月 28 日后，
     * 下一期从 2 月 28 日推进得到 3 月 28 日，锚定日会逐期回退。要修正需要单独存锚定日，
     * 不在本次范围内；相比「跳过整月」，逐期回退是更小且更可解释的偏差。
     */
    public static function advance(Carbon $base, ?string $cycle): ?Carbon
    {
        $months = self::months($cycle);
        if ($months === null || $months <= 0) {
            return null;
        }

        return $base->copy()->addMonthsNoOverflow($months);
    }

    /**
     * 取指定周期子集的「周期 => 标签」映射，保持 $cycles 给定的顺序。
     *
     * 供白名单场景使用：既保留窄集合语义，又让文案只有一处定义。
     *
     * @param  list<string>  $cycles
     * @return array<string, string>
     */
    public static function labelsFor(array $cycles): array
    {
        $labels = [];

        foreach ($cycles as $cycle) {
            $normalized = self::normalize($cycle);
            if (isset(self::LABELS[$normalized])) {
                $labels[$normalized] = self::LABELS[$normalized];
            }
        }

        return $labels;
    }

    /**
     * 取指定周期子集的「周期 => 月数」映射，保持 $cycles 给定的顺序。
     *
     * @param  list<string>  $cycles
     * @return array<string, int>
     */
    public static function monthsFor(array $cycles): array
    {
        $months = [];

        foreach ($cycles as $cycle) {
            $normalized = self::normalize($cycle);
            if (isset(self::MONTHS[$normalized])) {
                $months[$normalized] = self::MONTHS[$normalized];
            }
        }

        return $months;
    }
}
