<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\UserSocialBinding;
use App\Services\Order\Concerns\HandlesOrderCalculation;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductFullPathResolver;
use App\Services\System\OperationLogService;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use App\Support\Money;
use App\Support\OrderInvoiceNoGenerator;
use App\Support\ProductConfigOptionPresenter;
use App\Support\ProductPayType;
use App\Support\StockReservation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 账单购买结算服务（Invoice-first Checkout）
 * 直接创建 Invoice，Order 仅作为内部开通投影，不对用户展示为交易主模型。
 */
class CheckoutService
{
    use HandlesOrderCalculation;

    // RANGE_TYPES / OS_TYPES / BILLING_CYCLE_MONTHS / TYPE_FIELD_MAP 已移入 HandlesOrderCalculation Trait

    public function __construct(
        private InvoiceService $invoiceService,
        private PaymentService $paymentService,
        private ProductCatalogService $productCatalogService,
        private CheckoutSecurityService $checkoutSecurityService,
        private CouponService $couponService,
        private OperationLogService $operationLogService,
        private AdminOrderNotificationService $adminOrderNotificationService,
        private ?AgentDiscountService $agentDiscountService = null,
        private ?ProductDisplayNameResolver $productDisplayNameResolver = null,
    ) {}

    /**
     * 只读购买选项：供开放接口/上游协议展示当前商品可售周期与配置项。
     * 不签发报价、不预占库存、不改变普通下单流程。
     *
     * @return array<string, mixed>
     */
    public function purchaseOptions(Product $product): array
    {
        $cycles = [];
        foreach (array_keys((array) $product->pricing) as $cycle) {
            if (BillingCycle::months((string) $cycle) === null
                || BillingCycle::normalize((string) $cycle) === BillingCycle::ON_TRIAL
                || $product->getPriceByBillingCycle((string) $cycle) <= 0) {
                continue;
            }

            $cycles[] = ['code' => $cycle, 'label' => BillingCycle::label($cycle)];
        }
        usort($cycles, fn (array $left, array $right): int => BillingCycle::sortRank((string) $left['code']) <=> BillingCycle::sortRank((string) $right['code']));

        $options = [];
        foreach ($this->chargeableConfigOptions($product) as $item) {
            $key = $this->parseField($item);
            if ($key === '') {
                continue;
            }

            $option = [
                'key' => $key,
                'name' => $this->resolveConfigLabel($item, $key),
                'required' => (int) ($item['required'] ?? 0) === 1,
            ];
            if (ProductConfigOptionPresenter::isRangeOptionType((int) ($item['option_type'] ?? 0))
                || ($item['option_mode'] ?? '') === 'range') {
                $min = max(0, (int) ($item['qty_minimum'] ?? 0));
                $max = (int) ($item['qty_maximum'] ?? 0);
                if ($max > 0 && $max >= $min) {
                    $options[] = [...$option, 'type' => 'range', 'min' => $min, 'max' => $max, 'step' => (int) ($item['qty_step'] ?? 1), 'unit' => (string) ($item['unit'] ?? '')];
                }

                continue;
            }

            $choices = $this->purchaseConfigChoices($item);
            if ($choices !== []) {
                $options[] = [...$option, 'type' => 'select', 'choices' => $choices];
            }
        }

        return [
            'product_id' => (int) $product->id,
            'billing_cycles' => $cycles,
            'config_options' => $options,
        ];
    }

    /**
     * 目录/导入起价使用本地价表：逐周期取每个必选项的最低可选配置价，并按
     * discount_exempt（管理端 is_discount=false）拆出可打折与豁免金额；子项初装费另计，
     * 供调用方与 priceQuoteForUser() 同口径计算起价。
     *
     * @param  array<int, string>  $cycles
     * @param  array<int, string>  $optionalFields
     * @return array<string, array{discountable: float, exempt: float, setup_fee: float}>
     */
    public function minimumLocalConfigBreakdown(Product $product, array $cycles, array $optionalFields): array
    {
        $amounts = [];
        foreach ($cycles as $cycle) {
            $amounts[$cycle] = ['discountable' => 0.0, 'exempt' => 0.0, 'setup_fee' => 0.0];
        }

        foreach ($this->chargeableConfigOptions($product) as $item) {
            $field = $this->parseField($item);
            if ($field === '' || $field === 'os' || (int) ($item['option_type'] ?? 0) === 5
                || (empty($item['required']) && in_array($field, $optionalFields, true))) {
                continue;
            }
            $range = ProductConfigOptionPresenter::isRangeOptionType((int) ($item['option_type'] ?? 0))
                || ($item['option_mode'] ?? '') === 'range';
            $exempt = (bool) ($item['discount_exempt'] ?? false);

            foreach ($cycles as $cycle) {
                $minimumAmount = INF;
                $setupAtMinimum = 0.0;
                foreach ((array) ($item['sub'] ?? []) as $sub) {
                    if (! empty($sub['hidden'])) {
                        continue;
                    }
                    $subSetup = 0.0;
                    if ($range) {
                        // 单个阶梯的增量非负，只需比较各可选阶梯中第一个符合步长的值。
                        $start = (int) ($item['qty_minimum'] ?? 0);
                        $step = max((int) ($item['qty_step'] ?? 1), 1);
                        $value = $start + (int) ceil(max(0, (int) ($sub['qty_minimum'] ?? 0) - $start) / $step) * $step;
                        if ($value > min((int) ($item['qty_maximum'] ?? 0), (int) ($sub['qty_maximum'] ?? ($item['qty_maximum'] ?? 0)))) {
                            continue;
                        }
                        $amount = (float) $this->calculateRangeOptionExtraDetail($item, $cycle, [$field => $value], $field)['amount'];
                    } else {
                        $extra = $this->findSelectedOptionExtra(
                            $item,
                            (string) ($sub['option_name_first'] ?? $sub['option_name'] ?? $sub['id'] ?? ''),
                            $cycle
                        );
                        $amount = (float) $extra['amount'];
                        $subSetup = max((float) $extra['setup_fee'], 0.0);
                    }
                    $amount = max(0.0, $amount);
                    if ($amount < $minimumAmount || ($amount === $minimumAmount && $subSetup < $setupAtMinimum)) {
                        $minimumAmount = $amount;
                        $setupAtMinimum = $subSetup;
                    }
                }
                if ($minimumAmount === INF) {
                    continue;
                }
                $bucket = $exempt ? 'exempt' : 'discountable';
                $amounts[$cycle][$bucket] = Money::add($amounts[$cycle][$bucket], $minimumAmount);
                $amounts[$cycle]['setup_fee'] = Money::add($amounts[$cycle]['setup_fee'], $setupAtMinimum);
            }
        }

        return $amounts;
    }

    /**
     * 兼容只加总配置周期价的调用方（不含子项初装费，初装费见 minimumLocalConfigBreakdown）。
     *
     * @param  array<int, string>  $cycles
     * @param  array<int, string>  $optionalFields
     * @return array<string, float>
     */
    public function minimumLocalConfigAmounts(Product $product, array $cycles, array $optionalFields): array
    {
        $amounts = [];
        foreach ($this->minimumLocalConfigBreakdown($product, $cycles, $optionalFields) as $cycle => $breakdown) {
            $amounts[$cycle] = Money::add($breakdown['discountable'], $breakdown['exempt']);
        }

        return $amounts;
    }

    /**
     * 对 quote() 结果应用与结算一致的折扣拆分：
     * 折扣基数 = base_amount + setup_fee + discountable_config_amount；
     * discount_exempt_config_amount（is_discount=false）不参与折扣，折后原样加回。
     * 标准价（price_basis=standard）或没有登录账号时直接返回原价，
     * 不调用 AgentDiscountService，避免 null 用户回退到默认客户组折扣。
     *
     * @param  array<string, mixed>  $quote  quote() 的返回结构
     * @return array{amount: float, original_amount: float, discount_base_amount: float, discount_exempt_amount: float, rate: float, standard: bool, pricing: array<string, mixed>}
     */
    public function priceQuoteForUser(Product $product, ?User $user, array $quote, bool $standard = false): array
    {
        $discountBaseAmount = (float) ($quote['discountable_config_amount'] ?? 0)
            + (float) ($quote['base_amount'] ?? 0)
            + (float) ($quote['setup_fee'] ?? 0);
        $exemptConfigAmount = (float) ($quote['discount_exempt_config_amount'] ?? 0);
        $originalAmount = (float) ($quote['total_amount'] ?? 0);

        if ($standard || ! $user instanceof User) {
            $amount = Money::round($originalAmount);

            return [
                'amount' => $amount,
                'original_amount' => $amount,
                'discount_base_amount' => Money::round($discountBaseAmount),
                'discount_exempt_amount' => Money::round($exemptConfigAmount),
                'rate' => 1.0,
                'standard' => true,
                'pricing' => [
                    'discount_kind' => 'standard',
                    'discount_source' => 'standard',
                    'original_amount' => $amount,
                    'discounted_amount' => $amount,
                    'discount_amount' => 0.0,
                    'discount_rate' => 100.0,
                    'cost_rate' => 0.0,
                    'cost_amount' => 0.0,
                    'agent_group_id' => null,
                    'agent_group_name' => null,
                    'product_discount_group_id' => null,
                    'customer_group_id' => null,
                    'customer_group_name' => null,
                ],
            ];
        }

        $pricing = ($this->agentDiscountService ?? new AgentDiscountService)->apply($product, $user, $discountBaseAmount);
        $amount = (float) $pricing['discounted_amount'] + $exemptConfigAmount;

        return [
            'amount' => $amount,
            'original_amount' => $originalAmount,
            'discount_base_amount' => Money::round($discountBaseAmount),
            'discount_exempt_amount' => Money::round($exemptConfigAmount),
            'rate' => (float) $pricing['discount_rate'] / 100,
            'standard' => false,
            'pricing' => $pricing,
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function purchaseConfigChoices(array $item): array
    {
        // 只有未配置子项的商品才读旧参数串，避免把隐藏子项从参数串重新暴露。
        $children = ($item['sub'] ?? []) !== [] ? $item['sub'] : $this->parseConfigParameterOptions((string) ($item['parameter'] ?? ''));
        $choices = [];

        foreach ((array) $children as $child) {
            if ((int) ($child['hidden'] ?? 0) === 1) {
                continue;
            }

            $value = (string) ($child['value'] ?? $child['option_name_first'] ?? $child['id'] ?? '');
            if ($value === '' || $this->normalizeConfigValue($item, $value) !== $value) {
                continue;
            }

            $label = trim((string) ($child['version'] ?? $child['label'] ?? $child['option_name'] ?? ''));
            $choices[$value] ??= ['value' => $value, 'label' => $label === '' ? $value : $label];
        }

        return array_values($choices);
    }

    /**
     * 创建新购账单
     */
    public function create(int $userId, array $data, array $context = [], ?\Closure $onCreated = null): Invoice
    {
        $productId = (int) ($data['product_id'] ?? 0);
        $billingCycle = trim((string) ($data['billing_cycle'] ?? ''));
        $quantity = max((int) ($data['quantity'] ?? 1), 1);
        $rawConfig = (array) ($data['config'] ?? []);
        $quoteToken = trim((string) ($data['quote_token'] ?? ''));
        $userCouponId = (int) ($data['user_coupon_id'] ?? 0);
        $idempotencyKey = trim((string) ($context['idempotency_key'] ?? ''));
        $startedAt = microtime(true);

        throw_if($productId <= 0, new BusinessException('商品信息错误'));
        throw_if($billingCycle === '', new BusinessException('计费周期不能为空'));

        // 多件购买的商品级预检（事务外，与 inspectStockBeforeCheckout 同层）：
        // 未开启 allow_qty 的商品在这里就拦下，不带着非法 quantity 打上游库存。
        $precheckProduct = Product::query()->find($productId);
        throw_if(
            $quantity > 1
                && $precheckProduct instanceof Product
                && ! (bool) $precheckProduct->allow_qty,
            new BusinessException('该商品不支持一次购买多件，请分次下单')
        );
        throw_if($quoteToken === '', new BusinessException('报价凭证已失效，请刷新配置后重试'));
        throw_if($idempotencyKey === '', new BusinessException('请求缺少幂等标识，请刷新页面后重试'));

        $lockKey = 'lock:invoice:create:'.$userId.':'.sha1($idempotencyKey);

        try {
            $invoice = Cache::lock($lockKey, 20)->block(5, function () use (
                $userId,
                $productId,
                $billingCycle,
                $quantity,
                $rawConfig,
                $quoteToken,
                $userCouponId,
                $idempotencyKey,
                $onCreated,
                $context
            ) {
                $idempotentInvoiceId = $this->checkoutSecurityService->resolveIdempotentInvoiceId($userId, $idempotencyKey);
                if ($idempotentInvoiceId) {
                    $existing = $this->freshCheckoutInvoice($idempotentInvoiceId);
                    if ($existing) {
                        return $existing;
                    }
                }

                // 上游实时库存校验放在事务外：它会打一次上游面板并回写 products.stock，
                // 持着 products 行锁做这件事会把同商品的所有并发下单串行化到上游往返时长上。
                $this->inspectStockBeforeCheckout($productId, $quantity);

                return DB::transaction(function () use (
                    $userId,
                    $productId,
                    $billingCycle,
                    $quantity,
                    $rawConfig,
                    $quoteToken,
                    $userCouponId,
                    $idempotencyKey,
                    $onCreated,
                    $context
                ) {
                    $product = Product::query()->lockForUpdate()->findOrFail($productId);
                    throw_if($product->status !== 1, new BusinessException('产品已下架'));
                    // 多件购买的商品级开关（对齐魔方 allow_qty）：计价/库存/账单的
                    // quantity 缩放链路本来就在，这里只做商品级闸门。
                    throw_if(
                        $quantity > 1 && ! (bool) $product->allow_qty,
                        new BusinessException('该商品不支持一次购买多件，请分次下单')
                    );
                    $product->loadMissing('supplier');
                    $user = User::query()->findOrFail($userId);
                    // 上游实时库存校验已移到事务外（见 inspectStockBeforeCheckout）。
                    // 它走 strict 模式：不读缓存、直接打上游面板，并把结果回写 products.stock。
                    // 原来在这里执行 = 持着 products 行锁做一次网络往返（最坏 60 秒），
                    // 同一商品的其他用户全部阻塞在这把行锁上，超过
                    // innodb_lock_wait_timeout（默认 50 秒）直接 SQLSTATE 1205 → 下单 500。
                    $this->assertPurchaseRequires($product, $userId);

                    // 试用下单：与魔方财务 pay_type 的试用四项同口径——
                    // 商品必须开放试用，且满足资格条件（email/phone/wechat/realname）
                    // 与每人台数上限（trial_max_per_user，1=一台，-1=不限）。
                    if ($billingCycle === BillingCycle::ON_TRIAL) {
                        $this->assertTrialQualification($product, $user, $quantity);
                    }

                    // free 周期只属于 pay_type=free 的免费领取商品；付费商品带 free 进来
                    // 不能借零元豁免绕过金额校验（quote() 内同样拦截，这里是结算入口的兜底）。
                    throw_if(
                        $billingCycle === BillingCycle::FREE && $product->payType() !== ProductPayType::FREE,
                        new BusinessException('无效的计费周期')
                    );

                    $normalizedConfig = $this->normalizeConfig($product, $rawConfig);
                    // 配置项联动：依赖条件不满足的组合直接拒绝
                    $this->assertConfigDependencies($product, $normalizedConfig);
                    // V10 报价绑定上游采购指纹；受托管的固定套餐始终冻结绑定身份。
                    $managedImport = app(ProviderResolver::class)
                        ->resolveForProduct($product)
                        ->supports(ProvidesManagedProductImport::class);
                    $upstreamPurchaseFingerprint = (($context['enforce_upstream_purchase_fingerprint'] ?? false) === true || $managedImport)
                        ? $this->managedUpstreamPurchaseFingerprint($product)
                        : null;
                    $fingerprintConfig = $upstreamPurchaseFingerprint === null
                        ? $normalizedConfig
                        : $normalizedConfig + ['_upstream_purchase_fingerprint' => $upstreamPurchaseFingerprint];
                    $fingerprint = $this->checkoutSecurityService->buildCheckoutFingerprint(
                        $product->id, $billingCycle, $quantity, $fingerprintConfig, $userCouponId
                    );
                    // 同一对接账号可能代多个下游客户在短时间内购买完全相同的配置；
                    // 只有同一外部订单（相同幂等键）允许按请求指纹复用未付账单。
                    if (($context['isolate_external_order'] ?? false) === true) {
                        $fingerprint = hash('sha256', $idempotencyKey.'|'.$fingerprint);
                    }

                    $recentInvoiceId = $this->checkoutSecurityService->resolveFingerprintInvoiceId($userId, $fingerprint);
                    if ($recentInvoiceId) {
                        $recent = $this->freshCheckoutInvoice($recentInvoiceId);
                        if ($recent instanceof Invoice && $this->isReusableByFingerprint($recent)) {
                            $this->checkoutSecurityService->rememberCreatedInvoice($userId, $idempotencyKey, $fingerprint, (int) $recent->id);

                            return $recent;
                        }
                    }

                    // DB 层幂等兜底：volatile 缓存映射只有 15 分钟 TTL，驱逐/重启后同一幂等键的
                    // 重试仍必须复用既有账单，不能重复建单扣费。invoices 上有
                    // (user_id, idempotency_key) 唯一索引兜住并发极端场景：后到者撞索引回滚，
                    // 重试即命中这里。幂等键仅在开放 API 下单时非空。
                    if ($idempotencyKey !== '') {
                        $idempotentInvoiceId = (int) (Invoice::query()
                            ->where('user_id', $userId)
                            ->where('idempotency_key', $idempotencyKey)
                            ->value('id') ?? 0);
                        if ($idempotentInvoiceId > 0) {
                            $idempotentInvoice = $this->freshCheckoutInvoice($idempotentInvoiceId);
                            if ($idempotentInvoice) {
                                $this->checkoutSecurityService->rememberCreatedInvoice($userId, $idempotencyKey, $fingerprint, $idempotentInvoiceId);

                                return $idempotentInvoice;
                            }
                        }
                    }

                    $quote = $this->quote($product, $billingCycle, $normalizedConfig, $quantity);
                    // 与 V10/开放接口共用同一份折扣拆分：豁免配置不参与折扣，初装费进折扣基数。
                    $quotePricing = $this->priceQuoteForUser($product, $user, $quote);
                    $agentPricing = $quotePricing['pricing'];
                    $originalAmount = $quotePricing['original_amount'];
                    $amount = $quotePricing['amount'];
                    $agentPricing['agent_amount'] = $amount;
                    $quote['original_total_amount'] = $this->formatAmount($originalAmount);
                    $quote['discount_kind'] = (string) ($agentPricing['discount_kind'] ?? '');
                    $quote['agent_discount_rate'] = $this->formatAmount($agentPricing['discount_rate']);
                    $quote['agent_discount_amount'] = $this->formatAmount($agentPricing['discount_amount']);
                    $quote['agent_amount'] = $this->formatAmount($amount);
                    $quote['cost_amount'] = $this->formatAmount($agentPricing['cost_amount']);
                    $quote['agent_group_id'] = $agentPricing['agent_group_id'];
                    $quote['agent_group_name'] = $agentPricing['agent_group_name'];
                    $quote['customer_group_id'] = $agentPricing['customer_group_id'] ?? null;
                    $quote['customer_group_name'] = $agentPricing['customer_group_name'] ?? null;
                    $quote['product_discount_group_id'] = $agentPricing['product_discount_group_id'];
                    $quote['cost_rate'] = $this->formatAmount($agentPricing['cost_rate']);
                    $configPricingSnapshot = $this->buildConfigPricingSnapshot($product, $billingCycle, $normalizedConfig, $quantity);
                    if (($context['exclude_setup_fee_from_renewal'] ?? false) === true) {
                        // 新购总额仍含初装费；另存续费原价，供开通锁价与后续续费折扣使用。
                        $configPricingSnapshot['renew_base_amount'] = Money::format(
                            Money::add($quote['base_amount'], $quote['config_amount'])
                        );
                    }
                    if ($upstreamPurchaseFingerprint !== null) {
                        $configPricingSnapshot['upstream_purchase_fingerprint'] = $upstreamPurchaseFingerprint;
                    }
                    $displayNamePayload = $this->resolveProductDisplayNameResolver()->resolveForProduct($product, $normalizedConfig);
                    $productDisplayName = $this->resolveCheckoutProductDisplayName($displayNamePayload);
                    $invoiceConfigSnapshot = $this->withProductDisplaySnapshot($product, $normalizedConfig, $productDisplayName);
                    // 预扣库存并把实际预扣量写入快照：取消/退款侧（StockReservation::restore）
                    // 按该记录精确回补，避免对未预扣订单（库存 0 或 -1 无上限）误加库存
                    $invoiceConfigSnapshot['stock_reserved'] = StockReservation::reserve($product, $quantity);
                    // 试用单可以是 0 元（免费试用）：金额校验只对普通周期生效，
                    // 试用资格与「每人一次」在进事务前已校验过。
                    // 免费领取（pay_type=free + free 周期）同样是 0 元单，走既有零元收口链路；
                    // 付费商品的 free 周期已在前面拦截，这里的豁免只会落到真正的免费商品上。
                    throw_if(
                        ! in_array($billingCycle, [BillingCycle::ON_TRIAL, BillingCycle::FREE], true)
                        && $amount <= 0,
                        new BusinessException('无效的计费周期')
                    );

                    $couponPayload = $this->couponService->reserveOwnedCouponForInvoice(
                        $userCouponId, $userId, $product, $billingCycle, $amount, InvoiceType::NEW_PURCHASE
                    );
                    $discountAmount = (float) ($couponPayload['discount_amount'] ?? 0);
                    $payableAmount = max($amount - $discountAmount, 0);

                    $this->checkoutSecurityService->assertQuoteToken(
                        $quoteToken, $product->id, $billingCycle, $quantity, $normalizedConfig,
                        $this->formatAmount($amount), $this->formatAmount($payableAmount),
                        $couponPayload['user_coupon_id'] ?? $userCouponId,
                        $agentPricing,
                        $userId,
                        $upstreamPurchaseFingerprint
                    );

                    $invoice = Invoice::query()->create([
                        'invoice_no' => Invoice::generateInvoiceNo(),
                        'user_id' => $userId,
                        'product_id' => $product->id,
                        'product_spec_snapshot' => $productDisplayName,
                        'product_type_snapshot' => (string) $product->product_type,
                        'coupon_id' => $couponPayload['id'] ?? null,
                        'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                        'coupon_code' => $couponPayload['code'] ?? null,
                        'type' => InvoiceType::NEW_PURCHASE,
                        'amount' => $payableAmount,
                        'discount' => $discountAmount,
                        'billing_cycle' => $billingCycle,
                        'quantity' => $quantity,
                        'config_snapshot' => $invoiceConfigSnapshot,
                        'config_pricing_snapshot' => $configPricingSnapshot,
                        'coupon_snapshot' => $couponPayload,
                        'status' => InvoiceStatus::UNPAID,
                        'due_date' => now()->addDays(7),
                        'trace_id' => (string) ($context['trace_id'] ?? ''),
                        'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                    ]);
                    $this->invoiceService->syncProjection($invoice);

                    // 创建 shadow Order 记录：不对用户展示，仅供上游开通链路使用。
                    // Invoice 是用户侧唯一业务凭证；Order 是内部基础设施。
                    $this->createShadowOrderForInvoice(
                        $invoice,
                        $userId,
                        $product,
                        $billingCycle,
                        $quantity,
                        $invoiceConfigSnapshot,
                        $configPricingSnapshot,
                        $productDisplayName,
                        $amount,
                        $discountAmount,
                        $payableAmount,
                        $couponPayload
                    );

                    // 需与账单原子保存的外部订单关联只在首次建单时写入，失败一起回滚。
                    if ($onCreated !== null) {
                        $onCreated($invoice, $product);
                    }

                    // 库存预扣已由 StockReservation::reserve 完成并写入快照（见上方）
                    $this->checkoutSecurityService->rememberCreatedInvoice(
                        $userId, $idempotencyKey, $fingerprint, (int) $invoice->id
                    );

                    $this->operationLogService->write(
                        userId: $userId,
                        userType: 'client',
                        action: 'invoice.create',
                        module: 'invoice',
                        targetId: (int) $invoice->id,
                        detail: [
                            'invoice_no' => (string) $invoice->invoice_no,
                            'product_id' => (int) $product->id,
                            'product_name' => $productDisplayName,
                            'product_full_path' => (string) ($invoiceConfigSnapshot['product_full_path'] ?? ''),
                            'billing_cycle' => $billingCycle,
                            'quantity' => $quantity,
                            'amount' => $this->formatAmount($amount),
                            'discount' => $this->formatAmount($discountAmount),
                            'coupon_code' => (string) ($couponPayload['code'] ?? ''),
                            'quote_token_hash' => substr(hash('sha256', $quoteToken), 0, 16),
                            'idempotency_key_hash' => substr(hash('sha256', $idempotencyKey), 0, 16),
                            'trace_id' => (string) ($context['trace_id'] ?? ''),
                        ],
                        ipAddress: (string) ($context['ip_address'] ?? ''),
                    );

                    return $invoice->load('product');
                });
            });

            if ($invoice instanceof Invoice && $invoice->wasRecentlyCreated) {
                // 使用 invoice-only 通知通道
                $this->adminOrderNotificationService->notifyInvoicePaidAfterResponse($invoice);
            }

            $this->safeLog('info', '[购买链路] 下单耗时', [
                'result' => $invoice->wasRecentlyCreated ? 'created' : 'reused',
                'user_id' => $userId,
                'product_id' => $productId,
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ]);

            return $invoice;
        } catch (LockTimeoutException) {
            throw new BusinessException('订单正在处理中，请勿重复提交');
        } catch (QueryException $exception) {
            // 幂等键撞唯一索引：上面按键查到账单但它已作废（freshCheckoutInvoice 返回 null），
            // 于是仍拿同一个 idempotency_key 插入，撞 invoices_user_idempotency_key_unique。
            // 事务已回滚，这里按 (user_id, idempotency_key) 再查一次，避免把可恢复冲突变成 500。
            if ($this->isIdempotencyKeyConflict($exception)) {
                return $this->reuseInvoiceOnIdempotencyKeyConflict($userId, $idempotencyKey);
            }

            throw $exception;
        }
    }

    /**
     * 取消账单（未支付的用户端取消）
     */
    public function cancel(Invoice $invoice, array $context = []): Invoice
    {
        $updatedInvoice = DB::transaction(function () use ($invoice, $context) {
            $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ((int) $lockedInvoice->status === InvoiceStatus::CANCELLED
                && DownstreamOrderIdentity::isPurchaseInvoice($lockedInvoice)) {
                return null;
            }

            throw_if(
                ! in_array((int) $lockedInvoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true),
                new BusinessException('当前账单状态不支持取消')
            );

            $pendingPayments = Payment::query()
                ->where('invoice_id', $lockedInvoice->id)
                ->where('status', PaymentStatus::PENDING)
                ->lockForUpdate()
                ->get();

            foreach ($pendingPayments as $pending) {
                if ($this->paymentService->restoreReservedMixBalance($pending, [
                    'trace_id' => (string) ($context['trace_id'] ?? ''),
                    'closed_reason' => 'invoice_cancelled',
                ])) {
                    continue;
                }

                $callbackRaw = (array) ($pending->callback_raw ?? []);
                $callbackRaw['closed_reason'] = 'invoice_cancelled';
                $callbackRaw['closed_by'] = (string) ($context['actor_type'] ?? 'system');
                $callbackRaw['trace_id'] = (string) ($context['trace_id'] ?? '');

                $pending->forceFill([
                    'status' => PaymentStatus::FAILED,
                    'callback_raw' => $callbackRaw,
                ])->save();
                $this->paymentService->syncProjection($pending);
            }

            $releasedV10Stock = ZjmfV10Reservation::release($lockedInvoice);
            $lockedInvoice->forceFill(['status' => InvoiceStatus::CANCELLED])->save();

            $linkedOrder = $lockedInvoice->order_id
                ? Order::query()->lockForUpdate()->find((int) $lockedInvoice->order_id)
                : null;
            if ($linkedOrder instanceof Order && (int) $linkedOrder->status === OrderStatus::PENDING) {
                $linkedOrder->forceFill(['status' => OrderStatus::CANCELLED])->save();
            }

            $this->couponService->releaseInvoiceCoupon($lockedInvoice);

            // 新购账单取消时按快照精确回补库存（快照缺失时回退历史行为）
            if (! $releasedV10Stock && in_array((string) $lockedInvoice->type, [InvoiceType::NEW_PURCHASE, 'normal'], true) && $lockedInvoice->product_id) {
                $product = Product::query()->lockForUpdate()->find($lockedInvoice->product_id);
                if ($product instanceof Product) {
                    StockReservation::restore($product, $lockedInvoice->config_snapshot, (int) ($lockedInvoice->quantity ?? 1));
                }
            }

            return $lockedInvoice->fresh(['user:id,email,nickname', 'product', 'service']) ?? $lockedInvoice;
        }, 3);

        if ($updatedInvoice === null) {
            return $invoice->fresh(['user:id,email,nickname', 'product', 'service']) ?? $invoice;
        }

        $actorType = trim((string) ($context['actor_type'] ?? 'system')) ?: 'system';
        $actorUserId = isset($context['actor_user_id']) ? (int) ($context['actor_user_id'] ?? 0) : 0;
        if ($actorType === 'client' && $actorUserId <= 0) {
            $actorUserId = (int) $updatedInvoice->user_id;
        }

        $this->operationLogService->write(
            userId: $actorUserId > 0 ? $actorUserId : null,
            userType: $actorType,
            action: 'invoice.cancel',
            module: 'invoice',
            targetId: (int) $updatedInvoice->id,
            detail: [
                'invoice_no' => (string) $updatedInvoice->invoice_no,
                'invoice_type' => (string) $updatedInvoice->type,
                'product_id' => (int) ($updatedInvoice->product_id ?? 0),
                'actor_name' => (string) ($context['actor_name'] ?? ''),
                'reason' => (string) ($context['reason'] ?? ''),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ],
            ipAddress: ($context['ip_address'] ?? null) ? (string) $context['ip_address'] : null,
        );

        return $updatedInvoice;
    }

    public function cancelExpiredUnpaidInvoice(Invoice $invoice, array $context = []): Invoice
    {
        $freshInvoice = $invoice->fresh() ?? $invoice;

        if (! in_array((int) $freshInvoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)) {
            return $freshInvoice;
        }

        // 0 元账单不该被当成「超时未付」取消：前端对零元单只下发一个禁用按钮，
        // 客户没有任何支付入口，等 5 分钟窗口过期就被取消，试用/免费单直接丢失。
        // 这里改走 0 元收口链路（与 PaymentService 的语义一致）；收口失败再保留原账单，
        // 交由定时清理重试。
        if (round((float) $freshInvoice->amount, 2) <= 0
            && round((float) ($freshInvoice->paid_amount ?? 0), 2) <= 0) {
            $user = User::query()->find((int) $freshInvoice->user_id);
            if ($user instanceof User) {
                try {
                    return $this->paymentService->settleZeroAmountInvoice($freshInvoice, $user, array_merge([
                        'operator' => 'system',
                        'operator_name' => 'payment-window-expired',
                        'reason' => 'zero_amount_settlement',
                    ], $context));
                } catch (\Throwable $exception) {
                    Log::warning('[账务] 0 元账单在支付窗口过期时收口失败，保留待支付', [
                        'invoice_id' => (int) $freshInvoice->id,
                        'invoice_no' => (string) $freshInvoice->invoice_no,
                        'message' => $exception->getMessage(),
                        'exception' => $exception::class,
                    ]);
                }
            }

            return $freshInvoice;
        }

        if (! $this->checkoutSecurityService->isPaymentSessionExpired($freshInvoice)) {
            return $freshInvoice;
        }

        return $this->cancel($freshInvoice, array_merge([
            'actor_type' => 'system',
            'actor_name' => 'payment-window-expired',
            'reason' => 'payment_window_expired',
        ], $context));
    }

    public function cancelExpiredUnpaidInvoicesForUser(int $userId, array $context = []): int
    {
        $threshold = now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds());
        $invoices = Invoice::query()
            ->where('user_id', $userId)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
            ->where('created_at', '<=', $threshold)
            ->get();

        $count = 0;

        foreach ($invoices as $invoice) {
            $updated = $this->cancelExpiredUnpaidInvoice($invoice, $context);
            if ((int) $updated->status === InvoiceStatus::CANCELLED) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 为账单创建影子 Order 记录：仅内部使用，不对用户展示。
     * 目的是让原本依赖 Order 的上游开通链路、优惠券统计、退款等逻辑继续工作。
     *
     * @param  array<string,mixed>  $couponPayload
     * @param  array<string,mixed>  $configSnapshot
     * @param  array<string,mixed>  $configPricingSnapshot
     */
    private function createShadowOrderForInvoice(
        Invoice $invoice,
        int $userId,
        Product $product,
        string $billingCycle,
        int $quantity,
        array $configSnapshot,
        array $configPricingSnapshot,
        string $productDisplayName,
        float $amount,
        float $discountAmount,
        float $payableAmount,
        ?array $couponPayload,
    ): Order {
        $orderNo = OrderInvoiceNoGenerator::deriveOrderNoFromInvoiceNo((string) $invoice->invoice_no)
            ?? Order::generateOrderNo();

        $order = Order::query()->create([
            'order_no' => $orderNo,
            'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
            'user_id' => $userId,
            'product_id' => $product->id,
            'product_spec_snapshot' => $productDisplayName,
            'product_type_snapshot' => (string) $product->product_type,
            'type' => OrderType::NEW,
            'coupon_id' => $couponPayload['id'] ?? null,
            'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
            'coupon_code' => $couponPayload['code'] ?? null,
            'amount' => $payableAmount,
            'discount' => $discountAmount,
            'paid_amount' => 0,
            'billing_cycle' => $billingCycle,
            'quantity' => $quantity,
            'config_snapshot' => $configSnapshot,
            'config_pricing_snapshot' => $configPricingSnapshot,
            'coupon_snapshot' => $couponPayload,
            'status' => OrderStatus::PENDING,
        ]);

        // 双向绑定
        $invoice->forceFill(['order_id' => $order->id])->save();

        return $order;
    }

    /**
     * @param  array<string, mixed>  $displayNamePayload
     */
    private function resolveCheckoutProductDisplayName(array $displayNamePayload): string
    {
        foreach (['combined_display_name', 'product_spec_display', 'product_display_name'] as $key) {
            $value = trim((string) ($displayNamePayload[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * 校验商品的购买前置条件。
     *
     * 实名与手机号都按商品维度的 purchase_requires 开关判定：管理端 StoreProductRequest
     * 校验该开关、AdminProductDetailResource 与 ProductResource 对外暴露它，官网也据此
     * 渲染购买条件，因此后端必须真正读取，否则整条链路是在对管理员撒谎。
     *
     * 注意：中国大陆的 IDC / 云服务受实名制约束，面向大陆主体的部署应在商品上开启
     * require_verification；本系统同时存在非大陆主体的部署场景，故不在此处硬编码强制。
     */
    /**
     * 下单前的上游实时库存校验（在 DB::transaction 之外执行）。
     *
     * assertProductCanBeProvisioned 走 strict 模式：不读缓存、直接打上游面板
     * （单次请求有 60 秒硬上限），并把结果回写 products.stock。这个动作必须在
     * products 行锁之外完成——否则同一商品的所有并发下单都被串行化到上游往返
     * 时长上，后来的请求等锁超过 innodb_lock_wait_timeout（默认 50 秒）就是
     * SQLSTATE 1205 → 下单 500，热门商品的成交能力与上游延迟成反比。
     *
     * 事务内仍然保留 lockForUpdate() + StockReservation::reserve()，
     * 保证「预扣库存 + 建单」原子；两者之间只隔毫秒级。
     */
    private function inspectStockBeforeCheckout(int $productId, int $quantity): void
    {
        $product = Product::query()->with('supplier')->find($productId);

        if (! $product instanceof Product) {
            throw new BusinessException('产品不存在或已下架');
        }

        throw_if($product->status !== 1, new BusinessException('产品已下架'));

        $this->productCatalogService->assertProductCanBeProvisioned($product, $quantity);
    }

    /**
     * 商品级附加要求：只有配了 purchase_requires 的商品才成立，与账户级策略是叠加关系（两者都要满足）。
     * 账户级要求（实名 / 手机号 / 邮箱是否强制）见 App\Services\Auth\AccountPolicyService，
     * 由下单入口统一断言，这里不要重复实现。
     */
    /**
     * 试用资格校验（对齐魔方 CartController 的 ontrial 校验 + judgeOntrialNum）。
     *
     * 条件来自 `trial_conditions`（email/phone/wechat/realname 子集），
     * 台数上限来自 `trial_max_per_user`（0=不允许试用，-1=不限），
     * `trial_num_rule=1` 时只统计已开通状态的服务。
     * 提示文案与魔方一致：「试用需要实名认证,手机验证」。
     */
    private function assertTrialQualification(Product $product, User $user, int $quantity): void
    {
        throw_unless($product->hasTrial(), new BusinessException('该商品未开放试用'));

        $maxPerUser = $product->trialMaxPerUser();
        if ($maxPerUser >= 0) {
            $query = Service::query()
                ->where('user_id', (int) $user->id)
                ->where('product_id', (int) $product->id)
                ->where('billing_cycle', BillingCycle::ON_TRIAL)
                ->when($product->trialCountsActiveOnly(), fn ($builder) => $builder->where('status', ServiceStatus::ACTIVE));

            // 未付的试用账单同样占名额：只统计已建服务的话，用户可以连下多张待付
            // 试用单（每张都不超过上限），全部支付后拿到多台试用机。
            // 支付窗口过期取消后会自然释放名额，所以只算未付/逾期两类。
            $held = (int) $query->count()
                + $this->countPendingTrialInvoices((int) $user->id, (int) $product->id)
                + max($quantity, 1);

            throw_if(
                $held > $maxPerUser,
                new BusinessException($maxPerUser <= 0
                    ? '该商品不允许试用'
                    : sprintf('该商品每人最多试用 %d 台', $maxPerUser))
            );
        }

        $missing = [];
        foreach ($product->trialConditions() as $condition) {
            $satisfied = match ($condition) {
                'realname' => $user->hasCompletedVerification(),
                'email' => trim((string) ($user->email ?? '')) !== '',
                'phone' => trim((string) ($user->phone ?? '')) !== '',
                'wechat' => $this->hasWechatBinding((int) $user->id),
                default => true,
            };

            if (! $satisfied) {
                $missing[] = match ($condition) {
                    'realname' => '实名认证',
                    'email' => '邮箱验证',
                    'phone' => '手机验证',
                    'wechat' => '微信绑定',
                    default => (string) $condition,
                };
            }
        }

        throw_if(
            $missing !== [],
            new BusinessException('试用需要'.implode('、', $missing), 40301)
        );
    }

    /**
     * 该用户在该商品上尚未支付的试用账单数量（同样占试用名额）。
     */
    private function countPendingTrialInvoices(int $userId, int $productId): int
    {
        return Invoice::query()
            ->where('user_id', $userId)
            ->where('product_id', $productId)
            ->where('billing_cycle', BillingCycle::ON_TRIAL)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
            ->count();
    }

    /**
     * 微信绑定判定：第三方登录绑定里存在微信渠道即视为已绑定。
     * 没有微信绑定概念的站点自然判否——与魔方 empty(wechat_id) 同语义。
     */
    private function hasWechatBinding(int $userId): bool
    {
        return UserSocialBinding::query()
            ->where('user_id', $userId)
            ->where(fn ($builder) => $builder
                ->where('provider', 'like', '%wechat%')
                ->orWhere('channel', 'like', '%wechat%'))
            ->exists();
    }

    private function assertPurchaseRequires(Product $product, int $userId): void
    {
        $requires = (array) ($product->purchase_requires ?? []);

        $user = User::find($userId);
        if (! $user) {
            return;
        }

        if (! empty($requires['require_verification'])) {
            throw_if(
                ! $user->hasCompletedVerification(),
                new BusinessException('该商品需要实名认证后才能购买，请先完成实名认证', 40301)
            );
        }

        if (! empty($requires['require_phone'])) {
            throw_if(
                empty(trim((string) ($user->phone ?? ''))),
                new BusinessException('该商品需要绑定手机号后才能购买，请先添加手机号', 40302)
            );
        }

        // 单账户持有上限（对齐魔方 clientscount）：按计数规则统计已持有台数。
        // 'active'（默认）= 开通中/已开通/已暂停/已到期都占名额，已取消不占；
        // 'any' = 任意状态都算（魔方的「按任意状态计数」口径）。
        $maxPerUser = (int) ($requires['max_per_user'] ?? 0);
        if ($maxPerUser > 0) {
            $countAnyStatus = (($requires['max_per_user_rule'] ?? 'active') === 'any');

            $query = Service::query()
                ->where('user_id', $userId)
                ->where('product_id', $product->id);

            if ($countAnyStatus) {
                $owned = $query->count();
            } else {
                $owned = $query->whereIn('status', [
                    ServiceStatus::PENDING,
                    ServiceStatus::ACTIVE,
                    ServiceStatus::SUSPENDED,
                    ServiceStatus::EXPIRED,
                ])->count();
            }

            throw_if(
                $owned >= $maxPerUser,
                new BusinessException(
                    "该商品每个账户最多可持有 {$maxPerUser} 台，你当前已持有 {$owned} 台",
                    40303
                )
            );
        }
    }

    private function freshCheckoutInvoice(int $invoiceId): ?Invoice
    {
        return Invoice::query()
            ->with(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service'])
            ->where('status', '!=', InvoiceStatus::CANCELLED)
            ->find($invoiceId);
    }

    /**
     * 指纹去重只复用「仍可支付」的账单：未付/逾期且支付窗口未过期。
     * 已支付、已退款、已取消的账单代表一次已经完成的交易，复用会把旧账单当作新下单结果
     * 返回，用户会以为自己又买了一台，实际没有新服务。
     */
    private function isReusableByFingerprint(Invoice $invoice): bool
    {
        if (! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)) {
            return false;
        }

        return ! $this->checkoutSecurityService->isPaymentSessionExpired($invoice);
    }

    private function isIdempotencyKeyConflict(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        if (str_contains($message, 'invoices_user_idempotency_key_unique')) {
            return true;
        }

        // SQLite 等驱动只给列名：UNIQUE constraint failed: invoices.user_id, invoices.idempotency_key
        return str_contains($message, 'invoices')
            && str_contains($message, 'idempotency_key')
            && str_contains(strtolower($message), 'unique');
    }

    private function reuseInvoiceOnIdempotencyKeyConflict(int $userId, string $idempotencyKey): Invoice
    {
        $conflictInvoiceId = (int) (Invoice::query()
            ->where('user_id', $userId)
            ->where('idempotency_key', $idempotencyKey)
            ->value('id') ?? 0);

        $conflictInvoice = $conflictInvoiceId > 0 ? $this->freshCheckoutInvoice($conflictInvoiceId) : null;
        if ($conflictInvoice instanceof Invoice) {
            $this->safeLog('warning', '[购买链路] 幂等键冲突后复用既有账单', [
                'user_id' => $userId,
                'invoice_id' => (int) $conflictInvoice->id,
                'idempotency_key_hash' => substr(hash('sha256', $idempotencyKey), 0, 16),
            ]);

            return $conflictInvoice;
        }

        // 同键账单已作废（或查不到）：不能继续用这个键建单，给用户明确的重下单指引。
        throw new BusinessException('该次下单已作废，请重新下单');
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private function resolveProductDisplayNameResolver(): ProductDisplayNameResolver
    {
        return $this->productDisplayNameResolver ??= new ProductDisplayNameResolver;
    }

    private function withProductDisplaySnapshot(Product $product, array $configSnapshot, string $productDisplayName): array
    {
        return array_merge(
            $configSnapshot,
            (new ProductFullPathResolver($this->resolveProductDisplayNameResolver()))
                ->snapshotForProduct($product, $productDisplayName, $configSnapshot)
        );
    }

    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            Log::log($level, $message, $context);
        } catch (\Throwable) {
        }
    }
}
