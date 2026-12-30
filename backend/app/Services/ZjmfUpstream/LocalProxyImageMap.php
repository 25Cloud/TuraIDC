<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Models\ZjmfUpstreamBinding;

/**
 * 本地代理重装镜像映射（保守模式）。
 *
 * 本轮不启用外部选配页抓取或 local_image_sources 登记转换；返回 null 表示只能使用
 * 单镜像商品：由 LocalProxySystemService 强制要求商品只有一个镜像、版本与
 * 原购买快照一致、且本地镜像编号在商品镜像中唯一，绝不按财务本地 ID 猜测多镜像。
 */
class LocalProxyImageMap
{
    public function resolve(
        ZjmfUpstreamBinding $binding,
        array $images,
        int $imageId,
        int $version,
        string $hostUid,
        ?array $natUpdate,
    ): ?int {
        return null;
    }
}
