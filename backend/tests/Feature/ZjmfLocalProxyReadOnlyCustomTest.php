<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Models\AgentGroup;
use App\Models\Payment;
use Illuminate\Support\Facades\Http;

/** 自定义数据盘、同价双网络与固定 NAT 展示的只读导出测试（不创建 VPC 或订单）。 */
final class ZjmfLocalProxyReadOnlyCustomTest extends ZjmfLocalProxyTestCase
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

    public function test_custom_snapshot_exports_disk_range_and_discounted_unit_prices(): void
    {
        $id = $this->product->id;
        $params = $this->getJson($this->path, $this->login())->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.other_params.config.only_sale_recommend_config', 0)
            ->assertJsonPath('data.other_params.config.support_normal_network', 1)
            ->assertJsonPath('data.other_params.config.support_vpc_network', 1)
            ->assertJsonPath('data.other_params.config.nat_acl_limit', 10)
            ->assertJsonPath('data.other_params.config.nat_acl_limit_enable', 1)
            ->assertJsonPath('data.other_params.config.default_nat_acl', 1)
            ->assertJsonPath('data.other_params.config.memory_unit', 'GB')
            ->assertJsonPath('data.other_params.recommend_config', [])
            ->assertJsonCount(1, 'data.other_params.data_center')
            ->assertJsonPath('data.other_params.data_center.0.id', $id)
            ->assertJsonCount(1, 'data.other_params.line')
            ->assertJsonPath('data.other_params.line.0.id', $id)
            ->assertJsonPath('data.other_params.line.0.data_center_id', $id)
            ->json('data.other_params');

        $disks = array_values(array_filter($params['option'], static fn (array $row): bool => $row['rel_type'] === 7));
        $this->assertCount(1, $disks);
        $disk = $disks[0];
        $this->assertSame([
            'type' => 'step', 'value' => 0, 'min_value' => 0, 'max_value' => 1000, 'step' => 1, 'rel_id' => 0,
        ], array_intersect_key($disk, array_flip(['type', 'value', 'min_value', 'max_value', 'step', 'rel_id'])));
        $prices = [];
        foreach ($params['price'] as $row) {
            $this->assertSame(0, $row['rel_type']);
            $prices[$row['rel_id']][$row['duration_id']] = $row['price'];
        }
        $this->assertCount(4, $params['price']);
        $this->assertSame([1 => '28.00', 3 => '75.60'], $prices[0]);
        $this->assertSame([1 => '0.08', 3 => '0.00'], $prices[$disk['id']]);
        Http::assertNothingSent();
    }

    public function test_resync_refreshes_stock_without_changing_the_snapshot_and_applies_each_discount_once(): void
    {
        $auth = $this->login();
        $group = AgentGroup::findOrFail($this->buyer->agent_group_id);
        $read = function (int $stock, string $monthly, string $unit) use ($auth): array {
            $detail = $this->getJson($this->path, $auth)->assertJsonPath('status', 200)
                ->assertJsonPath('data.product.hidden', 1)->assertJsonPath('data.product.qty', $stock)
                ->assertJsonPath('data.product_pricings.0.monthly', $monthly)
                ->assertJsonPath('data.other_params.duration.0.price', $monthly)->json('data');
            $payload = $detail['other_params'];
            $disk = collect($payload['option'])->sole('rel_type', 7);
            $prices = collect($payload['price'])->where('rel_id', $disk['id'])->pluck('price', 'duration_id');
            $this->assertSame($unit, $prices[1]);
            $this->assertSame('0.00', $prices[3]);
            $this->getJson(self::LIST, $auth)
                ->assertJsonPath('data.products.0.products.0.hidden', 1)
                ->assertJsonPath('data.products.0.products.0.qty', $stock)
                ->assertJsonPath('data.products.0.products.0.config_version', $detail['config_version'])
                ->assertJsonPath('data.products.0.products.0.config_hash', $detail['config_hash']);
            $cost = $this->getJson(self::BASE.'/cart/get_product_config?pid='.$this->product->id, $auth)
                ->assertJsonPath('data.products.hidden', 1)->assertJsonPath('data.products.qty', $stock)
                ->json('data.product_pricings.0.monthly');
            $this->assertSame((float) $monthly, (float) $cost);

            return $detail;
        };

        $initial = $read(2, '28.00', '0.08');
        $this->product->update(['stock' => 0]);
        $soldOut = $read(0, '28.00', '0.08');
        $this->assertSame($initial['config_version'], $soldOut['config_version']);
        $this->assertSame($initial['config_hash'], $soldOut['config_hash']);

        $group->update(['default_discount_rate' => '90.00']);
        $this->app->forgetScopedInstances();
        $repriced = $read(0, '31.50', '0.09');
        $this->assertSame($initial['product_uid'], $repriced['product_uid']);
        $this->assertNotSame($initial['config_version'], $repriced['config_version']);
        $this->assertNotSame($initial['config_hash'], $repriced['config_hash']);
        $this->assertSame($repriced, $read(0, '31.50', '0.09'));

        $group->update(['default_discount_rate' => '80.00']);
        $this->app->forgetScopedInstances();
        $this->product->update(['stock' => 2]);
        $this->assertSame($initial, $read(2, '28.00', '0.08'));
        Http::assertNothingSent();
    }

    public function test_vpc_search_is_authorized_and_exposes_no_existing_networks(): void
    {
        $id = $this->product->id;
        $path = self::BASE.'/local_proxy/product/'.$id.'/mf_cloud/vpc_network/search';
        $url = $path.'?data_center_id='.$id;
        $this->getJson($url)->assertJsonPath('status', 405);

        $auth = $this->login();
        $this->getJson($url, $auth)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('status', 200)->assertJsonPath('data', ['list' => [], 'count' => 0]);
        foreach (['', '?data_center_id='.($id + 1), '?data_center_id='.$id.'x'] as $query) {
            $this->getJson($path.$query, $auth)->assertOk()
                ->assertExactJson(['status' => 400, 'msg' => '商品不可用']);
        }

        config(['services.zjmf_upstream.local_products' => json_encode([$this->buyer->id => [$id + 1]])]);
        $this->getJson($url, $auth)->assertOk()->assertExactJson(['status' => 400, 'msg' => '商品不可用']);
        Http::assertNothingSent();
    }

    public function test_custom_normal_network_charges_discounted_disk_price_and_vpc_writes_stay_rejected(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $site = $this->purchaseFixture();
        $options = [
            'recommend_config_id' => 0, 'data_center_id' => $this->product->id, 'line_id' => $this->product->id,
            'nat_acl_limit' => 10, 'network_type' => 'normal', 'duration_id' => 1, 'data_disk' => [['size' => 50]],
        ];
        $this->clearCart($site)->assertJsonPath('status', 200);
        foreach ([
            ['network_type' => 'vpc', 'vpc' => ['id' => 0, 'ips' => ['192.0.2.10']]],
            ['network_type' => 'normal', 'vpc' => ['id' => 1]],
            ['data_disk' => [['size' => 1001]]],
            ['data_disk' => [['size' => 1], ['size' => 2]]],
            ['nat_acl_limit' => 11],
        ] as $invalid) {
            $this->addCart($site, $invalid + $options)->assertJsonPath('status', 400);
        }
        $this->settleCart($site)->assertJsonPath('status', 400)->assertJsonMissingPath('data.invoiceid');
        Http::assertNothingSent();

        $invoice = $this->createInvoice($site, $options);
        $this->assertSame('32.00', (string) $invoice->amount);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status);
        $this->assertSame('normal', $invoice->config_snapshot['network_type']);
        $this->assertSame(50, (int) $invoice->config_snapshot['data_disk_size']);
        $this->assertSame(10, (int) $invoice->config_snapshot['nat_acl_limit']);
        $provision = $invoice->order->config_snapshot;
        $this->assertSame(30, (int) $provision['disk']);
        $this->assertArrayNotHasKey('vpc', $provision);
        $this->assertArrayNotHasKey('vpc_name', $provision);
        $this->assertFalse(Payment::where('invoice_id', $invoice->id)->exists());
        Http::assertNothingSent();
    }
}
