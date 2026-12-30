<?php

declare(strict_types=1);

namespace App\Services\Admin\V2;

use App\Exceptions\BusinessException;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Services\Ticket\TicketService;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminTicketActionV2Service
{
    public function __construct(
        private readonly TicketService $tickets,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function close(Ticket $ticket): array
    {
        $this->tickets->staffClose($ticket);
        $ticket = $ticket->refresh();

        return [
            'id' => (int) $ticket->id,
            'status' => 'completed',
            'message' => '工单已关闭',
            'detail' => [
                'type' => 'closure',
                'ticket' => [
                    'id' => (int) $ticket->id,
                    'status' => (int) $ticket->status,
                    'close_reason' => $ticket->close_reason,
                ],
            ],
        ];
    }

    /**
     * 批量关闭工单。
     *
     * 每张工单各自一个事务（沿用单张关闭的行锁逻辑），某一张失败不影响其它：
     * 返回逐张结果，由调用方告诉管理员哪些成功、哪些被跳过、哪些失败。
     * 已关闭的工单跳过而不是报错（多选时混进已关闭的不该让整批失败），不存在的单独列出。
     *
     * @param  list<int>  $ticketIds
     * @return array<string, mixed>
     */
    public function batchClose(array $ticketIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ticketIds), static fn (int $id): bool => $id > 0)));
        $tickets = Ticket::query()->whereIn('id', $ids)->get()->keyBy('id');

        $closedIds = [];
        $alreadyClosedIds = [];
        $notFoundIds = [];
        $failed = [];

        foreach ($ids as $id) {
            $ticket = $tickets->get($id);

            if (! $ticket instanceof Ticket) {
                $notFoundIds[] = $id;

                continue;
            }

            if ((int) $ticket->status === TicketService::STATUS_CLOSED) {
                $alreadyClosedIds[] = $id;

                continue;
            }

            try {
                if ($this->tickets->staffClose($ticket)) {
                    $closedIds[] = $id;
                } else {
                    // 行锁内重读发现已被并发关闭：本次未做附件处理，也不计入本批成功数。
                    $alreadyClosedIds[] = $id;
                }
            } catch (BusinessException $exception) {
                if ((int) Ticket::query()->whereKey($id)->value('status') === TicketService::STATUS_CLOSED) {
                    $alreadyClosedIds[] = $id;
                } else {
                    $failed[] = ['id' => $id, 'message' => $exception->getMessage()];
                }
            } catch (Throwable $exception) {
                // 内部错误不把异常文本给管理员，只记日志；其它工单继续处理
                Log::error('[工单批量关闭] 关闭失败', [
                    'ticket_id' => $id,
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);
                $failed[] = ['id' => $id, 'message' => '关闭失败，请稍后重试'];
            }
        }

        return [
            'status' => 'completed',
            'message' => sprintf('已关闭 %d 张工单', count($closedIds)),
            'detail' => [
                'type' => 'batch_closure',
                'requested' => count($ids),
                'closed_ids' => $closedIds,
                'already_closed_ids' => $alreadyClosedIds,
                'not_found_ids' => $notFoundIds,
                'failed' => $failed,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function reopen(Ticket $ticket, string $operatorType = 'admin'): array
    {
        $ticket = $this->tickets->reopen($ticket, ['operator_type' => $operatorType]);
        $ticket = $ticket->fresh() ?? $ticket;

        return [
            'id' => (int) $ticket->id,
            'status' => 'completed',
            'message' => '工单已重新开启',
            'detail' => [
                'type' => 'reopen',
                'ticket' => [
                    'id' => (int) $ticket->id,
                    'status' => (int) $ticket->status,
                    'close_reason' => $ticket->close_reason,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function assign(Ticket $ticket, int $assigneeId): array
    {
        $ticket = $this->tickets->assign($ticket, $assigneeId)
            ->load('assignee:id,username,nickname');
        $assignee = $ticket->assignee;

        return [
            'id' => (int) $ticket->id,
            'status' => 'completed',
            'message' => '指派成功',
            'detail' => [
                'type' => 'assignment',
                'ticket' => [
                    'id' => (int) $ticket->id,
                    'assignee_id' => $ticket->assignee_id ? (int) $ticket->assignee_id : null,
                ],
                'assignee' => $assignee ? [
                    'id' => (int) $assignee->id,
                    'username' => (string) $assignee->username,
                    'nickname' => (string) ($assignee->nickname ?? ''),
                ] : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function recallReply(Ticket $ticket, int $replyId, int $operatorId): array
    {
        $this->tickets->recallReply($ticket, $replyId, $operatorId, true);
        $reply = TicketReply::query()->find($replyId);

        return [
            'id' => $replyId,
            'status' => 'completed',
            'message' => '消息已撤回',
            'detail' => [
                'type' => 'recall',
                'ticket_id' => (int) $ticket->id,
                'reply' => [
                    'id' => $replyId,
                    'recalled' => $reply instanceof TicketReply && $reply->recalled_at !== null,
                ],
            ],
        ];
    }
}
