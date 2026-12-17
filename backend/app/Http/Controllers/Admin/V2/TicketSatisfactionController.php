<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Services\Ticket\TicketSatisfactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端工单满意度统计。
 *
 * 权限用 ticket.list：只是看统计，与工单列表同权限即可。
 */
class TicketSatisfactionController extends Controller
{
    public function __construct(
        private readonly TicketSatisfactionService $service,
    ) {}

    /**
     * 满意度总览 + 分布。
     */
    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'assignee_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        return $this->success($this->service->summary($validated));
    }

    /**
     * 差评工单列表（1-3 星）。
     *
     * 运营最需要看的是差评，好评没有跟进价值。
     */
    public function negative(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = Ticket::query()
            ->with(['user:id,email,nickname', 'assignee:id,username,nickname'])
            ->whereNotNull('satisfaction_rating')
            ->where('satisfaction_rating', '<=', 3)
            ->orderByDesc('rated_at')
            ->paginate((int) ($validated['page_size'] ?? 20));

        $list = array_map(static function (Ticket $ticket): array {
            return [
                'id' => (int) $ticket->id,
                'subject' => (string) $ticket->subject,
                'department' => (string) $ticket->department,
                'rating' => (int) $ticket->satisfaction_rating,
                'comment' => (string) $ticket->satisfaction_comment,
                'rated_at' => optional($ticket->rated_at)->format('Y-m-d H:i:s'),
                'user' => [
                    'email' => (string) ($ticket->user->email ?? ''),
                    'nickname' => (string) ($ticket->user->nickname ?? ''),
                ],
                'assignee' => $ticket->assignee === null ? null : [
                    'username' => (string) $ticket->assignee->username,
                    'nickname' => (string) $ticket->assignee->nickname,
                ],
            ];
        }, $paginator->items());

        return $this->success([
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }
}
