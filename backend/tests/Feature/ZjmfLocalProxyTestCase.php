<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Jobs\SyncSupplierBalanceJob;
use App\Models\AgentGroup;
use App\Models\FirstProductGroup;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 本地代理只读切片的共用夹具；不包含任何交易、主机或控制写能力。 */
abstract class ZjmfLocalProxyTestCase extends TestCase
{
    use DatabaseTransactions;

    protected const BASE = '/api/v2/zjmf/local';

    protected const LOGIN = self::BASE.'/zjmf_api_login';

    protected const LIST = self::BASE.'/cart/all';

    protected const CONSOLE = self::BASE.'/console/v1';

    protected Product $product;

    protected User $buyer;

    protected array $credentials;

    protected string $path;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $slug = 'local-'.bin2hex(random_bytes(5));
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
            'product_group_id' => $leaf->id, 'product_type' => ProductType::CLOUD_SERVER,
            'custom_display_name' => '测试云主机', 'remark' => '内部备注',
            'description' => '<p onclick="alert(1)">公开描述</p><script>内部备注</script>',
            'pricing' => ['monthly' => '30.00', 'quarterly' => '81.00', 'annually' => 0],
            'setup_fee' => 0, 'stock' => 2, 'status' => 1, 'auto_setup' => 1, 'purchase_requires' => [],
            'config_options' => [
                ['field' => 'os', 'option_type' => 5, 'sub' => [
                    ['id' => 21, 'option_name' => 'Debian^Debian 12', 'value' => '内部镜像'],
                    ['id' => 22, 'option_name' => 'Ubuntu 24.04', 'value' => 'ubuntu'],
                    ['id' => 23, 'option_name' => '不可售', 'hidden' => 1],
                ]],
                ['field' => 'cpu', 'option_type' => 6, 'sub' => [['id' => 41, 'option_name' => '2核心', 'value' => '2']]],
                ['field' => 'memory', 'option_type' => 8, 'sub' => [['id' => 51, 'option_name' => '2G', 'value' => '2048']]],
                ['field' => 'system_disk_size', 'option_type' => 13, 'sub' => [['id' => 61, 'option_name' => '30G', 'value' => '30']]],
                ['field' => 'bw', 'option_type' => 10, 'sub' => [
                    ['id' => 81, 'option_name' => '10Mbps', 'value' => '10', 'pricing' => ['monthly' => '5.00', 'quarterly' => '13.50']],
                ]],
            ],
        ]);
        $this->path = self::BASE.'/api/product/'.$this->product->id;
        $agent = AgentGroup::query()->create([
            'name' => '测试代理', 'code' => $slug, 'status' => 1, 'default_discount_rate' => '80.00',
        ]);
        $this->buyer = User::factory()->create(['agent_group_id' => $agent->id]);
        $this->credentials = app(UpstreamApiCredentialService::class)->enable($this->buyer);
        config([
            'services.zjmf_upstream.enabled' => true,
            'services.zjmf_upstream.local_products' => json_encode([$this->buyer->id => [$this->product->id]]),
        ]);
    }

    protected function bindController(): int
    {
        $this->activateIntegrationPluginForTest('upstream', 'mofang_cloud');
        $this->app->forgetInstance(ProviderRegistry::class);
        $this->app->forgetInstance(ProviderResolver::class);
        $supplier = Supplier::query()->create(['name' => '测试主控', 'code' => 'local-'.bin2hex(random_bytes(5)), 'status' => 1]);
        $writer = app(UpstreamBindingWriter::class);
        $writer->syncSupplierBinding($supplier, [
            'provider_key' => ProviderKey::MOFANG_CLOUD_API, 'base_url' => 'https://cloud.example.test',
            'account_name' => 'fixture', 'api_key' => bin2hex(random_bytes(16)), 'provider_config' => ['api_mode' => 'legacy'],
        ]);
        $id = $writer->syncProductBinding($this->product, $supplier);
        $this->assertNotNull($id);

        return $id;
    }

    protected function login(): array
    {
        $jwt = $this->post(self::LOGIN, $this->credentials)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('status', 200)->assertJsonMissingPath('data.jwt')->json('jwt');

        return ['Authorization' => 'Bearer '.$jwt];
    }

    protected function purchaseFixture(): array
    {
        config(['services.zjmf_upstream.local_purchase_enabled' => true]);
        $this->product->update(['console_template' => Product::CONSOLE_TEMPLATE_COMPUTE]);
        $this->bindController();
        Bus::fake([PushServiceToZjmfDownstreamJob::class, SyncSupplierBalanceJob::class]);
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            'cloud.example.test/v1/user/check' => Http::response(['id' => 12]),
            'cloud.example.test/v1/image*' => Http::response(['data' => [['id' => 7, 'name' => 'Debian 12', 'status' => 1]]]),
            'cloud.example.test/v1/clouds' => Http::response(['id' => 88]),
            'cloud.example.test/v1/clouds/88*' => Http::response(['id' => 88, 'status' => 'on', 'mainip' => '192.0.2.88']),
            'cloud.example.test/*' => Http::response([]),
        ]);
        $detail = $this->getJson($this->path, $this->login())->assertJsonPath('status', 200)->json('data');

        return [
            'downstream_url' => 'https://finance.example.test/shop', 'downstream_token' => bin2hex(random_bytes(16)),
            'downstream_id' => 36, 'downstream_host_id' => 36, 'downstream_client_id' => 7,
            'downstream_system_type' => 'finance', 'price_basis' => 'agent', 'direct_upstream_node_id' => 3,
            'direct_upstream_product_id' => $this->product->id, 'product_uid' => $detail['product_uid'],
            'config_version_source' => 'upstream', 'config_version' => $detail['config_version'], 'config_hash' => $detail['config_hash'],
        ];
    }

    protected function clearCart(array $site): TestResponse
    {
        return $this->delete(self::CONSOLE.'/cart', $site, $this->login())->assertOk();
    }

    protected function addCart(array $site, array $options = []): TestResponse
    {
        return $this->post(self::CONSOLE.'/cart', $site + [
            'qty' => '1', 'product_id' => $this->product->id,
            'config_options' => $options + [
                'recommend_config_id' => $this->product->id, 'duration_id' => '1', 'image_id' => '21',
                'cpu' => '2', 'memory' => '2', 'system_disk' => ['size' => '30'], 'bw' => '10',
                'network_type' => 'normal', 'data_disk' => [], 'security_group_protocol' => [],
            ],
            'customfield' => ['scene' => 'new', 'promo_code' => '', 'billing_cycle_time' => '', 'event_promotion' => ''],
            'self_defined_field' => [],
        ], $this->login())->assertOk();
    }

    protected function settleCart(array $site): TestResponse
    {
        return $this->post(self::CONSOLE.'/cart/settle', $site + ['positions' => ['0']], $this->login())->assertOk();
    }

    protected function payInvoice(array $site, int $id): TestResponse
    {
        return $this->post(self::CONSOLE.'/pay', $site + ['invoiceid' => $id, 'use_credit' => '1'], $this->login())->assertOk();
    }

    protected function createInvoice(array $site, array $options = []): Invoice
    {
        $this->clearCart($site)->assertJsonPath('data', []);
        $this->addCart($site, $options)->assertJsonPath('status', 200);
        $data = $this->settleCart($site)->assertJsonPath('status', 200)->assertJsonPath('data.hostid', [])
            ->assertJsonPath('data.paid', false)->json('data');
        $invoice = Invoice::findOrFail($data['invoiceid']);
        $this->assertSame($invoice->order_id, $data['orderid']);
        $this->assertSame($invoice->amount, $data['total']);

        return $invoice;
    }

    protected function activeLocalHost(): Service
    {
        config(['services.zjmf_upstream.local_management_enabled' => true]);
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        app(AccountService::class)->setCashBalance($this->buyer, '300.00');
        $this->payInvoice($site, $invoice->id)->assertJsonPath('data.domainstatus', 'Active');

        return $invoice->refresh()->service;
    }

    protected function loginResponse(): TestResponse
    {
        return $this->post(self::LOGIN, $this->credentials);
    }

    protected function assertHidden(array $auth): void
    {
        $this->getJson(self::LIST, $auth)->assertJsonPath('data.products', [])->assertJsonPath('data.count', 0);
        $this->getJson($this->path, $auth)->assertExactJson(['status' => 400, 'msg' => '商品不可用']);
    }
}
