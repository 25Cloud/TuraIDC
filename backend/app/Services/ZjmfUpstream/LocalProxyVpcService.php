<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Models\User;

/** 财务本地代理的只读网络查询；只允许自动规划，不暴露代理账户已有网络。 */
final class LocalProxyVpcService
{
    public function __construct(private readonly LocalProxyCatalog $catalog) {}

    public function available(User $user, array $ids, int $product, int $area): ?array
    {
        $detail = $this->catalog->detail($user, $ids, $product);
        $payload = $detail['other_params'] ?? [];
        if (empty($payload['config']['support_vpc_network'])
            || ! in_array($area, array_column($payload['data_center'], 'id'), true)) {
            return null;
        }

        return $detail;
    }
}
