<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Models\AgentGroup;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use App\Services\ZjmfUpstream\V10CatalogService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * V10 Phase1（认证/原生目录）只读契约。
 *
 * 旧基址 /api/v2/zjmf/api/product* 的 V10 下游兼容不在本轮范围；这里只锁定
 * /api/v2/zjmf/v10/api/v1 的原生目录，旧 /api/product/{id} 兼容放在 ZjmfV10ReadOnlyBoundaryTest。
 */
class ZjmfV10CatalogTest extends TestCase
{
    use DatabaseTransactions;

    private const NATIVE = '/api/v2/zjmf/v10/api/v1';

    public function test_finance_can_count_select_import_and_reread_the_same_native_cloud_product(): void
    {
        $leaf = $this->createGroupPath()[2];
        $product = $this->createProduct($leaf, ['auto_setup' => 1, 'stock' => 3]);
        $this->createProduct($leaf);
        config(['services.zjmf_upstream.v10_product_ids' => [$product->id]]);
        $agent = AgentGroup::query()->create([
            'name' => '私有测试标记', 'code' => 'v10-'.bin2hex(random_bytes(5)),
            'status' => 1, 'default_discount_rate' => '87.50',
        ]);
        $user = User::factory()->create(['agent_group_id' => $agent->id]);
        $credentials = app(UpstreamApiCredentialService::class)->enable($user);
        $jwt = $this->post(self::NATIVE.'/auth', $credentials)->assertOk()->assertJsonPath('status', 200)->json('data.jwt');
        $headers = ['Authorization' => 'Bearer '.$jwt];

        // 财务添加供应商时拼接出双斜杠，计数用公开原价，导入详情才按对接账号打折。
        $summary = [
            'id' => $product->id, 'name' => '代理云服务器', 'description' => '<p>公开描述</p>',
        ];
        $price = ['pay_type' => 'recurring_prepayment', 'cycle' => '月付', 'stock_control' => 1, 'qty' => 3];
        $this->getJson('/api/v2/zjmf/v10//api/v1/product', $headers)
            ->assertOk()->assertExactJson([
                'status' => 200, 'msg' => '请求成功',
                'data' => ['list' => [$summary + $price + ['price' => '110.00', 'mode' => '']], 'currency_code' => 'CNY'],
            ]);
        $groups = $this->getJson(self::NATIVE.'/group/product', $headers)->assertOk()->assertExactJson([
            'status' => 200, 'msg' => '请求成功',
            'data' => ['currency' => 'CNY', 'products' => [[
                'id' => $leaf->id, 'name' => '三级',
                'products' => [$summary + ['module' => 'mf_cloud', 'sgs_module' => null, 'res_module' => null]],
            ]]],
        ]);
        $url = self::NATIVE.'/product/'.$groups->json('data.products.0.products.0.id');
        $this->getJson($url, $headers)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertExactJson([
                'status' => 200, 'msg' => '请求成功',
                'data' => [
                    'product' => $summary + $price + [
                        'price' => '96.25', 'auto_setup' => 1, 'cancel_control' => 0,
                        'custom_host_name' => 0, 'custom_host_name_prefix' => '',
                        'custom_host_name_string_allow' => '', 'custom_host_name_string_length' => 0,
                        'renew_rule' => 'due', 'natural_month_prepaid' => 0,
                    ],
                    'self_defined_field' => [], 'other_params' => [], 'data_center_map_group' => [],
                ],
            ]);
        $this->getJson($url.'?price_basis=standard', $headers)->assertOk()->assertJsonPath('data.product.price', '110.00');
        $this->getJson($url)->assertOk()->assertJsonPath('data.product.price', '110.00');
        $product->update(['stock' => 0]);
        $this->getJson($url.'?price_basis=agent', $headers)->assertOk()
            ->assertJsonPath('data.product.price', '96.25')->assertJsonPath('data.product.qty', 0)
            ->assertJsonPath('data.product.stock_control', 1);
        foreach (['price_basis=bad', 'price_basis[]=agent', 'mode=sync&price_basis=standard&self_defined_field_sync_all=1'] as $query) {
            $this->getJson($url.'?'.$query, $headers)->assertOk()->assertJsonPath('status', 400)->assertJsonMissingPath('data');
        }
    }

    public function test_native_list_groups_and_direct_lookup_share_the_catalog_boundary(): void
    {
        [$root, $parent, $leaf] = $this->createGroupPath();
        $product = $this->createProduct($leaf);
        $unsupported = $this->createProduct($leaf, ['config_options' => [['id' => 1, 'option_type' => 20]]]);
        $other = $this->createProduct($this->createGroupPath()[2], ['stock' => 2]);
        $other->productGroup->update(['sort_order' => -1]);
        config(['services.zjmf_upstream.v10_all_products' => false, 'services.zjmf_upstream.v10_product_ids' => []]);
        $list = fn () => $this->getJson(self::NATIVE.'/product')->assertOk()->assertJsonPath('status', 200)->json('data.list');
        $groups = fn () => $this->getJson(self::NATIVE.'/group/product')->assertOk()->assertJsonPath('status', 200)->json('data.products');
        $unavailable = fn (Product $item) => $this->getJson(self::NATIVE.'/product/'.$item->id)
            ->assertOk()->assertExactJson(['status' => 400, 'msg' => '商品不可用']);
        $this->assertSame([], $list());
        $this->assertSame([], $groups());
        $unavailable($product);

        config(['services.zjmf_upstream.v10_product_ids' => [$product->id, $unsupported->id, $other->id]]);
        $this->assertSame([$other->id, $product->id], array_column($list(), 'id'));
        $this->assertSame([$other->product_group_id, $leaf->id], array_column($groups(), 'id'));
        $unavailable($unsupported);
        $this->getJson(self::NATIVE.'/product/'.$product->id)->assertOk()
            ->assertJsonPath('data.product.stock_control', 0)->assertJsonPath('data.product.qty', 0);
        foreach ([$root, $parent, $leaf] as $group) {
            $group->update(['is_visible' => 0]);
            $this->assertSame([$other->id], array_column($list(), 'id'));
            $this->assertSame([$other->product_group_id], array_column($groups(), 'id'));
            $unavailable($product);
            $group->update(['is_visible' => 1]);
        }
        $product->update(['status' => 0]);
        $unavailable($product);
        config(['services.zjmf_upstream.v10_all_products' => true]);
        $added = $this->createProduct($leaf);
        $this->assertContains($added->id, array_column($list(), 'id'));
        $this->assertNotContains($product->id, array_column($list(), 'id'));
        $this->assertNotContains($unsupported->id, array_column($list(), 'id'));
        $added->delete();
        $unavailable($added);
    }

    public function test_hidden_category_cannot_be_read_while_the_group_still_appears_visible(): void
    {
        [$root, , $leaf] = $this->createGroupPath();
        $root->update(['code' => 'hidden_'.bin2hex(random_bytes(5))]);
        $product = $this->createProduct($leaf);
        config(['services.zjmf_upstream.v10_product_ids' => [$product->id]]);
        try {
            ProductType::saveItems([[
                'label' => '测试分组', 'value' => $root->code, 'product_type' => ProductType::CLOUD_SERVER, 'is_hidden' => true,
            ]]);
            $this->getJson(self::NATIVE.'/product')->assertOk()->assertJsonPath('data.list', []);
            $this->getJson(self::NATIVE.'/group/product')->assertOk()->assertJsonPath('data.products', []);
            $this->getJson(self::NATIVE.'/product/'.$product->id)->assertOk()->assertJsonPath('status', 400);
            $this->assertUnavailable($product);
        } finally {
            ProductType::resetCache();
        }
    }

    public function test_automatic_catalog_follows_sales_visibility_and_configuration_support(): void
    {
        [$root, $parent, $leaf] = $this->createGroupPath();
        $product = $this->createProduct($leaf);
        config(['services.zjmf_upstream.v10_all_products' => true, 'services.zjmf_upstream.v10_product_ids' => []]);
        $listed = fn () => array_column($this->getJson(self::NATIVE.'/product')->assertOk()
            ->assertJsonPath('status', 200)->json('data.list'), 'id');
        $this->assertContains($product->id, $listed());
        $new = $this->createProduct($leaf);
        $this->assertContains($new->id, $listed());

        $new->update(['status' => 0]);
        $this->assertNotContains($new->id, $listed());
        $this->assertUnavailable($new);
        foreach ([$root, $parent, $leaf] as $group) {
            $group->update(['is_visible' => 0]);
            $this->assertNotContains($product->id, $listed());
            $this->assertUnavailable($product);
            $group->update(['is_visible' => 1]);
        }
        foreach ([
            $this->createProduct($this->createGroupPath(ProductType::CDN)[2]),
            $this->createProduct($leaf, ['pricing' => ['monthly' => 0]]),
            $this->createProduct($leaf, ['config_options' => [['id' => 1, 'option_type' => 20]]]),
            $this->createProduct($leaf, ['config_options' => [['option_type' => 5, 'sub' => [['id' => 10]]]]]),
            $this->createProduct($leaf, ['config_options' => []]),
        ] as $unsupported) {
            $this->assertNotContains($unsupported->id, $listed());
            $this->assertUnavailable($unsupported);
        }
        config(['services.zjmf_upstream.v10_all_products' => false]);
        $this->assertUnavailable($product);
    }

    public function test_catalog_fails_closed_without_a_valid_allowlist(): void
    {
        $product = $this->createProduct($this->createGroupPath()[2]);
        config(['services.zjmf_upstream.v10_all_products' => false]);

        foreach ([[], (string) $product->id, [true, $product->id.'.5', $product->id.'x']] as $ids) {
            config()->set('services.zjmf_upstream.v10_product_ids', $ids);

            $this->getJson(self::NATIVE.'/product')->assertOk()
                ->assertJsonPath('status', 200)
                ->assertJsonPath('data.currency_code', 'CNY')
                ->assertJsonPath('data.list', []);

            $this->assertUnavailable($product);
        }
    }

    public function test_catalog_only_lists_eligible_products_and_direct_reads_share_the_same_gate(): void
    {
        [$root, $parent, $leaf] = $this->createGroupPath();
        $allowed = $this->createProduct($leaf);
        $unlisted = $this->createProduct($leaf);
        $offSale = $this->createProduct($leaf, ['status' => 0]);
        $deleted = $this->createProduct($leaf);
        $deleted->delete();
        $withoutCycle = $this->createProduct($leaf, ['pricing' => ['monthly' => '0.00', 'annually' => '-1.00']]);
        $ungrouped = $this->createProduct($leaf, ['product_group_id' => null]);
        $nonCloud = $this->createProduct($this->createGroupPath(ProductType::CDN)[2]);

        config()->set('services.zjmf_upstream.v10_product_ids', [
            (string) $allowed->id, $allowed->id, $offSale->id, $deleted->id,
            $withoutCycle->id, $ungrouped->id, $nonCloud->id,
        ]);

        $this->getJson(self::NATIVE.'/product')->assertOk()->assertExactJson([
            'status' => 200,
            'msg' => '请求成功',
            'data' => [
                'currency_code' => 'CNY',
                'list' => [[
                    'id' => $allowed->id,
                    'name' => '代理云服务器',
                    'price' => '110.00',
                    'cycle' => '月付',
                    'description' => '<p>公开描述</p>',
                    'pay_type' => 'recurring_prepayment',
                    'stock_control' => 0,
                    'qty' => 0,
                    'mode' => '',
                ]],
            ],
        ]);
        $this->assertSame($allowed->id, app(V10CatalogService::class)->findProduct($allowed->id)?->id);

        foreach ([$unlisted, $offSale, $deleted, $withoutCycle, $ungrouped, $nonCloud] as $product) {
            $this->assertUnavailable($product);
        }

        foreach ([$root, $parent, $leaf] as $group) {
            $group->update(['is_visible' => 0]);

            $this->getJson(self::NATIVE.'/product')->assertOk()->assertJsonPath('data.list', []);
            $this->assertUnavailable($allowed);

            $group->update(['is_visible' => 1]);
        }
    }

    public function test_detail_uses_account_discount_without_sharing_prices_or_private_data(): void
    {
        $product = $this->createProduct($this->createGroupPath()[2], ['stock' => 0]);
        config()->set('services.zjmf_upstream.v10_product_ids', [$product->id]);
        $path = self::NATIVE.'/product/'.$product->id;

        $this->getJson($path)->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonPath('data.product.name', '代理云服务器')
            ->assertJsonPath('data.product.description', '<p>公开描述</p>')
            ->assertJsonPath('data.product.pay_type', 'recurring_prepayment')
            ->assertJsonPath('data.product.cycle', '月付')
            ->assertJsonPath('data.product.price', '110.00')
            ->assertJsonPath('data.product.stock_control', 1)
            ->assertJsonPath('data.product.qty', 0)
            ->assertJsonPath('data.product.auto_setup', 0)
            ->assertJsonMissingPath('data.product.customfields')
            ->assertJsonPath('data.self_defined_field', [])
            ->assertJsonPath('data.other_params', [])
            ->assertJsonPath('data.data_center_map_group', []);

        foreach ([['87.50', '96.25'], ['60.00', '66.00']] as [$rate, $amount]) {
            $headers = $this->agentLogin($rate);
            $this->getJson($path.'?price_basis=standard', $headers)
                ->assertOk()->assertJsonPath('data.product.price', '110.00')
                ->assertHeaderContains('Cache-Control', 'no-store');
            $response = $this->getJson($path, $headers)->assertOk()
                ->assertJsonPath('status', 200)
                ->assertJsonPath('data.product.price', $amount)
                ->assertHeaderContains('Cache-Control', 'no-store');

            foreach (['purchase_requires', 'config_options', 'cost_amount', 'cost_rate', 'agent_group_id'] as $privateKey) {
                $response->assertJsonMissingPath('data.product.'.$privateKey);
            }
            $response->assertDontSee('私有测试标记', false);
        }

        $this->getJson($path)->assertOk()->assertJsonPath('data.product.price', '110.00');
        $this->getJson($path, ['Authorization' => 'Bearer invalid-catalog-token'])
            ->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
    }

    private function assertUnavailable(Product $product): void
    {
        $this->getJson(self::NATIVE.'/product/'.$product->id)
            ->assertOk()->assertExactJson(['status' => 400, 'msg' => '商品不可用']);

        $this->assertNull(app(V10CatalogService::class)->findProduct($product->id));
    }

    /** @return array{FirstProductGroup, SecondProductGroup, ThirdProductGroup} */
    private function createGroupPath(string $type = ProductType::CLOUD_SERVER): array
    {
        $slug = 'zjmf-v10-'.bin2hex(random_bytes(5));
        $root = FirstProductGroup::query()->create([
            'code' => $slug, 'slug' => $slug, 'name' => '一级', 'product_type' => $type, 'is_visible' => 1,
        ]);
        $parent = SecondProductGroup::query()->create([
            'first_product_group_id' => $root->id, 'slug' => $slug, 'name' => '二级', 'is_visible' => 1,
        ]);
        $leaf = ThirdProductGroup::query()->create([
            'second_product_group_id' => $parent->id, 'slug' => $slug, 'name' => '三级', 'is_visible' => 1,
        ]);

        return [$root, $parent, $leaf];
    }

    private function createProduct(ThirdProductGroup $leaf, array $overrides = []): Product
    {
        return Product::query()->create(array_replace([
            'product_group_id' => $leaf->id,
            'product_type' => ProductType::CLOUD_SERVER,
            'custom_display_name' => '代理云服务器',
            'description' => '<p onclick="return false">公开描述</p><script>私有测试标记</script>',
            'remark' => '私有测试标记',
            'pricing' => ['monthly' => '100.00', 'quarterly' => '270.00'],
            'setup_fee' => '10.00',
            'config_options' => [['field' => 'os', 'option_type' => 5, 'internal_note' => '私有测试标记',
                'sub' => [['id' => 10, 'option_name' => 'Ubuntu 24.04']]],
                ['field' => 'cpu', 'option_type' => 6, 'sub' => [['id' => 11, 'option_name' => '2核']]],
                ['field' => 'memory', 'option_type' => 8, 'sub' => [['id' => 12, 'option_name' => '2G']]],
                ['field' => 'system_disk_size', 'option_type' => 13, 'sub' => [['id' => 13, 'option_name' => '30G']]],
            ],
            'purchase_requires' => ['internal_note' => '私有测试标记'],
            'status' => 1,
            'stock' => -1,
        ], $overrides));
    }

    /** @return array{Authorization: string} */
    private function agentLogin(string $rate): array
    {
        $group = AgentGroup::query()->create([
            'name' => '私有测试标记',
            'code' => 'zjmf-v10-'.bin2hex(random_bytes(5)),
            'status' => 1,
            'default_discount_rate' => $rate,
        ]);
        $user = User::factory()->create(['agent_group_id' => $group->id]);
        $credentials = app(UpstreamApiCredentialService::class)->enable($user);
        $jwt = $this->post(self::NATIVE.'/auth', $credentials)
            ->assertOk()->assertJsonPath('status', 200)->json('data.jwt');

        return ['Authorization' => 'Bearer '.$jwt];
    }
}
