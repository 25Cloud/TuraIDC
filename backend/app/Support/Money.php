<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 金额运算集中工具。
 *
 * 单位为「元」，与 DB 的 decimal(12,2) 及各端 API 契约一致。
 *
 * 实现方式：以原生 float 参与运算，并在每个运算的**末尾一次性**舍入到分位。
 * 这消掉了 0.1 + 0.2 = 0.30000000000000004 这类表示误差——最终舍入会把它归一为 0.30。
 * 注意是「一次舍入」而非「逐项舍入」：add() 先对全部入参求和再舍入，
 * 因此小于一分的多个入参可以累积成一分（如 add(0.004, 0.004) = 0.01）。
 * 各业务若绕过本类自行做 float 运算，就失去这层归一，这是本类存在的意义。
 *
 * 精度边界（本项目金额量级下不构成问题，但需知悉）：
 * - 未使用 bcmath 等高精度扩展。composer.json 未声明 ext-bcmath、README 的扩展清单
 *   也没有它（仅 Docker 镜像装了），在此依赖它会给宝塔等部署引入未声明的硬依赖。
 * - 因此这里不是任意精度的十进制运算，而是「双精度运算 + 分位舍入」。
 *   对 decimal(12,2) 的取值范围与常规明细数量，最终舍入足以吸收中间误差；
 *   真正会失效的是累加项数达到天文量级的场景，本项目不存在。
 * - 除法只做「除后取整到分」，不处理余数分摊：若需把一笔金额拆成多份且各份之和
 *   必须严格等于原额（多明细分摊、按天折算差价等），逐份调用 divide() 会产生
 *   若干分的差额，那类场景需要显式的余数归属策略。
 */
final class Money
{
    private const SCALE = 2;

    /** 金额比较容差（0.0001 元；两侧均已先 round 到分位） */
    private const EPSILON = 0.0001;

    public static function round(mixed $value): float
    {
        return round((float) ($value ?? 0), self::SCALE);
    }

    public static function add(mixed ...$values): float
    {
        return self::round(array_sum(array_map(static fn (mixed $value): float => (float) ($value ?? 0), $values)));
    }

    public static function subtract(mixed $minuend, mixed $subtrahend): float
    {
        return self::round((float) ($minuend ?? 0) - (float) ($subtrahend ?? 0));
    }

    public static function multiply(mixed $a, mixed $b): float
    {
        return self::round((float) ($a ?? 0) * (float) ($b ?? 0));
    }

    public static function divide(mixed $a, mixed $b): float
    {
        $divisor = (float) ($b ?? 0);

        // 除零是调用方错误，显式抛错避免静默返回 0 掩盖真实除零。
        if ($divisor == 0) {
            throw new \DivisionByZeroError('金额除法除数不能为 0');
        }

        return self::round((float) ($a ?? 0) / $divisor);
    }

    /**
     * 金额相等比较（含容差）。
     */
    public static function equals(mixed $a, mixed $b): bool
    {
        return abs(self::round($a) - self::round($b)) <= self::EPSILON;
    }

    public static function format(mixed $value): string
    {
        return number_format(self::round($value), 2, '.', '');
    }

    /**
     * 金额转整数分。
     *
     * 与上面的 float 运算并存，不是重复：两者解决的精度问题不同。
     *
     * - add/multiply 走 float + 末尾一次舍入，适合「一次运算、结果落库」的常规场景；
     * - toCents/fromCents 走**字符串切分**，全程不进 float，适合
     *   「多笔金额累加后必须与逐笔金额之和严格相等」的对账场景（开票金额、信用额度）。
     *
     * 为什么后者不能用 float：float 的表示误差在累加中会累积，
     * 而开票金额要与税务系统逐笔核对，差一分就是账不平。
     * 字符串切分没有这个问题——它把十进制字面量直接按位拆开，不存在二进制近似。
     *
     * 输入通常是 DB 的 decimal 字段（读出来是字符串），因此直接按小数点切分。
     */
    public static function toCents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $string = (string) $value;
        $negative = str_starts_with($string, '-');
        $string = ltrim($string, '-+');

        $parts = explode('.', $string, 2);
        $integer = (int) ($parts[0] === '' ? '0' : $parts[0]);

        // 补足到 3 位：第 3 位用于四舍五入（decimal(12,2) 不会有第 3 位，防御性处理）
        $fraction = str_pad(substr(($parts[1] ?? '').'000', 0, 3), 3, '0');

        $cents = $integer * 100 + (int) substr($fraction, 0, 2);
        if ((int) substr($fraction, 2, 1) >= 5) {
            $cents++;
        }

        return $negative ? -$cents : $cents;
    }

    /**
     * 整数分转金额字符串。
     */
    public static function fromCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * 按指定小数位格式化（多币种用：JPY 是 0 位，多数币种 2 位）。
     */
    public static function formatWithDecimals(mixed $value, int $decimals): string
    {
        $decimals = max(0, min($decimals, 4));

        // 走字符串切分而不是 (float) + number_format：
        // 后者在 1234567890123.45 这类大额上会因双精度只有 15-17 位有效数字
        // 而丢位（末位变 44 或 46），金额接口因此失去精确保证。
        $string = trim((string) ($value ?? ''));
        if ($string === '') {
            $string = '0';
        }

        $negative = str_starts_with($string, '-');
        $string = ltrim($string, '-+');

        // 非法输入（含字母等）回退到 float 路径，保证不抛异常
        if (preg_match('/^\d*(\.\d*)?$/', $string) !== 1) {
            return number_format((float) ($value ?? 0), $decimals, '.', '');
        }

        $parts = explode('.', $string, 2);
        $integer = ltrim($parts[0], '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = $parts[1] ?? '';

        if ($decimals === 0) {
            // 0 位小数按四舍五入取整：末位 >= 5 进一
            $roundUp = isset($fraction[0]) && (int) $fraction[0] >= 5;
            $result = $roundUp ? (string) ((int) $integer + 1) : $integer;

            return ($negative && $result !== '0' ? '-' : '').$result;
        }

        // 补足到 decimals+1 位：多出的一位用于四舍五入
        $padded = str_pad($fraction, $decimals + 1, '0');
        $kept = substr($padded, 0, $decimals);
        $roundUp = (int) $padded[$decimals] >= 5;

        if ($roundUp) {
            // 用整数运算进位，避免再引入浮点
            $combined = (int) ($integer.$kept) + 1;
            $combinedStr = str_pad((string) $combined, strlen($integer) + $decimals, '0', STR_PAD_LEFT);
            $integer = substr($combinedStr, 0, -$decimals);
            $kept = substr($combinedStr, -$decimals);
        }

        $result = $integer.'.'.$kept;

        return ($negative && $integer !== '0' ? '-' : '').$result;
    }
}
