<?php

namespace App\Services\Site;

use App\Constants\ProductType;
use App\Models\Product;
use App\Models\User;
use App\Services\Finance\AgentDiscountService;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\ProviderResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class SiteProductQuoteService
{
    public function __construct(
        private CheckoutService $checkoutService,
        private CheckoutSecurityService $checkoutSecurityService,
        private CouponService $couponService,
        private ?AgentDiscountService $agentDiscountService = null,
        private ?ProviderResolver $providerResolver = null,
    ) {}

    public function resolveQuotePayload(int $productId, array $validated, array $requestContext = []): ?array
    {
        $product = $this->findSaleProductForQuote($productId);

        if (! $product) {
            return null;
        }

        $user = $requestContext['user'] ?? null;

        return $user instanceof User
            ? $this->quoteForUser($product, $validated, $user, $requestContext)
            : $this->quote($product, $validated, $requestContext);
    }

    public function quote(Product $product, array $validated, array $requestContext = []): array
    {
        $billingCycle = (string) $validated['billing_cycle'];
        $quantity = max((int) ($validated['quantity'] ?? 1), 1);
        $userId = (int) ($requestContext['user_id'] ?? 0);
        $normalizedConfig = $this->checkoutService->normalizeConfig($product, (array) ($validated['config'] ?? []));
        $quote = $this->checkoutService->quote($product, $billingCycle, $normalizedConfig, $quantity);

        // 访客询价也应用客户组折扣（未登录 → 默认客户组）：
        // 商品卡对访客展示的就是这个折扣价，询价数字必须与卡片一致，否则是虚假标价。
        // 没配默认客户组时 apply() 返回原价，行为与从前完全相同。
        $originalAmount = (float) ($quote['total_amount'] ?? 0);
        $pricing = ($this->agentDiscountService ?? new AgentDiscountService)->apply($product, null, $originalAmount);
        $subtotalAmount = (float) $pricing['discounted_amount'];

        $coupon = $userId > 0
            ? $this->couponService->previewOwnedCoupon(
                isset($validated['user_coupon_id']) ? (int) $validated['user_coupon_id'] : null,
                $userId,
                $product,
                $billingCycle,
                $subtotalAmount,
                'new'
            )
            : null;
        $availableCoupons = $userId > 0
            ? $this->couponService->availableCouponsForCheckout(
                $userId,
                $product,
                $billingCycle,
                $subtotalAmount,
                'new'
            )
            : [];

        $discountAmount = (float) ($coupon['discount_amount'] ?? 0);
        $quote['original_total_amount'] = number_format($originalAmount, 2, '.', '');
        $quote['discount_kind'] = (string) ($pricing['discount_kind'] ?? '');
        $quote['agent_discount_rate'] = number_format((float) $pricing['discount_rate'], 2, '.', '');
        $quote['agent_discount_amount'] = number_format((float) $pricing['discount_amount'], 2, '.', '');
        $quote['agent_amount'] = number_format($subtotalAmount, 2, '.', '');
        $quote['agent_group_id'] = $pricing['agent_group_id'];
        $quote['agent_group_name'] = $pricing['agent_group_name'];
        $quote['customer_group_id'] = $pricing['customer_group_id'] ?? null;
        $quote['customer_group_name'] = $pricing['customer_group_name'] ?? null;
        $quote['product_discount_group_id'] = $pricing['product_discount_group_id'];
        $quote['cost_rate'] = number_format((float) $pricing['cost_rate'], 2, '.', '');
        $quote['subtotal_amount'] = number_format($subtotalAmount, 2, '.', '');
        $quote['discount_amount'] = number_format($discountAmount, 2, '.', '');
        $quote['total_amount'] = number_format(max($subtotalAmount - $discountAmount, 0), 2, '.', '');
        $quote['coupon'] = $coupon;
        $quote['user_coupon_id'] = (int) ($coupon['user_coupon_id'] ?? 0);
        $quote['available_coupons'] = $availableCoupons;

        $securityPayload = $this->checkoutSecurityService->issueQuoteToken(
            (int) $product->id,
            $billingCycle,
            $normalizedConfig,
            $quote,
            [
                'user_id' => $userId,
                'request_id' => (string) ($requestContext['request_id'] ?? ''),
                'ip_address' => (string) ($requestContext['ip_address'] ?? ''),
                'upstream_purchase_fingerprint' => $this->managedFingerprint($product),
            ]
        );

        return array_merge($quote, $securityPayload);
    }

    public function quoteForUser(Product $product, array $validated, ?User $user = null, array $requestContext = []): array
    {
        $billingCycle = (string) $validated['billing_cycle'];
        $quantity = max((int) ($validated['quantity'] ?? 1), 1);
        $normalizedConfig = $this->checkoutService->normalizeConfig($product, (array) ($validated['config'] ?? []));
        $quote = $this->checkoutService->quote($product, $billingCycle, $normalizedConfig, $quantity);
        $originalAmount = (float) ($quote['total_amount'] ?? 0);
        $pricing = ($this->agentDiscountService ?? new AgentDiscountService)->apply($product, $user, $originalAmount);
        $agentAmount = (float) $pricing['discounted_amount'];
        $userId = (int) ($user?->id ?? ($requestContext['user_id'] ?? 0));
        $coupon = $userId > 0
            ? $this->couponService->previewOwnedCoupon(
                isset($validated['user_coupon_id']) ? (int) $validated['user_coupon_id'] : null,
                $userId,
                $product,
                $billingCycle,
                $agentAmount,
                'new'
            )
            : null;
        $discountAmount = (float) ($coupon['discount_amount'] ?? 0);
        $quote['original_total_amount'] = number_format($originalAmount, 2, '.', '');
        $quote['discount_kind'] = (string) ($pricing['discount_kind'] ?? '');
        $quote['agent_discount_rate'] = number_format((float) $pricing['discount_rate'], 2, '.', '');
        $quote['agent_discount_amount'] = number_format((float) $pricing['discount_amount'], 2, '.', '');
        $quote['agent_amount'] = number_format($agentAmount, 2, '.', '');
        $quote['cost_amount'] = number_format((float) $pricing['cost_amount'], 2, '.', '');
        $quote['agent_group_id'] = $pricing['agent_group_id'];
        $quote['agent_group_name'] = $pricing['agent_group_name'];
        $quote['customer_group_id'] = $pricing['customer_group_id'] ?? null;
        $quote['customer_group_name'] = $pricing['customer_group_name'] ?? null;
        $quote['product_discount_group_id'] = $pricing['product_discount_group_id'];
        $quote['cost_rate'] = number_format((float) $pricing['cost_rate'], 2, '.', '');
        $quote['subtotal_amount'] = number_format($agentAmount, 2, '.', '');
        $quote['discount_amount'] = number_format($discountAmount, 2, '.', '');
        $quote['total_amount'] = number_format(max($agentAmount - $discountAmount, 0), 2, '.', '');
        $quote['coupon'] = $coupon;
        $quote['user_coupon_id'] = (int) ($coupon['user_coupon_id'] ?? 0);

        $availableCoupons = $userId > 0
            ? $this->couponService->availableCouponsForCheckout($userId, $product, $billingCycle, $agentAmount, 'new')
            : [];
        $quote['available_coupons'] = $availableCoupons;

        return array_merge($quote, $this->checkoutSecurityService->issueQuoteToken(
            (int) $product->id,
            $billingCycle,
            $normalizedConfig,
            $quote,
            [
                'user_id' => $userId,
                'request_id' => (string) ($requestContext['request_id'] ?? ''),
                'ip_address' => (string) ($requestContext['ip_address'] ?? ''),
                'upstream_purchase_fingerprint' => $this->managedFingerprint($product),
            ]
        ));
    }

    private function managedFingerprint(Product $product): ?string
    {
        // 可选注入 ProviderResolver，便于不引导容器也能构造该服务的纯单元测试；
        // 应用内由容器自动注入。解析失败不影响普通商品报价（按非托管处理）。
        try {
            $resolver = $this->providerResolver ?? app(ProviderResolver::class);
            if (! $resolver->resolveForProduct($product)->supports(ProvidesManagedProductImport::class)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $this->checkoutService->managedUpstreamPurchaseFingerprint($product);
    }

    /**
     * 开放接口等只读场景复用官网报价的同一可见商品边界：
     * 上架 + 已挂分组 + 三层分组全部可见 + 商品类型未被后台隐藏。
     */
    public function findVisibleSaleProduct(int $productId): ?Product
    {
        $product = $this->saleProductQuery()->whereKey($productId)->first();

        return $product instanceof Product ? $product : null;
    }

    /**
     * 按商品编号批量读取可见在售商品，返回以整数 id 为键的集合。
     *
     * @param  array<int, int|string>  $productIds
     * @return EloquentCollection<int, Product>
     */
    public function findVisibleSaleProducts(array $productIds): EloquentCollection
    {
        $ids = array_values(array_filter(
            array_map('intval', $productIds),
            static fn (int $id): bool => $id > 0
        ));
        if ($ids === []) {
            return new EloquentCollection;
        }

        /** @var EloquentCollection<int, Product> $products */
        $products = $this->saleProductQuery()->whereKey($ids)->get();

        return $products->keyBy(static fn (Product $product): int => (int) $product->id);
    }

    private function saleProductQuery(): Builder
    {
        $visibleProductTypes = ProductType::visibleValues();

        if ($visibleProductTypes === []) {
            return Product::query()->whereRaw('1 = 0');
        }

        return Product::query()
            ->onSale()
            ->whereNotNull('product_group_id')
            ->withVisibleProductGroupPath($visibleProductTypes);
    }

    private function findSaleProductForQuote(int $productId): ?Product
    {
        return $this->saleProductQuery()
            ->select([
                'id',
                'product_group_id',
                'service_type_code',
                'product_type',
                'pricing',
                'setup_fee',
                'setup_fees',
                'config_options',
                'purchase_requires',
                'product_discount_group_id',
                // 试用与付款类型必须在列里：报价链路要读 trialPrice()/
                // trialCycleType()/hasTrial()，漏列会静默读到 0 ——
                // 正是「选中试用后合计显示 ¥0.00」的成因（生产实测 2630）。
                ...Product::optionalSelectColumns([
                    'pay_type',
                    'allow_qty',
                    'trial_enabled',
                    'trial_days',
                    'trial_price',
                    'trial_once_per_user',
                    'trial_cycle_type',
                    'trial_max_per_user',
                    'trial_num_rule',
                    'trial_conditions',
                ]),
            ])
            ->whereKey($productId)
            ->first();
    }
}
