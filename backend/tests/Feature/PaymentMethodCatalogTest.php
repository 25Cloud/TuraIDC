<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\PaymentStatus;
use App\Models\AdminUser;
use App\Models\IntegrationPlugin;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Integrations\Payments\PaymentGatewayRegistry;
use App\Services\Integrations\Payments\PaymentMethodCatalogService;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Support\AdminPermissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 支付方式展示目录：用户端的「支付宝」「微信」只来自这张表。
 *
 * 本文件锁住五件事：
 *  1. 读写权限分离（view 只读、manage 才能改）；
 *  2. 默认两种方式的播种是幂等的，且不会把管理员改过的展示名重置回去；
 *  3. 图标只接受令牌白名单或 http(s) 地址（`javascript:` / `data:` 一律拒绝）；
 *  4. 禁用或未登记的方式不出现在用户端，排序与展示名按目录生效；
 *  5. 历史支付记录的支付方式列不再泄漏插件/支付系统名。
 */
class PaymentMethodCatalogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 测试库共享、不带 RefreshDatabase：先清插件侧残留（外键指向 gateway_logs 等表）
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ([
                'integration_plugin_bindings',
                'integration_plugin_configs',
                'integration_plugin_runtime_logs',
                'integration_plugins',
            ] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->truncate();
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->ensurePaymentMethodTable();
        DB::table('payment_methods')->truncate();
        app(PaymentMethodCatalogService::class)->ensureDefaults();

        $this->forgetPaymentRuntime();
    }

    protected function tearDown(): void
    {
        // 目录是共享状态：退出前恢复默认两条，避免影响同进程里的其它用例
        if (Schema::hasTable('payment_methods')) {
            DB::table('payment_methods')->truncate();
            app(PaymentMethodCatalogService::class)->ensureDefaults();
        }

        $this->forgetPaymentRuntime();

        parent::tearDown();
    }

    public function test_catalog_api_separates_view_and_manage_permissions(): void
    {
        $payload = [
            'method_key' => 'unionpay',
            'display_name' => '云闪付',
            'icon' => 'unionpay',
            'enabled' => true,
            'sort_order' => 30,
        ];

        $this->getJson('/api/v2/admin/payment-methods')
            ->assertUnauthorized()
            ->assertJsonPath('code', 40100);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::INTEGRATION_PLUGIN_VIEW]));

        $this->getJson('/api/v2/admin/payment-methods')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonCount(2, 'data.list')
            ->assertJsonPath('data.list.0.method_key', 'alipay');

        // 只有查看权限不能改用户端收银台
        $this->postJson('/api/v2/admin/payment-methods', $payload)
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::INTEGRATION_PLUGIN_MANAGE]));

        $createdId = (int) $this->postJson('/api/v2/admin/payment-methods', $payload)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.method.method_key', 'unionpay')
            ->assertJsonPath('data.method.display_name', '云闪付')
            ->json('data.method.id');

        $this->putJson('/api/v2/admin/payment-methods/'.$createdId, array_merge($payload, [
            'display_name' => '云闪付（推荐）',
            'description' => '银联二维码',
            'sort_order' => 5,
        ]))
            ->assertOk()
            ->assertJsonPath('data.method.display_name', '云闪付（推荐）')
            ->assertJsonPath('data.method.description', '银联二维码')
            ->assertJsonPath('data.method.sort_order', 5);

        $this->deleteJson('/api/v2/admin/payment-methods/'.$createdId)
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->deleteJson('/api/v2/admin/payment-methods/'.$createdId)
            ->assertNotFound()
            ->assertJsonPath('code', 40400);

        // slug 创建后不可改：它同时是发给上游的 payment_type
        $this->putJson('/api/v2/admin/payment-methods/'.$this->methodId('alipay'), [
            'method_key' => 'alipay_new',
            'display_name' => '支付宝',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_defaults_seed_is_idempotent_and_keeps_edited_display_name(): void
    {
        $catalog = app(PaymentMethodCatalogService::class);

        // setUp 已经播种过一次，再跑一次不应出现重复行
        $catalog->ensureDefaults();
        $this->assertSame(2, DB::table('payment_methods')->count());
        $this->assertSame(
            ['alipay', 'wxpay'],
            DB::table('payment_methods')->orderBy('sort_order')->pluck('method_key')->all()
        );

        $catalog->save('alipay', '支付宝扫码', 'alipay', '推荐使用', true, 10, $this->methodId('alipay'));
        $catalog->ensureDefaults();

        $this->assertSame(2, DB::table('payment_methods')->count());
        $this->assertSame('支付宝扫码', (string) DB::table('payment_methods')->where('method_key', 'alipay')->value('display_name'));
    }

    public function test_icon_accepts_only_known_tokens_or_http_urls(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INTEGRATION_PLUGIN_MANAGE]));

        foreach (['javascript:alert(1)', 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=', 'alipay_logo', '//cdn.example.test/i.png'] as $index => $icon) {
            $this->postJson('/api/v2/admin/payment-methods', [
                'method_key' => 'probe_'.$index,
                'display_name' => '注入探测',
                'icon' => $icon,
            ])
                ->assertStatus(422)
                ->assertJsonStructure(['data' => ['errors' => ['icon']]]);
        }

        foreach (['https://cdn.example.test/pay/alipay.png', 'card', ''] as $index => $icon) {
            $this->postJson('/api/v2/admin/payment-methods', [
                'method_key' => 'probe_ok_'.$index,
                'display_name' => '合法图标',
                'icon' => $icon,
            ])->assertOk()
                ->assertJsonPath('code', 0);
        }

        // slug 只允许小写字母、数字与下划线
        $this->postJson('/api/v2/admin/payment-methods', [
            'method_key' => 'Alipay-X',
            'display_name' => '非法 slug',
        ])
            ->assertStatus(422)
            ->assertJsonStructure(['data' => ['errors' => ['method_key']]]);
    }

    public function test_client_gateways_follow_catalog_name_icon_and_sort(): void
    {
        $this->activatePaymentPlugin('epay', [
            'enabled' => true,
            'api_endpoint' => 'https://zpayz.cn',
            'merchant_id' => 'merchant-10001',
            'sign_type' => 'MD5',
            'merchant_key' => 'merchant-secret',
            'payment_types' => ['alipay', 'wxpay'],
        ]);

        $catalog = app(PaymentMethodCatalogService::class);
        $catalog->save('alipay', '支付宝扫码', 'alipay', '推荐使用', true, 30, $this->methodId('alipay'));
        $catalog->save('wxpay', '微信扫码', 'https://cdn.example.test/wxpay.png', '', true, 10, $this->methodId('wxpay'));

        Sanctum::actingAs($this->createClientUser());

        $list = $this->getJson('/api/v2/client/recharge/gateways')
            ->assertOk()
            ->json('data.list');

        // sort_order 小的在前：wxpay(10) → alipay(30)
        $this->assertSame(['epay:wxpay', 'epay:alipay'], collect($list)->pluck('option_key')->all());
        $this->assertSame('微信扫码', $list[0]['name']);
        // description 为空时第二行用展示名兜底
        $this->assertSame('微信扫码', $list[0]['label']);
        $this->assertSame('https://cdn.example.test/wxpay.png', $list[0]['icon']);
        $this->assertSame('支付宝扫码', $list[1]['name']);
        $this->assertSame('推荐使用', $list[1]['label']);
        $this->assertSame('alipay', $list[1]['icon']);

        // 下单链路靠的字段形状不能变
        $this->assertSame('epay', $list[1]['key']);
        $this->assertSame('alipay', $list[1]['payment_type']);

        $encoded = (string) json_encode($list, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('易支付', $encoded);
        $this->assertStringNotContainsString('GorixPay', $encoded);
    }

    public function test_disabled_or_unregistered_method_disappears_from_client_options(): void
    {
        $this->activatePaymentPlugin('epay', [
            'enabled' => true,
            'api_endpoint' => 'https://zpayz.cn',
            'merchant_id' => 'merchant-10001',
            'sign_type' => 'MD5',
            'merchant_key' => 'merchant-secret',
            'payment_types' => ['alipay', 'wxpay'],
        ]);

        Sanctum::actingAs($this->createClientUser());
        $this->getJson('/api/v2/client/recharge/gateways')
            ->assertOk()
            ->assertJsonCount(2, 'data.list');

        $catalog = app(PaymentMethodCatalogService::class);
        $catalog->save('wxpay', '微信支付', 'wxpay', null, false, 20, $this->methodId('wxpay'));

        $list = $this->getJson('/api/v2/client/recharge/gateways')
            ->assertOk()
            ->json('data.list');
        $this->assertSame(['epay:alipay'], collect($list)->pluck('option_key')->all());

        // 未登记的方式（比如以后新增的上游类型还没配展示名）同样不展示：
        // 删掉微信支付那一行后，目录里只剩支付宝，所以只应剩下它——
        // 删除目录行只影响「用户端有没有这个入口」，不会连带清掉其他已登记方式。
        $catalog->delete($this->methodId('wxpay'));
        $this->assertSame(
            ['epay:alipay'],
            collect($this->getJson('/api/v2/client/recharge/gateways')->assertOk()->json('data.list'))
                ->pluck('option_key')
                ->all()
        );
    }

    public function test_historical_payment_label_does_not_leak_gateway_name(): void
    {
        $user = $this->createClientUser();

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVPM'.strtoupper(bin2hex(random_bytes(3))),
            'user_id' => (int) $user->id,
            'type' => 'recharge',
            'amount' => '100.00',
            'paid_amount' => '100.00',
            'status' => InvoiceStatus::PAID,
            'due_date' => now()->addDay(),
            'paid_at' => now(),
        ]);

        $epayPayment = Payment::query()->create([
            'payment_no' => 'PAYPME'.strtoupper(bin2hex(random_bytes(3))),
            'user_id' => (int) $user->id,
            'invoice_id' => (int) $invoice->id,
            'gateway_key' => 'epay',
            'trade_no' => 'TRADEPME',
            'amount' => '100.00',
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => now(),
        ]);

        $alipayPayment = Payment::query()->create([
            'payment_no' => 'PAYPMA'.strtoupper(bin2hex(random_bytes(3))),
            'user_id' => (int) $user->id,
            'invoice_id' => (int) $invoice->id,
            'gateway_key' => 'alipay',
            'trade_no' => 'TRADEPMA',
            'amount' => '100.00',
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => now(),
        ]);

        Sanctum::actingAs($user);

        // 历史记录还查得到（展示目录不参与筛选）
        $this->getJson('/api/v2/client/payments/'.$epayPayment->id)
            ->assertOk()
            ->assertJsonPath('data.gateway_key', 'epay')
            // 网关编码没有对应的展示方式 → 「在线支付」，不把 gorixpay / epay 打在用户账单上
            ->assertJsonPath('data.gateway_label', '在线支付');

        $this->getJson('/api/v2/client/payments/'.$alipayPayment->id)
            ->assertOk()
            ->assertJsonPath('data.gateway_label', '支付宝');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function activatePaymentPlugin(string $slug, array $config): IntegrationPlugin
    {
        $scanner = app(PluginScanner::class);
        $installer = app(PluginInstaller::class);

        $manifest = $scanner->requireManifest('payment', $slug);
        $plugin = $installer->install('payment', $slug);
        app(PluginConfigRepository::class)->save($plugin, $manifest, $config);
        $this->forgetPaymentRuntime();

        $enabled = $installer->enable($plugin->fresh('config') ?? $plugin);
        $this->forgetPaymentRuntime();

        return $enabled;
    }

    private function forgetPaymentRuntime(): void
    {
        $this->app->forgetInstance(PluginRuntimeRegistry::class);
        $this->app->forgetInstance(PaymentGatewayRegistry::class);
        $this->app->forgetInstance(PaymentGatewayManager::class);
    }

    private function ensurePaymentMethodTable(): void
    {
        if (Schema::hasTable('payment_methods')) {
            return;
        }

        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('method_key', 50)->unique();
            $table->string('display_name', 50);
            $table->string('icon', 255)->nullable();
            $table->string('description', 255)->nullable();
            $table->boolean('enabled')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->index(['enabled', 'sort_order'], 'payment_methods_enabled_sort_index');
        });
    }

    private function methodId(string $methodKey): int
    {
        return (int) DB::table('payment_methods')->where('method_key', $methodKey)->value('id');
    }

    private function createClientUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create([
            'email' => 'payment-method-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '15'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Payment Method',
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

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'method-admin-'.$suffix,
            'label' => 'Method Admin',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'method-admin-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Method Admin',
            'email' => 'method-admin-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }
}
