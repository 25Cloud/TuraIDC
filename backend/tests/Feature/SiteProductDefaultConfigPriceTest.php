<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Services\ProductCatalog\ProductDefaultConfigPriceResolver;
use App\Services\ProductCatalog\ProductSiteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * 官网展示价含默认配置加价（产品 2578「盐湖城 1H1G 2000Mbps」类）。
 *
 * 背景：购买页默认选中「CPU 型号：AMD EPYC」(+¥3.00)，quote 返回
 * base 9.90 + config 3.00 = 12.90；但列表/卡片/SKU 表/详情周期按钮只展示
 * product.pricing 基础价 9.90。修复后展示字段 pricing_entries / primary_price
 * 与按默认配置的报价口径一致；quote 的 base_amount 仍为基础价。
 */
class SiteProductDefaultConfigPriceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_product_2578_like_default_config_is_included_in_display_price_but_not_quote_base(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $thirdGroup = $this->createCatalog($suffix);
        $product = $this->createProduct($thirdGroup, '盐湖城 1H1G 2000Mbps '.$suffix, [
            'pricing' => [
                'monthly' => '9.90',
                'quarterly' => '29.70',
                'semiannually' => '59.40',
                'annually' => '118.80',
            ],
            'config_options' => $this->product2578ConfigOptions(),
        ]);

        $resolver = app(ProductDefaultConfigPriceResolver::class);

        // 默认配置必须与页面实际发出的 payload 一致：可见子项的第一个、数值项取最小值、
        // 同 field=cpu 的三个配置项按 form_key 各占一个键、hidden 子项不参与。
        $defaultConfig = $resolver->defaultConfig($product);
        $expectedConfig = [
            'area' => 'US^美国·盐湖城',
            'os' => '512127',
            'cpu#279789' => '1核 vCPU',
            'memory' => '1024',
            'systemdisk' => 15,
            'flow_limit_tb' => 2,
            'ipv4num' => '1',
            'ipv6num' => '1',
            'nodeid' => '23',
            'cpu#279792' => '2000Mbps',
            'cpu#280238' => '每月按开通日重置',
        ];
        ksort($defaultConfig);
        ksort($expectedConfig);
        $this->assertSame($expectedConfig, $defaultConfig);

        // 默认配置在每个可续费周期上的加价（子项自带季度/半年/年付价，本地口径与 quote 一致）。
        $this->assertSame([
            'monthly' => ['amount' => 3.00, 'setup_fee' => 0.0],
            'quarterly' => ['amount' => 8.55, 'setup_fee' => 0.0],
            'semiannually' => ['amount' => 18.00, 'setup_fee' => 0.0],
            'annually' => ['amount' => 30.00, 'setup_fee' => 0.0],
        ], $resolver->resolve($product));

        // quote：基础价不动，配置加价照常单列，合计 = 9.90 + 3.00 = 12.90。
        $expectedQuotes = [
            'monthly' => ['base' => '9.90', 'config' => '3.00', 'total' => '12.90'],
            'quarterly' => ['base' => '29.70', 'config' => '8.55', 'total' => '38.25'],
            'semiannually' => ['base' => '59.40', 'config' => '18.00', 'total' => '77.40'],
            'annually' => ['base' => '118.80', 'config' => '30.00', 'total' => '148.80'],
        ];
        foreach ($expectedQuotes as $cycle => $expected) {
            $this->postJson('/api/v2/site/products/'.$product->id.'/quote', [
                'billing_cycle' => $cycle,
                'quantity' => 1,
                'config' => $defaultConfig,
            ])
                ->assertOk()
                ->assertJsonPath('data.base_amount', $expected['base'])
                ->assertJsonPath('data.config_amount', $expected['config'])
                ->assertJsonPath('data.total_amount', $expected['total']);
        }

        // 详情：pricing 仍下发基础价；pricing_entries / primary_price 是含默认配置的展示价。
        $detail = $this->getJson('/api/v2/site/products/'.$product->id)->assertOk()->json('data.product');
        $this->assertSame('9.90', $detail['pricing']['monthly'] ?? null);
        $this->assertSame('monthly', $detail['primary_cycle'] ?? null);
        $this->assertSame('12.90', $detail['primary_price'] ?? null);

        $detailEntries = collect((array) ($detail['pricing_entries'] ?? []))->keyBy('cycle');
        $expectedTotals = [
            'monthly' => ['12.90', '12.90'],
            'quarterly' => ['38.25', '38.25'],
            'semiannually' => ['77.40', '77.40'],
            'annually' => ['148.80', '148.80'],
        ];
        foreach ($expectedTotals as $cycle => [$amount, $total]) {
            $this->assertSame($amount, $detailEntries[$cycle]['amount'] ?? null, $cycle.' 展示价');
            $this->assertSame($total, $detailEntries[$cycle]['total_amount'] ?? null, $cycle.' 合计展示价');
        }

        // 列表摘要（SiteProductSummaryResource）：primary_price 同样含默认配置。
        $listResponse = $this->getJson('/api/v2/site/products?'.http_build_query([
            'effective_product_group_id' => $thirdGroup->id,
            'page' => 1,
            'page_size' => 20,
        ]))->assertOk();
        $summary = collect((array) $listResponse->json('data.list'))->firstWhere('id', $product->id);
        $this->assertIsArray($summary);
        $this->assertSame('12.90', $summary['primary_price'] ?? null);
        $this->assertSame('monthly', $summary['primary_cycle'] ?? null);

        // 商品卡（SiteProductCardResource）：SKU 表/卡片价格来源。
        $cardResponse = $this->getJson('/api/v2/site/product-groups/'.$thirdGroup->id.'/products?'.http_build_query([
            'level' => 3,
            'page' => 1,
            'page_size' => 20,
        ]))->assertOk();
        $card = collect((array) $cardResponse->json('data.list'))->firstWhere('id', $product->id);
        $this->assertIsArray($card);
        $this->assertSame('12.90', $card['primary_price'] ?? null);
        $this->assertSame('9.90', $card['pricing']['monthly'] ?? null);
        $cardEntries = collect((array) ($card['pricing_entries'] ?? []))->keyBy('cycle');
        $this->assertSame('12.90', $cardEntries['monthly']['amount'] ?? null);
        $this->assertSame('148.80', $cardEntries['annually']['amount'] ?? null);

        // SEO / 首页预览走 ProductSiteService 的数组载荷：口径必须与资源层一致。
        $siteService = app(ProductSiteService::class);
        $groupPayload = $siteService->siteProductsByGroupIds([$thirdGroup->id]);
        $siteCard = collect((array) ($groupPayload[0]['products'] ?? []))->firstWhere('id', $product->id);
        $this->assertIsArray($siteCard);
        $this->assertSame('12.90', $siteCard['primary_price'] ?? null);
        $siteEntries = collect((array) ($siteCard['pricing_entries'] ?? []))->keyBy('cycle');
        $this->assertSame('12.90', $siteEntries['monthly']['amount'] ?? null);

        $siteDetail = $siteService->siteProductDetail((int) $product->id);
        $this->assertIsArray($siteDetail);
        $this->assertSame('12.90', $siteDetail['primary_price'] ?? null);
        $siteDetailEntries = collect((array) ($siteDetail['pricing_entries'] ?? []))->keyBy('cycle');
        $this->assertSame('38.25', $siteDetailEntries['quarterly']['amount'] ?? null);
    }

    public function test_default_config_skips_hidden_subs_uses_numeric_minimum_and_keeps_same_field_options_apart(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $thirdGroup = $this->createCatalog($suffix);
        $product = $this->createProduct($thirdGroup, '隐藏子项与数值默认 '.$suffix, [
            'pricing' => ['monthly' => '10.00', 'quarterly' => '30.00'],
            'config_options' => [
                [
                    'id' => 9001,
                    'field' => 'model',
                    'name' => '处理器型号',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'hidden' => 0,
                    'sort_order' => 1,
                    'sub' => [
                        // 排在第一个但隐藏：前端过滤 hidden sub，默认应选下一个可见项。
                        [
                            'id' => '90011',
                            'option_name' => '隐藏高价型号',
                            'option_name_first' => 'hidden-high',
                            'hidden' => 1,
                            'pricing' => ['monthly' => '50.00'],
                        ],
                        [
                            'id' => '90012',
                            'option_name' => '可见默认型号',
                            'option_name_first' => 'visible-default',
                            'hidden' => 0,
                            'pricing' => ['monthly' => '4.00'],
                        ],
                    ],
                ],
                [
                    'id' => 9002,
                    'field' => 'flow_limit_tb',
                    'name' => '流量',
                    'option_type' => 15,
                    'option_mode' => 'range',
                    'qty_minimum' => 2,
                    'qty_maximum' => 10,
                    'qty_stage' => 1,
                    'hidden' => 0,
                    'sort_order' => 2,
                    'sub' => [
                        [
                            'id' => '90021',
                            'option_name' => '默认流量',
                            'option_name_first' => '2',
                            'qty_minimum' => 2,
                            'qty_maximum' => 10,
                            'hidden' => 0,
                            'pricing' => ['monthly' => '1.00'],
                        ],
                    ],
                ],
                // 同 field=cpu 的两条配置项：前端按 form_key（cpu#9003 / cpu#9004）区分并都提交。
                [
                    'id' => 9003,
                    'field' => 'cpu',
                    'name' => 'vCPU',
                    'option_type' => 6,
                    'option_mode' => 'select',
                    'parameter' => '1|1核',
                    'hidden' => 0,
                    'sort_order' => 3,
                    'sub' => [
                        [
                            'id' => '90031',
                            'option_name' => '1核',
                            'option_name_first' => '1',
                            'hidden' => 0,
                            'pricing' => ['monthly' => '1.50'],
                        ],
                    ],
                ],
                [
                    'id' => 9004,
                    'field' => 'cpu',
                    'name' => '宽带',
                    'option_type' => 6,
                    'option_mode' => 'select',
                    'parameter' => '2000Mbps|2000Mbps',
                    'hidden' => 0,
                    'sort_order' => 4,
                    'sub' => [
                        [
                            'id' => '90041',
                            'option_name' => '2000Mbps',
                            'option_name_first' => '2000Mbps',
                            'hidden' => 0,
                            'pricing' => ['monthly' => '2.00'],
                        ],
                    ],
                ],
            ],
        ]);

        $resolver = app(ProductDefaultConfigPriceResolver::class);
        $defaultConfig = $resolver->defaultConfig($product);

        $this->assertSame('visible-default', $defaultConfig['model'] ?? null);
        $this->assertSame(2, $defaultConfig['flow_limit_tb'] ?? null);
        $this->assertSame('1', $defaultConfig['cpu#9003'] ?? null);
        $this->assertSame('2000Mbps', $defaultConfig['cpu#9004'] ?? null);
        $this->assertArrayNotHasKey('cpu', $defaultConfig);
        $this->assertSame(4.00 + 1.00 + 1.50 + 2.00, $resolver->resolve($product)['monthly']['amount'] ?? null);

        $detail = $this->getJson('/api/v2/site/products/'.$product->id)->assertOk()->json('data.product');
        // 10.00（基础）+ 8.50（默认配置）= 18.50；隐藏项 50.00 不能算进来。
        $this->assertSame('18.50', $detail['primary_price'] ?? null);
        $entries = collect((array) ($detail['pricing_entries'] ?? []))->keyBy('cycle');
        $this->assertSame('18.50', $entries['monthly']['amount'] ?? null);

        // 季付：子项未单独定价按 monthly × 3 折算，展示价与 quote 同口径。
        $quarterly = $this->postJson('/api/v2/site/products/'.$product->id.'/quote', [
            'billing_cycle' => 'quarterly',
            'quantity' => 1,
            'config' => $defaultConfig,
        ])->assertOk()->json('data');
        $this->assertSame('30.00', $quarterly['base_amount']);
        $this->assertSame('25.50', $quarterly['config_amount']);
        $this->assertSame('55.50', $entries['quarterly']['amount'] ?? null);
    }

    public function test_products_without_default_config_markup_keep_base_price(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $thirdGroup = $this->createCatalog($suffix);
        $plainProduct = $this->createProduct($thirdGroup, '无配置加价 '.$suffix, [
            'pricing' => ['monthly' => '19.90', 'annually' => '199.00'],
        ]);
        $zeroPriceProduct = $this->createProduct($thirdGroup, '配置项无价 '.$suffix, [
            'pricing' => ['monthly' => '25.00'],
            'sort_order' => 2,
            'config_options' => [[
                'id' => 9101,
                'field' => 'model',
                'name' => '型号',
                'option_type' => 1,
                'option_mode' => 'select',
                'hidden' => 0,
                'sub' => [[
                    'id' => '91011',
                    'option_name' => '免费型号',
                    'option_name_first' => 'free',
                    'hidden' => 0,
                ]],
            ]],
        ]);

        $resolver = app(ProductDefaultConfigPriceResolver::class);
        $this->assertSame([], $resolver->resolve($plainProduct));
        $this->assertSame([], $resolver->resolve($zeroPriceProduct));

        $plainDetail = $this->getJson('/api/v2/site/products/'.$plainProduct->id)->assertOk()->json('data.product');
        $this->assertSame('19.90', $plainDetail['primary_price'] ?? null);
        $this->assertSame('19.90', $plainDetail['pricing_entries'][0]['amount'] ?? null);

        $zeroDetail = $this->getJson('/api/v2/site/products/'.$zeroPriceProduct->id)->assertOk()->json('data.product');
        $this->assertSame('25.00', $zeroDetail['primary_price'] ?? null);
        $this->assertSame('25.00', $zeroDetail['pricing_entries'][0]['amount'] ?? null);
    }

    public function test_trial_free_onetime_and_elastic_products_do_not_get_default_config_markup(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $thirdGroup = $this->createCatalog($suffix);
        $markupConfig = [[
            'id' => 9201,
            'field' => 'nodeid',
            'name' => 'CPU 型号',
            'option_type' => 1,
            'option_mode' => 'select',
            'hidden' => 0,
            'sub' => [[
                'id' => '92011',
                'option_name' => 'AMD EPYC',
                'option_name_first' => '23',
                'hidden' => 0,
                // ProductStartingPriceResolver 的月价读取口径（顶层 monthly）
                'monthly' => '3.00',
                'pricing' => ['monthly' => '3.00'],
            ]],
        ]];
        $resolver = app(ProductDefaultConfigPriceResolver::class);

        // 试用商品：常规周期含默认配置，试用周期仍只收试用价、不加配置项。
        $trialProduct = $this->createProduct($thirdGroup, '试用默认配置 '.$suffix, [
            'pricing' => ['monthly' => '10.00'],
            'config_options' => $markupConfig,
            'trial_enabled' => 1,
            'trial_days' => 7,
            'trial_price' => '0.50',
            'trial_once_per_user' => 1,
            'trial_max_per_user' => 1,
        ]);
        $trialDetail = $this->getJson('/api/v2/site/products/'.$trialProduct->id)->assertOk()->json('data.product');
        $trialEntries = collect((array) ($trialDetail['pricing_entries'] ?? []))->keyBy('cycle');
        $this->assertSame('13.00', $trialEntries['monthly']['amount'] ?? null);
        $this->assertSame('0.50', $trialEntries['ontrial']['amount'] ?? null);
        $this->assertSame('0.50', $trialEntries['ontrial']['total_amount'] ?? null);

        // 免费领取：不叠加配置加价（detail 固定单条 free 0 元）。
        $freeProduct = $this->createProduct($thirdGroup, '免费领取默认配置 '.$suffix, [
            'pricing' => ['monthly' => '0.00'],
            'config_options' => $markupConfig,
            'pay_type' => 'free',
            'sort_order' => 2,
        ]);
        $this->assertSame([], $resolver->resolve($freeProduct));
        $freeDetail = $this->getJson('/api/v2/site/products/'.$freeProduct->id)->assertOk()->json('data.product');
        $this->assertSame('free', $freeDetail['pricing_entries'][0]['cycle'] ?? null);
        $this->assertSame('0.00', $freeDetail['pricing_entries'][0]['amount'] ?? null);

        // 一次性买断：只收 one_time 价，不叠加配置加价。
        $onetimeProduct = $this->createProduct($thirdGroup, '一次性默认配置 '.$suffix, [
            'pricing' => ['one_time' => '50.00'],
            'config_options' => $markupConfig,
            'pay_type' => 'onetime',
            'sort_order' => 3,
        ]);
        $this->assertSame([], $resolver->resolve($onetimeProduct));
        $onetimeDetail = $this->getJson('/api/v2/site/products/'.$onetimeProduct->id)->assertOk()->json('data.product');
        $this->assertSame('one_time', $onetimeDetail['pricing_entries'][0]['cycle'] ?? null);
        $this->assertSame('50.00', $onetimeDetail['pricing_entries'][0]['amount'] ?? null);

        // 弹性商品（基础价全 0）：既有「最低配置起价」兜底不能再被叠加一次配置加价。
        $elasticProduct = $this->createProduct($thirdGroup, '弹性默认配置 '.$suffix, [
            'pricing' => ['monthly' => '0.00', 'quarterly' => '0.00', 'annually' => '0.00'],
            'config_options' => $markupConfig,
            'sort_order' => 4,
        ]);
        $this->assertSame([], $resolver->resolve($elasticProduct));
        $elasticDetail = $this->getJson('/api/v2/site/products/'.$elasticProduct->id)->assertOk()->json('data.product');
        // 起价 = 最低配置月价 3.00，而不是 3.00 + 3.00。
        $this->assertSame('3.00', $elasticDetail['primary_price'] ?? null);
        $elasticEntries = collect((array) ($elasticDetail['pricing_entries'] ?? []))->keyBy('cycle');
        $this->assertSame('0.00', $elasticEntries['monthly']['amount'] ?? null);
    }

    public function test_unpriceable_default_config_falls_back_to_base_price(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $thirdGroup = $this->createCatalog($suffix);
        $product = $this->createProduct($thirdGroup, '默认配置异常回退 '.$suffix, [
            'pricing' => ['monthly' => '20.00'],
            'config_options' => [[
                'id' => 9301,
                'field' => 'disk',
                'name' => '数据盘',
                'option_type' => 15,
                'option_mode' => 'range',
                'qty_minimum' => 5,
                'qty_maximum' => 10,
                'qty_stage' => 1,
                'hidden' => 0,
                'sub' => [[
                    'id' => '93011',
                    'option_name' => '1GB 档',
                    'option_name_first' => '1',
                    'qty_minimum' => 1,
                    'qty_maximum' => 2,
                    'hidden' => 0,
                ]],
            ]],
        ]);

        $resolver = app(ProductDefaultConfigPriceResolver::class);
        // 默认最小值 5 不在唯一档位（1~2）内且该档无价：计价会抛「超出可选范围」，
        // 展示价必须安全回退基础价，不能让列表/详情接口 500。
        $this->assertSame([], $resolver->resolve($product));
        $detail = $this->getJson('/api/v2/site/products/'.$product->id)->assertOk()->json('data.product');
        $this->assertSame('20.00', $detail['primary_price'] ?? null);
        $this->assertSame('20.00', $detail['pricing_entries'][0]['amount'] ?? null);
    }

    private function createCatalog(string $suffix): ThirdProductGroup
    {
        // 站点可见性按一级分组 code 是否在 ProductType::visibleValues()（vps/dedicated/...）过滤，
        // 复用内置 vps 一级分组（不存在则建）。
        $firstGroup = FirstProductGroup::query()->where('code', 'vps')->first();
        if ($firstGroup instanceof FirstProductGroup) {
            $firstGroup->update([
                'name' => $firstGroup->name ?: '云服务器',
                'slug' => $firstGroup->slug ?: 'vps',
                'is_visible' => 1,
                'product_type' => ProductType::CLOUD_SERVER,
            ]);
            $firstGroup->refresh();
        } else {
            $firstGroup = FirstProductGroup::query()->create([
                'code' => 'vps',
                'name' => '云服务器',
                'slug' => 'vps',
                'description' => '云服务器',
                'sort_order' => 1,
                'is_visible' => 1,
                'is_system' => 1,
                'legacy_product_type' => 'vps',
                'product_type' => ProductType::CLOUD_SERVER,
            ]);
        }

        $secondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => '默认配置价格二级 '.$suffix,
            'slug' => 'second-'.$suffix,
            'description' => '默认配置价格测试',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);

        return ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => '默认配置价格三级 '.$suffix,
            'slug' => 'third-'.$suffix,
            'description' => '默认配置价格测试',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(ThirdProductGroup $thirdGroup, string $name, array $overrides = []): Product
    {
        $secondGroup = SecondProductGroup::query()->findOrFail((int) $thirdGroup->second_product_group_id);
        $firstGroup = FirstProductGroup::query()->findOrFail((int) $secondGroup->first_product_group_id);
        $productType = ProductType::businessValueForFirstGroup($firstGroup, $firstGroup->code);

        return Product::query()->create(array_replace([
            'product_group_id' => (int) $thirdGroup->id,
            'service_type_code' => $productType,
            'custom_display_name' => $name,
            'product_type' => $productType,
            'pricing' => [
                'monthly' => '10.00',
                'quarterly' => '30.00',
                'semiannually' => '60.00',
                'annually' => '120.00',
            ],
            'setup_fee' => '0.00',
            'purchase_requires' => [],
            'config_options' => [],
            'stock' => -1,
            'status' => 1,
            'sort_order' => 1,
            'auto_setup' => 1,
            'pay_type' => 'recurring',
        ], $overrides));
    }

    /**
     * 产品 2578 的线上 config_options 结构（含默认项 nodeid=23 的默认配置加价）。
     *
     * @return list<array<string, mixed>>
     */
    private function product2578ConfigOptions(): array
    {
        return [
            [
                'id' => 279789,
                'field' => 'cpu',
                'name' => 'vCPU',
                'option_type' => 6,
                'option_mode' => 'select',
                'parameter' => '1核 vCPU|1核 vCPU',
                'qty_minimum' => 0,
                'qty_maximum' => 0,
                'qty_stage' => 1,
                'required' => 0,
                'hidden' => 0,
                'sort_order' => 2,
                'sub' => [[
                    'id' => '510270',
                    'option_name' => '1核 vCPU',
                    'option_name_first' => '1核 vCPU',
                    'hidden' => 0,
                    'qty_minimum' => 0,
                    'qty_maximum' => 0,
                ]],
            ],
            [
                'id' => 279790,
                'field' => 'memory',
                'name' => '内存',
                'option_type' => 8,
                'option_mode' => 'select',
                'parameter' => '1024|1G',
                'hidden' => 0,
                'sort_order' => 3,
                'sub' => [[
                    'id' => '510271',
                    'option_name' => '1G',
                    'option_name_first' => '1024',
                    'hidden' => 0,
                ]],
            ],
            [
                'id' => 279791,
                'field' => 'systemdisk',
                'name' => '系统盘',
                'option_type' => 19,
                'option_mode' => 'range',
                'parameter' => '',
                'qty_minimum' => 15,
                'qty_maximum' => 400,
                'qty_stage' => 1,
                'hidden' => 0,
                'sort_order' => 4,
                'sub' => [
                    [
                        'id' => '510272',
                        'option_name' => '15GB',
                        'option_name_first' => '15',
                        'hidden' => 0,
                        'qty_minimum' => 15,
                        'qty_maximum' => 15,
                    ],
                    [
                        'id' => '512166',
                        'option_name' => '额外系统盘',
                        'option_name_first' => '16',
                        'hidden' => 0,
                        'qty_minimum' => 16,
                        'qty_maximum' => 400,
                        'pricing' => ['monthly' => '1.00'],
                    ],
                ],
            ],
            [
                'id' => 279792,
                'field' => 'cpu',
                'name' => '宽带',
                'option_type' => 6,
                'option_mode' => 'select',
                'parameter' => '2000Mbps|2000Mbps',
                'hidden' => 0,
                'sort_order' => 6,
                'sub' => [[
                    'id' => '510273',
                    'option_name' => '2000Mbps',
                    'option_name_first' => '2000Mbps',
                    'hidden' => 0,
                ]],
            ],
            [
                'id' => 280230,
                'field' => 'nodeid',
                'name' => 'CPU 型号',
                'option_type' => 1,
                'option_mode' => 'select',
                'parameter' => '23|AMD EPYC',
                'hidden' => 0,
                'sort_order' => 0,
                'sub' => [
                    [
                        'id' => '512113',
                        'option_name' => 'Intel 金牌 / 铂金',
                        'option_name_first' => '42',
                        'hidden' => 1,
                        'pricing' => ['monthly' => '5.00'],
                    ],
                    [
                        'id' => '512114',
                        'option_name' => 'AMD EPYC',
                        'option_name_first' => '23',
                        'hidden' => 0,
                        'pricing' => [
                            'monthly' => '3.00',
                            'quarterly' => '8.55',
                            'semiannually' => '18.00',
                            'annually' => '30.00',
                        ],
                    ],
                ],
            ],
            [
                'id' => 280325,
                'field' => 'flow_limit_tb',
                'name' => '月流量',
                'option_type' => 15,
                'option_mode' => 'range',
                'parameter' => '',
                'qty_minimum' => 2,
                'qty_maximum' => 50,
                'qty_stage' => 1,
                'hidden' => 0,
                'sort_order' => 7,
                'sub' => [
                    [
                        'id' => '512912',
                        'option_name' => '2 TB',
                        'option_name_first' => '2',
                        'hidden' => 0,
                        'qty_minimum' => 2,
                        'qty_maximum' => 2,
                    ],
                    [
                        'id' => '512913',
                        'option_name' => '额外流量',
                        'option_name_first' => '3',
                        'hidden' => 0,
                        'qty_minimum' => 3,
                        'qty_maximum' => 50,
                        'pricing' => ['monthly' => '0.50'],
                    ],
                ],
            ],
            [
                'id' => 280237,
                'field' => 'os',
                'name' => '操作系统',
                'option_type' => 5,
                'option_mode' => 'select',
                'parameter' => '7|CentOS^CentOS-Stream-8-x64,6|CentOS^CentOS-7.9-x64,5|Ubuntu^Ubuntu-26.04-LTS-x64',
                'hidden' => 0,
                'sort_order' => 1,
                'sub' => [
                    [
                        'id' => '512127',
                        'option_name' => 'CentOS^CentOS-Stream-8-x64',
                        'option_name_first' => '7',
                        'hidden' => 0,
                    ],
                    [
                        'id' => '512128',
                        'option_name' => 'CentOS^CentOS-7.9-x64',
                        'option_name_first' => '6',
                        'hidden' => 0,
                    ],
                ],
            ],
            [
                'id' => 280238,
                'field' => 'cpu',
                'name' => '流量说明',
                'option_type' => 6,
                'option_mode' => 'select',
                'parameter' => '每月按开通日重置|每月按开通日重置',
                'hidden' => 0,
                'sort_order' => 999,
                'sub' => [[
                    'id' => '512136',
                    'option_name' => '每月按开通日重置',
                    'option_name_first' => '每月按开通日重置',
                    'hidden' => 0,
                ]],
            ],
            [
                'id' => 280239,
                'field' => 'ipv4num',
                'name' => '独立IPv4',
                'option_type' => 6,
                'option_mode' => 'select',
                'parameter' => '1|1 IPv4,2|2 IPv4,3|3 IPv4',
                'hidden' => 0,
                'sort_order' => 999,
                'sub' => [
                    [
                        'id' => '512137',
                        'option_name' => '1 IPv4',
                        'option_name_first' => '1',
                        'hidden' => 0,
                    ],
                    [
                        'id' => '512138',
                        'option_name' => '2 IPv4',
                        'option_name_first' => '2',
                        'hidden' => 0,
                    ],
                ],
            ],
            [
                'id' => 280240,
                'field' => 'ipv6num',
                'name' => 'IPv6',
                'option_type' => 6,
                'option_mode' => 'select',
                'parameter' => '1|1个 /56,2|2个 /56,3|3个 /56,0|不分配',
                'hidden' => 0,
                'sort_order' => 999,
                'sub' => [
                    [
                        'id' => '512140',
                        'option_name' => '1个 /56',
                        'option_name_first' => '1',
                        'hidden' => 0,
                    ],
                    [
                        'id' => '512178',
                        'option_name' => '不分配',
                        'option_name_first' => '0',
                        'hidden' => 0,
                    ],
                ],
            ],
            [
                'id' => 280241,
                'field' => 'area',
                'name' => '区域',
                'option_type' => 12,
                'option_mode' => 'select',
                'parameter' => 'US^美国·盐湖城|美国·盐湖城',
                'hidden' => 0,
                'sort_order' => 0,
                'sub' => [[
                    'id' => '512141',
                    'option_name' => '美国·盐湖城',
                    'hidden' => 0,
                ]],
            ],
            [
                'id' => 280254,
                'field' => 'datadisk',
                'name' => '数据盘',
                'option_type' => 15,
                'option_mode' => 'range',
                'parameter' => '',
                'qty_minimum' => 0,
                'qty_maximum' => 300,
                'qty_stage' => 10,
                'hidden' => 0,
                'sort_order' => 5,
                'sub' => [
                    [
                        'id' => '512184',
                        'option_name' => '0GB',
                        'option_name_first' => '0',
                        'hidden' => 0,
                        'qty_minimum' => 0,
                        'qty_maximum' => 0,
                    ],
                    [
                        'id' => '512885',
                        'option_name' => '额外数据盘',
                        'option_name_first' => '1',
                        'hidden' => 0,
                        'qty_minimum' => 1,
                        'qty_maximum' => 300,
                        'pricing' => ['monthly' => '0.30'],
                    ],
                ],
            ],
        ];
    }
}
