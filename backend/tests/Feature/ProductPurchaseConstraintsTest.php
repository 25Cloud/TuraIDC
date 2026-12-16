<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Http\Resources\Site\V2\SiteProductDetailResource;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\CheckoutService;
use App\Support\ProductProvisionHostname;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 商品购买约束三键（对齐魔方）：
 *
 * - #5 单账户持有上限 clientscount + clientscount_rule：
 *   「激活口径」下开通中/已开通/已暂停/已到期都占名额，已取消不占；
 *   「任意口径」按魔方语义全算。
 * - #8 主机名允许字符集 host_rule_upper/lower/num：
 *   filterPoolByCharset 按选中类别过滤生成池，全过滤时回退原池。
 *
 * 密码生成规则（#7）的生成器是私有方法且强依赖开通链路，其行为由
 * ProvisionService 的集成路径覆盖；本文件钉住可直接断言的两项。
 *
 * 不使用 RefreshDatabase（测试直连 idc），tearDown 物理清理。
 */
class ProductPurchaseConstraintsTest extends TestCase
{
    /** @var list<int> */
    private array $serviceIds = [];

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $productIds = [];

    protected function tearDown(): void
    {
        foreach ([
            ['services', $this->serviceIds],
            ['users', $this->userIds],
            ['products', $this->productIds],
        ] as [$table, $ids]) {
            if ($ids !== []) {
                DB::table($table)->whereIn('id', $ids)->delete();
            }
        }

        parent::tearDown();
    }

    public function test_filter_pool_by_charset_keeps_only_allowed_classes(): void
    {
        $pool = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        $digitsOnly = ProductProvisionHostname::filterPoolByCharset($pool, [
            'uppercase' => false, 'lowercase' => false, 'digits' => true,
        ]);
        $this->assertSame('23456789', $digitsOnly);

        $lowerAndDigits = ProductProvisionHostname::filterPoolByCharset($pool, [
            'uppercase' => false, 'lowercase' => true, 'digits' => true,
        ]);
        $this->assertNotSame('', $lowerAndDigits);
        $this->assertDoesNotMatchRegularExpression('/[A-Z]/', $lowerAndDigits);
        $this->assertMatchesRegularExpression('/[a-z]/', $lowerAndDigits);
    }

    public function test_filter_pool_falls_back_to_original_when_all_filtered_out(): void
    {
        // 纯数字池 + 只允许大写：过滤后为空，必须回退原池而不是把生成通道卡死
        $pool = '0123456789';
        $result = ProductProvisionHostname::filterPoolByCharset($pool, [
            'uppercase' => true, 'lowercase' => false, 'digits' => false,
        ]);

        $this->assertSame($pool, $result);
    }

    public function test_max_per_user_blocks_purchase_when_quota_reached(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([
            'max_per_user' => 2,
            'max_per_user_rule' => 'active',
        ]);

        // 已持有 2 台有效服务 → 第三次下单必须被拦
        $this->makeService($user->id, $product->id, ServiceStatus::ACTIVE);
        $this->makeService($user->id, $product->id, ServiceStatus::EXPIRED);

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);

        $service = app(CheckoutService::class);

        try {
            $method->invoke($service, $product, (int) $user->id);
            $this->fail('达到持有上限时应抛出业务异常');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('最多可持有 2 台', $exception->getMessage());
        }
    }

    public function test_cancelled_services_do_not_count_under_active_rule(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([
            'max_per_user' => 2,
            'max_per_user_rule' => 'active',
        ]);

        // 两台已取消 + 一台有效：激活口径下只算 1 台，不应被拦
        $this->makeService($user->id, $product->id, ServiceStatus::CANCELLED);
        $this->makeService($user->id, $product->id, ServiceStatus::CANCELLED);
        $this->makeService($user->id, $product->id, ServiceStatus::ACTIVE);

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);

        $service = app(CheckoutService::class);
        $method->invoke($service, $product, (int) $user->id);

        $this->assertTrue(true, '激活口径下已取消服务不占名额');
    }

    public function test_any_rule_counts_cancelled_services(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([
            'max_per_user' => 2,
            'max_per_user_rule' => 'any',
        ]);

        $this->makeService($user->id, $product->id, ServiceStatus::CANCELLED);
        $this->makeService($user->id, $product->id, ServiceStatus::CANCELLED);

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);

        $service = app(CheckoutService::class);

        try {
            $method->invoke($service, $product, (int) $user->id);
            $this->fail('任意口径下已取消服务也应占名额');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('最多可持有 2 台', $exception->getMessage());
        }
    }

    public function test_no_limit_when_max_per_user_missing(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([]);

        // 未配置限量：持有再多也不拦
        for ($index = 0; $index < 3; $index += 1) {
            $this->makeService($user->id, $product->id, ServiceStatus::ACTIVE);
        }

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);

        $service = app(CheckoutService::class);
        $method->invoke($service, $product, (int) $user->id);

        $this->assertTrue(true, '未配置 max_per_user 时不限制');
    }

    public function test_quote_splits_discountable_and_exempt_config_amounts(): void
    {
        $product = $this->makeProduct([]);

        $product->forceFill([
            'config_options' => [
                [
                    'id' => 1,
                    'field' => 'cpu',
                    'name' => 'CPU',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'submit_field' => 'cpu',
                    'discount_exempt' => false,
                    'sub' => [
                        ['id' => 11, 'option_name_first' => '2', 'option_name' => '2 核', 'hidden' => 0, 'pricing' => ['monthly' => '10.00']],
                        ['id' => 12, 'option_name_first' => '4', 'option_name' => '4 核', 'hidden' => 0, 'pricing' => ['monthly' => '30.00']],
                    ],
                ],
                [
                    'id' => 2,
                    'field' => 'disk',
                    'name' => '数据盘',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'submit_field' => 'disk',
                    'discount_exempt' => true,
                    'sub' => [
                        ['id' => 21, 'option_name_first' => '50', 'option_name' => '50G', 'hidden' => 0, 'pricing' => ['monthly' => '20.00']],
                    ],
                ],
            ],
        ])->save();

        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'monthly', ['cpu' => '12', 'disk' => '21']);

        fwrite(STDERR, 'QUOTE_DEBUG='.json_encode([
            'stored_config' => $product->config_options,
            'config_amount' => $quote['config_amount'] ?? null,
            'discountable' => $quote['discountable_config_amount'] ?? null,
            'exempt' => $quote['discount_exempt_config_amount'] ?? null,
            'items' => $quote['items'] ?? null,
        ], JSON_UNESCAPED_UNICODE)."\n");

        // 参与折扣的只有 CPU（30）；数据盘 20 是豁免部分
        $this->assertSame(30.0, (float) $quote['discountable_config_amount']);
        $this->assertSame(20.0, (float) $quote['discount_exempt_config_amount']);
        $this->assertSame(50.0, (float) $quote['config_amount']);
    }

    private function makeUser(): User
    {
        $user = User::query()->create([
            'username' => 'quota-'.bin2hex(random_bytes(4)),
            'password' => 'Temp@123456',
            'email' => 'quota-'.bin2hex(random_bytes(4)).'@example.com',
            'status' => 1,
        ]);
        $this->userIds[] = (int) $user->id;

        return $user;
    }

    private function makeProduct(array $requires): Product
    {
        $product = Product::query()->create([
            'name' => 'quota-product-'.bin2hex(random_bytes(4)),
            'product_type' => 'cloud_server',
            'console_template' => 'compute',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '0.00',
            'status' => 1,
            'stock' => -1,
            'sort_order' => 0,
            'auto_setup' => 0,
            'purchase_requires' => $requires,
            'config_options' => [],
        ]);
        $this->productIds[] = (int) $product->id;

        return $product;
    }

    private function makeService(int $userId, int $productId, int $status): Service
    {
        $service = Service::query()->create([
            'user_id' => $userId,
            'product_id' => $productId,
            'name' => 'quota-svc-'.bin2hex(random_bytes(4)),
            'billing_cycle' => 'monthly',
            'amount' => '9.90',
            'status' => $status,
        ]);
        $this->serviceIds[] = (int) $service->id;

        return $service;
    }
}

/**
 * 免费领取（pay_type=free）：
 * - 购买页周期按钮只有一条 free（0 元），走既有零元账单直接收口链路；
 * - quote 对 free 周期 0 元（不计配置项与设置费）。
 */
class ProductPayTypeFreeTest extends TestCase
{
    /** @var list<int> */
    private array $productIds = [];

    protected function tearDown(): void
    {
        if ($this->productIds !== []) {
            DB::table('products')->whereIn('id', $this->productIds)->delete();
        }

        parent::tearDown();
    }

    public function test_free_product_entries_and_quote(): void
    {
        $product = Product::query()->create([
            'name' => 'free-claim-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90', 'one_time' => '199.00'],
            'setup_fee' => '5.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
            'pay_type' => 'free',
        ]);
        $this->productIds[] = (int) $product->id;

        // pricing_entries：单条 free，0 元，定价区周期价与设置费都不生效
        $resource = new SiteProductDetailResource($product);
        $payload = $resource->toArray(request());
        $entries = $payload['pricing_entries'] ?? [];

        $this->assertCount(1, $entries);
        $this->assertSame('free', $entries[0]['cycle']);
        $this->assertSame('0.00', $entries[0]['amount']);
        $this->assertSame('0.00', $entries[0]['total_amount']);

        // quote：free 周期 0 元（不计配置项与设置费）
        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'free', [], 1);
        $this->assertSame('0.00', $quote['total_amount']);

        // 一次性买断：价格直接读商品 pricing.one_time（不会被 RENEWABLE 白名单过滤掉）
        $product->forceFill(['pay_type' => 'onetime'])->save();
        $onetimeEntries = (new SiteProductDetailResource($product->fresh()))->toArray(request())['pricing_entries'] ?? [];
        $this->assertCount(1, $onetimeEntries);
        $this->assertSame('one_time', $onetimeEntries[0]['cycle']);
        $this->assertSame('199.00', $onetimeEntries[0]['amount']);
        $this->assertSame('204.00', $onetimeEntries[0]['total_amount']);
    }
}
