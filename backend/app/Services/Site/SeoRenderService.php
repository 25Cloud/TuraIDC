<?php

declare(strict_types=1);
// Portions Copyright © 2026 Hitmux LLC.

namespace App\Services\Site;

use App\Constants\ProductType;
use App\Models\ContentArticle;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Content\ContentArticleService;
use App\Services\ProductCatalog\SiteCatalogCacheInvalidator;
use App\Support\BrandThemeTokens;
use App\Support\ContentPublishedCacheVersion;
use App\Support\RichHtmlSanitizer;
use App\Support\Seo\ProductCanonicalPath;
use App\Support\Seo\SeoLandingPages;
use App\Support\SiteConfigPayload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * 官网 SEO 动态渲染服务。
 *
 * 解决 SPA 无 SEO 问题：以前端构建产物 index.html 为模板，动态注入
 * head meta（站点名 / Logo 均来自数据库配置）、JSON-LD 结构化数据与
 * 页面正文快照，爬虫与无 JS 用户可直接读取完整内容；浏览器加载 JS 后
 * Vue 挂载接管交互（正文位于 #app 内，挂载时自动被替换，无重复内容）。
 */
class SeoRenderService
{
    private const SHELL_CACHE_KEY = 'seo:www:shell';

    private const PAGE_CACHE_PREFIX = 'seo:www:page:';

    public function __construct(
        private readonly SiteHomeService $siteHomeService,
        private readonly ContentArticleService $contentArticleService,
        private readonly SiteProductReadService $siteProductReadService,
    ) {}

    /**
     * 渲染指定公开路径的完整 HTML 文档。
     *
     * 未知路径返回品牌一致的 noindex 404 壳（HTTP 404），避免裸壳 200 造成软 404。
     *
     * @return array{html: string, status: int}
     */
    public function render(string $path): array
    {
        $page = $this->resolvePage($path);

        if ($page === null) {
            return ['html' => $this->renderNotFoundShell(), 'status' => 404];
        }

        // 缓存键除内容版本外还要并入 shell 指纹与商品目录版本：
        // - shell 指纹：页面 HTML 里内联了前端构建产物的资源引用（文件名带内容哈希），
        //   前端一旦重新构建，旧缓存会继续返回引用已删除文件的 HTML，而静态资源缺失时
        //   nginx 会回退成 index.html（200 + text/html），浏览器把 HTML 当 JS 执行，
        //   页面只剩服务端预渲染的老结构、交互全部失效。
        // - 目录版本：商品上架/下架/改价只 bump siteCatalogSplitVersion、不 bump
        //   ContentPublishedCacheVersion，此前官网 SEO 商品页要等 300s TTL 才更新。
        $cacheKey = self::PAGE_CACHE_PREFIX.$path
            .':v'.ContentPublishedCacheVersion::current()
            .':c'.app(SiteCatalogCacheInvalidator::class)->currentVersion()
            .':s'.substr(sha1($this->fetchShellTemplate()), 0, 12);

        return [
            'html' => Cache::remember(
                $cacheKey,
                now()->addSeconds((int) config('idc.seo.cache_ttl', 300)),
                function () use ($page): string {
                    $shell = $this->fetchShellTemplate();
                    $head = $this->renderHead($page);
                    $body = $this->renderBody($page);

                    return $this->assembleDocument($shell, $head, $body);
                }
            ),
            'status' => 200,
        ];
    }

    /**
     * 生成品牌一致的 404 页面壳：注入 noindex 与错误标题，正文留空由前端 SPA 接管渲染。
     */
    private function renderNotFoundShell(): string
    {
        $siteName = e($this->siteName());
        $head = '<title>页面不存在 - '.$siteName."</title>\n"
            .'  <meta name="robots" content="noindex,nofollow" />';

        return $this->assembleDocument($this->fetchShellTemplate(), $head, '');
    }

    /**
     * 生成 robots.txt 内容。
     */
    public function robots(): string
    {
        $siteUrl = $this->siteUrl();

        return implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /api',
            'Disallow: /seo',
            'Disallow: /install',
            'Disallow: /console',
            'Disallow: /admin',
            'Disallow: /client',
            '',
            "Sitemap: {$siteUrl}/sitemap.xml",
            '',
        ]);
    }

    /**
     * 生成 sitemap.xml 内容。
     */
    public function sitemap(): string
    {
        $contentVersion = ContentPublishedCacheVersion::current();

        // 缓存键必须并入商品目录版本：商品上架/下架/改价只 bump 目录版本、不 bump 内容版本，
        // 此前 sitemap 要等满 300s TTL 才反映，与后台看到的商品列表短暂不一致。
        // 页面渲染（render()）早已这么做，这里补齐同一口径。
        $catalogVersion = app(SiteCatalogCacheInvalidator::class)->currentVersion();

        $xml = Cache::remember(
            'seo:sitemap:v'.$contentVersion.':c'.$catalogVersion,
            now()->addSeconds((int) config('idc.seo.cache_ttl', 300)),
            fn (): string => $this->buildSitemapXml()
        );

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n".$xml;
    }

    /**
     * 解析公开路径，返回页面描述数组（meta + 数据），未知路径返回 null。
     *
     * @return array<string, mixed>|null
     */
    private function resolvePage(string $path): ?array
    {
        $segments = array_values(array_filter(explode('/', trim($path, '/'))));
        $first = $segments[0] ?? '';

        return match ($first) {
            '' => $this->homePage(),
            // 商品地址现在是四段（/products/{typeSlug}/{二级}/{三级}/{商品}），
            // 末段数字即商品 ID；两段 /products/{id} 与三段旧深链继续兼容。
            // 深度不再设上限——此前卡在 2 段，导致站点真实地址在服务端成了裸壳。
            'products' => $this->productsPage($segments),
            // 解决方案与 products/about 同级：前端导航一级项，列表页需可被索引
            'solutions' => $this->staticPage('solutions', '解决方案', '为千行百业提供全面的解决方案。'),
            'about' => $this->staticPage('about', '关于我们', '了解 IDC 服务能力、节点覆盖和平台优势。'),
            // 开源与商业许可：AGPL 强制源码提供入口，页脚有链接，必须可被渲染与索引
            'open-source' => $this->staticPage('open-source', '开源版本与商业许可', '查看 AGPL-3.0-or-later 开源义务、源码获取方式与商业授权说明。'),
            'terms' => $this->staticPage('terms', '服务条款', '查看服务条款。'),
            'privacy' => $this->staticPage('privacy', '隐私政策', '查看隐私政策。'),
            'notices' => $this->articleListPage('notices', '官方公告', '查看平台公告和服务通知。', ContentArticle::TYPE_NOTICE, $segments),
            'help' => $this->articleListPage('help', '帮助中心', '查看产品购买、账单支付和服务管理帮助。', ContentArticle::TYPE_HELP, $segments),
            default => $this->landingPage($first),
        };
    }

    private function homePage(): array
    {
        $config = SiteConfigPayload::payload();
        $siteName = $this->siteName($config);
        $overview = $this->siteHomeService->overview();
        $typeNames = collect($overview['root_groups'] ?? [])
            ->pluck('product_type_label')
            ->filter()
            ->unique()
            ->take(3)
            ->implode('、');

        $description = $typeNames !== ''
            ? $siteName.'提供'.$typeNames.'等云服务与 IDC 解决方案，覆盖香港、美国与国内多地节点。'
            : $siteName.'提供云服务器、独立服务器、云电脑与 IDC 服务，覆盖香港、美国与国内多地节点。';

        return [
            'type' => 'home',
            // 首页标题取站点配置的 browser_title（与 SPA 首页口径一致）：
            // 站长可在后台填带关键词的标题，爬虫与服务端渲染拿到同一个值。
            'title' => (string) ($config['browser_title'] ?? ''),
            'description' => $description,
            'keywords' => '云服务器,独立服务器,高防服务器,云电脑,IDC 服务',
            'canonical' => '/',
            'robots' => '',
            'data' => $overview,
        ];
    }

    /**
     * @param  array<int, string>  $segments
     * @return array<string, mixed>|null null 表示这条路径不是可渲染页面（由上游落 404）
     */
    private function productsPage(array $segments): ?array
    {
        $depth = count($segments);

        // 分类页优先：/{type}、/{type}/{二级}、/{type}/{二级}/{三级}。
        //
        // 必须排在商品之前：分组 ID 与商品 ID 都是数字，而分组的 ID 空间与商品不相干，
        // 「/products/cdn/1031/2030」里的 2030 正好也是一个商品 ID，先按商品解析就会
        // 把 CDN 的三级分类页渲染成别的类型的商品详情（生产实测踩到过）。
        // 分类链解析不出来（例如三级分组不存在）才回落到商品解析，
        // 三段的旧商品深链 /products/{type}/{组}/{商品} 因此仍然可用。
        if ($depth >= 2 && $depth <= 4) {
            $category = $this->categoryPage($segments);
            if ($category !== null) {
                return $category;
            }
        }

        $productId = $this->resolveProductIdFromSegments($segments);

        if ($productId > 0) {
            $product = $this->siteProductReadService->productDetail($productId);

            if ($product === null) {
                return null;
            }

            $productName = (string) ($product['combined_display_name'] ?? $product['name'] ?? '');
            $groupName = (string) ($product['group']['full_name'] ?? $product['group']['name'] ?? '');
            $spec = (string) ($product['instance_spec_text'] ?? '');
            $price = (string) ($product['primary_price'] ?? '');
            $cycle = (string) ($product['primary_cycle'] ?? '');
            $description = trim("{$groupName} {$productName}".($spec !== '' ? "，{$spec}" : '').'。提供在线购买、部署与工单支持。');
            // 规范地址是四段（带类型 slug 与分组 ID）：sitemap、正文内链、canonical
            // 都指向它，前端地址栏最终也是它。两段 /products/{id} 只作为兼容入口，
            // canonical 一律指向四段，避免同一个商品两个地址各自自称规范。
            $canonicalPath = $this->productCanonicalPaths([$productId])[$productId]
                ?? "/products/{$productId}";

            return [
                'type' => 'product_detail',
                'title' => $productName !== '' ? $productName : '产品详情',
                'description' => $description,
                'keywords' => "{$productName},云服务器,独立服务器",
                'canonical' => $canonicalPath,
                'robots' => '',
                'data' => [
                    'id' => $productId,
                    'name' => $productName,
                    'spec' => $spec,
                    'price' => $price,
                    'cycle' => $cycle,
                    'group_name' => $groupName,
                    'group_full_name' => (string) ($product['group']['full_name'] ?? ''),
                    'group_slogan' => (string) ($product['group']['slogan'] ?? ''),
                    'type_label' => (string) ($product['type_label'] ?? ''),
                    'cpu_display' => (string) ($product['cpu_display'] ?? ''),
                    'memory_display' => (string) ($product['memory_display'] ?? ''),
                    'stock' => (string) ($product['stock'] ?? ''),
                    'auto_setup' => (string) ($product['auto_setup'] ?? ''),
                    // 以下四项此前只下发给前端、没有进正文快照：
                    // 商品描述与价格表是页面独有内容的主体，同分类配置是天然内链。
                    'remark' => (string) ($product['remark'] ?? ''),
                    // 商品描述 HTML 才是真正的独有正文来源：生产 765 个在售商品里
                    // 758 个填了它（带宽/防御/线路/流量/优惠），此前完全没进快照。
                    'description_html' => $this->productDescriptionHtml($productId),
                    'pricing_entries' => $product['pricing_entries'] ?? [],
                    'siblings' => $product['siblings'] ?? [],
                    'config_options' => $product['config_options'] ?? [],
                    'canonical' => $canonicalPath,
                ],
            ];
        }

        if (count($segments) > 1) {
            return $this->categoryPage($segments);
        }

        return [
            'type' => 'products',
            // 与前端路由 meta（locales 的 seo.products.*）保持同一文案：
            // 服务端先把标题写进 HTML，客户端接管后又会按路由 meta 重写，
            // 两边不一致时同一 URL 会出现两个标题。
            'title' => '商品与服务',
            'description' => '浏览云服务器、独立服务器、云电脑与 IDC 商品方案。',
            'keywords' => '产品,云服务器,独立服务器,高防服务器,云电脑',
            'canonical' => '/products',
            'robots' => '',
            'data' => [
                'types' => $this->siteProductReadService->productTypes()['list'] ?? [],
                'groups' => $this->siteProductReadService->productGroups()['list'] ?? [],
                'products' => $this->catalogProductLinks(),
            ],
        ];
    }

    /**
     * 分类浏览页：/products/{typeSlug}、/products/{typeSlug}/{二级}、/products/{typeSlug}/{二级}/{三级}。
     *
     * 这些是用户从导航进来就会落在的分类地址，也是「香港高防 CDN」「美国虚拟主机」这类
     * 分类词的天然落地页。此前服务端渲染不了，只能给 SPA 壳 + noindex，等于整片分类词
     * 直接放弃；现在按分组数据渲染面包屑、子分类入口与商品清单（商品一律链到四段规范地址）。
     *
     * @param  array<int, string>  $segments
     * @return array<string, mixed>|null null 表示这条路径不是有效分类页（由上游落 404）
     */
    private function categoryPage(array $segments): ?array
    {
        $depth = count($segments);
        if ($depth < 2 || $depth > 4) {
            return null;
        }

        $type = $this->findSiteProductType(strtolower(trim((string) $segments[1])));
        if ($type === null) {
            return null;
        }

        $typeSlug = trim((string) ($type['slug'] ?? ''));
        if ($typeSlug === '') {
            $typeSlug = (string) ($type['value'] ?? '');
        }
        if ($typeSlug === '') {
            return null;
        }

        $typeLabel = trim((string) ($type['product_type_label'] ?? $type['label'] ?? ''));
        if ($typeLabel === '') {
            $typeLabel = $typeSlug;
        }

        $breadcrumb = [
            ['label' => '产品与服务', 'href' => '/products'],
            ['label' => $typeLabel, 'href' => "/products/{$typeSlug}"],
        ];
        $subGroups = [];
        $cards = [];
        $heading = $typeLabel;
        $summary = trim((string) ($type['product_type_label'] ?? ''));
        $canonical = "/products/{$typeSlug}";
        $title = "{$typeLabel} 全部配置与价格";

        // 一级：类型页 —— 列出该类型下的二级分组
        if ($depth === 2) {
            foreach ((array) ($this->siteProductReadService->productGroups((string) ($type['value'] ?? ''))['list'] ?? []) as $group) {
                if (! is_array($group) || (int) ($group['id'] ?? 0) <= 0) {
                    continue;
                }
                $subGroups[] = [
                    'name' => trim((string) ($group['name'] ?? '')),
                    'href' => "/products/{$typeSlug}/".(int) $group['id'],
                    // 二级分组下发的在售数叫 product_count（不是 child_product_count，
                    // 后者是 SQL 里的别名、transform 之后改名了）
                    'count' => (int) ($group['product_count'] ?? 0),
                ];
            }

            if ($subGroups === []) {
                return null;
            }

            // 类型页也要给出商品清单：用户点进某个类型就是想看这一类的全部配置，
            // 只有子分类入口的页面在搜索结果里几乎没有价值。
            foreach ((array) ($this->siteProductReadService->productGroups((string) ($type['value'] ?? ''))['list'] ?? []) as $group) {
                $groupId = is_array($group) ? (int) ($group['id'] ?? 0) : 0;
                if ($groupId <= 0) {
                    continue;
                }
                foreach ((array) ($this->siteProductReadService->groupCatalog($groupId)['items_by_group'] ?? []) as $bucket) {
                    foreach ((array) ($bucket['products'] ?? []) as $card) {
                        if (is_array($card)) {
                            $cards[] = $card;
                        }
                    }
                }
            }
        }

        // 二级 / 三级：按分组渲染
        if ($depth >= 3) {
            $groupId = (int) $segments[2];
            $group = null;
            foreach ((array) ($this->siteProductReadService->productGroups((string) ($type['value'] ?? ''))['list'] ?? []) as $candidate) {
                if (is_array($candidate) && (int) ($candidate['id'] ?? 0) === $groupId) {
                    $group = $candidate;
                    break;
                }
            }

            if ($group === null) {
                return null;
            }

            $groupName = trim((string) ($group['name'] ?? ''));
            $groupDescription = trim((string) ($group['description'] ?? ''));
            $canonical = "/products/{$typeSlug}/{$groupId}";
            $heading = $groupName !== '' ? $groupName : $typeLabel;
            $summary = $groupDescription;
            $breadcrumb[] = ['label' => $heading, 'href' => $canonical];
            $title = "{$heading} - {$typeLabel} 配置与价格";

            $catalog = $this->siteProductReadService->groupCatalog($groupId);
            $children = (array) ($catalog['children'] ?? []);
            // items_by_group 是**列表**（每项带 effective_product_group_id），不是以分组 ID
            // 为键的字典——直接按 ID 下标取值会永远取不到商品。这里先按分组 ID 建索引。
            $itemsByGroup = [];
            foreach ((array) ($catalog['items_by_group'] ?? []) as $bucket) {
                if (! is_array($bucket)) {
                    continue;
                }
                $bucketKey = (int) ($bucket['effective_product_group_id'] ?? 0);
                if ($bucketKey > 0) {
                    $itemsByGroup[$bucketKey] = $bucket;
                }
            }
            $childId = $depth === 4 ? (int) $segments[3] : 0;

            if ($childId > 0) {
                $child = null;
                foreach ($children as $candidate) {
                    if (is_array($candidate) && (int) ($candidate['id'] ?? 0) === $childId) {
                        $child = $candidate;
                        break;
                    }
                }

                if ($child === null) {
                    return null;
                }

                $childName = trim((string) ($child['name'] ?? ''));
                $canonical = "/products/{$typeSlug}/{$groupId}/{$childId}";
                $heading = $childName !== '' ? $childName : $heading;
                $summary = trim((string) ($child['description'] ?? '')) ?: $summary;
                $breadcrumb[] = ['label' => $heading, 'href' => $canonical];
                $title = "{$heading} - {$groupName} 配置与价格";
                $cards = (array) ($itemsByGroup[$childId]['products'] ?? []);
            } else {
                foreach ($children as $candidate) {
                    if (! is_array($candidate) || (int) ($candidate['id'] ?? 0) <= 0) {
                        continue;
                    }
                    $subGroups[] = [
                        'name' => trim((string) ($candidate['name'] ?? '')),
                        'href' => "/products/{$typeSlug}/{$groupId}/".(int) $candidate['id'],
                        'count' => (int) ($candidate['product_count'] ?? 0),
                    ];
                }
                // 二级页的商品是该分组下所有三级分组的合集（与选购页目录一致）
                foreach ($itemsByGroup as $bucket) {
                    foreach ((array) ($bucket['products'] ?? []) as $card) {
                        if (is_array($card)) {
                            $cards[] = $card;
                        }
                    }
                }
            }
        }

        $productLinks = $this->categoryProductLinks($cards);
        $count = count($productLinks);
        $description = $summary !== ''
            ? $summary
            : "{$heading}全部配置与价格，共 {$count} 款在售，支持在线下单与自动交付。";
        $keywords = implode(',', array_values(array_filter([
            $heading,
            $typeLabel,
            ...array_slice(array_column($subGroups, 'name'), 0, 6),
        ])));

        return [
            'type' => 'category',
            'title' => $title,
            'description' => $description,
            'keywords' => $keywords,
            'canonical' => $canonical,
            'robots' => '',
            'data' => [
                'heading' => $heading,
                'type_label' => $typeLabel,
                'breadcrumb' => $breadcrumb,
                'sub_groups' => $subGroups,
                'products' => $productLinks,
            ],
        ];
    }

    /**
     * 分类页的商品卡片 → 带规范地址的链接项。
     *
     * @param  array<int, mixed>  $cards  siteProductsByGroupIds 下发的卡片载荷
     * @return array<int, array{id: int, name: string, path: string, price: string}>
     */
    private function categoryProductLinks(array $cards): array
    {
        $ids = [];
        foreach ($cards as $card) {
            $id = is_array($card) ? (int) ($card['id'] ?? 0) : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $paths = $this->productCanonicalPaths($ids);
        $links = [];

        foreach ($cards as $card) {
            if (! is_array($card)) {
                continue;
            }
            $id = (int) ($card['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $name = trim((string) ($card['combined_display_name'] ?? $card['display_name'] ?? $card['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $links[] = [
                'id' => $id,
                'name' => $name,
                'path' => $paths[$id] ?? "/products/{$id}",
                'price' => (string) ($card['primary_price'] ?? ''),
            ];
        }

        return $links;
    }

    /**
     * 按路径段里的类型标识找商品类型：slug 优先，兼容旧 code（vps / type_xo7hkf）。
     *
     * @return array<string, mixed>|null
     */
    private function findSiteProductType(string $segment): ?array
    {
        if ($segment === '') {
            return null;
        }

        $types = (array) ($this->siteProductReadService->productTypes()['list'] ?? []);
        foreach (['slug', 'value', 'code'] as $key) {
            foreach ($types as $type) {
                if (is_array($type) && strtolower(trim((string) ($type[$key] ?? ''))) === $segment) {
                    return $type;
                }
            }
        }

        return null;
    }

    /**
     * 从 /products[...] 的路径段里取商品 ID：末段是数字就认它。
     *
     * 两段 /products/{id}、三段旧深链 /products/{type}/{group}/{id}、
     * 四段 /products/{type}/{group}/{child}/{id} 都以末段数字为准。
     * 没有数字结尾（目录页 /products、浏览地址 /products/{typeSlug}）返回 0。
     *
     * @param  array<int, string>  $segments
     */
    private function resolveProductIdFromSegments(array $segments): int
    {
        if (count($segments) < 2) {
            return 0;
        }

        $last = (string) end($segments);

        return ctype_digit($last) ? (int) $last : 0;
    }

    /**
     * 分类页的规范地址清单（类型 / 二级 / 三级），只含有在售商品的分组。
     *
     * 判空靠分组自带的计数（child_product_count / product_count）：空分组页面会
     * 被 categoryPage 判成 404，写进 sitemap 就是给自己制造抓取错误。
     *
     * @return array<int, string>
     */
    private function categoryCanonicalPaths(): array
    {
        $paths = [];

        foreach ((array) ($this->siteProductReadService->productTypes()['list'] ?? []) as $type) {
            if (! is_array($type)) {
                continue;
            }

            $typeSlug = trim((string) ($type['slug'] ?? ''));
            if ($typeSlug === '') {
                $typeSlug = (string) ($type['value'] ?? '');
            }
            if ($typeSlug === '') {
                continue;
            }

            $groups = (array) ($this->siteProductReadService->productGroups((string) ($type['value'] ?? ''))['list'] ?? []);
            $typeHasProducts = false;
            foreach ($groups as $group) {
                // 二级分组的在售数在接口里叫 product_count（child_product_count 只是 SQL 别名，
                // transform 之后改名了；用旧名会永远判成 0，整批分类页都进不了 sitemap）
                if (is_array($group) && (int) ($group['product_count'] ?? 0) > 0) {
                    $typeHasProducts = true;
                    break;
                }
            }

            if (! $typeHasProducts) {
                continue;
            }

            $paths[] = "/products/{$typeSlug}";

            foreach ($groups as $group) {
                if (! is_array($group)) {
                    continue;
                }
                $groupId = (int) ($group['id'] ?? 0);
                if ($groupId <= 0 || (int) ($group['product_count'] ?? 0) <= 0) {
                    continue;
                }

                $paths[] = "/products/{$typeSlug}/{$groupId}";

                foreach ((array) ($this->siteProductReadService->childGroups($groupId)['list'] ?? []) as $child) {
                    if (! is_array($child)) {
                        continue;
                    }
                    $childId = (int) ($child['id'] ?? 0);
                    if ($childId > 0 && (int) ($child['product_count'] ?? 0) > 0) {
                        $paths[] = "/products/{$typeSlug}/{$groupId}/{$childId}";
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * 商品的规范地址：/products/{类型 slug}/{二级 ID}/{三级 ID}/{商品 ID}。
     *
     * 与前端 utils/productRoute.js 的 buildWebsiteProductPath 同一口径：类型段优先 slug、
     * 缺失回落 code；分组层级缺失时退回更短的地址（存量数据可能缺层）。
     * sitemap、canonical、正文内链全部以这里为唯一出口。
     *
     * @param  array<int, int|string>  $productIds
     * @return array<int, string> 商品 ID => 路径
     */
    private function productCanonicalPaths(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $rows = DB::table('products as p')
            ->leftJoin('third_product_groups as t', 't.id', '=', 'p.product_group_id')
            ->leftJoin('second_product_groups as s', 's.id', '=', 't.second_product_group_id')
            ->leftJoin('first_product_groups as f', 'f.id', '=', 's.first_product_group_id')
            ->whereIn('p.id', $ids)
            ->get(['p.id', 't.id as third_id', 's.id as second_id', 'f.slug as first_slug', 'f.code as first_code']);

        $paths = [];

        foreach ($rows as $row) {
            $paths[(int) $row->id] = $this->buildProductCanonicalPath(
                (int) $row->id,
                (string) ($row->first_slug ?: $row->first_code ?: ''),
                (int) ($row->second_id ?? 0),
                (int) ($row->third_id ?? 0),
            );
        }

        return $paths;
    }

    private function buildProductCanonicalPath(int $productId, string $typeSegment, int $secondId, int $thirdId): string
    {
        return ProductCanonicalPath::of($productId, $typeSegment, $secondId, $thirdId);
    }

    /**
     * 目录页可链接的在售商品。
     *
     * 用户在 /products 上看到的是带名称与价格的商品卡片，而渲染快照此前只有分组名与数量，
     * 等于「爬虫看到的比用户少」，目录页也成了没有出口的死胡同。
     *
     * 只取 `custom_display_name`：生产 `products` 表没有 `name` 列（显示名由
     * ProductDisplayNameResolver 结合规格生成），而 765 个在售商品的自定义显示名全都有值。
     * 逐个走完整显示名解析代价过高，这里只做链接清单，故直接取该列，空值跳过。
     *
     * @return array<int, array{id: int, name: string, price: string, path: string}>
     */
    private function catalogProductLinks(int $limit = 120): array
    {
        $visibleProductTypes = ProductType::visibleValues();
        if ($visibleProductTypes === []) {
            return [];
        }

        $links = Product::query()
            ->onSale()
            ->whereNotNull('product_group_id')
            ->withVisibleProductGroupPath($visibleProductTypes)
            ->whereNotNull('custom_display_name')
            ->where('custom_display_name', '<>', '')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'custom_display_name', 'pricing'])
            ->map(function (Product $product): array {
                $pricing = (array) ($product->pricing ?? []);
                $price = '';

                foreach ($pricing as $amount) {
                    if ((float) $amount > 0) {
                        $price = number_format((float) $amount, 2, '.', '');
                        break;
                    }
                }

                return [
                    'id' => (int) $product->id,
                    'name' => trim((string) $product->custom_display_name),
                    'price' => $price,
                ];
            })
            ->filter(fn (array $item): bool => $item['name'] !== '')
            ->values()
            ->all();

        // 内链要指向规范地址：目录页给出的 /products/{id} 会让爬虫多走一跳，且那条地址
        // 的 canonical 本来也指向四段地址，等于自己给自己制造重复入口。
        $paths = $this->productCanonicalPaths(array_column($links, 'id'));
        foreach ($links as $index => $item) {
            $links[$index]['path'] = $paths[$item['id']] ?? "/products/{$item['id']}";
        }

        return $links;
    }

    private function landingPage(string $slug): ?array
    {
        $page = SeoLandingPages::findByPath('/'.$slug);

        if ($page === null) {
            return null;
        }

        $groups = $this->siteProductReadService->productGroups()['list'] ?? [];

        return [
            'type' => 'landing',
            'title' => $page['title'],
            'description' => $page['description'],
            'keywords' => $page['keywords'],
            'canonical' => $page['path'],
            'robots' => '',
            'data' => [
                'landing' => $page,
                'groups' => $groups,
            ],
        ];
    }

    private function staticPage(string $type, string $title, string $description): array
    {
        return [
            'type' => $type,
            'title' => $title,
            'description' => $description,
            'keywords' => $type === 'about' ? '关于我们,IDC 服务' : $title,
            'canonical' => '/'.$type,
            'robots' => '',
            // slug 供 renderStaticBody 按页面给出对应的说明正文
            'slug' => $type,
            'data' => null,
        ];
    }

    private function articleListPage(string $type, string $title, string $description, string $articleType, array $segments): ?array
    {
        $articleId = isset($segments[1]) && ctype_digit($segments[1]) ? (int) $segments[1] : 0;

        if ($articleId > 0) {
            return $this->articleDetailPage($type, $articleType, $articleId);
        }

        $articles = $this->contentArticleService->publishedList($articleType, [], 50)->items();

        return [
            'type' => $type,
            'title' => $title,
            'description' => $description,
            'keywords' => $title,
            'canonical' => '/'.$type,
            'robots' => '',
            'data' => [
                'articles' => $this->transformArticles($articles),
            ],
        ];
    }

    private function articleDetailPage(string $type, string $articleType, int $articleId): ?array
    {
        try {
            $article = $this->contentArticleService->publishedDetail($articleType, $articleId);
        } catch (\Throwable) {
            // 文章不存在/未发布：返回 null 让 render() 统一走品牌 404 壳。
            // 原先 abort(404) 会落到 Laravel 默认错误页（裸「Not Found」），
            // 与未知路径的品牌 noindex 404 壳不一致。
            return null;
        }

        $articleTitle = (string) $article->title;
        $summary = trim((string) $article->summary);
        $excerpt = $summary !== '' ? $summary : Str::limit(
            preg_replace('/\s+/u', ' ', strip_tags(Str::markdown((string) $article->content))),
            120,
            '...'
        );

        return [
            'type' => $type === 'notice_detail' ? 'notice_detail' : 'help_detail',
            'title' => $articleTitle,
            'description' => $excerpt,
            'keywords' => $articleTitle,
            'canonical' => '/'.$type.'/'.$articleId,
            'robots' => '',
            'data' => [
                'id' => (int) $article->id,
                'title' => $articleTitle,
                'summary' => $summary,
                'content_html' => $this->sanitizeHtml(Str::markdown((string) $article->content)),
                'publish_at' => optional($article->publish_at)?->toDateString(),
                'category' => (string) ($article->contentCategory?->name ?: $article->category_name ?: ''),
            ],
        ];
    }

    /**
     * 抓取前端构建产物 index.html 作为页面模板，带缓存。
     */
    private function fetchShellTemplate(): string
    {
        $url = (string) config('idc.seo.frontend_shell_url', 'http://frontends:8081/index.html');
        // 源码部署时 shell 就是同机文件，把 mtime 并入缓存键：前端重新构建后立刻生效，
        // 不必再等 shell_cache_ttl（默认 600 秒）自然过期——否则新构建的资源名最长要
        // 延迟 10 分钟才对外可见，期间页面会引用到已被删除的旧 chunk。
        $localPath = str_starts_with($url, 'file://') ? substr($url, 7) : null;
        $shellVersion = $localPath !== null && is_file($localPath) ? (string) filemtime($localPath) : 'remote';

        return Cache::remember(
            self::SHELL_CACHE_KEY.':'.$shellVersion,
            now()->addSeconds((int) config('idc.seo.shell_cache_ttl', 600)),
            function () use ($url, $localPath): string {
                $html = '';

                if ($localPath !== null) {
                    // 源码部署：直接读同机前端构建产物
                    $html = @file_get_contents($localPath);
                } else {
                    $response = Http::timeout(5)->get($url);
                    $html = $response->ok() ? $response->body() : '';
                }

                if (! is_string($html) || trim($html) === '') {
                    report(new \RuntimeException("SeoRenderService: 无法读取前端 shell 模板: {$url}"));

                    return $this->fallbackShell();
                }

                return $html;
            }
        );
    }

    /**
     * shell 读取失败时的最小回退模板（仅保证可响应，资源引用需随前端配置）。
     */
    private function fallbackShell(): string
    {
        $siteName = e($this->siteName());

        return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$siteName}</title>
</head>
<body>
<div id="app"></div>
</body>
</html>
HTML;
    }

    /**
     * 组装最终文档：替换 shell 的 head 与 #app 内容。
     */
    private function assembleDocument(string $shell, string $headBlock, string $bodyBlock): string
    {
        // 移除 shell 中原有的 title / 动态 meta / canonical / twitter 卡片，避免与注入的 head 冲突
        $shell = preg_replace('/<title>.*?<\/title>/is', '', $shell);
        $shell = preg_replace('/\s*<meta\s+name="(?:description|keywords|author|robots|twitter:[^"]*)"[^>]*\/?>\s*/i', '', $shell);
        $shell = preg_replace('/\s*<meta\s+property="(?:og|twitter):[^"]*"[^>]*\/?>\s*/i', '', $shell);
        $shell = preg_replace('/\s*<link\s+rel="canonical"[^>]*\/?>\s*/i', '', $shell);

        // 在 </head> 前注入动态 head 块（使用回调避免 head 内容中的 $ 被替换解析）
        $shell = preg_replace_callback(
            '/<\/head>/i',
            static fn (array $matches): string => $headBlock."\n</head>",
            $shell,
            1
        );

        // 站点配置注入：把 site_name / site_logo / site_favicon 挂到 window，
        // 前端 store 与结构化数据在首帧就能拿到真实品牌，不会闪默认值。
        // 数据来自 settings 表，必须 JSON 编码后再内联，防止字符串里的
        // </script> 或引号破坏 HTML 结构。
        $siteConfig = SiteConfigPayload::payload();
        $siteUrl = $this->siteUrl();
        $bootstrap = json_encode(
            [
                'site_name' => $this->siteName($siteConfig),
                'site_logo' => $this->absoluteAssetUrl($siteUrl, (string) ($siteConfig['site_logo'] ?? '')),
                'site_favicon' => $this->absoluteAssetUrl($siteUrl, (string) ($siteConfig['site_favicon'] ?? '')),
                'icp_record' => (string) ($siteConfig['icp_record'] ?? ''),
                'icp_record_url' => (string) ($siteConfig['icp_record_url'] ?? ''),
                'public_security_record' => (string) ($siteConfig['public_security_record'] ?? ''),
                'public_security_record_url' => (string) ($siteConfig['public_security_record_url'] ?? ''),
                'value_added_license' => (string) ($siteConfig['value_added_license'] ?? ''),
                'brand_primary_color' => (string) $siteConfig['brand_primary_color'],
                'brand_radius' => (string) $siteConfig['brand_radius'],
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        );

        // 品牌 CSS 变量必须和站点配置一起、进到 head 里最靠前的位置：
        // 它是 :root 覆盖，与框架样式表的先后无关，插在任何脚本之前即可生效，
        // 从而保证首屏就是品牌色，不会先闪一下编译期默认色。
        $brandStyle = BrandThemeTokens::styleTag(
            (string) $siteConfig['brand_primary_color'],
            (int) $siteConfig['brand_radius'],
        );

        $bootstrapScript = $brandStyle."\n".'<script>window.__CW_SITE_CONFIG__='.$bootstrap.';</script>';

        $shell = preg_replace_callback(
            '/<script type="module"/i',
            static fn (array $matches): string => $bootstrapScript."\n".$matches[0],
            $shell,
            1
        );

        if (! str_contains($shell, $bootstrapScript)) {
            // shell 模型里没有 module script（回退模板），直接追加到 head 末尾
            $shell = preg_replace_callback(
                '/<\/head>/i',
                static fn (array $matches): string => $bootstrapScript."\n</head>",
                $shell,
                1
            );
        }

        // 站长在后台配置的统计代码：完整 <script>…</script> 片段原样插入 head。
        // 这是「入库即净化」不变量的显式例外——写入端只有 SETTINGS_MANAGE 能过，
        // 且该键不走 strip_tags（UpdateSettingsRequest::RAW_CODE_KEYS），内容必须
        // 原样执行，转义或消毒都会让统计失效。basic 组保存时 bump 内容版本，
        // 页面缓存立即失效，改代码不用等 TTL。
        $analyticsCode = trim((string) Setting::getValue('basic', 'analytics_head_code', ''));
        if ($analyticsCode !== '') {
            // meta 标记是「已注入」约定：SPA 兜底路径的运行时通道（shared/runtime/analytics.ts）
            // 看到它就跳过，保证统计只挂一次。
            $analyticsBlock = '<meta name="site-analytics" content="1">'."\n".$analyticsCode;

            $shell = preg_replace_callback(
                '/<script type="module"/i',
                static fn (array $matches): string => $analyticsBlock."\n".$matches[0],
                $shell,
                1
            );

            if (! str_contains($shell, 'site-analytics')) {
                // 与 bootstrap 同构：shell 里没有 module script（回退模板）时挂到 head 末尾
                $shell = preg_replace_callback(
                    '/<\/head>/i',
                    static fn (array $matches): string => $analyticsBlock."\n</head>",
                    $shell,
                    1
                );
            }
        }

        // 在 <div id="app"> 内填充正文快照；Vue 挂载时自动替换
        $shell = preg_replace_callback(
            '/(<div\s+id="app"[^>]*>)(\s*)(<\/div>)/i',
            static fn (array $matches): string => $matches[1].$bodyBlock.$matches[3],
            $shell,
            1
        );

        return $this->normalizeSplashSkeleton($shell);
    }

    /**
     * 归位首屏加载骨架（#app-splash）。
     *
     * 骨架是给「JS 还没跑起来」的浏览器看的占位动画，SEO 渲染产物里**必须保留**：
     * 正文快照直接塞在 <div id="app"> 里，一旦把骨架剥掉，真人在外部 CSS/JS 到位
     * 之前看到的就是一坨没有样式的标题与链接（左上角裸文字闪一下再进加载动画）。
     *
     * 但骨架的内联 <style> 留在 body 会被部分采集器当成正文文本——实测把 112 字节
     * 真实正文稀释成 6486 字节噪声。所以把样式搬进 head，body 只留无文字的骨架 DOM
     * （span 全空，aria 属性不计入正文）：既保住首屏观感，又不稀释正文。
     *
     * 不动 <div id="app"> 与模块脚本，Vue 挂载后照常接管并淡出骨架。
     */
    private function normalizeSplashSkeleton(string $html): string
    {
        // 骨架内联样式块：#app-splash 专属选择器，搬进 head 不影响层叠顺序
        if (preg_match('/<style[^>]*>(?:(?!<\/style>)[\s\S])*?#app-splash[\s\S]*?<\/style>/i', $html, $matches) === 1) {
            $styleBlock = $matches[0];
            $html = str_replace($styleBlock, '', $html);
            $html = preg_replace('/<\/head>/i', $styleBlock."\n</head>", $html, 1) ?? $html;
        }

        // 说明骨架用途的注释（含「初始加载骨架」「与首页真实结构同形」等描述）
        $html = preg_replace('/<!--(?:(?!-->)[\s\S])*?骨架(?:(?!-->)[\s\S])*?-->/u', '', $html);

        return (string) $html;
    }

    /**
     * 生成动态 head 块（title + meta + canonical + JSON-LD）。
     */
    private function renderHead(array $page): string
    {
        $config = SiteConfigPayload::payload();
        $siteName = $this->siteName($config);
        $siteUrl = $this->siteUrl();
        $canonical = $siteUrl.(($page['canonical'] ?? '/') === '/' ? '/' : rtrim('/'.ltrim((string) $page['canonical'], '/'), '/'));
        $logoUrl = $this->absoluteAssetUrl($siteUrl, (string) ($config['site_logo'] ?? ''));

        $pageTitle = (string) ($page['title'] ?? '');
        $fullTitle = $pageTitle !== ''
            ? (str_contains($pageTitle, $siteName) ? $pageTitle : $pageTitle.' - '.$siteName)
            : $siteName;

        $description = htmlspecialchars((string) ($page['description'] ?? ''), ENT_QUOTES, 'UTF-8');
        $keywords = htmlspecialchars((string) ($page['keywords'] ?? ''), ENT_QUOTES, 'UTF-8');
        $robots = (string) ($page['robots'] ?? '');
        $robotsTag = $robots !== '' ? "\n  <meta name=\"robots\" content=\"".htmlspecialchars($robots, ENT_QUOTES, 'UTF-8').'" />' : '';

        $head = '<title>'.htmlspecialchars($fullTitle, ENT_QUOTES, 'UTF-8')."</title>\n";
        $head .= '  <meta name="description" content="'.$description."\" />\n";
        $head .= '  <meta name="keywords" content="'.$keywords."\" />\n";
        $head .= '  <meta name="author" content="'.htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8')."\" />\n";
        $head .= '  <link rel="canonical" href="'.$canonical."\" />\n";
        // 文章详情给 og:type=article，其余页面保持 website
        $ogType = in_array($page['type'], ['notice_detail', 'help_detail'], true) ? 'article' : 'website';
        $head .= '  <meta property="og:type" content="'.$ogType."\" />\n";
        $head .= '  <meta property="og:site_name" content="'.htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8')."\" />\n";
        $head .= '  <meta property="og:locale" content="zh_CN" />'."\n";
        $head .= '  <meta property="og:title" content="'.htmlspecialchars($fullTitle, ENT_QUOTES, 'UTF-8')."\" />\n";
        $head .= '  <meta property="og:description" content="'.$description."\" />\n";
        $head .= '  <meta property="og:url" content="'.$canonical."\" />\n";
        if ($logoUrl !== '') {
            $head .= '  <meta property="og:image" content="'.$logoUrl."\" />\n";
        }
        $head .= '  <meta name="twitter:card" content="summary_large_image" />'."\n";
        $head .= '  <meta name="twitter:title" content="'.htmlspecialchars($fullTitle, ENT_QUOTES, 'UTF-8')."\" />\n";
        $head .= '  <meta name="twitter:description" content="'.$description."\" />\n";
        if ($logoUrl !== '') {
            $head .= '  <meta name="twitter:image" content="'.$logoUrl."\" />\n";
        }
        $head .= $robotsTag;

        $structured = $this->structuredData($page, $config, $siteName, $siteUrl, $canonical, $logoUrl);
        if ($structured !== []) {
            // JSON-LD 内嵌在 <script> 里，值中的 </script> 会直接截断脚本块并让后续内容
            // 作为 HTML 解析——站点名、文章标题摘要、商品名都是后台可编辑内容，等于给了
            // 一条存储型 XSS 通道。JSON_UNESCAPED_SLASHES 恰好关掉了 `/` → `\/` 这层默认
            // 保护，必须去掉；再叠加 JSON_HEX_TAG 把 `<` `>` 转成 < > 双保险。
            $head .= "\n".'  <script type="application/ld+json">'
                .json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)
                .'</script>';
        }

        return $head;
    }

    /**
     * 生成页面正文快照（语义化 HTML，爬虫可直接读取）。
     */
    private function renderBody(array $page): string
    {
        return match ($page['type']) {
            'home' => $this->renderHomeBody($page['data'] ?? []),
            'products' => $this->renderProductsBody($page['data'] ?? []),
            'landing' => $this->renderLandingBody($page['data'] ?? []),
            'notices', 'help' => $this->renderArticleListBody($page['type'], $page['title'], $page['data']['articles'] ?? []),
            'notice_detail', 'help_detail' => $this->renderArticleDetailBody($page['data'] ?? []),
            'product_detail' => $this->renderProductDetailBody($page['data'] ?? []),
            'category' => $this->renderCategoryBody($page['data'] ?? []),
            default => $this->renderStaticBody($page),
        };
    }

    /**
     * 分类页正文快照：面包屑 + 子分类入口 + 商品清单。
     *
     * 分类页的价值就在「有哪些子分类」和「这一分类下有哪些商品、各多少钱」，
     * 所以两组链接都要给全，且一律指向规范地址（商品是四段地址）。
     */
    private function renderCategoryBody(array $data): string
    {
        $heading = (string) ($data['heading'] ?? '');
        $typeLabel = (string) ($data['type_label'] ?? '');
        $breadcrumb = (array) ($data['breadcrumb'] ?? []);
        $subGroups = (array) ($data['sub_groups'] ?? []);
        $products = (array) ($data['products'] ?? []);

        $html = '<article class="seo-content">';

        if ($breadcrumb !== []) {
            $html .= '<nav><ol class="seo-breadcrumb">';
            foreach ($breadcrumb as $crumb) {
                $label = (string) ($crumb['label'] ?? '');
                $href = (string) ($crumb['href'] ?? '');
                if ($label === '') {
                    continue;
                }
                $html .= '<li>'.($href !== '' ? '<a href="'.e($href).'">'.e($label).'</a>' : e($label)).'</li>';
            }
            $html .= '</ol></nav>';
        }

        $html .= '<header><h1>'.e($heading !== '' ? $heading : $typeLabel).'</h1>';
        if ($typeLabel !== '' && $typeLabel !== $heading) {
            $html .= '<p>'.e($typeLabel).'分类下的全部配置与实时价格，支持在线下单与自动交付。</p>';
        }
        $html .= '</header>';

        if ($subGroups !== []) {
            $html .= '<section><h2>子分类</h2><ul>';
            foreach ($subGroups as $group) {
                $name = (string) ($group['name'] ?? '');
                $href = (string) ($group['href'] ?? '');
                if ($name === '' || $href === '') {
                    continue;
                }
                $count = (int) ($group['count'] ?? 0);
                $html .= '<li><a href="'.e($href).'">'.e($name).'</a>'
                    .($count > 0 ? '（'.$count.' 款配置）' : '').'</li>';
            }
            $html .= '</ul></section>';
        }

        if ($products !== []) {
            $html .= '<section><h2>在售配置</h2><ul>';
            foreach ($products as $item) {
                $name = (string) ($item['name'] ?? '');
                $href = (string) ($item['path'] ?? '');
                if ($name === '' || $href === '') {
                    continue;
                }
                $price = (string) ($item['price'] ?? '');
                $html .= '<li><a href="'.e($href).'">'.e($name).'</a>'
                    .($price !== '' ? '：'.e($price).' 元起' : '').'</li>';
            }
            $html .= '</ul></section>';
        }

        return $html.'</article>';
    }

    private function renderHomeBody(array $data): string
    {
        $siteName = $this->siteName();
        $html = '<article class="seo-content">';
        // 站点名来自 settings 表（后台可编辑且写入端不做消毒），必须转义后再拼进 HTML
        $html .= '<header><h1>'.e($siteName).' - 云服务器与 IDC 服务平台</h1>';
        $html .= '<p>提供云服务器、独立服务器、高防服务器、云电脑等产品，覆盖香港、美国与国内多地节点。</p></header>';

        $groups = $data['root_groups'] ?? [];
        if ($groups !== []) {
            $html .= '<section><h2>产品与方案</h2><ul>';
            foreach (array_slice($groups, 0, 12) as $group) {
                $name = (string) ($group['name'] ?? '');
                $slogan = (string) ($group['slogan'] ?? '');
                if ($name === '') {
                    continue;
                }
                $html .= '<li><strong>'.e($name).'</strong>'.($slogan !== '' ? '：'.e($slogan) : '').'</li>';
            }
            $html .= '</ul></section>';
        }

        $notices = $data['notices'] ?? [];
        if ($notices !== []) {
            $html .= '<section><h2>最新公告</h2><ul>';
            foreach (array_slice($notices, 0, 8) as $notice) {
                $title = (string) ($notice['title'] ?? '');
                $id = (int) ($notice['id'] ?? 0);
                if ($title === '' || $id <= 0) {
                    continue;
                }
                $html .= '<li><a href="/notices/'.$id.'">'.e($title).'</a>'
                    .($notice['publish_at'] ?? '' ? '（'.e((string) $notice['publish_at']).'）' : '').'</li>';
            }
            $html .= '</ul></section>';
        }

        $helps = $data['help_articles'] ?? [];
        if ($helps !== []) {
            $html .= '<section><h2>帮助文档</h2><ul>';
            foreach (array_slice($helps, 0, 6) as $help) {
                $title = (string) ($help['title'] ?? '');
                $id = (int) ($help['id'] ?? 0);
                if ($title === '' || $id <= 0) {
                    continue;
                }
                $html .= '<li><a href="/help/'.$id.'">'.e($title).'</a></li>';
            }
            $html .= '</ul></section>';
        }

        return $html.'</article>';
    }

    private function renderProductsBody(array $data): string
    {
        $html = '<article class="seo-content">';
        $html .= '<header><h1>产品与服务</h1>';
        $html .= '<p>'.e($this->siteName()).'提供云服务器、独立服务器、高防服务器、云电脑等 IDC 产品方案。</p></header>';

        $groups = $data['groups'] ?? [];
        if ($groups !== []) {
            $html .= '<section><h2>产品分类</h2><ul>';
            foreach (array_slice($groups, 0, 30) as $group) {
                $name = (string) ($group['name'] ?? '');
                $slogan = (string) ($group['slogan'] ?? '');
                $count = (int) ($group['product_count'] ?? 0);
                if ($name === '') {
                    continue;
                }
                $html .= '<li><strong>'.e($name).'</strong>'.($slogan !== '' ? '：'.e($slogan) : '')
                    .($count > 0 ? '（'.$count.' 款配置）' : '').'</li>';
            }
            $html .= '</ul></section>';
        }

        // 商品链接清单：用户在目录页看到的是带名称与价格的卡片，
        // 快照此前只有分组名与数量，目录页没有任何指向商品页的出口。
        $products = $data['products'] ?? [];
        if ($products !== []) {
            $html .= '<section><h2>在售配置</h2><ul>';
            foreach ($products as $item) {
                $productId = (int) ($item['id'] ?? 0);
                $productName = (string) ($item['name'] ?? '');
                if ($productId <= 0 || $productName === '') {
                    continue;
                }
                $price = (string) ($item['price'] ?? '');
                $href = (string) ($item['path'] ?? '');
                $html .= '<li><a href="'.e($href !== '' ? $href : "/products/{$productId}").'">'.e($productName).'</a>'
                    .($price !== '' ? '：'.e($price).' 元起' : '').'</li>';
            }
            $html .= '</ul></section>';
        }

        return $html.'</article>';
    }

    private function renderLandingBody(array $data): string
    {
        $landing = $data['landing'] ?? [];
        $heroTitle = (string) ($landing['hero_title'] ?? '');
        $heroSummary = (string) ($landing['hero_summary'] ?? '');
        $keyword = (string) ($landing['keyword'] ?? '');

        $html = '<article class="seo-content">';
        $html .= '<header><h1>'.e($heroTitle !== '' ? $heroTitle : $keyword).'</h1>';
        $html .= '<p>'.e($heroSummary).'</p></header>';

        $groups = $data['groups'] ?? [];
        if ($groups !== []) {
            // 分组名链到产品列表：落地页必须能把爬虫导向下一跳，
            // 只有纯文本分组名时，爬虫在这里找不到可继续抓取的链接。
            $html .= '<section><h2>'.e($keyword).'产品方案</h2><ul>';
            foreach (array_slice($groups, 0, 10) as $group) {
                $name = (string) ($group['name'] ?? '');
                $slogan = (string) ($group['slogan'] ?? '');
                if ($name === '') {
                    continue;
                }
                $html .= '<li><a href="/products">'.e($name).'</a>'
                    .($slogan !== '' ? '：'.e($slogan) : '').'</li>';
            }
            $html .= '</ul></section>';
        }

        // 无条件给出产品目录入口：落地页的职责是把地域/场景关键词导向可购买的商品页。
        // 依赖分组数据才输出链接时，一旦分组为空（新站/未上架）落地页就成了死胡同。
        $html .= '<section><h2>'.e($keyword).'可选配置</h2>'
            .'<p><a href="/products">查看'.e($keyword).'全部可选配置与实时价格</a>，'
            .'按 CPU、内存、带宽与硬盘需求选择合适的规格。</p></section>';

        // 按关键词生成的地域/场景说明：这是落地页与其它页面对比时的独有正文，
        // 也是这些页原本只有 302 字节的主要原因。
        $typeLabel = $keyword !== '' ? $keyword : $heroTitle;
        $siteName = $this->siteName();

        $html .= '<section><h2>为什么选择'.e($typeLabel).'</h2>';
        $html .= '<p>'.e($siteName).'在多地部署节点，可按业务所在地就近选择线路，降低访问延迟；'
            .'支持在线自助下单与自动交付，控制台可完成重启、重装、重置密码与流量查看。</p>';
        $html .= '<p>按周期计费，可按需调整配置与续费；遇到问题可通过工单获得技术支持。'
            .'面向需要抵御攻击的场景，可选择高防线路；面向跨境电商与外访业务，可选择优化回国线路。</p>';
        $html .= '</section>';

        $html .= '<section><h2>'.e($typeLabel).'常见问题</h2><dl>';
        $faqItems = [
            ['如何选择配置？', '按业务实际的 CPU、内存、带宽与硬盘需求选择；不确定时可以先选低配，后续在线升级。'],
            ['多久可以开通？', '自动交付的配置在支付成功后立即开通；需要人工审核的配置一般在工作时间内快速处理。'],
            ['支持哪些付款方式？', '支持余额支付与在线支付，具体可用渠道以结算页展示为准。'],
            ['可以续费吗？', '可以。续费后在原到期时间基础上顺延，业务不中断；到期未续费会暂停服务。'],
        ];
        foreach ($faqItems as [$question, $answer]) {
            $html .= '<dt>'.e($question).'</dt><dd>'.e($answer).'</dd>';
        }
        $html .= '</dl></section>';

        return $html.'</article>';
    }

    private function renderArticleListBody(string $linkPrefix, string $sectionTitle, array $articles): string
    {
        $html = '<article class="seo-content">';
        $html .= '<header><h1>'.e($sectionTitle).'</h1></header>';

        if ($articles === []) {
            return $html.'<p>暂无内容。</p></article>';
        }

        $html .= '<ul>';
        foreach ($articles as $article) {
            $title = (string) ($article['title'] ?? '');
            $id = (int) ($article['id'] ?? 0);
            $summary = (string) ($article['summary'] ?? '');
            if ($title === '' || $id <= 0) {
                continue;
            }
            $html .= '<li><h2><a href="/'.e($linkPrefix).'/'.$id.'">'.e($title).'</a></h2>'
                .($article['publish_at'] ?? '' ? '<time>'.e((string) $article['publish_at']).'</time>' : '')
                .($summary !== '' ? '<p>'.e($summary).'</p>' : '').'</li>';
        }
        $html .= '</ul>';

        return $html.'</article>';
    }

    private function renderArticleDetailBody(array $data): string
    {
        $html = '<article class="seo-content">';
        $html .= '<header><h1>'.e((string) ($data['title'] ?? '')).'</h1>';
        if (! empty($data['publish_at'])) {
            $html .= '<time>'.e((string) $data['publish_at']).'</time>';
        }
        if (! empty($data['category'])) {
            $html .= '<p>分类：'.e((string) $data['category']).'</p>';
        }
        $html .= '</header>';
        $html .= '<div class="seo-content-body">'.(string) ($data['content_html'] ?? '').'</div>';

        return $html.'</article>';
    }

    private function renderProductDetailBody(array $data): string
    {
        $name = (string) ($data['name'] ?? '');
        $html = '<article class="seo-content">';

        // 面包屑内链：爬虫靠它发现分类层级，用户也能在无 JS 时导航
        $html .= $this->breadcrumbNav([
            ['label' => '首页', 'href' => '/'],
            ['label' => '产品与服务', 'href' => '/products'],
            ['label' => (string) ($data['group_full_name'] ?? $data['group_name'] ?? ''), 'href' => '/products'],
            ['label' => $name, 'href' => $data['canonical'] ?? ''],
        ]);

        $html .= '<header><h1>'.e($name).'</h1>';
        if (! empty($data['group_name'])) {
            $html .= '<p>'.e((string) $data['group_name']).'</p>';
        }
        if (! empty($data['spec'])) {
            $html .= '<p>规格：'.e((string) $data['spec']).'</p>';
        }
        if (! empty($data['price'])) {
            $html .= '<p>参考价格：'.e((string) $data['price']).' 元/'.e((string) ($data['cycle'] ?: '月')).'</p>';
        }
        $html .= '</header>';

        $slogan = (string) ($data['group_slogan'] ?? '');
        if ($slogan !== '') {
            $html .= '<p>'.e($slogan).'</p>';
        }

        // 商品自带描述：店铺通常在这里写适用场景与卖点，是最有价值的独有正文
        $remark = (string) ($data['remark'] ?? '');
        if ($remark !== '') {
            $html .= '<section><h2>商品介绍</h2>';
            foreach (preg_split('/\r\n|\r|\n/', $remark) ?: [] as $paragraph) {
                $paragraph = trim($paragraph);
                if ($paragraph !== '') {
                    $html .= '<p>'.e($paragraph).'</p>';
                }
            }
            $html .= '</section>';
        }

        // 商品描述 HTML：页面上用户看到的主体内容，通常写带宽、防御、线路、流量与优惠。
        // 已过 RichHtmlSanitizer（标签+属性+协议三层白名单），可以安全直出。
        $descriptionHtml = (string) ($data['description_html'] ?? '');
        if ($descriptionHtml !== '') {
            $html .= '<section><h2>商品详情</h2>'.$descriptionHtml.'</section>';
        }

        // 规格参数表：把页面卡片上能看到的结构化信息落成文字，爬虫才有内容可读。
        // 「交付方式」一定有值，所以过滤后必然非空，不需要再判空。
        $rows = array_values(array_filter([
            ['处理器', (string) ($data['cpu_display'] ?? '')],
            ['内存', (string) ($data['memory_display'] ?? '')],
            ['规格', (string) ($data['spec'] ?? '')],
            ['产品类型', (string) ($data['type_label'] ?? '')],
            ['库存', (string) ($data['stock'] ?? '') !== '' ? (string) $data['stock'].' 台' : ''],
            ['交付方式', (string) ($data['auto_setup'] ?? '') === '1' ? '开通后自动交付' : '人工审核后交付'],
        ], static fn (array $row): bool => $row[1] !== ''));

        $html .= '<section><h2>规格参数</h2><table><tbody>';
        foreach ($rows as [$label, $value]) {
            $html .= '<tr><th scope="row">'.e($label).'</th><td>'.e($value).'</td></tr>';
        }
        $html .= '</tbody></table></section>';

        // 周期价格表：用户页面上也是这张表，正文里给出全文对 SEO 与「价格」类查询都关键
        $pricingEntries = $data['pricing_entries'] ?? [];
        if (is_array($pricingEntries) && $pricingEntries !== []) {
            $html .= '<section><h2>价格</h2><table><thead><tr><th scope="col">周期</th><th scope="col">价格</th></tr></thead><tbody>';
            foreach (array_slice($pricingEntries, 0, 12) as $entry) {
                $cycleLabel = (string) ($entry['cycle_label'] ?? $entry['cycle'] ?? '');
                $amount = (string) ($entry['amount_display'] ?? $entry['amount'] ?? '');
                if ($cycleLabel === '' || $amount === '') {
                    continue;
                }
                $html .= '<tr><td>'.e($cycleLabel).'</td><td>'.e($amount).' 元</td></tr>';
            }
            $html .= '</tbody></table></section>';
        }

        // 可配置项：让爬虫读到「这个产品能选什么」
        $configOptions = $data['config_options'] ?? [];
        if (is_array($configOptions) && $configOptions !== []) {
            $html .= '<section><h2>可选配置</h2><ul>';
            foreach (array_slice($configOptions, 0, 10) as $option) {
                if (! is_array($option)) {
                    continue;
                }
                $label = trim((string) ($option['name'] ?? $option['label'] ?? $option['title'] ?? ''));
                if ($label === '') {
                    continue;
                }
                $html .= '<li>'.e($label).'</li>';
            }
            $html .= '</ul></section>';
        }

        // 同分类其他配置：天然的内链与「相似商品」语义，直接把同组商品串起来
        $siblings = $data['siblings'] ?? [];
        if (is_array($siblings) && count($siblings) > 1) {
            // 内链同样用规范地址（四段），别让爬虫在 /products/{id} 与四段之间来回跳
            $siblingPaths = $this->productCanonicalPaths(
                array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), array_filter($siblings, 'is_array'))
            );
            $html .= '<section><h2>同分类其他配置</h2><ul>';
            foreach (array_slice($siblings, 0, 20) as $sibling) {
                if (! is_array($sibling)) {
                    continue;
                }
                $siblingId = (int) ($sibling['id'] ?? 0);
                if ($siblingId <= 0) {
                    continue;
                }
                $siblingName = (string) ($sibling['combined_display_name'] ?? $sibling['name'] ?? '');
                if ($siblingName === '') {
                    continue;
                }
                // 当前商品自己不重复列成链接
                if ($siblingId === (int) ($data['id'] ?? 0)) {
                    continue;
                }
                $siblingHref = $siblingPaths[$siblingId] ?? "/products/{$siblingId}";
                $html .= '<li><a href="'.e($siblingHref).'">'.e($siblingName).'</a></li>';
            }
            $html .= '</ul></section>';
        }

        $faq = $this->productFaq((string) ($data['type_label'] ?? ''), $name);
        if ($faq !== '') {
            $html .= $faq;
        }

        return $html.'</article>';
    }

    /**
     * 按产品类型生成常见问题。
     *
     * 这几十个字是**页面独有**内容里的一部分，也是「XX 怎么样 / 多少核」这类
     * 长尾查询通常命中的段落；同时 FAQ 结构能被搜索引擎结果页直接展示。
     */
    private function productFaq(string $typeLabel, string $productName): string
    {
        $type = $typeLabel !== '' ? $typeLabel : '云服务器';
        $name = $productName !== '' ? $productName : '本产品';

        $items = [
            [$name.' 可以随时续费吗？', '可以，'.$type.'支持在线续费，续费后在原到期时间基础上顺延，业务不中断。'],
            [$name.' 开通需要多久？', '自动交付的配置在支付成功后立即开通；需要人工审核的配置一般在工作时间内快速处理。'],
            ['支持哪些付款方式？', '支持余额支付与在线支付；具体可用渠道以结算页展示为准，付款后可在控制台查看账单。'],
            ['购买后如何管理？', '登录控制台即可查看实例状态、重装系统、重置密码、查看流量与账单，并可直接提交工单获得支持。'],
        ];

        $html = '<section><h2>常见问题</h2><dl>';
        foreach ($items as [$question, $answer]) {
            $html .= '<dt>'.e($question).'</dt><dd>'.e($answer).'</dd>';
        }

        return $html.'</dl></section>';
    }

    /**
     * 面包屑导航：空标签或空链接自动跳过，避免产生无意义的内链。
     *
     * @param  array<int, array{label: string, href: string}>  $items
     */
    private function breadcrumbNav(array $items): string
    {
        $parts = [];
        foreach ($items as $item) {
            // 调用方一律传齐 label 与 href，这里不必再兜 null
            $label = trim($item['label']);
            if ($label === '') {
                continue;
            }
            $href = trim($item['href']);
            $parts[] = $href !== ''
                ? '<li><a href="'.e($href).'">'.e($label).'</a></li>'
                : '<li>'.e($label).'</li>';
        }

        // 少于两段没有导航价值，不如不输出
        if (count($parts) < 2) {
            return '';
        }

        return '<nav aria-label="面包屑"><ol>'.implode('', $parts).'</ol></nav>';
    }

    /**
     * 取商品描述 HTML 并消毒后返回。
     *
     * 不放进 `siteProductDetail()` 的返回体：那是客户端 API 契约，
     * 为一个纯渲染用途加字段会把契约撑大。这里按主键取单列，
     * 详情页整体有 300s 缓存，多这一次轻查询可以接受。
     */
    private function productDescriptionHtml(int $productId): string
    {
        $html = (string) (Product::query()->whereKey($productId)->value('description') ?? '');

        return $html !== '' ? $this->sanitizeHtml($html) : '';
    }

    private function renderStaticBody(array $page): string
    {
        // 这几页原先只输出一句「内容由前端应用交互呈现」，对 SEO 是负资产：
        // 搜索引擎看到的是空页，等于宣告这几页没有内容。改为给出实际的说明正文。
        $slug = (string) ($page['slug'] ?? '');
        $title = (string) ($page['title'] ?? '');
        $siteName = $this->siteName();

        $sections = match ($slug) {
            'solutions' => [
                ['电商与大促', '活动爆发期的弹性扩容需求，按小时计费避免长期闲置成本；支持多节点分流，保障大促期间访问稳定性。'],
                ['游戏与游戏云', '低延迟网络与高主频实例，适配游戏服务端与联机加速；支持高防线路抵御常见攻击，保障开服稳定。'],
                ['企业建站与应用托管', '中小型网站、企业官网与内部系统托管，提供独立 IP、快照备份与一键重装，降低运维门槛。'],
                ['数据备份与灾备', '异地多节点部署，配合快照与备份策略，实现数据的多副本保存与快速恢复。'],
            ],
            'about' => [
                ['我们提供什么', $siteName.'提供云服务器、独立服务器、高防服务器与云电脑等 IDC 产品，覆盖香港、美国与国内多地节点。'],
                ['节点与网络', '多地域节点可选，线路包含 CN2 与优化回国线路，可按业务所在地区就近选择，降低访问延迟。'],
                ['交付与服务', '自助下单后自动交付，控制台可完成重启、重装、重置密码与流量查看；遇到问题可通过工单获得技术支持。'],
                ['合规与开源', '本平台基于 AGPL-3.0-or-later 许可的开源项目构建，源码获取方式与商业授权说明见开源版本页面。'],
            ],
            'open-source' => [
                ['开源许可', $siteName.'基于 AGPL-3.0-or-later 许可发布。通过本平台向用户提供服务时，需向这些用户提供对应的完整源码（含自身改动）。'],
                ['获取源码', '源码托管在公开仓库，可自行获取、部署与二次开发；商业闭源使用需另行取得商业授权。'],
                ['保留署名', '二次分发或提供服务时需保留许可证与版权声明，不得将本平台包装为自研产品对外宣传。'],
            ],
            'terms' => [
                ['服务内容', '本平台提供云服务器、独立服务器与相关 IDC 服务，具体规格、价格与计费周期以下单页面展示为准。'],
                ['账号与实名', '用户需保证注册信息真实有效，并按所在地法规完成实名认证；账号下的操作行为由账号持有人负责。'],
                ['付款与续费', '服务按所选周期计费，到期未续费将暂停服务；余额与账单明细可在控制台查询。'],
                ['使用限制', '禁止用于违法违规用途，包括但不限于攻击、诈骗、侵权内容分发；违规账号将被停止服务。'],
            ],
            'privacy' => [
                ['我们收集什么', '为提供服务，我们收集账号标识（手机号或邮箱）、登录记录、订单与账单信息，以及必要的实名校验信息。'],
                ['如何使用', '信息仅用于身份验证、服务交付、账单结算与安全风控，不会用于与服务无关的用途。'],
                ['如何保护', '密码以不可逆方式存储，敏感字段加密保存；访问控制按最小权限原则分配。'],
                ['你的权利', '你可以查询、更正账号资料，或申请注销账号；账单等法定留存信息按规定保留。'],
            ],
            default => [],
        };

        $html = '<article class="seo-content"><header><h1>'.e($title !== '' ? $title : $siteName).'</h1></header>';

        foreach ($sections as [$heading, $paragraph]) {
            $html .= '<section><h2>'.e($heading).'</h2><p>'.e($paragraph).'</p></section>';
        }

        if ($sections === []) {
            // 兜底仍给出可读正文，不再输出「内容由前端呈现」这种空话
            $html .= '<p>'.e($siteName).'提供云服务器、独立服务器、高防服务器与云电脑等 IDC 产品与服务。</p>';
        }

        return $html.'</article>';
    }

    /**
     * 生成 JSON-LD 结构化数据。
     *
     * @return array<int, array<string, mixed>>
     */
    private function structuredData(array $page, array $config, string $siteName, string $siteUrl, string $canonical, string $logoUrl): array
    {
        $organizationId = $siteUrl.'/#organization';
        $websiteId = $siteUrl.'/#website';
        $webpageId = $canonical.'#webpage';

        $organization = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            '@id' => $organizationId,
            'name' => $siteName,
            'url' => $siteUrl.'/',
            'logo' => $logoUrl !== '' ? $logoUrl : null,
        ];

        $website = [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            '@id' => $websiteId,
            'name' => $siteName,
            'url' => $siteUrl.'/',
            'inLanguage' => 'zh-CN',
            'publisher' => ['@id' => $organizationId],
        ];

        $webpage = [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            '@id' => $webpageId,
            'url' => $canonical,
            'name' => $siteName.(($page['title'] ?? '') !== '' ? ' - '.(string) $page['title'] : ''),
            'description' => (string) ($page['description'] ?? ''),
            'inLanguage' => 'zh-CN',
            'isPartOf' => ['@id' => $websiteId],
        ];

        $structured = array_filter([$organization, $website], fn (array $item) => ($item['logo'] ?? null) !== null);

        if ($page['type'] === 'landing') {
            $landing = $page['data']['landing'] ?? [];
            $webpage['@type'] = 'Service';
            $webpage['headline'] = (string) ($landing['hero_title'] ?? '');
            $webpage['keywords'] = (string) ($landing['keywords'] ?? '');
            $webpage['about'] = [
                '@type' => 'Service',
                'name' => (string) ($landing['keyword'] ?? ''),
                'description' => (string) ($landing['hero_summary'] ?? ''),
                'provider' => ['@id' => $organizationId],
            ];
        }

        if ($page['type'] === 'notice_detail' || $page['type'] === 'help_detail') {
            $article = $page['data'] ?? [];
            $webpage = [
                '@context' => 'https://schema.org',
                '@type' => 'Article',
                '@id' => $canonical.'#article',
                'url' => $canonical,
                'headline' => (string) ($article['title'] ?? ''),
                'description' => (string) ($article['summary'] ?? ''),
                'datePublished' => (string) ($article['publish_at'] ?? ''),
                'inLanguage' => 'zh-CN',
                'isPartOf' => ['@id' => $webpageId],
                'publisher' => ['@id' => $organizationId],
            ];
        }

        if ($page['type'] === 'product_detail') {
            $product = $page['data'] ?? [];
            $price = trim((string) ($product['price'] ?? ''));
            $webpage = [
                '@context' => 'https://schema.org',
                '@type' => 'Product',
                '@id' => $canonical.'#product',
                'url' => $canonical,
                'name' => (string) ($product['name'] ?? ''),
                'description' => (string) ($page['description'] ?? ''),
                'brand' => ['@type' => 'Brand', 'name' => $siteName],
            ];
            // 价格缺失时省略 offers：无效的空价 Offer 会被结构化数据校验判错
            if ($price !== '') {
                $webpage['offers'] = [
                    '@type' => 'Offer',
                    'url' => $canonical,
                    'price' => $price,
                    'priceCurrency' => 'CNY',
                    'availability' => 'https://schema.org/InStock',
                ];
            }
        }

        $structured[] = $webpage;

        $breadcrumb = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => '首页', 'item' => $siteUrl.'/'],
            ],
        ];

        $path = trim((string) ($page['canonical'] ?? ''), '/');
        if ($path !== '') {
            $breadcrumb['itemListElement'][] = [
                '@type' => 'ListItem',
                'position' => 2,
                'name' => (string) ($page['title'] ?? ''),
                'item' => $canonical,
            ];
        }
        $structured[] = $breadcrumb;

        return $structured;
    }

    private function buildSitemapXml(): string
    {
        $xml = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($this->sitemapEntries() as $url) {
            $xml .= '<url>'
                .'<loc>'.e((string) $url['loc']).'</loc>'
                .(isset($url['lastmod']) ? '<lastmod>'.e((string) $url['lastmod']).'</lastmod>' : '')
                .'<changefreq>'.e((string) $url['changefreq']).'</changefreq>'
                .'<priority>'.e((string) $url['priority']).'</priority>'
                .'</url>';
        }

        return $xml.'</urlset>';
    }

    /**
     * 可索引页面的规范 URL 清单。
     *
     * sitemap 与 IndexNow 必须共用这一份真源：两处各算一遍，早晚会出现「sitemap 里有、
     * 主动提交里没有」的地址，而这种差异没人会去对数。
     *
     * @return array<int, string> 带协议与域名的绝对地址
     */
    public function indexableUrls(): array
    {
        return array_values(array_map(
            static fn (array $entry): string => (string) ($entry['loc'] ?? ''),
            $this->sitemapEntries()
        ));
    }

    /**
     * 自 $since 以来内容发生变化的规范地址（IndexNow 增量提交用）。
     *
     * 只挑「真的改过」的地址：IndexNow 会按提交量计入抓取配额，每次心跳把 900 多条
     * 全推一遍既浪费配额也会被限流。商品按 updated_at 取，文章按发布时间/更新时间取；
     * 只要商品有变动，目录页本身也算变过。
     *
     * @return array<int, string>
     */
    public function recentlyChangedUrls(?Carbon $since = null): array
    {
        $since ??= now()->subDay();
        $siteUrl = $this->siteUrl();
        $urls = [];

        $visibleProductTypes = ProductType::visibleValues();
        $products = $visibleProductTypes === []
            ? collect()
            : Product::query()
                ->onSale()
                ->whereNotNull('product_group_id')
                ->withVisibleProductGroupPath($visibleProductTypes)
                ->where('updated_at', '>=', $since)
                ->orderByDesc('updated_at')
                ->limit(500)
                ->get(['id', 'updated_at']);

        if ($products->isNotEmpty()) {
            $paths = $this->productCanonicalPaths($products->pluck('id')->all());
            foreach ($products as $product) {
                $urls[] = $siteUrl.($paths[(int) $product->id] ?? '/products/'.(int) $product->id);
            }
            // 目录页随商品增减/改序而变化
            $urls[] = $siteUrl.'/products';
        }

        foreach ([ContentArticle::TYPE_NOTICE, ContentArticle::TYPE_HELP] as $articleType) {
            $prefix = $articleType === ContentArticle::TYPE_NOTICE ? 'notices' : 'help';
            foreach ($this->contentArticleService->publishedList($articleType, [], 200)->items() as $article) {
                $changedAt = $article->updated_at ?? $article->publish_at;
                if ($changedAt !== null && $changedAt->greaterThanOrEqualTo($since)) {
                    $urls[] = $siteUrl.'/'.$prefix.'/'.(int) $article->id;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function sitemapEntries(): array
    {
        $siteUrl = $this->siteUrl();
        $now = now()->toDateString();
        $urls = [];

        // 商品目录与已发布内容的最新变更日期。
        //
        // 首页与 /products 的 lastmod 曾经直接写 now()，等于每天宣称「今天更新过」。
        // Google 一旦判定 lastmod 不可信，会忽略整站该字段——连带废掉 765 个商品页
        // 真实的 updated_at。宁可没有 lastmod，也不要假的。
        $catalogLastmod = $this->onSaleProducts()->max(
            static fn (Product $product): string => (string) optional($product->updated_at)?->toDateString()
        );
        $contentLastmod = $this->publishedArticleLastmod();

        $catalogLastmod = is_string($catalogLastmod) && $catalogLastmod !== '' ? $catalogLastmod : null;

        $homeLastmod = $this->latestDate([$catalogLastmod, $contentLastmod]);

        $urls[] = $this->sitemapEntry($siteUrl.'/', 'daily', '1.0', $homeLastmod);
        $urls[] = $this->sitemapEntry($siteUrl.'/products', 'weekly', '0.9', $catalogLastmod);
        $urls[] = ['loc' => $siteUrl.'/solutions', 'changefreq' => 'monthly', 'priority' => '0.7'];
        $urls[] = ['loc' => $siteUrl.'/about', 'changefreq' => 'monthly', 'priority' => '0.6'];
        $urls[] = ['loc' => $siteUrl.'/terms', 'changefreq' => 'yearly', 'priority' => '0.3'];
        $urls[] = ['loc' => $siteUrl.'/privacy', 'changefreq' => 'yearly', 'priority' => '0.3'];
        $urls[] = ['loc' => $siteUrl.'/notices', 'changefreq' => 'weekly', 'priority' => '0.6'];
        $urls[] = ['loc' => $siteUrl.'/help', 'changefreq' => 'weekly', 'priority' => '0.6'];

        foreach (SeoLandingPages::all() as $page) {
            $urls[] = [
                'loc' => $siteUrl.$page['path'],
                'changefreq' => $page['changefreq'],
                'priority' => $page['priority'],
            ];
        }

        // 分类浏览页（类型 / 二级 / 三级）：只列有在售商品的分组，空分组不提交，
        // 否则等于往 sitemap 里塞一批 404。这些是「香港高防 CDN」这类分类词的落地页。
        foreach ($this->categoryCanonicalPaths() as $path) {
            $urls[] = [
                'loc' => $siteUrl.$path,
                'changefreq' => 'weekly',
                'priority' => '0.7',
            ];
        }

        // 商品详情页才是 IDC 这类站点的真正获客落地页：只列 /products 浏览页等于
        // 把最值钱的长尾词全部排除在索引之外，因此按在售状态逐个列出。
        $products = $this->onSaleProducts();
        $productPaths = $this->productCanonicalPaths($products->pluck('id')->all());
        foreach ($products as $product) {
            $productId = (int) $product->id;
            $urls[] = [
                // 规范地址（四段）才是可索引入口：两段 /products/{id} 的 canonical
                // 指向四段，把它写进 sitemap 等于让爬虫多跳一次到另一个地址。
                'loc' => $siteUrl.($productPaths[$productId] ?? "/products/{$productId}"),
                'lastmod' => optional($product->updated_at)?->toDateString() ?: $now,
                'changefreq' => 'weekly',
                'priority' => '0.8',
            ];
        }

        foreach ([ContentArticle::TYPE_NOTICE, ContentArticle::TYPE_HELP] as $articleType) {
            $articles = $this->contentArticleService->publishedList($articleType, [], 500)->items();
            $prefix = $articleType === ContentArticle::TYPE_NOTICE ? 'notices' : 'help';
            foreach ($articles as $article) {
                $urls[] = [
                    'loc' => $siteUrl.'/'.$prefix.'/'.(int) $article->id,
                    'lastmod' => optional($article->updated_at ?? $article->publish_at)?->toDateString() ?: $now,
                    'changefreq' => 'weekly',
                    'priority' => '0.6',
                ];
            }
        }

        return $urls;
    }

    /**
     * 组装一条 sitemap 记录；lastmod 为 null 时**不输出**该字段。
     *
     * @return array<string, string>
     */
    private function sitemapEntry(string $loc, string $changefreq, string $priority, ?string $lastmod): array
    {
        $entry = ['loc' => $loc, 'changefreq' => $changefreq, 'priority' => $priority];

        if ($lastmod !== null && $lastmod !== '') {
            $entry['lastmod'] = $lastmod;
        }

        return $entry;
    }

    /**
     * 在售商品（id + 更新时间），按 id 倒序。sitemap 里被调用两次，抽出来避免重复条件。
     *
     * @return Collection<int, Product>
     */
    private function onSaleProducts()
    {
        $visibleProductTypes = ProductType::visibleValues();
        if ($visibleProductTypes === []) {
            return collect();
        }

        return Product::query()
            ->onSale()
            ->whereNotNull('product_group_id')
            ->withVisibleProductGroupPath($visibleProductTypes)
            ->get(['id', 'updated_at'])
            ->sortByDesc('id')
            ->values();
    }

    /**
     * 已发布公告/帮助的最后更新时间（取 last_published_at 与 updated_at 中较新的）。
     *
     * 这两类内容已经进入首页展示，改动会改变首页内容，所以是首页 lastmod 的合法来源之一。
     */
    private function publishedArticleLastmod(): ?string
    {
        $latest = ContentArticle::query()
            ->whereIn('content_type', [ContentArticle::TYPE_NOTICE, ContentArticle::TYPE_HELP])
            ->where('status', ContentArticle::STATUS_PUBLISHED)
            ->selectRaw('MAX(COALESCE(last_published_at, publish_at, updated_at)) as latest_at')
            ->value('latest_at');

        if ($latest === null || $latest === '') {
            return null;
        }

        return Carbon::parse((string) $latest)->toDateString();
    }

    /**
     * 取一组日期里最新的一个；全为空返回 null。
     *
     * @param  array<int, string|null>  $dates
     */
    private function latestDate(array $dates): ?string
    {
        $candidates = array_values(array_filter(
            $dates,
            static fn (?string $date): bool => $date !== null && $date !== ''
        ));

        if ($candidates === []) {
            return null;
        }

        rsort($candidates);

        return $candidates[0];
    }

    /**
     * @param  array<int, ContentArticle>  $articles
     * @return array<int, array<string, mixed>>
     */
    private function transformArticles(array $articles): array
    {
        return collect($articles)
            ->map(function (ContentArticle $article): array {
                $excerpt = trim((string) $article->summary);
                if ($excerpt === '') {
                    $excerpt = Str::limit(
                        preg_replace('/\s+/u', ' ', strip_tags(Str::markdown((string) $article->content))),
                        120,
                        '...'
                    );
                }

                return [
                    'id' => (int) $article->id,
                    'title' => (string) $article->title,
                    'summary' => $excerpt,
                    'publish_at' => optional($article->publish_at)?->toDateString(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * SEO 正文消毒。
     *
     * 原实现是 `strip_tags($html, $白名单)`，而 strip_tags 的第二个参数只做**标签名**
     * 白名单，属性一律原样保留：`<img src=x onerror=...>` 的 img 在白名单里，于是整条
     * 带着 onerror 通过。而本类第 588 行的 content_html 是 renderArticleBody 里唯一
     * 不走 e() 的字段，等于管理员写入的内容直达公开页与搜索引擎缓存——存储型 XSS 直通道。
     *
     * 改用 RichHtmlSanitizer 做标签 + 属性 + URL 协议三层白名单，口径与前端同内容链路
     * 的 shared/htmlSanitizer.js 对齐。
     */
    private function sanitizeHtml(string $html): string
    {
        return RichHtmlSanitizer::sanitize($html);
    }

    private function siteName(?array $config = null): string
    {
        $config ??= SiteConfigPayload::payload();

        // 站点名（品牌）优先于浏览器标题：后台改站点名必须立即反映到 og:title /
        // og:description / 分享卡片上；browser_title 只是标签页标题的个性化字段。
        return (string) ($config['site_name'] ?? $config['browser_title'] ?? SiteConfigPayload::DEFAULT_SITE_NAME);
    }

    private function siteUrl(): string
    {
        return rtrim((string) config('idc.seo.site_url', ''), '/');
    }

    private function absoluteAssetUrl(string $siteUrl, string $asset): string
    {
        if ($asset === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $asset)) {
            return $asset;
        }

        return $siteUrl.'/'.ltrim($asset, '/');
    }
}
