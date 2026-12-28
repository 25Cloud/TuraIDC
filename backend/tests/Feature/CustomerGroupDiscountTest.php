<?php

declare(strict_types=1);
// Portions Copyright © 2026 Hitmux LLC.

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\AgentGroup;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupDiscount;
use App\Models\Product;
use App\Models\ProductDiscountGroup;
use App\Models\User;
use App\Services\Finance\AdminAgentDiscountService;
use App\Services\Finance\AgentDiscountService;
use App\Services\Site\SiteProductQuoteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 客户组折扣（普惠层）回归测试。
 *
 * 客户组解决的是：折扣体系此前只认代理组，普通用户（无代理组）与未登录访客
 * 在任何地方都看不到折扣价。现在给这两类人群一个可配置的客户组层——
 * 一个标记 is_default 的默认客户组兜底覆盖「未指派用户 + 访客」，
 * 管理员也可以把特定用户指派到别的客户组。
 *
 * 优先级口径（必须锁死）：代理组有效折扣永远优先，代理用户不拿客户折扣；
 * 客户矩阵折扣率受商品折扣组 min_discount_rate 下限约束。
 */
class CustomerGroupDiscountTest extends TestCase
{
    use DatabaseTransactions;

    private AgentDiscountService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // 迁移已预置默认组。每个用例在事务中独立指定默认组，结束后恢复原有配置。
        CustomerGroup::query()->where('is_default', true)->update(['is_default' => false]);
        $this->service = new AgentDiscountService;
    }

    #[Test]
    public function visitor_resolves_default_customer_group_matrix_discount(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $customerGroup = $this->createCustomerGroup($suffix, isDefault: true);
        $productGroup = $this->createProductDiscountGroup($suffix);
        $this->createCustomerMatrixEntry((int) $customerGroup->id, (int) $productGroup->id, 88.00);
        $product = $this->createProduct($suffix, (int) $productGroup->id);

        // 未登录访客（$user = null）必须能解析出折扣——这是「访客也能看到折扣价」的底层前提
        $pricing = $this->service->apply($product, null, 100.0);

        $this->assertSame(88.0, (float) $pricing['discount_rate']);
        $this->assertSame(88.0, (float) $pricing['discounted_amount']);
        $this->assertSame('customer', $pricing['discount_kind']);
        $this->assertSame('customer_matrix', $pricing['discount_source']);
        $this->assertSame((int) $customerGroup->id, (int) $pricing['customer_group_id']);
        $this->assertSame((string) $customerGroup->name, (string) $pricing['customer_group_name']);
    }

    #[Test]
    public function unassigned_user_falls_back_to_default_customer_group_rate(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->createCustomerGroup($suffix, isDefault: true, defaultRate: '90.00');
        $product = $this->createProduct($suffix, null);
        $user = $this->createUser($suffix);

        // 未指派客户组的普通用户 → 默认客户组的全局兜底折扣率
        $pricing = $this->service->apply($product, $user, 100.0);

        $this->assertSame(90.0, (float) $pricing['discount_rate']);
        $this->assertSame('customer', $pricing['discount_kind']);
        $this->assertSame('customer_default', $pricing['discount_source']);
    }

    #[Test]
    public function assigned_customer_group_takes_priority_over_default_group(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $defaultGroup = $this->createCustomerGroup($suffix, isDefault: true, defaultRate: '90.00');
        $vipGroup = $this->createCustomerGroup($suffix.'vip', isDefault: false, defaultRate: '75.00');
        $product = $this->createProduct($suffix, null);
        $user = $this->createUser($suffix, (int) $vipGroup->id);

        $pricing = $this->service->apply($product, $user, 100.0);

        $this->assertSame(75.0, (float) $pricing['discount_rate']);
        $this->assertSame('customer', $pricing['discount_kind']);
        $this->assertSame((int) $vipGroup->id, (int) $pricing['customer_group_id']);
        $this->assertNotSame((int) $defaultGroup->id, (int) $pricing['customer_group_id']);
    }

    #[Test]
    public function agent_discount_takes_priority_and_agent_users_never_get_customer_discount(): void
    {
        $suffix = bin2hex(random_bytes(4));
        // 客户层给 70 折，代理层只给 95 折：代理用户必须拿 95，而不是更深的那层
        $this->createCustomerGroup($suffix, isDefault: true, defaultRate: '70.00');
        $agentGroup = AgentGroup::query()->create([
            'name' => '代理组 '.$suffix,
            'code' => 'ag-pri-'.$suffix,
            'status' => 1,
            'default_discount_rate' => '95.00',
            'sort_order' => 0,
            'remark' => '',
        ]);
        $product = $this->createProduct($suffix, null);
        $user = $this->createUser($suffix, agentGroupId: (int) $agentGroup->id);

        $pricing = $this->service->apply($product, $user, 100.0);

        $this->assertSame(95.0, (float) $pricing['discount_rate']);
        $this->assertSame('agent', $pricing['discount_kind']);
        $this->assertSame((int) $agentGroup->id, (int) $pricing['agent_group_id']);
        $this->assertNull($pricing['customer_group_id']);
    }

    #[Test]
    public function agent_group_without_any_discount_stays_agent_semantics_not_customer(): void
    {
        $suffix = bin2hex(random_bytes(4));
        // 代理组存在但没有配置任何折扣（无矩阵、无默认率）：
        // 必须保持「无折扣」，不能悄悄落到客户层拿普惠折扣
        $this->createCustomerGroup($suffix, isDefault: true, defaultRate: '70.00');
        $agentGroup = AgentGroup::query()->create([
            'name' => '空代理组 '.$suffix,
            'code' => 'ag-empty-'.$suffix,
            'status' => 1,
            'default_discount_rate' => null,
            'sort_order' => 0,
            'remark' => '',
        ]);
        $product = $this->createProduct($suffix, null);
        $user = $this->createUser($suffix, agentGroupId: (int) $agentGroup->id);

        $pricing = $this->service->apply($product, $user, 100.0);

        $this->assertSame(100.0, (float) $pricing['discount_rate']);
        $this->assertNull($pricing['discount_kind']);
        $this->assertNull($pricing['discount_source']);
    }

    #[Test]
    public function disabled_customer_group_falls_back_to_default_group(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $defaultGroup = $this->createCustomerGroup($suffix, isDefault: true, defaultRate: '90.00');
        $disabledGroup = $this->createCustomerGroup($suffix.'off', isDefault: false, defaultRate: '60.00', status: 0);
        $product = $this->createProduct($suffix, null);
        $user = $this->createUser($suffix, (int) $disabledGroup->id);

        // 与代理层「停用即无折扣」不同：客户组停用视为回到默认组，
        // 管理员下线某个客户组时组内用户不该突然失去所有折扣
        $pricing = $this->service->apply($product, $user, 100.0);

        $this->assertSame(90.0, (float) $pricing['discount_rate']);
        $this->assertSame((int) $defaultGroup->id, (int) $pricing['customer_group_id']);
    }

    #[Test]
    public function without_default_customer_group_behaviour_is_unchanged(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $group = $this->createCustomerGroup($suffix, isDefault: false, defaultRate: '85.00');
        $product = $this->createProduct($suffix, null);
        $user = $this->createUser($suffix);

        // 没有默认客户组、用户也未指派 → 无折扣，与客户组功能上线前完全一致
        $pricing = $this->service->apply($product, $user, 100.0);

        $this->assertSame(100.0, (float) $pricing['discount_rate']);
        $this->assertNull($pricing['discount_source']);
        $this->assertNull($pricing['customer_group_id']);
    }

    #[Test]
    public function customer_matrix_rate_below_product_group_floor_is_rejected(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $customerGroup = $this->createCustomerGroup($suffix, isDefault: true);
        $productGroup = $this->createProductDiscountGroup($suffix, minRate: '80.00');

        // 客户折扣率同样受商品折扣组最低折扣率约束：低于下限必须拒绝
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('折扣率不能低于商品折扣组最低折扣率');

        // 直接调服务层内部同一条校验路径：管理端保存矩阵时走 AdminAgentDiscountService，
        // 解析时走 AgentDiscountService::assertDiscountRate，两处共用同一口径
        (new AdminAgentDiscountService)->saveCustomerMatrix([[
            'customer_group_id' => (int) $customerGroup->id,
            'product_discount_group_id' => (int) $productGroup->id,
            'discount_rate' => 75.00,
        ]]);
    }

    #[Test]
    public function setting_new_default_group_clears_the_previous_default(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $first = $this->createCustomerGroup($suffix, isDefault: true);
        $second = $this->createCustomerGroup($suffix.'2', isDefault: false);

        (new AdminAgentDiscountService)->saveCustomerGroup(null, [
            'name' => (string) $second->name,
            'code' => (string) $second->code.'-d',
            'status' => 1,
            'is_default' => true,
            'default_discount_rate' => '90.00',
            'sort_order' => 0,
            'remark' => '',
        ]);

        // is_default 是单选：新组设默认后，旧组必须被清掉
        $this->assertFalse((bool) $first->fresh()->is_default);
        $this->assertTrue((bool) CustomerGroup::query()->where('code', (string) $second->code.'-d')->value('is_default'));
    }

    #[Test]
    public function visitor_quote_applies_default_customer_group_discount(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->createCustomerGroup($suffix, isDefault: true, defaultRate: '88.00');
        $product = $this->createProduct($suffix, null);

        // 访客询价（无登录态，直接走 quote() 分支）：商品卡展示的就是客户折扣价，
        // 询价数字必须与卡片一致，否则是虚假标价
        $payload = app(SiteProductQuoteService::class)
            ->quote($product, ['billing_cycle' => 'monthly', 'quantity' => 1]);

        $this->assertSame('88.00', (string) $payload['agent_discount_rate']);
        $this->assertSame('customer', (string) $payload['discount_kind']);
        $this->assertSame('88.00', (string) $payload['agent_amount']);
        $this->assertSame('88.00', (string) $payload['subtotal_amount']);
        $this->assertSame('100.00', (string) $payload['original_total_amount']);
    }

    #[Test]
    public function customer_default_discount_preserves_cost_rate_and_clamps_floor(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $customerGroup = $this->createCustomerGroup($suffix, isDefault: true, defaultRate: '60.00');
        $productGroup = ProductDiscountGroup::query()->create([
            'name' => '商品成本地板组 '.$suffix,
            'code' => 'dg-floor-'.$suffix,
            'min_discount_rate' => '75.00',
            'cost_rate' => '80.00',
            'status' => 1,
            'sort_order' => 0,
        ]);
        $product = $this->createProduct($suffix, (int) $productGroup->id);
        $user = $this->createUser($suffix, (int) $customerGroup->id);

        $pricing = $this->service->apply($product, $user, 100.0);

        $this->assertSame('customer', $pricing['discount_kind']);
        $this->assertSame('customer_default', $pricing['discount_source']);
        $this->assertSame((int) $productGroup->id, (int) $pricing['product_discount_group_id']);
        $this->assertSame(80.0, (float) $pricing['cost_rate']);
        $this->assertSame(80.0, (float) $pricing['cost_amount']);
        $this->assertSame(80.0, (float) $pricing['discount_rate']);
        $this->assertSame(80.0, (float) $pricing['discounted_amount']);
    }

    #[Test]
    public function customer_negative_default_discount_is_rejected_even_with_active_product_group(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $customerGroup = $this->createCustomerGroup($suffix, isDefault: true, defaultRate: '-5.00');
        $productGroup = ProductDiscountGroup::query()->create([
            'name' => '商品成本地板组 '.$suffix,
            'code' => 'dg-neg-'.$suffix,
            'min_discount_rate' => '75.00',
            'cost_rate' => '80.00',
            'status' => 1,
            'sort_order' => 0,
        ]);
        $product = $this->createProduct($suffix, (int) $productGroup->id);
        $user = $this->createUser($suffix, (int) $customerGroup->id);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('折扣率必须在 0 到 100 之间');

        $this->service->apply($product, $user, 100.0);
    }

    private function createCustomerGroup(
        string $suffix,
        bool $isDefault,
        ?string $defaultRate = null,
        int $status = 1,
    ): CustomerGroup {
        return CustomerGroup::query()->create([
            'name' => '客户组 '.$suffix,
            'code' => 'cg-'.$suffix,
            'status' => $status,
            'default_discount_rate' => $defaultRate,
            'is_default' => $isDefault,
            'sort_order' => 0,
            'remark' => '',
        ]);
    }

    private function createProductDiscountGroup(string $suffix, string $minRate = '50.00'): ProductDiscountGroup
    {
        return ProductDiscountGroup::query()->create([
            'name' => '商品折扣组 '.$suffix,
            'code' => 'dg-cg-'.$suffix,
            'min_discount_rate' => $minRate,
            'cost_rate' => '0.00',
            'status' => 1,
            'sort_order' => 0,
        ]);
    }

    private function createCustomerMatrixEntry(int $customerGroupId, int $productGroupId, float $rate): void
    {
        CustomerGroupDiscount::query()->create([
            'customer_group_id' => $customerGroupId,
            'product_discount_group_id' => $productGroupId,
            'discount_rate' => $rate,
        ]);
    }

    private function createProduct(string $suffix, ?int $discountGroupId): Product
    {
        $product = Product::query()->create([
            'name' => '客户折扣商品 '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '100.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        if ($discountGroupId !== null) {
            DB::connection()->table('products')->updateOrInsert(
                ['id' => (int) $product->id],
                ['product_discount_group_id' => $discountGroupId],
            );
        }

        return $product->refresh();
    }

    private function createUser(string $suffix, ?int $customerGroupId = null, ?int $agentGroupId = null): User
    {
        $user = User::query()->create([
            'email' => 'customer-group-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Customer Group Test',
        ]);

        DB::connection()->table('users')->updateOrInsert(
            ['id' => (int) $user->id],
            array_filter([
                'customer_group_id' => $customerGroupId,
                'agent_group_id' => $agentGroupId,
            ], static fn (?int $value): bool => $value !== null),
        );

        return $user->refresh();
    }
}
