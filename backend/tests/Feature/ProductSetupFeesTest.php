<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Finance\CheckoutService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 每周期独立初装费（对齐魔方定价表「每周期两个数：初装费 + 价格」）：
 * setup_fees[cycle] 优先，未配置周期回落全局 setup_fee 列。
 */
class ProductSetupFeesTest extends TestCase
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

    public function test_per_cycle_setup_fee_overrides_global_and_falls_back(): void
    {
        $product = Product::query()->create([
            'name' => 'setup-fees-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '10.00',
            'setup_fees' => ['monthly' => '5.00', 'annually' => '99.00'],
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        // monthly 有独立值 → 5.00；annually 有独立值 → 99.00；
        // quarterly 未配置 → 回落全局 10.00
        $this->assertSame(5.0, $product->getSetupFeeByBillingCycle('monthly'));
        $this->assertSame(99.0, $product->getSetupFeeByBillingCycle('annually'));
        $this->assertSame(10.0, $product->getSetupFeeByBillingCycle('quarterly'));
    }

    public function test_quote_uses_per_cycle_setup_fee(): void
    {
        $product = Product::query()->create([
            'name' => 'setup-fees-quote-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '10.00',
            'setup_fees' => ['monthly' => '5.00'],
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'monthly', [], 1);

        // 月付初装费走独立值 5.00（而非全局 10.00），合计 9.90 + 5.00
        $this->assertSame('5.00', $quote['unit_setup_fee']);
        $this->assertSame('14.90', $quote['total_amount']);
    }
}
