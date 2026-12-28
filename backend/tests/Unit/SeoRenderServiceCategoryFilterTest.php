<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Unit;

use App\Constants\ProductType;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Services\Content\ContentArticleService;
use App\Services\Site\SeoRenderService;
use App\Services\Site\SiteHomeService;
use App\Services\Site\SiteProductReadService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

final class SeoRenderServiceCategoryFilterTest extends TestCase
{
    use DatabaseTransactions;

    public function test_category_canonical_paths_excludes_empty_second_level_groups_and_children(): void
    {
        $siteHomeService = Mockery::mock(SiteHomeService::class);
        $contentArticleService = Mockery::mock(ContentArticleService::class);
        $siteProductReadService = Mockery::mock(SiteProductReadService::class);

        $siteProductReadService->shouldReceive('productTypes')->once()->andReturn([
            'list' => [
                ['value' => 'cloud', 'slug' => 'cloud'],
            ],
        ]);

        $siteProductReadService->shouldReceive('productGroups')->once()->with('cloud')->andReturn([
            'list' => [
                ['id' => 10, 'name' => '有在售商品分组', 'product_count' => 2],
                ['id' => 11, 'name' => '空或全隐藏二级分组', 'product_count' => 0],
            ],
        ]);

        // 空二级分组（id=11）被跳过后不应再查询其三级分组
        $siteProductReadService->shouldReceive('childGroups')->once()->with(10)->andReturn([
            'list' => [
                ['id' => 101, 'name' => '有效三级', 'product_count' => 1],
                ['id' => 102, 'name' => '空三级', 'product_count' => 0],
            ],
        ]);

        $service = new SeoRenderService($siteHomeService, $contentArticleService, $siteProductReadService);
        $method = new ReflectionMethod(SeoRenderService::class, 'categoryCanonicalPaths');

        /** @var array<int, string> $paths */
        $paths = $method->invoke($service);

        $this->assertSame([
            '/products/cloud',
            '/products/cloud/10',
            '/products/cloud/10/101',
        ], $paths);
    }

    public function test_recently_changed_urls_filters_ungrouped_hidden_group_and_hidden_type_products(): void
    {
        $suffix = bin2hex(random_bytes(4));

        $visibleFirstGroup = FirstProductGroup::query()->where('code', 'vps')->first();
        if (! $visibleFirstGroup instanceof FirstProductGroup) {
            $visibleFirstGroup = FirstProductGroup::query()->create([
                'code' => 'vps',
                'product_type' => ProductType::normalizeBusinessValueFromMenuCode('vps'),
                'name' => ProductType::labelOf('vps'),
                'slug' => 'vps',
                'description' => '',
                'sort_order' => 0,
                'is_visible' => 1,
                'is_system' => 1,
            ]);
        } else {
            $visibleFirstGroup->forceFill(['is_visible' => 1])->save();
        }

        $visibleSecondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $visibleFirstGroup->id,
            'name' => 'SEO 可见二级 '.$suffix,
            'slug' => 'seo-visible-second-'.$suffix,
            'description' => '',
            'banner_image' => null,
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        $visibleThirdGroup = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $visibleSecondGroup->id,
            'name' => 'SEO 可见三级 '.$suffix,
            'slug' => 'seo-visible-third-'.$suffix,
            'description' => '',
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        $hiddenThirdGroup = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $visibleSecondGroup->id,
            'name' => 'SEO 隐藏三级 '.$suffix,
            'slug' => 'seo-hidden-third-'.$suffix,
            'description' => '',
            'sort_order' => 1,
            'is_visible' => 0,
        ]);

        $hiddenSecondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $visibleFirstGroup->id,
            'name' => 'SEO 隐藏二级 '.$suffix,
            'slug' => 'seo-hidden-second-'.$suffix,
            'description' => '',
            'banner_image' => null,
            'sort_order' => 1,
            'is_visible' => 0,
        ]);

        $childUnderHiddenSecond = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $hiddenSecondGroup->id,
            'name' => 'SEO 隐藏二级下三级 '.$suffix,
            'slug' => 'seo-hidden-second-child-'.$suffix,
            'description' => '',
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        $hiddenTypeFirstGroup = FirstProductGroup::query()->create([
            'code' => 'hidden_type_'.$suffix,
            'product_type' => 'vps',
            'name' => 'SEO 隐藏类型 '.$suffix,
            'slug' => 'hidden-type-'.$suffix,
            'description' => '',
            'sort_order' => 99,
            'is_visible' => 0,
            'is_system' => 0,
        ]);

        $hiddenTypeSecondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $hiddenTypeFirstGroup->id,
            'name' => 'SEO 隐藏类型二级 '.$suffix,
            'slug' => 'seo-hidden-type-second-'.$suffix,
            'description' => '',
            'banner_image' => null,
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        $hiddenTypeThirdGroup = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $hiddenTypeSecondGroup->id,
            'name' => 'SEO 隐藏类型三级 '.$suffix,
            'slug' => 'seo-hidden-type-third-'.$suffix,
            'description' => '',
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        $baseAttributes = [
            'product_type' => 'vps',
            'service_type_code' => ProductType::businessValueForFirstGroup($visibleFirstGroup, $visibleFirstGroup->product_type),
            'pricing' => ['monthly' => '29.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ];

        $visibleProduct = Product::query()->create($baseAttributes + [
            'name' => 'SEO 可见商品 '.$suffix,
            'product_group_id' => (int) $visibleThirdGroup->id,
        ]);

        $ungroupedProduct = Product::query()->create($baseAttributes + [
            'name' => 'SEO 无分组商品 '.$suffix,
            'product_group_id' => null,
        ]);

        $hiddenSecondProduct = Product::query()->create($baseAttributes + [
            'name' => 'SEO 隐藏二级商品 '.$suffix,
            'product_group_id' => (int) $childUnderHiddenSecond->id,
        ]);

        $hiddenThirdProduct = Product::query()->create($baseAttributes + [
            'name' => 'SEO 隐藏三级商品 '.$suffix,
            'product_group_id' => (int) $hiddenThirdGroup->id,
        ]);

        $hiddenTypeProduct = Product::query()->create($baseAttributes + [
            'name' => 'SEO 隐藏类型商品 '.$suffix,
            'product_group_id' => (int) $hiddenTypeThirdGroup->id,
        ]);

        $seoService = app(SeoRenderService::class);
        $urls = $seoService->recentlyChangedUrls(now()->subMinutes(5));
        $indexableUrls = $seoService->indexableUrls();

        $visibleSuffix = '/'.(int) $visibleSecondGroup->id.'/'.(int) $visibleThirdGroup->id.'/'.(int) $visibleProduct->id;
        $this->assertNotEmpty(
            array_filter($urls, static fn (string $url): bool => str_ends_with($url, $visibleSuffix)),
            '可见分组内的在售商品应出现在 recentlyChangedUrls 结果中'
        );
        $this->assertNotEmpty(
            array_filter($indexableUrls, static fn (string $url): bool => str_ends_with($url, $visibleSuffix)),
            '可见分组内的在售商品应出现在 sitemap / indexableUrls 结果中'
        );

        foreach ([$ungroupedProduct, $hiddenSecondProduct, $hiddenThirdProduct, $hiddenTypeProduct] as $excluded) {
            $excludedId = (int) $excluded->id;
            $this->assertSame(
                [],
                array_values(array_filter($urls, static fn (string $url): bool => str_ends_with($url, '/'.$excludedId))),
                "无分组、隐藏分组或隐藏类型商品（ID={$excludedId}）不应出现在 recentlyChangedUrls 结果中"
            );
            $this->assertSame(
                [],
                array_values(array_filter($indexableUrls, static fn (string $url): bool => str_ends_with($url, '/'.$excludedId))),
                "无分组、隐藏分组或隐藏类型商品（ID={$excludedId}）不应出现在 sitemap / indexableUrls 结果中"
            );
        }
    }
}
