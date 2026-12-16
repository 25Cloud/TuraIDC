<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 商品级推介佣金率（对齐魔方商品编辑的「推介佣金」）。
 *
 * 语义：商品配了 > 0 的费率就覆盖会员等级/全局费率；未配置（null/0）
 * 跟随等级。这里只锁数据层与归一（完整结算链路涉及推荐关系、账本、
 * 冻结余额，已由既有 Referral 测试覆盖结算主流程）。
 */
class ProductReferralRateTest extends TestCase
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

    public function test_product_rate_null_when_unset(): void
    {
        $product = $this->makeProduct(null);

        $this->assertNull($product->referralRewardRate());
    }

    public function test_product_rate_zero_is_treated_as_unset(): void
    {
        $product = $this->makeProduct('0.00');

        $this->assertNull($product->referralRewardRate());
    }

    public function test_product_rate_returns_configured_percentage(): void
    {
        $product = $this->makeProduct('12.50');

        $this->assertSame(12.5, $product->referralRewardRate());
    }

    private function makeProduct(?string $rate): Product
    {
        $product = Product::query()->create([
            'name' => 'referral-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
            'referral_reward_rate' => $rate,
        ]);
        $this->productIds[] = (int) $product->id;

        return $product->fresh();
    }
}
