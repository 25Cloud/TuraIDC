<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\User;
use App\Services\Finance\AgentDiscountService;
use App\Services\Finance\CheckoutService;
use App\Services\Site\SiteProductQuoteService;
use App\Support\Money;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 开放接口商品目录/选购/参考价/批量报价的只读编排。
 *
 * 可见性与正式报价共用 SiteProductQuoteService 的查询边界；定价、折扣、
 * 周期初装费和报价凭证全部复用既有 CheckoutService/SiteProductQuoteService，
 * 这里只做批量边界、逐件隔离与公开字段投影，不复制一套计价规则。
 */
final class OpenCatalogService
{
    /** 与参考价契约一致的本地显式标价周期（不含试用/免费）。 */
    private const REFERENCE_CYCLES = [
        BillingCycle::MONTHLY,
        BillingCycle::QUARTERLY,
        BillingCycle::SEMIANNUALLY,
        BillingCycle::ANNUALLY,
        BillingCycle::BIENNIALLY,
        BillingCycle::TRIENNIALLY,
        BillingCycle::ONE_TIME,
    ];

    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly SiteProductQuoteService $quotes,
        private readonly QuoteDiagnosis $diagnosis,
        private readonly AgentDiscountService $discounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function purchaseOptions(int $productId): array
    {
        $product = $this->quotes->findVisibleSaleProduct($productId);
        if (! $product instanceof Product) {
            throw new BusinessException('商品不存在或已下架', 40400, 404);
        }

        return $this->checkout->purchaseOptions($product);
    }

    /**
     * @return array{list: list<array<string, mixed>>}
     */
    public function batchPurchaseOptions(string $ids): array
    {
        return $this->catalogItems(
            $ids,
            fn (Product $product): array => $this->checkout->purchaseOptions($product)
        );
    }

    /**
     * @return array{list: list<array<string, mixed>>}
     */
    public function referencePrices(User $user, string $ids): array
    {
        return $this->catalogItems($ids, function (Product $product) use ($user): array {
            $prices = [];
            $pricing = (array) $product->pricing;
            foreach (self::REFERENCE_CYCLES as $cycle) {
                $base = $pricing[$cycle] ?? null;
                if (! is_numeric($base) || (float) $base <= 0) {
                    continue;
                }

                // 与 main 结算同口径：参考价按周期计入初装费，再应用代理/客户组折扣。
                $amount = Money::add((float) $base, $product->getSetupFeeByBillingCycle($cycle));
                $discounted = (float) ($this->discounts->apply($product, $user, $amount)['discounted_amount'] ?? 0);
                if ($discounted > 0) {
                    $prices[] = ['billing_cycle' => $cycle, 'amount' => Money::format($discounted)];
                }
            }

            return $prices === [] ? [] : ['prices' => $prices];
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     * @return array{list: list<array<string, mixed>>}
     */
    public function batchQuotes(User $user, array $data, array $context): array
    {
        $ids = $this->productIds((string) $data['product_ids']);
        $products = $this->quotes->findVisibleSaleProducts($ids);
        $configs = (array) ($data['config_by_product'] ?? []);
        $billingCycle = (string) $data['billing_cycle'];
        $list = [];

        foreach ($ids as $id) {
            $product = $products->get($id);
            if (! $product instanceof Product) {
                $list[] = ['product_id' => $id, 'available' => false];

                continue;
            }

            $config = $configs[$id] ?? [];
            $config = is_array($config) ? $config : [];
            try {
                $quote = $this->quotes->quoteForUser($product, [
                    'billing_cycle' => $billingCycle,
                    'config' => $config,
                ], $user, $context);
            } catch (BusinessException $exception) {
                // 不把上游/业务异常消息放进批量逐件结果；诊断只输出固定枚举与可见字段。
                $detail = $this->safeDiagnosis($product, $billingCycle, $config);
                $list[] = ['product_id' => $id, 'available' => false] + $detail;

                continue;
            } catch (Throwable $exception) {
                // 单件异常不能拖垮整批；只记异常类，避免把上游响应内容写进日志或响应。
                Log::warning('[open-api] 批量报价单件失败', [
                    'product_id' => $id,
                    'exception' => $exception::class,
                ]);
                $list[] = [
                    'product_id' => $id,
                    'available' => false,
                    'reason' => 'unavailable',
                ] + QuoteDiagnosis::linksFor($id);

                continue;
            }

            $list[] = [
                'product_id' => $id,
                'available' => true,
                'subtotal_amount' => (string) ($quote['subtotal_amount'] ?? $quote['total_amount'] ?? '0.00'),
                'discount_amount' => (string) ($quote['discount_amount'] ?? '0.00'),
                'total_amount' => (string) ($quote['total_amount'] ?? '0.00'),
                'quote_token' => (string) ($quote['quote_token'] ?? ''),
            ];
        }

        return ['list' => $list];
    }

    /**
     * @param  callable(Product): array<string, mixed>  $present
     * @return array{list: list<array<string, mixed>>}
     */
    private function catalogItems(string $ids, callable $present): array
    {
        $requested = $this->productIds($ids);
        $products = $this->quotes->findVisibleSaleProducts($requested);
        $list = [];

        foreach ($requested as $id) {
            $product = $products->get($id);
            if (! $product instanceof Product) {
                $list[] = ['product_id' => $id, 'available' => false];

                continue;
            }

            try {
                $data = $present($product);
            } catch (BusinessException) {
                $data = [];
            }

            if ($data === []) {
                $list[] = ['product_id' => $id, 'available' => false];

                continue;
            }

            // payload 自带 product_id；放左侧，避免覆盖 available 标记。
            $list[] = ['product_id' => $id, 'available' => true] + $data;
        }

        return ['list' => $list];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function safeDiagnosis(Product $product, string $billingCycle, array $config): array
    {
        try {
            return $this->diagnosis->explain($product, $billingCycle, $config);
        } catch (Throwable $exception) {
            Log::warning('[open-api] 报价诊断失败', [
                'product_id' => (int) $product->id,
                'exception' => $exception::class,
            ]);

            return ['reason' => 'unavailable'] + QuoteDiagnosis::linksFor((int) $product->id);
        }
    }

    /**
     * @return list<int>
     */
    private function productIds(string $ids): array
    {
        $result = [];
        foreach (explode(',', $ids) as $raw) {
            $id = (int) trim($raw);
            if ($id > 0 && ! in_array($id, $result, true)) {
                $result[] = $id;
            }
        }

        return $result;
    }
}
