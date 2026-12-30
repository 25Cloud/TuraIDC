<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Content\ContentArticleService;
use App\Services\Content\HomeHeroService;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\Site\SeoRenderService;
use App\Services\Site\SiteHomeService;
use App\Services\Site\SiteProductReadService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SiteHomePreviewLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_default_overview_loads_only_eight_group_previews_and_keeps_all_root_groups(): void
    {
        $groups = $this->rootGroups(12);
        $expectedIds = range(1, 8);

        $service = $this->makeHomeService($groups, $expectedIds, 50, 4);
        $payload = $service->overview();

        $this->assertSame(range(1, 12), array_column($payload['root_groups'], 'id'));
        $this->assertSame(range(1, 12), array_column($payload['root_groups'], 'product_count'));
        $this->assertSame($expectedIds, array_keys($payload['group_catalog_map']));
        $this->assertLessThanOrEqual(8, count($payload['group_catalog_map']));
    }

    public function test_explicit_group_limit_controls_preview_groups_and_keeps_all_root_groups(): void
    {
        $groups = $this->rootGroups(12);

        $service = $this->makeHomeService($groups, [1, 2, 3], 1, 1);
        $payload = $service->overview(groupLimit: 3, noticeLimit: 1, helpLimit: 1);

        $this->assertSame(range(1, 12), array_column($payload['root_groups'], 'id'));
        $this->assertSame([1, 2, 3], array_keys($payload['group_catalog_map']));
        $this->assertLessThanOrEqual(8, count($payload['group_catalog_map']));
    }

    public function test_public_home_api_forwards_explicit_request_limits_to_service(): void
    {
        $service = $this->createMock(SiteHomeService::class);
        $service->expects($this->once())
            ->method('overview')
            ->with(3, 2, 1)
            ->willReturn([
                'site_config' => [],
                'hero' => [],
                'notices' => [],
                'help_articles' => [],
                'root_groups' => [],
                'group_catalog_map' => [],
            ]);

        $this->app->instance(SiteHomeService::class, $service);

        $this->getJson('/api/v2/site/home?group_limit=3&notice_limit=2&help_limit=1')
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_warmup_command_uses_default_limited_overview(): void
    {
        $groups = $this->rootGroups(12);
        $homeService = $this->makeHomeService($groups, range(1, 8), 50, 4);

        $catalogService = $this->createMock(ProductCatalogService::class);
        $catalogService->expects($this->once())->method('siteProductTypes')->willReturn([]);
        $catalogService->expects($this->once())->method('siteRootGroups')->willReturn([]);

        $this->app->instance(SiteHomeService::class, $homeService);
        $this->app->instance(ProductCatalogService::class, $catalogService);

        $this->artisan('app:warmup-site-cache')->assertSuccessful();
    }

    public function test_seo_home_render_uses_default_limited_overview_and_keeps_all_group_names(): void
    {
        $groups = $this->rootGroups(12);
        $homeService = $this->makeHomeService($groups, range(1, 8), 50, 4);
        $contentArticles = $this->createMock(ContentArticleService::class);
        $siteProducts = $this->createMock(SiteProductReadService::class);

        $shellPath = (string) tempnam(sys_get_temp_dir(), 'seo-home-preview-');
        file_put_contents($shellPath, <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head><title>默认标题</title></head>
<body><div id="app"></div></body>
</html>
HTML);
        config(['idc.seo.frontend_shell_url' => 'file://'.$shellPath]);

        try {
            $seo = new SeoRenderService($homeService, $contentArticles, $siteProducts);
            $rendered = $seo->render('');

            $this->assertSame(200, $rendered['status']);
            $this->assertStringContainsString('线路 1', $rendered['html']);
            $this->assertStringContainsString('线路 12', $rendered['html']);
        } finally {
            @unlink($shellPath);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     * @param  array<int, int>  $expectedCatalogIds
     */
    private function makeHomeService(array $groups, array $expectedCatalogIds, int $noticeLimit, int $helpLimit): SiteHomeService
    {
        $contentArticles = $this->makeContentArticleService($noticeLimit, $helpLimit);

        $siteProducts = $this->createMock(SiteProductReadService::class);
        $siteProducts->expects($this->once())
            ->method('productTypes')
            ->willReturn(['list' => [['value' => 'vps', 'label' => '云服务器']]]);
        $siteProducts->expects($this->once())
            ->method('productGroups')
            ->willReturn(['list' => $groups]);
        $siteProducts->expects($this->once())
            ->method('groupCatalogMap')
            ->with($expectedCatalogIds)
            ->willReturn($this->catalogMap($expectedCatalogIds));

        $homeHero = $this->createMock(HomeHeroService::class);
        $homeHero->expects($this->once())
            ->method('getHero')
            ->willReturn(['slides' => [], 'features' => []]);

        return new SiteHomeService($contentArticles, $siteProducts, $homeHero);
    }

    private function makeContentArticleService(int $noticeLimit, int $helpLimit): ContentArticleService
    {
        $contentArticles = $this->createMock(ContentArticleService::class);
        $contentArticles->expects($this->once())
            ->method('publishedOverview')
            ->with($noticeLimit, $helpLimit)
            ->willReturn([
                'notices' => collect(),
                'help_articles' => collect(),
            ]);

        return $contentArticles;
    }

    /**
     * @param  array<int, int>  $groupIds
     * @return array<int, array<string, mixed>>
     */
    private function catalogMap(array $groupIds): array
    {
        $map = [];
        foreach ($groupIds as $groupId) {
            $map[$groupId] = [
                'preview_products' => [[
                    'id' => $groupId * 100,
                    'effective_product_group_id' => $groupId,
                    'name' => 'preview-'.$groupId,
                    'display_name' => '预览套餐 '.$groupId,
                    'instance_spec_text' => '2C / 2G',
                    'instance_spec_alias' => '2C2G',
                    'primary_price' => '19.90',
                ]],
                'featured_product' => null,
            ];
        }

        return $map;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rootGroups(int $count): array
    {
        return array_map(
            fn (int $id): array => [
                'id' => $id,
                'name' => '线路 '.$id,
                'slogan' => '节点 '.$id,
                'product_count' => $id,
                'product_type' => 'vps',
                'product_type_id' => 1,
                'product_type_label' => '云服务器',
                'first_product_group_code' => 'vps',
                'first_product_group_name' => '云服务器',
            ],
            range(1, $count)
        );
    }
}
