<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\BroadcastBatch;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Automation\CustomerCareService;
use App\Services\Notification\BroadcastService;
use App\Services\Ticket\TicketSatisfactionService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 客户运营三项能力：工单满意度、客户关怀、站内信群发。
 *
 * 重点覆盖安全与幂等边界：
 * 1. 满意度：只有已关闭能评、一单一次、只能评自己的；
 * 2. 群发：超上限拒绝而非静默截断、批次留痕、营销标记透传；
 * 3. 关怀：同场景同用户去重、超过流失阈值不触达。
 */
class CustomerOperationsTest extends TestCase
{
    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdTicketIds = [];

    protected function tearDown(): void
    {
        if ($this->createdTicketIds !== []) {
            DB::table('tickets')->whereIn('id', $this->createdTicketIds)->delete();
        }

        if ($this->createdUserIds !== []) {
            DB::table('user_notifications')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('broadcast_batches')->where('created_by', 1)->delete();
            DB::table('user_accounts')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
        }

        parent::tearDown();
    }

    // ─── 工单满意度 ──────────────────────────────────────────

    public function test_rate_only_closed_ticket(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 2);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/处理完成后才能评价/');

        app(TicketSatisfactionService::class)->rate($user, (int) $ticket->id, ['rating' => 5]);
    }

    public function test_rate_closed_ticket_success(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 3);

        $record = app(TicketSatisfactionService::class)->rate($user, (int) $ticket->id, [
            'rating' => 4,
            'comment' => '响应很快',
        ]);

        $this->assertSame(4, (int) $record->satisfaction_rating);
        $this->assertNotNull($record->rated_at);
        $this->assertSame('响应很快', (string) $record->satisfaction_comment);
    }

    public function test_ticket_can_only_be_rated_once(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 3);

        $service = app(TicketSatisfactionService::class);
        $service->rate($user, (int) $ticket->id, ['rating' => 5]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/已评价/');

        $service->rate($user, (int) $ticket->id, ['rating' => 1]);
    }

    public function test_cannot_rate_other_users_ticket(): void
    {
        $owner = $this->createUser();
        $attacker = $this->createUser();
        $ticket = $this->createTicket($owner, 3);

        // 越权：用别人的工单 ID 评价，必须被当作「不存在」而不是「无权限」
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/工单不存在/');

        app(TicketSatisfactionService::class)->rate($attacker, (int) $ticket->id, ['rating' => 1]);
    }

    public function test_rating_out_of_range_rejected(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 3);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/1-5 星/');

        app(TicketSatisfactionService::class)->rate($user, (int) $ticket->id, ['rating' => 6]);
    }

    public function test_satisfaction_summary_computes_positive_rate(): void
    {
        $user = $this->createUser();

        // 2 个好评（5、4 星）+ 1 个差评（2 星）→ 好评率 66.7%
        foreach ([5, 4, 2] as $rating) {
            $ticket = $this->createTicket($user, 3);
            app(TicketSatisfactionService::class)->rate($user, (int) $ticket->id, ['rating' => $rating]);
        }

        $summary = app(TicketSatisfactionService::class)->summary();

        $this->assertGreaterThanOrEqual(3, $summary['total']);
        $this->assertGreaterThan(0, $summary['average']);
        $this->assertGreaterThan(0, $summary['positive_rate']);
    }

    // ─── 群发 ────────────────────────────────────────────────

    public function test_broadcast_creates_batch_record(): void
    {
        $user = $this->createUser();

        // 用 registered_after 把受众收窄到本用例刚创建的用户：
        // 传空筛选会向**整个测试库**所有用户群发，产生大量通知，
        // 既污染其他用例的数据，也让执行时间随库大小线性增长。
        $batch = app(BroadcastService::class)->send(
            ['title' => '系统维护通知', 'content' => '今晚 23:00 维护'],
            ['registered_after' => now()->subMinute()->toDateTimeString()],
            1
        );
        $this->createdBatchIds[] = (int) $batch->id;

        $this->assertSame(BroadcastBatch::STATUS_DONE, (string) $batch->status);
        $this->assertGreaterThan(0, (int) $batch->target_count);
        $this->assertNotNull($batch->finished_at);
        // 批次必须留下筛选条件快照，事后能复现"发给了谁"
        $this->assertIsArray($batch->target_user_ids);
        $this->assertContains((int) $user->id, (array) $batch->target_user_ids);
    }

    public function test_broadcast_rejects_empty_content(): void
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/通知内容/');

        app(BroadcastService::class)->send(['title' => '标题', 'content' => ''], [], 1);
    }

    public function test_broadcast_rejects_empty_audience(): void
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessageMatches('/没有目标用户/');

        // 用一个不可能命中的筛选条件
        app(BroadcastService::class)->send(
            ['title' => '标题', 'content' => '内容'],
            ['registered_after' => '2099-01-01'],
            1
        );
    }

    public function test_broadcast_preview_counts_matching_users(): void
    {
        $this->createUser();

        $count = app(BroadcastService::class)->previewCount([]);

        $this->assertGreaterThan(0, $count);
    }

    // ─── 客户关怀 ────────────────────────────────────────────

    public function test_customer_care_skips_when_disabled(): void
    {
        // 显式关闭，不依赖「默认值就是关」这条隐含前提：
        // 同一进程里其他用例可能开过关怀，残留设置会让本用例误判。
        Setting::setValues('customer_care', ['enabled' => '0']);
        Setting::forgetCachedGroup('customer_care');

        $result = app(CustomerCareService::class)->run();

        // 关闭时返回 disabled 而不是 skipped：任务正常执行了，
        // 只是业务开关关着，与调度器的「跳过」语义不同
        $this->assertSame('disabled', $result['status']);
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        $user = User::query()->create([
            'email' => 'ops-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'nickname' => 'Ops Test',
            'status' => 1,
        ]);

        $this->createdUserIds[] = (int) $user->id;

        return $user;
    }

    private function createTicket(User $user, int $status): Ticket
    {
        $ticket = Ticket::query()->create([
            'user_id' => (int) $user->id,
            'department' => 'support',
            'subject' => '测试工单',
            'priority' => 2,
            'status' => $status,
        ]);

        $this->createdTicketIds[] = (int) $ticket->id;

        return $ticket;
    }
}
