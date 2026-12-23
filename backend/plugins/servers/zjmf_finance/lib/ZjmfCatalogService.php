<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Exceptions\BusinessException;
use App\Models\Supplier;
use App\Support\ProductConfigOptionPresenter;
use Illuminate\Support\Facades\Cache;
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

    /**
     * 上游排序映射的缓存时长（秒）。
     *
     * 批量对接弹窗每打开一次就会拉一次目录，排序映射没必要每次都多打一遍上游。
     */
    private const SORT_MAP_CACHE_SECONDS = 180;

    /**
     * 一级分组序号在复合排序键里的量级。
     *
     * 魔方的 order 是「组内相对序」，跨组不可比：product_groups.order 由各一级分组
     * 各自维护（上移 = 本组内 min(order)-1），products.order 由各二级分组各自维护
     * （上移 = 组内 min(order)-1，新建 = 全表 max(order)+1）。直接拿这些数字排序会串组，
     * 所以复合键 = 一级分组在 /cart/prolist 里的下标 × 本量级 + 二级分组 order。
     */
    private const GROUP_SORT_STRIDE = 1000000;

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

        return $this->normalizeProductCatalog($response, $this->fetchUpstreamSortMap($supplier));
    }

    /**
     * 读取上游排序字段（魔方 /cart/prolist 的 order）。
     *
     * /cart/all 不返回 order，而且 order 也不能直接跨组比较（见 GROUP_SORT_STRIDE），
     * 所以这里把两级 order 合成一个可全局比较的复合序，前端按它排左栏即可。
     *
     * 该接口只是排序补充源：任何失败都只记日志并退化成按 ID（/cart/all 本身没有 ORDER BY，
     * 两者等价），绝不阻断目录本身（与 fillUnresolvedStocks 的探测失败降级同一风格）。
     *
     * @return array{
     *     group_sort: array<int, int>,
     *     group_name_sort: array<string, int>,
     *     group_name_id: array<string, int>,
     *     group_name_ambiguous: array<string, bool>,
     *     product_sort: array<int, int>,
     *     product_group: array<int, int>
     * }
     */
    private function fetchUpstreamSortMap(Supplier $supplier): array
    {
        try {
            $sortMap = Cache::remember(
                $this->sortMapCacheKey($supplier),
                now()->addSeconds(self::SORT_MAP_CACHE_SECONDS),
                fn (): array => $this->parseUpstreamSortResponse(
                    $this->transport->get($supplier, '/cart/prolist', $this->transport->login($supplier))
                ),
            );
        } catch (\Throwable $exception) {
            Log::warning('[ZJMF 财务接口] 读取上游商品排序失败，左栏按上游返回的原序展示', [
                'supplier_id' => (int) $supplier->id,
                'message' => $exception->getMessage(),
            ]);

            return $this->emptySortMap();
        }

        return is_array($sortMap) ? array_replace($this->emptySortMap(), $sortMap) : $this->emptySortMap();
    }

    /**
     * @return array{
     *     group_sort: array<int, int>,
     *     group_name_sort: array<string, int>,
     *     group_name_id: array<string, int>,
     *     group_name_ambiguous: array<string, bool>,
     *     product_sort: array<int, int>,
     *     product_group: array<int, int>
     * }
     */
    private function emptySortMap(): array
    {
        return [
            'group_sort' => [],
            'group_name_sort' => [],
            'group_name_id' => [],
            'group_name_ambiguous' => [],
            'product_sort' => [],
            'product_group' => [],
        ];
    }

    private function sortMapCacheKey(Supplier $supplier): string
    {
        return 'zjmf:catalog-sort:'.md5((int) $supplier->id.'|'.(string) ($supplier->api_url ?? ''));
    }

    /**
     * 把 /cart/prolist 的三级结构（fgs[].group[].products[]）拆成几张查表。
     *
     * - group_sort：分组 id → 复合排序键（一级分组下标 × GROUP_SORT_STRIDE + 二级分组 order）
     * - group_name_sort / group_name_id：分组名（含「一级 / 二级」全路径与裸二级名）→ 排序键 / 分组 id，
     *   供 /cart/all 不返回分组 id 的版本回退匹配；同名分组属于不同一级分组时直接弃用该名字
     * - product_sort / product_group：商品 id → 组内 order / 所属二级分组 id
     *
     * @return array{
     *     group_sort: array<int, int>,
     *     group_name_sort: array<string, int>,
     *     group_name_id: array<string, int>,
     *     group_name_ambiguous: array<string, bool>,
     *     product_sort: array<int, int>,
     *     product_group: array<int, int>
     * }
     */
    private function parseUpstreamSortResponse(array $response): array
    {
        $sortMap = $this->emptySortMap();

        if (! $this->isSuccessfulUpstreamResponse($response)) {
            return $sortMap;
        }

        $payload = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $firstGroups = is_array($payload['fgs'] ?? null) ? $payload['fgs'] : [];

        // 该接口的 fgs 是按 product_first_groups.order asc, id asc 取的，数组下标即一级分组真实次序
        $firstGroupIndex = 0;

        foreach ($firstGroups as $firstGroup) {
            if (! is_array($firstGroup)) {
                continue;
            }

            $firstGroupName = $this->normalizeSortName($firstGroup['name'] ?? '');
            $secondGroups = is_array($firstGroup['group'] ?? null) ? $firstGroup['group'] : [];

            if ($secondGroups === []) {
                // 没有二级分组：一级分组本身就是商品的归属分组
                $groupId = (int) ($firstGroup['id'] ?? 0);
                $this->registerSortGroup($sortMap, $groupId, $this->composeSortOrder($firstGroupIndex), [$firstGroupName]);
                $this->collectUpstreamSortProducts($sortMap, $firstGroup['products'] ?? [], $groupId);
                $firstGroupIndex++;

                continue;
            }

            foreach ($secondGroups as $secondGroup) {
                if (! is_array($secondGroup)) {
                    continue;
                }

                $groupId = (int) ($secondGroup['id'] ?? 0);
                $groupName = $this->normalizeSortName($secondGroup['name'] ?? '');
                $groupSort = $this->composeSortOrder($firstGroupIndex, $this->readSortOrder($secondGroup));

                $this->registerSortGroup($sortMap, $groupId, $groupSort, [
                    $groupName,
                    $firstGroupName !== '' && $groupName !== '' ? "{$firstGroupName} / {$groupName}" : $groupName,
                ]);
                $this->collectUpstreamSortProducts($sortMap, $secondGroup['products'] ?? [], $groupId);
            }

            $firstGroupIndex++;
        }

        return $sortMap;
    }

    /**
     * @param  array<string, mixed>  $sortMap
     * @param  array<int, string>  $nameKeys
     */
    private function registerSortGroup(array &$sortMap, int $groupId, int $groupSort, array $nameKeys): void
    {
        if ($groupId > 0) {
            $sortMap['group_sort'][$groupId] = $groupSort;
        }

        foreach ($nameKeys as $nameKey) {
            $this->registerSortGroupName($sortMap, $nameKey, $groupId, $groupSort);
        }
    }

    /**
     * @param  array<string, mixed>  $sortMap
     */
    private function registerSortGroupName(array &$sortMap, string $nameKey, int $groupId, int $groupSort): void
    {
        if ($nameKey === '' || $groupId <= 0 || isset($sortMap['group_name_ambiguous'][$nameKey])) {
            return;
        }

        $existingId = $sortMap['group_name_id'][$nameKey] ?? null;
        if ($existingId === null) {
            $sortMap['group_name_id'][$nameKey] = $groupId;
            $sortMap['group_name_sort'][$nameKey] = $groupSort;

            return;
        }

        // 同名分组分属不同一级分组（如两个一级分组下都有「美国」）：按名字硬猜会张冠李戴，弃用这个名字
        if ($existingId !== $groupId) {
            $sortMap['group_name_ambiguous'][$nameKey] = true;
            unset($sortMap['group_name_id'][$nameKey], $sortMap['group_name_sort'][$nameKey]);
        }
    }

    /**
     * @param  array<string, mixed>  $sortMap
     */
    private function collectUpstreamSortProducts(array &$sortMap, mixed $products, int $groupId): void
    {
        if (! is_array($products)) {
            return;
        }

        $position = 0;

        foreach ($products as $product) {
            if (! is_array($product)) {
                continue;
            }

            $productId = (int) ($product['id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }

            // 该接口的商品按 products.order asc 取，字段缺失时用数组下标兜底
            $sortMap['product_sort'][$productId] = $this->readSortOrder($product) ?? $position;

            // 商品自带 gid（所属二级分组 id），优先用它；没有再退回当前遍历到的分组
            $productGroupId = (int) ($product['gid'] ?? 0);
            if ($productGroupId <= 0) {
                $productGroupId = $groupId;
            }

            if ($productGroupId > 0) {
                $sortMap['product_group'][$productId] = $productGroupId;
            }

            $position++;
        }
    }

    private function readSortOrder(array $item): ?int
    {
        foreach (['order', 'sort_order', 'sort', 'weight'] as $key) {
            if (! array_key_exists($key, $item)) {
                continue;
            }

            if (is_numeric($item[$key])) {
                return (int) $item[$key];
            }
        }

        return null;
    }

    private function composeSortOrder(int $firstGroupIndex, ?int $groupOrder = null): int
    {
        return $firstGroupIndex * self::GROUP_SORT_STRIDE + ($groupOrder ?? 0);
    }

    private function isSuccessfulUpstreamResponse(array $response): bool
    {
        if (array_key_exists('status', $response)) {
            return (int) ($response['status'] ?? 0) === 200;
        }

        if (array_key_exists('code', $response)) {
            return in_array((int) ($response['code'] ?? -1), [0, 200], true);
        }

        return true;
    }

    /** 跨接口按分组名匹配时的归一键：去首尾空白、合并内部空白、转小写 */
    private function normalizeSortName(mixed $name): string
    {
        $name = is_scalar($name) ? (string) $name : '';
        $name = preg_replace('/\s+/u', ' ', trim($name)) ?? '';

        return Str::lower($name);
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
     * 给选中商品补充试用配置（catalog /cart/all 不含 ontrial，需要逐商品拉）。
     *
     * 上游试用信息在 /cart/get_product_config 里：data.products.pay_type（JSON，
     * 含 pay_ontrial_status/cycle/cycle_type/num/num_rule/condition）与
     * data.product_pricings 的 ontrial 价格行。这里按批并发拉取并归一成
     * 与 HostingPanelApi catalog 相同的 ontrial_* 字段名，试用导入/同步
     * （buildImportedTrialPayload）零改动即可消费。
     *
     * 版本兼容（实测 3.7.6 与 3.8.0 解密源）：两版该接口的 data.products
     * 都含 pay_type——3.7.6 是 find() 整行直出；3.8.0 过了
     * UpstreamProductExposurePolicy::forSync() 白名单，但 SYNC_FIELDS 显式
     * 包含 pay_type。product_pricings 两版都是 pricing 整行（含 ontrial /
     * ontrialfee）。pay_type JSON 内部键名两版一致。因此无需按版本分支；
     * pay_type 缺试用键（上游从未配置）时按「未开试用」归一，属正确语义。
     *
     * @param  array<int, array<string, mixed>>  $products
     * @param  array<int, int>  $selectedIds
     * @return array<int, array<string, mixed>>
     */
    public function hydrateSelectedTrial(Supplier $supplier, array $products, array $selectedIds): array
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

        $trialMap = $this->fetchBatchProductTrial($supplier, array_keys($productsById));

        if ($trialMap === []) {
            return $products;
        }

        return collect($products)
            ->map(function (array $product) use ($trialMap): array {
                $productId = (int) ($product['id'] ?? 0);
                $trial = $trialMap[$productId] ?? null;

                if (! is_array($trial) || $trial === []) {
                    return $product;
                }

                return array_replace($product, $trial);
            })
            ->values()
            ->all();
    }

    /**
     * 批量拉取试用配置（并发 + WAF 回退，与价格批量同一套通道）。
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchBatchProductTrial(Supplier $supplier, array $productIds, int $chunkSize = 8): array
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
            try {
                $responses = $this->productConfig()->fetchMany($supplier, $chunk);
            } catch (\Throwable $exception) {
                Log::warning('[ZJMF 财务接口] 批量试用并发拉取失败，回退串行', [
                    'supplier_id' => $supplier->id,
                    'message' => $exception->getMessage(),
                ]);

                $responses = [];
            }

            foreach ($chunk as $productId) {
                $response = $responses[$productId] ?? null;

                if (is_array($response)) {
                    $trial = $this->extractTrialFromResponse($response);

                    if ($trial !== []) {
                        $results[$productId] = $trial;

                        continue;
                    }
                }

                // 并行通道未拿到（如 WAF 挑战页），回退串行（含挑战页 cookie 自动重试）
                try {
                    $response = $this->productConfig()->fetch($supplier, $productId);
                    $trial = $this->extractTrialFromResponse($response);

                    if ($trial !== []) {
                        $results[$productId] = $trial;
                    }
                } catch (\Throwable $exception) {
                    Log::warning('[ZJMF 财务接口] 单个商品试用补充失败', [
                        'supplier_id' => $supplier->id,
                        'product_id' => $productId,
                        'message' => $exception->getMessage(),
                    ]);
                }
            }
        }

        return $results;
    }

    /**
     * 从 /cart/get_product_config 响应中提取试用配置。
     *
     * pay_type JSON 的 pay_ontrial_status=1 且时长 > 0 且 pay_ontrial_num != 0
     * 才视为提供试用（与本地 Product::hasTrial 同口径）；试用价取默认币种
     * pricing 行的 ontrial（>= 0 有效），试用设置费（ontrialfee）本地无对应
     * 语义，忽略不计。
     *
     * @return array<string, mixed>
     */
    private function extractTrialFromResponse(array $response): array
    {
        $data = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $productRow = is_array($data['products'] ?? null) ? $data['products'] : [];

        if ($productRow === []) {
            return [];
        }

        $payType = (array) json_decode((string) ($productRow['pay_type'] ?? ''), true);
        $status = (int) ($payType['pay_ontrial_status'] ?? 0) === 1;
        $cycle = max((int) ($payType['pay_ontrial_cycle'] ?? 0), 0);
        $cycleType = strtolower(trim((string) ($payType['pay_ontrial_cycle_type'] ?? 'day')));
        $cycleType = $cycleType === 'hour' ? 'hour' : 'day';
        $maxPerUser = (int) ($payType['pay_ontrial_num'] ?? 1);
        $numRule = (int) ($payType['pay_ontrial_num_rule'] ?? 0) === 1 ? 1 : 0;
        $conditions = array_values(array_intersect(
            ['email', 'phone', 'wechat', 'realname'],
            array_map('strval', (array) ($payType['pay_ontrial_condition'] ?? []))
        ));

        $enabled = $status && $cycle > 0 && $maxPerUser !== 0;

        // 上游 ontrial<0（常见 -1）表示「未配置试用价」，不是 0 元免费试用。
        // 未配置时必须把试用判为不可用，否则本地会导入一个免费的试用商品。
        $trialPrice = null;
        $pricings = is_array($data['product_pricings'] ?? null) ? $data['product_pricings'] : [];
        foreach ($pricings as $pricing) {
            if (! is_array($pricing)) {
                continue;
            }

            $type = trim((string) ($pricing['type'] ?? ''));
            if ($type !== '' && $type !== 'product') {
                continue;
            }

            if (is_numeric($pricing['ontrial'] ?? null) && (float) $pricing['ontrial'] >= 0) {
                $trialPrice = (float) $pricing['ontrial'] > 0 ? number_format((float) $pricing['ontrial'], 2, '.', '') : null;
            }

            break;
        }

        $enabled = $enabled && $trialPrice !== null;

        return [
            'ontrial' => $enabled ? 1 : 0,
            'ontrial_cycle' => $enabled ? min($cycle, $cycleType === 'hour' ? 8760 : 3650) : 0,
            'ontrial_cycle_type' => $cycleType,
            'ontrial_price' => $enabled ? (string) $trialPrice : '0.00',
            'ontrial_max_per_user' => $enabled ? $maxPerUser : 0,
            'ontrial_num_rule' => $enabled ? $numRule : 0,
            'ontrial_conditions' => $enabled ? $conditions : [],
        ];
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

    /**
     * @param  array<string, mixed>  $sortMap  见 fetchUpstreamSortMap()；空数组表示上游没有排序信息
     * @return array{groups: array<int, array<string, mixed>>, products: array<int, array<string, mixed>>}
     */
    private function normalizeProductCatalog(array $response, array $sortMap = []): array
    {
        $payload = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $groupedProducts = [];
        $flatProducts = [];
        $groupMeta = [];

        $this->collectCartCatalogProducts(
            is_array($payload['products'] ?? null) ? $payload['products'] : [],
            '',
            $groupedProducts,
            $flatProducts,
            $sortMap,
            $groupMeta,
        );

        return [
            'groups' => $this->sortCatalogGroups($groupedProducts, $groupMeta),
            'products' => $this->sortCatalogProducts($flatProducts),
        ];
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $groupedProducts
     * @param  array<string, array{id: int|null, sort_order: int|null}>  $groupMeta
     * @return array<int, array<string, mixed>>
     */
    private function sortCatalogGroups(array $groupedProducts, array $groupMeta): array
    {
        $groups = collect($groupedProducts)
            ->map(fn (array $items, string $label): array => [
                // key 仍按 label 生成，既有消费方不依赖上游分组 id
                'key' => 'group-'.md5($label),
                'label' => $label,
                'id' => $groupMeta[$label]['id'] ?? null,
                'sort_order' => $groupMeta[$label]['sort_order'] ?? null,
                'items' => $this->sortCatalogProducts($items),
            ])
            ->values()
            ->all();

        usort($groups, fn (array $left, array $right): int => $this->compareSortKeys(
            [$left['sort_order'], $left['id']],
            [$right['sort_order'], $right['id']],
        ));

        return $groups;
    }

    /**
     * @param  array<int, array<string, mixed>>  $products
     * @return array<int, array<string, mixed>>
     */
    private function sortCatalogProducts(array $products): array
    {
        $sorted = array_values($products);

        usort($sorted, fn (array $left, array $right): int => $this->compareSortKeys(
            [$left['upstream_group_sort'] ?? null, $left['sort_order'] ?? null, $left['id'] ?? null],
            [$right['upstream_group_sort'] ?? null, $right['sort_order'] ?? null, $right['id'] ?? null],
        ));

        return $sorted;
    }

    /**
     * 逐级比较排序键：缺值（null / 非数字）视为最大排在最后；键全等时由 usort 的稳定性保持上游原序。
     *
     * @param  array<int, mixed>  $left
     * @param  array<int, mixed>  $right
     */
    private function compareSortKeys(array $left, array $right): int
    {
        return $this->normalizeSortKeys($left) <=> $this->normalizeSortKeys($right);
    }

    /**
     * @param  array<int, mixed>  $keys
     * @return array<int, int>
     */
    private function normalizeSortKeys(array $keys): array
    {
        return array_map(
            static fn (mixed $value): int => is_numeric($value) ? (int) $value : PHP_INT_MAX,
            $keys,
        );
    }

    /**
     * @param  array<int, mixed>  $entries
     * @param  array<string, array<int, array<string, mixed>>>  $groupedProducts
     * @param  array<int, array<string, mixed>>  $flatProducts
     * @param  array<string, mixed>  $sortMap
     * @param  array<string, array{id: int|null, sort_order: int|null}>  $groupMeta
     */
    private function collectCartCatalogProducts(
        array $entries,
        string $parentLabel,
        array &$groupedProducts,
        array &$flatProducts,
        array $sortMap,
        array &$groupMeta,
        ?int $enclosingGroupSort = null,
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
                $groupSort = $this->resolveCatalogGroupSort($entry, $label, $sortMap, $enclosingGroupSort);
                $groupMeta[$label] = [
                    'id' => $this->resolveCatalogGroupId($entry, $label, $sortMap),
                    'sort_order' => $groupSort,
                ];
                $this->collectCartCatalogProducts(
                    $children,
                    $label,
                    $groupedProducts,
                    $flatProducts,
                    $sortMap,
                    $groupMeta,
                    $groupSort,
                );

                continue;
            }

            $productId = (int) ($entry['id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }

            $groupLabel = $parentLabel !== '' ? $parentLabel : '未分组';
            $productGroupId = (int) ($sortMap['product_group'][$productId] ?? 0);
            // 商品所属二级分组的排序键；商品不在 prolist 里（如已隐藏）时退回所属分组的排序键
            $upstreamGroupSort = $sortMap['group_sort'][$productGroupId] ?? $enclosingGroupSort;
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
                // 上游排序字段：前端按 (upstream_group_sort, sort_order, id) 排左栏；非魔方上游或排序接口不可用时为 null
                'sort_order' => $sortMap['product_sort'][$productId] ?? null,
                'upstream_group_sort' => $upstreamGroupSort,
            ]);

            $groupedProducts[$groupLabel] ??= [];
            $groupedProducts[$groupLabel][] = $item;
            $flatProducts[] = $item;
        }
    }

    /**
     * 分组排序键：优先按上游分组 id 命中，id 对不上（/cart/all 某些版本不返回分组 id）时按分组名回退。
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $sortMap
     */
    private function resolveCatalogGroupSort(array $entry, string $label, array $sortMap, ?int $parentGroupSort): ?int
    {
        $groupId = $this->catalogGroupEntryId($entry);
        if ($groupId > 0) {
            $byId = $sortMap['group_sort'][$groupId] ?? null;
            if ($byId !== null) {
                return (int) $byId;
            }
        }

        $byName = $sortMap['group_name_sort'][$this->normalizeSortName($label)] ?? null;

        // 自身排序值取不到时贴着上级分组排，而不是甩到整个列表末尾
        return $byName !== null ? (int) $byName : $parentGroupSort;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $sortMap
     */
    private function resolveCatalogGroupId(array $entry, string $label, array $sortMap): ?int
    {
        $groupId = $this->catalogGroupEntryId($entry);
        if ($groupId > 0) {
            return $groupId;
        }

        $mappedId = (int) ($sortMap['group_name_id'][$this->normalizeSortName($label)] ?? 0);

        return $mappedId > 0 ? $mappedId : null;
    }

    /**
     * /cart/all 的分组节点 id 只在上游给了纯数字时可用（旧版会给字符串别名，不能当 id 用）。
     *
     * @param  array<string, mixed>  $entry
     */
    private function catalogGroupEntryId(array $entry): int
    {
        $rawId = $entry['id'] ?? null;

        return is_numeric($rawId) ? (int) $rawId : 0;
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
                    // 上游普遍不填 unit，缺失时按数量型 option_type 取魔方默认单位
                    'unit' => ProductConfigOptionPresenter::resolveUnit($item),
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
