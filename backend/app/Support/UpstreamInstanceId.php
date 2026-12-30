<?php

declare(strict_types=1);

namespace App\Support;

final class UpstreamInstanceId
{
    /**
     * 数字上游保留原来的整数类型；带前缀的标识不能按数字或路径解释。
     */
    public static function normalize(mixed $value): int|string|null
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (! is_string($value) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,119}$/D', $value) !== 1) {
            return null;
        }
        if (ctype_digit($value)) {
            $digits = ltrim($value, '0');
            if ($digits === '') {
                return null;
            }

            return (string) (int) $digits === $digits ? (int) $digits : $value;
        }

        return $value;
    }
}
