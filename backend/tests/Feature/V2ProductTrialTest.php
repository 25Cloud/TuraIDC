<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Exceptions\BusinessException;
use App\Http\Resources\Site\V2\SiteProductCardResource;
use App\Http\Resources\Site\V2\SiteProductDetailResource;
use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\Service;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Provisioning\ProvisionService;
use App\Services\ZjmfUpstream\ProductService as UpstreamProductService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 商品试用：从后台配置到前台展示、下单、开通、上游透传的完整口径。
 *
 * 六条：
 *   1. 后台保存试用配置（开关 + 天数 + 试用价 + 每人一次）；
 *   2. 站点详情/卡片接口下发 trial 块，且 pricing_entries 里追加 ontrial 周期；
 *   3. 试用报价只收试用价，不计配置项价格与设置费；
 *   4. 试用下单 → 0 元账单 → 余额收口 → 服务带 ontrial 周期与到期时间；
 *   5. 每人仅一次：第二次试用下单被拒；未开试用商品的试用单被拒；
 *   6. 上游透传：我们作为上游时 pay_type / ontrialmax 下发试用，
 *      作为下游导入上游试用品时落到本地 trial_* 列。
 */
class V2ProductTrialTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_saves_trial_configuration(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct();

        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '试用测试商品',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_enabled' => true,
            'trial_days' => 7,
            'trial_price' => '1.50',
            'trial_once_per_user' => true,
        ])->assertOk();

        $fresh = Product::query()->findOrFail((int) $product->id);
        $this->assertSame(1, (int) $fresh->trial_enabled);
        $this->assertSame(7, (int) $fresh->trial_days);
        $this->assertSame('1.50', number_format($fresh->trialPrice(), 2, '.', ''));
        $this->assertTrue($fresh->hasTrial());
        $this->assertSame(now()->addDays(7)->toDateString(), $fresh->trialExpiry()->toDateString());
    }

    /**
     * 站点没有任何 0 元商品：开启试用却把试用价填成 0 必须被拒，
     * 不能生成一张没有支付入口的 0 元账单（生产账单 INV202612232034326855）。
     */
    public function test_admin_cannot_enable_trial_with_zero_price(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct();

        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '零元试用必须被拒',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_enabled' => true,
            'trial_days' => 3,
            'trial_price' => '0.00',
        ])->assertUnprocessable();

        $fresh = Product::query()->findOrFail((int) $product->id);
        $this->assertSame(0, (int) $fresh->trial_enabled);
    }

    /**
     * 历史脏数据（trial_enabled=1 但 trial_price=0.00）也不能再被当成免费试用卖出。
     */
    public function test_zero_priced_trial_is_not_offered_even_if_flag_is_set(): void
    {
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_enabled' => 1, 'trial_days' => 3, 'trial_price' => '0.00'])->save();

        $fresh = $product->fresh();
        $this->assertFalse($fresh->hasTrial());
        $detail = (new SiteProductDetailResource($fresh))->resolve();
        $this->assertFalse((bool) ($detail['trial']['enabled'] ?? false));
        $this->assertNull(collect($detail['pricing_entries'])->firstWhere('cycle', BillingCycle::ON_TRIAL));

        $this->expectExceptionMessage('该商品未开放试用');
        app(CheckoutService::class)->create((int) $this->createUser()->id, [
            'product_id' => (int) $fresh->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => 'token',
        ], ['idempotency_key' => 'trial-zero-price-'.uniqid()]);
    }

    /**
     * 保存最小字段集时，库存/设置费/购买要求/排序/试用不能被重置——
     * 这是「编辑页保存一次就把配置清掉」的回归闸门。
     */
    public function test_minimal_payload_does_not_reset_preserved_columns(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct();
        Product::query()->whereKey((int) $product->id)->update([
            'stock' => 12,
            'setup_fee' => '5.00',
            'sort_order' => 9,
            'purchase_requires' => ['require_verification' => true],
            'trial_enabled' => 1,
            'trial_days' => 3,
            'trial_price' => '1.00',
        ]);

        // 只提交名称与分组（模拟历史脚本/最小字段集保存）
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '仅改名',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
        ])->assertOk();

        $fresh = Product::query()->findOrFail((int) $product->id);
        $this->assertSame(12, (int) $fresh->stock);
        $this->assertSame('5.00', number_format((float) $fresh->setup_fee, 2, '.', ''));
        $this->assertSame(9, (int) $fresh->sort_order);
        $this->assertTrue((bool) ($fresh->purchase_requires['require_verification'] ?? false));
        $this->assertSame(1, (int) $fresh->trial_enabled);
        $this->assertSame(3, (int) $fresh->trial_days);
    }

    public function test_site_detail_and_card_expose_trial_and_ontrial_cycle(): void
    {
        $product = $this->createProduct(trial: true)->fresh();

        // 直接解析资源：站点接口还有分组可见性等条件，试用字段的口径由资源保证
        $detail = (new SiteProductDetailResource($product))->resolve();
        $this->assertTrue($detail['trial']['enabled']);
        $this->assertSame(7, (int) $detail['trial']['days']);

        $trialEntry = collect($detail['pricing_entries'])->firstWhere('cycle', BillingCycle::ON_TRIAL);
        $this->assertNotNull($trialEntry, '试用周期必须出现在 pricing_entries 里');
        $this->assertSame('1.50', $trialEntry['amount']);
        $this->assertSame('0.00', $trialEntry['setup_fee']);
        $this->assertSame(7, (int) $trialEntry['trial_days']);

        $card = (new SiteProductCardResource($product))->resolve();
        $this->assertTrue($card['trial']['enabled']);
        $this->assertSame(7, (int) $card['trial']['days']);
    }

    public function test_trial_quote_only_charges_trial_price(): void
    {
        $product = $this->createProduct(trial: true);
        // HandlesOrderCalculation 是 trait，不可 app() 解析；CheckoutService 使用它，取它即可
        $calculator = app(CheckoutService::class);

        $quote = $calculator->quote($product, BillingCycle::ON_TRIAL);

        $this->assertSame('1.50', $quote['unit_base_amount']);
        $this->assertSame('0.00', $quote['unit_config_amount']);
        $this->assertSame('0.00', $quote['unit_setup_fee']);
        $this->assertSame('1.50', $quote['total_amount']);
    }

    public function test_trial_order_charges_trial_price_and_service_carries_trial_expiry(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);

        // 报价凭证由 CheckoutSecurityService 签发（下单必须带），测试里直接签一份
        $quote = app(CheckoutService::class)->quote($product, BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        $invoice = app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => $quoteToken,
        ], ['idempotency_key' => 'trial-checkout-'.uniqid()]);

        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertSame('1.50', number_format((float) $invoice->amount, 2, '.', ''));
        $this->assertSame(BillingCycle::ON_TRIAL, (string) $invoice->billing_cycle);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status, '试用单必须是待支付的正常账单，不能是 0 元单');

        // 支付链路的履约派发对「无供应商商品」会停在待人工开通并报
        // 「支付后履约未完成」（异步回调里抛，不属于本用例的验收点）。
        // 这里直接把账单置为已付，再走开通服务验证试用服务的落库口径：
        // 周期 ontrial、到期时间=now+试用天数。
        $invoice->forceFill([
            'status' => InvoiceStatus::PAID,
            'paid_amount' => $invoice->amount,
            'paid_at' => now(),
        ])->save();
        $order = $invoice->fresh(['order.product'])->order;
        $order->forceFill(['status' => OrderStatus::PAID])->save();

        app(ProvisionService::class)->processPaidInvoice($invoice->fresh(['order.product']));

        $service = Service::query()->where('order_id', (int) ($invoice->order_id ?? 0))->first()
            ?? Service::query()->where('user_id', (int) $user->id)->latest('id')->first();
        $this->assertNotNull($service, '试用单必须建出服务');
        $this->assertSame(BillingCycle::ON_TRIAL, (string) $service->billing_cycle);
        $this->assertNotNull($service->expires_at, '试用服务必须有到期时间，否则到期巡检永远不暂停它');
    }

    public function test_trial_is_limited_to_one_per_user_and_requires_trial_enabled_product(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);

        // 语义上已有一台试用服务
        Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => '试用中服务',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'amount' => 0,
            'status' => 1,
            'auto_renew' => 0,
        ]);

        $this->expectExceptionMessage('每人最多试用 1 台');
        app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => 'token',
        ], ['idempotency_key' => 'trial-limit-'.uniqid()]);
    }

    public function test_trial_requires_the_configured_qualifications(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_conditions' => ['realname', 'phone']])->save();

        $product->refresh();
        $quote = app(CheckoutService::class)->quote($product, BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        try {
            app(CheckoutService::class)->create((int) $user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => BillingCycle::ON_TRIAL,
                'quantity' => 1,
                'config' => [],
                'quote_token' => $quoteToken,
            ], ['idempotency_key' => 'trial-cond-'.uniqid()]);
            $this->fail('未满足试用资格时不应放行');
        } catch (BusinessException $exception) {
            // 提示文案与魔方一致：「试用需要实名认证、手机验证」
            $this->assertStringContainsString('试用需要', $exception->getMessage());
            $this->assertStringContainsString('实名认证', $exception->getMessage());
            $this->assertStringContainsString('手机验证', $exception->getMessage());
        }
    }

    public function test_trial_max_per_user_limits_trial_services(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_max_per_user' => 1])->save();

        Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => '已占用的试用服务',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'amount' => 0,
            'status' => 1,
            'auto_renew' => 0,
        ]);

        $quote = app(CheckoutService::class)->quote($product->fresh(), BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        $this->expectExceptionMessage('每人最多试用 1 台');
        app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => $quoteToken,
        ], ['idempotency_key' => 'trial-max-'.uniqid()]);
    }

    /**
     * 试用名额必须把未付的试用账单也算上：只统计已建服务时，用户可以连下多张
     * 待付试用单（每张都「还没占名额」），全部付款后拿到多台试用机。
     */
    public function test_pending_trial_invoice_counts_against_trial_quota(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_max_per_user' => 1])->save();

        $quote = app(CheckoutService::class)->quote($product->fresh(), BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        $invoice = app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => $quoteToken,
        ], ['idempotency_key' => 'trial-pending-1-'.uniqid()]);

        // 试用价必须为正：这张单是正常待支付账单，不是 0 元单
        $this->assertSame('1.50', number_format((float) $invoice->amount, 2, '.', ''));
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status);
        $this->assertSame(0, Service::query()->where('user_id', (int) $user->id)->count());

        // 第二张待付试用单在还没有任何服务时就必须被拒
        $this->expectExceptionMessage('每人最多试用 1 台');
        app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => $quoteToken,
        ], ['idempotency_key' => 'trial-pending-2-'.uniqid()]);
    }

    public function test_trial_hour_unit_advances_by_hours(): void
    {
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_days' => 6, 'trial_cycle_type' => 'hour'])->save();

        $fresh = Product::query()->findOrFail((int) $product->id);
        $this->assertSame('hour', $fresh->trialCycleType());
        $this->assertSame(
            now()->addHours(6)->toDateTimeString(),
            $fresh->trialExpiry()->toDateTimeString()
        );
    }

    public function test_upstream_payload_carries_trial_for_downstream(): void
    {
        $product = $this->createProduct(trial: true);
        $upstream = app(UpstreamProductService::class);

        $limit = $upstream->trialLimit((int) $product->id);
        $this->assertSame(1, $limit['data']['product']['ontrial']);

        $config = $upstream->config((int) $product->id);
        $payType = json_decode((string) $config['data']['products']['pay_type'], true);
        $this->assertSame(1, (int) ($payType['pay_ontrial_status'] ?? 0));
        $this->assertSame(7, (int) ($payType['pay_ontrial_cycle'] ?? 0));
        $this->assertSame('day', (string) ($payType['pay_ontrial_cycle_type'] ?? ''));
        $this->assertSame(1, (int) ($payType['pay_ontrial_num'] ?? 0));
        $this->assertSame([], (array) ($payType['pay_ontrial_condition'] ?? []));

        // 下游按 pricing 行的 ontrial 读试用价（ZjmfCatalogService::extractTrialFromResponse）：
        // 之前 toPricing 把 ontrial 当普通周期价取，永远是 -1 → 下游无法试用。
        $pricing = $config['data']['product_pricings'][0] ?? [];
        $this->assertSame('1.50', number_format((float) ($pricing['ontrial'] ?? -1), 2, '.', ''));
        $this->assertSame('0.00', number_format((float) ($pricing['ontrialfee'] ?? -1), 2, '.', ''));
    }

    public function test_upstream_pricing_reports_no_trial_with_negative_ontrial(): void
    {
        $product = $this->createProduct(trial: false);
        $config = app(UpstreamProductService::class)->config((int) $product->id);
        $pricing = $config['data']['product_pricings'][0] ?? [];

        $this->assertLessThan(0, (float) ($pricing['ontrial'] ?? 0));
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'v2-trial-'.$suffix,
            'label' => 'V2 Trial',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'v2-trial-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'V2 Trial',
            'email' => 'v2-trial-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create([
            'email' => 'trial-user-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'nickname' => 'Trial User',
            'status' => 1,
        ]);
    }

    private function createProduct(bool $trial = false): Product
    {
        $suffix = bin2hex(random_bytes(4));
        $firstGroup = FirstProductGroup::query()->create([
            'code' => 'trial-'.$suffix,
            'name' => 'Trial '.$suffix,
            'slug' => 'trial-'.$suffix,
            'description' => 'Trial',
            'sort_order' => 1,
            'is_visible' => 1,
            'is_system' => 0,
            'legacy_product_type' => 'trial-'.$suffix,
        ]);
        $secondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => 'Trial Second '.$suffix,
            'slug' => 'trial-second-'.$suffix,
            'description' => 'Trial Second',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);
        $thirdGroup = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => 'Trial Third '.$suffix,
            'slug' => 'trial-third-'.$suffix,
            'description' => 'Trial Third',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);

        return Product::query()->create([
            'product_group_id' => (int) $thirdGroup->id,
            'service_type_code' => (string) $firstGroup->code,
            'custom_display_name' => 'Trial Product',
            'product_type' => (string) $firstGroup->code,
            'pricing' => ['monthly' => '19.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'stock' => -1,
            'status' => 1,
            'sort_order' => 1,
            'auto_setup' => 1,
            'trial_enabled' => $trial ? 1 : 0,
            'trial_days' => $trial ? 7 : 0,
            'trial_price' => $trial ? '1.50' : '0.00',
            'trial_once_per_user' => 1,
            'trial_cycle_type' => 'day',
            'trial_max_per_user' => 1,
            'trial_num_rule' => 0,
            'trial_conditions' => [],
        ])->refresh();
    }
}
