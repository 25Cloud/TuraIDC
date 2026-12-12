<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

final class ZjmfProductTypeMapper
{
    /**
     * 支持「按商品拉取配置项 + 自动生成配置模板」的类型。
     *
     * 虚拟主机（hostingaccount）也在这里：弹性主机的基础月价是 0，价格全在
     * 「空间 / 流量 / 带宽 / 数据库」这些配置项里。不放行的话，这类商品既导入不进来，
     * 前台也只能显示 ¥0.00。上游的 config 接口本身与商品类型无关，按商品 ID 取即可。
     */
    private const CONFIG_TYPES = [
        'dcimcloud' => '云服务器',
        'cloud' => '云服务器',
        'vps' => '云服务器',
        'hostingaccount' => '虚拟主机',
    ];

    public function supportsCloudTemplate(array $product): bool
    {
        return array_key_exists($this->normalizeType((string) ($product['type'] ?? '')), self::CONFIG_TYPES);
    }

    public function label(string $type): string
    {
        $normalizedType = $this->normalizeType($type);

        return self::CONFIG_TYPES[$normalizedType] ?? ($normalizedType !== '' ? $normalizedType : '未分类');
    }

    /**
     * @param  array<string,mixed>  $product
     * @return array<string,mixed>
     */
    public function normalizeProduct(array $product): array
    {
        $product['type_label'] = $this->label((string) ($product['type'] ?? ''));

        return $product;
    }

    private function normalizeType(string $type): string
    {
        return strtolower(trim($type));
    }
}
