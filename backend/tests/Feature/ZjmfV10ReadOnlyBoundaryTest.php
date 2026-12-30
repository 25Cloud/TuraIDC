<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Models\Product;
use App\Models\User;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * V10 只读接入阶段的旧协议回归与默认安全边界。
 *
 * 旧协议 /api/v2/zjmf 的 /api/product/{id}、/pay、/check_order 必须保持原有行为；
 * 新 /v10 协议只能使用自己的 HKDF 令牌；默认不开放 V10 目录，也不开放任何新购写路由。
 */
class ZjmfV10ReadOnlyBoundaryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_default_v10_configuration_is_fail_closed(): void
    {
        $this->assertFalse((bool) config('services.zjmf_upstream.v10_all_products'));
        $this->assertSame([], config('services.zjmf_upstream.v10_product_ids'));
        $this->assertFalse((bool) config('services.zjmf_upstream.v10_purchase_enabled'));
        $this->assertArrayHasKey('downstream_allowed_hosts', (array) config('services.zjmf_upstream'));
    }

    public function test_legacy_product_detail_pay_and_check_order_are_unchanged(): void
    {
        $product = Product::query()->create([
            'name' => '旧协议探测商品',
            'custom_display_name' => '旧协议探测商品',
            'product_type' => ProductType::CLOUD_SERVER,
            'pricing' => ['monthly' => '10.00'],
            'stock' => 1,
            'auto_setup' => 0,
            'status' => 1,
            'config_options' => [],
        ]);
        // V10 目录默认关闭（甚至与旧 /api/product/{id} 的 V10 白名单无关）。
        config([
            'services.zjmf_upstream.v10_product_ids' => [],
            'services.zjmf_upstream.v10_all_products' => false,
        ]);

        $user = User::factory()->create();
        $credentials = app(UpstreamApiCredentialService::class)->enable($user);
        unset($credentials['login_url']);
        $finance = $this->post('/api/v2/zjmf/zjmf_api_login', $credentials)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonMissingPath('data.jwt')->json('jwt');
        $financeHeaders = ['Authorization' => 'Bearer '.$finance];

        // 3.8.0 导入探测仍返回旧摘要，不受 V10 白名单为空影响。
        $this->getJson('/api/v2/zjmf/api/product/'.$product->id, $financeHeaders)
            ->assertOk()->assertExactJson([
                'status' => 200,
                'msg' => '请求成功',
                'data' => [
                    'id' => $product->id,
                    'name' => '旧协议探测商品',
                    'module' => '',
                    'is_local_proxy' => 0,
                    'allowed_proxy_modes' => [],
                    'proxy_mode' => '',
                ],
            ]);

        // main 原有 3.7.6 续费余额支付/查单通道必须保留（路由不存在会返回「接口不存在」）。
        $this->postJson('/api/v2/zjmf/pay', ['invoiceid' => 99999999, 'use_credit' => 1], $financeHeaders)
            ->assertOk()->assertJsonPath('status', 400)->assertJsonPath('msg', '账单不存在');
        $this->postJson('/api/v2/zjmf/check_order', ['id' => 99999999], $financeHeaders)
            ->assertOk()->assertJsonPath('status', 400)->assertJsonPath('msg', '账单不存在');
        foreach (['/api/v2/zjmf/pay', '/api/v2/zjmf/check_order'] as $path) {
            $this->postJson($path)->assertOk()->assertJsonPath('status', 405);
        }
        $this->getJson('/api/v2/zjmf/api/product/'.$product->id)->assertOk()->assertJsonPath('status', 405);

        // V10 令牌不能访问旧协议；旧协议令牌不能匿名化读取 V10 目录。
        $v10 = $this->post('/api/v2/zjmf/v10/api/v1/auth', $credentials)
            ->assertOk()->assertJsonPath('status', 200)->json('data.jwt');
        $this->getJson('/api/v2/zjmf/cart/all', ['Authorization' => 'Bearer '.$v10])
            ->assertOk()->assertJsonPath('status', 405);
        $this->getJson('/api/v2/zjmf/v10/api/v1/product', $financeHeaders)
            ->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
        // 默认安全关闭：匿名目录为空，但请求本身是合法的匿名只读请求。
        $this->getJson('/api/v2/zjmf/v10/api/v1/product')
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('data.list', []);
    }
}
