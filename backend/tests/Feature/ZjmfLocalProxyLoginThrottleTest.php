<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use App\Services\ZjmfUpstream\ZjmfUpstreamService;
use App\Support\UpstreamJwt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ZjmfLocalProxyLoginThrottleTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v2/zjmf/local';

    private User $buyer;

    private array $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.17']);
        $this->buyer = User::factory()->create();
        $this->credentials = app(UpstreamApiCredentialService::class)->enable($this->buyer);
        config([
            'services.zjmf_upstream.enabled' => true,
            'services.zjmf_upstream.local_products' => json_encode([$this->buyer->id => [1]]),
        ]);
        $this->freezeTime();
    }

    public function test_three_page_bursts_issue_separate_local_sessions_and_stop_at_the_limit(): void
    {
        $key = app(ZjmfUpstreamService::class)->jwtKey('local');
        $sessions = [];
        $this->getJson(self::BASE.'/console/v1/cart')->assertJsonPath('status', 405);

        for ($i = 0; $i < 25; $i++) {
            $jwt = $this->login()->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
                ->assertJsonPath('status', 200)->assertJsonMissingPath('data.jwt')->json('jwt');
            $claims = UpstreamJwt::decode($jwt, $key);
            $this->assertSame((int) $this->buyer->id, $claims['uid'] ?? null);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', (string) ($claims['jti'] ?? ''));
            $sessions[] = $claims['jti'];
        }

        $this->assertCount(25, array_unique($sessions));
        $this->getJson(self::BASE.'/console/v1/cart', ['Authorization' => 'Bearer '.$jwt])->assertJsonPath('status', 200);
        $this->login()->assertOk()->assertExactJson(['status' => 400, 'msg' => '请求过于频繁，请稍后再试']);
        $this->travel(6)->seconds();
        $this->login()->assertJsonPath('status', 200);
    }

    public function test_a_warm_login_still_checks_password_ip_expiry_and_product_authorization(): void
    {
        $this->login()->assertJsonPath('status', 200);
        $this->buyer->forceFill(['api_ip_allowlist' => ['198.51.100.18']])->save();
        $this->assertRejected('鉴权失败：当前 IP 不在凭据白名单内');
        $this->buyer->forceFill(['api_ip_allowlist' => null])->save();

        $this->login()->assertJsonPath('status', 200);
        $this->buyer->forceFill(['api_expires_at' => now()->subMinute()])->save();
        $this->assertRejected('鉴权失败：上游 API 凭据已过期');
        $this->buyer->forceFill(['api_expires_at' => null])->save();

        $this->login()->assertJsonPath('status', 200);
        config(['services.zjmf_upstream.local_products' => '{}']);
        $this->assertRejected('鉴权失败：未授权本地代理商品');
        config(['services.zjmf_upstream.local_products' => json_encode([$this->buyer->id => [1]])]);

        $this->login()->assertJsonPath('status', 200);
        app(UpstreamApiCredentialService::class)->resetPassword($this->buyer);
        $this->assertRejected('鉴权失败');
    }

    private function login(): TestResponse
    {
        return $this->post(self::BASE.'/zjmf_api_login', $this->credentials);
    }

    private function assertRejected(string $message): void
    {
        $this->login()->assertOk()->assertExactJson(['status' => 400, 'msg' => $message]);
    }
}
