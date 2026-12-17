<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Exceptions\BusinessException;
use App\Models\EnterpriseVerification;
use App\Models\Invoice;
use App\Models\TeamMember;
use App\Models\User;
use App\Models\UserAccount;
use App\Services\Auth\EnterpriseVerificationService;
use App\Services\Finance\CreditService;
use App\Services\User\TeamMemberService;
use App\Services\User\TeamScopeService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 对标魔方补齐的三项企业能力：企业实名、子账户、信用额度。
 *
 * 重点覆盖安全边界，而不是只测「能创建」：
 * 1. 企业实名：信用代码全局唯一、驳回后复用原记录、通过后同步 users 状态；
 * 2. 子账户：写操作不对成员开放、移除后立即失去可见范围、不能邀请未注册用户；
 * 3. 信用额度：超额拒绝、重复占用幂等、超额还款拒绝、额度不可低于已用。
 */
class EnterpriseCapabilitiesTest extends TestCase
{
    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdInvoiceIds = [];

    protected function tearDown(): void
    {
        if ($this->createdUserIds !== []) {
            DB::table('credit_records')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('team_members')->whereIn('owner_user_id', $this->createdUserIds)->delete();
            DB::table('team_members')->whereIn('member_user_id', $this->createdUserIds)->delete();
            DB::table('enterprise_verifications')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('user_accounts')->whereIn('user_id', $this->createdUserIds)->delete();
        }

        if ($this->createdInvoiceIds !== []) {
            DB::table('invoices')->whereIn('id', $this->createdInvoiceIds)->delete();
        }

        if ($this->createdUserIds !== []) {
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
        }

        parent::tearDown();
    }

    // ─── 企业实名 ───────────────────────────────────────────────

    public function test_enterprise_verification_submit_and_approve(): void
    {
        $user = $this->createUser();
        $service = app(EnterpriseVerificationService::class);

        $record = $service->submit($user, [
            'company_name' => '杭州测试科技有限公司',
            'credit_code' => '91330100MA2ABCDE12',
            'legal_person' => '张三',
            'legal_person_id' => '330106199001011234',
        ]);

        $this->assertSame(EnterpriseVerification::STATUS_PENDING, (string) $record->status);
        // 法人身份证号必须加密存储，不能明文落库
        $raw = DB::table('enterprise_verifications')->where('id', $record->id)->value('legal_person_id_cipher');
        $this->assertStringNotContainsString('330106199001011234', (string) $raw);

        $service->approve((int) $record->id, 1);

        $user->refresh();
        $this->assertSame(1, (int) $user->is_verified);
        $this->assertSame(2, (int) $user->verification_status);
        $this->assertTrue($service->isEnterpriseVerified($user));
    }

    public function test_credit_code_cannot_be_reused_by_another_account(): void
    {
        $first = $this->createUser();
        $second = $this->createUser();
        $service = app(EnterpriseVerificationService::class);

        $service->submit($first, [
            'company_name' => '第一公司',
            'credit_code' => '91330100MA2ABCDE99',
            'legal_person' => '张三',
            'legal_person_id' => '330106199001011234',
        ]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/已被其他账号认证/');

        $service->submit($second, [
            'company_name' => '第二公司',
            'credit_code' => '91330100MA2ABCDE99',
            'legal_person' => '李四',
            'legal_person_id' => '330106199001015678',
        ]);
    }

    public function test_rejected_verification_can_resubmit_without_key_conflict(): void
    {
        $user = $this->createUser();
        $service = app(EnterpriseVerificationService::class);

        $record = $service->submit($user, [
            'company_name' => '待驳回公司',
            'credit_code' => '91330100MA2ABCDE88',
            'legal_person' => '张三',
            'legal_person_id' => '330106199001011234',
        ]);

        $service->reject((int) $record->id, 1, '营业执照不清晰');

        // 驳回后用同一信用代码重新提交：必须复用原记录，不能撞唯一键
        $resubmitted = $service->submit($user, [
            'company_name' => '待驳回公司',
            'credit_code' => '91330100MA2ABCDE88',
            'legal_person' => '张三',
            'legal_person_id' => '330106199001011234',
        ]);

        $this->assertSame((int) $record->id, (int) $resubmitted->id, '应复用原记录');
        $this->assertSame(EnterpriseVerification::STATUS_PENDING, (string) $resubmitted->status);
    }

    public function test_approved_verification_cannot_resubmit(): void
    {
        $user = $this->createUser();
        $service = app(EnterpriseVerificationService::class);

        $record = $service->submit($user, [
            'company_name' => '已通过公司',
            'credit_code' => '91330100MA2ABCDE77',
            'legal_person' => '张三',
            'legal_person_id' => '330106199001011234',
        ]);
        $service->approve((int) $record->id, 1);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/已通过/');

        $service->submit($user, [
            'company_name' => '另一家公司',
            'credit_code' => '91330100MA2ABCDE66',
            'legal_person' => '李四',
            'legal_person_id' => '330106199001015678',
        ]);
    }

    // ─── 子账户 ─────────────────────────────────────────────────

    public function test_invite_accept_grants_visibility(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();

        $service = app(TeamMemberService::class);
        $scope = app(TeamScopeService::class);

        $result = $service->invite($owner, (string) $member->email, TeamMember::ROLE_VIEWER);

        // 未接受前成员看不到主账号资源
        $this->assertSame([(int) $member->id], $scope->visibleUserIds($member));

        $service->accept($member, $result['invite_token']);

        $this->assertContains((int) $owner->id, $scope->visibleUserIds($member));
        $this->assertTrue($scope->canAccessOwner($member, (int) $owner->id));
    }

    public function test_cannot_invite_unregistered_email(): void
    {
        $owner = $this->createUser();

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/尚未注册/');

        app(TeamMemberService::class)->invite($owner, 'not-exists-'.bin2hex(random_bytes(4)).'@example.test');
    }

    public function test_viewer_role_cannot_operate(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();

        $service = app(TeamMemberService::class);
        $scope = app(TeamScopeService::class);

        $result = $service->invite($owner, (string) $member->email, TeamMember::ROLE_VIEWER);
        $service->accept($member, $result['invite_token']);

        // 只读角色可以查看
        $scope->assertCanOperate($member, (int) $owner->id, 'service.view');

        // 但不能操作资源，更不能动钱
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/无权执行该操作/');
        $scope->assertCanOperate($member, (int) $owner->id, 'service.operate');
    }

    public function test_member_cannot_operate_money_even_as_admin(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();

        $service = app(TeamMemberService::class);
        $scope = app(TeamScopeService::class);

        $result = $service->invite($owner, (string) $member->email, TeamMember::ROLE_ADMIN);
        $service->accept($member, $result['invite_token']);

        // 即便是团队管理员，也不在任何角色的动作集里包含支付/退款
        $this->expectException(BusinessException::class);
        $scope->assertCanOperate($member, (int) $owner->id, 'payment.pay');
    }

    public function test_removal_revokes_visibility_immediately(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();

        $service = app(TeamMemberService::class);
        $scope = app(TeamScopeService::class);

        $result = $service->invite($owner, (string) $member->email, TeamMember::ROLE_VIEWER);
        $service->accept($member, $result['invite_token']);

        $this->assertContains((int) $owner->id, $scope->visibleUserIds($member));

        $service->remove($owner, (int) $result['member']->id);

        // 移除后必须立即失效，不能等缓存过期
        $this->assertSame([(int) $member->id], $scope->visibleUserIds($member));
        $this->assertFalse($scope->canAccessOwner($member, (int) $owner->id));
    }

    public function test_owner_can_operate_own_resources(): void
    {
        $owner = $this->createUser();

        // 主账号对自己的资源有完整权限，不应被团队逻辑影响
        app(TeamScopeService::class)->assertCanOperate($owner, (int) $owner->id, 'payment.pay');

        $this->assertTrue(true);
    }

    // ─── 信用额度 ───────────────────────────────────────────────

    public function test_credit_consume_and_status(): void
    {
        $user = $this->createUser();
        $this->grantCredit($user, '1000.00');
        $invoice = $this->createInvoice($user, '300.00');

        $service = app(CreditService::class);

        $service->consumeForInvoice($user, $invoice);

        $status = $service->statusFor($user);
        $this->assertSame('1000.00', $status['limit']);
        $this->assertSame('300.00', $status['used']);
        $this->assertSame('700.00', $status['available']);
        $this->assertTrue($status['enabled']);
    }

    public function test_credit_rejects_over_limit(): void
    {
        $user = $this->createUser();
        $this->grantCredit($user, '100.00');
        $invoice = $this->createInvoice($user, '300.00');

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/信用额度不足/');

        app(CreditService::class)->consumeForInvoice($user, $invoice);
    }

    public function test_credit_consume_is_idempotent_per_invoice(): void
    {
        $user = $this->createUser();
        $this->grantCredit($user, '1000.00');
        $invoice = $this->createInvoice($user, '200.00');

        $service = app(CreditService::class);
        $service->consumeForInvoice($user, $invoice);

        // 同一账单重复占用必须被拒，否则重试会把额度扣两次
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/已使用信用额度/');

        $service->consumeForInvoice($user, $invoice);
    }

    public function test_credit_repay_restores_available(): void
    {
        $user = $this->createUser();
        $this->grantCredit($user, '1000.00');
        $invoice = $this->createInvoice($user, '400.00');

        $service = app(CreditService::class);
        $service->consumeForInvoice($user, $invoice);
        $service->repay($user, '400.00', (int) $invoice->id);

        $status = $service->statusFor($user);
        $this->assertSame('0.00', $status['used']);
        $this->assertSame('1000.00', $status['available']);
    }

    public function test_credit_repay_cannot_exceed_used(): void
    {
        $user = $this->createUser();
        $this->grantCredit($user, '1000.00');
        $invoice = $this->createInvoice($user, '100.00');

        $service = app(CreditService::class);
        $service->consumeForInvoice($user, $invoice);

        // 超额还款会让已用额度变负，等价于凭空生成可用额度，必须拒绝
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/超过待还额度/');

        $service->repay($user, '500.00');
    }

    public function test_credit_limit_cannot_be_lower_than_used(): void
    {
        $user = $this->createUser();
        $this->grantCredit($user, '1000.00');
        $invoice = $this->createInvoice($user, '600.00');

        $service = app(CreditService::class);
        $service->consumeForInvoice($user, $invoice);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/不能低于已用额度/');

        $service->adjustLimit($user, '100.00', 'admin');
    }

    public function test_credit_disabled_when_limit_is_zero(): void
    {
        $user = $this->createUser();

        $status = app(CreditService::class)->statusFor($user);

        // 额度为 0 视为未开通：不能让所有用户默认都能赊账
        $this->assertFalse($status['enabled']);
        $this->assertSame('0.00', $status['available']);
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        $user = User::query()->create([
            'email' => 'ent-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'nickname' => 'Ent Test',
            'status' => 1,
        ]);

        $this->createdUserIds[] = (int) $user->id;

        return $user;
    }

    /**
     * 授予信用额度。
     *
     * 必须同时建一条已通过的企业认证：consumeForInvoice() 会先检查
     * isEnterpriseVerified()，未认证时直接抛「信用额度仅对企业客户开放」，
     * 根本走不到额度校验——六个消费相关用例会全部卡在这里。
     *
     * 这里不放宽生产校验（那是安全边界），只是把夹具补完整。
     */
    private function grantCredit(User $user, string $limit): void
    {
        UserAccount::query()->updateOrCreate(
            ['user_id' => (int) $user->id],
            ['credit_limit' => $limit]
        );

        $this->grantEnterpriseVerification($user);
    }

    /**
     * 为用户建一条已通过的企业实名记录。
     *
     * 信用代码全局唯一，用 user_id 派生后缀避免多用户撞键。
     * 清理由 tearDown 按 user_id 统一处理（enterprise_verifications 已在那份清单里）。
     */
    private function grantEnterpriseVerification(User $user): EnterpriseVerification
    {
        return EnterpriseVerification::query()->updateOrCreate(
            ['user_id' => (int) $user->id],
            [
                'company_name' => '信用测试企业'.$user->id,
                'credit_code' => str_pad((string) (100000000000000000 + (int) $user->id), 18, '0', STR_PAD_LEFT),
                'legal_person' => '测试法人',
                'legal_person_id' => '110101199001011234',
                'contact_name' => '测试联系人',
                'contact_phone' => '13800000000',
                'status' => EnterpriseVerification::STATUS_APPROVED,
                'reviewed_at' => now(),
                'verified_at' => now(),
            ]
        );
    }

    private function createInvoice(User $user, string $amount): Invoice
    {
        $invoice = Invoice::query()->create([
            'invoice_no' => 'CR'.now()->format('YmdHis').bin2hex(random_bytes(3)),
            'user_id' => (int) $user->id,
            'type' => 'new',
            'amount' => $amount,
            'paid_amount' => '0.00',
            'currency' => 'CNY',
            'status' => InvoiceStatus::UNPAID,
            'due_date' => now()->addDays(7)->toDateString(),
        ]);

        $this->createdInvoiceIds[] = (int) $invoice->id;

        return $invoice;
    }
}
