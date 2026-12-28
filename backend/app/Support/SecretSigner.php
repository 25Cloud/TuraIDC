<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support;

use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/**
 * 统一 fail-closed HMAC 签名与验签原语。
 *
 * 安全基线：
 * - 空密钥或仅空白密钥构造即抛出异常，禁止降级签发与放行；
 * - 强制算法白名单（仅允许 sha256 / sha384 / sha512），拒绝 md5 / sha1 / none 等弱算法；
 * - 验签强制使用常量时间比对 hash_equals()，防止时序侧信道攻击。
 */
final readonly class SecretSigner
{
    public const string DEFAULT_ALGORITHM = 'sha256';

    /** @var list<string> */
    public const array ALLOWED_ALGORITHMS = [
        'sha256',
        'sha384',
        'sha512',
    ];

    private string $secret;

    private string $algorithm;

    public function __construct(
        #[SensitiveParameter]
        string $secret,
        string $algorithm = self::DEFAULT_ALGORITHM,
    ) {
        if (trim($secret) === '') {
            throw new InvalidArgumentException('签名密钥不能为空或仅包含空白字符');
        }

        $normalizedAlgorithm = strtolower(trim($algorithm));
        if (! in_array($normalizedAlgorithm, self::ALLOWED_ALGORITHMS, true)) {
            throw new InvalidArgumentException(sprintf('不支持的签名算法：%s', $algorithm));
        }

        $this->secret = $secret;
        $this->algorithm = $normalizedAlgorithm;
    }

    /**
     * 返回当前启用的签名算法名称。
     */
    public function algorithm(): string
    {
        return $this->algorithm;
    }

    /**
     * 计算小写十六进制 HMAC 签名。
     */
    public function signHex(string $payload): string
    {
        return hash_hmac($this->algorithm, $payload, $this->secret);
    }

    /**
     * 计算无填充 RFC 4648 Base64URL 编码的 HMAC 签名。
     */
    public function signBase64Url(string $payload): string
    {
        $raw = hash_hmac($this->algorithm, $payload, $this->secret, true);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * 校验十六进制 HMAC 签名（大小写不敏感，严格拒绝空白与非十六进制字符）。
     */
    public function verifyHex(
        string $payload,
        #[SensitiveParameter]
        string $signature,
    ): bool {
        if ($signature === '' || preg_match('/\A[a-fA-F0-9]+\z/', $signature) !== 1) {
            return false;
        }

        $expected = $this->signHex($payload);

        return hash_equals($expected, strtolower($signature));
    }

    /**
     * 校验无填充 Base64URL HMAC 签名（严格拒绝标准 Base64 字符、填充符及空白）。
     */
    public function verifyBase64Url(
        string $payload,
        #[SensitiveParameter]
        string $signature,
    ): bool {
        if ($signature === '' || preg_match('/\A[A-Za-z0-9\-_]+\z/', $signature) !== 1) {
            return false;
        }

        $expected = $this->signBase64Url($payload);

        return hash_equals($expected, $signature);
    }

    /**
     * 防止 var_dump 等调试输出意外泄露明文密钥。
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'algorithm' => $this->algorithm,
            'configured' => true,
        ];
    }

    /**
     * 禁止序列化，避免签名密钥随缓存、队列或会话载荷落盘泄露。
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('SecretSigner does not support serialization.');
    }
}
