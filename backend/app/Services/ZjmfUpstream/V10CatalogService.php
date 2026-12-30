<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\BillingCycle;
use App\Constants\ProductType;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\Finance\CheckoutService;
use App\Support\Money;
use App\Support\RichHtmlSanitizer;
use App\Support\TextSanitizer;
use Illuminate\Database\Eloquent\Builder;

class V10CatalogService
{
    public function __construct(
        private readonly V10ProductOptions $options,
        private readonly CheckoutService $checkout,
    ) {}

    /**
     * 供配置、报价和订购入口复用 V10 商品准入；不适用于存量实例管理。
     */
    public function findProduct(int $id): ?Product
    {
        return $this->findEntry($id, native: true)['product'] ?? null;
    }

    public function cloud(int $id): V10CloudOptions
    {
        return $this->findEntry($id, native: true)['cloud'] ?? throw new BusinessException('商品不可用');
    }

    /** 财务添加 V10 供应商时，按 data.list 计数，始终显示公开起价。 */
    public function nativeListing(): array
    {
        $list = [];
        foreach ($this->entries(newestFirst: true, native: true) as [$product, $startingPrice]) {
            $list[] = $this->productFields($product, $startingPrice) + ['mode' => ''];
        }

        return ['list' => $list, 'currency_code' => ProductService::CURRENCY];
    }

    /** 财务按商品行的 module 选择导入类型，分组使用实际挂载商品的末级分组。 */
    public function nativeGroups(): array
    {
        $groups = [];
        $order = [];
        foreach ($this->entries(native: true) as [$product]) {
            $group = $product->productGroup;
            if (! $group instanceof ThirdProductGroup) {
                continue;
            }

            $order[$group->id] = $group->sort_order;
            $groups[$group->id] ??= [
                'id' => (int) $group->id,
                'name' => TextSanitizer::cleanHtml($group->name),
                'products' => [],
            ];
            $groups[$group->id]['products'][] = [
                'id' => (int) $product->id,
                'name' => $this->productName($product),
                'description' => RichHtmlSanitizer::sanitize((string) $product->description),
                'module' => 'mf_cloud',
                'sgs_module' => null,
                'res_module' => null,
            ];
        }

        uksort($groups, static fn (int $a, int $b) => [$order[$a], $a] <=> [$order[$b], $b]);

        return ['products' => array_values($groups), 'currency' => ProductService::CURRENCY];
    }

    /** 接口代理仅导入商品信息，实际选配由下游向上游实时请求。 */
    public function nativeDetail(int $id, ?User $user): ?array
    {
        $fields = $this->detailFields($id, $user);
        if ($fields === null) {
            return null;
        }

        return [
            'product' => $fields + [
                'cancel_control' => 0,
                'custom_host_name' => 0,
                'custom_host_name_prefix' => '',
                'custom_host_name_string_allow' => '',
                'custom_host_name_string_length' => 0,
                'renew_rule' => 'due',
                'natural_month_prepaid' => 0,
            ],
            'self_defined_field' => [],
            'other_params' => [],
            'data_center_map_group' => [],
        ];
    }

    private function detailFields(int $id, ?User $user): ?array
    {
        $entry = $this->findEntry($id, native: true);
        if ($entry === null) {
            return null;
        }

        ['product' => $product, 'priceOptions' => $priceOptions] = $entry;
        try {
            $startingPrice = $this->startingPriceForUser($product, $user, $priceOptions);
        } catch (BusinessException) {
            throw new BusinessException('商品价格暂不可用，请联系上游');
        }

        $fields = $this->productFields($product, $startingPrice);
        $fields['auto_setup'] = (int) $product->auto_setup;

        return $fields;
    }

    /** @return \Generator<int, array{Product, array{price: float, cycle: string}}> */
    private function entries(bool $newestFirst = false, bool $native = false): \Generator
    {
        $query = $this->catalogQuery();
        if ($newestFirst) {
            $query->orderByDesc('id');
        } else {
            $query->orderBy('sort_order')->orderBy('id');
        }

        // 分批读取含镜像列表的配置，避免自动开放时一次载入全站商品。
        foreach ($query->lazy(50) as $product) {
            $entry = $this->entry($product, $native);
            if ($entry !== null) {
                yield [$product, $entry['startingPrice']];
            }
        }
    }

    private function findEntry(int $id, bool $native = false): ?array
    {
        $product = $this->catalogQuery()->find($id);

        return $product instanceof Product ? $this->entry($product, $native) : null;
    }

    /** @return Builder<Product> */
    private function catalogQuery(): Builder
    {
        return $this->visibleQuery()
            ->unless(config('services.zjmf_upstream.v10_all_products') === true,
                fn (Builder $query) => $query->whereKey($this->allowedIds()));
    }

    /** @return Builder<Product> */
    private function visibleQuery(): Builder
    {
        // 商品种类隐藏到一级分组同步完成前，目录和按编号直读也必须同时关闭。
        $hidden = array_column(array_filter(ProductType::items(), static fn (array $item) => $item['is_hidden']), 'value');

        return Product::query()
            ->onSale()
            ->whereHas('productGroup', fn (Builder $leaf) => $leaf
                ->where('is_visible', 1)
                ->whereHas('secondProductGroup', fn (Builder $parent) => $parent
                    ->where('is_visible', 1)
                    ->whereHas('firstProductGroup', fn (Builder $root) => $root
                        ->where('is_visible', 1)->whereNotIn('code', $hidden))))
            ->with('productGroup.secondProductGroup.firstProductGroup');
    }

    /** @return list<int> */
    private function allowedIds(): array
    {
        $configured = config('services.zjmf_upstream.v10_product_ids', []);
        if (! is_array($configured)) {
            return [];
        }

        $ids = [];
        foreach ($configured as $value) {
            if (! is_int($value) && ! is_string($value)) {
                continue;
            }

            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /** @return array{product: Product, startingPrice: array{price: float, cycle: string}, priceOptions: list<array{cycle: string, label: string, base: float, setup: float, discountable: float, exempt: float}>, cloud: ?V10CloudOptions}|null */
    private function entry(Product $product, bool $native): ?array
    {
        if ($product->product_type !== ProductType::CLOUD_SERVER) {
            return null;
        }

        $cycles = self::cycles($product);
        if ($cycles === []) {
            return null;
        }
        try {
            $definitions = $this->options->definitions($product);
            // 两个模块可表达的规格不同。只在原生云主机目录检查 mf_cloud 必需的计算与镜像选项。
            $cloud = $native ? new V10CloudOptions($product, $definitions) : null;
            $configMinimums = $native
                ? $this->checkout->minimumLocalConfigBreakdown($product, $cycles, ['data_disk_size', 'data_disk'])
                : [];
        } catch (BusinessException) {
            return null;
        }

        $startingPrice = null;
        $priceOptions = [];
        foreach ($cycles as $cycle) {
            $minimum = $configMinimums[$cycle] ?? ['discountable' => 0.0, 'exempt' => 0.0, 'setup_fee' => 0.0];
            $base = (float) $product->getPriceByBillingCycle($cycle);
            // 初装费按周期取（setup_fees[cycle] 优先），并叠加必选子项的一次性初装费。
            $setup = Money::add((float) $product->getSetupFeeByBillingCycle($cycle), $minimum['setup_fee']);
            $discountable = $minimum['discountable'];
            $exempt = $minimum['exempt'];
            $priceOptions[] = [
                'cycle' => $cycle,
                'label' => BillingCycle::label($cycle),
                'base' => $base,
                'setup' => $setup,
                'discountable' => $discountable,
                'exempt' => $exempt,
            ];
            $price = Money::add($base, $setup, $discountable, $exempt);
            if ($startingPrice === null || $price < $startingPrice['price']) {
                $startingPrice = ['price' => $price, 'cycle' => BillingCycle::label($cycle)];
            }
        }

        return compact('product', 'startingPrice', 'priceOptions', 'cloud');
    }

    /**
     * 用与结算相同的 priceQuoteForUser() 计算某个起价配置在各周期的价格，取最低周期。
     * 未登录（公开目录）与 price_basis=standard 返回原价，只有代理详情才使用当前用户折扣。
     *
     * @param  list<array{cycle: string, label: string, base: float, setup: float, discountable: float, exempt: float}>  $priceOptions
     * @return array{price: float, cycle: string}
     */
    private function startingPriceForUser(Product $product, ?User $user, array $priceOptions): array
    {
        $startingPrice = null;
        foreach ($priceOptions as $option) {
            $quote = [
                'base_amount' => $option['base'],
                'setup_fee' => $option['setup'],
                'discountable_config_amount' => $option['discountable'],
                'discount_exempt_config_amount' => $option['exempt'],
                'total_amount' => Money::add($option['base'], $option['setup'], $option['discountable'], $option['exempt']),
            ];
            $priced = $this->checkout->priceQuoteForUser($product, $user, $quote, standard: false);
            if ($startingPrice === null || $priced['amount'] < $startingPrice['price']) {
                $startingPrice = ['price' => $priced['amount'], 'cycle' => $option['label']];
            }
        }

        return $startingPrice ?? throw new BusinessException('商品不可用');
    }

    /** 以月数作为周期编号，只开放站内明确设置正价的周期。 */
    public static function cycles(Product $product): array
    {
        $pricing = $product->pricing;
        $cycles = [];
        foreach (BillingCycle::RENEWABLE_MONTHS as $cycle => $months) {
            $price = (float) ($pricing[$cycle] ?? 0);
            if ($price > 0 && is_finite($price)) {
                $cycles[$months] = $cycle;
            }
        }

        return $cycles;
    }

    private function productName(Product $product): string
    {
        $name = TextSanitizer::cleanHtml($product->custom_display_name);

        return $name !== '' ? $name : '云服务器 #'.$product->id;
    }

    /** @param  array{price: float, cycle: string}  $startingPrice */
    private function productFields(Product $product, array $startingPrice): array
    {
        $stock = (int) $product->stock;

        return $this->summary($product, $startingPrice) + [
            'description' => RichHtmlSanitizer::sanitize((string) $product->description),
            'pay_type' => 'recurring_prepayment',
            'stock_control' => $stock >= 0 ? 1 : 0,
            'qty' => max($stock, 0),
        ];
    }

    /** @param  array{price: float, cycle: string}  $startingPrice */
    private function summary(Product $product, array $startingPrice): array
    {
        return [
            'id' => (int) $product->id,
            'name' => $this->productName($product),
            'price' => Money::format($startingPrice['price']),
            'cycle' => $startingPrice['cycle'],
        ];
    }
}
