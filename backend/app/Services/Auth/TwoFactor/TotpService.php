<?php

declare(strict_types=1);

namespace App\Services\Auth\TwoFactor;

use Illuminate\Support\Facades\Hash;

/**
 * TOTP（RFC 6238）与恢复码的纯算法实现。
 *
 * 本机没有 composer，禁止引入第三方包，因此 base32 编解码、HMAC 动态截断、
 * 恢复码生成全部手写在类内。类里不含任何 IO（DB/缓存/日志），
 * 便于单测直接验证算法正确性。
 *
 * 纪律：**任何方法都不得把 secret 或 otpauth URI 写进日志、异常消息。**
 * 调用方（TwoFactorService / 控制器）同样遵守这条；TODO 审计时按此检查。
 */
class TotpService
{
    /** RFC 4648 base32 字母表 */
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * 恢复码字母表：Crockford base32 去掉 0/O/1/I 四个易混字符，
     * 用户手抄到纸上再敲回来时不会因为字形相似而永久丢号。
     */
    private const RECOVERY_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** 恢复码长度 */
    public const RECOVERY_CODE_LENGTH = 10;

    /** 时间步长（秒） */
    public const PERIOD = 30;

    /** 验证码位数 */
    public const DIGITS = 6;

    /** 密钥字节数：RFC 4226 推荐 160 bit */
    private const SECRET_BYTES = 20;

    /**
     * 生成新的 TOTP 密钥（20 字节随机 → base32，无填充，32 字符）。
     */
    public function generateSecret(): string
    {
        return $this->base32Encode(random_bytes(self::SECRET_BYTES));
    }

    /**
     * 生成 otpauth:// URI，供二维码渲染。
     *
     * 格式：otpauth://totp/{issuer}:{account}?secret=…&issuer=…&digits=6&period=30
     * 标签与 issuer 都要 rawurlencode：站点名带空格/中文时，未编码的 URI
     * 会让多数验证器 App 解析失败。
     */
    public function otpauthUri(string $secret, string $account, string $issuer): string
    {
        $normalizedSecret = $this->normalizeSecret($secret);
        $normalizedIssuer = trim($issuer) !== '' ? trim($issuer) : 'TuraIDC';
        $normalizedAccount = trim($account) !== '' ? trim($account) : 'account';

        $label = rawurlencode($normalizedIssuer).':'.rawurlencode($normalizedAccount);

        $query = http_build_query([
            'secret' => $normalizedSecret,
            'issuer' => $normalizedIssuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'otpauth://totp/'.$label.'?'.$query;
    }

    /**
     * 校验用户输入的 6 位验证码。
     *
     * window=1 即接受当前时间步及前后各一步（±30 秒），覆盖时钟漂移与用户手速，
     * 同时把有效码的搜索空间限制在 3 个时间步内。
     */
    public function verifyCode(string $secret, string $code, int $window = 1): bool
    {
        $normalizedCode = $this->normalizeOtpCode($code);
        if ($normalizedCode === null) {
            return false;
        }

        $normalizedSecret = $this->normalizeSecret($secret);
        if ($normalizedSecret === '') {
            return false;
        }

        $window = max(0, $window);
        $currentStep = intdiv(time(), self::PERIOD);

        // 全量比对，不做短路：不同时间步之间没有信息量差异，
        // 但保持常量时间写法可避免将来有人把 hash_equals 误改成 === 时引入时序差异。
        $matched = false;
        for ($offset = -$window; $offset <= $window; $offset++) {
            $expected = $this->codeForStep($normalizedSecret, $currentStep + $offset);
            if (hash_equals($expected, $normalizedCode)) {
                $matched = true;
            }
        }

        return $matched;
    }

    /**
     * 计算指定时间戳对应的验证码（测试与调试用，也是 verifyCode 的内部实现）。
     */
    public function codeForTimestamp(string $secret, int $timestamp): string
    {
        return $this->codeForStep($this->normalizeSecret($secret), intdiv($timestamp, self::PERIOD));
    }

    /**
     * 计算某个时间步的验证码：HMAC-SHA1 后做 RFC 4226 动态截断，再取 6 位。
     */
    private function codeForStep(string $secret, int $step): string
    {
        $key = $this->base32Decode($secret);

        // 时间计数器打包成大端 64 位（PHP 的 pack('J') 依赖 64 位平台，J 即无符号大端）
        $binaryCounter = pack('J', $step);
        $hash = hash_hmac('sha1', $binaryCounter, $key, true);

        $offset = ord($hash[19]) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        );

        $modulo = 10 ** self::DIGITS;

        return str_pad((string) ($truncated % $modulo), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * 生成一批恢复码（默认 10 个，每个 10 位）。
     *
     * @return list<string>
     */
    public function generateRecoveryCodes(int $count = 10): array
    {
        $count = max(1, $count);
        $codes = [];

        for ($i = 0; $i < $count; $i++) {
            $codes[] = $this->randomRecoveryCode();
        }

        return $codes;
    }

    private function randomRecoveryCode(): string
    {
        $maxIndex = strlen(self::RECOVERY_ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < self::RECOVERY_CODE_LENGTH; $i++) {
            // random_int 而不是 mt_rand：恢复码等同于一次登录凭证，不能是可预测序列
            $code .= self::RECOVERY_ALPHABET[random_int(0, $maxIndex)];
        }

        return $code;
    }

    /**
     * 恢复码统一归一化：去空格与连字符、转大写。
     * 用户从纸上抄回来的码常带空格或自己加的分隔符。
     */
    public function normalizeRecoveryCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(trim($code), 'UTF-8')) ?? '';
    }

    public function hashRecoveryCode(string $code): string
    {
        return Hash::make($this->normalizeRecoveryCode($code));
    }

    /**
     * 在给定哈希列表里查找匹配项。
     *
     * @param  array<int, string>  $hashes
     * @return int|null 命中索引；未命中返回 null
     */
    public function verifyRecoveryCode(string $code, array $hashes): ?int
    {
        $normalized = $this->normalizeRecoveryCode($code);
        if ($normalized === '') {
            return null;
        }

        foreach (array_values($hashes) as $index => $hash) {
            $storedHash = (string) $hash;
            if ($storedHash === '') {
                continue;
            }

            if (Hash::check($normalized, $storedHash)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * 去掉展示里的空格/连字符并转大写，非法字符一律剔除。
     */
    private function normalizeSecret(string $secret): string
    {
        return preg_replace('/[^A-Z2-7]/', '', mb_strtoupper(trim($secret), 'UTF-8')) ?? '';
    }

    /**
     * 6 位验证码归一化：允许用户带空格（「123 456」），其余一律判非法。
     */
    private function normalizeOtpCode(string $code): ?string
    {
        $normalized = preg_replace('/\s+/', '', $code) ?? '';

        if (strlen($normalized) !== self::DIGITS || ! ctype_digit($normalized)) {
            return null;
        }

        return $normalized;
    }

    /**
     * RFC 4648 base32 编码（无 '=' 填充）。
     */
    public function base32Encode(string $bytes): string
    {
        if ($bytes === '') {
            return '';
        }

        $bits = '';
        $length = strlen($bytes);

        for ($i = 0; $i < $length; $i++) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }

        $output = '';
        foreach (str_split($bits, 5) as $chunk) {
            // 末组不足 5 位时右侧补零，这与 RFC 4648 的填充语义等价（只是不写 '='）。
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $output .= self::BASE32_ALPHABET[bindec($chunk)];
        }

        return $output;
    }

    /**
     * RFC 4648 base32 解码（容忍小写、空格与 '=' 填充）。
     */
    public function base32Decode(string $encoded): string
    {
        $normalized = $this->normalizeSecret($encoded);
        if ($normalized === '') {
            return '';
        }

        $bits = '';
        $length = strlen($normalized);

        for ($i = 0; $i < $length; $i++) {
            $index = strpos(self::BASE32_ALPHABET, $normalized[$i]);
            if ($index === false) {
                return '';
            }

            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        // 丢弃末尾不足 8 位的补齐位
        $bits = substr($bits, 0, intdiv(strlen($bits), 8) * 8);

        $output = '';
        foreach (str_split($bits, 8) as $chunk) {
            // str_split 不会产出空串，只需挡掉末尾不足 8 位的补齐块
            if (strlen($chunk) < 8) {
                continue;
            }

            $output .= chr(bindec($chunk));
        }

        return $output;
    }
}
