<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Exceptions\BusinessException;
use App\Models\Supplier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ZjmfCatalogService
{
    private const CONFIG_OPTION_FIELD_MAP = [
        1 => null,
        2 => null,
        3 => null,
        4 => 'ip_num',
        5 => 'os',
        6 => 'cpu',
        7 => 'cpu',
        8 => 'memory',
        9 => 'memory',
        10 => 'bw',
        11 => 'bw',
        12 => 'area',
        13 => 'system_disk_size',
        14 => 'system_disk_size',
        // 15 是 QuantityStage（数量-阶段计费），属于区间型，不能当无意义项：
        // 映成 null 会让它掉进中文 slug 兜底，产出取不到值的 field。
        15 => 'quantity',
        16 => 'cpu',
        17 => 'memory',
        18 => 'bw',
        19 => 'system_disk_size',
        // 20 是 RadioLevelLinkAge（单选框-层级联动），值为 sub 的 ID。
        // 不给默认值，交给 option_name 的 key / 别名表判定具体字段。
        20 => null,
    ];

    // 区间型判定与魔方 app/common.php:3771 的 judgeQuantity() 保持一致。
    // 单选型传 sub 的整数 ID，区间型传数量数字本身。
    private const RANGE_OPTION_TYPES = [4, 7, 9, 11, 14, 15, 16, 17, 18, 19];

    /**
     * option_type 无法区分同义字段时的显示名兜底别名（键为小写关键词）。
     *
     * 魔方的 option_type 1/2/3 是通用下拉/单选/是非，CPU、内存等字段同样可能
     * 用这些通用编号建项，只能靠 option_name 的 key 或显示名判定。命中顺序按
     * 定义顺序，先具体后宽泛，避免「上行带宽」被「带宽」抢先匹配。
     *
     * 数据来源：zjmf376 app/common/logic/DcimCloud.php 的 configoptions 实际取值。
     */
    private const CONFIG_OPTION_FIELD_ALIASES = [
        '处理器' => 'cpu',
        '核心' => 'cpu',
        'cpu' => 'cpu',
        '内存' => 'memory',
        'ram' => 'memory',
        'memory' => 'memory',
        '上行' => 'out_bw',
        '下行' => 'in_bw',
        '带宽' => 'bw',
        '流量' => 'flow_limit',
        '系统盘' => 'system_disk_size',
        '数据盘' => 'data_disk_size',
        '硬盘' => 'system_disk_size',
        '存储' => 'system_disk_size',
        '数据中心' => 'area',
        '机房' => 'area',
        '操作系统' => 'os',
        '系统' => 'os',
        'ip数量' => 'ip_num',
        'ip个数' => 'ip_num',
        'ip' => 'ip_num',
    ];

    private const CONFIG_PRICING_CYCLE_MAP = [
        'hour' => 'hour',
        'day' => 'day',
        'ontrial' => 'ontrial',
        'monthly' => 'monthly',
        'quarterly' => 'quarterly',
        'semiannually' => 'semiannually',
        'annually' => 'annually',
        'biennially' => 'biennially',
        'triennially' => 'triennially',
        'fourly' => 'fourly',
        'fively' => 'fively',
        'sixly' => 'sixly',
        'sevenly' => 'sevenly',
        'eightly' => 'eightly',
        'ninely' => 'ninely',
        'tenly' => 'tenly',
        'onetime' => 'one_time',
        'one_time' => 'one_time',
    ];

    public function __construct(
        private readonly ZjmfFinanceTransport $transport,
        private readonly ZjmfCloudConfigTemplate $cloudConfigTemplate,
        private readonly ZjmfProductTypeMapper $productTypeMapper = new ZjmfProductTypeMapper,
        private readonly ?ZjmfProductConfigGateway $productConfigGateway = null,
    ) {}

    /**
     * 商品配置统一走 ZjmfProductConfigGateway：新版上游只剩 api/product/prodetail，
     * 老版本才认 cart/get_product_config，具体用哪条由供应商档位 + 实测结果决定。
     */
    private function productConfig(): ZjmfProductConfigGateway
    {
        return $this->productConfigGateway ?? new ZjmfProductConfigGateway($this->transport);
    }

    public function getProductCatalog(Supplier $supplier): array
    {
        $response = $this->transport->get($supplier, '/cart/all', $this->transport->login($supplier));

        return $this->normalizeProductCatalog($response);
    }

    /**
     * 批量对接时按需补充选中商品的价格（ZJMF 的 /cart/all 列表不含价格，
     * 价格在 /cart/get_product_config 的 product_pricings 中）。
     *
     * @param  array<int, array<string, mixed>>  $products
     * @param  array<int, int>  $selectedIds
     * @return array<int, array<string, mixed>> 回填价格后的商品列表
     */
    public function hydrateSelectedPricing(Supplier $supplier, array $products, array $selectedIds): array
    {
        $selectedIdSet = collect($selectedIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->flip();

        if ($selectedIdSet->isEmpty()) {
            return $products;
        }

        $productsById = collect($products)
            ->filter(fn (array $product): bool => $selectedIdSet->has((int) ($product['id'] ?? 0)))
            ->keyBy(fn (array $product): int => (int) ($product['id'] ?? 0))
            ->all();

        if ($productsById === []) {
            return $products;
        }

        $pricingMap = $this->fetchBatchProductPricing($supplier, array_keys($productsById));

        return collect($products)
            ->map(function (array $product) use ($pricingMap): array {
                $productId = (int) ($product['id'] ?? 0);
                $pricing = $pricingMap[$productId] ?? null;

                if (! is_array($pricing) || $pricing === []) {
                    return $product;
                }

                return array_replace($product, [
                    'product_price' => $pricing['monthly_price'] ?? $pricing['product_price'] ?? $product['product_price'] ?? null,
                    'monthly_price' => $pricing['monthly_price'] ?? $product['monthly_price'] ?? null,
                    'billingcycle' => trim((string) ($pricing['billingcycle'] ?? $product['billingcycle'] ?? '')) !== ''
                        ? (string) $pricing['billingcycle']
                        : $product['billingcycle'] ?? '',
                    'setup_fee' => $pricing['setup_fee'] ?? $product['setup_fee'] ?? null,
                ]);
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchBatchProductPricing(Supplier $supplier, array $productIds, int $chunkSize = 8): array
    {
        $ids = collect($productIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $chunkSize = max(1, min($chunkSize, 12));
        $results = [];

        foreach (array_chunk($ids, $chunkSize) as $chunk) {
            // 优先并行拉取（每批并发，替代逐商品串行请求，减少 RTT）。
            $pricingMap = $this->fetchPricingChunkInParallel($supplier, $chunk);

            foreach ($chunk as $productId) {
                if (isset($pricingMap[$productId])) {
                    $results[$productId] = $pricingMap[$productId];

                    continue;
                }

                // 并行通道未拿到有效价格（如上游 WAF 挑战页被 Http::pool 拦截），
                // 回退串行 requestWithMeta（含 WAF 挑战页 cookie 自动重试）。
                $pricing = $this->fetchPricingFallback($supplier, $productId);
                if ($pricing !== []) {
                    $results[$productId] = $pricing;
                }
            }
        }

        return $results;
    }

    /**
     * 并发拉取一批商品的配置并提取价格。
     *
     * @param  array<int, int>  $chunk
     * @return array<int, array<string, mixed>>
     */
    private function fetchPricingChunkInParallel(Supplier $supplier, array $chunk): array
    {
        try {
            $responses = $this->productConfig()->fetchMany($supplier, $chunk);
        } catch (\Throwable $exception) {
            Log::warning('[ZJMF 财务接口] 批量价格并发拉取失败，回退串行', [
                'supplier_id' => $supplier->id,
                'message' => $exception->getMessage(),
            ]);

            return [];
        }

        $results = [];
        foreach ($chunk as $productId) {
            $response = $responses[$productId] ?? null;
            if (! is_array($response)) {
                continue;
            }
            $pricing = $this->extractProductPricingFromResponse($response);
            if ($pricing !== []) {
                $results[$productId] = $pricing;
            }
        }

        return $results;
    }

    /**
     * 单个商品串行补充价格（保留 WAF 挑战页 cookie 自动重试路径）。
     *
     * @return array<string, mixed>
     */
    private function fetchPricingFallback(Supplier $supplier, int $productId): array
    {
        try {
            $response = $this->productConfig()->fetch($supplier, $productId);

            return $this->extractProductPricingFromResponse($response);
        } catch (\Throwable $exception) {
            Log::warning('[ZJMF 财务接口] 单个商品价格补充失败', [
                'supplier_id' => $supplier->id,
                'product_id' => $productId,
                'message' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * 从 /cart/get_product_config 响应中提取商品基础价格（product_pricings 的 monthly 等）。
     *
     * @return array<string, mixed>
     */
    private function extractProductPricingFromResponse(array $response): array
    {
        $data = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $pricings = is_array($data['product_pricings'] ?? null) ? $data['product_pricings'] : [];

        foreach ($pricings as $pricing) {
            if (! is_array($pricing)) {
                continue;
            }

            $type = trim((string) ($pricing['type'] ?? ''));
            if ($type !== '' && $type !== 'product') {
                continue;
            }

            $monthly = $this->normalizeCatalogAmount($pricing['monthly'] ?? null);
            $productPrice = $this->normalizeCatalogAmount($pricing['monthly'] ?? $pricing['product_price'] ?? null);

            if ($monthly === null && $productPrice === null) {
                continue;
            }

            $billingCycle = strtolower(trim((string) ($pricing['billingcycle'] ?? '')));
            $billingCycle = $billingCycle !== '' && $billingCycle !== 'monthly' ? $billingCycle : 'monthly';

            return [
                'monthly_price' => $monthly,
                'product_price' => $productPrice,
                'billingcycle' => $billingCycle,
                'setup_fee' => $this->normalizeCatalogAmount($pricing['msetupfee'] ?? null),
            ];
        }

        return [];
    }

    public function getProductConfigTemplate(Supplier $supplier, int $productId): array
    {
        $catalog = $this->getProductCatalog($supplier);
        $product = collect($catalog['products'] ?? [])->first(
            fn (array $item) => (int) ($item['id'] ?? 0) === $productId
        );

        if (! is_array($product)) {
            throw new BusinessException('未找到对应的供应商商品', 40400);
        }

        if (! $this->cloudConfigTemplate->supports($product)) {
            throw new BusinessException('当前供应商商品类型暂不支持自动拉取配置项', 42200);
        }

        $configOptions = $this->fetchRealConfigOptions($supplier, $productId);
        if (empty($configOptions)) {
            $configOptions = collect($this->cloudConfigTemplate->build($product))
                ->filter(fn (array $item) => trim((string) ($item['parameter'] ?? '')) !== '')
                ->values()
                ->all();
        }

        $autoFilledFields = collect($configOptions)
            ->map(fn ($item) => $item['field'] ?? $item['option_name'] ?? '')
            ->filter()
            ->values()
            ->all();

        return [
            'product' => $product,
            'config_options' => $configOptions,
            'auto_filled_fields' => $autoFilledFields,
        ];
    }

    public function fetchRealConfigOptions(Supplier $supplier, int $productId): array
    {
        $response = $this->productConfig()->fetch($supplier, $productId);

        return $this->normalizeRemoteConfigOptions(
            $this->extractStorefrontConfigOptionsFromResponse($response)
        );
    }

    public function fetchBatchProductConfigOptions(Supplier $supplier, array $productIds, int $chunkSize = 8): array
    {
        $ids = collect($productIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $responses = $this->productConfig()->fetchMany($supplier, $ids, null, max(1, min($chunkSize, 12)));
        $results = [];

        foreach ($ids as $productId) {
            $response = $responses[$productId] ?? null;
            $storefrontConfigOptions = $this->extractStorefrontConfigOptionsFromResponse($response);
            $results[$productId] = $storefrontConfigOptions !== []
                ? $this->normalizeRemoteConfigOptions($storefrontConfigOptions)
                : [];
        }

        return $results;
    }

    public function fetchBatchProductStocks(Supplier $supplier, array $productIds, int $chunkSize = 8): array
    {
        $ids = collect($productIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $responses = $this->productConfig()->fetchMany($supplier, $ids, null, max(1, min($chunkSize, 12)));
        $results = [];

        foreach ($ids as $productId) {
            $response = $responses[$productId] ?? null;
            $results[$productId] = is_array($response)
                ? $this->extractLegacyProductStock($response, $productId)
                : null;
        }

        return $this->fillUnresolvedStocks($supplier, $ids, $results, $chunkSize);
    }

    /**
     * 用 api/product/proinfo 补齐商品配置网关拿不到的库存。
     *
     * 3.8.0+ 上游会把 stock_control=1 且 qty=0（售罄）的商品从 prodetail 与 /cart/all 目录里
     * 隐藏掉，网关对这类商品只能返回 null；上层拿到 null 会回落到本地旧快照，本地以为有货
     * 就继续收钱，用户付款后才在上游开通环节报「库存不足」。实测 MW 的 18 个 null 商品在
     * proinfo 里全部是 qty=0，即网关 null ≙ 上游售罄/下架。
     *
     * 核心驱动的 fetchBatchProductStocks 主路径就是 proinfo（不可用时退回 /v1/productsconfig，
     * 老站兼容），且它把「请求了却没返回」按售罄下发，正好补上这个洞。补齐失败（老站无
     * proinfo 且 productsconfig 也不通）保持 null，不改变既有回退行为。
     *
     * @param  list<int>  $ids
     * @param  array<int, array<string, mixed>|null>  $results
     * @return array<int, array<string, mixed>|null>
     */
    private function fillUnresolvedStocks(Supplier $supplier, array $ids, array $results, int $chunkSize): array
    {
        $missingIds = array_values(array_filter(
            $ids,
            fn (int $productId) => ! is_array($results[$productId] ?? null)
        ));

        if ($missingIds === []) {
            return $results;
        }

        try {
            $fallbackStocks = $this->transport->fetchBatchProductStocks($supplier, $missingIds, $chunkSize);
        } catch (\Throwable $exception) {
            Log::warning('[ZJMF 财务接口] 补齐未解析商品库存失败，保持原回退行为', [
                'supplier_id' => (int) $supplier->id,
                'product_ids' => $missingIds,
                'message' => $exception->getMessage(),
            ]);

            return $results;
        }

        $filled = [];

        foreach ($missingIds as $productId) {
            $fallback = $fallbackStocks[$productId] ?? null;

            if (is_array($fallback)) {
                $results[$productId] = $fallback;
                $filled[] = $productId;
            }
        }

        if ($filled !== []) {
            Log::info('[ZJMF 财务接口] 商品性能接口补齐商品配置网关未返回的库存', [
                'supplier_id' => (int) $supplier->id,
                'filled_product_ids' => $filled,
            ]);
        }

        return $results;
    }

    private function normalizeProductCatalog(array $response): array
    {
        $payload = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $groupedProducts = [];
        $flatProducts = [];

        $this->collectCartCatalogProducts(
            is_array($payload['products'] ?? null) ? $payload['products'] : [],
            '',
            $groupedProducts,
            $flatProducts,
        );

        return [
            'groups' => collect($groupedProducts)
                ->map(fn (array $items, string $label): array => [
                    'key' => 'group-'.md5($label),
                    'label' => $label,
                    'items' => $items,
                ])
                ->values()
                ->all(),
            'products' => $flatProducts,
        ];
    }

    /**
     * @param  array<int, mixed>  $entries
     * @param  array<string, array<int, array<string, mixed>>>  $groupedProducts
     * @param  array<int, array<string, mixed>>  $flatProducts
     */
    private function collectCartCatalogProducts(
        array $entries,
        string $parentLabel,
        array &$groupedProducts,
        array &$flatProducts,
    ): void {
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $name = trim((string) ($entry['name'] ?? ''));
            $children = is_array($entry['products'] ?? null) ? $entry['products'] : [];
            if ($children !== []) {
                $label = $name === ''
                    ? $parentLabel
                    : ($parentLabel === '' ? $name : "{$parentLabel} / {$name}");
                $this->collectCartCatalogProducts($children, $label, $groupedProducts, $flatProducts);

                continue;
            }

            $productId = (int) ($entry['id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }

            $groupLabel = $parentLabel !== '' ? $parentLabel : '未分组';
            $item = $this->productTypeMapper->normalizeProduct([
                'id' => $productId,
                'name' => $name !== '' ? $name : '未命名商品',
                'type' => trim((string) ($entry['type'] ?? '')),
                'description' => trim((string) ($entry['description'] ?? '')),
                'billingcycle' => trim((string) ($entry['upstream_cycle'] ?? $entry['billingcycle'] ?? '')),
                'product_price' => $entry['upstream_price'] ?? null,
                'monthly_price' => null,
                'setup_fee' => null,
                'allow_qty' => (int) ($entry['allow_qty'] ?? 0),
                'stock_control' => (int) ($entry['stock_control'] ?? 0),
                'qty' => is_numeric($entry['qty'] ?? null) ? max((int) $entry['qty'], 0) : null,
                'stock' => $this->normalizeCatalogStock($entry),
                'group_name' => $groupLabel,
                'group_label' => $groupLabel,
            ]);

            $groupedProducts[$groupLabel] ??= [];
            $groupedProducts[$groupLabel][] = $item;
            $flatProducts[] = $item;
        }
    }

    private function extractLegacyProductStock(array $response, int $productId): ?array
    {
        $product = $response['data']['products'] ?? null;
        if (! is_array($product) || (int) ($product['id'] ?? 0) !== $productId) {
            return null;
        }

        return [
            'stock_control' => (int) ($product['stock_control'] ?? 0),
            'qty' => is_numeric($product['qty'] ?? null) ? max((int) $product['qty'], 0) : null,
            'stock' => $this->normalizeCatalogStock($product),
            'allow_qty' => (int) ($product['allow_qty'] ?? 0),
        ];
    }

    private function extractStorefrontConfigOptionsFromResponse(?array $response): array
    {
        if (! is_array($response) || (int) ($response['status'] ?? 0) !== 200) {
            return [];
        }

        $data = $response['data'] ?? null;
        if (! is_array($data)) {
            return [];
        }

        return collect($data['config_groups'] ?? [])
            ->filter(fn ($group) => is_array($group))
            ->flatMap(function (array $group) {
                return is_array($group['options'] ?? null) ? $group['options'] : [];
            })
            ->filter(fn ($item) => is_array($item))
            ->values()
            ->all();
    }

    private function normalizeRemoteConfigOptions(array $configOptions): array
    {
        return collect($configOptions)
            ->filter(fn ($item) => is_array($item))
            ->values()
            ->map(function (array $item, int $index) {
                $type = (int) ($item['option_type'] ?? 0);
                $name = trim((string) ($item['option_name'] ?? $item['name'] ?? ''));
                $nameParts = explode('|', $name, 2);
                $displayName = trim((string) (count($nameParts) > 1 ? $nameParts[1] : $name));
                $field = $this->resolveConfigOptionField(
                    $item,
                    self::CONFIG_OPTION_FIELD_MAP[$type] ?? null,
                    count($nameParts) > 1 ? trim($nameParts[0]) : '',
                    $displayName
                );
                $subOptions = $this->normalizeRemoteConfigSubOptions($item['sub'] ?? [], $type);
                $sortOrder = (int) ($item['sort_order'] ?? $item['order'] ?? ($index + 1));
                $optionId = (int) ($item['id'] ?? $item['config_id'] ?? 0);
                $isRange = in_array($type, self::RANGE_OPTION_TYPES, true);

                return array_merge($item, [
                    'id' => $optionId,
                    'config_id' => $optionId,
                    'field' => $field,
                    'name' => $displayName !== '' ? $displayName : $name,
                    'option_name' => $name,
                    'required' => (int) ($item['required'] ?? 0),
                    'hidden' => (int) ($item['hidden'] ?? 0),
                    'order' => $sortOrder,
                    'sort_order' => $sortOrder,
                    'allow_upgrade' => (int) ($item['allow_upgrade'] ?? $item['upgrade'] ?? 0),
                    'allow_promo_code' => array_key_exists('allow_promo_code', $item)
                        ? (int) $item['allow_promo_code']
                        : 1,
                    'qty_minimum' => $isRange ? (int) ($item['qty_minimum'] ?? 0) : 0,
                    'qty_maximum' => $isRange ? (int) ($item['qty_maximum'] ?? 0) : 0,
                    'qty_stage' => max(1, (int) ($item['qty_stage'] ?? 1)),
                    'unit' => (string) ($item['unit'] ?? ''),
                    'parameter' => trim((string) ($item['parameter'] ?? $this->buildRemoteConfigOptionParameter($subOptions, $type))),
                    'sub' => $subOptions,
                ]);
            })
            ->all();
    }

    private function normalizeRemoteConfigSubOptions(mixed $subOptions, int $optionType): array
    {
        if (! is_array($subOptions)) {
            return [];
        }

        return collect($subOptions)
            ->filter(fn ($sub) => is_array($sub))
            ->values()
            ->map(function (array $sub, int $index) use ($optionType) {
                $rawOptionName = trim((string) ($sub['option_name'] ?? $sub['version'] ?? ''));
                [$optionValue, $optionLabel, $versionLabel] = $this->parseRemoteSubOptionName(
                    $rawOptionName,
                    $optionType,
                    trim((string) ($sub['option_name_first'] ?? $sub['id'] ?? ''))
                );
                $pricing = $this->normalizeRemoteSubPricing($sub['pricing'] ?? $sub['pricings'] ?? []);
                $subId = (int) ($sub['id'] ?? 0);
                $configId = (int) ($sub['config_id'] ?? $sub['configid'] ?? 0);

                return array_merge($sub, [
                    'id' => $subId,
                    'config_id' => $configId,
                    'configid' => $configId > 0 ? $configId : ($sub['configid'] ?? null),
                    'option_name' => $optionLabel !== '' ? $optionLabel : ($optionValue !== '' ? $optionValue : $rawOptionName),
                    'option_name_first' => $optionValue !== '' ? $optionValue : trim((string) ($sub['option_name_first'] ?? $subId)),
                    'version' => $versionLabel !== '' ? $versionLabel : ($optionLabel !== '' ? $optionLabel : $rawOptionName),
                    'hidden' => (int) ($sub['hidden'] ?? 0),
                    'sort_order' => (int) ($sub['sort_order'] ?? $sub['order'] ?? $index),
                    'qty_minimum' => (int) ($sub['qty_minimum'] ?? 0),
                    'qty_maximum' => (int) ($sub['qty_maximum'] ?? 0),
                    'pricing' => $pricing,
                ]);
            })
            ->all();
    }

    private function parseRemoteSubOptionName(string $rawOptionName, int $optionType, string $fallbackValue = ''): array
    {
        $rawOptionName = trim($rawOptionName);
        [$firstPart, $secondPart] = array_pad(explode('|', $rawOptionName, 2), 2, '');

        $optionValue = trim($firstPart) !== '' ? trim($firstPart) : trim($fallbackValue);
        $rawLabel = trim($secondPart) !== '' ? trim($secondPart) : $rawOptionName;
        $rawLabel = $rawLabel !== '' ? $rawLabel : $optionValue;

        if ($optionType === 5) {
            return [$optionValue, $rawLabel, $rawLabel];
        }

        $displayLabel = $rawLabel;
        if (str_contains($rawLabel, '^')) {
            $segments = array_values(array_filter(array_map('trim', explode('^', $rawLabel))));
            $displayLabel = end($segments) ?: $rawLabel;
        }

        return [$optionValue, $displayLabel, $displayLabel];
    }

    private function normalizeRemoteSubPricing(mixed $pricing): array
    {
        if (! is_array($pricing)) {
            return [];
        }

        $pricingData = isset($pricing[0]) && is_array($pricing[0])
            ? (array) $pricing[0]
            : $pricing;

        $normalized = [];
        foreach (self::CONFIG_PRICING_CYCLE_MAP as $sourceKey => $targetKey) {
            if (! array_key_exists($sourceKey, $pricingData) || $pricingData[$sourceKey] === '' || $pricingData[$sourceKey] === null) {
                continue;
            }

            if (! is_numeric($pricingData[$sourceKey])) {
                continue;
            }

            $normalized[$targetKey] = number_format((float) $pricingData[$sourceKey], 2, '.', '');
        }

        if (isset($normalized['one_time']) && ! isset($normalized['onetime'])) {
            $normalized['onetime'] = $normalized['one_time'];
        }

        return $normalized;
    }

    private function buildRemoteConfigOptionParameter(array $subOptions, int $optionType): string
    {
        if (in_array($optionType, self::RANGE_OPTION_TYPES, true)) {
            return '';
        }

        return collect($subOptions)
            ->filter(fn ($sub) => is_array($sub) && (int) ($sub['hidden'] ?? 0) !== 1)
            ->map(function (array $sub) {
                $value = trim((string) ($sub['option_name_first'] ?? $sub['id'] ?? ''));
                $label = trim((string) ($sub['version'] ?? $sub['option_name'] ?? $value));

                return $value !== '' ? "{$value}|{$label}" : '';
            })
            ->filter()
            ->implode(',');
    }

    private function resolveConfigOptionField(array $item, ?string $mappedField, string $nameField, string $displayName): string
    {
        // 魔方 option_name 形如 "key|中文名"，key 就是上游 configoption 的键
        // （见 zjmf376 app/common/model/HostModel.php）。上游可能返回大写
        // key（如 cPanel 模板的 "CPU|处理器核心"），而本系统下游取值一律用
        // 小写 cpu/memory，不归一会静默失配。
        $explicitField = Str::lower(trim($nameField));
        if ($explicitField !== '') {
            return $explicitField;
        }

        $normalizedDisplayName = trim($displayName);
        $lowerDisplayName = Str::lower($normalizedDisplayName);

        if (str_contains($lowerDisplayName, 'ipv6')) {
            return 'ipv6_num';
        }

        if (str_contains($lowerDisplayName, 'ipv4')) {
            return 'ip_num';
        }

        if (str_contains($normalizedDisplayName, '数据盘')) {
            return 'data_disk_size';
        }

        if (str_contains($normalizedDisplayName, '系统盘')) {
            return 'system_disk_size';
        }

        if (str_contains($normalizedDisplayName, '下行带宽')) {
            return 'in_bw';
        }

        if (str_contains($normalizedDisplayName, '上行带宽')) {
            return 'out_bw';
        }

        if ($mappedField !== null && trim($mappedField) !== '') {
            return trim($mappedField);
        }

        // 中文显示名不能 slug：Str::slug 对中文会逐字转拼音，
        // "处理器核心" 变成 "_chu_l_i_he_xin"，与任何 field==='cpu' 的取值失配，
        // 表现为「自选 CPU 和内存对接不过来」。改成按已知字段同义词匹配，
        // 匹配不到时保留原样交给上游语义，不再产出拼音垃圾值。
        foreach (self::CONFIG_OPTION_FIELD_ALIASES as $keyword => $field) {
            if ($keyword !== '' && str_contains($lowerDisplayName, (string) $keyword)) {
                return $field;
            }
        }

        return $normalizedDisplayName;
    }

    private function resolveCatalogMonthlyPrice(array $product): ?string
    {
        $billingCycle = strtolower(trim((string) ($product['billingcycle'] ?? '')));
        if ($billingCycle !== '' && $billingCycle !== 'monthly') {
            return null;
        }

        return $this->normalizeCatalogAmount($product['product_price'] ?? null);
    }

    private function normalizeCatalogStock(array $product): int
    {
        if ((int) ($product['stock_control'] ?? 0) !== 1) {
            return -1;
        }

        $qty = $product['qty'] ?? null;
        if ($qty === null || $qty === '' || ! is_numeric($qty)) {
            return 0;
        }

        return max((int) $qty, 0);
    }

    private function normalizeCatalogAmount(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }
}
