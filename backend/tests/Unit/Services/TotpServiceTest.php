<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\Auth\TwoFactor\TotpService;
use Tests\TestCase;

/**
 * TOTP / base32 / 恢复码算法的纯单测（不碰 DB）。
 *
 * 手写实现的风险全在这里兜：RFC 6238 的官方测试向量是唯一可靠的对表基准，
 * 只测「自己生成、自己验证」会掩盖「双方都错」的实现错误。
 */
class TotpServiceTest extends TestCase
{
    private TotpService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new TotpService;
    }

    public function test_generate_secret_is_base32_encoded_160_bit(): void
    {
        $secret = $this->service->generateSecret();

        // 20 字节 → base32 每 5 bit 一个字符 → 32 个字符，无填充
        $this->assertSame(32, strlen($secret));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);

        // 解码回原文必须正好 20 字节
        $this->assertSame(20, strlen($this->service->base32Decode($secret)));

        // 每次生成都必须是新的随机密钥
        $this->assertNotSame($secret, $this->service->generateSecret());
    }

    public function test_otpauth_uri_carries_required_parameters(): void
    {
        $secret = 'JBSWY3DPEHPK3PXP';
        $uri = $this->service->otpauthUri($secret, 'user@example.com', '图拉云 IDC');

        $this->assertStringStartsWith('otpauth://totp/', $uri);
        // 标签里的 issuer 与 account 必须分别编码，冒号分隔
        $this->assertStringContainsString(rawurlencode('图拉云 IDC').':user%40example.com', $uri);
        $this->assertStringContainsString('secret='.$secret, $uri);
        $this->assertStringContainsString('issuer='.rawurlencode('图拉云 IDC'), $uri);
        $this->assertStringContainsString('digits=6', $uri);
        $this->assertStringContainsString('period=30', $uri);
    }

    public function test_code_matches_rfc6238_reference_vector(): void
    {
        // RFC 6238 附录 B：种子 "12345678901234567890"（ASCII），SHA1，T=59，
        // 8 位结果 94287082；本产品用 6 位，取后 6 位即 287082。
        $secret = $this->service->base32Encode('12345678901234567890');

        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $this->assertSame('287082', $this->service->codeForTimestamp($secret, 59));

        // T=1111111109 的 RFC 向量是 07081804 → 6 位 081804
        $this->assertSame('081804', $this->service->codeForTimestamp($secret, 1111111109));
    }

    public function test_verify_accepts_current_step_and_adjacent_window(): void
    {
        $secret = $this->service->generateSecret();
        $now = time();

        $this->assertTrue($this->service->verifyCode($secret, $this->service->codeForTimestamp($secret, $now)));
        $this->assertTrue($this->service->verifyCode($secret, $this->service->codeForTimestamp($secret, $now - 30)));
        $this->assertTrue($this->service->verifyCode($secret, $this->service->codeForTimestamp($secret, $now + 30)));

        // window=1 之外必须拒绝：±3 个步长（90 秒）已经超出容错范围
        $this->assertFalse($this->service->verifyCode($secret, $this->service->codeForTimestamp($secret, $now - 90)));
        $this->assertFalse($this->service->verifyCode($secret, $this->service->codeForTimestamp($secret, $now + 90)));
    }

    public function test_verify_rejects_wrong_and_malformed_codes(): void
    {
        $secret = $this->service->generateSecret();
        $valid = $this->service->codeForTimestamp($secret, time());
        $wrong = $valid === '000000' ? '111111' : '000000';

        $this->assertFalse($this->service->verifyCode($secret, $wrong));
        // 非 6 位 / 非数字 / 空串一律拒绝，不做「补零后碰运气」
        $this->assertFalse($this->service->verifyCode($secret, substr($valid, 0, 5)));
        $this->assertFalse($this->service->verifyCode($secret, $valid.'0'));
        $this->assertFalse($this->service->verifyCode($secret, 'abcdef'));
        $this->assertFalse($this->service->verifyCode($secret, ''));
        // 密钥为空时也不允许通过
        $this->assertFalse($this->service->verifyCode('', $valid));

        // 用户手输带空格（「123 456」）应被接受
        $spaced = substr($valid, 0, 3).' '.substr($valid, 3);
        $this->assertTrue($this->service->verifyCode($secret, $spaced));
    }

    public function test_recovery_codes_use_unambiguous_alphabet(): void
    {
        $codes = $this->service->generateRecoveryCodes(10);

        $this->assertCount(10, $codes);
        $this->assertSame($codes, array_values(array_unique($codes)));

        foreach ($codes as $code) {
            $this->assertSame(TotpService::RECOVERY_CODE_LENGTH, strlen($code));
            $this->assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{10}$/', $code);
            // Crockford 去混淆：0/O/1/I 绝不出现在恢复码里
            $this->assertDoesNotMatchRegularExpression('/[01OI]/', $code);
        }
    }

    public function test_recovery_code_hash_roundtrip(): void
    {
        $code = 'AB12CD34EF';
        $hashes = [
            $this->service->hashRecoveryCode('ZZZZZZZZZZ'),
            $this->service->hashRecoveryCode($code),
        ];

        $this->assertSame(1, $this->service->verifyRecoveryCode($code, $hashes));
        // 归一化：大小写与分隔符不影响命中
        $this->assertSame(1, $this->service->verifyRecoveryCode('ab12-cd34-ef', $hashes));
        $this->assertNull($this->service->verifyRecoveryCode('AB12CD34EG', $hashes));
        $this->assertNull($this->service->verifyRecoveryCode('', $hashes));
    }

    public function test_base32_roundtrip(): void
    {
        // RFC 4648 官方示例：'foo' → 'MZXW6'（去掉填充后）
        $this->assertSame('MZXW6', $this->service->base32Encode('foo'));
        $this->assertSame('foo', $this->service->base32Decode('MZXW6==='));
        $this->assertSame('foo', $this->service->base32Decode('mzxw6'));

        foreach ([1, 5, 20, 64] as $length) {
            $raw = random_bytes($length);
            $this->assertSame($raw, $this->service->base32Decode($this->service->base32Encode($raw)));
        }

        $this->assertSame('', $this->service->base32Encode(''));
        $this->assertSame('', $this->service->base32Decode(''));
        // 含非法字符（0/1/8/9）的输入解码为空串，而不是猜一个结果
        $this->assertSame('', $this->service->base32Decode('0189'));
    }
}
