<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceApplicationStatus;
use App\Constants\InvoiceKind;
use App\Constants\InvoiceStatus;
use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\EnterpriseVerification;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceTitle;
use App\Models\Role;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Services\Finance\AdminTaxInvoiceService;
use App\Services\Finance\TaxInvoiceService;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 税务发票体系的行为契约。
 *
 * 重点覆盖资金与税务红线，而不是只测「能创建」：
 * 1. 金额服务端重算，客户端传什么都不能影响开票金额；
 * 2. 同一账单不能开两次票（并发也必须挡住）；
 * 3. 越权：用户不能操作他人抬头/申请；
 * 4. 状态机：非法流转必须被拒绝；
 * 5. 作废不物理删除。
 */
class TaxInvoiceTest extends TestCase
{
    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdInvoiceIds = [];

    /** @var list<array{admin: int, role: int}> */
    private array $createdAdmins = [];

    protected function tearDown(): void
    {
        // 按外键依赖顺序清理：items → tax_invoices → applications → titles → invoices → users
        $applicationIds = InvoiceApplication::query()
            ->whereIn('user_id', $this->createdUserIds)
            ->pluck('id')
            ->all();

        if ($applicationIds !== []) {
            DB::table('invoice_application_items')->whereIn('application_id', $applicationIds)->delete();
            DB::table('tax_invoices')->whereIn('application_id', $applicationIds)->delete();
            DB::table('invoice_applications')->whereIn('id', $applicationIds)->delete();
        }

        if ($this->createdUserIds !== []) {
            DB::table('invoice_titles')->whereIn('user_id', $this->createdUserIds)->delete();
        }

        if ($this->createdInvoiceIds !== []) {
            DB::table('invoices')->whereIn('id', $this->createdInvoiceIds)->delete();
        }

        if ($this->createdUserIds !== []) {
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
        }

        foreach ($this->createdAdmins as $created) {
            DB::table('admin_users')->where('id', $created['admin'])->delete();
            DB::table('roles')->where('id', $created['role'])->delete();
        }

        parent::tearDown();
    }

    public function test_available_invoices_excludes_unpaid_and_refunded(): void
    {
        $user = $this->createUser();

        $paid = $this->createInvoice($user, 100.00, InvoiceStatus::PAID, 'new');
        $this->createInvoice($user, 50.00, InvoiceStatus::UNPAID, 'new');
        $this->createInvoice($user, 30.00, InvoiceStatus::PAID, 'refund');

        $result = app(TaxInvoiceService::class)->availableInvoices($user);

        $ids = array_column($result['list'], 'id');

        $this->assertContains((int) $paid->id, $ids, '已支付的普通账单应可开票');
        $this->assertCount(1, $ids, '未付账单与退款账单都不应出现');
        $this->assertSame('100.00', $result['total_amount']);
    }

    public function test_apply_recalculates_amount_from_server_side(): void
    {
        $user = $this->createUser(true);
        $title = $this->createTitle($user);
        $invoice = $this->createInvoice($user, 88.88, InvoiceStatus::PAID, 'new');

        // 客户端传一个虚假金额，服务层必须忽略它，只认账单实付
        $application = app(TaxInvoiceService::class)->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
            'amount' => '0.01',
        ]);

        $this->assertSame('88.88', (string) $application->amount, '开票金额必须由服务端按账单实付重算');
        $this->assertSame(InvoiceApplicationStatus::PENDING, (string) $application->status);
    }

    public function test_same_invoice_cannot_be_applied_twice(): void
    {
        $user = $this->createUser(true);
        $title = $this->createTitle($user);
        $invoice = $this->createInvoice($user, 100.00, InvoiceStatus::PAID, 'new');

        $service = app(TaxInvoiceService::class);

        $service->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);

        // 第二次提交同一账单必须被拒：发票开出去只能红冲，不能重开
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/已提交开票申请/');

        $service->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);
    }

    public function test_rejected_application_releases_invoice_for_reapply(): void
    {
        $user = $this->createUser(true);
        $title = $this->createTitle($user);
        $invoice = $this->createInvoice($user, 100.00, InvoiceStatus::PAID, 'new');

        $service = app(TaxInvoiceService::class);

        $application = $service->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);

        // 驳回后该账单应重新出现在可开票列表里，也能再次申请
        app(AdminTaxInvoiceService::class)->reject(
            (int) $application->id,
            (int) $this->createAdmin([AdminPermissions::INVOICE_MANAGE])->id,
            '信息有误，请重新提交'
        );

        $available = $service->availableInvoices($user);
        $this->assertContains((int) $invoice->id, array_column($available['list'], 'id'));

        $second = $service->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);

        $this->assertNotSame((int) $application->id, (int) $second->id);
    }

    public function test_cannot_apply_for_other_users_invoice(): void
    {
        $owner = $this->createUser();
        $attacker = $this->createUser();
        $title = $this->createTitle($attacker);
        $invoice = $this->createInvoice($owner, 100.00, InvoiceStatus::PAID, 'new');

        // 越权：用自己的抬头去开别人的账单，必须被拒
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/不存在或不属于当前账号/');

        app(TaxInvoiceService::class)->apply($attacker, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);
    }

    public function test_cannot_use_other_users_title(): void
    {
        $owner = $this->createUser();
        $attacker = $this->createUser();
        $ownerTitle = $this->createTitle($owner);
        $invoice = $this->createInvoice($attacker, 100.00, InvoiceStatus::PAID, 'new');

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/发票抬头不存在/');

        app(TaxInvoiceService::class)->apply($attacker, [
            'invoice_title_id' => (int) $ownerTitle->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);
    }

    public function test_special_invoice_requires_full_title(): void
    {
        $user = $this->createUser(true);
        // 只填了名称和税号，缺开户行/账号/地址/电话
        $title = $this->createTitle($user, [
            'bank_name' => '',
            'bank_account' => '',
            'registered_address' => '',
            'registered_phone' => '',
        ]);
        $invoice = $this->createInvoice($user, 100.00, InvoiceStatus::PAID, 'new');

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/抬头信息不完整/');

        app(TaxInvoiceService::class)->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::SPECIAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);
    }

    public function test_state_machine_rejects_issue_before_approve(): void
    {
        $user = $this->createUser();
        $title = $this->createTitle($user);
        $invoice = $this->createInvoice($user, 100.00, InvoiceStatus::PAID, 'new');

        $application = app(TaxInvoiceService::class)->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);

        // 未审核直接开具必须被拒（状态机不允许 pending → issued）
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/不允许开具/');

        app(AdminTaxInvoiceService::class)->issue(
            (int) $application->id,
            (int) $this->createAdmin([AdminPermissions::INVOICE_MANAGE])->id,
            ['tax_invoice_no' => '12345678']
        );
    }

    public function test_full_flow_pending_to_issued(): void
    {
        $user = $this->createUser(true);
        $title = $this->createTitle($user);
        $invoice = $this->createInvoice($user, 66.00, InvoiceStatus::PAID, 'new');
        $admin = $this->createAdmin([AdminPermissions::INVOICE_MANAGE]);

        $service = app(TaxInvoiceService::class);
        $adminService = app(AdminTaxInvoiceService::class);

        $application = $service->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);

        $adminService->approve((int) $application->id, (int) $admin->id);
        $taxInvoice = $adminService->issue(
            (int) $application->id,
            (int) $admin->id,
            ['tax_invoice_no' => 'TAX'.uniqid()]
        );

        $application->refresh();
        $this->assertSame(InvoiceApplicationStatus::ISSUED, (string) $application->status);
        $this->assertSame('66.00', (string) $taxInvoice->amount);
        $this->assertNotNull($application->issued_at);
    }

    public function test_duplicate_tax_invoice_no_is_rejected(): void
    {
        $admin = $this->createAdmin([AdminPermissions::INVOICE_MANAGE]);
        $adminService = app(AdminTaxInvoiceService::class);
        $service = app(TaxInvoiceService::class);

        $firstUser = $this->createUser(true);
        $firstTitle = $this->createTitle($firstUser);
        $firstInvoice = $this->createInvoice($firstUser, 10.00, InvoiceStatus::PAID, 'new');
        $firstApp = $service->apply($firstUser, [
            'invoice_title_id' => (int) $firstTitle->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $firstInvoice->id],
        ]);
        $adminService->approve((int) $firstApp->id, (int) $admin->id);

        $taxNo = 'DUP'.uniqid();
        $adminService->issue((int) $firstApp->id, (int) $admin->id, ['tax_invoice_no' => $taxNo]);

        // 第二个申请用同一个发票号码必须被拒：税务号码重复无法接受
        $secondUser = $this->createUser();
        $secondTitle = $this->createTitle($secondUser);
        $secondInvoice = $this->createInvoice($secondUser, 20.00, InvoiceStatus::PAID, 'new');
        $secondApp = $service->apply($secondUser, [
            'invoice_title_id' => (int) $secondTitle->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $secondInvoice->id],
        ]);
        $adminService->approve((int) $secondApp->id, (int) $admin->id);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/发票号码已存在/');

        $adminService->issue((int) $secondApp->id, (int) $admin->id, ['tax_invoice_no' => $taxNo]);
    }

    public function test_void_keeps_record_and_marks_status(): void
    {
        $user = $this->createUser(true);
        $title = $this->createTitle($user);
        $invoice = $this->createInvoice($user, 50.00, InvoiceStatus::PAID, 'new');
        $admin = $this->createAdmin([AdminPermissions::INVOICE_MANAGE]);

        $service = app(TaxInvoiceService::class);
        $adminService = app(AdminTaxInvoiceService::class);

        $application = $service->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);
        $adminService->approve((int) $application->id, (int) $admin->id);
        $taxInvoice = $adminService->issue(
            (int) $application->id,
            (int) $admin->id,
            ['tax_invoice_no' => 'VOID'.uniqid()]
        );

        $adminService->voidTaxInvoice((int) $taxInvoice->id, (int) $admin->id, '开票信息填错');

        // 作废不物理删除：记录仍在，只是状态变了
        $reloaded = TaxInvoice::query()->find((int) $taxInvoice->id);
        $this->assertNotNull($reloaded, '作废后记录必须保留');
        $this->assertSame(TaxInvoice::STATUS_VOIDED, (string) $reloaded->status);
        $this->assertNotNull($reloaded->voided_at);
        $this->assertSame('开票信息填错', (string) $reloaded->void_reason);
    }

    public function test_user_cancel_only_allowed_when_pending(): void
    {
        $user = $this->createUser(true);
        $title = $this->createTitle($user);
        $invoice = $this->createInvoice($user, 70.00, InvoiceStatus::PAID, 'new');
        $admin = $this->createAdmin([AdminPermissions::INVOICE_MANAGE]);

        $service = app(TaxInvoiceService::class);
        $adminService = app(AdminTaxInvoiceService::class);

        $application = $service->apply($user, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);

        // 已审核后不允许用户取消：只能走作废或客服处理
        $adminService->approve((int) $application->id, (int) $admin->id);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/不允许取消/');

        $service->cancel($user, (int) $application->id);
    }

    public function test_title_missing_fields_detects_company_tax_no(): void
    {
        $user = $this->createUser();
        $title = $this->createTitle($user, ['tax_no' => '']);

        $missing = $title->missingFieldsFor(InvoiceKind::NORMAL);

        $this->assertContains('纳税人识别号', $missing);
    }

    public function test_first_title_becomes_default_automatically(): void
    {
        $user = $this->createUser();

        // 用户第一个抬头自动设为默认：否则开票页默认选不中任何抬头
        $title = app(TaxInvoiceService::class)->createTitle($user, [
            'title_type' => InvoiceTitle::TYPE_COMPANY,
            'company_name' => '测试公司',
            'tax_no' => '91330100MA2ABCDE12',
        ]);

        $this->assertTrue((bool) $title->is_default);
    }

    public function test_setting_new_default_clears_old_one(): void
    {
        $user = $this->createUser();
        $service = app(TaxInvoiceService::class);

        $first = $service->createTitle($user, [
            'title_type' => InvoiceTitle::TYPE_COMPANY,
            'company_name' => '第一公司',
            'tax_no' => '91330100MA2ABCDE12',
        ]);

        $second = $service->createTitle($user, [
            'title_type' => InvoiceTitle::TYPE_COMPANY,
            'company_name' => '第二公司',
            'tax_no' => '91330100MA2ABCDE34',
            'is_default' => true,
        ]);

        // 默认抬头必须唯一
        $this->assertFalse((bool) $first->fresh()->is_default);
        $this->assertTrue((bool) $second->fresh()->is_default);
    }

    public function test_client_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/v2/client/tax-invoices/available-invoices')->assertStatus(401);
    }

    public function test_client_cannot_read_other_users_application(): void
    {
        $owner = $this->createUser();
        $attacker = $this->createUser();
        $title = $this->createTitle($owner);
        $invoice = $this->createInvoice($owner, 40.00, InvoiceStatus::PAID, 'new');

        $application = app(TaxInvoiceService::class)->apply($owner, [
            'invoice_title_id' => (int) $title->id,
            'invoice_kind' => InvoiceKind::NORMAL,
            'invoice_ids' => [(int) $invoice->id],
        ]);

        Sanctum::actingAs($attacker);

        // 越权读详情必须 404（不暴露「存在但不属于你」）
        $this->getJson('/api/v2/client/tax-invoices/applications/'.$application->id)
            ->assertStatus(404);
    }

    public function test_admin_endpoints_require_invoice_manage_permission(): void
    {
        // 只有 invoice.list 的账号不能操作开票（开具会产生税务票据）
        Sanctum::actingAs($this->createAdmin([AdminPermissions::INVOICE_LIST]));

        $this->getJson('/api/v2/admin/tax-invoices/applications')->assertStatus(403);
    }

    /**
     * 建测试用户。
     *
     * $enterpriseVerified 为 true 时同时建一条已通过的企业实名：
     * 企业抬头的开票申请会先检查 isEnterpriseVerified()，未认证时
     * 直接抛「企业抬头需要先完成企业实名认证」，走不到金额重算、
     * 重复申请、作废等目标断言。
     *
     * 默认 false：越权与个人抬头用例不需要这条记录，
     * 建了反而掩盖「个人抬头不该要求企业认证」这条语义。
     */
    private function createUser(bool $enterpriseVerified = false): User
    {
        $suffix = bin2hex(random_bytes(4));

        $user = User::query()->create([
            'email' => 'tax-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'nickname' => 'Tax Test',
            'status' => 1,
        ]);

        $this->createdUserIds[] = (int) $user->id;

        if ($enterpriseVerified) {
            EnterpriseVerification::query()->create([
                'user_id' => (int) $user->id,
                'company_name' => '开票测试企业'.$user->id,
                'credit_code' => str_pad((string) (200000000000000000 + (int) $user->id), 18, '0', STR_PAD_LEFT),
                'legal_person' => '测试法人',
                'legal_person_id' => '110101199001011234',
                'contact_name' => '测试联系人',
                'contact_phone' => '13800000000',
                'status' => EnterpriseVerification::STATUS_APPROVED,
                'reviewed_at' => now(),
                'verified_at' => now(),
            ]);

            // 企业客户的下单/开票链路都看 users 上的实名标记
            $user->forceFill(['is_verified' => 1, 'verification_status' => 2])->save();
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createTitle(User $user, array $overrides = []): InvoiceTitle
    {
        $suffix = bin2hex(random_bytes(3));

        return InvoiceTitle::query()->create(array_merge([
            'user_id' => (int) $user->id,
            'title_type' => InvoiceTitle::TYPE_COMPANY,
            'company_name' => '测试公司'.$suffix,
            'tax_no' => '91330100MA2'.strtoupper($suffix),
            'bank_name' => '招商银行杭州分行',
            'bank_account' => '571900123456789',
            'registered_address' => '杭州市西湖区文三路 100 号',
            'registered_phone' => '0571-88888888',
            'receiver_email' => 'finance-'.$suffix.'@example.test',
            'is_default' => true,
        ], $overrides));
    }

    private function createInvoice(User $user, float $amount, int $status, string $type): Invoice
    {
        $invoice = Invoice::query()->create([
            'invoice_no' => 'INV'.now()->format('YmdHis').bin2hex(random_bytes(3)),
            'user_id' => (int) $user->id,
            'type' => $type,
            'amount' => number_format($amount, 2, '.', ''),
            'paid_amount' => number_format($amount, 2, '.', ''),
            'currency' => 'CNY',
            'status' => $status,
            'paid_at' => $status === InvoiceStatus::PAID ? now() : null,
            'due_date' => now()->addDays(7)->toDateString(),
        ]);

        $this->createdInvoiceIds[] = (int) $invoice->id;

        return $invoice;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));

        $role = Role::query()->create([
            'name' => 'tax-invoice-'.$suffix,
            'label' => 'Tax Invoice Test',
            'permissions' => $permissions,
        ]);

        $admin = AdminUser::query()->create([
            'username' => 'tax-invoice-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);

        $this->createdAdmins[] = ['admin' => (int) $admin->id, 'role' => (int) $role->id];

        return $admin;
    }
}
