<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\ProductType;
use App\Jobs\ProcessPaidOrderFulfillmentJob;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Jobs\SyncSupplierBalanceJob;
use App\Models\AgentGroup;
use App\Models\CustomerGroup;
use App\Models\FirstProductGroup;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\PaymentService;
use App\Services\Finance\ZjmfV10Reservation;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use App\Services\ZjmfUpstream\V10CatalogService;
use App\Services\ZjmfUpstream\V10ProductOptions;
use App\Support\Money;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * V10 Phase2 选配/报价/试加购契约（只读）。
 *
 * 覆盖默认主题所需的自定义资源、duration/quote 同价、必选加价、数据盘、
 * 推荐套餐、越权/篡改/库存校验，以及本轮明确不开放真实加购、结算和支付。
 */
class ZjmfV10CloudQuoteTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v2/zjmf/v10';

    private const CONSOLE = self::BASE.'/console/v1';

    private Product $product;

    private User $buyer;

    private string $path;

    private array $auth;

    private array $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $slug = 'cloud-'.bin2hex(random_bytes(5));
        $root = FirstProductGroup::query()->create([
            'code' => $slug, 'slug' => $slug, 'name' => '云主机', 'product_type' => ProductType::CLOUD_SERVER, 'is_visible' => 1,
        ]);
        $parent = SecondProductGroup::query()->create([
            'first_product_group_id' => $root->id, 'slug' => $slug, 'name' => '测试系列', 'is_visible' => 1,
        ]);
        $leaf = ThirdProductGroup::query()->create([
            'second_product_group_id' => $parent->id, 'slug' => $slug, 'name' => '测试机房', 'is_visible' => 1,
        ]);
        $this->product = Product::query()->create([
            'custom_display_name' => '测试云主机', 'product_group_id' => $leaf->id,
            'product_type' => ProductType::CLOUD_SERVER, 'pricing' => ['monthly' => '30.00', 'quarterly' => '81.00', 'annually' => 0],
            'setup_fee' => '5.00', 'stock' => 2, 'status' => 1, 'purchase_requires' => [],
            'config_options' => [
                ['field' => 'os', 'name' => '系统', 'option_type' => 5, 'sub' => [
                    ['id' => 21, 'option_name' => 'Debian^Debian 12', 'value' => 'debian-internal'],
                    ['id' => 22, 'option_name' => 'Ubuntu 24.04', 'value' => 'ubuntu-internal'],
                    ['id' => 23, 'option_name' => '不可售', 'hidden' => 1],
                ]],
                ['field' => 'network_type', 'name' => '网络', 'option_type' => 2, 'sub' => [
                    ['id' => 31, 'option_name' => '经典网络', 'value' => 'normal'],
                    ['id' => 32, 'option_name' => 'VPC网络', 'value' => 'vpc'],
                ]],
                ['field' => 'cpu', 'name' => 'CPU', 'option_type' => 6, 'sub' => [['id' => 41, 'option_name' => '2核心', 'value' => '2']]],
                ['field' => 'memory', 'name' => '内存', 'option_type' => 8, 'sub' => [['id' => 51, 'option_name' => '2G', 'value' => '2048']]],
                ['field' => 'system_disk_size', 'name' => '系统盘', 'option_type' => 13, 'sub' => [['id' => 61, 'option_name' => '30G', 'value' => '30']]],
                ['field' => 'in_bw', 'option_type' => 10, 'name' => '流入带宽', 'sub' => [['id' => 71, 'option_name' => '100Mbps', 'value' => '100']]],
                ['field' => 'node', 'option_type' => 2, 'hidden' => 1, 'sub' => [['id' => 72, 'option_name' => '私有节点']]],
                ['field' => 'bw', 'option_type' => 10, 'name' => '带宽', 'sub' => [
                    ['id' => 81, 'option_name' => '10Mbps', 'value' => '10'],
                    ['id' => 82, 'option_name' => '20Mbps', 'value' => '20', 'pricing' => ['monthly' => '10.00', 'quarterly' => '27.00']],
                ]],
                ['field' => 'data_disk_size', 'option_type' => 19, 'name' => '数据盘', 'qty_minimum' => 0, 'qty_maximum' => 1000, 'unit' => 'G',
                    'sub' => [['qty_minimum' => 0, 'qty_maximum' => 1000, 'pricing' => ['monthly' => '0.10', 'quarterly' => '0.27']]]],
            ],
        ]);
        $this->path = self::CONSOLE.'/product/'.$this->product->id;
        config([
            'services.zjmf_upstream.v10_product_ids' => [$this->product->id],
            'services.zjmf_upstream.v10_all_products' => false,
        ]);
        $agent = AgentGroup::query()->create([
            'name' => '测试代理', 'code' => $slug, 'status' => 1, 'default_discount_rate' => '80.00',
        ]);
        $this->buyer = User::factory()->create(['agent_group_id' => $agent->id]);
        $this->credentials = app(UpstreamApiCredentialService::class)->enable($this->buyer);
        $this->auth = $this->login();
    }

    public function test_default_theme_loads_custom_resources_and_can_request_the_line_using_local_product_id(): void
    {
        $this->getJson($this->path.'/mf_cloud/order_page?scene=recommend', $this->auth)
            ->assertJsonPath('data.data_center', [])->assertJsonPath('data.config.only_sale_recommend_config', 0);
        $page = $this->getJson($this->path.'/mf_cloud/order_page', $this->auth)->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('data.cpu.0.value', 2)->assertJsonPath('data.memory.0.value', 2)
            ->assertJsonPath('data.config.memory_unit', 'GB')->assertJsonPath('data.config.support_vpc_network', 1)
            ->assertJsonPath('data.system_disk.0.value', 30)->assertJsonPath('data.system_disk.0.other_config.disk_type', '')
            ->assertJsonPath('data.data_disk.0.max_value', 1000)->assertJsonMissingPath('data.data_disk.0.pricing')
            ->assertDontSee('私有节点')->assertDontSee('debian-internal');
        $area = $page->json('data.data_center.0.city.0.area.0');
        $line = $area['line'][0]['id'];
        $this->assertSame($area['id'], $area['line'][0]['data_center_id']);
        $this->getJson($this->path.'/mf_cloud/image', $this->auth)->assertJsonCount(2, 'data.list')
            ->assertJsonPath('data.list.0.name', 'Debian')->assertJsonPath('data.list.0.image.0.id', 21)
            ->assertJsonPath('data.list.0.image.0.name', 'Debian 12')->assertJsonPath('data.list.0.image.0.price', '0.00')
            ->assertDontSee('debian-internal')->assertJsonMissing(['id' => 23]);
        $this->getJson($this->path.'/self_defined_field/order_page', $this->auth)->assertJsonPath('data.data', []);
        $this->getJson($this->path.'/mf_cloud/data_center', $this->auth)->assertJsonPath('data.list.0.id', $area['id']);
        $this->getJson($this->path.'/mf_cloud/vpc_network/search?data_center_id='.$area['id'], $this->auth)->assertJsonPath('data.list', []);
        $this->getJson($this->path.'/mf_cloud/vpc_network/search?data_center_id=0', $this->auth)->assertJsonPath('status', 400);
        $this->getJson($this->path.'/mf_cloud/line/'.$line, $this->auth)->assertJsonPath('data.bw.1.value', 20);
        $local = self::CONSOLE.'/product/9000001/mf_cloud/line/'.$line;
        $this->getJson($local, $this->auth)->assertJsonPath('status', 400);
        $aliased = $local.'?product_id=9000001&line_id='.$line;
        $this->getJson($aliased, $this->auth)->assertJsonPath('data.bw.0.value', 10);
        $this->product->productGroup->update(['is_visible' => 0]);
        $this->getJson($aliased, $this->auth)->assertJsonPath('status', 400);
    }

    public function test_flat_duration_nested_quote_and_trial_cart_use_the_same_selection_and_price(): void
    {
        $this->travelTo(now()->setDate(2026, 1, 31)->startOfDay());
        $config = $this->configuration();
        $config['bw'] = '20';
        $config['data_disk'] = [['size' => '50', 'disk_type' => '']];
        $config['network_type'] = 'vpc';
        $cloud = app(V10CatalogService::class)->cloud($this->product->id);
        [$values] = app(V10ProductOptions::class)->selection($this->product, ['configoption' => $cloud->selection($config)]);
        $this->assertSame([
            'bw' => '20', 'cpu' => '2', 'data_disk_size' => 50, 'in_bw' => '100', 'memory' => '2048',
            'network_type' => 'vpc', 'os' => 'debian-internal', 'system_disk_size' => '30',
        ], $values);
        $this->form($this->path.'/mf_cloud/duration', ['id' => 999, 'duration_id' => ''] + $config)
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.num', 1)->assertJsonPath('data.0.discount', 0)
            ->assertJsonPath('data.0.price', '40.00')->assertJsonPath('data.1.price', '101.20');
        $payload = ['is_downstream' => 1, 'qty' => 1, 'config_options' => $config];
        $result = $this->form($this->path.'/config_option', $payload)
            ->assertJsonPath('data.price', '40.00')->assertJsonPath('data.price_total', '40.00')
            ->assertJsonPath('data.renew_price', '36.00')->assertJsonPath('data.billing_cycle', '月付')
            ->assertJsonPath('data.duration', 28 * 86400)->assertJsonMissingPath('data.cost_amount')
            ->assertJsonMissingPath('data.quote_token')->assertDontSee('debian-internal');
        $preview = array_column($result->json('data.preview'), 'price', 'name');
        $this->assertSame('4.00', $preview['初装费']);
        $this->assertSame('4.00', $preview['数据盘']);
        $this->assertEquals(40, array_sum($preview));
        $this->form($this->path.'/config_option', ['price_basis' => 'standard'] + $payload)
            ->assertJsonPath('data.price', '50.00')->assertJsonPath('data.renew_price', '45.00');
        $this->form($this->path.'/config_option', ['qty' => 2] + $payload)->assertJsonPath('status', 400);
        $this->form(self::CONSOLE.'/cart', ['qty' => 2, 'product_id' => $this->product->id] + $payload)->assertJsonPath('status', 400);
        $this->form($this->path.'/config_option', ['config_options' => ['duration_id' => 3] + $config] + $payload)
            ->assertJsonPath('data.price', '101.20')->assertJsonPath('data.renew_price', '97.20');

        // 本轮 POST cart 只做校验/试算，不返回订单号、不落购物车、不占库存。
        $this->form(self::CONSOLE.'/cart', ['product_id' => $this->product->id] + $payload)
            ->assertJsonPath('status', 200)->assertJsonPath('msg', '商品校验成功')->assertJsonMissingPath('data.order_id');
        $this->delete(self::CONSOLE.'/cart', [], $this->auth)->assertJsonPath('status', 200)->assertJsonMissingPath('data');
        $this->delete(self::CONSOLE.'/cart', ['downstream_host_id' => 1, 'downstream_system_type' => 'finance'], $this->auth)
            ->assertJsonPath('status', 400);
        $this->assertSame(2, $this->product->refresh()->stock);
        $this->assertSame(0, Invoice::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame(0, Order::query()->where('user_id', $this->buyer->id)->count());
    }

    public function test_native_import_includes_mandatory_surcharges_and_keeps_setup_out_of_renewal(): void
    {
        $options = $this->product->config_options;
        $options[7]['sub'][0]['hidden'] = 1;
        $this->product->update(['config_options' => $options]);
        $this->getJson(self::BASE.'/api/v1/product')->assertJsonPath('data.list.0.price', '45.00');
        $this->getJson(self::BASE.'/api/v1/product/'.$this->product->id, $this->auth)->assertJsonPath('data.product.price', '36.00');
        $this->form($this->path.'/config_option', ['qty' => 1, 'config_options' => ['bw' => 20] + $this->configuration()])
            ->assertJsonPath('data.price', '36.00')->assertJsonPath('data.renew_price', '32.00');
    }

    public function test_mixed_memory_units_and_optional_positive_disk_sizes_follow_the_default_form(): void
    {
        $options = $this->product->config_options;
        $options[3]['sub'][] = ['id' => 52, 'option_name' => '512MB', 'value' => '512'];
        $options[3]['sub'][] = ['id' => 53, 'option_name' => '1.5G', 'value' => '1536', 'pricing' => ['monthly' => '2.00']];
        $options[8] = ['field' => 'data_disk_size', 'name' => '数据盘', 'option_type' => 1, 'sub' => [
            ['id' => 91, 'option_name' => '50G', 'value' => '50', 'pricing' => ['monthly' => '5.00']],
            ['id' => 92, 'option_name' => '100G', 'value' => '100', 'pricing' => ['monthly' => '10.00']],
        ]];
        $this->product->update(['config_options' => $options]);
        $this->getJson($this->path.'/mf_cloud/order_page', $this->auth)->assertJsonPath('data.config.memory_unit', 'MB')
            ->assertJsonPath('data.memory.0.value', 2048)->assertJsonPath('data.memory.1.value', 512)
            ->assertJsonPath('data.memory.2.value', 1536)->assertJsonPath('data.data_disk.0.value', 50);
        $config = ['memory' => 1536] + $this->configuration();
        $payload = ['qty' => 1, 'config_options' => $config + ['data_disk' => []]];
        $this->form($this->path.'/config_option', $payload)->assertJsonPath('data.price', '29.60');
        $this->form(self::CONSOLE.'/cart', ['product_id' => $this->product->id] + $payload)->assertJsonPath('status', 200);
        $payload['config_options']['data_disk'] = [['size' => 50]];
        $this->form($this->path.'/config_option', $payload)->assertJsonPath('data.price', '33.60');
        $options[8]['required'] = 1;
        $this->product->update(['config_options' => $options]);
        $this->form($this->path.'/config_option', ['qty' => 1, 'config_options' => $config])->assertJsonPath('status', 400);
    }

    public function test_fixed_package_and_multiple_areas_require_the_matching_recommendation(): void
    {
        $options = array_slice($this->product->config_options, 0, 7);
        $options[] = ['field' => 'area', 'option_type' => 12, 'sub' => [
            ['id' => 91, 'option_name' => 'CN^上海^一区'], ['id' => 92, 'option_name' => 'CN^上海^二区'],
        ]];
        $this->product->update(['config_options' => $options, 'stock' => -1]);
        $package = $this->getJson($this->path.'/mf_cloud/order_page?scene=recommend', $this->auth)
            ->assertJsonPath('data.config.only_sale_recommend_config', 1)
            ->assertJsonCount(1, 'data.data_center')->assertJsonCount(2, 'data.data_center.0.city.0.area')
            ->json('data.data_center.0.city.0.area.0.recommend_config.0');
        $config = ['recommend_config_id' => $package['id'], 'image_id' => 22, 'duration_id' => 1];
        $this->form($this->path.'/config_option', ['config_options' => $config, 'qty' => 1])
            ->assertJsonPath('data.price', '28.00')->assertJsonPath('data.renew_price', '24.00');
        foreach ([['cpu' => 8], ['data_center_id' => 92], ['line_id' => 0], ['bw' => 1]] as $change) {
            $this->form($this->path.'/config_option', ['config_options' => $change + $config, 'qty' => 1])->assertJsonPath('status', 400);
        }
    }

    public function test_unavailable_stock_unsupported_specs_and_tampered_cart_input_are_rejected(): void
    {
        $config = $this->configuration();
        $payload = ['product_id' => $this->product->id, 'qty' => 1, 'config_options' => $config];
        $this->product->update(['config_options' => [...$this->product->config_options,
            ['field' => 'ip_num', 'option_type' => 4, 'qty_minimum' => 0, 'qty_maximum' => 6, 'qty_step' => 2],
        ]]);
        $this->getJson($this->path.'/mf_cloud/line/'.$config['line_id'], $this->auth)
            ->assertJsonPath('data.ip.1.value', 2)->assertJsonCount(4, 'data.ip');
        $payload['config_options']['ip_num'] = 2;
        $this->form(self::CONSOLE.'/cart', $payload)->assertJsonPath('status', 200);
        $changes = [
            ['duration_id' => 12], ['image_id' => 23], ['data_center_id' => 0], ['line_id' => $config['line_id'] + 1], ['cpu' => 41],
            ['memory' => 2048], ['bw' => 999], ['ip_num' => 3], ['system_disk' => ['size' => 999]],
            ['data_disk' => [['size' => 1001]]], ['data_disk' => [['size' => 10], ['size' => 20]]],
            ['vpc' => ['id' => 1]], ['vpc' => ['ips' => '10.0.0.0/24']], ['price' => '0.01'], ['recommend_config_id' => 1],
        ];
        foreach ([$this->path.'/config_option', self::CONSOLE.'/cart'] as $url) {
            foreach ($changes as $change) {
                $this->form($url, ['config_options' => $change + $payload['config_options']] + $payload)->assertJsonPath('status', 400);
            }
            foreach ([['qty' => 0], ['qty' => 3], ['amount' => '0.01'], ['self_defined_field' => [1 => 'x']], ['downstream_host_id' => 1]] as $change) {
                $this->form($url, $change + $payload)->assertJsonPath('status', 400);
            }
        }
        $this->product->update(['stock' => 0]);
        $this->form(self::CONSOLE.'/cart', $payload)->assertJsonPath('msg', '商品库存不足');
        $this->product->update(['stock' => 1, 'config_options' => array_slice($this->product->config_options, 1)]);
        $this->getJson(self::BASE.'/api/v1/product')->assertJsonPath('data.list', []);
        $this->getJson(self::BASE.'/api/v1/group/product')->assertJsonPath('data.products', []);
        $this->getJson(self::BASE.'/api/v1/product/'.$this->product->id)->assertJsonPath('status', 400);
        $this->getJson($this->path.'/mf_cloud/order_page', $this->auth)->assertJsonPath('status', 400);
    }

    public function test_all_selection_requests_require_v10_credentials_and_visible_product(): void
    {
        foreach (['order_page', 'image', 'line/1', 'data_center', 'vpc_network/search'] as $path) {
            $this->getJson($this->path.'/mf_cloud/'.$path)->assertOk()->assertJsonPath('status', 405);
        }
        $this->getJson($this->path.'/self_defined_field/order_page')->assertOk()->assertJsonPath('status', 405);
        foreach ([$this->path.'/config_option', $this->path.'/mf_cloud/duration', self::CONSOLE.'/cart'] as $url) {
            $this->postJson($url)->assertOk()->assertJsonPath('status', 405);
        }
        $this->deleteJson(self::CONSOLE.'/cart')->assertOk()->assertJsonPath('status', 405);
        $config = $this->configuration();
        $this->product->update(['status' => 0]);
        $this->getJson($this->path.'/self_defined_field/order_page', $this->auth)->assertJsonPath('status', 400);
        $this->form($this->path.'/mf_cloud/duration', $config)->assertJsonPath('status', 400);
        $this->form(self::CONSOLE.'/cart', ['product_id' => $this->product->id, 'qty' => 1, 'config_options' => $config])
            ->assertJsonPath('status', 400);
    }

    public function test_purchase_is_disabled_by_default_without_purchase_flag_and_has_no_side_effects(): void
    {
        // 默认 v10_purchase_enabled=false：带绑定的查单/加购/结算/支付都必须拒绝且不产生任何资金、库存、订单副作用。
        $this->assertFalse((bool) config('services.zjmf_upstream.v10_purchase_enabled'));
        $site = [
            'downstream_url' => 'https://finance.example.test/path',
            'downstream_system_type' => 'finance',
            'downstream_host_id' => 10086,
            'downstream_client_id' => 51,
            'downstream_token' => bin2hex(random_bytes(16)),
        ];
        $this->delete(self::CONSOLE.'/cart', $site, $this->auth)
            ->assertOk()->assertJsonPath('status', 400)->assertJsonPath('msg', '暂未开放自动开通');
        $this->form(self::CONSOLE.'/cart', [
            'product_id' => $this->product->id, 'qty' => 1, 'config_options' => $this->configuration(),
        ])->assertJsonPath('status', 200)->assertJsonMissingPath('data.order_id');

        foreach ([
            self::CONSOLE.'/cart/settle' => $site + ['positions' => [0]],
            self::CONSOLE.'/pay' => ['id' => 1, 'gateway' => 'credit'],
        ] as $url => $body) {
            $this->form($url, $body)
                ->assertJsonPath('status', 400)->assertJsonMissingPath('data.order_id');
        }

        $this->assertSame(2, (int) $this->product->refresh()->stock);
        $this->assertSame(0, Invoice::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame(0, Order::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame('0.00', $this->buyer->fresh()->balance);
    }

    public function test_standard_agent_and_catalog_prices_share_checkout_discount_exempt_base(): void
    {
        // 让默认客户组有 90% 折扣：旧实现把空用户交给 AgentDiscountService::apply 时，
        // price_basis=standard 会被错误折成 112.50；标准价必须保持 125.00。
        $this->setDefaultCustomerGroupDiscount('90.00');
        $product = $this->product;
        $product->update([
            'pricing' => ['monthly' => '100.00', 'quarterly' => '270.00', 'annually' => 0],
            'setup_fee' => '5.00',
            'setup_fees' => ['monthly' => '10.00', 'quarterly' => '20.00'],
            'stock' => -1,
            'config_options' => [
                ['field' => 'os', 'name' => '操作系统', 'option_type' => 5, 'required' => 1, 'sub' => [
                    ['id' => 101, 'option_name' => 'Ubuntu 24.04', 'value' => 'ubuntu-24'],
                ]],
                ['field' => 'cpu', 'name' => 'CPU', 'option_type' => 6, 'required' => 1, 'sub' => [
                    ['id' => 102, 'option_name' => '2核心', 'value' => '2'],
                ]],
                ['field' => 'memory', 'name' => '内存', 'option_type' => 8, 'required' => 1, 'sub' => [
                    ['id' => 103, 'option_name' => '2G', 'value' => '2048'],
                ]],
                ['field' => 'system_disk_size', 'name' => '系统盘', 'option_type' => 13, 'required' => 1, 'sub' => [
                    ['id' => 104, 'option_name' => '30G', 'value' => '30'],
                ]],
                ['field' => 'bw', 'name' => '带宽', 'option_type' => 10, 'required' => 1, 'discount_exempt' => true, 'sub' => [
                    ['id' => 105, 'option_name' => '20Mbps', 'value' => '20', 'pricing' => ['monthly' => '10.00', 'quarterly' => '27.00']],
                ]],
                ['field' => 'ip_num', 'name' => 'IP数量', 'option_type' => 10, 'required' => 1, 'discount_exempt' => false, 'sub' => [
                    ['id' => 106, 'option_name' => '1个', 'value' => '1', 'pricing' => ['monthly' => '5.00', 'quarterly' => '12.00']],
                ]],
            ],
        ]);
        $product->refresh();
        config(['services.zjmf_upstream.v10_product_ids' => [$product->id]]);

        $area = $this->getJson($this->path.'/mf_cloud/order_page', $this->auth)
            ->assertOk()->json('data.data_center.0.city.0.area.0');
        $config = [
            'image_id' => 101, 'data_center_id' => $area['id'], 'line_id' => $area['line'][0]['id'],
            'duration_id' => 1, 'cpu' => 2, 'memory' => 2, 'bw' => 20, 'ip_num' => 1,
            'system_disk' => ['size' => 30, 'disk_type' => ''],
        ];
        $payload = ['qty' => 1, 'config_options' => $config];

        // 标准价：125 = base 100 + 初装费 10 + 可折扣配置 5 + 豁免配置 10；续费原价 115（不含初装费）。
        $standard = $this->form($this->path.'/config_option', ['price_basis' => 'standard'] + $payload)
            ->assertJsonPath('data.price', '125.00')->assertJsonPath('data.price_total', '125.00')
            ->assertJsonPath('data.renew_price', '115.00');
        $standardPreview = array_column($standard->json('data.preview'), 'price', 'name');
        $this->assertSame('10.00', $standardPreview['初装费']);
        $this->assertSame('10.00', $standardPreview['带宽']);
        $this->assertSame('5.00', $standardPreview['IP数量']);
        $this->assertEquals(125, array_sum($standardPreview));

        // 代理价（当前代理 80%）：仅 (base 100 + 初装费 10 + 可折扣配置 5) × 0.8 = 92，加豁免配置 10 = 102；
        // 不能把整单 125 × 0.8 = 100（旧实现少收/少报 2 元）。
        $agent = $this->form($this->path.'/config_option', $payload)
            ->assertJsonPath('data.price', '102.00')->assertJsonPath('data.price_total', '102.00')
            ->assertJsonPath('data.renew_price', '94.00');
        $agentPreview = array_column($agent->json('data.preview'), 'price', 'name');
        $this->assertSame('8.00', $agentPreview['初装费']);
        $this->assertSame('10.00', $agentPreview['带宽']);
        $this->assertSame('4.00', $agentPreview['IP数量']);
        $this->assertEquals(102, array_sum($agentPreview));

        // 与实际结算同口径：CheckoutService::quote 给出拆分，priceQuoteForUser 给出金额，并创建真实账单验证落账。
        $cloud = app(V10CatalogService::class)->cloud($product->id);
        [$resolved] = app(V10ProductOptions::class)->selection($product, ['configoption' => $cloud->selection($config)]);
        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'monthly', $resolved, 1);
        $this->assertSame('100.00', $quote['base_amount']);
        $this->assertSame('10.00', $quote['setup_fee']);
        $this->assertSame('5.00', $quote['discountable_config_amount']);
        $this->assertSame('10.00', $quote['discount_exempt_config_amount']);
        $this->assertSame('125.00', $quote['total_amount']);
        $expected = $checkout->priceQuoteForUser($product, $this->buyer, $quote);
        $this->assertSame('102.00', Money::format($expected['amount']));
        $this->assertSame('80.00', Money::format($expected['pricing']['discount_rate']));
        $this->assertSame(Money::format($expected['amount']), $agent->json('data.price'));

        $invoice = $this->createCheckoutInvoiceForQuote($product, $resolved, $quote, $expected);
        $this->assertSame('102.00', (string) $invoice->amount);
        // 普通下单未传 exclude_setup_fee_from_renewal：不能写入 renew_base_amount，后续续费沿用旧快照口径。
        $this->assertArrayNotHasKey('renew_base_amount', (array) $invoice->config_pricing_snapshot);

        // Duration 与 config_option 同价；标准价不因登录用户而变，代理价按同一拆分计算。
        $this->form($this->path.'/mf_cloud/duration', ['price_basis' => 'standard'] + $config)
            ->assertJsonPath('data.0.price', '125.00')->assertJsonPath('data.1.price', '329.00');
        $this->form($this->path.'/mf_cloud/duration', $config)
            ->assertJsonPath('data.0.price', '102.00')->assertJsonPath('data.1.price', '268.60');

        // 目录：公开列表/匿名详情/标准价详情 = 125；带代理令牌默认详情 = 102；代理令牌显式 standard = 125。
        $this->getJson(self::BASE.'/api/v1/product')->assertJsonPath('data.list.0.price', '125.00');
        $this->getJson(self::BASE.'/api/v1/product/'.$product->id)
            ->assertJsonPath('data.product.price', '125.00');
        $this->getJson(self::BASE.'/api/v1/product/'.$product->id, $this->auth)
            ->assertJsonPath('data.product.price', '102.00');
        $this->getJson(self::BASE.'/api/v1/product/'.$product->id.'?price_basis=standard', $this->auth)
            ->assertJsonPath('data.product.price', '125.00');
        $this->getJson(self::BASE.'/api/v1/product/'.$product->id.'?price_basis=agent', $this->auth)
            ->assertJsonPath('data.product.price', '102.00');
    }

    public function test_checkout_requires_a_trusted_session_bound_lookup_and_the_original_position(): void
    {
        $site = $this->site();
        $this->delete(self::CONSOLE.'/cart', $site, $this->auth)->assertJsonPath('status', 400);
        config(['services.zjmf_upstream.v10_purchase_enabled' => true]);
        $this->delete(self::CONSOLE.'/cart', $site, $this->auth)->assertJsonPath('status', 400);
        // 空白名单：准入允许普通读取，但不能获得交易 session（必须显式配置出口白名单）。
        $this->buyer->forceFill(['api_ip_allowlist' => []])->save();
        $this->delete(self::CONSOLE.'/cart', $site, $this->auth)
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '请在上游 API 白名单中填写财务服务器的独立出口 IP 后重新登录');
        $this->allowPurchase();
        $this->addCloud();
        $this->settleCloud($site)->assertJsonPath('status', 400);
        foreach (['downstream_host_id' => 0, 'downstream_url' => 'https://user@site.test/',
            'downstream_token' => ' ', 'downstream_client_id' => true, 'downstream_system_type' => 'v10'] as $key => $value) {
            $this->delete(self::CONSOLE.'/cart', [$key => $value] + $site, $this->auth)->assertJsonPath('status', 400);
        }
        $this->lookup($site);
        $this->addCloud();
        foreach ([[], [1], [0, 1], ['invalid' => 0], ['00']] as $positions) {
            $this->form(self::CONSOLE.'/cart/settle', $site + compact('positions'))->assertJsonPath('status', 400);
        }
        $this->settleCloud($site + ['amount' => '0.01'])->assertJsonPath('status', 400);
        $this->settleCloud(['downstream_client_id' => 5] + $site)->assertJsonPath('status', 400);
        $this->travel(121)->seconds();
        $this->settleCloud($site)->assertJsonPath('status', 400);
        $this->lookup($site);
        $this->addCloud(['customfield' => ['scene' => 'new']]);
        $this->settleCloud($site)->assertJsonPath('status', 400);
        $this->assertSame(0, Invoice::where('user_id', $this->buyer->id)->count());
    }

    public function test_separate_logins_isolate_interleaved_quotes_and_same_host_id_at_two_sites(): void
    {
        $this->allowPurchase();
        $first = $this->site();
        $second = ['downstream_url' => 'https://another.example.test'] + $this->site();
        $a = $this->auth;
        $b = $this->login();
        $this->assertFalse($a === $b);
        $this->lookup($first);
        $this->delete(self::CONSOLE.'/cart', $second, $a)->assertJsonPath('status', 400);
        $this->addCloud([], 20);
        $this->delete(self::CONSOLE.'/cart', $first, $a)->assertJsonPath('status', 400);
        $this->addCloud(['customfield' => ['scene' => 'new']]);
        $this->delete(self::CONSOLE.'/cart', [], $a)->assertJsonPath('status', 200);
        $this->delete(self::CONSOLE.'/cart', $second, $a)->assertJsonPath('status', 400);
        $this->auth = $b;
        $this->lookup($second);
        $this->addCloud();
        $this->settleCloud($first)->assertJsonPath('status', 400);
        $secondOrder = $this->settleCloud($second)->assertJsonPath('status', 200)->assertJsonPath('data.amount', '28.00')->json('data');
        $this->auth = $a;
        $firstOrder = $this->settleCloud($first)->assertJsonPath('status', 200)->assertJsonPath('data.amount', '36.00')->json('data');
        $this->assertNotSame($firstOrder['order_id'], $secondOrder['order_id']);
        $this->assertNotSame($firstOrder['host_ids'], $secondOrder['host_ids']);
        $this->assertSame(0, (int) $this->product->refresh()->stock);
        $this->assertSame('40.00', Invoice::where('order_id', $firstOrder['order_id'])->sole()->config_pricing_snapshot['renew_base_amount']);
        $this->payCloud($secondOrder)->assertJsonPath('status', 400);
        $this->assertSame(2, ZjmfUpstreamBinding::where('user_id', $this->buyer->id)->count());
    }

    public function test_original_order_survives_lost_response_balance_failure_and_new_login(): void
    {
        $this->allowPurchase();
        $site = $this->site();
        $this->lookup($site);
        $this->addCloud();
        $data = $this->settleCloud($site)->assertJsonPath('status', 200)->json('data');
        $this->settleCloud($site)->assertJsonPath('data', $data);
        $invoice = Invoice::where('order_id', $data['order_id'])->sole();
        $this->assertStringContainsString('余额不足', $this->payCloud($data)->assertJsonPath('status', 400)->json('msg'));
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertTrue($invoice->service->provision_data['zjmf_awaiting_payment']);
        $this->auth = $this->login();
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $this->payCloud($data)->assertJsonPath('status', 400);
        foreach (['downstream_token' => bin2hex(random_bytes(16)), 'downstream_client_id' => 52] as $key => $value) {
            $this->delete(self::CONSOLE.'/cart', [$key => $value] + $site, $this->auth)->assertJsonPath('status', 400);
        }
        $this->lookup(['downstream_url' => 'https://FINANCE.example.test:443/path/'] + $site)->assertJsonPath('data', $data);
        $this->payCloud($data, ['gateway' => 'alipay'])->assertJsonPath('status', 400);
        $this->payCloud($data, ['amount' => '0.01'])->assertJsonPath('status', 400);
        $legacy = $this->post('/api/v2/zjmf/zjmf_api_login', $this->credentials)->assertJsonPath('status', 200)->json('jwt');
        $this->post('/api/v2/zjmf/apply_credit', ['invoiceid' => $invoice->id, 'use_credit' => 1],
            ['Authorization' => 'Bearer '.$legacy])->assertJsonPath('status', 400);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->payCloud($data)->assertJsonPath('status', 200)->assertJsonPath('code', 'Paid')->assertJsonPath('data.domainstatus', 'Active');
        $this->payCloud($data)->assertJsonPath('status', 400)->assertJsonPath('code', 'Paid');
        foreach (['http://finance.example.test/path', 'https://moved.example.test'] as $url) {
            $this->delete(self::CONSOLE.'/cart', ['downstream_url' => $url] + $site, $this->auth)->assertJsonPath('status', 400);
        }
        $this->delete(self::CONSOLE.'/cart', $site, $this->auth)->assertJsonPath('status', 400);
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->refresh()->status);
        $this->assertSame(1, (int) $this->product->refresh()->stock);
        $this->assertSame(1, Invoice::where('user_id', $this->buyer->id)->count());

        // 新购结算写入的 renew_base_amount=30.00（base 30 不含初装费 5、已扣代理折扣）；
        // 开通创建服务时必须写回 amount=30.00 与锁价 base_amount=30.00，避免续费重复收初装费。
        $invoice->refresh();
        $this->assertSame('30.00', (string) ($invoice->config_pricing_snapshot['renew_base_amount'] ?? ''));
        $service = Service::query()->findOrFail((int) $invoice->service_id);
        $this->assertSame('30.00', (string) $service->amount);
        $this->assertSame('30.00', (string) ($service->locked_pricing['monthly']['base_amount'] ?? ''));
        $this->assertSame('90.00', (string) ($service->locked_pricing['quarterly']['base_amount'] ?? ''));
    }

    public function test_interleaved_duplicate_add_price_change_and_sold_out_are_rejected_before_reserving(): void
    {
        $this->allowPurchase();
        $site = $this->site();
        $this->lookup($site);
        $this->addCloud();
        $this->form(self::CONSOLE.'/cart', ['product_id' => $this->product->id, 'qty' => 1,
            'config_options' => ['bw' => 20] + $this->configuration()])->assertJsonPath('status', 400);
        $this->settleCloud($site)->assertJsonPath('status', 400);
        $this->lookup($site);
        $this->addCloud();
        $this->product->update(['setup_fee' => '9.00']);
        $this->settleCloud($site)->assertJsonPath('status', 400);
        $this->assertSame(2, (int) $this->product->refresh()->stock);
        $this->lookup($site);
        $this->addCloud();
        $this->product->update(['stock' => 0]);
        $this->settleCloud($site)->assertJsonPath('status', 400);
        $this->assertSame(0, Invoice::where('user_id', $this->buyer->id)->count());
    }

    public function test_disabling_purchase_changed_amount_or_manual_setup_never_charges_a_reserved_order(): void
    {
        $this->allowPurchase();
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $site = $this->site();
        $this->product->update(['auto_setup' => 0]);
        $this->lookup($site);
        $this->addCloud();
        $this->settleCloud($site)->assertJsonPath('status', 400);
        $this->assertSame(2, (int) $this->product->refresh()->stock);
        $this->product->update(['auto_setup' => 1]);
        $this->lookup($site);
        $this->addCloud();
        $data = $this->settleCloud($site)->assertJsonPath('status', 200)->json('data');
        $invoice = Invoice::where('order_id', $data['order_id'])->sole();
        config(['services.zjmf_upstream.v10_purchase_enabled' => false]);
        $this->lookup($site)->assertJsonPath('data', $data);
        $this->payCloud($data)->assertJsonPath('status', 400);
        config(['services.zjmf_upstream.v10_purchase_enabled' => true]);
        $this->travel(601)->seconds();
        $this->payCloud($data)->assertJsonPath('status', 400);
        $this->lookup($site)->assertJsonPath('data', $data);
        $this->product->update(['auto_setup' => 0]);
        $this->payCloud($data)->assertJsonPath('status', 400);
        $this->product->update(['auto_setup' => 1]);
        foreach (['0.00', '29.00'] as $amount) {
            $invoice->update(['amount' => $amount]);
            $this->delete(self::CONSOLE.'/cart', $site, $this->auth)->assertJsonPath('status', 400);
            $this->payCloud($data)->assertJsonPath('status', 400);
        }
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->assertSame(InvoiceStatus::UNPAID, $invoice->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_only_unstarted_paid_orders_are_recovered_after_an_interrupted_dispatch(): void
    {
        $this->allowPurchase();
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $site = $this->site();
        $this->lookup($site);
        $this->addCloud();
        $data = $this->settleCloud($site)->assertJsonPath('status', 200)->json('data');
        $this->mock(PaidOrderBusinessFlowDispatcher::class)->shouldReceive('dispatchPaidInvoice')
            ->once()->andThrow(new \RuntimeException('模拟扣款提交后中断'));
        $this->payCloud($data)->assertJsonPath('status', 400)->assertJsonPath('code', 'Paid')
            ->assertJsonPath('data.domainstatus', 'Pending');
        $order = Order::findOrFail($data['order_id']);
        $this->assertSame(OrderStatus::PAID, $order->status);
        $this->assertTrue($order->invoice->config_snapshot['fulfillment_pending']);
        $this->assertSame(0, ZjmfV10Reservation::queueUnstartedPurchases());
        $this->travel(3)->minutes();
        $this->payCloud($data)->assertJsonPath('status', 400);
        Http::assertNothingSent();
        Bus::fake([ProcessPaidOrderFulfillmentJob::class, PushServiceToZjmfDownstreamJob::class, SyncSupplierBalanceJob::class]);
        $this->assertSame(1, ZjmfV10Reservation::queueUnstartedPurchases());
        $job = Bus::dispatched(ProcessPaidOrderFulfillmentJob::class)->sole();
        $this->assertSame($order->id, $job->orderId);
        $job->handle(app(PaymentService::class));
        $job->handle(app(PaymentService::class));
        $this->assertSame(OrderStatus::COMPLETED, $order->refresh()->status);
        $this->assertSame(0, ZjmfV10Reservation::queueUnstartedPurchases());
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->url() === 'https://cloud.example.test/v1/clouds'));
    }

    public function test_cancellation_releases_inventory_once_and_cannot_restart_or_charge_the_order(): void
    {
        $this->allowPurchase();
        $site = $this->site();
        $this->lookup($site);
        $this->addCloud();
        $data = $this->settleCloud($site)->assertJsonPath('status', 200)->json('data');
        $invoice = Invoice::where('order_id', $data['order_id'])->sole();
        app(CheckoutService::class)->cancel($invoice);
        $this->assertSame(2, (int) $this->product->refresh()->stock);
        $this->delete(self::CONSOLE.'/cart', $site, $this->auth)->assertJsonPath('status', 400);
        $this->settleCloud($site)->assertJsonPath('status', 400);
        $this->payCloud($data)->assertJsonPath('status', 400);
        $this->assertSame(InvoiceStatus::CANCELLED, $invoice->refresh()->status);
        $this->assertSame(2, (int) $this->product->refresh()->stock);
        $this->assertSame(1, Order::where('user_id', $this->buyer->id)->count());
    }

    public function test_cidr_allowlist_grants_v10_purchase_session_for_login_add_and_settle(): void
    {
        $this->allowPurchase();
        // 显式 CIDR 白名单（不是空白名单/默认放行）应命中 127.0.0.1，与准入策略共用 IpAllowlistMatcher。
        $this->buyer->forceFill(['api_ip_allowlist' => ['127.0.0.0/8']])->save();
        $this->auth = $this->login();
        $site = $this->site();

        $this->lookup($site)->assertJsonPath('status', 200);
        $this->addCloud();
        $data = $this->settleCloud($site)->assertJsonPath('status', 200)->json('data');
        $this->assertNotEmpty($data['host_ids']);
        $invoice = Invoice::query()->where('order_id', $data['order_id'])->sole();
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status);
        $this->assertSame('28.00', (string) $invoice->amount);
        $this->assertSame(1, (int) $this->product->refresh()->stock);

        // 显式白名单不含当前出口：策略直接拒绝，不能读取/加购/结算。
        $this->buyer->forceFill(['api_ip_allowlist' => ['192.0.2.20']])->save();
        $otherSite = ['downstream_url' => 'https://other.example.test'] + $site;
        $this->delete(self::CONSOLE.'/cart', $otherSite, $this->auth)
            ->assertJsonPath('status', 405);
        // 清空白名单后准入通过，但仍非显式白名单出口，拿不到 session，不能开启正式加购。
        $this->buyer->forceFill(['api_ip_allowlist' => []])->save();
        $unboundSite = [
            'downstream_url' => 'https://unbound.example.test',
            'downstream_host_id' => 10087,
            'downstream_token' => bin2hex(random_bytes(16)),
        ] + $site;
        $this->delete(self::CONSOLE.'/cart', $unboundSite, $this->auth)
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '请在上游 API 白名单中填写财务服务器的独立出口 IP 后重新登录');
    }

    private function allowPurchase(): void
    {
        config(['services.zjmf_upstream.v10_purchase_enabled' => true]);
        $this->buyer->forceFill(['api_ip_allowlist' => ['127.0.0.1']])->save();
        $this->activateIntegrationPluginForTest('upstream', 'mofang_cloud');
        $this->app->forgetInstance(ProviderRegistry::class);
        $this->app->forgetInstance(ProviderResolver::class);
        $supplier = Supplier::query()->create(['name' => '测试主控', 'code' => 'v10-'.bin2hex(random_bytes(5)), 'status' => 1]);
        $this->product->update(['auto_setup' => 1, 'console_template' => Product::CONSOLE_TEMPLATE_COMPUTE]);
        $writer = app(UpstreamBindingWriter::class);
        $writer->syncSupplierBinding($supplier, [
            'provider_key' => ProviderKey::MOFANG_CLOUD_API, 'base_url' => 'https://cloud.example.test',
            'account_name' => 'fixture', 'api_key' => bin2hex(random_bytes(16)), 'provider_config' => ['api_mode' => 'legacy'],
        ]);
        $writer->syncProductBinding($this->product, $supplier, '88', ['name' => '测试云主机', 'source' => 'product_sync']);
        Bus::fake([PushServiceToZjmfDownstreamJob::class, SyncSupplierBalanceJob::class]);
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            'cloud.example.test/v1/user/check' => Http::response(['id' => 12]),
            'cloud.example.test/v1/image*' => Http::response(['data' => [['id' => 7, 'name' => 'Debian 12', 'status' => 1]]]),
            'cloud.example.test/v1/clouds' => Http::response(['id' => 88]),
            'cloud.example.test/v1/clouds/88*' => Http::response(['id' => 88, 'status' => 'on', 'mainip' => '192.0.2.88']),
            'cloud.example.test/*' => Http::response([]),
        ]);
    }

    private function site(): array
    {
        return [
            'downstream_url' => 'https://finance.example.test/path', 'downstream_system_type' => 'finance',
            'downstream_host_id' => 10086, 'downstream_client_id' => 51, 'downstream_token' => bin2hex(random_bytes(16)),
        ];
    }

    private function lookup(array $site): TestResponse
    {
        return $this->delete(self::CONSOLE.'/cart', $site, $this->auth)->assertOk()->assertJsonPath('status', 200);
    }

    private function addCloud(array $extra = [], int $bw = 10): void
    {
        $this->form(self::CONSOLE.'/cart', $extra + ['product_id' => $this->product->id, 'qty' => 1,
            'config_options' => ['bw' => $bw] + $this->configuration()])->assertJsonPath('status', 200);
    }

    private function settleCloud(array $site): TestResponse
    {
        return $this->form(self::CONSOLE.'/cart/settle', $site + ['positions' => [0]]);
    }

    private function payCloud(array $data, array $extra = []): TestResponse
    {
        return $this->form(self::CONSOLE.'/pay', $extra + ['id' => $data['order_id'], 'gateway' => 'credit']);
    }

    private function login(): array
    {
        $jwt = $this->post(self::BASE.'/api/v1/auth', $this->credentials)->assertJsonPath('status', 200)->json('data.jwt');

        return ['Authorization' => 'Bearer '.$jwt];
    }

    private function configuration(): array
    {
        $area = $this->getJson($this->path.'/mf_cloud/order_page', $this->auth)
            ->assertJsonPath('status', 200)->json('data.data_center.0.city.0.area.0');

        return [
            'image_id' => 21, 'data_center_id' => $area['id'], 'line_id' => $area['line'][0]['id'],
            'duration_id' => 1, 'cpu' => 2, 'memory' => 2, 'bw' => 10, 'system_disk' => ['size' => 30, 'disk_type' => ''],
            'network_type' => 'normal', 'vpc' => ['id' => '', 'ips' => ''], 'ip_num' => '', 'ipv6_num' => '',
            'backup_num' => '', 'snap_num' => '', 'nat_acl_limit_enable' => 0, 'security_group_protocol' => [],
        ];
    }

    private function form(string $url, array $data): TestResponse
    {
        parse_str(http_build_query($data), $form);

        return $this->post($url, $form, $this->auth)->assertOk();
    }

    private function setDefaultCustomerGroupDiscount(string $rate): void
    {
        if (CustomerGroup::query()->where('is_default', 1)->exists()) {
            CustomerGroup::query()->where('is_default', 1)->update(['status' => 1, 'default_discount_rate' => $rate]);

            return;
        }

        CustomerGroup::query()->create([
            'name' => '默认客户组', 'code' => 'default-v10-test', 'status' => 1,
            'default_discount_rate' => $rate, 'is_default' => 1, 'sort_order' => 0, 'remark' => '',
        ]);
    }

    private function createCheckoutInvoiceForQuote(Product $product, array $config, array $quote, array $pricing): Invoice
    {
        $agentPricing = $pricing['pricing'];
        $agentPricing['agent_amount'] = $pricing['amount'];
        $token = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            'monthly',
            $config,
            [
                // 与 main 现有 CheckoutService::create 的 assertQuoteToken 口径一致：
                // 它把折后应付金额同时作为 token 的 original_amount 入参校验。
                'subtotal_amount' => $pricing['amount'],
                'total_amount' => $pricing['amount'],
                'base_amount' => $quote['base_amount'],
                'config_amount' => $quote['config_amount'],
                'setup_fee' => $quote['setup_fee'],
                'discount_amount' => 0,
                'agent_discount_rate' => $agentPricing['discount_rate'],
                'cost_rate' => $agentPricing['cost_rate'],
                'agent_group_id' => $agentPricing['agent_group_id'] ?? 0,
                'product_discount_group_id' => $agentPricing['product_discount_group_id'] ?? 0,
                'customer_group_id' => $agentPricing['customer_group_id'] ?? 0,
                'agent_amount' => $pricing['amount'],
                'user_coupon_id' => 0,
            ],
            ['user_id' => (int) $this->buyer->id]
        )['quote_token'];

        return app(CheckoutService::class)->create((int) $this->buyer->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config' => $config,
            'quote_token' => $token,
        ], ['idempotency_key' => 'v10-pricing-'.bin2hex(random_bytes(8))]);
    }
}
