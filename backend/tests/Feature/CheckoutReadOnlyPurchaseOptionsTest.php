<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Services\Finance\CheckoutService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * CheckoutService 新增的只读购买选项与本地最低配置价方法。
 * 仅验证读接口，不改变普通下单/试用/多件逻辑。
 */
class CheckoutReadOnlyPurchaseOptionsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_purchase_options_and_minimum_config_amounts_are_read_only_projections(): void
    {
        $invoiceCount = Invoice::query()->count();
        $orderCount = Order::query()->count();
        $product = Product::query()->create([
            'name' => '购买选项测试',
            'product_type' => ProductType::CLOUD_SERVER,
            'pricing' => ['monthly' => '10.00', 'quarterly' => '25.00', 'annually' => '0.00', 'on_trial' => '0.00'],
            'setup_fee' => '1.00',
            'stock' => 5,
            'status' => 1,
            'config_options' => [
                ['field' => 'os', 'name' => '系统', 'option_type' => 5, 'required' => 1, 'sub' => [
                    ['id' => 11, 'option_name' => 'Ubuntu 24.04', 'value' => 'ubuntu', 'label' => 'Ubuntu', 'pricing' => ['monthly' => '5.00']],
                ]],
                ['field' => 'bw', 'name' => '带宽', 'option_type' => 10, 'required' => 1, 'sub' => [
                    ['id' => 21, 'option_name' => '10Mbps', 'value' => '10', 'pricing' => ['monthly' => '2.00', 'quarterly' => '5.00']],
                    ['id' => 22, 'option_name' => '20Mbps', 'value' => '20', 'pricing' => ['monthly' => '3.00', 'quarterly' => '7.50']],
                ]],
                ['field' => 'data_disk_size', 'name' => '数据盘', 'option_type' => 19, 'required' => 0,
                    'qty_minimum' => 0, 'qty_maximum' => 100, 'qty_step' => 10, 'unit' => 'G', 'sub' => [
                        ['qty_minimum' => 0, 'qty_maximum' => 100, 'pricing' => ['monthly' => '0.10']],
                    ]],
                ['field' => 'hidden_item', 'name' => '隐藏项', 'option_type' => 2, 'hidden' => 1, 'sub' => [
                    ['id' => 31, 'option_name' => '不可见'],
                ]],
            ],
        ]);

        $options = app(CheckoutService::class)->purchaseOptions($product);
        $this->assertSame((int) $product->id, $options['product_id']);
        $this->assertSame(['monthly', 'quarterly'], array_column($options['billing_cycles'], 'code'));
        $configOptions = array_column($options['config_options'], null, 'key');
        $this->assertArrayHasKey('os', $configOptions);
        $this->assertSame('select', $configOptions['os']['type']);
        $this->assertSame([['value' => 'ubuntu', 'label' => 'Ubuntu']], $configOptions['os']['choices']);
        $this->assertArrayHasKey('bw', $configOptions);
        $this->assertSame('select', $configOptions['bw']['type']);
        $this->assertSame('range', $configOptions['data_disk_size']['type']);
        $this->assertSame(0, $configOptions['data_disk_size']['min']);
        $this->assertSame(100, $configOptions['data_disk_size']['max']);
        $this->assertSame(10, $configOptions['data_disk_size']['step']);
        $this->assertArrayNotHasKey('hidden_item', $configOptions);

        $cycles = [1 => 'monthly', 3 => 'quarterly'];
        $minimums = app(CheckoutService::class)->minimumLocalConfigAmounts($product, $cycles, ['data_disk_size', 'data_disk']);
        $this->assertSame(2.0, $minimums['monthly']);
        $this->assertSame(5.0, $minimums['quarterly']);

        // 只读投影不创建订单/账单。
        $this->assertSame($invoiceCount, Invoice::query()->count());
        $this->assertSame($orderCount, Order::query()->count());
    }

    public function test_resolve_renew_base_amount_prefers_explicit_and_keeps_legacy_snapshot_behavior(): void
    {
        // 明确写入 renew_base_amount（V10 不含初装费）时优先采用，不再回退 total_amount。
        $this->assertSame(30.0, Service::resolveRenewBaseAmount(28.0, 0.0, [
            'total_amount' => '35.00',
            'unit_total_amount' => '35.00',
            'base_amount' => '30.00',
            'renew_base_amount' => '30.00',
        ]));
        // 旧普通订单/旧快照没有 renew_base_amount：原优先级 total_amount 不变。
        $this->assertSame(35.0, Service::resolveRenewBaseAmount(28.0, 0.0, [
            'total_amount' => '35.00',
            'unit_total_amount' => '35.00',
            'base_amount' => '30.00',
        ]));
        $this->assertSame(30.0, Service::resolveRenewBaseAmount(24.0, 0.0, [
            'base_amount' => '30.00',
        ]));
        // 续费快照的 original_renew_amount 仍最高优先于新购快照里的 renew_base_amount。
        $this->assertSame(80.0, Service::resolveRenewBaseAmount(50.0, 0.0, [
            'renew_base_amount' => '70.00',
            'total_amount' => '100.00',
        ], ['original_renew_amount' => '80.00']));
        // 无定价快照的老数据仍按实付 + 券抵扣兜底。
        $this->assertSame(28.0, Service::resolveRenewBaseAmount(28.0, 0.0, []));
    }
}
