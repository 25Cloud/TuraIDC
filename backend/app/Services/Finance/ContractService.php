<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Exceptions\BusinessException;
use App\Models\Contract;
use App\Models\ContractTemplate;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 合同管理。
 *
 * 三条约束：
 *
 * 1. **正文存快照**。生成合同时把模板渲染成最终正文存进 contracts.content，
 *    之后模板怎么改都不影响已生成的合同。签过的合同内容会"变"是法律事故。
 *
 * 2. **状态流转受状态机约束**。不能从草稿直接跳到已归档，也不能让已作废的合同复活。
 *
 * 3. **作废不物理删除**。合同是法律文件，作废只改状态并记录原因。
 */
class ContractService
{
    /**
     * 可用的占位符。
     *
     * 只暴露这些：合同正文里出现用户邮箱密码之类是灾难，
     * 白名单比黑名单可靠。
     *
     * @var array<string, string>
     */
    public const PLACEHOLDERS = [
        '{{user_name}}' => '用户昵称',
        '{{user_email}}' => '用户邮箱',
        '{{company_name}}' => '企业名称（未认证企业时为空）',
        '{{date}}' => '生成日期',
        '{{contract_no}}' => '合同编号',
        '{{amount}}' => '合同金额',
        '{{site_name}}' => '站点名称',
    ];

    /**
     * 渲染模板。
     *
     * @param  array<string, string>  $extra
     */
    public function render(string $template, User $user, array $extra = []): string
    {
        $companyName = '';
        $verification = DB::table('enterprise_verifications')
            ->where('user_id', (int) $user->id)
            ->where('status', 'approved')
            ->value('company_name');

        if (is_string($verification)) {
            $companyName = $verification;
        }

        $replacements = array_merge([
            '{{user_name}}' => (string) $user->nickname,
            '{{user_email}}' => (string) $user->email,
            '{{company_name}}' => $companyName,
            '{{date}}' => now()->format('Y年m月d日'),
            '{{contract_no}}' => (string) ($extra['contract_no'] ?? ''),
            '{{amount}}' => (string) ($extra['amount'] ?? '0.00'),
            '{{site_name}}' => (string) \App\Models\Setting::getValue('basic', 'site_name', config('app.name')),
        ], $extra);

        return strtr($template, $replacements);
    }

    /**
     * 从模板生成合同。
     *
     * @param  array<string, mixed>  $payload  template_id / amount / title / remark / effective_at / expires_at
     */
    public function create(User $user, array $payload, int $adminId): Contract
    {
        $templateId = (int) ($payload['template_id'] ?? 0);
        throw_if($templateId <= 0, new BusinessException('请选择合同模板'));

        $template = ContractTemplate::query()->find($templateId);
        throw_if($template === null, new BusinessException('合同模板不存在'));
        throw_if(! $template->enabled, new BusinessException('该合同模板已停用'));

        $contractNo = Contract::generateContractNo();
        $amount = (string) ($payload['amount'] ?? '0.00');

        $content = $this->render((string) $template->content, $user, [
            'contract_no' => $contractNo,
            'amount' => $amount,
        ]);

        return Contract::query()->create([
            'contract_no' => $contractNo,
            'user_id' => (int) $user->id,
            'template_id' => $templateId,
            'title' => trim((string) ($payload['title'] ?? $template->name)),
            'content' => $content,
            'amount' => $amount,
            'currency' => 'CNY',
            'status' => Contract::STATUS_DRAFT,
            'sign_method' => Contract::SIGN_OFFLINE,
            'effective_at' => $this->parseDate($payload['effective_at'] ?? null),
            'expires_at' => $this->parseDate($payload['expires_at'] ?? null),
            'remark' => trim((string) ($payload['remark'] ?? '')),
            'admin_signed_by' => $adminId,
        ]);
    }

    /**
     * 状态流转。
     *
     * @param  array<string, mixed>  $payload  signed_file_path / signed_by / sign_method / void_reason
     */
    public function transition(Contract $contract, string $target, array $payload = []): Contract
    {
        return DB::transaction(function () use ($contract, $target, $payload): Contract {
            $locked = Contract::query()->lockForUpdate()->findOrFail($contract->id);

            throw_if(
                ! array_key_exists($target, Contract::STATUS_LABELS),
                new BusinessException('目标状态不正确')
            );

            throw_if(
                ! $locked->canTransitionTo($target),
                new BusinessException('当前状态（'.$locked->statusLabel().'）不能变更为'.$this->labelOf($target))
            );

            $updates = ['status' => $target];

            if ($target === Contract::STATUS_SIGNED) {
                $updates['signed_at'] = now();
                $updates['signed_by'] = trim((string) ($payload['signed_by'] ?? ''));
                $updates['sign_method'] = (string) ($payload['sign_method'] ?? Contract::SIGN_OFFLINE);
                $updates['signed_file_path'] = trim((string) ($payload['signed_file_path'] ?? ''));
            }

            if ($target === Contract::STATUS_VOIDED) {
                $reason = trim((string) ($payload['void_reason'] ?? ''));
                throw_if($reason === '', new BusinessException('请填写作废原因'));
                $updates['void_reason'] = mb_substr($reason, 0, 255);
                $updates['voided_at'] = now();
            }

            $locked->forceFill($updates)->save();

            Log::info('[合同] 状态流转', [
                'contract_no' => (string) $locked->contract_no,
                'user_id' => (int) $locked->user_id,
                'status' => $target,
            ]);

            return $locked;
        });
    }

    /**
     * 管理端列表。
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = Contract::query()
            ->with(['user:id,email,nickname,phone'])
            ->orderByDesc('id');

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && array_key_exists($status, Contract::STATUS_LABELS)) {
            $query->where('status', $status);
        }

        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($sub) use ($keyword): void {
                $sub->where('contract_no', 'like', '%'.$keyword.'%')
                    ->orWhere('title', 'like', '%'.$keyword.'%');
            });
        }

        $userId = (int) ($filters['user_id'] ?? 0);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }

        $startDate = trim((string) ($filters['start_date'] ?? ''));
        if ($startDate !== '') {
            $query->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
        }

        $endDate = trim((string) ($filters['end_date'] ?? ''));
        if ($endDate !== '') {
            $query->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
        }

        return $query->paginate($perPage);
    }

    /**
     * 用户端列表（只显示已签署及之后的合同：
     * 草稿与待签署是内部流程，用户看到"草稿"会困惑）。
     */
    public function paginateForUser(User $user, int $perPage = 20): LengthAwarePaginator
    {
        return Contract::query()
            ->where('user_id', (int) $user->id)
            ->whereIn('status', [Contract::STATUS_SIGNED, Contract::STATUS_ARCHIVED])
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    private function labelOf(string $status): string
    {
        return Contract::STATUS_LABELS[$status] ?? $status;
    }

    private function parseDate(mixed $value): ?Carbon
    {
        $string = trim((string) ($value ?? ''));

        if ($string === '') {
            return null;
        }

        try {
            return Carbon::parse($string);
        } catch (\Throwable) {
            return null;
        }
    }
}
