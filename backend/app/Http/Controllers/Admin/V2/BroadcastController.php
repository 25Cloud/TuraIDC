<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Models\BroadcastBatch;
use App\Services\Notification\BroadcastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端站内信群发。
 *
 * 权限用 settings.manage：群发会触达全部客户，属高风险操作，
 * 与系统设置同级授权（普通客服不应有群发能力）。
 */
class BroadcastController extends Controller
{
    public function __construct(
        private readonly BroadcastService $service,
    ) {}

    /**
     * 人群预览：发送前先看会影响多少人。
     */
    public function preview(Request $request): JsonResponse
    {
        $filters = $this->validatedFilters($request);

        return $this->success([
            'count' => $this->service->previewCount($filters),
        ]);
    }

    /**
     * 执行群发。
     */
    public function send(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'content' => ['required', 'string', 'max:5000'],
            'marketing' => ['sometimes', 'boolean'],
            'filters' => ['sometimes', 'array'],
            'filters.status' => ['sometimes', 'nullable', 'integer'],
            'filters.verified' => ['sometimes', 'nullable', 'integer'],
            'filters.member_level_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'filters.agent_group_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'filters.registered_after' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filters.registered_before' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ], [
            'title.required' => '请填写通知标题',
            'content.required' => '请填写通知内容',
            'filters.registered_after.date_format' => '注册开始日期格式不正确',
            'filters.registered_before.date_format' => '注册结束日期格式不正确',
        ]);

        $batch = $this->service->send(
            $validated,
            (array) ($validated['filters'] ?? []),
            (int) $request->user()->id
        );

        return $this->success([
            'id' => (int) $batch->id,
            'status' => (string) $batch->status,
            'status_label' => $batch->statusLabel(),
            'target_count' => (int) $batch->target_count,
            'sent_count' => (int) $batch->sent_count,
            'failed_count' => (int) $batch->failed_count,
        ], '群发已完成');
    }

    /**
     * 批次列表。
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', 'string'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:80'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $this->service->paginate($validated, (int) ($validated['page_size'] ?? 20));

        $list = array_map(static function (BroadcastBatch $batch): array {
            return [
                'id' => (int) $batch->id,
                'title' => (string) $batch->title,
                'status' => (string) $batch->status,
                'status_label' => $batch->statusLabel(),
                'marketing' => (bool) $batch->marketing,
                'target_count' => (int) $batch->target_count,
                'sent_count' => (int) $batch->sent_count,
                'failed_count' => (int) $batch->failed_count,
                'created_at' => optional($batch->created_at)->format('Y-m-d H:i:s'),
                'finished_at' => optional($batch->finished_at)->format('Y-m-d H:i:s'),
            ];
        }, $paginator->items());

        return $this->success([
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /**
     * 批次详情（含内容与筛选快照）。
     */
    public function show(int $batch): JsonResponse
    {
        $record = BroadcastBatch::query()->find($batch);
        abort_if($record === null, 404, '群发批次不存在');

        return $this->success([
            'batch' => [
                'id' => (int) $record->id,
                'title' => (string) $record->title,
                'content' => (string) $record->content,
                'status' => (string) $record->status,
                'status_label' => $record->statusLabel(),
                'marketing' => (bool) $record->marketing,
                'filters' => $record->filters ?? [],
                'target_count' => (int) $record->target_count,
                'sent_count' => (int) $record->sent_count,
                'failed_count' => (int) $record->failed_count,
                'error_message' => (string) $record->error_message,
                'created_at' => optional($record->created_at)->format('Y-m-d H:i:s'),
                'started_at' => optional($record->started_at)->format('Y-m-d H:i:s'),
                'finished_at' => optional($record->finished_at)->format('Y-m-d H:i:s'),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedFilters(Request $request): array
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', 'integer'],
            'verified' => ['sometimes', 'nullable', 'integer'],
            'member_level_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'agent_group_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'registered_after' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'registered_before' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        return $validated;
    }
}
