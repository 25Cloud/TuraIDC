<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\UpstreamJwt;
use PHPUnit\Framework\TestCase;

/**
 * 上游（自签自验）JWT：签名与有效期。
 *
 * 安全审计观察：decode() 原来只在 exp 存在时检查，缺失 exp 的令牌永久有效。
 * 签发端（ZjmfUpstreamService::login）总会带 exp；缺失说明不是正常签发的令牌，
 * 必须拒绝。
 */
class UpstreamJwtTest extends TestCase
{
    private const KEY = 'unit-test-jwt-key';

    public function test_round_trip_with_exp(): void
    {
        $token = UpstreamJwt::encode(['uid' => 7, 'exp' => time() + 60], self::KEY);

        $claims = UpstreamJwt::decode($token, self::KEY);

        $this->assertIsArray($claims);
        $this->assertSame(7, (int) ($claims['uid'] ?? 0));
    }

    public function test_token_without_exp_is_rejected(): void
    {
        $token = UpstreamJwt::encode(['uid' => 7, 'iat' => time()], self::KEY);

        $this->assertNull(UpstreamJwt::decode($token, self::KEY), '缺 exp 的令牌不得再长期有效');
    }

    public function test_expired_token_is_rejected(): void
    {
        $token = UpstreamJwt::encode(['uid' => 7, 'exp' => time() - 1], self::KEY);

        $this->assertNull(UpstreamJwt::decode($token, self::KEY));
    }

    public function test_non_numeric_exp_is_rejected(): void
    {
        $token = UpstreamJwt::encode(['uid' => 7, 'exp' => 'never'], self::KEY);

        $this->assertNull(UpstreamJwt::decode($token, self::KEY));
    }

    public function test_tampered_token_is_rejected(): void
    {
        $token = UpstreamJwt::encode(['uid' => 7, 'exp' => time() + 60], self::KEY);

        $this->assertNull(UpstreamJwt::decode($token, 'another-key'));
    }
}
