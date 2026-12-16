<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Services\Finance\CheckoutService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 配置项联动（对齐魔方商品编辑的「配置项联动」）。
 *
 * depends_on = {field, values[]}：仅当依赖项取值落在 values 内时该配置项可选。
 * 不满足时下单/报价直接拒绝（不静默丢弃，避免账单口径错误）。
 */
class ProductConfigLinkageTest extends TestCase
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

    public function test_linkage_rejects_unmet_dependency(): void
    {
        $product = $this->makeLinkageProduct();

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('配置项「宝塔面板」仅在「操作系统」为 linux / ubuntu 时可选');

        app(CheckoutService::class)->quote($product, 'monthly', [
            'os' => 'windows',
            'panel' => 'bt',
        ], 1);
    }

    public function test_linkage_allows_met_dependency(): void
    {
        $product = $this->makeLinkageProduct();

        $quote = app(CheckoutService::class)->quote($product, 'monthly', [
            'os' => 'linux',
            'panel' => 'bt',
        ], 1);

        // 面板 +15.00 计入配置项金额
        $this->assertSame('15.00', $quote['config_amount']);
        $this->assertSame('24.90', $quote['total_amount']);
    }

    public function test_linkage_rejects_option_when_dependency_missing(): void
    {
        $product = $this->makeLinkageProduct();

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('配置项「宝塔面板」需要先选择「操作系统」');

        app(CheckoutService::class)->quote($product, 'monthly', [
            'panel' => 'bt',
        ], 1);
    }

    private function makeLinkageProduct(): Product
    {
        $product = Product::query()->create([
            'name' => 'linkage-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '0.00',
            'config_options' => [
                [
                    'id' => 1,
                    'field' => 'os',
                    'form_key' => 'os',
                    'name' => '操作系统',
                    'option_name' => '操作系统',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'required' => 1,
                    'hidden' => 0,
                    'sub' => [
                        ['id' => 'linux', 'option_name' => 'Linux', 'option_name_first' => 'linux', 'pricing' => ['monthly' => '0.00'], 'hidden' => 0],
                        ['id' => 'windows', 'option_name' => 'Windows', 'option_name_first' => 'windows', 'pricing' => ['monthly' => '0.00'], 'hidden' => 0],
                    ],
                ],
                [
                    'id' => 2,
                    'field' => 'panel',
                    'form_key' => 'panel',
                    'name' => '宝塔面板',
                    'option_name' => '宝塔面板',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'required' => 0,
                    'hidden' => 0,
                    // 仅 Linux/Ubuntu 可选
                    'depends_on' => ['field' => 'os', 'values' => ['linux', 'ubuntu']],
                    'sub' => [
                        ['id' => 'bt', 'option_name' => '宝塔', 'option_name_first' => 'bt', 'pricing' => ['monthly' => '15.00'], 'hidden' => 0],
                    ],
                ],
            ],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        return $product;
    }
}
