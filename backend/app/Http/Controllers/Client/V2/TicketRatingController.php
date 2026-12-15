<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Services\Ticket\TicketSatisfactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 用户端工单满意度评价。
 */
class TicketRatingController extends Controller
{
    public function __construct(
        private readonly TicketSatisfactionService $service,
    ) {}

    /**
     * 待评价工单数（控制台红点用）。
     */
    public function pending(Request $request): JsonResponse
    {
        return $this->success([
            'pending' => $this->service->pendingCountFor($request->user()),
        ]);
    }

    /**
     * 提交评价。
     */
    public function rate(Request $request, int $ticket): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:500'],
        ], [
            'rating.required' => '请选择评分',
            'rating.min' => '评分必须是 1-5 星',
            'rating.max' => '评分必须是 1-5 星',
            'comment.max' => '评价内容不能超过 500 字',
        ]);

        $record = $this->service->rate($request->user(), $ticket, $validated);

        return $this->success([
            'rating' => (int) $record->satisfaction_rating,
            'rated_at' => optional($record->rated_at)->format('Y-m-d H:i:s'),
        ], '感谢您的评价');
    }
}
