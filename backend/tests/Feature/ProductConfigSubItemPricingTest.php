<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Finance\CheckoutService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 配置项子项初装费与系数（对齐魔方子项 setup_fee / coefficient）。
 *
 * 语义：
 *   - coefficient（默认 1）作用于子项周期价（单选子项与范围型档位步价）；
 *   - sub.setup_fee 是该子项被选中时的一次性初装费，汇总进设置费，
 *     不参与折扣基数、不乘系数。
 */
class ProductConfigSubItemPricingTest extends TestCase
{
    /** @var list<int> */
    private array $productIds = [];

    protected function tearDown(): void
    {
        if ($this->productIds !== []) {
            DB::table('products')->whereIn('id', $this->productIds)->delete();
        }

        parent::tearDown();
    }

    public function test_sub_item_coefficient_scales_price_and_setup_fee_joins_setup_total(): void
    {
        $product = Product::query()->create([
            'name' => 'subitem-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '5.00',
            'config_options' => [[
                'id' => 1,
                'field' => 'bandwidth',
                'form_key' => 'bandwidth',
                'name' => '带宽',
                'option_name' => '带宽',
                'option_type' => 1,
                'option_mode' => 'select',
                'required' => 1,
                'hidden' => 0,
                'sub' => [[
                    'id' => 'bw_10m',
                    'option_name' => '10M',
                    'option_name_first' => '10M',
                    'pricing' => ['monthly' => '20.00'],
                    // 系数 1.5 → 周期价 20 × 1.5 = 30；初装费 7 元不乘系数
                    'coefficient' => '1.5',
                    'setup_fee' => '7.00',
                    'hidden' => 0,
                ]],
            ]],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $quote = app(CheckoutService::class)->quote($product, 'monthly', ['bandwidth' => '10M'], 1);

        // 配置项金额 = 20 × 1.5 = 30.00
        $this->assertSame('30.00', $quote['config_amount']);
        // 设置费 = 商品周期初装费 5.00 + 子项初装费 7.00 = 12.00
        $this->assertSame('12.00', $quote['unit_setup_fee']);
        // 合计 = 10 + 30 + 12 = 52.00
        $this->assertSame('52.00', $quote['total_amount']);
    }

    public function test_missing_coefficient_defaults_to_one(): void
    {
        $product = Product::query()->create([
            'name' => 'subitem-nocoeff-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'config_options' => [[
                'id' => 1,
                'field' => 'bandwidth',
                'form_key' => 'bandwidth',
                'name' => '带宽',
                'option_name' => '带宽',
                'option_type' => 1,
                'option_mode' => 'select',
                'required' => 1,
                'hidden' => 0,
                'sub' => [[
                    'id' => 'bw_20m',
                    'option_name' => '20M',
                    'option_name_first' => '20M',
                    'pricing' => ['monthly' => '20.00'],
                    'hidden' => 0,
                ]],
            ]],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $quote = app(CheckoutService::class)->quote($product, 'monthly', ['bandwidth' => '20M'], 2);

        // 无系数 → 20.00；数量 2 缩放 40.00
        $this->assertSame('40.00', $quote['config_amount']);
        $this->assertSame('0.00', $quote['unit_setup_fee']);
    }
}
