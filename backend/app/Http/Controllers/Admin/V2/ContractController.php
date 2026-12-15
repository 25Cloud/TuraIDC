<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\ContractTemplate;
use App\Models\User;
use App\Services\Finance\ContractService;
use App\Support\AdminPrivacy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端合同管理。
 *
 * 权限用 order.manage：合同与订单同属交易文件，
 * 能看订单的人管理合同是合理的授权范围。
 */
class ContractController extends Controller
{
    public function __construct(
        private readonly ContractService $service,
    ) {}

    /**
     * 模板列表。
     */
    public function templates(): JsonResponse
    {
        $list = ContractTemplate::query()
            ->orderByDesc('id')
            ->get()
            ->map(static fn (ContractTemplate $item): array => [
                'id' => (int) $item->id,
                'name' => (string) $item->name,
                'description' => (string) $item->description,
                'enabled' => (bool) $item->enabled,
                'content' => (string) $item->content,
                'updated_at' => optional($item->updated_at)->format('Y-m-d H:i:s'),
            ])
            ->all();

        return $this->success(['list' => $list]);
    }

    /**
     * 新建/更新模板。
     */
    public function saveTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:150'],
            'content' => ['required', 'string', 'max:200000'],
            'description' => ['nullable', 'string', 'max:255'],
            'enabled' => ['sometimes', 'boolean'],
        ], [
            'name.required' => '请填写模板名称',
            'content.required' => '请填写合同正文',
        ]);

        $id = (int) ($validated['id'] ?? 0);

        $template = $id > 0
            ? ContractTemplate::query()->find($id)
            : new ContractTemplate;

        if (! $template instanceof ContractTemplate) {
            return $this->error(40400, '合同模板不存在');
        }

        $template->fill([
            'name' => (string) $validated['name'],
            'content' => (string) $validated['content'],
            'description' => (string) ($validated['description'] ?? ''),
            'enabled' => (bool) ($validated['enabled'] ?? true),
        ])->save();

        return $this->success(['id' => (int) $template->id], '模板已保存');
    }

    /**
     * 删除模板（软删：已生成的合同持有正文快照，不受影响）。
     */
    public function destroyTemplate(int $template): JsonResponse
    {
        $record = ContractTemplate::query()->find($template);
        abort_if($record === null, 404, '合同模板不存在');

        $record->delete();

        return $this->success(null, '模板已删除');
    }

    /**
     * 可用占位符清单，供前端提示。
     */
    public function placeholders(): JsonResponse
    {
        $list = [];
        foreach (ContractService::PLACEHOLDERS as $key => $label) {
            $list[] = ['key' => $key, 'label' => $label];
        }

        return $this->success(['list' => $list]);
    }

    /**
     * 合同列表。
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', 'string'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:80'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $this->service->paginate($validated, (int) ($validated['page_size'] ?? 20));

        $list = array_map(
            fn (Contract $contract): array => $this->payload($contract),
            $paginator->items()
        );

        return $this->success([
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /**
     * 合同详情（含正文）。
     */
    public function show(int $contract): JsonResponse
    {
        $record = Contract::query()->with(['user:id,email,nickname,phone'])->find($contract);
        abort_if($record === null, 404, '合同不存在');

        $owner = $record->user;

        return $this->success([
            'contract' => $this->payload($record) + [
                'content' => (string) $record->content,
                'signed_file_path' => (string) $record->signed_file_path,
                'signed_by' => (string) $record->signed_by,
                'void_reason' => (string) $record->void_reason,
                'user' => [
                    'id' => $owner instanceof User ? (int) $owner->id : 0,
                    // 与订单列表同口径：无 privacy.view_raw 的角色只能看到脱敏邮箱。
                    // 合同详情挂 order.manage，但「能管订单」不等于「能看个人信息」。
                    'email' => $owner instanceof User
                        ? AdminPrivacy::current()->email((string) $owner->email)
                        : '',
                    'nickname' => $owner instanceof User ? (string) $owner->nickname : '',
                ],
            ],
        ]);
    }

    /**
     * 为用户生成合同。
     */
    public function store(Request $request, int $user): JsonResponse
    {
        $validated = $request->validate([
            'template_id' => ['required', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:200'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'effective_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'remark' => ['nullable', 'string', 'max:255'],
        ], [
            'template_id.required' => '请选择合同模板',
        ]);

        $owner = User::query()->find($user);
        abort_if($owner === null, 404, '用户不存在');

        $contract = $this->service->create($owner, $validated, (int) $request->user()->id);

        return $this->success([
            'id' => (int) $contract->id,
            'contract_no' => (string) $contract->contract_no,
        ], '合同已生成');
    }

    /**
     * 状态流转。
     */
    public function transition(Request $request, int $contract): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string'],
            'signed_by' => ['nullable', 'string', 'max:100'],
            'sign_method' => ['nullable', 'string', 'in:offline,online'],
            'signed_file_path' => ['nullable', 'string', 'max:255'],
            'void_reason' => ['nullable', 'string', 'max:255'],
        ], [
            'status.required' => '请选择目标状态',
        ]);

        $record = Contract::query()->find($contract);
        abort_if($record === null, 404, '合同不存在');

        $updated = $this->service->transition($record, (string) $validated['status'], $validated);

        return $this->success([
            'status' => (string) $updated->status,
            'status_label' => $updated->statusLabel(),
        ], '合同状态已更新');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Contract $contract): array
    {
        return [
            'id' => (int) $contract->id,
            'contract_no' => (string) $contract->contract_no,
            'user_id' => (int) $contract->user_id,
            'title' => (string) $contract->title,
            'amount' => (string) $contract->amount,
            'status' => (string) $contract->status,
            'status_label' => $contract->statusLabel(),
            'sign_method' => (string) $contract->sign_method,
            'sign_method_label' => $contract->signMethodLabel(),
            'signed_at' => optional($contract->signed_at)->format('Y-m-d H:i:s'),
            'effective_at' => optional($contract->effective_at)->format('Y-m-d'),
            'expires_at' => optional($contract->expires_at)->format('Y-m-d'),
            'remark' => (string) $contract->remark,
            'created_at' => optional($contract->created_at)->format('Y-m-d H:i:s'),
        ];
    }
}
