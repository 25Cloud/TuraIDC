<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Unit;

use App\Support\SecretSigner;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;

/**
 * SecretSigner fail-closed HMAC 签名原语单元测试。
 */
final class SecretSignerTest extends TestCase
{
    #[DataProvider('blankSecretProvider')]
    public function test_constructor_rejects_empty_or_whitespace_secrets(string $secret): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SecretSigner($secret);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blankSecretProvider(): array
    {
        return [
            'empty' => [''],
            'spaces' => ['    '],
            'tabs and newlines' => ["\t\r\n"],
        ];
    }

    #[DataProvider('weakOrUnknownAlgorithmProvider')]
    public function test_constructor_rejects_disallowed_algorithms(string $algorithm): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SecretSigner('unit-test-secret-material-01', $algorithm);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function weakOrUnknownAlgorithmProvider(): array
    {
        return [
            'md5' => ['md5'],
            'MD5 uppercase' => ['MD5'],
            'sha1' => ['sha1'],
            'SHA1 uppercase' => ['SHA1'],
            'none' => ['none'],
            'empty' => [''],
            'crc32' => ['crc32'],
            'ripemd160' => ['ripemd160'],
            'unknown' => ['hmac-fake'],
        ];
    }

    #[DataProvider('allowedAlgorithmProvider')]
    public function test_sign_and_verify_hex_and_base64url_positive_controls(
        string $algorithm,
        int $expectedHexLength,
    ): void {
        $signingMaterial = str_repeat('a', 32);
        $payload = "POST\n/api/v2/webhooks/notify\n1766745600\nnonce-12345678";
        $signer = new SecretSigner($signingMaterial, strtoupper($algorithm));

        $this->assertSame($algorithm, $signer->algorithm());

        $hex = $signer->signHex($payload);
        $this->assertSame($expectedHexLength, strlen($hex));
        $this->assertSame(hash_hmac($algorithm, $payload, $signingMaterial), $hex);
        $this->assertTrue($signer->verifyHex($payload, $hex));
        $this->assertTrue($signer->verifyHex($payload, strtoupper($hex)));

        $b64Url = $signer->signBase64Url($payload);
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9\-_]+\z/', $b64Url);
        $this->assertStringNotContainsString('=', $b64Url);
        $this->assertStringNotContainsString('+', $b64Url);
        $this->assertStringNotContainsString('/', $b64Url);
        $this->assertTrue($signer->verifyBase64Url($payload, $b64Url));
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function allowedAlgorithmProvider(): array
    {
        return [
            'sha256' => ['sha256', 64],
            'sha384' => ['sha384', 96],
            'sha512' => ['sha512', 128],
        ];
    }

    public function test_verify_rejects_forged_tampered_and_malformed_signatures(): void
    {
        $signer = new SecretSigner('unit-test-secret-material-03', 'sha256');
        $otherSecretSigner = new SecretSigner('unit-test-secret-material-04', 'sha256');
        $otherAlgoSigner = new SecretSigner('unit-test-secret-material-03', 'sha512');

        $payload = 'order=1001&amount=99.00';
        $validHex = $signer->signHex($payload);
        $validB64Url = $signer->signBase64Url($payload);

        // 篡改原文
        $this->assertFalse($signer->verifyHex($payload.'&extra=1', $validHex));
        $this->assertFalse($signer->verifyBase64Url($payload.'&extra=1', $validB64Url));

        // 篡改签名最后一位
        $forgedHex = substr($validHex, 0, -1).($validHex[-1] === '0' ? '1' : '0');
        $forgedB64Url = substr($validB64Url, 0, -1).($validB64Url[-1] === 'A' ? 'B' : 'A');
        $this->assertFalse($signer->verifyHex($payload, $forgedHex));
        $this->assertFalse($signer->verifyBase64Url($payload, $forgedB64Url));

        // 手工拼装空白、截断、填充符、非合法字符
        $this->assertFalse($signer->verifyHex($payload, ''));
        $this->assertFalse($signer->verifyHex($payload, ' '.$validHex));
        $this->assertFalse($signer->verifyHex($payload, substr($validHex, 0, 32)));
        $this->assertFalse($signer->verifyHex($payload, str_repeat('g', 64)));

        $this->assertFalse($signer->verifyBase64Url($payload, ''));
        $this->assertFalse($signer->verifyBase64Url($payload, $validB64Url.'='));
        $this->assertFalse($signer->verifyBase64Url($payload, ' '.$validB64Url));
        $this->assertFalse($signer->verifyBase64Url($payload, strtr($validB64Url, '-_', '+/').'='));

        // 不同密钥或不同算法互不通过
        $this->assertFalse($otherSecretSigner->verifyHex($payload, $validHex));
        $this->assertFalse($otherSecretSigner->verifyBase64Url($payload, $validB64Url));
        $this->assertFalse($otherAlgoSigner->verifyHex($payload, $validHex));
        $this->assertFalse($otherAlgoSigner->verifyBase64Url($payload, $validB64Url));
    }

    public function test_sensitive_parameter_attributes_and_debug_info_redaction(): void
    {
        $signingMaterial = 'fixture-'.bin2hex(random_bytes(8));
        $signer = new SecretSigner($signingMaterial);

        $debugInfo = $signer->__debugInfo();
        $this->assertSame('sha256', $debugInfo['algorithm']);
        $this->assertTrue($debugInfo['configured']);
        $this->assertStringNotContainsString($signingMaterial, var_export($debugInfo, true));

        $ctorParam = (new ReflectionMethod(SecretSigner::class, '__construct'))->getParameters()[0];
        $this->assertNotEmpty($ctorParam->getAttributes(SensitiveParameter::class));

        $verifyHexParam = (new ReflectionMethod(SecretSigner::class, 'verifyHex'))->getParameters()[1];
        $this->assertNotEmpty($verifyHexParam->getAttributes(SensitiveParameter::class));

        $verifyB64Param = (new ReflectionMethod(SecretSigner::class, 'verifyBase64Url'))->getParameters()[1];
        $this->assertNotEmpty($verifyB64Param->getAttributes(SensitiveParameter::class));
    }

    public function test_serialization_is_blocked_to_prevent_secret_leakage(): void
    {
        $signer = new SecretSigner('fixture-'.bin2hex(random_bytes(8)));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('SecretSigner does not support serialization.');

        serialize($signer);
    }
}
