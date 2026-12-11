<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\PaymentStatus;
use App\Models\AdminUser;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\PaymentReconciliationItem;
use App\Models\Role;
use App\Models\User;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 后台渠道对账 API 回归。
 *
 * 重点锁分页响应形状：列表走 ApiResponseBuilder::pagination（{list,total,page,page_size}），
 * 直接 success() 一个 paginator 会输出 Laravel 原生形状，前端取不到 list 就静默空表。
 * 这个错误不会抛异常，只能靠断言形状抓。
 */
class V2AdminPaymentReconciliationApiTest extends TestCase
{
    private ?User $user = null;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentReconciliationItem::query()->delete();
        PaymentReconciliation::query()->delete();
        Payment::query()->where('trace_id', 'like', 'api-test:%')->forceDelete();

        $suffix = bin2hex(random_bytes(4));
        $this->user = User::query()->create([
            'email' => 'recon-api-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'recon-api-'.$suffix,
        ]);
        $this->user->forceFill(['balance' => '0.00'])->save();
    }

    protected function tearDown(): void
    {
        PaymentReconciliationItem::query()->delete();
        PaymentReconciliation::query()->delete();
        Payment::query()->where('trace_id', 'like', 'api-test:%')->forceDelete();

        if ($this->user !== null) {
            DB::table('user_accounts')->where('user_id', (int) $this->user->id)->delete();
            $this->user->forceDelete();
            $this->user = null;
        }

        parent::tearDown();
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'recon-api-'.$suffix,
            'label' => 'Recon API',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'recon-api-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Recon API',
            'email' => 'recon-api-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    public function test_list_requires_permission(): void
    {
        $this->getJson('/api/v2/admin/finance/reconciliations')
            ->assertUnauthorized()
            ->assertJsonPath('code', 40100);

        Sanctum::actingAs($this->createAdmin([]));

        $this->getJson('/api/v2/admin/finance/reconciliations')
            ->assertForbidden()
            ->assertJsonPath('code', 40300);
    }

    public function test_list_returns_wrapped_pagination_shape(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_LIST]));

        PaymentReconciliation::query()->create([
            'gateway_key' => 'epay',
            'period_start' => '2026-12-01 00:00:00',
            'period_end' => '2026-12-10 23:59:59',
            'channel_rows' => 3,
            'local_rows' => 3,
            'matched_rows' => 2,
            'channel_only_rows' => 1,
        ]);

        $response = $this->getJson('/api/v2/admin/finance/reconciliations?page=1&page_size=10')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.page', 1)
            ->assertJsonPath('data.page_size', 10);

        // 关键：必须是 list 而不是 Laravel 原生 data
        $response->assertJsonStructure(['data' => ['list', 'total', 'page', 'page_size']]);
        $this->assertCount(1, $response->json('data.list'));
        $this->assertSame('epay', $response->json('data.list.0.gateway_key'));
    }

    public function test_import_requires_manage_permission_and_returns_summary(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_LIST]));

        $this->postJson('/api/v2/admin/finance/reconciliations', [
            'gateway_key' => 'epay',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-10',
            'content' => "商户订单号,金额\nPAY-X,10.00\n",
        ])->assertForbidden();

        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_MANAGE]));

        $payment = new Payment;
        $payment->forceFill([
            'payment_no' => 'PAY-API-1',
            'user_id' => (int) $this->user->id,
            'gateway_key' => 'epay',
            'trade_no' => 'T-API-1',
            'amount' => '10.00',
            'currency' => 'CNY',
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => '2026-12-05 10:00:00',
            'trace_id' => 'api-test:PAY-API-1',
        ])->save();

        $this->postJson('/api/v2/admin/finance/reconciliations', [
            'gateway_key' => 'epay',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-10',
            'content' => "商户订单号,交易号,金额\nPAY-API-1,T-API-1,10.00\nPAY-API-2,T-API-2,20.00\n",
            'dry_run' => false,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.channel_rows', 2)
            ->assertJsonPath('data.matched_rows', 1)
            ->assertJsonPath('data.channel_only_rows', 1);

        $this->assertSame(1, PaymentReconciliation::query()->count());
    }

    public function test_import_rejects_statement_without_header(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_MANAGE]));

        $this->postJson('/api/v2/admin/finance/reconciliations', [
            'gateway_key' => 'epay',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-10',
            'content' => "foo,bar\n1,2\n",
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_show_and_resolve_item(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_LIST, AdminPermissions::INVOICE_MANAGE]));

        $batch = PaymentReconciliation::query()->create([
            'gateway_key' => 'epay',
            'period_start' => '2026-12-01 00:00:00',
            'period_end' => '2026-12-10 23:59:59',
            'channel_rows' => 1,
            'local_rows' => 0,
            'channel_only_rows' => 1,
        ]);

        $item = PaymentReconciliationItem::query()->create([
            'reconciliation_id' => $batch->id,
            'mismatch_type' => PaymentReconciliationItem::TYPE_CHANNEL_ONLY,
            'payment_no' => 'PAY-SHOW-1',
            'channel_amount' => '10.00',
            'diff_amount' => '10.00',
        ]);

        $this->getJson('/api/v2/admin/finance/reconciliations/'.$batch->id)
            ->assertOk()
            ->assertJsonPath('data.batch.id', (int) $batch->id)
            ->assertJsonPath('data.items.0.payment_no', 'PAY-SHOW-1')
            ->assertJsonPath('data.items.0.mismatch_type_label', '渠道单边（疑似掉单）');

        $this->getJson('/api/v2/admin/finance/reconciliations/'.$batch->id.'?mismatch_type=amount_mismatch')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');

        $this->postJson('/api/v2/admin/finance/reconciliation-items/'.$item->id.'/resolve', ['note' => '已补记'])
            ->assertOk()
            ->assertJsonPath('data.id', (int) $item->id);

        $this->assertNotNull($item->fresh()->resolved_at);
    }

    public function test_show_returns_404_for_missing_batch(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_LIST]));

        $this->getJson('/api/v2/admin/finance/reconciliations/99999999')
            ->assertNotFound()
            ->assertJsonPath('code', 40400);
    }

    public function test_fee_summary_requires_report_permission(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_LIST]));

        $this->getJson('/api/v2/admin/finance/payment-fee-summary?start_date=2026-12-01&end_date=2026-12-10')
            ->assertForbidden();

        Sanctum::actingAs($this->createAdmin([AdminPermissions::FINANCE_REPORT]));

        $this->getJson('/api/v2/admin/finance/payment-fee-summary?start_date=2026-12-01&end_date=2026-12-10')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonStructure(['data' => ['period_start', 'period_end', 'gateways', 'totals']]);
    }

    public function test_options_lists_third_party_gateways(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_LIST]));

        $response = $this->getJson('/api/v2/admin/finance/reconciliation-options')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $gateways = $response->json('data.gateways');
        $this->assertIsArray($gateways);
        $this->assertNotEmpty($gateways);
        $this->assertArrayHasKey('value', $gateways[0]);
        $this->assertArrayHasKey('label', $gateways[0]);
    }
}
