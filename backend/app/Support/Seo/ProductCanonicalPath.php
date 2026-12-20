<?php

declare(strict_types=1);

namespace App\Support\Seo;

/**
 * 商品详情页的规范地址。
 *
 * 站点地址是四段：`/products/{类型 slug}/{二级分组}/{三级分组}/{商品}`，
 * 与前端 `utils/productRoute.js` 的 `buildWebsiteProductPath` 同一口径——
 * 地址栏、canonical、sitemap、正文内链必须指向同一个地址，否则同一个商品
 * 会有两个"自称规范"的入口，搜索引擎只会把两个都丢掉。
 *
 * 分组层级缺失时逐级回退（存量数据可能没挂满三级分组），最差退回两段
 * `/products/{id}`——旧链接仍然可用、可索引，只是不够语义化。
 */
final class ProductCanonicalPath
{
    /**
     * @param  string  $typeSegment  一级分组的 slug（缺失时由调用方传 code）
     */
    public static function of(int $productId, string $typeSegment, int $secondId, int $thirdId): string
    {
        $typeSegment = trim($typeSegment);

        if ($typeSegment === '' || $secondId <= 0) {
            return "/products/{$productId}";
        }

        return $thirdId > 0
            ? "/products/{$typeSegment}/{$secondId}/{$thirdId}/{$productId}"
            : "/products/{$typeSegment}/{$secondId}/{$productId}";
    }
}
