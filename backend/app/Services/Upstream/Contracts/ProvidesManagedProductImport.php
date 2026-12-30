<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

/** 由上游适配器准备新商品的初始价格和采购配置，不覆盖已对接商品。 */
interface ProvidesManagedProductImport extends ProvidesConsoleCatalog
{
    /** 按本站月价补全缺失的销售周期，保留商家已设置的价格。 */
    public function completePricing(array $pricing): array;

    /** @return array{pricing: array<string, string>, product_config: array<string, mixed>, cpu_model: string} */
    public function prepareProductImport(array $catalogProduct): array;

    /**
     * 仅用本站公开目录与机型识别选购线路，不请求上游。
     *
     * @return array{name: string, region: string}
     */
    public function purchaseLine(string $parent, string $child, string $model): array;

    /** 不将采购目录请求放进商品编辑事务；确认当前已绑定商品的可售配置。 */
    public function validateProductSale(array $bindingConfig, array $pricing, array $options, bool $autoSetup): void;
}
