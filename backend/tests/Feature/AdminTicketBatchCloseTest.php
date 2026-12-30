<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\User;
use App\Services\Admin\V2\AdminTicketActionV2Service;
use App\Services\Ticket\TicketService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 后台工单列表的「多选关闭」：逐张关闭、各自独立，返回逐张结果。
 */
class AdminTicketBatchCloseTest extends TestCase
{
    use DatabaseTransactions;

    private ?User $ticketUser = null;

    private function ticket(int $status = TicketService::STATUS_OPEN): int
    {
        return (int) Ticket::query()->create([
            'user_id' => $this->ticketUserId(),
            'department' => 'support',
            'subject' => 'Batch close '.bin2hex(random_bytes(4)),
            'priority' => 2,
            'status' => $status,
            'service_id' => null,
        ])->id;
    }

    private function ticketUserId(): int
    {
        if (! $this->ticketUser instanceof User) {
            $suffix = bin2hex(random_bytes(4));
            $this->ticketUser = User::query()->create([
                'email' => 'admin-ticket-batch-'.$suffix.'@example.com',
                'password' => 'Temp@123456',
                'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
                'status' => 1,
                'nickname' => 'Admin Ticket Batch '.$suffix,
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

        return (int) $this->ticketUser->id;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'admin-ticket-batch-'.$suffix,
            'label' => 'Admin Ticket Batch',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'admin-ticket-batch-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Admin Ticket Batch',
            'email' => 'admin-ticket-batch-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function batchClose(array $ids): array
    {
        return app(AdminTicketActionV2Service::class)->batchClose($ids)['detail'];
    }

    public function test_closes_tickets_in_every_open_state_with_admin_reason(): void
    {
        $open = $this->ticket(TicketService::STATUS_OPEN);
        $clientReply = $this->ticket(TicketService::STATUS_CLIENT_REPLY);
        $staffReply = $this->ticket(TicketService::STATUS_STAFF_REPLY);

        $detail = $this->batchClose([$open, $clientReply, $staffReply]);

        $this->assertSame([$open, $clientReply, $staffReply], $detail['closed_ids']);
        $this->assertSame([], $detail['already_closed_ids']);
        $this->assertSame([], $detail['not_found_ids']);
        $this->assertSame([], $detail['failed']);
        $this->assertSame(3, $detail['requested']);

        foreach ([$open, $clientReply, $staffReply] as $id) {
            $ticket = Ticket::query()->findOrFail($id);
            $this->assertSame(TicketService::STATUS_CLOSED, (int) $ticket->status);
            $this->assertSame(TicketService::CLOSE_REASON_ADMIN, $ticket->close_reason);
        }
    }

    public function test_already_closed_tickets_are_skipped_not_failed_and_left_untouched(): void
    {
        $open = $this->ticket(TicketService::STATUS_OPEN);
        $closed = $this->ticket(TicketService::STATUS_CLOSED);
        DB::table('tickets')->where('id', $closed)->update(['close_reason' => TicketService::CLOSE_REASON_CLIENT]);

        $detail = $this->batchClose([$open, $closed]);

        $this->assertSame([$open], $detail['closed_ids']);
        $this->assertSame([$closed], $detail['already_closed_ids']);
        $this->assertSame([], $detail['failed']);
        // 客户自己关的单，关闭原因不能被覆盖成 admin
        $this->assertSame(TicketService::CLOSE_REASON_CLIENT, Ticket::query()->findOrFail($closed)->close_reason);
    }

    public function test_missing_ids_are_reported_and_do_not_stop_the_batch(): void
    {
        $open = $this->ticket();
        $missingFirst = 990000000 + random_int(1, 9999999);
        $missingSecond = $missingFirst + 1;

        $detail = $this->batchClose([$missingFirst, $open, $missingSecond]);

        $this->assertSame([$open], $detail['closed_ids']);
        $this->assertSame([$missingFirst, $missingSecond], $detail['not_found_ids']);
        $this->assertSame(3, $detail['requested']);
    }

    public function test_duplicate_and_invalid_ids_are_normalised(): void
    {
        $open = $this->ticket();

        $detail = $this->batchClose([$open, $open, 0, -3]);

        $this->assertSame([$open], $detail['closed_ids']);
        $this->assertSame(1, $detail['requested']);
        $this->assertSame([], $detail['not_found_ids']);
    }

    public function test_attachments_are_soft_marked_like_a_single_close(): void
    {
        $id = $this->ticket(TicketService::STATUS_CLIENT_REPLY);
        TicketReply::query()->create([
            'ticket_id' => $id,
            'user_id' => $this->ticketUserId(),
            'content' => 'hi',
            'is_staff' => 0,
            'sender_type' => 'client',
            'sender_name' => '客户',
            'attachments' => [['path' => 'tickets/a.png', 'name' => 'a.png']],
            'created_at' => now(),
        ]);

        $this->batchClose([$id]);

        $attachments = TicketReply::query()->where('ticket_id', $id)->firstOrFail()->attachments;
        $this->assertIsArray($attachments);
        $this->assertTrue((bool) $attachments[0]['deleted'], '附件按单张关闭的规则软删标记，文件保留');
    }

    public function test_one_failing_ticket_does_not_stop_the_others(): void
    {
        $first = $this->ticket();
        $poisoned = $this->ticket();
        $last = $this->ticket();

        // 替换 TicketService：中间那张关闭时抛出内部异常，其它张只做状态写入（该测试只关心批量编排）
        $this->app->bind(TicketService::class, fn () => new class($poisoned) extends TicketService
        {
            public function __construct(private readonly int $poisonId) {}

            public function staffClose(Ticket $ticket): bool
            {
                if ((int) $ticket->id === $this->poisonId) {
                    throw new \RuntimeException('boom: secret internal detail');
                }

                $ticket->update(['status' => self::STATUS_CLOSED, 'close_reason' => self::CLOSE_REASON_ADMIN]);

                return true;
            }
        });

        $detail = app(AdminTicketActionV2Service::class)->batchClose([$first, $poisoned, $last])['detail'];

        $this->assertSame([$first, $last], $detail['closed_ids']);
        $this->assertCount(1, $detail['failed']);
        $this->assertSame($poisoned, $detail['failed'][0]['id']);
        // 内部异常文本不能泄露给管理员
        $this->assertStringNotContainsString('boom', $detail['failed'][0]['message']);
        $this->assertSame(TicketService::STATUS_OPEN, (int) Ticket::query()->findOrFail($poisoned)->status);
        $this->assertSame(TicketService::STATUS_CLOSED, (int) Ticket::query()->findOrFail($last)->status);
    }

    public function test_concurrently_closed_ticket_is_reported_as_already_closed_without_attachment_reprocess(): void
    {
        $raced = $this->ticket(TicketService::STATUS_OPEN);
        $normal = $this->ticket(TicketService::STATUS_OPEN);
        TicketReply::query()->create([
            'ticket_id' => $raced,
            'user_id' => $this->ticketUserId(),
            'content' => '并发关闭前的附件',
            'is_staff' => 0,
            'sender_type' => 'client',
            'sender_name' => '客户',
            'attachments' => [['path' => 'tickets/raced.png', 'name' => 'raced.png']],
            'created_at' => now(),
        ]);

        $real = app(TicketService::class);
        // 模拟并发：批量加载工单后、进入 staffClose 行锁前，另一请求已先把它关闭。
        $this->app->bind(TicketService::class, fn () => new class($real, $raced) extends TicketService
        {
            public function __construct(private readonly TicketService $real, private readonly int $racedId) {}

            public function staffClose(Ticket $ticket): bool
            {
                if ((int) $ticket->id === $this->racedId) {
                    Ticket::query()->whereKey($ticket->id)->update([
                        'status' => self::STATUS_CLOSED,
                        'close_reason' => self::CLOSE_REASON_CLIENT,
                    ]);
                }

                return $this->real->staffClose($ticket);
            }
        });

        $detail = app(AdminTicketActionV2Service::class)->batchClose([$raced, $normal])['detail'];

        $this->assertSame([$normal], $detail['closed_ids']);
        $this->assertSame([$raced], $detail['already_closed_ids']);
        $this->assertSame([], $detail['failed']);
        $this->assertSame(TicketService::CLOSE_REASON_CLIENT, Ticket::query()->findOrFail($raced)->close_reason);
        $this->assertSame(TicketService::CLOSE_REASON_ADMIN, Ticket::query()->findOrFail($normal)->close_reason);
        $attachments = TicketReply::query()->where('ticket_id', $raced)->firstOrFail()->attachments;
        $this->assertIsArray($attachments);
        $this->assertFalse((bool) ($attachments[0]['deleted'] ?? false), '并发已关闭的工单不得由本批再次处理附件');
    }

    public function test_replaying_batch_close_is_idempotent_and_does_not_touch_attachments_again(): void
    {
        $id = $this->ticket(TicketService::STATUS_CLIENT_REPLY);
        TicketReply::query()->create([
            'ticket_id' => $id,
            'user_id' => $this->ticketUserId(),
            'content' => '重放前的附件',
            'is_staff' => 0,
            'sender_type' => 'client',
            'sender_name' => '客户',
            'attachments' => [['path' => 'tickets/replay.png', 'name' => 'replay.png']],
            'created_at' => now(),
        ]);

        $first = app(AdminTicketActionV2Service::class)->batchClose([$id]);
        $this->assertSame([$id], $first['detail']['closed_ids']);
        $this->assertSame([], $first['detail']['already_closed_ids']);
        $firstAttachments = TicketReply::query()->where('ticket_id', $id)->firstOrFail()->attachments;
        $this->assertIsArray($firstAttachments);
        $this->assertTrue((bool) ($firstAttachments[0]['deleted'] ?? false));

        $second = app(AdminTicketActionV2Service::class)->batchClose([$id]);
        $this->assertSame([], $second['detail']['closed_ids']);
        $this->assertSame([$id], $second['detail']['already_closed_ids']);
        $this->assertSame([], $second['detail']['failed']);
        $this->assertSame($firstAttachments, TicketReply::query()->where('ticket_id', $id)->firstOrFail()->attachments);
    }

    public function test_result_message_reports_the_closed_count(): void
    {
        $a = $this->ticket();
        $b = $this->ticket();
        $closed = $this->ticket(TicketService::STATUS_CLOSED);

        $result = app(AdminTicketActionV2Service::class)->batchClose([$a, $b, $closed]);

        $this->assertSame('已关闭 2 张工单', $result['message']);
        $this->assertSame('completed', $result['status']);
    }

    public function test_batch_close_endpoint_requires_manage_permission_and_is_audited(): void
    {
        $ticket = $this->ticket();
        $url = '/api/v2/admin/tickets/closures/batch';
        $payload = ['ticket_ids' => [$ticket]];

        $this->postJson($url, $payload)
            ->assertUnauthorized()
            ->assertJsonPath('code', 40100);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::TICKET_LIST]));

        $this->postJson($url, $payload)
            ->assertForbidden()
            ->assertJsonPath('code', 40300);
        $this->assertSame(TicketService::STATUS_OPEN, (int) Ticket::query()->findOrFail($ticket)->status);

        $admin = $this->createAdmin([AdminPermissions::TICKET_MANAGE]);
        Sanctum::actingAs($admin);

        $this->postJson($url, $payload)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.message', '已关闭 1 张工单')
            ->assertJsonPath('data.detail.type', 'batch_closure')
            ->assertJsonPath('data.detail.closed_ids.0', $ticket);

        $this->assertSame(TicketService::STATUS_CLOSED, (int) Ticket::query()->findOrFail($ticket)->status);
        $this->assertTrue(DB::table('operation_logs')
            ->where('action', 'POST api/v2/admin/tickets/closures/batch')
            ->where('user_id', (int) $admin->id)
            ->exists());
    }

    public function test_batch_close_request_rejects_empty_or_more_than_one_hundred_tickets(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::TICKET_MANAGE]));
        $url = '/api/v2/admin/tickets/closures/batch';

        $this->postJson($url, ['ticket_ids' => []])
            ->assertUnprocessable()
            ->assertJsonPath('code', 42200);

        $this->postJson($url, ['ticket_ids' => range(1, 101)])
            ->assertUnprocessable()
            ->assertJsonPath('code', 42200);
    }
}
