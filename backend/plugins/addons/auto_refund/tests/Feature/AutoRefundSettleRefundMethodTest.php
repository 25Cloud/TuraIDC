<?php

declare(strict_types=1);

namespace Tests\Feature;

require_once __DIR__.'/../Support/InstallsAutoRefundAddon.php';

use App\Constants\PaymentStatus;
use App\Models\AdminUser;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InstallsAutoRefundAddon;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\AutoRefund\Models\AutoRefundApplication;
use TuraIDC\Plugins\Addons\AutoRefund\Services\AutoRefundSettings;

/**
 * 结算退款方式的选择逻辑。
 *
 * 这三个断言缺一不可：
 *  - `auto` 在「网关不支持原路」时必须回退余额（不能让结算直接挂掉）；
 *  - 显式 `balance` 必须是余额，防止有人把「支持原路」当成全局默认；
 *  - 强制 `original` 而网关不支持时必须在动账**之前**拒绝——
 *    悄悄改退余额会让「配置成原路」的站点在无声处改变客户拿到钱的方式。
 */
class AutoRefundSettleRefundMethodTest extends TestCase
{
    use DatabaseTransactions;
    use InstallsAutoRefundAddon;

    private ?User $user = null;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::fake();
        $this->installAutoRefundAddon();
        $this->user = $this->makeRefundUser();
    }

    protected function tearDown(): void
    {
        $this->user = null;
        Cache::flush();

        parent::tearDown();
    }

    private function makeAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));

        $role = Role::query()->create([
            'name' => 'ar-refund-way-'.$suffix,
            'label' => 'AR Refund Way',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'ar-refund-way-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'AR Refund Way',
            'email' => 'ar-refund-way-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function makePendingApplication(int $serviceId, string $estimatedAmount): AutoRefundApplication
    {
        return $this->makeApplicationRow($this->user, $serviceId, [
            'upstream_product_id' => '9100',
            'status' => AutoRefundApplication::STATUS_PENDING_REVIEW,
            'refund_type' => 'manual',
            'channel' => AutoRefundApplication::CHANNEL_LOCAL,
            'active_service_id' => $serviceId,
            'reason' => '退款方式选择测试',
            'estimated_amount' => $estimatedAmount,
            'submitted_at' => now(),
        ]);
    }

    /**
     * 测试环境没有安装任何声明 refund 能力的网关插件，
     * 所以 `auto` 必须回退到余额——这正是「原路优先但不劣化」的护栏。
     */
    public function test_auto_method_falls_back_to_balance_when_gateway_cannot_refund(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $balanceBefore = (float) $this->user->fresh()->balance;

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '100.00',
        ])->assertOk();

        $application->refresh();
        $meta = (array) ($application->response_meta ?? []);

        $this->assertSame('balance', (string) ($meta['settle']['refund_method'] ?? ''));
        $this->assertFalse((bool) ($meta['settle']['original_supported'] ?? true));
        $this->assertSame(AutoRefundApplication::STATUS_SETTLED, (string) $application->status);
        // 余额确实增加了：回退不是空话
        $this->assertSame($balanceBefore + 100.0, (float) $this->user->fresh()->balance);
    }

    public function test_explicit_balance_is_always_balance(): void
    {
        $this->installAutoRefundAddon(true, ['settle_refund_method' => 'balance']);

        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '100.00',
        ])->assertOk();

        $application->refresh();
        $meta = (array) ($application->response_meta ?? []);

        $this->assertSame('balance', (string) ($meta['settle']['refund_method'] ?? ''));
    }

    /**
     * 强制原路而网关不支持：必须在动账之前拒绝。
     * 结算失败后台账留在待审核、余额不动、闸门不动。
     */
    public function test_forced_original_rejects_before_touching_money_when_gateway_cannot_refund(): void
    {
        $this->installAutoRefundAddon(true, ['settle_refund_method' => 'original']);

        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $balanceBefore = (float) $this->user->fresh()->balance;

        $response = $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '100.00',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->assertStringContainsString('原路', (string) $response->json('message'), '拒绝原因必须说明是原路能力不足');

        $application->refresh();
        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, (string) $application->status);
        $this->assertNull($application->settled_amount);
        $this->assertSame($balanceBefore, (float) $this->user->fresh()->balance);
    }

    public function test_settings_defaults_to_auto_for_unknown_value(): void
    {
        $this->installAutoRefundAddon(true, ['settle_refund_method' => 'nonsense']);

        $settings = $this->app->make(AutoRefundSettings::class);
        $this->assertSame('auto', $settings->settleRefundMethod());
    }

    public function test_settings_reads_explicit_balance(): void
    {
        $this->installAutoRefundAddon(true, ['settle_refund_method' => 'balance']);

        $settings = $this->app->make(AutoRefundSettings::class);
        $this->assertSame('balance', $settings->settleRefundMethod());
    }

    /**
     * 守护测试假设：夹具确实是网关支付（否则「网关不支持原路」的回退断言
     * 就覆盖不到真实分支，变成在测余额支付的平凡情形）。
     */
    public function test_service_fixture_payment_is_gateway_based(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);

        // payments 表没有 gateway 列，实际列名是 gateway_key（gateway 是模型映射属性）
        $payment = Payment::query()
            ->where('order_id', (int) $fixture['order']->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($payment, '夹具应创建网关支付记录');
        $this->assertNotSame('balance', (string) $payment->gateway_key, '夹具应是网关支付，否则原路相关测试覆盖不到真实分支');
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->status);
    }
}
