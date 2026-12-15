<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Exceptions\BusinessException;
use App\Models\BroadcastBatch;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 站内信群发。
 *
 * 四条约束：
 *
 * 1. **分批投递**。一次性给几千人写站内信会在单个请求里跑几十秒，
 *    还会把 user_notifications 表锁住。按批写入，每批之间留出时间。
 *
 * 2. **必须留批次记录**。群发不可逆，出问题时（发错人群、内容有误）
 *    要能立刻定位影响范围。
 *
 * 3. **营销类受用户偏好约束**。UserNotificationService 已支持 marketing 标记，
 *    这里必须透传，否则会给明确拒绝营销的用户发推广。
 *
 * 4. **人群筛选条件存快照**。事后要知道"当时发给了哪些人"，
 *    只存数量不够，得能复现筛选口径。
 */
class BroadcastService
{
    /** 单次群发目标上限：超过这个量应走分批多次，避免一次跑太久 */
    private const MAX_TARGETS = 10000;

    /** 每批写入条数 */
    private const CHUNK_SIZE = 200;

    public function __construct(
        private readonly UserNotificationService $notifications,
    ) {}

    /**
     * 统计目标人数（发送前预览）。
     *
     * @param  array<string, mixed>  $filters
     */
    public function previewCount(array $filters): int
    {
        return $this->buildQuery($filters)->count();
    }

    /**
     * 执行群发。
     *
     * @param  array<string, mixed>  $payload  title / content / marketing
     * @param  array<string, mixed>  $filters  人群筛选
     */
    public function send(array $payload, array $filters, int $adminId): BroadcastBatch
    {
        $title = trim((string) ($payload['title'] ?? ''));
        $content = trim((string) ($payload['content'] ?? ''));

        throw_if($title === '', new BusinessException('请填写通知标题'));
        throw_if($content === '', new BusinessException('请填写通知内容'));
        throw_if(mb_strlen($title) > 200, new BusinessException('标题不能超过 200 字'));

        $userIds = $this->buildQuery($filters)
            ->orderBy('id')
            ->limit(self::MAX_TARGETS + 1)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        throw_if($userIds === [], new BusinessException('当前筛选条件下没有目标用户'));

        // 超过上限时明确拒绝而不是静默截断：
        // 静默截断会让运营以为发给了全部人，实际只发了一部分。
        throw_if(
            count($userIds) > self::MAX_TARGETS,
            new BusinessException('目标用户超过 '.self::MAX_TARGETS.' 人，请收窄筛选条件后分批发送')
        );

        $batch = BroadcastBatch::query()->create([
            'title' => mb_substr($title, 0, 200),
            'content' => $content,
            'filters' => $filters,
            'target_user_ids' => $userIds,
            'target_count' => count($userIds),
            'status' => BroadcastBatch::STATUS_SENDING,
            'marketing' => (bool) ($payload['marketing'] ?? false),
            'created_by' => $adminId,
            'started_at' => now(),
        ]);

        $sent = 0;
        $failed = 0;

        try {
            foreach (array_chunk($userIds, self::CHUNK_SIZE) as $chunk) {
                foreach ($chunk as $userId) {
                    try {
                        $result = $this->notifications->create(
                            $userId,
                            'maintenance_notice',
                            $batch->title,
                            $batch->content,
                            null,
                            ['broadcast_batch_id' => (int) $batch->id],
                            (bool) $batch->marketing
                        );

                        // create() 返回 null 有两种情况：用户不接受营销，或表未就绪。
                        // 前者是正常跳过，不记为失败。
                        if ($result !== null) {
                            $sent++;
                        }
                    } catch (\Throwable $exception) {
                        $failed++;
                        Log::warning('[群发] 单个用户发送失败', [
                            'batch_id' => (int) $batch->id,
                            'user_id' => $userId,
                            'message' => $exception->getMessage(),
                        ]);
                    }
                }

                // 每批之间让出时间片：避免单请求长时间占用，
                // 也给数据库留出喘息空间。
                usleep(20000);
            }

            $batch->forceFill([
                'status' => BroadcastBatch::STATUS_DONE,
                'sent_count' => $sent,
                'failed_count' => $failed,
                'finished_at' => now(),
            ])->save();
        } catch (\Throwable $exception) {
            $batch->forceFill([
                'status' => BroadcastBatch::STATUS_FAILED,
                'sent_count' => $sent,
                'failed_count' => $failed,
                'error_message' => mb_substr($exception->getMessage(), 0, 500),
                'finished_at' => now(),
            ])->save();

            Log::error('[群发] 批次执行失败', [
                'batch_id' => (int) $batch->id,
                'sent' => $sent,
                'failed' => $failed,
                'message' => $exception->getMessage(),
            ]);
        }

        return $batch;
    }

    /**
     * 批次列表。
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = BroadcastBatch::query()->orderByDesc('id');

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && array_key_exists($status, BroadcastBatch::STATUS_LABELS)) {
            $query->where('status', $status);
        }

        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where('title', 'like', '%'.$keyword.'%');
        }

        return $query->paginate($perPage);
    }

    /**
     * 构建人群查询。
     *
     * 支持的筛选条件（都可为空）：
     * - status：账号状态
     * - verified：是否已实名
     * - member_level_id：会员等级
     * - agent_group_id：代理组
     * - registered_after / registered_before：注册时间区间
     *
     * @param  array<string, mixed>  $filters
     */
    private function buildQuery(array $filters)
    {
        $query = User::query();

        $status = $filters['status'] ?? null;
        if ($status !== null && $status !== '') {
            $query->where('status', (int) $status);
        }

        $verified = $filters['verified'] ?? null;
        if ($verified !== null && $verified !== '') {
            $query->where('verification_status', (int) $verified);
        }

        $memberLevelId = (int) ($filters['member_level_id'] ?? 0);
        if ($memberLevelId > 0) {
            $query->where('member_level_id', $memberLevelId);
        }

        $agentGroupId = (int) ($filters['agent_group_id'] ?? 0);
        if ($agentGroupId > 0) {
            $query->where('agent_group_id', $agentGroupId);
        }

        $registeredAfter = trim((string) ($filters['registered_after'] ?? ''));
        if ($registeredAfter !== '') {
            $query->where('created_at', '>=', $registeredAfter.' 00:00:00');
        }

        $registeredBefore = trim((string) ($filters['registered_before'] ?? ''));
        if ($registeredBefore !== '') {
            $query->where('created_at', '<=', $registeredBefore.' 23:59:59');
        }

        return $query;
    }
}
