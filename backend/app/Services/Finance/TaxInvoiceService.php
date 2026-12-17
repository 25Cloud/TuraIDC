<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\InvoiceApplicationStatus;
use App\Constants\InvoiceKind;
use App\Constants\InvoiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceApplicationItem;
use App\Models\InvoiceTitle;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 用户侧开票服务：可开票账单查询、抬头管理、申请提交与取消。
 *
 * 三条资金/税务红线，任何改动都不能放松：
 *
 * 1. **金额服务端重算**。开票金额一律由所选账单的 paid_amount 求和得出，
 *    绝不采信客户端传的金额。客户端传的 invoice_ids 只用于确定「开哪些账单」。
 *
 * 2. **同一账单只能开一次票**。判定口径是「该账单存在于某张活跃申请
 *    （pending/approved/issued/shipped）的 items 中」。被驳回或取消的申请
 *    不占用账单，用户可以重新提交——这是业务上必须允许的。
 *
 * 3. **并发必须挡住**。两个请求同时提交同一张账单时，应用层校验都会通过
 *    （都还没落库），所以必须靠分布式锁 + 事务内二次校验。
 *    发票开出后无法撤销（只能红冲），这个代价不可接受。
 */
class TaxInvoiceService
{
    /** 提交申请的锁 TTL（秒） */
    private const APPLY_LOCK_SECONDS = 20;

    /**
     * 查询用户的可开票账单。
     *
     * 口径：已支付（status = PAID）、未开票、非退款红字账单。
     * 为什么排除退款类账单：退款单是红字冲销，开票会产生负数金额，税务上无意义。
     *
     * @return array{list: array<int, array<string, mixed>>, total_amount: string, count: int}
     */
    public function availableInvoices(User $user): array
    {
        // 已被活跃申请占用的账单 ID：这些不能再出现在可开票列表里，
        // 否则用户会看到「能选」但提交时报错。
        $occupiedIds = $this->occupiedInvoiceIds((int) $user->id);

        $query = Invoice::query()
            ->where('user_id', (int) $user->id)
            ->where('status', InvoiceStatus::PAID)
            ->where('type', '!=', 'refund')
            ->orderByDesc('paid_at')
            ->orderByDesc('id');

        if ($occupiedIds !== []) {
            $query->whereNotIn('id', $occupiedIds);
        }

        $invoices = $query->get();

        $totalCents = 0;
        $list = [];

        foreach ($invoices as $invoice) {
            $paidCents = $this->toCents($invoice->paid_amount);
            $totalCents += $paidCents;

            $list[] = [
                'id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'type' => (string) $invoice->type,
                'type_label' => \App\Constants\InvoiceType::label((string) $invoice->type),
                'product_spec' => (string) ($invoice->product_spec_snapshot ?? ''),
                'amount' => $this->fromCents($paidCents),
                'paid_at' => optional($invoice->paid_at)->format('Y-m-d H:i:s'),
                'billing_cycle' => (string) ($invoice->billing_cycle ?? ''),
            ];
        }

        return [
            'list' => $list,
            'total_amount' => $this->fromCents($totalCents),
            'count' => count($list),
        ];
    }

    /**
     * 用户抬头列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function titles(User $user): array
    {
        return InvoiceTitle::query()
            ->where('user_id', (int) $user->id)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get()
            ->map(fn (InvoiceTitle $title): array => $this->titlePayload($title))
            ->all();
    }

    /**
     * 新增抬头。
     *
     * @param  array<string, mixed>  $payload
     */
    public function createTitle(User $user, array $payload): InvoiceTitle
    {
        return DB::transaction(function () use ($user, $payload): InvoiceTitle {
            $isDefault = (bool) ($payload['is_default'] ?? false);

            // 用户第一个抬头自动设为默认：否则「有抬头但没默认」会让开票页
            // 默认选不中任何抬头，用户以为功能坏了。
            $hasAny = InvoiceTitle::query()->where('user_id', (int) $user->id)->exists();
            if (! $hasAny) {
                $isDefault = true;
            }

            if ($isDefault) {
                // 默认抬头唯一：先清掉旧的，避免出现两个默认
                InvoiceTitle::query()
                    ->where('user_id', (int) $user->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            return InvoiceTitle::query()->create([
                'user_id' => (int) $user->id,
                'title_type' => (string) ($payload['title_type'] ?? InvoiceTitle::TYPE_COMPANY),
                'company_name' => trim((string) ($payload['company_name'] ?? '')),
                'tax_no' => trim((string) ($payload['tax_no'] ?? '')),
                'bank_name' => trim((string) ($payload['bank_name'] ?? '')),
                'bank_account' => trim((string) ($payload['bank_account'] ?? '')),
                'registered_address' => trim((string) ($payload['registered_address'] ?? '')),
                'registered_phone' => trim((string) ($payload['registered_phone'] ?? '')),
                'receiver_email' => trim((string) ($payload['receiver_email'] ?? '')),
                'is_default' => $isDefault,
            ]);
        });
    }

    /**
     * 修改抬头。
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateTitle(User $user, int $titleId, array $payload): InvoiceTitle
    {
        return DB::transaction(function () use ($user, $titleId, $payload): InvoiceTitle {
            $title = $this->findOwnedTitle($user, $titleId);

            $isDefault = array_key_exists('is_default', $payload)
                ? (bool) $payload['is_default']
                : (bool) $title->is_default;

            if ($isDefault && ! $title->is_default) {
                InvoiceTitle::query()
                    ->where('user_id', (int) $user->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $title->fill([
                'title_type' => (string) ($payload['title_type'] ?? $title->title_type),
                'company_name' => trim((string) ($payload['company_name'] ?? $title->company_name)),
                'tax_no' => trim((string) ($payload['tax_no'] ?? $title->tax_no)),
                'bank_name' => trim((string) ($payload['bank_name'] ?? $title->bank_name)),
                'bank_account' => trim((string) ($payload['bank_account'] ?? $title->bank_account)),
                'registered_address' => trim((string) ($payload['registered_address'] ?? $title->registered_address)),
                'registered_phone' => trim((string) ($payload['registered_phone'] ?? $title->registered_phone)),
                'receiver_email' => trim((string) ($payload['receiver_email'] ?? $title->receiver_email)),
                'is_default' => $isDefault,
            ]);

            $title->save();

            return $title;
        });
    }

    /**
     * 删除抬头（软删）。
     *
     * 已提交的申请持有抬头快照，删抬头不影响历史申请。
     */
    public function deleteTitle(User $user, int $titleId): void
    {
        $title = $this->findOwnedTitle($user, $titleId);

        DB::transaction(function () use ($title): void {
            $wasDefault = (bool) $title->is_default;

            $title->delete();

            // 删掉默认抬头后，把最近更新的一条提升为默认，
            // 否则下次开票又没有默认可选。
            if ($wasDefault) {
                $fallback = InvoiceTitle::query()
                    ->where('user_id', (int) $title->user_id)
                    ->orderByDesc('id')
                    ->first();

                if ($fallback !== null) {
                    $fallback->forceFill(['is_default' => true])->save();
                }
            }
        });
    }

    /**
     * 提交开票申请。
     *
     * @param  array<string, mixed>  $payload  invoice_title_id / invoice_kind / invoice_ids / remark
     * @param  array<string, mixed>  $context   trace_id 等
     */
    public function apply(User $user, array $payload, array $context = []): InvoiceApplication
    {
        $titleId = (int) ($payload['invoice_title_id'] ?? 0);
        $invoiceKind = (string) ($payload['invoice_kind'] ?? InvoiceKind::NORMAL);
        $rawIds = $payload['invoice_ids'] ?? [];

        throw_if($titleId <= 0, new BusinessException('请选择发票抬头'));
        throw_if(! array_key_exists($invoiceKind, InvoiceKind::LABELS), new BusinessException('发票类型不正确'));
        throw_if(! is_array($rawIds) || $rawIds === [], new BusinessException('请选择需要开票的账单'));

        // 去重并规范化：客户端重复传同一 ID 不应导致金额算两遍
        // 去重并规范化：客户端重复传同一 ID 不应导致金额算两遍。
        // 上面已校验 $rawIds 非空，去重不会把非空数组变空，无需再判一次。
        $invoiceIds = array_values(array_unique(array_map(
            static fn ($id): int => (int) $id,
            $rawIds
        )));

        $lockKey = 'lock:tax-invoice-apply:'.$user->id;

        try {
            return Cache::lock($lockKey, self::APPLY_LOCK_SECONDS)->block(5, function () use (
                $user,
                $titleId,
                $invoiceKind,
                $invoiceIds,
                $payload,
                $context
            ): InvoiceApplication {
                $title = $this->findOwnedTitle($user, $titleId);

                $missing = $title->missingFieldsFor($invoiceKind);
                throw_if(
                    $missing !== [],
                    new BusinessException('发票抬头信息不完整，缺少：'.implode('、', $missing))
                );

                // 企业抬头必须先完成企业实名：税号与主体名称要能对得上营业执照，
                // 否则开出去的票在税务系统里核不到主体，等于废票。
                // 个人抬头不受此限——个人开票用个人姓名即可。
                if ($title->isCompany()) {
                    throw_if(
                        ! app(\App\Services\Auth\EnterpriseVerificationService::class)->isEnterpriseVerified($user),
                        new BusinessException('企业抬头需要先完成企业实名认证，请前往「实名认证」提交营业执照')
                    );
                }

                return DB::transaction(function () use (
                    $user,
                    $title,
                    $invoiceKind,
                    $invoiceIds,
                    $payload,
                    $context
                ): InvoiceApplication {
                    // 事务内重查账单并加行锁：防止「查询后账单被退款/取消」的竞态，
                    // 也防止同一账单被两个并发申请同时占用。
                    $invoices = Invoice::query()
                        ->where('user_id', (int) $user->id)
                        ->whereIn('id', $invoiceIds)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    throw_if(
                        $invoices->count() !== count($invoiceIds),
                        new BusinessException('部分账单不存在或不属于当前账号')
                    );

                    $totalCents = 0;
                    foreach ($invoiceIds as $invoiceId) {
                        /** @var Invoice $invoice */
                        $invoice = $invoices->get($invoiceId);

                        throw_if(
                            (int) $invoice->status !== InvoiceStatus::PAID,
                            new BusinessException('账单 '.$invoice->invoice_no.' 未支付，不能开票')
                        );

                        throw_if(
                            (string) $invoice->type === 'refund',
                            new BusinessException('退款账单不能开票')
                        );

                        $paidCents = $this->toCents($invoice->paid_amount);
                        throw_if($paidCents <= 0, new BusinessException('账单 '.$invoice->invoice_no.' 实付金额为零，不能开票'));

                        $totalCents += $paidCents;
                    }

                    // 二次校验占用：锁内重查，挡住并发提交
                    $conflictIds = $this->occupiedInvoiceIds((int) $user->id, $invoiceIds);
                    throw_if(
                        $conflictIds !== [],
                        new BusinessException('所选账单中有已提交开票申请的，请刷新后重试')
                    );

                    $application = InvoiceApplication::query()->create([
                        'application_no' => InvoiceApplication::generateApplicationNo(),
                        'user_id' => (int) $user->id,
                        'invoice_title_id' => (int) $title->id,
                        'title_snapshot' => $title->toSnapshot(),
                        'invoice_kind' => $invoiceKind,
                        'amount' => $this->fromCents($totalCents),
                        'currency' => 'CNY',
                        'invoice_ids' => $invoiceIds,
                        'status' => InvoiceApplicationStatus::PENDING,
                        'remark' => trim((string) ($payload['remark'] ?? '')),
                        'trace_id' => (string) ($context['trace_id'] ?? ''),
                    ]);

                    $items = [];
                    foreach ($invoiceIds as $invoiceId) {
                        /** @var Invoice $invoice */
                        $invoice = $invoices->get($invoiceId);

                        $items[] = [
                            'application_id' => (int) $application->id,
                            'invoice_id' => (int) $invoice->id,
                            'amount' => $this->fromCents($this->toCents($invoice->paid_amount)),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }

                    InvoiceApplicationItem::query()->insert($items);

                    return $application;
                });
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            throw new BusinessException('开票申请正在处理中，请勿重复提交');
        }
    }

    /**
     * 取消申请（仅待审核可取消）。
     */
    public function cancel(User $user, int $applicationId, array $context = []): InvoiceApplication
    {
        return DB::transaction(function () use ($user, $applicationId, $context): InvoiceApplication {
            $application = InvoiceApplication::query()
                ->where('user_id', (int) $user->id)
                ->lockForUpdate()
                ->find($applicationId);

            throw_if($application === null, new BusinessException('开票申请不存在'));

            throw_if(
                ! InvoiceApplicationStatus::canCancel((string) $application->status),
                new BusinessException('当前状态不允许取消，已审核的申请请联系客服')
            );

            $application->forceFill([
                'status' => InvoiceApplicationStatus::CANCELLED,
                'remark' => trim((string) $application->remark.' [用户取消]'),
            ])->save();

            Log::info('[开票] 用户取消申请', [
                'application_no' => (string) $application->application_no,
                'user_id' => (int) $user->id,
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ]);

            return $application;
        });
    }

    /**
     * 用户侧申请列表。
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateForUser(User $user, array $filters, int $perPage = 20)
    {
        $query = InvoiceApplication::query()
            ->where('user_id', (int) $user->id)
            ->orderByDesc('id');

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && array_key_exists($status, InvoiceApplicationStatus::LABELS)) {
            $query->where('status', $status);
        }

        return $query->paginate($perPage);
    }

    /**
     * 查询「已被活跃申请占用」的账单 ID。
     *
     * @param  array<int, int>|null  $onlyInvoiceIds  限定只查这些账单（二次校验用）
     * @return array<int, int>
     */
    public function occupiedInvoiceIds(int $userId, ?array $onlyInvoiceIds = null): array
    {
        $query = InvoiceApplicationItem::query()
            ->join('invoice_applications', 'invoice_applications.id', '=', 'invoice_application_items.application_id')
            ->where('invoice_applications.user_id', $userId)
            ->whereIn('invoice_applications.status', InvoiceApplicationStatus::OCCUPYING);

        if ($onlyInvoiceIds !== null) {
            $query->whereIn('invoice_application_items.invoice_id', $onlyInvoiceIds);
        }

        return $query->pluck('invoice_application_items.invoice_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 取属于该用户的抬头，否则 404 语义。
     *
     * 用 BusinessException 而不是 403：不向调用方暴露「这个 ID 存在但不属于你」，
     * 越权探测拿不到有效信息。
     */
    private function findOwnedTitle(User $user, int $titleId): InvoiceTitle
    {
        $title = InvoiceTitle::query()
            ->where('user_id', (int) $user->id)
            ->find($titleId);

        throw_if($title === null, new BusinessException('发票抬头不存在'));

        return $title;
    }

    /**
     * @return array<string, mixed>
     */
    private function titlePayload(InvoiceTitle $title): array
    {
        return [
            'id' => (int) $title->id,
            'title_type' => (string) $title->title_type,
            'title_type_label' => $title->isCompany() ? '企业' : '个人',
            'company_name' => (string) $title->company_name,
            'tax_no' => (string) $title->tax_no,
            'bank_name' => (string) $title->bank_name,
            'bank_account' => (string) $title->bank_account,
            'registered_address' => (string) $title->registered_address,
            'registered_phone' => (string) $title->registered_phone,
            'receiver_email' => (string) $title->receiver_email,
            'is_default' => (bool) $title->is_default,
        ];
    }

    /**
     * 金额转整数分。
     *
     * 全程走整数分而不是 float：开票金额要和税务对账，
     * float 在累加时会出现 0.01 级别的漂移，账就对不上。
     */
    private function toCents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        // 用字符串运算避免 float 中转：decimal 字段读出来是字符串，直接按小数点切分
        $string = (string) $value;
        $negative = str_starts_with($string, '-');
        $string = ltrim($string, '-+');

        $parts = explode('.', $string, 2);
        $integer = (int) ($parts[0] === '' ? '0' : $parts[0]);
        $fraction = $parts[1] ?? '';
        $fraction = str_pad(substr($fraction.'000', 0, 3), 3, '0');

        // 第三位用于四舍五入（decimal(12,2) 不会有第三位，但防御性处理）
        $cents = $integer * 100 + (int) substr($fraction, 0, 2);
        if ((int) substr($fraction, 2, 1) >= 5) {
            $cents++;
        }

        return $negative ? -$cents : $cents;
    }

    private function fromCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
