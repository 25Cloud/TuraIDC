<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\BillingCycle;
use App\Models\Product;
use App\Models\ThirdProductGroup;
use App\Support\ProductConfigOptionPresenter;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * 上游商品数据转换：把 TuraIDC 商品结构映射成魔方财务上游协议期望的结构。
 *
 * 对齐点（魔方财务侧）：
 *   - cart/all                  -> data.products(分组数组) + data.count + data.currency
 *   - api/product/proinfo       -> data.info[{id,name,location_version,stock_control,qty}] + data.currency
 *   - api/product/prodetail     -> data.detail[{pid => 商品全量 + product_pricings + flag}]
 *   - cart/get_product_config   -> data = products + product_pricings + flag + config_groups 等
 *   - cart/ontrialmax           -> data.product{ontrial,qty}（qty 为每用户上限，0=不限）
 *   - cart/stock_control        -> data.product{qty,stock_control,hidden}
 *
 * products 字段清单对齐 ProductModel::syncProduct 的读取点
 * （type/description/host/password/pay_type/auto_setup/qty/pay_method/location_version
 *   /stock_control/retired/groupid/product_shopping_url 等）。
 */
class ProductService
{
    public const CURRENCY = 'CNY';

    /** TuraIDC 业务类型 -> 魔方财务 products.type */
    private const TYPE_MAP = [
        'cloud_server' => 'cloud',
        'game_cloud' => 'cloud',
        'cloud_desktop' => 'cloud',
        'bare_metal' => 'dcim',
        'physical_machine' => 'dcim',
        'web_hosting' => 'hostingaccount',
        'cdn' => 'cdn',
        'domain' => 'domain',
        'other' => 'other',
    ];

    /**
     * 魔方财务 pricing 表周期价格列（config price_type 全量，含 fourly~tenly）。
     * 未配置的周期填 -1，魔方财务按「>=0 才算有效价格」处理。
     */
    private const PRICING_SETUP_MAP = [
        'onetime' => 'osetupfee',
        'hour' => 'hsetupfee',
        'day' => 'dsetupfee',
        'ontrial' => 'ontrialfee',
        'monthly' => 'msetupfee',
        'quarterly' => 'qsetupfee',
        'semiannually' => 'ssetupfee',
        'annually' => 'asetupfee',
        'biennially' => 'bsetupfee',
        'triennially' => 'tsetupfee',
        'fourly' => 'foursetupfee',
        'fively' => 'fivesetupfee',
        'sixly' => 'sixsetupfee',
        'sevenly' => 'sevensetupfee',
        'eightly' => 'eightsetupfee',
        'ninely' => 'ninesetupfee',
        'tenly' => 'tensetupfee',
    ];

    private readonly UpstreamCatalogCache $catalogCache;

    /**
     * 允许手工 new（有些调用方直接把服务 new 出来用），默认自建缓存器。
     */
    public function __construct(?UpstreamCatalogCache $catalogCache = null)
    {
        $this->catalogCache = $catalogCache ?? new UpstreamCatalogCache;
    }

    /**
     * cart/all：按三级分组聚合的上架商品列表。
     *
     * @return array{products: list<array{id:int,name:string,products:list<array>}>, count:int, currency:string}
     */
    public function all(): array
    {
        return $this->catalogCache->remember('all', [], fn (): array => $this->buildAll());
    }

    /**
     * @return array{products: list<array{id:int,name:string,products:list<array>}>, count:int, currency:string}
     */
    private function buildAll(): array
    {
        $products = $this->onSaleProducts();

        $groupNames = $this->groupNames(
            $products->map(static fn (Product $product): int => (int) ($product->product_group_id ?? 0))->all()
        );

        $groups = $products
            ->groupBy(static fn (Product $product): int => (int) ($product->product_group_id ?? 0))
            ->map(fn (Collection $items, int $gid): array => [
                'id' => $gid,
                'name' => $groupNames[$gid] ?? '未分组',
                'products' => $items
                    ->map(fn (Product $product): array => [
                        'id' => (int) $product->id,
                        'type' => $this->mapType((string) $product->product_type),
                        'name' => $this->productName($product),
                        'description' => (string) ($product->remark ?? ''),
                        // 试用（对齐魔方财务 api/product/proList 的 catalog 口径）：
                        // 下游据此在导入商品时带上「试用 N 天」入口与试用价
                        'ontrial' => $product->hasTrial() ? 1 : 0,
                        'ontrial_cycle' => (int) ($product->trial_days ?? 0),
                        'ontrial_cycle_type' => $product->trialCycleType(),
                        'ontrial_price' => number_format($product->trialPrice(), 2, '.', ''),
                        'ontrial_max_per_user' => $product->trialMaxPerUser(),
                        'ontrial_conditions' => $product->trialConditions(),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        return [
            'products' => $groups,
            'count' => $products->count(),
            'currency' => self::CURRENCY,
        ];
    }

    /**
     * api/product/proinfo：商品版本/库存信息，供魔方财务比对 location_version 触发同步。
     *
     * @param  list<int>  $pids
     * @return array{info:list<array>, currency:string}
     */
    public function infos(array $pids): array
    {
        return $this->catalogCache->remember(
            'infos',
            ['pids' => array_values($pids)],
            fn (): array => $this->buildInfos($pids)
        );
    }

    /**
     * @param  list<int>  $pids
     * @return array{info:list<array>, currency:string}
     */
    private function buildInfos(array $pids): array
    {
        $products = $this->onSaleProducts($pids);

        return [
            'info' => $products
                ->map(fn (Product $product): array => [
                    'id' => (int) $product->id,
                    'name' => $this->productName($product),
                    'location_version' => $this->versionOf($product),
                    'stock_control' => $this->stockControlFlag($product),
                    'qty' => $this->stockQty($product),
                ])
                ->values()
                ->all(),
            'currency' => self::CURRENCY,
        ];
    }

    /**
     * api/product/prodetail：商品全量详情（结构与 cart/get_product_config 的 data 同构）。
     *
     * @param  list<int>  $pids  pids 为空时返回全部上架商品
     * @return array{detail:array<int,array>}
     */
    public function details(array $pids): array
    {
        return $this->catalogCache->remember(
            'details',
            ['pids' => array_values($pids)],
            fn (): array => $this->buildDetails($pids)
        );
    }

    /**
     * @param  list<int>  $pids
     * @return array{detail:array<int,array>}
     */
    private function buildDetails(array $pids): array
    {
        $detail = [];
        foreach ($this->onSaleProducts($pids) as $product) {
            $detail[(int) $product->id] = $this->productDetail($product);
        }

        return ['detail' => $detail];
    }

    /**
     * cart/get_product_config：单个商品完整配置。
     *
     * 结构对齐魔方财务读取点（ProductModel::syncProduct / ClientsServicesController /
     * Cron::syncUpstreamProductInfo）：
     *   data.products         商品本体（下游读 data.products.name 渲染产品名）
     *   data.product_pricings 价格行（按币种写入 pricing 表）
     *   data.flag             上游分成标记
     *   data.config_groups    配置项（options[].id / sub[].id 作为下游 upstream_id 落库）
     *
     * @return array{status:int,msg:string,data?:array}
     */
    public function config(int $pid): array
    {
        $product = $this->findOnSaleProduct($pid);

        if (! $product instanceof Product) {
            return ['status' => 400, 'msg' => '商品不存在或已下架'];
        }

        return [
            'status' => 200,
            'msg' => '请求成功',
            'data' => [
                'products' => $this->toProduct($product),
                'product_pricings' => [$this->toPricing($product)],
                'flag' => 0,
                'config_groups' => $this->configGroups($product),
                'config_links' => [],
                'customfields' => [],
                'advanced' => [],
            ],
        ];
    }

    /**
     * cart/ontrialmax：API 用户对该商品的试用/数量限制。
     *
     * 魔方财务把 data.product.qty 当 clientscount（每用户最大持有数）判定，
     * 0 = 不限制；这里不是库存语义，绝不能把库存数填进去——否则库存 3 会让
     * 每个用户最多买 3 台，售罄（0）时反而误判为不限购。库存拦截由
     * cart/stock_control 与下单预扣负责。
     *
     * @return array{status:int,msg:string,data?:array}
     */
    public function trialLimit(int $pid): array
    {
        $product = $this->findOnSaleProduct($pid);

        if (! $product instanceof Product) {
            return ['status' => 400, 'msg' => '商品不存在或已下架'];
        }

        return [
            'status' => 200,
            'msg' => '请求成功',
            'data' => [
                'product' => [
                    // 下游（魔方财务）据此显示「试用」入口：1=可试用。
                    // 具体时长与每人限制在 pay_type（pay_ontrial_cycle / num）里下发。
                    'ontrial' => $product->hasTrial() ? 1 : 0,
                    'qty' => 0,
                ],
            ],
        ];
    }

    /**
     * cart/stock_control：下游结算前的上游库存检查。
     *
     * 魔方财务（home/CartController::getQty）读 data.product.{qty,stock_control,hidden}：
     *   product 为空      -> 商品缺货，拦截下单
     *   product.hidden==1 -> 商品不存在，并把本地商品隐藏
     *   stock_control 且 qty<=0 -> 按库存不足拦截
     * 售罄（stock=0）必须返回 stock_control=1 + qty=0，让下游在下单前就拦住，
     * 而不是等本系统结算预扣时才失败（下游用户已付款，只能走退款）。
     *
     * @return array{status:int,msg:string,data:array}
     */
    public function stockControl(int $pid): array
    {
        $product = Product::query()->find($pid);

        if (! $product instanceof Product) {
            return [
                'status' => 200,
                'msg' => '请求成功',
                'data' => ['product' => []],
            ];
        }

        $hidden = (int) $product->status === 1 ? 0 : 1;

        return [
            'status' => 200,
            'msg' => '请求成功',
            'data' => [
                'product' => [
                    'qty' => $this->stockQty($product),
                    'stock_control' => $this->stockControlFlag($product),
                    'hidden' => $hidden,
                ],
            ],
        ];
    }

    /**
     * 单个商品的完整详情，供 cart/get_product_config 与 prodetail 复用。
     *
     * @return array<string, mixed>
     */
    private function productDetail(Product $product): array
    {
        return array_merge($this->toProduct($product), [
            'product_pricings' => [$this->toPricing($product)],
            'flag' => 0,
            'config_groups' => $this->configGroups($product),
            'config_links' => [],
            'customfields' => [],
            'advanced' => [],
        ]);
    }

    /**
     * products 全字段，字段名对齐魔方财务 products 表（syncProduct 直接落库）。
     *
     * @return array<string, mixed>
     */
    private function toProduct(Product $product): array
    {
        return [
            'id' => (int) $product->id,
            'gid' => (int) ($product->product_group_id ?? 0),
            'groupid' => 0,
            'type' => $this->mapType((string) $product->product_type),
            'name' => $this->productName($product),
            'description' => (string) ($product->remark ?? ''),
            // 魔方财务对 host 列做 json_decode 后直接取 ["show"]，空串会触发
            // null 数组访问告警；下发合法 JSON（show=0 不要求主机名）保持同行为
            'host' => '{"show":0}',
            'password' => '',
            'pay_type' => json_encode($this->payType($product), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'auto_setup' => (int) $product->auto_setup,
            'auto_terminate_days' => 0,
            'config_options_upgrade' => $this->hasUpgradeableConfigOptions($product) ? 1 : 0,
            'down_configoption_refund' => 0,
            'retired' => (int) $product->status === 1 ? 0 : 1,
            'is_featured' => 0,
            'allow_qty' => 1,
            'is_truename' => 0,
            'is_bind_phone' => 0,
            'qty' => $this->stockQty($product),
            'product_shopping_url' => '',
            'location_version' => $this->versionOf($product),
            'stock_control' => $this->stockControlFlag($product),
            'pay_method' => 'prepayment',
            'api_type' => '',
            'upstream_pid' => 0,
            'upstream_price_type' => 'fixed',
            'upstream_price_value' => 100,
            'hidden' => 0,
        ];
    }

    /**
     * 单币种（CNY）价格行，键名对齐魔方财务 pricing 表列。
     *
     * @return array<string, mixed>
     */
    private function toPricing(Product $product): array
    {
        $pricing = (array) $product->pricing;
        $setupFee = round((float) $product->setup_fee, 2);

        $row = [
            'code' => self::CURRENCY,
            'type' => 'product',
            'currency' => 1,
            'relid' => (int) $product->id,
        ];

        foreach (self::PRICING_SETUP_MAP as $cycle => $setupColumn) {
            $row[$cycle] = $this->priceForCycle($pricing, $cycle);
            $row[$setupColumn] = $setupFee;
        }

        // 试用价必须按本地试用开关上报：不能从 pricing 周期映射里取（那里是 -1），
        // 否则下游解析 ontrial<0 会认为「未配置试用价」而无法试用。
        // 试用设置费本地无对应语义，按 0（不是全局 setup_fee，避免把免费试用加成付费）。
        $row['ontrial'] = $product->hasTrial() ? round($product->trialPrice(), 2) : -1;
        $row['ontrialfee'] = 0;

        return $row;
    }

    /** 普通代理传站内价表，本地代理传已包含固定规格和账号折扣的周期价。 */
    public function pricingRow(int $productId, array $pricing, float $setupFee): array
    {
        $row = [
            'code' => self::CURRENCY,
            'type' => 'product',
            'currency' => 1,
            'relid' => $productId,
        ];

        foreach (self::PRICING_SETUP_MAP as $cycle => $setupColumn) {
            $row[$cycle] = $this->priceForCycle($pricing, $cycle);
            $row[$setupColumn] = $setupFee;
        }

        return $row;
    }

    /**
     * 从 TuraIDC pricing 映射中取指定魔方周期价格；未配置返回 -1。
     *
     * @param  array<string, mixed>  $pricing
     */
    private function priceForCycle(array $pricing, string $cycle): int|float
    {
        foreach ($pricing as $key => $amount) {
            if (BillingCycle::normalize((string) $key) === BillingCycle::normalize($cycle)) {
                return is_numeric($amount) ? round((float) $amount, 2) : -1;
            }
        }

        return -1;
    }

    /**
     * 计费方式：免费 / 一次性 / 周期。
     *
     * @return array{pay_type:string,pay_ontrial_status:int,clientscount_rule:int}
     */
    private function payType(Product $product): array
    {
        $configured = [];
        foreach ((array) $product->pricing as $cycle => $amount) {
            $normalized = BillingCycle::normalize((string) $cycle);
            if ($normalized !== '' && is_numeric($amount) && (float) $amount >= 0) {
                $configured[$normalized] = true;
            }
        }

        $payType = match (true) {
            isset($configured[BillingCycle::FREE]) || $configured === [] => 'free',
            count($configured) === 1 && isset($configured[BillingCycle::ONE_TIME]) => 'onetime',
            default => 'recurring',
        };

        return [
            'pay_type' => $payType,
            // 试用：下游（魔方财务）读这几个键决定「试用 N 天」入口。
            // 我们本地用 trial_* 列表达，这里合成魔方口径（时长按天、每人限一次）。
            'pay_ontrial_status' => $product->hasTrial() ? 1 : 0,
            'pay_ontrial_cycle' => (int) ($product->trial_days ?? 0),
            // 与本地 trial_cycle_type 同口径（day / hour），下游按此算 nextduedate
            'pay_ontrial_cycle_type' => $product->trialCycleType(),
            // 每人最多试用台数（-1 不限，0 不允许），与魔方 pay_ontrial_num 同语义
            'pay_ontrial_num' => $product->trialMaxPerUser(),
            'pay_ontrial_num_rule' => $product->trialCountsActiveOnly() ? 1 : 0,
            // 试用资格：email / phone / wechat / realname（下游据此做下单校验）
            'pay_ontrial_condition' => $product->trialConditions(),
            'clientscount_rule' => 0,
        ];
    }

    private function mapType(string $type): string
    {
        return self::TYPE_MAP[$type] ?? self::TYPE_MAP['other'];
    }

    private function productName(Product $product): string
    {
        $custom = trim((string) ($product->custom_display_name ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        $supplier = trim((string) ($product->supplier_product_name ?? ''));
        if ($supplier !== '') {
            return $supplier;
        }

        // name 访问器回退到规格展示名（如 "2 vCPU 4G"），下游无自定义名时仍可读
        $name = trim((string) $product->name);

        return $name !== '' ? $name : '商品 #'.$product->id;
    }

    private function versionOf(Product $product): int
    {
        $updatedAt = $product->updated_at;

        return $updatedAt instanceof CarbonInterface ? $updatedAt->getTimestamp() : time();
    }

    /**
     * 库存数量投影：-1（不限量）与 0（售罄）都投影为 0，由 stockControl 标记区分。
     */
    private function stockQty(Product $product): int
    {
        $stock = (int) $product->stock;

        return $stock > 0 ? $stock : 0;
    }

    /**
     * 库存控制标记，对齐本系统下单语义（assertProductCanBeProvisioned 只对
     * stock>=0 拦截）：-1 才是不限量；0 表示售罄，必须照常下发控制标记，
     * 否则下游会把售罄商品当不限量继续售卖。
     */
    private function stockControlFlag(Product $product): int
    {
        return (int) $product->stock >= 0 ? 1 : 0;
    }

    private function groupName(int $groupId): string
    {
        if ($groupId <= 0) {
            return '未分组';
        }

        $group = ThirdProductGroup::query()->find($groupId);

        return $group ? trim((string) $group->name) ?: '未分组' : '未分组';
    }

    /**
     * 一次性取回多个三级分组名，避免按分组逐个查库（809 个商品曾打出几十条 N+1）。
     *
     * @param  list<int>  $groupIds
     * @return array<int, string>
     */
    private function groupNames(array $groupIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $groupIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        $names = [];

        foreach (ThirdProductGroup::query()->whereIn('id', $ids)->get(['id', 'name']) as $group) {
            $name = trim((string) $group->name);
            $names[(int) $group->id] = $name !== '' ? $name : '未分组';
        }

        return $names;
    }

    /**
     * 单个上架商品（含全部列）。原先用 onSaleProducts()->firstWhere() 会先取回全部
     * 800+ 行带大 JSON 的商品再筛一条，改成按 id 直查。
     */
    private function findOnSaleProduct(int $pid): ?Product
    {
        if ($pid <= 0) {
            return null;
        }

        return Product::query()
            ->where('status', 1)
            ->where('id', $pid)
            ->first();
    }

    /**
     * 上架商品集合；pids 非空时按 id 过滤（pids 为空返回全部）。
     *
     * 注意：这里不能收窄列。`products` 没有 name 列，商品名走 Product::getNameAttribute 的
     * 访问器回退到 ProductDisplayNameResolver，它依赖 custom_display_name 之外的规格列；
     * 少取一列会让下游看到的名字变化。
     *
     * @param  list<int>  $pids
     */
    private function onSaleProducts(array $pids = []): Collection
    {
        $query = Product::query()
            ->where('status', 1)
            ->orderBy('sort_order');

        if ($pids !== []) {
            $query->whereIn('id', $pids);
        }

        return $query->get();
    }

    /**
     * 是否存在可升级配置项（供 config_options_upgrade 标记）。
     */
    private function hasUpgradeableConfigOptions(Product $product): bool
    {
        return $this->configGroups($product) !== [];
    }

    /**
     * 组装魔方财务 config_groups 结构（同步产品配置项）。
     * 对齐 ProductModel::syncProduct 读取点：config_groups[].id/name/description/options[]，
     * options[].id/sub[].id 作为 upstream_id 落库，sub[].pricings 按币种写入 pricing 表。
     *
     * @return list<array<string, mixed>>
     */
    private function configGroups(Product $product): array
    {
        $groupId = (int) $product->id;
        $options = [];
        $sortOrder = 0;

        foreach ((array) ($product->config_options ?? []) as $item) {
            $item = (array) $item;
            if (! $this->isSyncableConfigItem($item)) {
                continue;
            }

            $optionId = (int) ($item['id'] ?? 0);
            if ($optionId <= 0) {
                continue;
            }

            $isOs = $this->isOsConfigItem($item);

            $subs = [];
            $subSort = 0;
            foreach ((array) ($item['sub'] ?? []) as $sub) {
                $sub = (array) $sub;
                if ((int) ($sub['hidden'] ?? 0) === 1) {
                    continue;
                }
                $subId = (int) ($sub['id'] ?? 0);
                if ($subId <= 0) {
                    continue;
                }
                $pricings = $this->subPricings($sub);
                if ($pricings === []) {
                    // OS 子项免费下发 0 价行：下游购物车结算按
                    // pricing 表 join 校验子项，无价格行会直接 400；
                    // 非 OS 子项无价则不参与同步（保持商务语义）。
                    if (! $isOs) {
                        continue;
                    }
                    $pricings = $this->zeroPricings();
                }
                $subs[] = [
                    'id' => $subId,
                    'config_id' => $optionId,
                    'option_name' => $this->subOptionName($sub, $isOs),
                    'sort_order' => $subSort++,
                    'hidden' => 0,
                    'pricings' => $pricings,
                ];
            }

            if ($subs === []) {
                continue;
            }

            $options[] = [
                'id' => $optionId,
                'gid' => $groupId,
                'option_name' => (string) ($item['option_name'] ?? $item['name'] ?? '配置项 #'.$optionId),
                'option_type' => $this->mapConfigOptionType($item),
                'qty_minimum' => (int) ($item['qty_minimum'] ?? 0),
                // 下游魔方购物车对数量型回传值做 qty_maximum 收口（ConfigOptions::filterConfigOptions
                // 的 min/max 钳制），传 0 会把客户选的数量钳成 0；必须透传真实上限。
                // 数量型 option_type 也带 qty_maximum，单选型为 0 属正常（无钳制语义）。
                'qty_maximum' => (int) ($item['qty_maximum'] ?? 0),
                'order' => $sortOrder++,
                'hidden' => 0,
                'is_rebate' => 1,
                'qty_stage' => max((int) ($item['qty_stage'] ?? 1), 1),
                // 下游模板按 {$option.unit} 渲染数量单位；空串等于让下游购买页
                // 也没有单位（与官网同一问题）。缺失时按 option_type 取魔方默认。
                'unit' => ProductConfigOptionPresenter::resolveUnit($item),
                'senior' => 0,
                'auto' => 1,
                'upgrade' => 1,
                'sub' => $subs,
            ];
        }

        if ($options === []) {
            return [];
        }

        return [[
            'id' => $groupId,
            'name' => '产品配置',
            'description' => '',
            'options' => $options,
        ]];
    }

    /**
     * 可同步配置项过滤：跳过隐藏项与缺失 id 的项。
     *
     * OS 项（option_type=5 / field=os）必须下发：下游购物车的系统选择、
     * 服务详情「当前 OS」、重装列表全部读取该选项（judgeOs）。
     *
     * @param  array<string, mixed>  $item
     */
    private function isSyncableConfigItem(array $item): bool
    {
        if ((int) ($item['hidden'] ?? 0) === 1) {
            return false;
        }
        if ((int) ($item['id'] ?? 0) <= 0) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isOsConfigItem(array $item): bool
    {
        return (int) ($item['option_type'] ?? -1) === 5
            || trim((string) ($item['field'] ?? '')) === 'os';
    }

    /**
     * TuraIDC 配置项类型 -> 魔方财务 option_type
     * （5=OS（judgeOs），4=quantity 数量型，1=dropdown 选择型）。
     * 范围型（RANGE_TYPES 或 option_mode=range）按数量型同步，升级时魔方财务传 qty。
     *
     * @param  array<string, mixed>  $item
     */
    private function mapConfigOptionType(array $item): int
    {
        if ($this->isOsConfigItem($item)) {
            return 5;
        }

        $type = (int) ($item['option_type'] ?? -1);
        $isRange = in_array($type, [4, 7, 9, 11, 14, 15, 16, 17, 18, 19], true)
            || trim((string) ($item['option_mode'] ?? '')) === 'range';

        return $isRange ? 4 : 1;
    }

    /**
     * 子项价格 -> 魔方财务 pricing 行（单币种 CNY，type=configoptions）。
     * 无任何有效价格时返回空数组（该子项不参与升级）。
     *
     * @param  array<string, mixed>  $sub
     * @return list<array<string, mixed>>
     */
    private function subPricings(array $sub): array
    {
        $pricing = is_array($sub['pricing'] ?? null) ? $sub['pricing'] : [];
        $row = [
            'code' => self::CURRENCY,
            'type' => 'configoptions',
            'currency' => 1,
            'relid' => 0,
        ];
        $hasPrice = false;

        foreach (self::PRICING_SETUP_MAP as $cycle => $setupColumn) {
            $price = $this->priceForCycle($pricing, $cycle);
            $row[$cycle] = $price;
            $row[$setupColumn] = 0;
            if ($price >= 0) {
                $hasPrice = true;
            }
        }

        return $hasPrice ? [$row] : [];
    }

    /**
     * OS 子项零价行（全部周期 0 元）：满足下游购物车按 pricing 行 join 校验子项的硬约束。
     *
     * @return list<array<string, mixed>>
     */
    private function zeroPricings(): array
    {
        $row = [
            'code' => self::CURRENCY,
            'type' => 'configoptions',
            'currency' => 1,
            'relid' => 0,
        ];
        foreach (self::PRICING_SETUP_MAP as $cycle => $setupColumn) {
            $row[$cycle] = 0;
            $row[$setupColumn] = 0;
        }

        return [$row];
    }

    /**
     * 子项名称：魔方财务用 "值|名称" 分隔展示。
     *
     * OS 子项强制两段式：下游重装按 explode('|', option_name) 取
     * [0]=值（回传 mos 校验）、[1]=显示名，缺段会触发未定义索引。
     *
     * @param  array<string, mixed>  $sub
     */
    private function subOptionName(array $sub, bool $isOs = false): string
    {
        $label = trim((string) ($sub['option_name'] ?? ''));
        $value = trim((string) ($sub['option_name_first'] ?? $sub['value'] ?? $sub['id'] ?? ''));

        $name = '';
        if ($value !== '' && $label !== '' && $value !== $label) {
            $name = $value.'|'.$label;
        } elseif ($label !== '' || $value !== '') {
            $name = $label !== '' ? $label : $value;
        }

        if ($isOs && $name !== '' && ! str_contains($name, '|')) {
            $name = $name.'|'.$name;
        }

        return $name;
    }
}
