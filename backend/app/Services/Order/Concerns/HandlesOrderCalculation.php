<?php

declare(strict_types=1);

namespace App\Services\Order\Concerns;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\Contracts\ProvidesUpstreamQuoting;
use App\Services\Upstream\Contracts\ValidatesUpstreamPurchase;
use App\Services\Upstream\ProviderResolver;
use App\Support\Money;
use App\Support\ProductConfigOptionPresenter;
use App\Support\ProductPayType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait HandlesOrderCalculation
{
    // ────────── 配置类型常量（OrderService / CheckoutService 共用） ──────────

    /** 范围选择类型（ip_num / memory / bw / cpu / disk）—— 支持 min/max 区间 */
    private const RANGE_TYPES = [4, 7, 9, 11, 14, 15, 16, 17, 18, 19];

    /**
     * 阶梯型数量配置项（对齐魔方 judgeQuantityStage）。
     *
     * 这几种类型的 sub 是价格台阶：选中值落在某台阶内时，按「区间内数量」
     * （数量 - 区间起点 + 1）计费，而不是按全量数量。
     */
    private const STAGE_PRICED_TYPES = [15, 16, 17, 18, 19];

    /** OS 选择类型 —— 不参与数值计算 */
    private const OS_TYPES = [5];

    /** 计费周期 → 月数映射，取自 {@see BillingCycle} */
    private const BILLING_CYCLE_MONTHS = BillingCycle::RENEWABLE_MONTHS;

    /** 配置项 type → 字段名映射 */
    private const TYPE_FIELD_MAP = [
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
        16 => 'cpu',
        17 => 'memory',
        18 => 'bw',
        19 => 'system_disk_size',
    ];

    public function quote(Product $product, string $billingCycle, array $config = [], int $quantity = 1): array
    {
        $config = $this->normalizeConfig($product, $config);
        // 配置项联动：依赖条件不满足的组合直接拒绝（静默丢弃会让买家
        // 以为选上了、实际按没选计价）。
        $this->assertConfigDependencies($product, $config);
        // 试用周期：金额取商品的试用价（默认 0），且不叠加配置项价格与设置费——
        // 试用是「先体验 N 天」的统一套餐，配置项只用于校验与库存占用，不计价。
        // 免费领取（pay_type=free 的 free 周期）同口径：0 元、不计配置项与设置费。
        $isTrial = $billingCycle === BillingCycle::ON_TRIAL;
        $isZeroCycle = $isTrial || $billingCycle === BillingCycle::FREE;
        // 试用必须有正试用价：未开放试用（或历史上被写成 0 元的假试用）不接受报价。
        throw_if($isTrial && ! $product->hasTrial(), new BusinessException('该商品未开放试用'));
        // free 周期只属于 pay_type=free 的「免费领取」商品。付费商品带着 free 进来时，
        // 下面的零元口径会把基础价、配置项与设置费全部清零，等于 0 元买走付费商品。
        throw_if(
            $billingCycle === BillingCycle::FREE && $product->payType() !== ProductPayType::FREE,
            new BusinessException('无效的计费周期')
        );
        $baseAmount = $isTrial
            ? $product->trialPrice()
            : (float) $product->getPriceByBillingCycle($billingCycle);
        $quantity = max($quantity, 1);

        $this->validateUpstreamPurchase($product, $billingCycle, $config, $quantity);

        $quote = $this->buildQuoteBreakdown($product, $billingCycle, $config);
        $exemptConfigAmount = (float) ($quote['discount_exempt_amount'] ?? 0);
        $upstreamQuote = $this->resolveUpstreamConfigQuote($product, $config, $billingCycle);
        if ($upstreamQuote !== null) {
            $quote['config_amount'] = (float) ($upstreamQuote['config_amount'] ?? 0);
            $quote['items'] = $this->mapUpstreamQuoteItems((array) ($upstreamQuote['items'] ?? []));
        }

        if ($isZeroCycle) {
            $quote['config_amount'] = 0.0;
            $quote['items'] = [];
        }

        // 弹性商品（虚拟主机这类）上游没有基础月价，价格全在配置项里：
        // 此时 baseAmount 为 0 是正常状态，不能当成「无效的计费周期」拒掉，
        // 否则这类商品在站点上根本下不了单。真正无效的只有
        // 「基础价与配置项都没有价格」这一种。试用价可以是 0（免费试用），
        // 所以试用周期不受这条限制——是否有试点由 CheckoutService 校验。
        throw_if(
            ! $isZeroCycle && $baseAmount <= 0 && (float) ($quote['config_amount'] ?? 0) <= 0,
            new BusinessException('无效的计费周期')
        );

        // 每周期独立初装费（对齐魔方定价表）：按当前计费周期取；
        // 叠加配置项子项初装费合计（对齐魔方子项 setup_fee）。
        $configSetupFee = $isZeroCycle ? 0.0 : (float) ($quote['config_setup_fee'] ?? 0);
        $setupFee = $isZeroCycle
            ? 0.0
            : round($product->getSetupFeeByBillingCycle($billingCycle) + $configSetupFee, 2);
        $unitTotalAmount = Money::add($baseAmount, $quote['config_amount'] ?? 0, $setupFee);
        $scaledBaseAmount = Money::multiply($baseAmount, $quantity);
        $scaledConfigAmount = Money::multiply($quote['config_amount'] ?? 0, $quantity);
        $scaledSetupFee = Money::multiply($setupFee, $quantity);
        $totalAmount = Money::multiply($unitTotalAmount, $quantity);
        $scaledItems = collect($quote['items'])
            ->map(function (array $item) use ($quantity) {
                return [
                    ...$item,
                    'amount' => $this->formatAmount(Money::multiply($item['amount'] ?? 0, $quantity)),
                ];
            })
            ->values()
            ->all();

        return [
            'product_id' => (int) $product->id,
            'billing_cycle' => $billingCycle,
            'quantity' => $quantity,
            'unit_base_amount' => $this->formatAmount($baseAmount),
            'unit_config_amount' => $this->formatAmount((float) $quote['config_amount']),
            'unit_setup_fee' => $this->formatAmount($setupFee),
            'unit_total_amount' => $this->formatAmount($unitTotalAmount),
            'base_amount' => $this->formatAmount($scaledBaseAmount),
            'config_amount' => $this->formatAmount($scaledConfigAmount),
            // 折扣基数拆分（配置项级 is_discount）：豁免部分不打折，结算时原样叠加
            'discountable_config_amount' => $this->formatAmount(
                Money::subtract($scaledConfigAmount, Money::multiply($exemptConfigAmount, $quantity)),
            ),
            'discount_exempt_config_amount' => $this->formatAmount(
                Money::multiply($exemptConfigAmount, $quantity),
            ),
            'setup_fee' => $this->formatAmount($scaledSetupFee),
            'total_amount' => $this->formatAmount($totalAmount),
            'items' => $scaledItems,
        ];
    }

    /**
     * 对声明了采购校验能力的上游，在报价时拒绝无法交付的周期、镜像或选配。
     *
     * @param  array<string, mixed>  $config
     */
    private function validateUpstreamPurchase(Product $product, string $billingCycle, array $config, int $quantity): void
    {
        $provider = app(ProviderResolver::class)->resolveForProduct($product);
        if (! $provider->supports(ValidatesUpstreamPurchase::class)) {
            return;
        }

        $bindings = app(PluginBindingResolver::class);
        $supplier = $bindings->supplierForProduct($product);
        $capability = $provider->require(ValidatesUpstreamPurchase::class);
        throw_if(! $supplier instanceof Supplier || ! $capability instanceof ValidatesUpstreamPurchase,
            new BusinessException('商品上游配置不可用，暂不能下单'));
        $capability->validatePurchase($bindings->supplierWithRuntimeCredentials($supplier, providerKey: $provider->key()), $product, $billingCycle, $config, $quantity);
    }

    public function buildConfigPricingSnapshot(Product $product, string $billingCycle, array $config = [], int $quantity = 1): array
    {
        $config = $this->normalizeConfig($product, $config);
        // 与 quote() 同一口径：试用只收试用价、不计配置项价格与设置费
        $isTrial = $billingCycle === BillingCycle::ON_TRIAL;
        $baseAmount = $isTrial
            ? $product->trialPrice()
            : (float) $product->getPriceByBillingCycle($billingCycle);
        $quote = $this->buildConfigPricingBreakdown($product, $billingCycle, $config);
        $upstreamQuote = $this->resolveUpstreamConfigQuote($product, $config, $billingCycle);
        if ($upstreamQuote !== null) {
            $quote['config_amount'] = (float) ($upstreamQuote['config_amount'] ?? 0);
            $quote['items'] = $this->mapUpstreamQuoteItems((array) ($upstreamQuote['items'] ?? []));
        }
        if ($isTrial) {
            $quote['config_amount'] = 0.0;
            $quote['items'] = [];
        }
        $configSetupFee = $isTrial || $billingCycle === BillingCycle::FREE
            ? 0.0
            : (float) ($quote['config_setup_fee'] ?? 0);
        $setupFee = $isTrial || $billingCycle === BillingCycle::FREE
            ? 0.0
            : round($product->getSetupFeeByBillingCycle($billingCycle) + $configSetupFee, 2);
        $quantity = max($quantity, 1);
        $unitTotalAmount = Money::add($baseAmount, $quote['config_amount'] ?? 0, $setupFee);
        $scaledItems = collect($quote['items'])
            ->map(function (array $item) use ($quantity) {
                return [
                    ...$item,
                    'amount' => $this->formatAmount(Money::multiply($item['amount'] ?? 0, $quantity)),
                ];
            })
            ->values()
            ->all();

        return [
            'quantity' => $quantity,
            'unit_base_amount' => $this->formatAmount($baseAmount),
            'unit_config_amount' => $this->formatAmount((float) $quote['config_amount']),
            'unit_setup_fee' => $this->formatAmount($setupFee),
            'unit_total_amount' => $this->formatAmount($unitTotalAmount),
            'base_amount' => $this->formatAmount(Money::multiply($baseAmount, $quantity)),
            'config_amount' => $this->formatAmount(Money::multiply($quote['config_amount'] ?? 0, $quantity)),
            'setup_fee' => $this->formatAmount(Money::multiply($setupFee, $quantity)),
            'total_amount' => $this->formatAmount($unitTotalAmount * $quantity),
            'items' => $scaledItems,
        ];
    }

    /**
     * 按本地配置项定价计算一组已选配置在某周期上的加价（展示价用）。
     *
     * 与 quote() 的本地配置项计价共用 normalizeConfig() / buildQuoteBreakdown()，
     * 保证「默认配置展示价」和报价单里的 config_amount 是同一套规则（子项系数、
     * 区间阶梯、子项初装费、form_key 同名项区分等）。
     *
     * 只走本地定价：不触发上游实时报价，也不做采购校验。商品列表/卡片/详情一次
     * 要铺几十个商品的展示价，不能为每个商品打上游接口；上游实时报价覆盖的配置项
     * 仍以 quote() 返回的 config_amount 为准。
     *
     * @param  array<string, mixed>  $config
     * @return array{config_amount: float, config_setup_fee: float}
     */
    public function localConfigPricing(Product $product, array $config, string $billingCycle): array
    {
        $normalized = $this->normalizeConfig($product, $config);
        $breakdown = $this->buildQuoteBreakdown($product, $billingCycle, $normalized);

        return [
            'config_amount' => round(max((float) ($breakdown['config_amount'] ?? 0), 0), 2),
            'config_setup_fee' => round(max((float) ($breakdown['config_setup_fee'] ?? 0), 0), 2),
        ];
    }

    public function normalizeConfig(Product $product, array $config = []): array
    {
        $normalized = [];

        // 存量商品的 config_options 缺 option_mode（提示项仍标成 select），
        // 直接按库值判断会让「明确禁止」这类提示项被当真实规格写进快照，
        // 覆盖同名的真实配置。chargeableConfigOptions() 已统一处理归一与过滤。
        foreach ($this->chargeableConfigOptions($product) as $item) {
            $field = $this->parseField($item);
            if ($field === '' || ! array_key_exists($field, $config)) {
                continue;
            }

            $value = $this->normalizeConfigValue($item, $config[$field]);
            if ($value === null || $value === '') {
                continue;
            }

            $normalized[$field] = $value;
        }

        if (array_key_exists('hostname', $config)) {
            $hostname = $this->normalizeHostname((string) $config['hostname']);
            if ($hostname !== '') {
                $normalized['hostname'] = $hostname;
            }
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * 配置项联动校验（对齐魔方商品编辑的「配置项联动」）。
     *
     * 规则模型：配置项的 depends_on = {field, values[]} 表示「仅当依赖项
     * field 的取值落在 values 内时该配置项才可选」。依赖项自身未提交时
     * 视为条件不满足（不选 A 就不能选依赖 A 的 B）。
     *
     * 不满足时抛 BusinessException 而不是静默丢弃：静默丢弃会让买家以为
     * 选上了，实际按没选计价，属于账单口径错误。
     *
     * @param  array<string, mixed>  $config  已 normalize 的配置
     *
     * @throws BusinessException
     */
    public function assertConfigDependencies(Product $product, array $config): void
    {
        foreach ($this->chargeableConfigOptions($product) as $item) {
            $field = $this->parseField($item);
            if ($field === '' || ! array_key_exists($field, $config)) {
                continue;
            }

            $dependsOn = $item['depends_on'] ?? null;
            if (! is_array($dependsOn)) {
                continue;
            }

            $depField = trim((string) ($dependsOn['field'] ?? ''));
            $allowed = array_values(array_filter(
                array_map(static fn (mixed $value): string => trim((string) $value), (array) ($dependsOn['values'] ?? [])),
                static fn (string $value): bool => $value !== ''
            ));

            if ($depField === '' || $allowed === []) {
                continue;
            }

            $depValue = $config[$depField] ?? null;
            $depValue = is_scalar($depValue) ? trim((string) $depValue) : '';

            if ($depValue !== '' && in_array($depValue, $allowed, true)) {
                continue;
            }

            $label = $this->resolveConfigLabel($item, $field);
            $depLabel = $this->resolveConfigLabelByField($product, $depField) ?? $depField;
            $allowedText = implode(' / ', $allowed);

            throw new BusinessException(
                $depValue === ''
                    ? "配置项「{$label}」需要先选择「{$depLabel}」"
                    : "配置项「{$label}」仅在「{$depLabel}」为 {$allowedText} 时可选"
            );
        }
    }

    /**
     * 按表单键找配置项展示名（联动报错文案用）。
     */
    private function resolveConfigLabelByField(Product $product, string $field): ?string
    {
        foreach ($this->chargeableConfigOptions($product) as $item) {
            if ($this->parseField($item) === $field) {
                return $this->resolveConfigLabel($item, $field);
            }
        }

        return null;
    }

    /**
     * 把下游（魔方财务）回传的 configoption 还原成本地 config 结构。
     *
     * 魔方财务把本系统 get_product_config 下发的 `options[].id` / `sub[].id` 作为
     * upstream_id 落库，下单时以 `configoption[<option id>] = 值或数量` 回传：
     * 数量型回传数量，单选型回传所选子项的 sub id。单选型这里把 sub id
     * 反查回子项真实值（option_name_first 优先），保证 config 落的是业务值
     * 而非内部 id；反查不到时保留原值（与直接提交值的行为一致）。
     * 无法匹配的项直接丢弃——normalizeConfig() 会把不合法取值归一为 null
     * 并跳过，因此最坏情况退化为「忽略该配置项」，不会打断下单。
     *
     * @param  array<string|int, mixed>  $submitted
     * @return array<string, mixed>
     */
    public function normalizeUpstreamConfigOptions(Product $product, array $submitted): array
    {
        if ($submitted === []) {
            return [];
        }

        $submittedByKey = [];
        foreach ($submitted as $key => $value) {
            $submittedByKey[(string) $key] = $value;
        }

        $config = [];

        // 同 normalizeConfig：存量数据需先补齐呈现类型，提示项才不会被当规格回传。
        foreach (ProductConfigOptionPresenter::present((array) ($product->config_options ?? [])) as $item) {
            if ((int) ($item['hidden'] ?? 0) === 1) {
                continue;
            }

            if ($this->isTextOnlyConfigOption($item)) {
                continue;
            }

            $field = $this->parseField($item);
            if ($field === '') {
                continue;
            }

            $optionId = (int) ($item['id'] ?? 0);
            if ($optionId > 0 && array_key_exists((string) $optionId, $submittedByKey)) {
                $config[$field] = $submittedByKey[(string) $optionId];
            } else {
                // 单选/多选型：下游也可能直接以子项 upstream id 作为键回传
                $matched = false;
                foreach ((array) ($item['sub'] ?? []) as $sub) {
                    if (! is_array($sub)) {
                        continue;
                    }

                    $subId = (int) ($sub['id'] ?? 0);
                    if ($subId > 0 && array_key_exists((string) $subId, $submittedByKey)) {
                        $config[$field] = $submittedByKey[(string) $subId];
                        $matched = true;

                        break;
                    }
                }

                if (! $matched) {
                    continue;
                }
            }

            $type = (int) ($item['option_type'] ?? -1);
            $isRange = in_array($type, self::RANGE_TYPES, true)
                || trim((string) ($item['option_mode'] ?? '')) === 'range';
            if (! $isRange) {
                $config[$field] = $this->resolveSubValue($item, $config[$field]);
            }
        }

        return $config;
    }

    /**
     * 单选型取值还原：下游回传的是 sub id 时反查子项真实值
     * （option_name_first 优先，回退 option_name / id）。
     */
    private function resolveSubValue(array $item, mixed $value): mixed
    {
        $candidate = trim((string) $value);
        if ($candidate === '' || ! preg_match('/^\d+$/', $candidate)) {
            return $value;
        }

        foreach ((array) ($item['sub'] ?? []) as $sub) {
            if (! is_array($sub)) {
                continue;
            }

            if ((int) ($sub['id'] ?? 0) !== (int) $candidate) {
                continue;
            }

            $resolved = trim((string) ($sub['option_name_first'] ?? ''));
            if ($resolved === '') {
                $resolved = trim((string) ($sub['option_name'] ?? ''));
            }

            return $resolved !== '' ? $resolved : $value;
        }

        return $value;
    }

    private function buildConfigPricingBreakdown(Product $product, string $billingCycle, array $config): array
    {
        $extraAmount = 0.0;
        $items = [];

        foreach ($this->chargeableConfigOptions($product) as $item) {
            $field = $this->parseField($item);
            if ($field === '' || ! array_key_exists($field, $config)) {
                continue;
            }

            $type = (int) ($item['option_type'] ?? -1);
            $isRange = in_array($type, self::RANGE_TYPES, true)
                || trim((string) ($item['option_mode'] ?? '')) === 'range';
            $selectedValue = (string) $config[$field];
            $amount = 0.0;

            if (! in_array($type, self::OS_TYPES, true) && $field !== 'os') {
                $amount = $isRange
                    ? (float) ($this->calculateRangeOptionExtraDetail($item, $billingCycle, $config, $field)['amount'] ?? 0)
                    : $this->findSelectedOptionPrice($item, $selectedValue, $billingCycle);
            }

            $extraAmount += $amount;
            $items[] = [
                'field' => $field,
                'label' => $this->resolveConfigLabel($item, $field),
                'value' => $selectedValue,
                'value_label' => $this->resolveConfigSnapshotValueLabel($item, $field, $selectedValue, $isRange),
                'amount' => $this->formatAmount($amount),
            ];
        }

        if (array_key_exists('hostname', $config)) {
            $hostname = trim((string) ($config['hostname'] ?? ''));
            if ($hostname !== '') {
                $items[] = [
                    'field' => 'hostname',
                    'label' => '主机名',
                    'value' => $hostname,
                    'value_label' => $hostname,
                    'amount' => $this->formatAmount(0),
                ];
            }
        }

        return [
            'config_amount' => round($extraAmount, 2),
            'items' => $items,
        ];
    }

    /**
     * 商品来自上游且插件支持实时报价时，用上游 /quote 的计算结果覆盖本地配置加价。
     *
     * 转售商品本地 config_options 通常没有单价（上游不通过目录接口暴露），本地
     * buildQuoteBreakdown 算出来是 0；上游 /quote 才是真实价格来源（如数据盘 1 元/GB）。
     * 这里只覆盖 config_amount 与 items，base 仍用商家在 product.pricing 设的转售价，
     * 既保留商家加价、又让加价项显示真实价格。按 quantity=1 取单价，交给上层按数量缩放。
     */
    private function resolveUpstreamConfigQuote(Product $product, array $config, string $billingCycle): ?array
    {
        if ($config === []) {
            return null;
        }

        $binding = DB::table('product_upstream_bindings')
            ->where('product_id', (int) $product->id)
            ->first();

        if ($binding === null || (int) ($binding->upstream_product_id ?? 0) <= 0) {
            return null;
        }

        try {
            $provider = app(ProviderResolver::class)->resolveForProduct($product);
        } catch (\Throwable $exception) {
            return null;
        }

        if (! $provider->supports(ProvidesUpstreamQuoting::class)) {
            return null;
        }

        $capability = $provider->maybe(ProvidesUpstreamQuoting::class);

        if ($capability === null) {
            return null;
        }

        // product_upstream_bindings 只持 supplier_plugin_binding_id，需再连 supplier_plugin_bindings 取 supplier_id
        $pluginBinding = DB::table('supplier_plugin_bindings')
            ->where('id', (int) ($binding->supplier_plugin_binding_id ?? 0))
            ->first();

        if ($pluginBinding === null) {
            return null;
        }

        $rawSupplier = Supplier::find((int) ($pluginBinding->supplier_id ?? 0));

        if ($rawSupplier === null) {
            return null;
        }

        // 供应商主表无 api_url/api_key 列，开放接口地址与密钥存于 supplier_plugin_bindings；
        // 须经绑定解析器注入运行时凭证（base_url -> api_url），否则 quoteUpstreamProduct 读到空地址。
        // 解析过程涉及查库与解密，异常时降级到后台定价兜底，不让整个报价流程失败。
        try {
            $supplier = app(PluginBindingResolver::class)
                ->supplierWithRuntimeCredentials($rawSupplier);
        } catch (\Throwable $exception) {
            return $this->buildFallbackConfigQuote($product, $config, $billingCycle);
        }

        try {
            // 提交给上游的配置按「配置项 id => 子项 id（单选）/ 数量（区间）」组织，
            // 对齐魔方 zjmf376 app/common/logic/Host.php:104-109 与对端
            // normalizeConfig 的契约。直接透传本地 form_key / field 会被对端整段丢弃，
            // 报价将与实际开通的规格对不上。
            $upstreamConfig = ProductConfigOptionPresenter::submitConfigByOptionId(
                $product->config_options,
                $config
            );

            $data = $capability->quoteUpstreamProduct($supplier, (int) $binding->upstream_product_id, $upstreamConfig, $billingCycle, 1);
        } catch (\Throwable $exception) {
            $data = null;
        }

        $data = is_array($data) ? $data : [];

        // 上游有返回：按配置项 markup 套加价倍率/固定价
        if ($data !== []) {
            return $this->applyConfigOptionMarkup($product, $data, $config, $billingCycle);
        }

        // 上游异常/空返回：若后台为配置项设了固定定价则用后台定价兜底，避免前台显示 0 元
        return $this->buildFallbackConfigQuote($product, $config, $billingCycle);
    }

    /**
     * 上游绑定商品的采购指纹：绑定行、供应商插件绑定或远端商品变化都会改变指纹。
     * V10 报价令牌据此锁定，结算时复核，防止用旧报价购买已经换绑/换价的转售商品。
     * 普通下单不强制该指纹，保持既有令牌兼容。
     */
    public function managedUpstreamPurchaseFingerprint(Product $product): ?string
    {
        if (app(ProviderResolver::class)->resolveForProduct($product)->supports(ProvidesManagedProductImport::class)) {
            return app(PluginBindingResolver::class)->productPurchaseBinding($product)['fingerprint'] ?? null;
        }

        $binding = DB::table('product_upstream_bindings')
            ->where('product_id', (int) $product->id)
            ->first();
        if ($binding === null || (int) ($binding->upstream_product_id ?? 0) <= 0) {
            return null;
        }

        return hash('sha256', implode(':', [
            (int) $binding->product_id,
            (int) ($binding->supplier_plugin_binding_id ?? 0),
            (string) ($binding->provider_key ?? ''),
            (string) $binding->upstream_product_id,
        ]));
    }

    /**
     * 读取配置项上的加价配置 markup。
     *
     * 商家可在后台为每个配置项设置加价方式，实现「上游成本 + 商家利润」：
     *   - 跟随上游（未配置 markup / enabled=false）：原样使用上游报价
     *   - multiplier：上游价 × 倍率，上游调价自动跟随
     *   - fixed：直接用商家填的单价（每 GB / 每步）定价，不依赖上游返回值
     *   - both：上游价 × 倍率 + 固定附加费
     *
     * @return array{enabled: bool, mode: string, multiplier: float, unit_price: float, extra_amount: float}
     */
    private function resolveConfigOptionMarkup(array $item): array
    {
        $markup = is_array($item['markup'] ?? null) ? $item['markup'] : [];
        $enabled = (bool) ($markup['enabled'] ?? false);
        $mode = (string) ($markup['mode'] ?? 'inherit');

        return [
            'enabled' => $enabled,
            'mode' => $mode,
            'multiplier' => round((float) ($markup['multiplier'] ?? 1), 4),
            'unit_price' => round((float) ($markup['unit_price'] ?? 0), 2),
            'extra_amount' => round((float) ($markup['extra_amount'] ?? 0), 2),
        ];
    }

    /**
     * 对上游报价的每个 item 套用对应配置项的加价配置。
     * 未配置 markup 的项原样保留；fixed 模式用商家单价重算该项金额。
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function applyConfigOptionMarkup(Product $product, array $data, array $config, string $billingCycle): array
    {
        $markupByField = [];

        foreach ($this->chargeableConfigOptions($product) as $option) {
            if ((int) ($option['hidden'] ?? 0) === 1) {
                continue;
            }

            $field = $this->parseField($option);

            if ($field === '') {
                continue;
            }

            $markupByField[$field] = [
                'option' => $option,
                'markup' => $this->resolveConfigOptionMarkup((array) $option),
            ];
        }

        $items = [];
        $configAmount = 0.0;
        $seenFields = [];

        foreach ((array) ($data['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $field = (string) ($item['field'] ?? '');

            if ($field === '') {
                continue;
            }

            $seenFields[$field] = true;
            // 上游若返回负数金额，钳制为 0，避免污染合计
            $amount = Money::round(max((float) ($item['amount'] ?? 0), 0));
            $entry = $markupByField[$field] ?? null;

            if ($entry !== null) {
                $markup = $entry['markup'];
                $amount = $this->applyMarkupToAmount($amount, $markup, $config, $field, $entry['option'], $billingCycle);
            }

            $configAmount = Money::add($configAmount, $amount);

            $items[] = [
                'field' => $field,
                'label' => (string) ($item['label'] ?? $field),
                'amount' => (string) $amount,
            ];
        }

        // 上游未返回的字段：若商家显式配置了 fixed 单价，则补上该项，
        // 保证「自定义单价」不依赖上游是否把该字段计入报价。
        foreach ($markupByField as $field => $entry) {
            if (isset($seenFields[$field])) {
                continue;
            }

            // 用户未选中该字段、或配置项已隐藏时不补项
            if (! $this->isConfigOptionChargeable($entry['option'], $config, (string) $field)) {
                continue;
            }

            $markup = $entry['markup'];

            if (! $markup['enabled'] || $markup['unit_price'] <= 0) {
                continue;
            }

            if (! in_array($markup['mode'], ['fixed', 'both'], true)) {
                continue;
            }

            $amount = $this->applyMarkupToAmount(0.0, $markup, $config, (string) $field, $entry['option'], $billingCycle);

            if ($amount <= 0) {
                continue;
            }

            $configAmount = Money::add($configAmount, $amount);

            $items[] = [
                'field' => (string) $field,
                'label' => (string) ($entry['option']['name'] ?? $field),
                'amount' => (string) $amount,
            ];
        }

        $data['items'] = $items;

        if ($items !== []) {
            // 有可计费项：用重算后的合计覆盖上游原值
            $data['config_amount'] = Money::round($configAmount);
        } else {
            // 上游没给任何可计费项：原值直接透传，若为负数则钳制为 0，
            // 避免负数加价进入总价
            $data['config_amount'] = Money::round(max((float) ($data['config_amount'] ?? 0), 0));
        }

        return $data;
    }

    /**
     * 按加价配置计算某一项的最终金额。
     *
     * 各模式只读取自己语义内的字段，互不影响：
     *   - inherit   : 不加价，原样返回上游价
     *   - multiplier: 上游价 × 倍率 + 附加费（忽略残留的 unit_price）
     *   - fixed     : 自定义单价 × 数量 + 附加费（忽略残留的 multiplier）
     *   - both      : 自定义单价 × 数量 × 倍率 + 附加费
     *
     * 必须按 mode 显式分支，不能只看「字段是否 > 0」：后台切换模式时只是隐藏
     * 对应输入框，已存值不会被清空，按字段判断会把上一个模式的残留值算进去。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $option
     */
    private function applyMarkupToAmount(float $upstreamAmount, array $markup, array $config, string $field, array $option, string $billingCycle): float
    {
        if (! $markup['enabled'] || $markup['mode'] === 'inherit') {
            return Money::round(max($upstreamAmount, 0));
        }

        $mode = $markup['mode'];
        $extra = $markup['extra_amount'];

        // fixed / both：商家自定义单价为基准，完全自己定价
        if ($mode === 'fixed' || $mode === 'both') {
            $unitPrice = $markup['unit_price'];

            if ($unitPrice <= 0) {
                // 未填单价时退化为上游成本，避免出现 0 元加价
                return Money::round(max(Money::add(max($upstreamAmount, 0), $extra), 0));
            }

            $quantity = $this->resolveMarkupChargeQuantity($config, $field, (array) $option);
            $base = Money::multiply($unitPrice, $quantity);

            if ($mode === 'both') {
                $multiplier = $markup['multiplier'] > 0 ? $markup['multiplier'] : 1;
                $base = Money::multiply($base, $multiplier);
            }

            return Money::round(max(Money::add($base, $extra), 0));
        }

        // multiplier：以上游价为基准
        $multiplier = $markup['multiplier'] > 0 ? $markup['multiplier'] : 1;

        return Money::round(max(Money::add(Money::multiply(max($upstreamAmount, 0), $multiplier), $extra), 0));
    }

    /**
     * 计算自定义单价的计费数量。
     *
     * range 型配置项按数量计费，口径与 calculateRangeChargeSteps 一致；
     * select 型选中值是选项 ID（如 "13632459"）而非数量，计费数量固定为 1，
     * 否则把 ID 当整数会算出天文数字般的金额。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $option
     */
    private function resolveMarkupChargeQuantity(array $config, string $field, array $option): int
    {
        if (! $this->isRangeConfigOption($option)) {
            return 1;
        }

        return $this->resolveRangeStepsForPricing(
            $this->resolveSelectedConfigValue($config, $field, $option),
            $option
        );
    }

    /**
     * 判断配置项是否为数量范围型。
     *
     * @param  array<string, mixed>  $option
     */
    private function isRangeConfigOption(array $option): bool
    {
        $mode = trim((string) ($option['option_mode'] ?? ''));

        if ($mode !== '') {
            return $mode === 'range';
        }

        return in_array((int) ($option['option_type'] ?? -1), self::RANGE_TYPES, true);
    }

    /**
     * 数量型配置项是否按阶梯计费。
     *
     * 对齐上游魔方的 judgeQuantityStage()：只有 15~19 是阶梯型（按「区间内
     * 数量」累加），其余数量型（4/7/9/11/14，如「每月流量」）是非阶梯型，
     * 按「单价 × 数量」收费。两者价差很大：10G 流量在非阶梯档是 10 × 0.10，
     * 而阶梯档只算区间内数量。
     *
     * @param  array<string, mixed>  $option
     */
    private function isStagePricedRangeOption(array $option): bool
    {
        return in_array((int) ($option['option_type'] ?? -1), self::STAGE_PRICED_TYPES, true);
    }

    /**
     * 配置项是否应对本次报价生效：未隐藏，且本次提交确实选中了该字段。
     *
     * 隐藏项与未选中项都不应产生加价，否则会出现「用户没选却付费」。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $option
     */
    private function isConfigOptionChargeable(array $option, array $config, string $field): bool
    {
        if ((int) ($option['hidden'] ?? 0) === 1) {
            return false;
        }

        if (array_key_exists('hidden', $option) && (bool) $option['hidden'] === true) {
            return false;
        }

        return array_key_exists($field, $config);
    }

    /**
     * 取配置项当前选中值（range 取数量，select 取原值）。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $option
     */
    private function resolveSelectedConfigValue(array $config, string $field, array $option): int
    {
        $raw = $config[$field] ?? null;

        if ($raw === null || $raw === '') {
            return (int) ($option['qty_minimum'] ?? 0);
        }

        return max((int) $raw, 0);
    }

    /**
     * 计算 range 型配置项的计费步数（与 calculateRangeChargeSteps 口径一致）。
     *
     * @param  array<string, mixed>  $option
     */
    private function resolveRangeStepsForPricing(int $value, array $option): int
    {
        $rangeStep = max((int) ($option['qty_stage'] ?? 1), 1);

        if ($value <= 0) {
            return 0;
        }

        // 与 calculateRangeChargeSteps 同口径（魔方 quantityStagePrice）：阶梯型
        // 按区间内数量计费。非阶梯数量型的「单价 × 数量」由调用方按 option_type
        // 走 resolveMarkupChargeQuantity 的分支，不在这里处理。
        $rangeMin = (int) ($option['qty_minimum'] ?? 0);

        if ($rangeMin <= 0) {
            return $this->guardChargeSteps(ceil($value / $rangeStep));
        }

        return $this->guardChargeSteps(floor(max($value - $rangeMin, 0) / $rangeStep) + 1);
    }

    /**
     * 上游报价不可用时的兜底：用后台为配置项设置的固定定价合成 config_amount / items。
     * 仅对显式配置了 fixed/both 且填了单价的项生效，其余项不出现（保持 0 元）。
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private function buildFallbackConfigQuote(Product $product, array $config, string $billingCycle): ?array
    {
        $items = [];
        $configAmount = 0.0;

        foreach ($this->chargeableConfigOptions($product) as $option) {
            if ((int) ($option['hidden'] ?? 0) === 1) {
                continue;
            }

            $field = $this->parseField($option);

            if ($field === '') {
                continue;
            }

            // 用户未选中该字段时不应计费
            if (! array_key_exists($field, $config)) {
                continue;
            }

            $markup = $this->resolveConfigOptionMarkup((array) $option);

            if (! $markup['enabled'] || $markup['unit_price'] <= 0) {
                continue;
            }

            if (! in_array($markup['mode'], ['fixed', 'both'], true)) {
                continue;
            }

            $amount = $this->applyMarkupToAmount(0.0, $markup, $config, $field, (array) $option, $billingCycle);

            if ($amount <= 0) {
                continue;
            }

            $configAmount = Money::add($configAmount, $amount);
            $items[] = [
                'field' => $field,
                'label' => (string) ($option['name'] ?? $field),
                'amount' => (string) $amount,
            ];
        }

        if ($items === []) {
            return null;
        }

        return [
            'config_amount' => round($configAmount, 2),
            'items' => $items,
        ];
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, array{field: string, label: string, amount: string}>
     */
    private function mapUpstreamQuoteItems(array $items): array
    {
        $mapped = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $field = (string) ($item['field'] ?? '');

            if ($field === '') {
                continue;
            }

            $mapped[] = [
                'field' => $field,
                'label' => (string) ($item['label'] ?? $field),
                'amount' => (string) ($item['amount'] ?? '0.00'),
            ];
        }

        return $mapped;
    }

    private function buildQuoteBreakdown(Product $product, string $billingCycle, array $config): array
    {
        $extraAmount = 0.0;
        // 配置项级「不参与折扣」（对齐魔方 is_discount）：勾选的配置项金额
        // 不进入折扣基数，结算时原样叠加。
        $exemptAmount = 0.0;
        // 子项初装费合计（对齐魔方子项 setup_fee）：汇总后并入设置费，
        // 不参与折扣基数。
        $configSetupFee = 0.0;
        $items = [];

        foreach ($this->chargeableConfigOptions($product) as $item) {
            if ((int) ($item['hidden'] ?? 0) === 1) {
                continue;
            }

            $type = (int) ($item['option_type'] ?? -1);
            $field = $this->parseField($item);

            if ($field === '' || in_array($type, self::OS_TYPES, true) || $field === 'os') {
                continue;
            }

            // 支持 option_mode='range' 作为范围型判断（自定义配置项格式）
            $isRange = in_array($type, self::RANGE_TYPES, true)
                || trim((string) ($item['option_mode'] ?? '')) === 'range';
            $discountExempt = (bool) ($item['discount_exempt'] ?? false);

            if ($isRange) {
                $detail = $this->calculateRangeOptionExtraDetail($item, $billingCycle, $config, $field);
                if ($detail['amount'] > 0) {
                    if ($discountExempt) {
                        $exemptAmount += $detail['amount'];
                    } else {
                        $extraAmount += $detail['amount'];
                    }
                    $items[] = [
                        'field' => $field,
                        'label' => $this->resolveConfigLabel($item, $field),
                        'amount' => $this->formatAmount($detail['amount']),
                        'discount_exempt' => $discountExempt,
                    ];
                }

                continue;
            }

            $selected = $config[$field] ?? null;
            if ($selected === null || $selected === '') {
                continue;
            }

            $subExtra = $this->findSelectedOptionExtra($item, (string) $selected, $billingCycle);
            $amount = (float) $subExtra['amount'];
            // 子项初装费（对齐魔方子项 setup_fee）：一次性费用，汇总进设置费，
            // 不参与折扣基数与配置项金额。
            $configSetupFee += (float) $subExtra['setup_fee'];

            if ($amount > 0) {
                if ($discountExempt) {
                    $exemptAmount += $amount;
                } else {
                    $extraAmount += $amount;
                }
                $items[] = [
                    'field' => $field,
                    'label' => $this->resolveConfigLabel($item, $field),
                    'amount' => $this->formatAmount($amount),
                    'discount_exempt' => $discountExempt,
                ];
            }
        }

        return [
            'config_amount' => round($extraAmount + $exemptAmount, 2),
            'discount_exempt_amount' => round($exemptAmount, 2),
            'config_setup_fee' => round($configSetupFee, 2),
            'items' => $items,
        ];
    }

    private function calculateRangeOptionExtra(array $item, string $billingCycle, array $config, string $field): float
    {
        return (float) $this->calculateRangeOptionExtraDetail($item, $billingCycle, $config, $field)['amount'];
    }

    private function calculateRangeOptionExtraDetail(array $item, string $billingCycle, array $config, string $field): array
    {
        // 与计价明细口径一致：配置中未提交该项时按 0 元计费，
        // 避免账单金额按 qty_minimum 收费而明细却跳过该项导致两边对不上。
        if (! array_key_exists($field, $config)) {
            return [
                'amount' => 0.0,
                'selected_value' => (int) ($item['qty_minimum'] ?? 0),
            ];
        }

        $rangeMin = (int) ($item['qty_minimum'] ?? 0);
        $rangeMax = (int) ($item['qty_maximum'] ?? 0);
        $rangeStep = max((int) ($item['qty_stage'] ?? 1), 1);
        $value = max((int) ($config[$field] ?? $rangeMin), $rangeMin);
        $visibleSubCount = 0;
        // 上游把「首档免费」写成 qty_minimum=0、qty_maximum=0 的占位 sub（如数据盘 0GB），
        // 若先命中的是这种零价档位，它的 0 元会被直接返回，后面真正的计费档
        // （如「额外数据盘 1..300、每 10GB 3 元」）永远轮不到执行
        // —— 表现为加硬盘、加 IP 一律 0 元。所以零价档位只作兜底，有正价档位优先。
        $zeroPricedMatch = false;
        // 可见的正价档位清单：用于「值落在档位空隙」时的兜底计价
        $pricedTiers = [];
        // 同组档位是否存在有界区间。没有时，0/0 档位承担整段父项范围（见 isSubRangeOpenEnded）。
        $hasBoundedSibling = ProductConfigOptionPresenter::hasBoundedRangeTier(
            (array) ($item['sub'] ?? [])
        );

        foreach ((array) ($item['sub'] ?? []) as $sub) {
            if ((int) ($sub['hidden'] ?? 0) === 1) {
                continue;
            }

            $visibleSubCount++;

            $subMin = (int) ($sub['qty_minimum'] ?? 0);
            $subMax = (int) ($sub['qty_maximum'] ?? 0);

            $openEnded = ProductConfigOptionPresenter::isSubRangeOpenEnded($sub, $hasBoundedSibling);
            // 无上限档位仍受父项声明的上限约束：父项声明是商家对外的可选范围，
            // 越过它就等于绕开定价（如「IP数量 1~5」按 0 元放开到任意数量）。
            $covered = $value >= $subMin
                && ($openEnded
                    ? ($rangeMax <= 0 || $value <= $rangeMax)
                    : $value <= $subMax);

            $pricing = $this->normalizePricing($sub['pricing'] ?? []);
            // 子项系数（对齐魔方子项 coefficient）：作用于档位步价。
            // 范围型档位的初装费不参与计价（数量型的「每档一次初装费」语义
            // 容易与「每档增量」混淆，等产品确认后再开）。
            $coefficient = $this->normalizeCoefficient($sub['coefficient'] ?? 1);
            $stepPrice = round(
                $this->resolvePricingAmount($pricing, $billingCycle)
                * $coefficient,
                2
            );
            // 阶梯型档位可以声明「进入本档前已经累计的增量价」；插件目录价按月
            // 给出，结算时取当前周期显式价。非阶梯类型忽略该字段，保持原行为。
            $basePrice = $this->isStagePricedRangeOption($item)
                ? round(
                    $this->resolvePricingAmount($this->normalizePricing($sub['range_base_pricing'] ?? []), $billingCycle)
                    * $coefficient,
                    2
                )
                : 0.0;

            if ($stepPrice <= 0) {
                if ($covered && $basePrice > 0) {
                    return [
                        'amount' => $basePrice,
                        'selected_value' => $value,
                        'steps' => 0,
                    ];
                }
                // 零价档位只在该值确实落在它覆盖区间内时才算兜底命中；
                // 否则「0GB 免费」这类占位档会把越界取值也认成免费。
                if ($covered) {
                    $zeroPricedMatch = true;
                }

                continue;
            }

            // 正价档位不论是否覆盖当前值都先记下来：值落在档位空隙时要靠它兜底计价。
            $pricedTiers[] = ['min' => $subMin, 'price' => $stepPrice, 'base' => $basePrice];

            if (! $covered) {
                continue;
            }

            $steps = $this->isStagePricedRangeOption($item)
                ? $this->calculateRangeChargeSteps($value, $subMin, $rangeStep)
                // 非阶梯数量型（流量、IP 数这类）：按「数量 / 步长」计费，不减区间起点。
                // 上游魔方对 judgeQuantityStage 为 false 的类型走 Cart.php 的
                // `单价 × qty`：流量 step=1，10G 就是 10 步（1.00）；
                // 数据盘 step=10，90GB 就是 ceil(90/10)=9 步（27.00）。
                : $this->guardChargeSteps(ceil($value / $rangeStep));

            return [
                'amount' => Money::add($basePrice, Money::multiply($stepPrice, $steps)),
                'selected_value' => $value,
                'steps' => $steps,
            ];
        }

        if ($zeroPricedMatch) {
            return [
                'amount' => 0.0,
                'selected_value' => $value,
            ];
        }

        // 值仍落在配置项声明的可选范围内，却没被任何档位覆盖（上游「系统盘 120 免费 +
        // 131 起每 G 0.8」的 121~130 就是这种空隙）：前台滑块按声明范围渲染，用户拖到
        // 这些值就会拿到「超出可选范围」而无法下单。这里按紧邻档位计价——既不出现 0 元
        // 放行，也不出现「选了却下不了单」。真正的越界篡改仍由下面的守卫拒绝。
        if ($rangeMax > 0 && $value <= $rangeMax && $pricedTiers !== []) {
            $tier = $this->resolveGapFallbackTier($pricedTiers, $value);

            if ($tier !== null) {
                // 两种「没被档位覆盖」的情形：
                // 1) 值落在两档之间（往下取到的是下一档的起点，如 121 取到 131）：
                //    用户只是滑到了空隙里，按下一档的最小一步兜底，收 0.8；
                // 2) 值超出所有档位但仍在声明范围内（往下取到的是最后一档的起点，
                //    如 150 取到 1）：按该档单价 × 数量，收 150 × 1.0。
                // 不能统一成「1 步」——那会让 150G 的数据盘只收 1 档的钱。
                $steps = $tier['min'] > $value
                    ? 1
                    : $this->calculateRangeChargeSteps($value, $tier['min'], $rangeStep);

                return [
                    'amount' => Money::add($tier['base'], Money::multiply($tier['price'], $steps)),
                    'selected_value' => $value,
                    'steps' => $steps,
                ];
            }
        }

        // 超出所有阶梯且不存在"无上限"兜底段：拒绝按 0 元计费，防止超大配置值绕过定价。
        // 无可见阶梯的历史配置保持原行为（按 0 元），避免误伤既有产品。
        if ($visibleSubCount > 0) {
            $label = trim((string) ($item['name'] ?? $field));
            throw new BusinessException($label !== '' ? "配置项「{$label}」超出可选范围" : '配置值超出可选范围');
        }

        return [
            'amount' => 0.0,
            'selected_value' => $value,
        ];
    }

    /**
     * 档位空隙的兜底档位：优先最近的「起点高于该值」的档位，
     * 找不到时退回起点最低的档位（按阶梯价继续往上算）。
     *
     * 例：系统盘 120G 免费、131~1024 每 G 0.8 元时，121~130 取 131 那一档，
     * 计 1 个台阶（0.8 元），与 131 的价格连续且单调。
     *
     * @param  array<int, array{min:int, price:float, base:float}>  $pricedTiers
     * @return array{min:int, price:float, base:float}|null
     */
    private function resolveGapFallbackTier(array $pricedTiers, int $value): ?array
    {
        $following = null;
        $preceding = null;

        foreach ($pricedTiers as $tier) {
            if ($tier['min'] > $value) {
                if ($following === null || $tier['min'] < $following['min']) {
                    $following = $tier;
                }

                continue;
            }

            if ($preceding === null || $tier['min'] < $preceding['min']) {
                $preceding = $tier;
            }
        }

        return $following ?? $preceding;
    }

    private function findSelectedOptionPrice(array $item, string $selected, string $billingCycle): float
    {
        return (float) $this->findSelectedOptionExtra($item, $selected, $billingCycle)['amount'];
    }

    /**
     * 选中子项的计价明细（对齐魔方子项初装费与系数）：
     *   - amount：子项周期价（已乘子项系数）；
     *   - setup_fee：子项一次性初装费（不乘系数，按子项原值）。
     *
     * 系数（sub.coefficient，默认 1）作用于子项周期价——上游用它表达
     * 「同档价格不同倍率」（如高防版带宽单价 ×1.5）；初装费是明确的固定
     * 一次性费用，不参与倍率，避免商家填的元被系数意外放大。
     *
     * @return array{amount: float, setup_fee: float}
     */
    private function findSelectedOptionExtra(array $item, string $selected, string $billingCycle): array
    {
        foreach ((array) ($item['sub'] ?? []) as $sub) {
            if ((int) ($sub['hidden'] ?? 0) === 1) {
                continue;
            }

            $subId = (string) ($sub['id'] ?? '');
            $subValue = (string) ($sub['option_name_first'] ?? $sub['option_name'] ?? $subId);

            if ($selected !== $subId && $selected !== $subValue) {
                continue;
            }

            $coefficient = $this->normalizeCoefficient($sub['coefficient'] ?? 1);
            $setupFee = round(max((float) ($sub['setup_fee'] ?? 0), 0), 2);
            $pricing = $this->normalizePricing($sub['pricing'] ?? []);
            $amount = $this->resolvePricingAmount($pricing, $billingCycle);

            if ($amount > 0) {
                return [
                    'amount' => round($amount * $coefficient, 2),
                    'setup_fee' => $setupFee,
                ];
            }

            return [
                'amount' => round((float) ($pricing[$billingCycle.'_fee'] ?? 0) * $coefficient, 2),
                'setup_fee' => $setupFee,
            ];
        }

        return ['amount' => 0.0, 'setup_fee' => 0.0];
    }

    /**
     * 子项系数归一：缺失或非正数一律按 1（不额外加价也不清零），
     * 最多保留 4 位小数。
     */
    private function normalizeCoefficient(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 1.0;
        }

        $coefficient = round((float) $value, 4);

        return $coefficient > 0 ? $coefficient : 1.0;
    }

    private function parseField(array $item): string
    {
        // 商品内唯一的表单键优先。上游 field 会被复用到与规格无关的项上：
        // 虚拟主机与 CDN 的全部配置项 field 都是 cpu，直接拿 field 当键会互相
        // 覆盖，计价取到的是最后一项的价格。前台按 form_key 提交，这里必须同一口径。
        $formKey = trim((string) ($item['form_key'] ?? ''));
        if ($formKey !== '') {
            return $formKey;
        }

        $field = trim((string) ($item['field'] ?? ''));
        if ($field !== '') {
            return $field;
        }

        $type = (int) ($item['option_type'] ?? -1);
        if (isset(self::TYPE_FIELD_MAP[$type])) {
            return self::TYPE_FIELD_MAP[$type];
        }

        $source = (string) ($item['option_name'] ?? $item['spec_key'] ?? '');
        $parts = explode('|', $source);

        return trim((string) ($parts[0] ?? ''));
    }

    /**
     * 提示型配置项（option_mode=text）：仅用于展示购买须知这类文字。
     *
     * 这类项常与真实规格项共用同一个 field（上游「明确禁止」的 field 就是 cpu），
     * 因此不能按 field 过滤，只能按配置项自身的呈现类型判断。
     *
     * @param  array<string, mixed>  $item
     */
    /**
     * 迭代「可计价」的配置项。
     *
     * 存量商品的 config_options 缺 option_mode（提示项仍标成 select），
     * 直接遍历库值会让「明确禁止」这类提示项参与计价、并写进配置快照，
     * 覆盖同 field 的真实规格。统一先经 Presenter 归一呈现类型再取。
     *
     * @return iterable<int, array<string, mixed>>
     */
    private function chargeableConfigOptions(Product $product): iterable
    {
        foreach (ProductConfigOptionPresenter::present((array) ($product->config_options ?? [])) as $item) {
            if ((int) ($item['hidden'] ?? 0) === 1) {
                continue;
            }

            // 提示型配置项（如「明确禁止」）只用于前台展示购买须知，
            // 不参与计价、也不写入快照。
            if ($this->isTextOnlyConfigOption($item)) {
                continue;
            }

            yield $item;
        }
    }

    private function isTextOnlyConfigOption(array $item): bool
    {
        return trim((string) ($item['option_mode'] ?? '')) === 'text';
    }

    private function normalizeConfigValue(array $item, mixed $value): string|int|null
    {
        if (is_array($value)) {
            return null;
        }

        $type = (int) ($item['option_type'] ?? -1);
        $isRange = in_array($type, self::RANGE_TYPES, true)
            || trim((string) ($item['option_mode'] ?? '')) === 'range';

        if ($isRange) {
            $number = (int) $value;

            return $number > 0 ? $number : null;
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        return Str::limit($text, 100, '');
    }

    private function normalizeHostname(string $hostname): string
    {
        $value = trim($hostname);
        if ($value === '') {
            return '';
        }

        $value = preg_replace('/[^A-Za-z0-9-]+/', '-', $value) ?? '';
        $value = trim($value, '-');

        return Str::lower(Str::limit($value, 63, ''));
    }

    private function normalizePricing(mixed $pricing): array
    {
        if (! is_array($pricing)) {
            return [];
        }

        if (isset($pricing[0]) && is_array($pricing[0])) {
            return (array) $pricing[0];
        }

        return $pricing;
    }

    private function resolvePricingAmount(array $pricing, string $billingCycle): float
    {
        $amount = $pricing[$billingCycle] ?? null;
        if ($amount !== null && $amount !== '' && is_numeric($amount)) {
            return round((float) $amount, 2);
        }

        $monthly = $pricing['monthly'] ?? null;
        $months = self::BILLING_CYCLE_MONTHS[$billingCycle] ?? 0;

        if ($monthly === null || $monthly === '' || ! is_numeric($monthly) || $months <= 0) {
            return 0;
        }

        return round((float) $monthly * $months, 2);
    }

    private function calculateRangeChargeSteps(int $value, int $subMin, int $rangeStep): int
    {
        if ($value <= 0) {
            return 0;
        }

        if ($subMin <= 0) {
            return $this->guardChargeSteps(ceil($value / $rangeStep));
        }

        // 与上游魔方 common.php::quantityStagePrice 一致：阶梯型按「区间内数量」计费，
        // 数量 = 选中值 - 区间起点 + 1（131G 落在 131~1024 档就是 1 个台阶，收 0.8）。
        // 注意：这只适用于阶梯型；非阶梯数量型（如流量）走「单价 × 数量」，
        // 由调用方按 option_type 分流，不能共用这一条公式。
        return $this->guardChargeSteps(floor(max($value - $subMin, 0) / $rangeStep) + 1);
    }

    /**
     * 计费步数转 int 前的溢出护栏。
     *
     * 区间配置项的值来自用户提交：PHP 会把超大的数字字符串饱和成 PHP_INT_MAX，
     * 此后 ceil($value / $rangeStep) 的浮点结果再强转 int 会溢出成负数
     * （PHP_INT_MAX / 1 → PHP_INT_MIN），乘上档位价后总价变负。正常下总价检查
     * 会拦下，但与其靠下游兜底，不如在这里直接拒绝明显离谱的步数。
     *
     * @throws BusinessException
     */
    private function guardChargeSteps(float $steps): int
    {
        if (! is_finite($steps) || $steps >= (float) PHP_INT_MAX) {
            throw new BusinessException('配置项数量过大，超出可选范围');
        }

        return (int) $steps;
    }

    private function resolveConfigLabel(array $item, string $field): string
    {
        $label = trim((string) ($item['name'] ?? ''));
        if ($label !== '') {
            return $label;
        }

        $source = trim((string) ($item['option_name'] ?? $item['spec_key'] ?? ''));
        if ($source !== '') {
            $parts = explode('|', $source, 2);
            $resolved = trim((string) ($parts[1] ?? $parts[0] ?? ''));
            if ($resolved !== '') {
                return $resolved;
            }
        }

        return $field;
    }

    private function formatAmount(float $amount): string
    {
        return Money::format($amount);
    }

    private function resolveConfigSnapshotValueLabel(array $item, string $field, string $selectedValue, bool $isRange): string
    {
        if ($selectedValue === '') {
            return '';
        }

        if (! $isRange) {
            $matched = $this->findSelectedOptionLabel($item, $selectedValue);
            if ($matched !== '') {
                return $matched;
            }
        }

        return $this->formatConfigSnapshotValue($field, $selectedValue, $item);
    }

    private function findSelectedOptionLabel(array $item, string $selectedValue): string
    {
        $normalized = Str::lower(trim($selectedValue));
        if ($normalized === '') {
            return '';
        }

        foreach ((array) ($item['sub'] ?? []) as $sub) {
            if ((int) ($sub['hidden'] ?? 0) === 1) {
                continue;
            }

            $candidates = array_filter([
                Str::lower(trim((string) ($sub['id'] ?? ''))),
                Str::lower(trim((string) ($sub['option_name_first'] ?? $sub['value'] ?? $sub['id'] ?? ''))),
                Str::lower(trim((string) ($sub['option_name'] ?? $sub['version'] ?? $sub['label'] ?? ''))),
            ]);

            if (in_array($normalized, $candidates, true)) {
                return trim((string) ($sub['version'] ?? $sub['option_name'] ?? $sub['label'] ?? $sub['option_name_first'] ?? $sub['id'] ?? ''));
            }
        }

        foreach ($this->parseConfigParameterOptions((string) ($item['parameter'] ?? '')) as $option) {
            $candidates = array_filter([
                Str::lower(trim((string) ($option['id'] ?? ''))),
                Str::lower(trim((string) ($option['value'] ?? ''))),
                Str::lower(trim((string) ($option['label'] ?? ''))),
            ]);

            if (in_array($normalized, $candidates, true)) {
                return trim((string) ($option['label'] ?? $selectedValue));
            }
        }

        return '';
    }

    private function parseConfigParameterOptions(string $parameter): array
    {
        $text = trim(str_replace("\r", "\n", $parameter));
        if ($text === '') {
            return [];
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        $segments = count($lines) > 1 ? $lines : $this->splitConfigParameterSegments($text);
        $options = [];

        foreach ($segments as $segment) {
            $pipePosition = strpos($segment, '|');
            if ($pipePosition === false) {
                $value = trim($segment);
                if ($value === '') {
                    continue;
                }

                $options[] = ['id' => $value, 'value' => $value, 'label' => $value];

                continue;
            }

            $value = trim(substr($segment, 0, $pipePosition));
            $label = trim(substr($segment, $pipePosition + 1));
            if ($value === '' && $label === '') {
                continue;
            }

            $options[] = [
                'id' => $value,
                'value' => $value,
                'label' => $label !== '' ? $label : $value,
            ];
        }

        return $options;
    }

    private function splitConfigParameterSegments(string $parameter): array
    {
        $segments = [];
        $buffer = '';

        foreach (array_filter(array_map('trim', explode(',', $parameter))) as $part) {
            $buffer = $buffer === '' ? $part : ($buffer.','.$part);

            if (str_contains($buffer, '|')) {
                $segments[] = $buffer;
                $buffer = '';
            }
        }

        if ($buffer !== '') {
            $segments[] = $buffer;
        }

        return $segments;
    }

    private function formatConfigSnapshotValue(string $field, string $value, array $item = []): string
    {
        if ($value === '') {
            return '';
        }

        if (is_numeric($value)) {
            return match ($field) {
                'cpu' => $this->normalizeNumericString($value).'核',
                'memory' => $this->formatMemorySnapshotValue((int) round((float) $value)),
                'bw', 'in_bw', 'out_bw' => $this->normalizeNumericString($value).'Mbps',
                'flow_limit' => $this->formatFlowSnapshotValue((float) $value),
                'ip_num', 'ipv6_num' => $this->normalizeNumericString($value).'个',
                'system_disk_size', 'data_disk_size' => $this->normalizeNumericString($value).'G',
                default => $this->appendConfigUnit($value, $item),
            };
        }

        if (in_array($field, ['system_disk_size', 'data_disk_size'], true)) {
            if (preg_match('/^lin:(\d+(?:\.\d+)?),win:(\d+(?:\.\d+)?)(?:,\d+)?$/i', $value, $matches) === 1) {
                return 'Linux '.$this->normalizeNumericString($matches[1]).'G / Windows '.$this->normalizeNumericString($matches[2]).'G';
            }

            $parts = array_map('trim', explode(',', $value));
            if (isset($parts[0]) && is_numeric($parts[0])) {
                return $this->normalizeNumericString($parts[0]).'G';
            }
        }

        if ($field === 'flow_way') {
            return match (Str::lower($value)) {
                'in' => '入方向',
                'out' => '出方向',
                'all' => '进出汇总',
                default => $value,
            };
        }

        if ($field === 'network_type') {
            return match (Str::lower($value)) {
                'normal', 'classic' => '经典网络',
                'vpc' => 'VPC 网络',
                default => $value,
            };
        }

        return $value;
    }

    private function appendConfigUnit(string $value, array $item = []): string
    {
        $unit = trim((string) ($item['unit'] ?? ''));

        return $unit !== '' && is_numeric($value)
            ? $this->normalizeNumericString($value).$unit
            : $value;
    }

    private function formatMemorySnapshotValue(int $value): string
    {
        if ($value <= 0) {
            return '0';
        }

        if ($value < 1024) {
            return $value.'M';
        }

        if ($value % 1024 === 0) {
            return ((string) ($value / 1024)).'G';
        }

        return $value.'M';
    }

    private function formatFlowSnapshotValue(float $value): string
    {
        if ($value <= 0) {
            return '不限';
        }

        if ($value >= 1024 && fmod($value, 1024.0) === 0.0) {
            return $this->normalizeNumericString($value / 1024).'TB';
        }

        return $this->normalizeNumericString($value).'G';
    }

    private function normalizeNumericString(float|int|string $value): string
    {
        $number = (float) $value;

        if ((float) ((int) $number) === $number) {
            return (string) ((int) $number);
        }

        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }
}
