<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Seo\ProductCanonicalPath;
use PHPUnit\Framework\TestCase;

/**
 * 商品规范地址：必须与前端 utils/productRoute.js 的 buildWebsiteProductPath 一致。
 *
 * 这条口径一旦和前端不一致，同一个商品就会出现两个「自称规范」的地址
 * （服务端 canonical 一个、地址栏与前端 canonical 另一个），搜索引擎两边都不给。
 */
final class ProductCanonicalPathTest extends TestCase
{
    public function test_three_level_group_builds_four_segment_path(): void
    {
        // 生产实例：cdn 一级、1031 二级(CNMCDN)、2030 三级(香港T防型)
        $this->assertSame(
            '/products/cdn/1031/2030/2652',
            ProductCanonicalPath::of(2652, 'cdn', 1031, 2030),
        );
    }

    public function test_missing_third_group_falls_back_to_three_segments(): void
    {
        $this->assertSame(
            '/products/web-hosting/1019/2655',
            ProductCanonicalPath::of(2655, 'web-hosting', 1019, 0),
        );
    }

    public function test_missing_group_falls_back_to_legacy_two_segment_path(): void
    {
        // 存量数据可能没挂分组：退回两段，旧链接仍然可索引
        $this->assertSame('/products/2652', ProductCanonicalPath::of(2652, '', 0, 0));
        $this->assertSame('/products/2652', ProductCanonicalPath::of(2652, 'cdn', 0, 2030));
    }

    public function test_type_segment_is_trimmed(): void
    {
        $this->assertSame(
            '/products/cdn/1031/2030/2652',
            ProductCanonicalPath::of(2652, '  cdn ', 1031, 2030),
        );
    }
}
