<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Auth\TwoFactor\LoginChallengeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 两步验证挑战的入口护栏。
 *
 * 这组用例刻意不落任何业务表：challenge 的解析只依赖缓存，所以「无效/跨端/UA 不符
 * 的挑战必须被 410 拒掉」这条不变量可以在任何环境里跑，也顺带证明
 * 「免鉴权入口 + 命名限流器 + 控制器 + AuthService 依赖注入」整条链路是通的。
 */
class TwoFactorChallengeGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::store('redis_volatile')->flush();
    }

    public function test_two_factor_routes_are_registered(): void
    {
        $routes = collect(Route::getRoutes())
            ->map(fn ($route): string => $route->methods()[0].' '.$route->uri())
            ->all();

        foreach ([
            'POST api/v2/client/login/2fa',
            'POST api/v2/admin/login/2fa',
            'GET api/v2/client/auth/2fa/status',
            'POST api/v2/client/auth/2fa/setup',
            'POST api/v2/client/auth/2fa/enable',
            'POST api/v2/client/auth/2fa/disable',
            'POST api/v2/client/auth/2fa/recovery-codes',
            'GET api/v2/admin/auth/2fa/status',
            'DELETE api/v2/admin/staff/{staff}/2fa',
        ] as $expected) {
            $this->assertContains($expected, $routes, "缺少路由：{$expected}");
        }
    }

    public function test_unknown_challenge_is_rejected_without_issuing_token(): void
    {
        $this->postJson('/api/v2/client/login/2fa', [
            'challenge_token' => 'not-a-real-challenge',
            'code' => '123456',
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000)
            ->assertJsonMissingPath('data.token');

        $this->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => 'not-a-real-challenge',
            'code' => '123456',
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_challenge_cannot_cross_between_client_and_admin(): void
    {
        $challenge = app(LoginChallengeService::class)
            ->issue('client', 123, 'password', '127.0.0.1', 'agent-a');

        // 同一枚挑战号拿到管理端入口必须被拒，否则「客户端会话」可以升级成管理端会话
        $this->withHeaders(['User-Agent' => 'agent-a'])
            ->postJson('/api/v2/admin/login/2fa', [
                'challenge_token' => $challenge['challenge_token'],
                'code' => '123456',
            ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_challenge_bound_to_user_agent_cannot_be_replayed_elsewhere(): void
    {
        $challenge = app(LoginChallengeService::class)
            ->issue('client', 123, 'password', '127.0.0.1', 'agent-a');

        $this->withHeaders(['User-Agent' => 'agent-b'])
            ->postJson('/api/v2/client/login/2fa', [
                'challenge_token' => $challenge['challenge_token'],
                'code' => '123456',
            ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_challenge_token_is_required(): void
    {
        $this->postJson('/api/v2/client/login/2fa', [])
            ->assertStatus(422);
    }
}
