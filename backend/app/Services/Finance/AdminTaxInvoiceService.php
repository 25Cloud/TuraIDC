<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\InvoiceApplicationStatus;
use App\Constants\InvoiceKind;
use App\Exceptions\BusinessException;
use App\Models\InvoiceApplication;
use App\Models\TaxInvoice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 管理端开票服务：审核、驳回、开具、寄出、作废、台账查询。
 *
 * 与 TaxInvoiceService（用户侧）分开：两侧的状态机权限完全不同
 * （用户只能取消，管理员才能审核与开具），混在一个类里会让
 * 「这个方法谁能调」变成靠注释维持的约定。
 *
 * 所有状态流转都在事务内 lockForUpdate 后重查再判断：
 * 管理员点两次「审核通过」或两个管理员同时操作同一单，第二次必须被状态机挡住，
 * 而不是产生两条审核记录或两张发票。
 */
class AdminTaxInvoiceService
{
    /**
     * 申请列表。
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = InvoiceApplication::query()
            ->with(['user:id,email,nickname,phone'])
            ->orderByDesc('id');

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && array_key_exists($status, InvoiceApplicationStatus::LABELS)) {
            $query->where('status', $status);
        }

        $kind = trim((string) ($filters['invoice_kind'] ?? ''));
        if ($kind !== '' && array_key_exists($kind, InvoiceKind::LABELS)) {
            $query->where('invoice_kind', $kind);
        }

        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($sub) use ($keyword): void {
                $sub->where('application_no', 'like', '%'.$keyword.'%')
                    ->orWhere('title_snapshot->company_name', 'like', '%'.$keyword.'%');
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
     * 申请详情（含关联账单与已开发票）。
     */
    public function detail(int $applicationId): InvoiceApplication
    {
        $application = InvoiceApplication::query()
            ->with([
                'user:id,email,nickname,phone',
                'items.invoice:id,invoice_no,type,amount,paid_amount,paid_at,status',
                'taxInvoices',
            ])
            ->find($applicationId);

        throw_if($application === null, new BusinessException('开票申请不存在'));

        return $application;
    }

    /**
     * 审核通过。
     */
    public function approve(int $applicationId, int $adminId): InvoiceApplication
    {
        return DB::transaction(function () use ($applicationId, $adminId): InvoiceApplication {
            $application = $this->lockApplication($applicationId);

            throw_if(
                ! InvoiceApplicationStatus::canApprove((string) $application->status),
                new BusinessException('当前状态不允许审核：'.$application->statusLabel())
            );

            $application->forceFill([
                'status' => InvoiceApplicationStatus::APPROVED,
                'reviewed_by' => $adminId,
                'reviewed_at' => now(),
                'reject_reason' => '',
            ])->save();

            $this->logTransition($application, 'approve', $adminId);

            return $application;
        });
    }

    /**
     * 驳回。
     */
    public function reject(int $applicationId, int $adminId, string $reason): InvoiceApplication
    {
        $reason = trim($reason);
        throw_if($reason === '', new BusinessException('请填写驳回原因'));

        return DB::transaction(function () use ($applicationId, $adminId, $reason): InvoiceApplication {
            $application = $this->lockApplication($applicationId);

            throw_if(
                ! InvoiceApplicationStatus::canReject((string) $application->status),
                new BusinessException('当前状态不允许驳回：'.$application->statusLabel())
            );

            $application->forceFill([
                'status' => InvoiceApplicationStatus::REJECTED,
                'reviewed_by' => $adminId,
                'reviewed_at' => now(),
                'reject_reason' => mb_substr($reason, 0, 255),
            ])->save();

            // 驳回后账单释放：用户可以重新提交申请。
            // 不需要改 items（活跃状态已排除 rejected），这里只记日志便于追溯。
            $this->logTransition($application, 'reject', $adminId, ['reason' => $reason]);

            return $application;
        });
    }

    /**
     * 开具发票。
     *
     * @param  array<string, mixed>  $payload  tax_invoice_no / invoice_code / file_path
     */
    public function issue(int $applicationId, int $adminId, array $payload): TaxInvoice
    {
        $taxInvoiceNo = trim((string) ($payload['tax_invoice_no'] ?? ''));
        throw_if($taxInvoiceNo === '', new BusinessException('请填写发票号码'));

        return DB::transaction(function () use ($applicationId, $adminId, $payload, $taxInvoiceNo): TaxInvoice {
            $application = $this->lockApplication($applicationId);

            throw_if(
                ! InvoiceApplicationStatus::canIssue((string) $application->status),
                new BusinessException('当前状态不允许开具：'.$application->statusLabel())
            );

            // 发票号码全局唯一：重复号码意味着录入错误或重复开票，
            // 税务上无法接受，必须在落库前挡住（唯一键是最后一道，这里给可读提示）。
            $exists = TaxInvoice::query()->where('tax_invoice_no', $taxInvoiceNo)->exists();
            throw_if($exists, new BusinessException('发票号码已存在：'.$taxInvoiceNo));

            $taxInvoice = TaxInvoice::query()->create([
                'application_id' => (int) $application->id,
                'user_id' => (int) $application->user_id,
                'tax_invoice_no' => $taxInvoiceNo,
                'invoice_code' => trim((string) ($payload['invoice_code'] ?? '')),
                'amount' => (string) $application->amount,
                'currency' => (string) $application->currency,
                'file_path' => trim((string) ($payload['file_path'] ?? '')),
                'status' => TaxInvoice::STATUS_VALID,
            ]);

            $application->forceFill([
                'status' => InvoiceApplicationStatus::ISSUED,
                'issued_at' => now(),
            ])->save();

            $this->logTransition($application, 'issue', $adminId, [
                'tax_invoice_no' => $taxInvoiceNo,
                'amount' => (string) $application->amount,
            ]);

            return $taxInvoice;
        });
    }

    /**
     * 标记已寄出（纸质票）。
     *
     * @param  array<string, mixed>  $payload  express_company / express_no
     */
    public function ship(int $applicationId, int $adminId, array $payload): InvoiceApplication
    {
        $company = trim((string) ($payload['express_company'] ?? ''));
        $no = trim((string) ($payload['express_no'] ?? ''));

        throw_if($company === '', new BusinessException('请填写快递公司'));
        throw_if($no === '', new BusinessException('请填写快递单号'));

        return DB::transaction(function () use ($applicationId, $adminId, $company, $no): InvoiceApplication {
            $application = $this->lockApplication($applicationId);

            throw_if(
                ! InvoiceApplicationStatus::canShip((string) $application->status),
                new BusinessException('当前状态不允许标记寄出：'.$application->statusLabel())
            );

            // 电子票无需邮寄：允许调用但明确提示，避免管理员对电子票点「寄出」后困惑
            throw_if(
                ! InvoiceKind::isPaper((string) $application->invoice_kind),
                new BusinessException('电子发票无需邮寄')
            );

            $application->forceFill([
                'status' => InvoiceApplicationStatus::SHIPPED,
                'express_company' => mb_substr($company, 0, 50),
                'express_no' => mb_substr($no, 0, 100),
            ])->save();

            $this->logTransition($application, 'ship', $adminId, [
                'express_company' => $company,
                'express_no' => $no,
            ]);

            return $application;
        });
    }

    /**
     * 作废发票。
     *
     * 作废不物理删除：发票一经开出就有税务编号，删记录会让账实不符。
     * 作废后申请单状态保持 issued（票确实开过），只是票本身失效。
     */
    public function voidTaxInvoice(int $taxInvoiceId, int $adminId, string $reason): TaxInvoice
    {
        $reason = trim($reason);
        throw_if($reason === '', new BusinessException('请填写作废原因'));

        return DB::transaction(function () use ($taxInvoiceId, $adminId, $reason): TaxInvoice {
            $taxInvoice = TaxInvoice::query()->lockForUpdate()->find($taxInvoiceId);

            throw_if($taxInvoice === null, new BusinessException('发票不存在'));
            throw_if(
                $taxInvoice->isVoided(),
                new BusinessException('该发票已作废，不能重复作废')
            );

            $taxInvoice->forceFill([
                'status' => TaxInvoice::STATUS_VOIDED,
                'voided_at' => now(),
                'void_reason' => mb_substr($reason, 0, 255),
                'voided_by' => $adminId,
            ])->save();

            Log::info('[开票] 发票已作废', [
                'tax_invoice_id' => (int) $taxInvoice->id,
                'tax_invoice_no' => (string) $taxInvoice->tax_invoice_no,
                'application_id' => (int) $taxInvoice->application_id,
                'admin_id' => $adminId,
                'reason' => $reason,
            ]);

            return $taxInvoice;
        });
    }

    /**
     * 锁住申请单并重查。
     *
     * 每个状态流转都必须先拿到这把行锁再判断状态：
     * 否则两个管理员同时点「审核通过」，两边都读到 pending，都通过，
     * 产生两次审核记录（更糟的是「开具」并发会产生两张发票）。
     */
    private function lockApplication(int $applicationId): InvoiceApplication
    {
        $application = InvoiceApplication::query()
            ->lockForUpdate()
            ->find($applicationId);

        throw_if($application === null, new BusinessException('开票申请不存在'));

        return $application;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function logTransition(InvoiceApplication $application, string $action, int $adminId, array $extra = []): void
    {
        Log::info('[开票] 申请状态流转', [
            'action' => $action,
            'application_no' => (string) $application->application_no,
            'application_id' => (int) $application->id,
            'user_id' => (int) $application->user_id,
            'status' => (string) $application->status,
            'amount' => (string) $application->amount,
            'admin_id' => $adminId,
        ] + $extra);
    }
}
