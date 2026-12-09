<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Support\AdminPermissions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 后台代客下单。
 *
 * 这条链路刻意复用前台的「报价 → 报价令牌 → 带令牌建单」结构，因此这里重点锁三件事：
 *  1. 权限：只有 `order.manage` 能报价与建单，光有 `order.list` / `order.detail` 不行；
 *  2. 报价令牌与商品/计费周期/配置/用户必须一一对应，换任何一项都得被拒；
 *  3. 建单落库后账单挂在**被代下单的客户**名下，而不是操作的管理员。
 */
class V2AdminOrderCreateApiTest extends TestCase
{
    public function test_quote_and_store_require_order_manage_permission(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct();

        $payload = [
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config' => [],
        ];

        $this->postJson('/api/v2/admin/orders/quote', $payload)
            ->assertUnauthorized()
            ->assertJsonPath('code', 40100);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::ORDER_LIST, AdminPermissions::ORDER_DETAIL]));

        $this->postJson('/api/v2/admin/orders/quote', $payload)
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        $this->postJson('/api/v2/admin/orders', $payload + ['quote_token' => str_repeat('a', 40)])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);
    }

    public function test_quote_returns_token_bound_to_customer_and_product(): void
    {
        $user = $this->createUser();
        $otherUser = $this->createUser();
        $product = $this->createProduct();

        Sanctum::actingAs($this->createAdmin([AdminPermissions::ORDER_MANAGE]));

        $quote = $this->postJson('/api/v2/admin/orders/quote', [
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'config' => [],
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.product_id', (int) $product->id)
            ->assertJsonStructure(['data' => ['quote_token', 'quote_expires_at', 'total_amount', 'subtotal_amount']]);

        $token = (string) $quote->json('data.quote_token');
        $this->assertNotSame('', $token);

        // 令牌绑定客户：换一个客户来用同一张令牌必须被拒
        $this->postJson('/api/v2/admin/orders', [
            'user_id' => (int) $otherUser->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'config' => [],
            'quote_token' => $token,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 令牌绑定商品：换个商品同样不行
        $otherProduct = $this->createProduct();
        $this->postJson('/api/v2/admin/orders', [
            'user_id' => (int) $user->id,
            'product_id' => (int) $otherProduct->id,
            'billing_cycle' => 'monthly',
            'config' => [],
            'quote_token' => $token,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_store_creates_invoice_for_the_customer_not_the_operator(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct();

        Sanctum::actingAs($this->createAdmin([AdminPermissions::ORDER_MANAGE]));

        $quote = $this->postJson('/api/v2/admin/orders/quote', [
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'config' => [],
        ])->assertOk();

        $response = $this->postJson('/api/v2/admin/orders', [
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'config' => [],
            'quote_token' => (string) $quote->json('data.quote_token'),
            'remark' => '电话下单',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.settled', false)
            ->assertJsonPath('data.invoice.user.id', (int) $user->id)
            ->assertJsonPath('data.invoice.status', InvoiceStatus::UNPAID);

        $invoiceId = (int) $response->json('data.invoice.id');
        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame((int) $user->id, (int) $invoice->user_id);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status);

        // 订单备注由代客下单写入，方便客服追溯「这单是谁替客户下的」
        $order = Order::query()->findOrFail((int) $invoice->order_id);
        $this->assertSame('电话下单', (string) $order->remark);
    }

    public function test_store_with_settle_paid_marks_invoice_paid(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct();

        Sanctum::actingAs($this->createAdmin([AdminPermissions::ORDER_MANAGE]));

        $quote = $this->postJson('/api/v2/admin/orders/quote', [
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'config' => [],
        ])->assertOk();

        $response = $this->postJson('/api/v2/admin/orders', [
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'config' => [],
            'quote_token' => (string) $quote->json('data.quote_token'),
            'settle' => 'paid',
            'remark' => '线下已收款',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.settled', true)
            ->assertJsonPath('data.invoice.status', InvoiceStatus::PAID);

        $invoice = Invoice::query()->findOrFail((int) $response->json('data.invoice.id'));
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->status);
        $this->assertNotNull($invoice->paid_at);
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create([
            'email' => 'admin-order-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Admin Order '.$suffix,
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ]);
    }

    private function createProduct(): Product
    {
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $group = $this->createProductGroup($suffix);

        return Product::query()->create([
            'product_group_id' => (int) $group->id,
            'custom_display_name' => 'Admin Order Product '.$suffix,
            'product_type' => 'vps',
            'service_type_code' => 'vps',
            'pricing' => ['monthly' => '100.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'sort_order' => 1,
            'auto_setup' => 0,
        ]);
    }

    /**
     * 报价只认「可售」商品：必须挂在一级/二级/三级全可见的分组链路上，
     * 且一级分组的 code 属于可见产品类型（默认含 vps）。
     */
    private function createProductGroup(string $suffix): ThirdProductGroup
    {
        $first = FirstProductGroup::query()->firstOrCreate(
            ['code' => 'vps'],
            [
                'name' => '云服务器',
                'slug' => 'vps',
                'sort_order' => 0,
                'is_visible' => 1,
                'is_system' => 0,
                'legacy_product_type' => 'vps',
            ]
        );

        $second = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $first->id,
            'name' => 'Admin Order '.$suffix,
            'slug' => 'admin-order-'.$suffix,
            'sort_order' => 0,
            'is_visible' => 1,
        ]);

        return ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $second->id,
            'name' => 'Admin Order Leaf '.$suffix,
            'slug' => 'admin-order-leaf-'.$suffix,
            'sort_order' => 0,
            'is_visible' => 1,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'admin-order-'.$suffix,
            'label' => 'Admin Order',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'admin-order-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Admin Order',
            'email' => 'admin-order-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }
}
