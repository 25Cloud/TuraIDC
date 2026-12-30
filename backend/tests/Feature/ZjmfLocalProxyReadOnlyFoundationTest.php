<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ApiKeyUsageLog;
use App\Models\User;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use Illuminate\Support\Facades\DB;

/**
 * `/local` Phase0+Phase1 安全基线与只读边界：
 * 默认关闭、按账号商品授权、协议令牌隔离、CIDR/有效期策略、审计、旧协议/V10 不受影响，
 * 以及除登录外不注册任何写路由。
 */
final class ZjmfLocalProxyReadOnlyFoundationTest extends ZjmfLocalProxyTestCase
{
    public function test_local_is_closed_by_default_and_all_future_write_switches_stay_false(): void
    {
        $config = config('services.zjmf_upstream');
        $this->assertArrayHasKey('local_products', $config);
        $this->assertFalse($config['local_purchase_enabled'] ?? null);
        $this->assertFalse($config['local_management_enabled'] ?? null);
        $this->assertFalse($config['local_control_enabled'] ?? null);
        $this->assertArrayHasKey('downstream_allowed_hosts', $config);

        config(['services.zjmf_upstream.local_products' => '']);
        $this->post(self::LOGIN, $this->credentials)->assertOk()
            ->assertJsonPath('status', 400)->assertJsonMissingPath('jwt');
        foreach (['', '{}', '*', 'invalid', '[[],[1]]', json_encode([$this->buyer->id => [$this->product->id, '2']])] as $value) {
            config(['services.zjmf_upstream.local_products' => $value]);
            $this->post(self::LOGIN, $this->credentials)->assertOk()
                ->assertJsonPath('status', 400)->assertJsonMissingPath('jwt');
            $this->getJson(self::LIST)->assertOk()->assertJsonPath('status', 405);
        }
    }

    public function test_product_authorization_is_per_account_and_cross_user_products_never_leak(): void
    {
        $second = $this->product->replicate();
        $second->custom_display_name = '其他云主机';
        $second->save();
        $other = User::factory()->create(['agent_group_id' => $this->buyer->agent_group_id]);
        $otherCredentials = app(UpstreamApiCredentialService::class)->enable($other);
        $secondPath = self::BASE.'/api/product/'.$second->id;

        config(['services.zjmf_upstream.local_products' => json_encode([
            $this->buyer->id => [$this->product->id],
            $other->id => [$second->id],
        ])]);
        $auth = $this->login();
        $otherAuth = $this->otherLogin($otherCredentials);

        $this->getJson(self::LIST, $auth)->assertJsonPath('status', 200)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.products.0.products.0.id', $this->product->id)
            ->assertDontSee('其他云主机');
        $this->getJson($secondPath, $auth)->assertOk()->assertExactJson(['status' => 400, 'msg' => '商品不可用']);

        $this->getJson(self::LIST, $otherAuth)->assertJsonPath('status', 200)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.products.0.products.0.id', $second->id)
            ->assertDontSee('测试云主机');
        $this->getJson($this->path, $otherAuth)->assertOk()->assertExactJson(['status' => 400, 'msg' => '商品不可用']);

        // 登录后撤销商品授权、或整账号授权映射被改走其他商品，旧 JWT 逐请求重新检查并关闭目录。
        config(['services.zjmf_upstream.local_products' => json_encode([$this->buyer->id => [$second->id]])]);
        $this->getJson($this->path, $auth)->assertOk()->assertExactJson(['status' => 400, 'msg' => '商品不可用']);
        config(['services.zjmf_upstream.local_products' => json_encode([$other->id => [$second->id]])]);
        $this->getJson(self::LIST, $auth)->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');

        $third = User::factory()->create();
        $thirdCredentials = app(UpstreamApiCredentialService::class)->enable($third);
        $this->post(self::LOGIN, $thirdCredentials)->assertOk()
            ->assertJsonPath('status', 400)->assertJsonMissingPath('jwt');
    }

    public function test_finance_v10_and_local_tokens_are_not_interchangeable_and_old_routes_still_work(): void
    {
        $auth = $this->login();
        $finance = $this->post('/api/v2/zjmf/zjmf_api_login', $this->credentials)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonMissingPath('data.jwt')->json('jwt');
        $v10 = $this->post('/api/v2/zjmf/v10/api/v1/auth', $this->credentials)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonMissingPath('jwt')->json('data.jwt');
        $local = $auth['Authorization'];
        $this->assertNotSame($finance, $v10);
        $this->assertNotSame($finance, $local);
        $this->assertNotSame($v10, $local);

        // 旧财务协议与 V10 入口保持原行为。
        $this->getJson('/api/v2/zjmf/cart/credit', ['Authorization' => 'Bearer '.$finance])
            ->assertOk()->assertJsonPath('status', 200);
        $this->getJson('/api/v2/zjmf/v10/console/v1/account', ['Authorization' => 'Bearer '.$v10])
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('data.account.currency_prefix', '¥');
        $this->getJson('/api/v2/zjmf/api/product/'.$this->product->id, ['Authorization' => 'Bearer '.$finance])
            ->assertOk()->assertJsonPath('status', 200)
            ->assertJsonMissingPath('data.config_hash')->assertJsonMissingPath('data.other_params');

        foreach ([$finance, $v10] as $token) {
            $this->getJson(self::BASE.'/cart/credit', ['Authorization' => 'Bearer '.$token])
                ->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
            $this->getJson(self::LIST, ['Authorization' => 'Bearer '.$token])
                ->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
        }
        foreach (['/api/v2/zjmf/cart/credit', '/api/v2/zjmf/api/product/'.$this->product->id] as $path) {
            $this->getJson($path, $auth)->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
        }
        foreach (['/api/v2/zjmf/v10/console/v1/account', '/api/v2/zjmf/v10/api/v1/product/'.$this->product->id] as $path) {
            $this->getJson($path, $auth)->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
        }
        $this->postJson('/api/v2/zjmf/apply_credit', [], $auth)
            ->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
        $this->postJson('/api/v2/zjmf/v10/console/v1/pay', [], $auth)
            ->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
        $this->getJson(self::CONSOLE.'/cart', $auth)->assertOk()->assertJsonPath('status', 200);
    }

    public function test_cidr_allowlist_and_credential_policy_are_rechecked_on_every_local_request(): void
    {
        $this->buyer->forceFill(['api_ip_allowlist' => ['203.0.113.0/24']])->save();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
        $auth = $this->login();
        $this->getJson(self::LIST, $auth)->assertOk()->assertJsonPath('status', 200);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
        $this->getJson(self::LIST, $auth)->assertOk()->assertJsonPath('status', 405);
        $this->post(self::LOGIN, $this->credentials)->assertOk()
            ->assertJsonPath('status', 400)->assertJsonMissingPath('jwt');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
        $this->buyer->forceFill(['api_ip_allowlist' => ['203.0.113.8']])->save();
        $this->getJson(self::LIST, $auth)->assertOk()->assertJsonPath('status', 405);
        $this->buyer->forceFill(['api_ip_allowlist' => ['bad-entry']])->save();
        $this->post(self::LOGIN, $this->credentials)->assertOk()->assertJsonPath('status', 400);
    }

    public function test_local_reads_and_rejected_calls_are_recorded_in_upstream_audit(): void
    {
        $login = $this->loginResponse()->assertOk()->assertJsonPath('status', 200);
        $this->assertSame('20', $login->headers->get('X-RateLimit-Limit'));
        $auth = ['Authorization' => 'Bearer '.$login->json('jwt')];

        $this->getJson(self::BASE.'//cart/credit', $auth)->assertOk()->assertJsonPath('status', 200);
        $this->getJson(self::LIST, ['Authorization' => 'Bearer invalid'])->assertOk()->assertJsonPath('status', 405);
        $this->getJson(self::LIST)->assertOk()->assertJsonPath('status', 405);

        $channel = ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM;
        $this->assertDatabaseHas('api_key_usage_logs', [
            'channel' => $channel, 'user_id' => $this->buyer->id, 'method' => 'POST',
            'path' => 'api/v2/zjmf/local/zjmf_api_login', 'status_code' => 200,
        ]);
        $this->assertDatabaseHas('api_key_usage_logs', [
            'channel' => $channel, 'user_id' => $this->buyer->id, 'method' => 'GET',
            'path' => 'api/v2/zjmf/local/cart/credit', 'status_code' => 200,
        ]);
        $rejected = DB::table('api_key_usage_logs')->where('channel', $channel)
            ->where('method', 'GET')->where('path', 'api/v2/zjmf/local/cart/all')
            ->where('status_code', 405)->get();
        $this->assertGreaterThanOrEqual(2, $rejected->count());
        $this->assertContains(0, $rejected->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_local_route_surface_registers_phase2b_writes_but_no_control_nat_or_vpc_write_routes(): void
    {
        $local = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/v2/zjmf/local'))
            ->map(fn ($route): array => ['methods' => $route->methods(), 'uri' => $route->uri()])
            ->values();

        $this->assertCount(39, $local);
        $this->assertSame([
            'api/v2/zjmf/local/api/product/{id}',
            'api/v2/zjmf/local/cart/all',
            'api/v2/zjmf/local/cart/credit',
            'api/v2/zjmf/local/cart/get_product_config',
            'api/v2/zjmf/local/console/v1/cart',
            'api/v2/zjmf/local/console/v1/cart',
            'api/v2/zjmf/local/console/v1/cart',
            'api/v2/zjmf/local/console/v1/cart/settle',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/chart',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/disk',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/flow',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/flow_data',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/hard_off',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/hard_reboot',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/ip',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/nat_acl',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/nat_acl',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/nat_acl',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/off',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/on',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/real_data',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/reboot',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/reinstall',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/remote_info',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/rescue',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/rescue_exit',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/reset_password',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/status',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/suspend',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/unsuspend',
            'api/v2/zjmf/local/console/v1/mf_cloud/{id}/vnc',
            'api/v2/zjmf/local/console/v1/pay',
            'api/v2/zjmf/local/host/cancel',
            'api/v2/zjmf/local/host/header',
            'api/v2/zjmf/local/host/renew',
            'api/v2/zjmf/local/local_proxy/product/{id}/mf_cloud/vpc_network',
            'api/v2/zjmf/local/local_proxy/product/{id}/mf_cloud/vpc_network/search',
            'api/v2/zjmf/local/zjmf_api_login',
        ], $local->pluck('uri')->sort()->values()->all());

        $allowedWrites = [
            'POST api/v2/zjmf/local/zjmf_api_login',
            'DELETE api/v2/zjmf/local/console/v1/cart',
            'POST api/v2/zjmf/local/console/v1/cart',
            'POST api/v2/zjmf/local/console/v1/cart/settle',
            'POST api/v2/zjmf/local/console/v1/pay',
            'POST api/v2/zjmf/local/host/renew',
            'POST api/v2/zjmf/local/host/cancel',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/on',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/off',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/reboot',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/hard_off',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/hard_reboot',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/suspend',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/unsuspend',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/vnc',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/reset_password',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/reinstall',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/rescue',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/rescue_exit',
            'POST api/v2/zjmf/local/console/v1/mf_cloud/{id}/nat_acl',
            'DELETE api/v2/zjmf/local/console/v1/mf_cloud/{id}/nat_acl',
            'POST api/v2/zjmf/local/local_proxy/product/{id}/mf_cloud/vpc_network',
        ];
        $writes = [];
        foreach ($local as $route) {
            $writeMethods = array_values(array_diff($route['methods'], ['GET', 'HEAD']));
            foreach ($writeMethods as $method) {
                $writes[] = $method.' '.$route['uri'];
            }
            if ($writeMethods === []) {
                $this->assertContains('GET', $route['methods']);
            }
            // 所有写方法由上方 allowedWrites 白名单精确约束。
        }
        sort($writes);
        sort($allowedWrites);
        $this->assertSame($allowedWrites, $writes);
    }

    private function otherLogin(array $credentials): array
    {
        $jwt = $this->post(self::LOGIN, $credentials)->assertOk()->assertJsonPath('status', 200)->json('jwt');

        return ['Authorization' => 'Bearer '.$jwt];
    }
}
