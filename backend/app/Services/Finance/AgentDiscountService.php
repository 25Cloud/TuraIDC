<?php

declare(strict_types=1);
// Portions Copyright © 2026 Hitmux LLC.

namespace App\Services\Finance;

use App\Exceptions\BusinessException;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductDiscountGroup;
use App\Models\User;
use App\Support\DatabaseSchema;
use App\Support\Money;
use Illuminate\Support\Collection;
use Throwable;

/**
 * 用户层级折扣解析：代理组（特权层）优先，未命中时回退客户组（普惠层）。
 *
 * 服务名保留 AgentDiscountService 是历史原因——它是全部四处动钱调用点
 * （结算、续费、询价、站点展示）的唯一入口，改名的代价远大于收益。
 * 「客户组」是普惠层：没有代理组的用户、乃至未登录访客，
 * 按被指派的客户组（未指派则按默认客户组）解析折扣。
 *
 * 两层互斥不叠加：代理用户永远走代理折扣，不拿客户折扣。
 */
class AgentDiscountService
{
    /**
     * 请求内的代理组与折扣矩阵缓存（按用户 ID）。
     *
     * 目录页一次请求会渲染 200 张商品卡（4 页 × 50），每张卡都调一次
     * resolveForProduct()。原来每次都重新查 agentGroup() 与 discounts()，
     * 单请求因此产生约 400 条 SQL（2 条/卡），是站点目录接口最大的查询来源。
     * 这些数据在同一请求内不会变，缓存起来把 400 条压到 2 条。
     *
     * @var array<int, array{group: mixed, discounts: mixed}>
     */
    private array $agentDiscountCache = [];

    /**
     * 客户组缓存（按用户 ID；0 表示未登录访客，统一走默认客户组）。
     *
     * @var array<int, mixed>
     */
    private array $customerGroupCache = [];

    /** 默认客户组（未指派用户与访客共用），单请求内只查一次 */
    private mixed $defaultCustomerGroupCache;

    /** 是否已查询过默认客户组（区分「没查过」与「查了但不存在」） */
    private bool $defaultCustomerGroupLoaded = false;

    /**
     * 客户组矩阵缓存（按客户组 ID），与代理矩阵同构。
     *
     * @var array<int, mixed>
     */
    private array $customerDiscountsCache = [];

    /**
     * 商品折扣组缓存（按商品 ID），同样用于消除逐卡查询。
     *
     * @var array<int, mixed>
     */
    private array $productDiscountGroupCache = [];

    public function resolveForProduct(?User $user, Product $product): array
    {
        $result = $this->emptyPricing();
        $group = $this->resolveProductDiscountGroup($product);
        $agentGroup = $this->resolveAgentGroup($user);

        if ($agentGroup && (int) $agentGroup->status === 1) {
            $discount = null;
            if ($group instanceof ProductDiscountGroup && (int) $group->status === 1) {
                $discounts = $this->resolveAgentDiscounts($user, $agentGroup);
                $discount = $discounts->firstWhere('product_discount_group_id', $group->getKey());

                if ($discount) {
                    $rate = (float) $discount->discount_rate;
                    $this->assertDiscountRate($rate, (float) $group->min_discount_rate);

                    $result['discount_kind'] = 'agent';
                    $result['agent_group_id'] = (int) $agentGroup->getKey();
                    $result['agent_group_name'] = (string) $agentGroup->name;
                    $result['product_discount_group_id'] = (int) $group->getKey();
                    $result['discount_rate'] = Money::round($rate);
                    $result['cost_rate'] = Money::round($group->cost_rate);
                    $result['discount_source'] = 'matrix';

                    return $result;
                }
            }

            // 矩阵未覆盖（商品未挂折扣组、折扣组停用或矩阵无记录）时回退代理组全局默认折扣率：
            // 站点预期代理折扣全局生效，矩阵只承载「按商品组差异化」的例外配置。
            // 未配置默认折扣率（null）则保持仅矩阵生效的既有行为。
            $defaultRate = $agentGroup->default_discount_rate;
            if ($defaultRate === null) {
                // 代理组存在但没有任何可用折扣：保持代理语义（无折扣），
                // 不回退客户层——代理是特权层，代理用户不该悄悄拿普惠折扣。
                return $result;
            }

            $hasActiveProductGroup = $group instanceof ProductDiscountGroup && (int) $group->status === 1;
            $rate = (float) $defaultRate;
            $this->assertDiscountRate($rate);
            $minDiscountRate = $hasActiveProductGroup ? (float) $group->min_discount_rate : 0.0;
            $costRate = $hasActiveProductGroup ? Money::round($group->cost_rate) : 0.0;
            if ($hasActiveProductGroup) {
                $rate = max($rate, $minDiscountRate, $costRate);
            }
            $this->assertDiscountRate($rate, $minDiscountRate);

            $result['discount_kind'] = 'agent';
            $result['agent_group_id'] = (int) $agentGroup->getKey();
            $result['agent_group_name'] = (string) $agentGroup->name;
            $result['product_discount_group_id'] = $hasActiveProductGroup ? (int) $group->getKey() : null;
            $result['discount_rate'] = Money::round($rate);
            $result['cost_rate'] = $costRate;
            $result['discount_source'] = 'default';

            return $result;
        }

        // 没有代理组（或代理组停用）：回退客户组普惠层。
        // 未登录访客与未指派客户组的用户都由默认客户组兜底。
        return $this->resolveCustomerPricing($user, $group);
    }

    public function apply(Product $product, ?User $user, float $amount): array
    {
        $pricing = $this->resolveForProduct($user, $product);
        $group = $this->resolveProductDiscountGroup($product);
        if ($group instanceof ProductDiscountGroup && (int) $group->status === 1) {
            $pricing['cost_rate'] = Money::round($group->cost_rate);
        }
        $originalAmount = Money::round($amount);
        // 折扣率是百分比：除以 100 后再按原金额折算，除法阶段保留精度（如 87.50 -> 0.8750），
        // 仅在最终金额处统一四舍五入到分，避免把比率提前量化成整百分点导致多收/少收。
        $discountRate = (float) $pricing['discount_rate'] / 100;
        $costRate = (float) $pricing['cost_rate'] / 100;
        $discountedAmount = Money::round($originalAmount * $discountRate);
        $pricing['original_amount'] = $originalAmount;
        $pricing['discounted_amount'] = $discountedAmount;
        $pricing['discount_amount'] = Money::subtract($originalAmount, $discountedAmount);
        $pricing['cost_amount'] = Money::round($originalAmount * $costRate);

        $this->assertAboveCost($pricing);

        return $pricing;
    }

    public function assertAboveCost(array $pricing): void
    {
        if (Money::round($pricing['discounted_amount'] ?? 0) < Money::round($pricing['cost_amount'] ?? 0)) {
            throw new BusinessException('代理折后金额不能低于成本价');
        }
    }

    public function assertDiscountRate(float $discountRate, float $minDiscountRate = 0): void
    {
        if ($discountRate < 0 || $discountRate > 100) {
            throw new BusinessException('折扣率必须在 0 到 100 之间');
        }

        if ($discountRate < $minDiscountRate) {
            throw new BusinessException('折扣率不能低于商品折扣组最低折扣率');
        }
    }

    private function resolveProductDiscountGroup(Product $product): mixed
    {
        if ($product->relationLoaded('productDiscountGroup')) {
            return $product->productDiscountGroup;
        }

        // 按折扣组 ID 缓存而不是按商品 ID：折扣组是配置类小表，同一组会被大量商品共用，
        // 按商品缓存等于每个商品各查一次（50 张卡 50 条）。按组缓存后一组只查一次。
        $groupId = (int) ($product->product_discount_group_id ?? 0);
        if ($groupId <= 0) {
            return null;
        }

        if (! array_key_exists($groupId, $this->productDiscountGroupCache)) {
            $this->productDiscountGroupCache[$groupId] = $product->productDiscountGroup()->first();
        }

        return $this->productDiscountGroupCache[$groupId];
    }

    private function resolveAgentGroup(?User $user): mixed
    {
        if (! $user) {
            return null;
        }

        // 预先加载的关系优先且不要求模型已持久化：调用方显式 setRelation 的内存模型
        // （测试、以及把用户构造成快照的场景）也必须能算出折扣。
        if ($user->relationLoaded('agentGroup')) {
            return $user->agentGroup;
        }

        $userId = (int) $user->getKey();
        if ($userId <= 0) {
            return null;
        }

        if (! array_key_exists($userId, $this->agentDiscountCache)) {
            $this->agentDiscountCache[$userId] = [
                'group' => $user->agentGroup()->first(),
                'discounts' => null,
            ];
        }

        return $this->agentDiscountCache[$userId]['group'];
    }

    /**
     * @return Collection<int, mixed>
     */
    private function resolveAgentDiscounts(?User $user, mixed $agentGroup): Collection
    {
        $userId = $user && $user->getKey() ? (int) $user->getKey() : 0;

        if ($userId > 0
            && isset($this->agentDiscountCache[$userId])
            && $this->agentDiscountCache[$userId]['discounts'] !== null) {
            return $this->agentDiscountCache[$userId]['discounts'];
        }

        $discounts = $agentGroup->relationLoaded('discounts')
            ? $agentGroup->discounts
            : $agentGroup->discounts()->get();

        if ($userId > 0) {
            $this->agentDiscountCache[$userId]['discounts'] = $discounts;
        }

        return $discounts;
    }

    private function emptyPricing(): array
    {
        return [
            'discount_kind' => null,
            'agent_group_id' => null,
            'agent_group_name' => null,
            'customer_group_id' => null,
            'customer_group_name' => null,
            'product_discount_group_id' => null,
            'discount_rate' => 100.0,
            'discount_amount' => 0.0,
            'original_amount' => 0.0,
            'discounted_amount' => 0.0,
            'cost_rate' => 0.0,
            'cost_amount' => 0.0,
            'discount_source' => null,
        ];
    }

    /**
     * 客户组普惠层解析：矩阵优先，未命中回退组全局默认折扣率。
     *
     * 与代理层的口径差异只有一处：矩阵折扣率同样受商品折扣组
     * `min_discount_rate` 下限约束，`cost_rate` 成本地板在 apply() 里统一断言，
     * 客户折后同样不允许低于成本——展示给访客的价格不能是亏本价。
     *
     * @return array<string, mixed>
     */
    private function resolveCustomerPricing(?User $user, mixed $productGroup): array
    {
        $result = $this->emptyPricing();

        // 表不存在（安装前的极简 schema、某些单元测试的自建 schema）时静默降级为无折扣，
        // 绝不让一次目录渲染因为一张配置表缺失而 500。
        if (! $this->customerGroupTableReady()) {
            return $result;
        }

        $customerGroup = $this->resolveCustomerGroup($user);

        if (! $customerGroup || (int) $customerGroup->status !== 1) {
            return $result;
        }

        if ($productGroup instanceof ProductDiscountGroup && (int) $productGroup->status === 1) {
            $discounts = $this->resolveCustomerDiscounts($customerGroup);
            $discount = $discounts->firstWhere('product_discount_group_id', $productGroup->getKey());

            if ($discount) {
                $rate = (float) $discount->discount_rate;
                $this->assertDiscountRate($rate, (float) $productGroup->min_discount_rate);

                $result['discount_kind'] = 'customer';
                $result['customer_group_id'] = (int) $customerGroup->getKey();
                $result['customer_group_name'] = (string) $customerGroup->name;
                $result['product_discount_group_id'] = (int) $productGroup->getKey();
                $result['discount_rate'] = Money::round($rate);
                $result['cost_rate'] = Money::round($productGroup->cost_rate);
                $result['discount_source'] = 'customer_matrix';

                return $result;
            }
        }

        // 组内用户（与访客）购买未命中矩阵的商品时的全局兜底；null 表示只按矩阵生效
        $defaultRate = $customerGroup->default_discount_rate;
        if ($defaultRate === null) {
            return $result;
        }

        $hasActiveProductGroup = $productGroup instanceof ProductDiscountGroup && (int) $productGroup->status === 1;
        $rate = (float) $defaultRate;
        $this->assertDiscountRate($rate);
        $minDiscountRate = $hasActiveProductGroup ? (float) $productGroup->min_discount_rate : 0.0;
        $costRate = $hasActiveProductGroup ? Money::round($productGroup->cost_rate) : 0.0;
        if ($hasActiveProductGroup) {
            $rate = max($rate, $minDiscountRate, $costRate);
        }
        $this->assertDiscountRate($rate, $minDiscountRate);

        $result['discount_kind'] = 'customer';
        $result['customer_group_id'] = (int) $customerGroup->getKey();
        $result['customer_group_name'] = (string) $customerGroup->name;
        $result['product_discount_group_id'] = $hasActiveProductGroup ? (int) $productGroup->getKey() : null;
        $result['discount_rate'] = Money::round($rate);
        $result['cost_rate'] = $costRate;
        $result['discount_source'] = 'customer_default';

        return $result;
    }

    /**
     * 解析用户的客户组：指派且启用的组优先；未指派、组被停用或未登录访客
     * 都落到默认客户组（is_default=1 且启用）。
     *
     * 「停用视为回到默认组」与代理层（停用即无折扣）不同：客户组是普惠层，
     * 管理员下线某个客户组时期望组内用户回到默认折扣，而不是突然失去所有折扣。
     *
     * 未持久化的内存模型（无主键且未显式挂关系）视为无客户组，与代理层同口径——
     * 否则纯单元环境（无数据库连接）里也会把查询打出去。
     */
    private function resolveCustomerGroup(?User $user): mixed
    {
        if (! $user) {
            return $this->defaultCustomerGroup();
        }

        if ($user->relationLoaded('customerGroup')) {
            $group = $user->customerGroup;

            return $group && (int) $group->status === 1
                ? $group
                : $this->defaultCustomerGroup();
        }

        $userId = (int) $user->getKey();
        if ($userId <= 0) {
            return null;
        }

        if (! array_key_exists($userId, $this->customerGroupCache)) {
            $this->customerGroupCache[$userId] = $user->customerGroup()->first();
        }

        $group = $this->customerGroupCache[$userId];

        return $group && (int) $group->status === 1
            ? $group
            : $this->defaultCustomerGroup();
    }

    /**
     * 客户组表是否存在。
     *
     * 纯单元环境（PHPUnit\Framework\TestCase，无容器无连接）里探表会抛
     * BindingResolutionException，这里按「未安装该功能」处理——与没有客户组时
     * 的解析结果完全一致，不改变那些用例的语义。
     */
    private function customerGroupTableReady(): bool
    {
        try {
            return DatabaseSchema::hasTable('customer_groups');
        } catch (Throwable) {
            return false;
        }
    }

    private function defaultCustomerGroup(): mixed
    {
        if (! $this->defaultCustomerGroupLoaded) {
            $this->defaultCustomerGroupLoaded = true;
            $this->defaultCustomerGroupCache = CustomerGroup::query()
                ->where('is_default', true)
                ->where('status', 1)
                ->orderBy('id')
                ->first();
        }

        return $this->defaultCustomerGroupCache;
    }

    /**
     * @return Collection<int, mixed>
     */
    private function resolveCustomerDiscounts(mixed $customerGroup): Collection
    {
        $groupId = (int) $customerGroup->getKey();

        if (! array_key_exists($groupId, $this->customerDiscountsCache)) {
            $this->customerDiscountsCache[$groupId] = $customerGroup->relationLoaded('discounts')
                ? $customerGroup->discounts
                : $customerGroup->discounts()->get();
        }

        return $this->customerDiscountsCache[$groupId];
    }
}
