<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ProductCatalog;

use App\Models\Product;
use App\Services\ProductCatalog\ProductStartingPriceResolver;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 弹性商品（基础月价为 0、由配置项组合定价）的起价口径。
 *
 * 线上现象：上游虚拟主机商品 product_price=0，`pricing` 全 0，
 * 首页/列表/控制台一律显示 ¥0.00，看起来像免费品。
 */
class ProductStartingPriceResolverTest extends TestCase
{
    private function product(array $attributes): Product
    {
        $product = new Product;
        foreach ($attributes as $key => $value) {
            $product->setAttribute($key, $value);
        }

        return $product;
    }

    #[Test]
    public function uses_first_positive_cycle_price_and_ignores_config_options(): void
    {
        $product = $this->product([
            'pricing' => ['monthly' => '0.00', 'quarterly' => '27.00', 'annually' => '99.00'],
            // 有正价时配置项不参与，否则会把普通商品的价格算高
            'config_options' => [
                ['name' => '数据盘', 'hidden' => 0, 'sub' => [['option_name' => '100G', 'pricings' => [['monthly' => '5.00']]]]],
            ],
        ]);

        $result = app(ProductStartingPriceResolver::class)->resolve($product);

        $this->assertSame('quarterly', $result['cycle']);
        $this->assertSame('27.00', $result['amount']);
        $this->assertSame('pricing', $result['source']);
    }

    #[Test]
    public function falls_back_to_minimum_configuration_price_when_base_price_is_zero(): void
    {
        // 弹性主机：基础月价 0，空间/流量/带宽各有档次，最低配置 = 各组最低价之和
        $product = $this->product([
            'pricing' => ['monthly' => '0.00', 'quarterly' => '0.00'],
            'config_options' => [
                [
                    'name' => 'WEB空间',
                    'hidden' => 0,
                    'sub' => [
                        ['option_name' => '500M', 'pricings' => [['monthly' => '1.00']]],
                        ['option_name' => '10G', 'pricings' => [['monthly' => '9.00']]],
                    ],
                ],
                [
                    'name' => '数据库空间',
                    'hidden' => 0,
                    'sub' => [
                        ['option_name' => '50M', 'pricings' => [['monthly' => '0.50']]],
                        ['option_name' => '1G', 'pricings' => [['monthly' => '5.00']]],
                    ],
                ],
                // 隐藏分组顾客选不到，不该抬高起价
                [
                    'name' => '内部加购',
                    'hidden' => 1,
                    'sub' => [['option_name' => 'X', 'pricings' => [['monthly' => '99.00']]]],
                ],
            ],
        ]);

        $result = app(ProductStartingPriceResolver::class)->resolve($product);

        $this->assertSame('monthly', $result['cycle']);
        $this->assertSame('1.50', $result['amount']);
        $this->assertSame('config_options', $result['source']);
    }

    #[Test]
    public function supports_direct_monthly_field_on_sub_option(): void
    {
        $product = $this->product([
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [
                ['name' => '带宽', 'hidden' => 0, 'sub' => [['option_name' => '30M', 'monthly' => '2.50']]],
            ],
        ]);

        $result = app(ProductStartingPriceResolver::class)->resolve($product);

        $this->assertSame('2.50', $result['amount']);
        $this->assertSame('config_options', $result['source']);
    }

    #[Test]
    public function multiplies_quantity_based_options_by_their_minimum_quantity(): void
    {
        // 线上真实结构（ZX 香港CN2虚拟主机-弹性）：
        // 区域只有一个固定项 0 元；WEB空间 500M=0.50；数据库 50M=0.50；
        // 每月流量是**按量**配置项：qty_minimum=10（G），单价 0.10/G/月。
        // 正确起价 = 0 + 0.50 + 0.50 + (0.10 × 10) = 2.00。
        // 曾经漏乘数量，算出 1.10，比真实最低配置价少 0.90。
        $product = $this->product([
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [
                [
                    'name' => '区域',
                    'hidden' => 0,
                    'qty_minimum' => 0,
                    'sub' => [['option_name' => '香港数据中心', 'pricings' => [['monthly' => '0.00']]]],
                ],
                [
                    'name' => 'WEB空间',
                    'hidden' => 0,
                    'qty_minimum' => 0,
                    'sub' => [
                        ['option_name' => '500M', 'pricings' => [['monthly' => '0.50']]],
                        ['option_name' => '10G', 'pricings' => [['monthly' => '9.00']]],
                    ],
                ],
                [
                    'name' => '数据库空间',
                    'hidden' => 0,
                    'qty_minimum' => 0,
                    'sub' => [
                        ['option_name' => '50M', 'pricings' => [['monthly' => '0.50']]],
                        ['option_name' => '1G', 'pricings' => [['monthly' => '5.00']]],
                    ],
                ],
                [
                    'name' => '每月流量',
                    'hidden' => 0,
                    'qty_minimum' => 10,
                    'qty_maximum' => 500,
                    'sub' => [['option_name' => '流量', 'pricings' => [['monthly' => '0.10']]]],
                ],
            ],
        ]);

        $result = app(ProductStartingPriceResolver::class)->resolve($product);

        $this->assertSame('monthly', $result['cycle']);
        $this->assertSame('2.00', $result['amount']);
        $this->assertSame('config_options', $result['source']);
    }

    #[Test]
    public function quantity_option_without_minimum_is_charged_as_unit_price(): void
    {
        // qty_minimum 缺失或为 0 = 普通单选组，不该乘任何数量
        $product = $this->product([
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [
                ['name' => '带宽', 'hidden' => 0, 'sub' => [['option_name' => '30M', 'pricings' => [['monthly' => '2.50']]]]],
            ],
        ]);

        $this->assertSame('2.50', app(ProductStartingPriceResolver::class)->resolve($product)['amount']);
    }

    #[Test]
    public function stays_zero_when_neither_price_nor_priced_options_exist(): void
    {
        $product = $this->product([
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [
                ['name' => 'WEB空间', 'hidden' => 0, 'sub' => [['option_name' => '500M', 'pricings' => [['monthly' => '0.00']]]]],
            ],
        ]);

        $result = app(ProductStartingPriceResolver::class)->resolve($product);

        $this->assertSame('0.00', $result['amount']);
        $this->assertSame('none', $result['source']);
    }
}
