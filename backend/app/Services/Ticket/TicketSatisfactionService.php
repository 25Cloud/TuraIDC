<?php

declare(strict_types=1);

namespace App\Services\Ticket;

use App\Exceptions\BusinessException;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 工单满意度评分。
 *
 * 三条约束：
 *
 * 1. **只有已关闭的工单能评价**。进行中的工单评价没有意义，
 *    而且会让客服看到"还没处理完就被打 1 星"。
 *
 * 2. **一单只能评一次**。重复评价会让统计失真（用户后悔改分可以走后台）。
 *
 * 3. **只能评自己的工单**。用 user_id 条件而不是先查再判权限，
 *    不向调用方暴露"存在但不属于你"。
 */
class TicketSatisfactionService
{
    /**
     * 提交评价。
     *
     * @param  array<string, mixed>  $payload  rating / comment
     */
    public function rate(User $user, int $ticketId, array $payload): Ticket
    {
        $rating = (int) ($payload['rating'] ?? 0);
        $comment = trim((string) ($payload['comment'] ?? ''));

        throw_if($rating < 1 || $rating > 5, new BusinessException('评分必须是 1-5 星'));
        throw_if(mb_strlen($comment) > 500, new BusinessException('评价内容不能超过 500 字'));

        return DB::transaction(function () use ($user, $ticketId, $rating, $comment): Ticket {
            $ticket = Ticket::query()
                ->where('user_id', (int) $user->id)
                ->lockForUpdate()
                ->find($ticketId);

            throw_if($ticket === null, new BusinessException('工单不存在'));

            // 3 = 已关闭（见 tickets.status 注释）
            throw_if(
                (int) $ticket->status !== 3,
                new BusinessException('工单处理完成后才能评价')
            );

            throw_if(
                $ticket->satisfaction_rating !== null,
                new BusinessException('该工单已评价，如需修改请联系客服')
            );

            $ticket->forceFill([
                'satisfaction_rating' => $rating,
                'satisfaction_comment' => mb_substr($comment, 0, 500),
                'rated_at' => now(),
            ])->save();

            Log::info('[工单] 用户提交满意度评价', [
                'ticket_id' => (int) $ticket->id,
                'user_id' => (int) $user->id,
                'rating' => $rating,
            ]);

            return $ticket;
        });
    }

    /**
     * 标记已发出评价邀请。
     *
     * 供自动关闭任务调用，避免同一工单反复邀请。
     */
    public function markInvited(Ticket $ticket): void
    {
        $ticket->forceFill(['rating_invited_at' => now()])->save();
    }

    /**
     * 满意度统计。
     *
     * @param  array<string, mixed>  $filters  start_date / end_date / assignee_id
     * @return array<string, mixed>
     */
    public function summary(array $filters = []): array
    {
        $query = Ticket::query()->whereNotNull('satisfaction_rating');

        $startDate = trim((string) ($filters['start_date'] ?? ''));
        if ($startDate !== '') {
            $query->where('rated_at', '>=', Carbon::parse($startDate)->startOfDay());
        }

        $endDate = trim((string) ($filters['end_date'] ?? ''));
        if ($endDate !== '') {
            $query->where('rated_at', '<=', Carbon::parse($endDate)->endOfDay());
        }

        $assigneeId = (int) ($filters['assignee_id'] ?? 0);
        if ($assigneeId > 0) {
            $query->where('assignee_id', $assigneeId);
        }

        $rows = $query->selectRaw('satisfaction_rating AS rating, COUNT(*) AS cnt')
            ->groupBy('satisfaction_rating')
            ->pluck('cnt', 'rating')
            ->all();

        $total = 0;
        $sum = 0;
        $distribution = [];

        foreach ([1, 2, 3, 4, 5] as $star) {
            $count = (int) ($rows[$star] ?? 0);
            $distribution[] = ['rating' => $star, 'count' => $count];
            $total += $count;
            $sum += $star * $count;
        }

        // 好评率：4-5 星占比。这是运营最关心的单一指标，
        // 平均分容易被极端值拉平，看不出真实体感。
        $positive = (int) ($rows[4] ?? 0) + (int) ($rows[5] ?? 0);

        return [
            'total' => $total,
            'average' => $total > 0 ? round($sum / $total, 2) : 0.0,
            'positive_rate' => $total > 0 ? round($positive / $total * 100, 1) : 0.0,
            'distribution' => $distribution,
        ];
    }

    /**
     * 待评价工单数（已关闭但未评价、且已发出邀请）。
     */
    public function pendingCountFor(User $user): int
    {
        return Ticket::query()
            ->where('user_id', (int) $user->id)
            ->where('status', 3)
            ->whereNull('satisfaction_rating')
            ->whereNotNull('rating_invited_at')
            ->count();
    }
}
