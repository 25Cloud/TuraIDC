<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Services\ZjmfUpstream\LocalProxyQuoteService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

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

    private function networkOptions(int $id): array
    {
        return [
            'recommend_config_id' => 0, 'data_center_id' => $this->product->id, 'line_id' => $this->product->id,
            'network_type' => 'vpc', 'vpc' => ['id' => (string) $id], 'nat_acl_limit_enable' => '1',
            'data_disk' => [['size' => '50']],
        ];
    }
}
