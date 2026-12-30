<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\CouponStatus;
use App\Constants\UserCouponStatus;
use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\AgentGroup;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\Finance\CouponService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CouponAgentEligibilityConsistencyTest extends TestCase
{
    use DatabaseTransactions;

    public function test_agent_eligibility_is_consistent_across_claim_lists_summaries_and_checkout(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $group = $this->createAgentGroup($suffix);
        $agent = $this->createUser('agent', $suffix, (int) $group->id);
        $customer = $this->createUser('customer', $suffix);
        $product = new Product;

        $restricted = $this->createCoupon("restricted-{$suffix}", [
            'allow_agent' => false,
            'discount_scope' => 'recurring',
            'total_usage_limit' => 1,
        ]);
        $allowed = $this->createCoupon("allowed-{$suffix}", [
            'allow_agent' => true,
            'discount_scope' => 'recurring',
        ]);

        $service = app(CouponService::class);
        $filters = ['keyword' => $suffix, 'status' => 'available'];

        $agentPublicPage = $service->paginatePublicForUser($agent, $filters);
        $this->assertSame(1, $agentPublicPage['total']);
        $this->assertSame([(int) $allowed->id], array_column($agentPublicPage['list'], 'id'));
        $this->assertSame(
            ['total' => 1, 'available' => 1, 'used_up' => 0, 'expired' => 0],
            $service->summaryPublicForUser($agent, $filters),
        );

        Sanctum::actingAs($agent);
        $this->postJson("/api/v2/client/coupons/{$restricted->id}/claim")
            ->assertUnprocessable()
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '代理用户不可使用当前优惠券');
        $this->assertDatabaseMissing('user_coupons', [
            'coupon_id' => (int) $restricted->id,
            'user_id' => (int) $agent->id,
        ]);

        $allowedClaimId = (int) $this->postJson("/api/v2/client/coupons/{$allowed->id}/claim")
            ->assertOk()
            ->assertJsonPath('data.coupon_id', (int) $allowed->id)
            ->json('data.id');

        $customerPublicPage = $service->paginatePublicForUser($customer, $filters);
        $this->assertSame(2, $customerPublicPage['total']);
        $this->assertEqualsCanonicalizing(
            [(int) $restricted->id, (int) $allowed->id],
            array_column($customerPublicPage['list'], 'id'),
        );
        $this->assertSame(
            ['total' => 2, 'available' => 2, 'used_up' => 0, 'expired' => 0],
            $service->summaryPublicForUser($customer, $filters),
        );

        Sanctum::actingAs($customer);
        $restrictedClaimId = (int) $this->postJson("/api/v2/client/coupons/{$restricted->id}/claim")
            ->assertOk()
            ->assertJsonPath('data.coupon_id', (int) $restricted->id)
            ->json('data.id');
        $this->assertSame(
            '10.00',
            $service->previewOwnedCoupon($restrictedClaimId, (int) $customer->id, $product, 'monthly', 100.0)['discount_amount'] ?? null,
        );
        $customerCheckout = $service->availableCouponsForCheckout((int) $customer->id, $product, 'monthly', 100.0, 'new');
        $this->assertCount(1, $customerCheckout);
        $this->assertSame($restrictedClaimId, (int) ($customerCheckout[0]['id'] ?? 0));

        // 领券后才成为代理：已持有但当时可用的券也要立即按代理资格重新判定。
        $customer->update(['agent_group_id' => (int) $group->id]);
        $customer = $customer->fresh();

        $this->assertSame(0, $service->paginateForUser($customer, $filters)['total']);
        $expiredPage = $service->paginateForUser($customer, ['status' => 'expired', 'keyword' => $suffix]);
        $this->assertSame(1, $expiredPage['total']);
        $this->assertSame($restrictedClaimId, (int) $expiredPage['list'][0]['id']);
        $this->assertSame('expired', $expiredPage['list'][0]['status']);
        $this->assertSame('不可用', $expiredPage['list'][0]['status_label']);
        $this->assertFalse($expiredPage['list'][0]['can_use']);
        $this->assertSame('代理用户不可使用当前优惠券', $expiredPage['list'][0]['status_reason']);
        $this->assertSame(
            ['total' => 1, 'available' => 0, 'used_up' => 0, 'expired' => 1],
            $service->summaryForUser($customer, ['keyword' => $suffix]),
        );

        $agentAvailablePage = $service->paginateForUser($agent->fresh(), $filters);
        $this->assertSame(1, $agentAvailablePage['total']);
        $this->assertSame($allowedClaimId, (int) $agentAvailablePage['list'][0]['id']);
        $this->assertSame('available', $agentAvailablePage['list'][0]['status']);
        $this->assertTrue($agentAvailablePage['list'][0]['can_use']);
        $this->assertSame(
            ['total' => 1, 'available' => 1, 'used_up' => 0, 'expired' => 0],
            $service->summaryForUser($agent, ['keyword' => $suffix]),
        );
        $agentCheckout = $service->availableCouponsForCheckout((int) $agent->id, $product, 'monthly', 100.0, 'new');
        $this->assertCount(1, $agentCheckout);
        $this->assertSame($allowedClaimId, (int) ($agentCheckout[0]['id'] ?? 0));
        $this->assertSame('10.00', $agentCheckout[0]['discount_amount'] ?? null);

        foreach (['new', 'renew'] as $orderType) {
            $allowedPreview = $service->previewOwnedCoupon($allowedClaimId, (int) $agent->id, $product, 'monthly', 100.0, $orderType);
            $this->assertSame('10.00', $allowedPreview['discount_amount'] ?? null);
            $this->assertSame([], $service->availableCouponsForCheckout((int) $customer->id, $product, 'monthly', 100.0, $orderType));

            $this->assertBusinessException(
                fn () => $service->previewOwnedCoupon($restrictedClaimId, (int) $customer->id, $product, 'monthly', 100.0, $orderType),
                '代理用户不可使用当前优惠券',
            );
            $this->assertBusinessException(
                fn () => $service->reserveOwnedCouponForInvoice($restrictedClaimId, (int) $customer->id, $product, 'monthly', 100.0, $orderType),
                '代理用户不可使用当前优惠券',
            );
            $this->assertNull(UserCoupon::query()->findOrFail($restrictedClaimId)->reserved_until);
        }

        $reservedPayload = $service->reserveOwnedCouponForInvoice(
            $allowedClaimId,
            (int) $agent->id,
            $product,
            'monthly',
            100.0,
            'new'
        );
        $this->assertSame('10.00', $reservedPayload['discount_amount'] ?? null);
        $this->assertNotNull(UserCoupon::query()->findOrFail($allowedClaimId)->reserved_until);
    }

    public function test_private_grant_and_target_update_reject_agents_only_when_coupon_forbids_them(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $group = $this->createAgentGroup($suffix);
        $agent = $this->createUser('agent', $suffix, (int) $group->id);
        $customer = $this->createUser('customer', $suffix);
        $service = app(CouponService::class);

        $forbiddenName = "private-forbidden-{$suffix}";
        $this->assertBusinessException(
            fn () => $service->createCoupon($this->privateCouponPayload($forbiddenName, false, [(int) $agent->id])),
            '当前优惠券不允许发放给代理用户',
        );
        $this->assertSame(0, Coupon::query()->where('name', $forbiddenName)->count());

        $targetName = "private-target-{$suffix}";
        $publicRestricted = $this->createPublicCoupon($targetName, [
            'allow_agent' => false,
            'discount_scope' => 'recurring',
        ]);
        $this->assertBusinessException(
            fn () => $service->updateCoupon(
                $publicRestricted,
                $this->privateCouponPayload($targetName, false, [(int) $agent->id]),
            ),
            '当前优惠券不允许发放给代理用户',
        );
        $this->assertSame('public', (string) $publicRestricted->fresh()->distribution_type);
        $this->assertDatabaseMissing('user_coupons', [
            'coupon_id' => (int) $publicRestricted->id,
            'user_id' => (int) $agent->id,
        ]);

        // allow_agent=1 时管理员向代理定向发券必须成功，且代理端立即可用。
        $allowedName = "private-allowed-{$suffix}";
        $created = $service->createCoupon($this->privateCouponPayload($allowedName, true, [(int) $agent->id]));
        $allowedCouponId = (int) $created['id'];
        $this->assertTrue((bool) Coupon::query()->findOrFail($allowedCouponId)->allow_agent);
        $granted = UserCoupon::query()
            ->where('coupon_id', $allowedCouponId)
            ->where('user_id', (int) $agent->id)
            ->where('receive_type', 'grant')
            ->firstOrFail();
        $this->assertSame(UserCouponStatus::OWNED, (int) $granted->status);

        // 已存在的 OWNED 代理持有记录同样在目标名单内：再次提交不允许代理的发放名单
        // 必须拒绝并回滚，不能表面成功却保留不可用持有记录。
        $updatedName = "private-allowed-updated-{$suffix}";
        $updated = $service->updateCoupon(
            Coupon::query()->findOrFail($allowedCouponId),
            $this->privateCouponPayload($updatedName, true, [(int) $agent->id])
        );
        $this->assertSame($updatedName, (string) ($updated['name'] ?? ''));
        $this->assertSame(UserCouponStatus::OWNED, (int) $granted->fresh()->status);

        $rejectedName = "private-rejected-{$suffix}";
        $this->assertBusinessException(
            fn () => $service->updateCoupon(
                Coupon::query()->findOrFail($allowedCouponId),
                $this->privateCouponPayload($rejectedName, false, [(int) $agent->id]),
            ),
            '当前优惠券不允许发放给代理用户',
        );
        $stillAllowed = Coupon::query()->findOrFail($allowedCouponId);
        $this->assertTrue((bool) $stillAllowed->allow_agent);
        $this->assertSame($updatedName, (string) $stillAllowed->name);
        $this->assertSame(UserCouponStatus::OWNED, (int) $granted->fresh()->status);

        $agentPage = $service->paginateForUser($agent->fresh(), ['keyword' => $suffix, 'status' => 'available'], 1, 10);
        $this->assertSame(1, $agentPage['total']);
        $this->assertSame((int) $granted->id, (int) $agentPage['list'][0]['id']);
        $this->assertSame('available', $agentPage['list'][0]['status']);

        // 非代理用户不受 allow_agent=false 影响：仍可被发放、列表可用并正常预览抵扣。
        $customerName = "private-customer-{$suffix}";
        $customerCreated = $service->createCoupon(
            $this->privateCouponPayload($customerName, false, [(int) $customer->id])
        );
        $customerCouponId = (int) $customerCreated['id'];
        $customerGranted = UserCoupon::query()
            ->where('coupon_id', $customerCouponId)
            ->where('user_id', (int) $customer->id)
            ->firstOrFail();
        $customerPage = $service->paginateForUser($customer, ['keyword' => 'private-customer-'.$suffix, 'status' => 'available'], 1, 10);
        $this->assertSame(1, $customerPage['total']);
        $this->assertSame((int) $customerGranted->id, (int) $customerPage['list'][0]['id']);
        $this->assertTrue(Coupon::query()->whereKey($customerCouponId)->where('allow_agent', false)->exists());
        $preview = $service->previewOwnedCoupon(
            (int) $customerGranted->id,
            (int) $customer->id,
            new Product,
            'monthly',
            100.0
        );
        $this->assertSame('10.00', $preview['discount_amount'] ?? null);
    }

    public function test_admin_api_persists_allow_agent_on_create_update_and_list(): void
    {
        Sanctum::actingAs($this->createAdmin([
            AdminPermissions::COUPON_LIST,
            AdminPermissions::COUPON_MANAGE,
        ]));

        $suffix = bin2hex(random_bytes(4));
        $createResponse = $this->postJson('/api/v2/admin/coupons', [
            ...$this->adminCouponPayload('V2 代理开关 '.$suffix),
            'allow_agent' => false,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.coupon.allow_agent', false);
        $couponId = (int) $createResponse->json('data.coupon.id');
        $this->assertFalse((bool) Coupon::query()->findOrFail($couponId)->allow_agent);

        $updatedPayload = $this->adminCouponPayload('V2 代理开关更新 '.$suffix, 15);
        $this->putJson('/api/v2/admin/coupons/'.$couponId, $updatedPayload)
            ->assertOk()
            ->assertJsonPath('data.coupon.allow_agent', false);
        $this->assertFalse((bool) Coupon::query()->findOrFail($couponId)->allow_agent);

        $this->putJson('/api/v2/admin/coupons/'.$couponId, [...$updatedPayload, 'allow_agent' => true])
            ->assertOk()
            ->assertJsonPath('data.coupon.allow_agent', true);
        $this->assertTrue((bool) Coupon::query()->findOrFail($couponId)->allow_agent);

        $this->putJson('/api/v2/admin/coupons/'.$couponId, [...$updatedPayload, 'allow_agent' => false])
            ->assertOk()
            ->assertJsonPath('data.coupon.allow_agent', false);

        $this->getJson('/api/v2/admin/coupons?'.http_build_query([
            'keyword' => 'V2 代理开关',
            'page' => 1,
            'page_size' => 100,
        ]))
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.id', $couponId)
            ->assertJsonPath('data.list.0.allow_agent', false);
    }

    private function createAgentGroup(string $suffix): AgentGroup
    {
        return AgentGroup::query()->create([
            'name' => "coupon-agent-{$suffix}",
            'code' => "coupon-agent-{$suffix}",
            'status' => 1,
        ]);
    }

    private function createUser(string $role, string $suffix, ?int $agentGroupId = null): User
    {
        return User::query()->create([
            'email' => "coupon-{$role}-{$suffix}@example.test",
            'password' => bin2hex(random_bytes(16)),
            'status' => 1,
            'agent_group_id' => $agentGroupId,
        ]);
    }

    private function createCoupon(string $name, array $overrides = []): Coupon
    {
        return $this->createPublicCoupon($name, $overrides);
    }

    private function createPublicCoupon(string $name, array $overrides = []): Coupon
    {
        return Coupon::query()->create(array_merge([
            'name' => $name,
            'code' => 'CPN'.strtoupper(bin2hex(random_bytes(8))),
            'distribution_type' => 'public',
            'discount_scope' => 'first_month',
            'discount_type' => 'fixed',
            'discount_value' => '10.00',
            'min_amount' => '0.00',
            'first_order_only' => false,
            'total_usage_limit' => null,
            'per_user_limit' => null,
            'used_count' => 0,
            'status' => CouponStatus::ACTIVE,
            'sort_order' => 0,
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ], $overrides));
    }

    /**
     * @param  list<int>  $userIds
     * @return array<string, mixed>
     */
    private function privateCouponPayload(string $name, bool $allowAgent, array $userIds): array
    {
        return [
            'name' => $name,
            'description' => 'agent eligibility private coupon',
            'distribution_type' => 'private',
            'discount_scope' => 'recurring',
            'discount_type' => 'fixed',
            'discount_value' => 10,
            'min_amount' => 0,
            'max_discount_amount' => null,
            'billing_cycles' => [],
            'product_ids' => [],
            'first_order_only' => false,
            'user_ids' => $userIds,
            'allow_agent' => $allowAgent,
            'total_usage_limit' => null,
            'per_user_limit' => null,
            'status' => 1,
            'sort_order' => 0,
            'starts_at' => now()->subHour()->format('Y-m-d H:i:s'),
            'expires_at' => now()->addDay()->format('Y-m-d H:i:s'),
            'remark' => 'agent eligibility private coupon',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function adminCouponPayload(string $name, int $discountValue = 10): array
    {
        return [
            'name' => $name,
            'description' => 'v2 coupon description',
            'distribution_type' => 'public',
            'discount_scope' => 'first_month',
            'discount_type' => 'fixed',
            'discount_value' => $discountValue,
            'min_amount' => 0,
            'max_discount_amount' => null,
            'billing_cycles' => [],
            'product_ids' => [],
            'first_order_only' => false,
            'user_ids' => [],
            'total_usage_limit' => null,
            'per_user_limit' => null,
            'status' => 1,
            'sort_order' => 0,
            'starts_at' => null,
            'expires_at' => null,
            'remark' => 'v2 coupon remark',
        ];
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'coupon-agent-consistency-'.$suffix,
            'label' => 'Coupon Agent Consistency',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'coupon-agent-consistency-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Coupon Agent Consistency',
            'email' => 'coupon-agent-consistency-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function assertBusinessException(callable $callback, string $expectedMessage): void
    {
        try {
            $callback();
            $this->fail('预期抛出 BusinessException：'.$expectedMessage);
        } catch (BusinessException $exception) {
            $this->assertSame($expectedMessage, $exception->getMessage());
        }
    }
}
