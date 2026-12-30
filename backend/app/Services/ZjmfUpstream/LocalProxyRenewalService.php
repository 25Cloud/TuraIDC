<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Provisioning\ServiceRenewService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** 直连财务续费每步重登。履约前不返回完成，否则下游会自行推算到期时间。 */
final class LocalProxyRenewalService
{
    private const PREFIX = 'zjmf-lr:';

    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly ServiceRenewService $renewals,
        private readonly CreditService $credit,
    ) {}

    public static function owns(Invoice $invoice): bool
    {
        return InvoiceType::normalize((string) $invoice->type) === InvoiceType::RENEW
            && str_starts_with((string) $invoice->idempotency_key, self::PREFIX);
    }

    public function renew(User $user, array $data): array
    {
        $cycle = array_search($data['billingcycles'], Service::SUPPORTED_RENEW_BILLING_CYCLES, true)
            ?: BillingCycle::normalize($data['billingcycles']);
        if (! array_key_exists($cycle, Service::SUPPORTED_RENEW_BILLING_CYCLES)) {
            throw new BusinessException('续费周期无效');
        }
        $months = BillingCycle::months($cycle);
        $seconds = (int) $data['duration'];
        if (! $months || $seconds < $months * 28 * 86400 || $seconds > $months * 31 * 86400) {
            throw new BusinessException('续费周期和时长不匹配');
        }

        return DB::transaction(function () use ($user, $data, $cycle, $seconds): array {
            [$service, $binding] = $this->access->resolve($user, (int) $data['hostid'], true);
            $requestId = $data['idempotency_key'] ?? null;
            $key = $requestId === null ? null : $this->key($binding, $requestId);
            if ($key !== null) {
                $existing = Invoice::withTrashed()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
            } else {
                // 无键旧请求无法区分付款丢响应与再次下单。未付单始终复用；已付已履约单
                // 仅在其覆盖当前到期窗口时回放，不能凭 10 分钟时间窗重复收款。
                $base = Invoice::query()->where('user_id', $user->id)->where('service_id', $service->id)
                    ->where('type', InvoiceType::RENEW)->where('billing_cycle', $cycle)
                    ->where('idempotency_key', 'like', self::PREFIX.'u%');
                $existing = (clone $base)->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])->latest('id')->first();
                if (! $existing) {
                    $paid = (clone $base)->where('status', InvoiceStatus::PAID)->latest('id')->first();
                    if ($paid && (! $this->renewals->isRenewInvoiceFulfilled($paid, $service)
                        || $this->coversCurrentWindow($paid, $service))) {
                        $existing = $paid;
                    }
                }
            }
            if ($existing) {
                $snapshot = is_array($existing->config_snapshot ?? null) ? $existing->config_snapshot : [];
                if ($existing->billing_cycle !== $cycle || ($snapshot['local_duration'] ?? null) !== $seconds) {
                    throw new BusinessException('重复续费请求的周期或时长已变化');
                }
                if ((int) $existing->status === InvoiceStatus::PAID) {
                    $this->markPaidWindow($existing, $service);
                    $existing->refresh();
                }

                return $this->receipt($existing, $service, $binding);
            }
            $this->access->assertEnabled();
            $this->assertRenewable($service);
            // 不让通用续费流程复用、取消其他渠道的未付单，或在前一笔待履约时跨周期收款。
            $pending = Invoice::query()->where('user_id', $user->id)->where('service_id', $service->id)->where('type', InvoiceType::RENEW);
            if ((clone $pending)->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])->exists()) {
                throw new BusinessException('该主机已有未付续费账单，请先核对原单');
            }
            $paid = $pending->where('status', InvoiceStatus::PAID)->latest('id')->first();
            if ($paid && ! $this->renewals->isRenewInvoiceFulfilled($paid, $service)) {
                throw new BusinessException('已有续费扣款尚未履约，请先核对原单');
            }
            $key ??= $this->key($binding, null);
            $invoice = $this->renewals->createRenewInvoiceForUser($user, (int) $service->id, $cycle,
                context: ['trace_id' => $key, 'source' => 'zjmf_local'], rejectBlockingPaidInvoice: true);
            if ($invoice->trace_id !== $key || $invoice->idempotency_key !== null || (int) $invoice->status !== InvoiceStatus::UNPAID) {
                throw new BusinessException('续费账单与本次请求不一致');
            }
            $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
            $invoice->forceFill([
                'idempotency_key' => $key,
                'config_snapshot' => array_merge($snapshot, [
                    'local_identity' => $binding->payload['identity'],
                    'local_cycle' => $cycle,
                    'local_duration' => $seconds,
                    'local_before_due' => $this->timestamp($service->expires_at),
                ]),
            ])->save();

            return $this->receipt($invoice, $service, $binding);
        }, 3);
    }

    public function pay(User $user, int $invoiceId): array
    {
        $invoice = Invoice::query()->where('user_id', $user->id)->where('type', InvoiceType::RENEW)->find($invoiceId);
        if (! $invoice || ! self::owns($invoice)) {
            throw new BusinessException('本地代理续费账单不存在');
        }
        [$service, $binding] = $this->access->resolve($user, (int) $invoice->service_id);
        $this->checkInvoice($invoice, $service, $binding);
        if ((int) $invoice->status !== InvoiceStatus::PAID) {
            $this->credit->payOrRecover($invoice, $user, (string) $binding->payload['identity']);
            [$service, $binding] = $this->access->resolve($user, (int) $invoice->service_id);
        }
        $this->markPaidWindow($invoice, $service);
        $invoice->refresh();

        return $this->receipt($invoice, $service, $binding, requirePaid: true);
    }

    /** 已履约续费只覆盖其实际延长到的那一个到期窗口；过期或 expires_at 改变后须允许下一笔。 */
    private function coversCurrentWindow(Invoice $invoice, Service $service): bool
    {
        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $beforeDue = (int) ($snapshot['local_before_due'] ?? 0);
        $dueAfter = $snapshot['local_due_after'] ?? null;
        $due = $this->timestamp($service->expires_at);
        if ($beforeDue <= 0 || $due <= $beforeDue || $due <= now()->timestamp) {
            return false;
        }
        if (is_int($dueAfter)) {
            return $due === $dueAfter;
        }
        // 兼容未保存 local_due_after 的旧已付单：仅最新已付续费可认作覆盖当前窗口，回放时补记该值。
        $latest = Invoice::query()->where('user_id', $service->user_id)->where('service_id', $service->id)
            ->where('type', InvoiceType::RENEW)->where('status', InvoiceStatus::PAID)->latest('id')->first();

        return $latest instanceof Invoice && (int) $latest->id === (int) $invoice->id;
    }

    private function markPaidWindow(Invoice $invoice, Service $service): void
    {
        if ((int) $invoice->status !== InvoiceStatus::PAID
            || ! $this->renewals->isRenewInvoiceFulfilled($invoice, $service)) {
            return;
        }
        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $beforeDue = (int) ($snapshot['local_before_due'] ?? 0);
        $due = $this->timestamp($service->expires_at);
        if ($beforeDue > 0 && $due > $beforeDue && ! isset($snapshot['local_due_after'])) {
            $invoice->forceFill(['config_snapshot' => array_merge($snapshot, ['local_due_after' => $due])])->save();
        }
    }

    /** 在余额付款的原事务中校验，任一不符都会回滚扣款。 */
    public function confirmPayment(Invoice $invoice, ?string $identity): void
    {
        if ($identity === null) {
            throw new BusinessException('请从财务本地代理支付续费原单');
        }
        $user = User::findOrFail($invoice->user_id);
        [$service, $binding] = $this->access->resolve($user, (int) $invoice->service_id, true);
        if (! hash_equals((string) ($binding->payload['identity'] ?? ''), $identity)) {
            throw new BusinessException('续费绑定已变更');
        }
        $this->checkInvoice($invoice, $service, $binding);
        // 与扣款一起保存，防止余额已扣而进程在触发履约前中断。
        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $invoice->config_snapshot = array_merge($snapshot, [
            'fulfillment_pending' => true, 'fulfillment_type' => InvoiceType::RENEW,
        ]);
    }

    private function checkInvoice(Invoice $invoice, Service $service, ZjmfUpstreamBinding $binding): void
    {
        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        if ($invoice->trashed() || ! self::owns($invoice)
            || (int) $invoice->service_id !== (int) $service->id || (int) $invoice->product_id !== (int) $service->product_id
            || (int) $invoice->user_id !== (int) $service->user_id
            || ! is_int($snapshot['local_before_due'] ?? null)
            || ($snapshot['local_identity'] ?? null) !== ($binding->payload['identity'] ?? null)
            || ($snapshot['local_cycle'] ?? null) !== $invoice->billing_cycle
            || ($snapshot['local_renew_amount'] ?? null) !== Money::format($invoice->amount)
            || ! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE, InvoiceStatus::PAID], true)) {
            throw new BusinessException('续费原单已关闭或绑定、周期、金额不一致');
        }
        if ((int) $invoice->status === InvoiceStatus::PAID) {
            if (! Money::equals($invoice->paid_amount, $invoice->amount)) {
                throw new BusinessException('续费账单实付金额不一致，请核对原单');
            }
        } else {
            $this->access->assertEnabled();
            $this->assertRenewable($service);
            if ($invoice->trace_id !== $invoice->idempotency_key || ! Money::equals($invoice->paid_amount, 0)
                || $this->timestamp($service->expires_at) !== $snapshot['local_before_due']) {
                throw new BusinessException('主机到期时间或已付金额已变化，请核对原单');
            }
        }
    }

    private function receipt(Invoice $invoice, Service $service, ZjmfUpstreamBinding $binding, bool $requirePaid = false): array
    {
        $this->checkInvoice($invoice, $service, $binding);
        $data = ['invoiceid' => (int) $invoice->id, 'amount' => Money::format($invoice->amount)];
        if ((int) $invoice->status !== InvoiceStatus::PAID) {
            if ($requirePaid) {
                throw new BusinessException('未能确认付款，请核对续费原单');
            }

            return ['status' => 200, 'msg' => '续费账单已创建', 'data' => $data + ['invoice_status' => 'Unpaid']];
        }
        $due = $this->timestamp($service->expires_at);
        $beforeDue = (int) ($invoice->config_snapshot['local_before_due'] ?? 0);
        if (! $this->renewals->isRenewInvoiceFulfilled($invoice, $service) || $due <= $beforeDue) {
            return ['status' => 400, 'msg' => '已扣款，续费结果待确认，请核对原单', 'data' => $data];
        }

        return ['status' => 200, 'msg' => '续费已完成', 'data' => $data + ['invoice_status' => 'Paid', 'nextduedate' => $due]];
    }

    private function assertRenewable(Service $service): void
    {
        $order = $service->order;
        if (! $service->expires_at || ! $order instanceof Order || (int) $order->status !== OrderStatus::COMPLETED
            || DownstreamLifecycleService::hasPendingOperation($service)
            || ! in_array((int) $service->status, [ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true)) {
            throw new BusinessException('主机当前状态无法续费');
        }
    }

    private function key(ZjmfUpstreamBinding $binding, ?string $requestId): string
    {
        $prefix = self::PREFIX.($requestId === null ? 'u' : 'k');
        $parts = [$binding->user_id, $binding->id, $binding->service_id, $requestId ?? bin2hex(random_bytes(16))];

        return $prefix.substr(hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR)), 0, 64 - strlen($prefix));
    }

    private function timestamp(mixed $value): int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_string($value) && trim($value) !== '') {
            return strtotime($value) ?: 0;
        }

        return 0;
    }
}
