<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Service;
use App\Models\SupplierPluginBinding;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\LocalProxyQuoteService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\MofangCloudAdapter;

final class ZjmfLocalProxyVpcTest extends ZjmfLocalProxyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->product->update(['config_options' => [
            ...$this->product->config_options,
            ['field' => 'network_type', 'option_type' => 2, 'sub' => [
                ['id' => 31, 'option_name' => 'Classic', 'value' => 'normal'],
                ['id' => 32, 'option_name' => 'VPC', 'value' => 'vpc'],
            ]],
            ['field' => 'data_disk_size', 'option_type' => 19, 'unit' => 'G',
                'qty_minimum' => 0, 'qty_maximum' => 1000, 'qty_stage' => 1, 'sub' => [
                    ['qty_minimum' => 0, 'qty_maximum' => 1000, 'pricing' => ['monthly' => '0.10', 'quarterly' => '0.00']],
                ]],
            ['field' => 'nat_acl_limit', 'option_type' => 2, 'sub' => [
                ['id' => 101, 'option_name' => '10', 'value' => '10'],
            ]],
        ]]);
    }

    public function test_vpc_search_and_create_require_purchase_switch_and_auto_planning_only(): void
    {
        $site = $this->purchaseFixture();
        $id = $this->product->id;
        $path = self::BASE.'/local_proxy/product/'.$id.'/mf_cloud/vpc_network';
        $search = $path.'/search?data_center_id='.$id;
        $auth = $this->login();
        $this->getJson($search)->assertJsonPath('status', 405);
        $this->getJson($search, $auth)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertExactJson(['status' => 200, 'msg' => '请求成功', 'data' => ['list' => [], 'count' => 0]]);
        foreach (['', '?data_center_id='.($id + 1), '?data_center_id='.$id.'x'] as $query) {
            $this->getJson($path.'/search'.$query, $auth)->assertOk()->assertExactJson(['status' => 400, 'msg' => '商品不可用']);
        }
        $form = ['name' => 'VPC-A1', 'data_center_id' => (string) $id, 'ips' => ''];
        $this->post($path, $form)->assertJsonPath('status', 405);
        config(['services.zjmf_upstream.local_purchase_enabled' => false]);
        $this->post($path, $form, $auth)->assertJsonPath('status', 400);
        config(['services.zjmf_upstream.local_purchase_enabled' => true]);
        foreach ([
            ['ips' => '10.0.0.0/24'], ['name' => '<invalid>'], ['name' => ''],
            ['data_center_id' => $id + 1], ['downstream_client_id' => 1], ['vpc' => 3],
        ] as $invalid) {
            $this->post($path, $invalid + $form, $auth)->assertJsonPath('status', 400);
        }
        $this->post($path.'?id=1', $form, $auth)->assertJsonPath('status', 400);
        $this->product->update(['stock' => 0]);
        $this->post($path, $form, $auth)->assertJsonPath('status', 400);
        $this->product->update(['stock' => 1]);
        config(['services.zjmf_upstream.local_products' => json_encode([$this->buyer->id => [$id + 1]])]);
        $this->post($path, $form, $auth)->assertJsonPath('status', 400);
        $this->assertDatabaseMissing('zjmf_local_vpc_networks', ['user_id' => $this->buyer->id]);
        Http::assertNothingSent();
    }

    public function test_vpc_add_claims_logical_network_and_settle_explicitly_refuses_unisolated_master_purchase(): void
    {
        $site = $this->purchaseFixture();
        $network = $this->createNetwork();
        $other = $this->createNetwork();
        $this->assertNotSame($network, $other);
        $options = $this->networkOptions($network);
        $this->clearCart($site)->assertJsonPath('status', 200);
        $this->addCart($site, $options)->assertJsonPath('status', 200);
        $row = DB::table('zjmf_local_vpc_networks')->where('id', $network);
        $this->assertNotNull($row->value('identity'));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $row->value('identity'));

        $otherSite = ['downstream_host_id' => 37, 'downstream_id' => 37, 'downstream_client_id' => 8] + $site;
        $this->clearCart($otherSite)->assertJsonPath('status', 200);
        $this->addCart($otherSite, $options)->assertJsonPath('status', 400);
        $this->settleCart($site)->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '当前主控未提供独立客户隔离，本地代理暂不开放 VPC/固定 NAT 新购开通');
        $this->assertFalse(Invoice::where('user_id', $this->buyer->id)->exists());
        $this->assertSame(2, (int) $this->product->fresh()->stock);
        Http::assertNothingSent();
    }

    public function test_fixed_customer_or_network_fields_are_rejected_and_fixed_nat_has_no_client_vpc_name(): void
    {
        $site = $this->purchaseFixture();
        $network = $this->createNetwork();
        $identity = 'a'.str_repeat('b', 63);
        DB::table('zjmf_local_vpc_networks')->where('id', $network)->update(['identity' => $identity]);
        $version = (int) DB::table('zjmf_local_vpc_networks')->where('id', $network)->value('config_version');
        $invoice = new Invoice(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'idempotency_key' => 'vpc-unit']);
        $invoice->setRelation('product', $this->product);
        $quote = app(LocalProxyQuoteService::class);
        $binding = ['identity' => $identity, 'snapshot' => ['config_version' => $version]];
        $localVpc = ['id' => $network, 'data_center_id' => $this->product->id];
        $vpcItem = ['config' => ['network_type' => 'vpc', 'nat_acl_limit' => 10], 'local_vpc' => $localVpc];
        $fields = $quote->provisionFields($invoice, $vpcItem, $binding);
        $this->assertArrayNotHasKey('vpc_name', $fields);
        $this->assertArrayNotHasKey('vpc', $fields);
        foreach ([
            'wrong identity' => [$invoice, ['identity' => str_repeat('c', 64), 'snapshot' => $binding['snapshot']], $vpcItem],
            'wrong version' => [$invoice, ['identity' => $identity, 'snapshot' => ['config_version' => $version + 1]], $vpcItem],
            'wrong area' => [$invoice, $binding, ['config' => $vpcItem['config'], 'local_vpc' => ['data_center_id' => $this->product->id + 1] + $localVpc]],
            'wrong invoice user' => [new Invoice(['user_id' => $this->buyer->id + 1, 'product_id' => $this->product->id, 'idempotency_key' => 'vpc-unit']), $binding, $vpcItem],
        ] as $case) {
            try {
                $quote->provisionFields($case[0], $case[2], $case[1]);
                $this->fail('固定 NAT VPC 也必须复核逻辑网络 claim 与身份/版本');
            } catch (BusinessException $exception) {
                $this->assertSame('VPC 与原订单绑定不一致', $exception->getMessage());
            }
        }

        $fixedClient = [
            ...$this->product->config_options,
            ['field' => 'client_id', 'hidden' => true, 'option_type' => 2, 'sub' => [['id' => 241, 'option_name' => 'fixed', 'value' => '12']]],
        ];
        $this->product->update(['config_options' => $fixedClient]);
        try {
            $quote->provisionFields($invoice, ['config' => ['network_type' => 'vpc'], 'local_vpc' => ['id' => $network, 'data_center_id' => $this->product->id]], $binding);
            $this->fail('固定客户字段不应进入独立 VPC 订单');
        } catch (BusinessException $exception) {
            $this->assertSame('商品指定了固定客户或网络，不能创建独立 VPC', $exception->getMessage());
        }
    }

    public function test_enabled_fixed_nat_vpc_purchase_creates_isolated_client_and_omits_master_vpc_name(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $site = $this->purchaseFixture();
        $network = $this->createNetwork();
        $this->clearCart($site)->assertJsonPath('status', 200);
        $this->addCart($site, $this->networkOptions($network))->assertJsonPath('status', 200);
        $invoice = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $this->assertSame('vpc', $invoice->config_snapshot['network_type']);
        $this->assertArrayNotHasKey('vpc_name', $invoice->order->config_snapshot);
        $order = $invoice->order;
        $service = Service::query()->findOrFail($invoice->service_id);
        $supplier = app(PluginBindingResolver::class)->supplierForProduct($this->product);
        $this->assertNotNull($supplier);
        $checks = Http::sequence()->push(['id' => 0])->push(['id' => 71]);
        $this->fakeProvision([
            'cloud.example.test/v1/user/check' => $checks,
            'cloud.example.test/v1/user' => Http::response(['status' => 'success']),
            'cloud.example.test/v1/clouds' => Http::sequence()->push(['id' => 88]),
        ]);
        $this->executePaidProvision($site, $invoice->id);

        $expectedUser = $this->isolatedUsername($invoice, $order);
        $userCalls = Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/user');
        $this->assertCount(1, $userCalls);
        $this->assertSame($expectedUser, $userCalls->first()[0]->data()['username'] ?? null);
        $this->assertStringNotContainsString('@', (string) ($userCalls->first()[0]->data()['username'] ?? ''));
        $this->assertSame('', $userCalls->first()[0]->data()['email'] ?? '');
        $this->assertSame('', $userCalls->first()[0]->data()['real_name'] ?? '');
        $cloudCalls = Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/clouds');
        $this->assertCount(1, $cloudCalls);
        $cloudPayload = $cloudCalls->first()[0]->data();
        $this->assertSame('71', (string) ($cloudPayload['client'] ?? ''));
        $this->assertSame('vpc', $cloudPayload['network_type'] ?? null);
        $this->assertArrayNotHasKey('vpc_name', $cloudPayload);
        $this->assertArrayNotHasKey('vpc', $cloudPayload);
        $this->assertSame('10', (string) ($cloudPayload['nat_acl_limit'] ?? ''));
        $state = $service->refresh()->provision_data;
        $this->assertEquals([
            'username' => $expectedUser, 'client_id' => 71,
            'order_id' => (int) $order->id, 'invoice_id' => (int) $invoice->id,
        ], $state['local_upstream_client'] ?? null);
        $this->assertStringNotContainsString('password', json_encode($state['local_upstream_client'] ?? [], JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('upstream_provision_uncertain_at', $state);
        $this->assertSame(88, (int) ($state['upstream_host_id'] ?? 0));
    }

    public function test_enabled_non_fixed_vpc_purchase_sends_own_vpc_name_and_rechecks_claim_tamper(): void
    {
        $this->product->update(['config_options' => array_values(array_filter(
            $this->product->config_options,
            static fn (array $group): bool => ($group['field'] ?? '') !== 'nat_acl_limit',
        ))]);
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $site = $this->purchaseFixture();
        $network = $this->createNetwork();
        $options = $this->networkOptions($network);
        unset($options['nat_acl_limit_enable']);
        // 跨用户/错误区域或版本 claim 仍拒绝加购。
        $row = DB::table('zjmf_local_vpc_networks')->where('id', $network);
        $version = (int) $row->value('config_version');
        $row->update(['config_version' => $version + 1]);
        $this->clearCart($site);
        $this->addCart($site, $options)->assertJsonPath('status', 400);
        $row->update(['config_version' => $version]);
        $this->clearCart($site);
        $this->addCart($site, $options)->assertJsonPath('status', 200);
        $invoice = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $order = $invoice->order;
        $vpcName = $order->config_snapshot['vpc_name'] ?? null;
        $this->assertIsString($vpcName);
        $this->assertMatchesRegularExpression('/\AVPC-[a-f0-9]{16}\z/D', $vpcName);
        $this->assertNotSame((string) $network, $vpcName);
        $service = Service::query()->findOrFail($invoice->service_id);
        $supplier = app(PluginBindingResolver::class)->supplierForProduct($this->product);
        $this->assertNotNull($supplier);
        $order->refresh();
        $this->fakeProvision([
            'cloud.example.test/v1/user/check' => Http::sequence()->push(['id' => 0])->push(['id' => 72]),
            'cloud.example.test/v1/user' => Http::response(['status' => 'success']),
            'cloud.example.test/v1/clouds' => Http::sequence()->push(['id' => 89]),
        ], 89);
        $this->executePaidProvision($site, $invoice->id);
        $cloudPayload = Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/clouds')->first()[0]->data();
        $this->assertSame('72', (string) ($cloudPayload['client'] ?? ''));
        $this->assertSame($vpcName, $cloudPayload['vpc_name'] ?? null);
        $this->assertArrayNotHasKey('vpc', $cloudPayload);
        $this->assertSame('vpc', $cloudPayload['network_type'] ?? null);
    }

    public static function isolatedClientFailureScenarios(): array
    {
        return [
            'existing same-name client' => ['existing', '独立 VPC 客户已存在，请核对原订单，禁止复用', 0, 0],
            'profile id conflict' => ['mismatch', '无法确认独立 VPC 客户归属', 0, 1],
            'creation failed' => ['create_error', '无法确认独立 VPC 客户归属', 0, 1],
        ];
    }

    #[DataProvider('isolatedClientFailureScenarios')]
    public function test_isolated_client_conflicts_or_failures_never_buy_machine_or_persist_marker(
        string $scenario,
        string $message,
        int $userCheckId,
        int $userPosts,
    ): void {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        [$site, $invoice, $order, $service, $supplier] = $this->settledFixedNatVpc();
        $profile = match ($scenario) {
            'existing' => Http::response(['id' => 99]),
            'mismatch' => Http::response(['status' => 'success', 'id' => 72]),
            default => Http::response(['status' => 'error', 'msg' => 'fixture error']),
        };
        $checks = $scenario === 'existing'
            ? Http::sequence()->push(['id' => 99])
            : Http::sequence()->push(['id' => $userCheckId])->push(['id' => 71]);
        $this->fakeProvision([
            'cloud.example.test/v1/user/check' => $checks,
            'cloud.example.test/v1/user' => $profile,
            'cloud.example.test/v1/clouds' => Http::response(['id' => 88]),
        ]);
        try {
            app(MofangCloudAdapter::class)->provisionOrder($order, $supplier, $service->fresh());
            $this->fail('独立客户失败场景不应开通主机');
        } catch (BusinessException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
        $this->assertCount($userPosts, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/user'));
        $this->assertCount(0, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/clouds'));
        $state = $service->refresh()->provision_data;
        $this->assertArrayNotHasKey('local_upstream_client', $state);
        $this->assertArrayNotHasKey('upstream_provision_uncertain_at', $state);
    }

    public function test_isolated_client_retry_reuses_own_saved_client_and_unknown_machine_result_never_replays(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        [$site, $invoice, $order, $service, $supplier] = $this->settledFixedNatVpc();
        $checks = Http::sequence()->push(['id' => 0])->push(['id' => 71])->push(['id' => 71]);
        $this->fakeProvision([
            'cloud.example.test/v1/user/check' => $checks,
            'cloud.example.test/v1/user' => Http::response(['status' => 'success']),
            'cloud.example.test/v1/clouds' => Http::sequence()
                ->push(['status' => 'error', 'msg' => 'fixture explicit reject'])
                ->push(['id' => 88]),
        ]);
        try {
            app(MofangCloudAdapter::class)->provisionOrder($order, $supplier, $service->fresh());
            $this->fail('首次买机明确拒绝应失败');
        } catch (BusinessException) {
        }
        $state = $service->refresh()->provision_data;
        $this->assertSame(71, (int) ($state['local_upstream_client']['client_id'] ?? 0));
        $this->assertArrayNotHasKey('upstream_provision_uncertain_at', $state);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/user'));

        $result = app(MofangCloudAdapter::class)->provisionOrder($order, $supplier, $service->fresh());
        $this->assertSame(88, (int) ($result['upstream_host_id'] ?? 0));
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/user'));
        $this->assertCount(2, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/clouds'));
        $this->assertSame(71, (int) ($service->refresh()->provision_data['local_upstream_client']['client_id'] ?? 0));
    }

    public function test_unknown_machine_result_keeps_checkpoint_and_blocks_retry_without_duplicate_client(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        [$site2, $invoice2, $order2, $service2, $supplier2] = $this->settledFixedNatVpc();
        $this->fakeProvision([
            'cloud.example.test/v1/user/check' => Http::sequence()->push(['id' => 0])->push(['id' => 73]),
            'cloud.example.test/v1/user' => Http::response(['status' => 'success']),
            'cloud.example.test/v1/clouds' => static fn (): never => throw new ConnectionException('fixture timeout'),
        ]);
        try {
            app(MofangCloudAdapter::class)->provisionOrder($order2, $supplier2, $service2->fresh());
            $this->fail('未知买机结果应失败');
        } catch (BusinessException) {
        }
        $unknownState = $service2->refresh()->provision_data;
        $this->assertSame(73, (int) ($unknownState['local_upstream_client']['client_id'] ?? 0));
        $this->assertNotEmpty($unknownState['upstream_provision_uncertain_at'] ?? null);
        $before = Http::recorded()->count();
        try {
            app(MofangCloudAdapter::class)->provisionOrder($order2->fresh(), $supplier2, $service2->fresh());
            $this->fail('未知 checkpoint 应阻止重试');
        } catch (ProvisionRetryNotAllowedException) {
        }
        $this->assertCount($before, Http::recorded());
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/user'));
    }

    public function test_two_isolated_vpc_orders_for_same_user_use_different_stable_client_names(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $site = $this->purchaseFixture();
        $networkA = $this->createNetwork();
        $this->clearCart($site);
        $this->addCart($site, $this->networkOptions($networkA));
        $invoiceA = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $site2 = ['downstream_host_id' => 37, 'downstream_id' => 37, 'downstream_client_id' => 8, 'downstream_token' => bin2hex(random_bytes(16))] + $site;
        $networkB = $this->createNetwork();
        $this->clearCart($site2);
        $this->addCart($site2, $this->networkOptions($networkB));
        $invoiceB = Invoice::query()->findOrFail($this->settleCart($site2)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $this->assertNotSame($this->isolatedUsername($invoiceA, $invoiceA->order), $this->isolatedUsername($invoiceB, $invoiceB->order));
    }

    private function networkPath(): string
    {
        return self::BASE.'/local_proxy/product/'.$this->product->id.'/mf_cloud/vpc_network';
    }

    private function createNetwork(): int
    {
        return (int) $this->post($this->networkPath(), [
            'name' => 'VPC-AABBCCDD', 'data_center_id' => (string) $this->product->id, 'ips' => '',
        ], $this->login())->assertOk()->assertJsonPath('status', 200)->assertJsonMissingPath('data.identity')->json('data.id');
    }

    public function test_normal_network_with_fixed_nat_is_also_isolated_and_default_off_refuses_settlement_without_side_effects(): void
    {
        $site = $this->purchaseFixture();
        $options = $this->normalOptions();
        $this->clearCart($site);
        $this->addCart($site, $options)->assertJsonPath('status', 200);
        $this->settleCart($site)->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '当前主控未提供独立客户隔离，本地代理暂不开放 VPC/固定 NAT 新购开通');
        $this->assertSame(0, Invoice::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame(0, ZjmfUpstreamBinding::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame(0, Order::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame(2, (int) $this->product->fresh()->stock);
        Http::assertNothingSent();

        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $this->clearCart($site);
        $this->addCart($site, $options)->assertJsonPath('status', 200);
        $invoice = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $this->assertSame('normal', $invoice->config_snapshot['network_type']);
        $this->assertArrayNotHasKey('vpc_name', $invoice->order->fresh()->config_snapshot);
        $this->fakeProvision([
            'cloud.example.test/v1/user/check' => Http::sequence()->push(['id' => 0])->push(['id' => 79]),
            'cloud.example.test/v1/user' => Http::response(['status' => 'success']),
            'cloud.example.test/v1/clouds' => Http::response(['id' => 88]),
        ]);
        $this->executePaidProvision($site, $invoice->id);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/user'));
        $cloudPayload = Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/clouds')->first()[0]->data();
        $this->assertSame('79', (string) ($cloudPayload['client'] ?? ''));
        $this->assertSame('normal', $cloudPayload['network_type'] ?? null);
        $this->assertArrayNotHasKey('vpc_name', $cloudPayload);
        $this->assertArrayNotHasKey('vpc', $cloudPayload);
        $this->assertSame('10', (string) ($cloudPayload['nat_acl_limit'] ?? ''));
        $state = Service::query()->findOrFail($invoice->service_id)->provision_data;
        $this->assertSame(79, (int) ($state['local_upstream_client']['client_id'] ?? 0));
    }

    public function test_enabled_fixed_nat_isolation_and_classic_shared_path_are_distinguished(): void
    {
        $this->product->update(['config_options' => array_values(array_filter(
            $this->product->config_options,
            static fn (array $group): bool => ($group['field'] ?? '') !== 'nat_acl_limit',
        ))]);
        config(['services.zjmf_upstream.local_vpc_enabled' => false]);
        $site = $this->purchaseFixture();
        $options = $this->normalOptions();
        unset($options['nat_acl_limit_enable']);
        $this->clearCart($site);
        $this->addCart($site, $options);
        $invoice = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $this->fakeProvision([
            'cloud.example.test/v1/user/check' => Http::response(['id' => 12]),
            'cloud.example.test/v1/clouds' => Http::response(['id' => 89]),
        ], 89);
        $this->executePaidProvision($site, $invoice->id);
        $this->assertCount(0, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/user'));
        $classicPayload = Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://cloud.example.test/v1/clouds')->first()[0]->data();
        $this->assertSame('12', (string) ($classicPayload['client'] ?? ''));
        $this->assertSame('normal', $classicPayload['network_type'] ?? null);
        $classicState = Service::query()->findOrFail($invoice->service_id)->provision_data;
        $this->assertArrayNotHasKey('local_upstream_client', $classicState);
    }

    public function test_payment_after_settlement_is_rejected_when_either_switch_closed_and_paid_original_remains_readable(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $site = $this->purchaseFixture();
        $this->clearCart($site);
        $this->addCart($site, $this->normalOptions());
        $invoice = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake();
        config(['services.zjmf_upstream.local_vpc_enabled' => false]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->assertSame(0, (int) $invoice->refresh()->status);
        $this->assertSame(0, (int) $invoice->service->fresh()->status);
        $this->assertTrue((bool) ($invoice->service->fresh()->provision_data['zjmf_awaiting_payment'] ?? false));
        Http::assertNothingSent();
        // 绕过 pay 入口直接进入余额支付事务，checkPayment 也必须在入账前拒绝且整笔回滚。
        try {
            $binding = ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->sole();
            app(PaymentService::class)->payByBalance($invoice->fresh(), $this->buyer, [
                'local_purchase_identity' => $binding->payload['identity'],
            ]);
            $this->fail('VPC 开关关闭时余额入账必须被 checkPayment 拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('当前主控未提供独立客户隔离，本地代理暂不开放 VPC/固定 NAT 新购开通', $exception->getMessage());
        }
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->assertSame(0, (int) $invoice->refresh()->status);
        $this->assertSame(0, Payment::query()->where('invoice_id', $invoice->id)->count());
        Http::assertNothingSent();

        config(['services.zjmf_upstream.local_vpc_enabled' => true, 'services.zjmf_upstream.local_purchase_enabled' => false]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400);
        $this->assertSame('100.00', $this->buyer->fresh()->balance);
        $this->assertSame(0, (int) $invoice->refresh()->status);
        Http::assertNothingSent();

        config(['services.zjmf_upstream.local_vpc_enabled' => true, 'services.zjmf_upstream.local_purchase_enabled' => true]);
        $this->fakeProvision([
            'cloud.example.test/v1/user/check' => Http::sequence()->push(['id' => 0])->push(['id' => 82]),
            'cloud.example.test/v1/user' => Http::response(['status' => 'success']),
            'cloud.example.test/v1/clouds' => Http::response(['id' => 88]),
        ]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 200)->assertJsonPath('data.domainstatus', 'Active');
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
        $before = Http::recorded()->count();
        config(['services.zjmf_upstream.local_vpc_enabled' => false, 'services.zjmf_upstream.local_purchase_enabled' => false]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 200)
            ->assertJsonPath('data.domainstatus', 'Active')->assertJsonPath('data.hostid', [$invoice->service_id]);
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
        $this->assertCount($before, Http::recorded());
    }

    public function test_in_flight_provision_checks_both_switches_and_rejects_non_legacy_before_any_outbound(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        [$site, $invoice, $order, $service, $supplier] = $this->settledFixedNatVpc();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake();
        config(['services.zjmf_upstream.local_vpc_enabled' => false]);
        try {
            app(MofangCloudAdapter::class)->provisionOrder($order, $supplier, $service->fresh());
            $this->fail('vpc 开关关闭不得出资开通');
        } catch (BusinessException $exception) {
            $this->assertSame('本地代理 VPC/固定 NAT 开通未开启，已停止开通', $exception->getMessage());
        }
        config(['services.zjmf_upstream.local_vpc_enabled' => true, 'services.zjmf_upstream.local_purchase_enabled' => false]);
        try {
            app(MofangCloudAdapter::class)->provisionOrder($order, $supplier, $service->fresh());
            $this->fail('purchase 开关关闭不得出资开通');
        } catch (BusinessException $exception) {
            $this->assertSame('本地代理 VPC/固定 NAT 开通未开启，已停止开通', $exception->getMessage());
        }
        Http::assertNothingSent();
        $state = $service->refresh()->provision_data;
        $this->assertArrayNotHasKey('local_upstream_client', $state);
        $this->assertArrayNotHasKey('upstream_provision_uncertain_at', $state);

        config(['services.zjmf_upstream.local_purchase_enabled' => true, 'services.zjmf_upstream.local_vpc_enabled' => true]);
        $account = SupplierPluginBinding::query()->where('supplier_id', (int) $supplier->id)->firstOrFail();
        app(UpstreamBindingWriter::class)->syncSupplierBinding($account->supplier, [
            'base_url' => 'https://dcims.example.test', 'api_key' => bin2hex(random_bytes(16)),
            'provider_config' => ['api_mode' => 'dcims'],
        ]);
        app(PluginBindingResolver::class)->flushCaches();
        $dcimsSupplier = app(PluginBindingResolver::class)->supplierWithRuntimeCredentials($account->supplier->fresh());
        try {
            app(MofangCloudAdapter::class)->provisionOrder($order->fresh(), $dcimsSupplier, $service->fresh());
            $this->fail('DCIMS 隔离单必须在出站前拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('当前主控不支持本地代理独立客户隔离开通，已停止开通', $exception->getMessage());
        }
        Http::assertNothingSent();
        $state = $service->refresh()->provision_data;
        $this->assertArrayNotHasKey('local_upstream_client', $state);
        $this->assertArrayNotHasKey('upstream_provision_uncertain_at', $state);
    }

    private function networkOptions(int $id): array
    {
        return [
            'recommend_config_id' => 0, 'data_center_id' => $this->product->id, 'line_id' => $this->product->id,
            'network_type' => 'vpc', 'vpc' => ['id' => (string) $id], 'nat_acl_limit_enable' => '1',
            'data_disk' => [['size' => '50']],
        ];
    }

    private function normalOptions(): array
    {
        return [
            'recommend_config_id' => 0, 'data_center_id' => $this->product->id, 'line_id' => $this->product->id,
            'network_type' => 'normal', 'nat_acl_limit_enable' => '1', 'data_disk' => [],
        ];
    }

    private function settledFixedNatVpc(): array
    {
        $site = $this->purchaseFixture();
        $network = $this->createNetwork();
        $this->clearCart($site);
        $this->addCart($site, $this->networkOptions($network));
        $invoice = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $order = Order::query()->findOrFail($invoice->order_id);
        $service = Service::query()->findOrFail($invoice->service_id);
        $supplier = app(PluginBindingResolver::class)->supplierForProduct($this->product);
        $this->assertNotNull($supplier);

        return [$site, $invoice, $order, $service, $supplier];
    }

    private function fakeProvision(array $overrides = [], int $hostId = 88): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($overrides + [
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            'cloud.example.test/v1/image*' => Http::response(['data' => [
                ['id' => 7, 'name' => 'Debian 12', 'status' => 1],
                ['id' => 8, 'name' => 'Ubuntu 24.04', 'status' => 1],
            ]]),
            'cloud.example.test/v1/clouds/'.$hostId.'*' => Http::response([
                'id' => $hostId, 'status' => 'on', 'mainip' => '192.0.2.'.$hostId,
            ]),
            'cloud.example.test/*' => Http::response([]),
        ]);
    }

    private function executePaidProvision(array $site, int $invoiceId): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '300.00');
        $this->payInvoice($site, $invoiceId)->assertJsonPath('status', 200)
            ->assertJsonPath('data.domainstatus', 'Active');
    }

    private function isolatedUsername(Invoice $invoice, Order $order): string
    {
        return 'v'.substr(hash('sha256', (string) $invoice->idempotency_key.':'.(int) $order->id), 0, 16);
    }
}
