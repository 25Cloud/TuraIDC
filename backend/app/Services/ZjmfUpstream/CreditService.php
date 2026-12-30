<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Exceptions\BusinessException;
use App\Jobs\ProcessPaidOrderFulfillmentJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Finance\PaymentService;
use App\Services\Provisioning\ServiceRenewService;
use App\Support\PublicHttpUrl;
use Illuminate\Support\Facades\Log;

/**
 * 上游余额支付（被魔方财务对接）：/apply_credit、/apply_credit_limit。
 *
 * 协议语义（对齐魔方财务自身作为上游时的 PayController::applyCredit）：
 *   use_credit=1 且余额足够 → 扣余额、账单置已付、触发开通，返回 status=1001 + data.hostid[0]=Service id
 *   use_credit=1 且余额不足 → 账单保持待支付，返回 status=200（enough=1 时返回 400）
 *   use_credit=0            → 撤销余额使用，返回 status=200 + data.invoiceid
 * 魔方财务把 1001 映射为成功并用 hostid[0] 回填本地 dcimid，因此只有账单
 * 已真正履约（新购已生成服务 / 续费已续上）才允许返回该码。
 */
class CreditService
{
    public function __construct(
        private readonly PaymentService $payment,
        private readonly CartService $cart,
        private readonly ServiceRenewService $renewService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    /**
     * 魔方 3.7.6 续费通道的账单查询（POST /check_order，body: {id}）。
     * 响应形态按下游插件解析口径：业务码 1001 表示已付，data.invoices.status 给字符串状态。
     * 仅查询不扣款——扣款走 /pay 或 /apply_credit。
     */
    public function checkOrder(User $user, array $data): array
    {
        $invoiceId = (int) ($data['id'] ?? 0);

        if ($invoiceId <= 0) {
            return ['status' => 400, 'msg' => '参数缺失'];
        }

        $invoice = Invoice::query()
            ->where('user_id', (int) $user->id)
            ->find($invoiceId);

        if (! $invoice instanceof Invoice) {
            return ['status' => 400, 'msg' => '账单不存在'];
        }

        $paid = (int) $invoice->status === InvoiceStatus::PAID;

        return [
            'status' => $paid ? 1001 : 200,
            'msg' => $paid ? '支付完成' : '未支付',
            'data' => [
                'invoiceid' => $invoiceId,
                'invoices' => ['status' => $paid ? 'paid' : 'unpaid'],
            ],
        ];
    }

    public function applyCredit(User $user, array $data): array
    {
        $invoiceId = (int) ($data['invoiceid'] ?? 0);
        $useCredit = (bool) ($data['use_credit'] ?? 0);
        $enough = (bool) ($data['enough'] ?? 0);

        // 配置升降级降级/平级（差价<=0）时 checkout_config_upgrade 返回 invoiceid=0，
        // 魔方财务仍会照常调用 apply_credit，此处幂等放行，不查账单、不落库。
        if ($invoiceId <= 0) {
            if (! $useCredit) {
                return ['status' => 200, 'msg' => '操作成功', 'data' => ['invoiceid' => 0]];
            }

            return ['status' => 1001, 'msg' => '无需支付', 'data' => ['hostid' => [], 'invoiceid' => 0]];
        }

        $invoice = Invoice::query()
            ->where('user_id', (int) $user->id)
            ->find($invoiceId);

        if (! $invoice instanceof Invoice) {
            return ['status' => 400, 'msg' => '账单不存在'];
        }

        // 原生 /v10 新购账单只能由 /v10/console/v1/pay 按原绑定支付；
        // 旧财务协议（另一套 JWT/绑定语义）不得跨协议扣款或查询开通回执。
        if (LocalProxyRenewalService::owns($invoice)) {
            return ['status' => 400, 'msg' => '请从财务本地代理使用原账单余额支付'];
        }
        if (DownstreamOrderIdentity::isPurchaseInvoice($invoice)) {
            return ['status' => 400, 'msg' => DownstreamOrderIdentity::isLocalPurchase($invoice)
                ? '请从财务本地代理使用原账单余额支付'
                : '请使用 V10 协议原订单支付'];
        }

        // 撤销余额使用（协议兼容：恢复账单原价）
        if (! $useCredit) {
            return ['status' => 200, 'msg' => '操作成功', 'data' => ['invoiceid' => $invoiceId]];
        }

        $alreadyPaid = (int) $invoice->status === InvoiceStatus::PAID;
        try {
            if (! $alreadyPaid) {
                $this->payByBalanceOrRecover($invoice, $user);
                $this->recordDownstream($invoice, $data);
            }

            $this->persistConfigUpgrade($invoice);

            return $this->paidPaymentResult($invoice);
        } catch (\Throwable $exception) {
            $message = (string) $exception->getMessage();
            $insufficient = str_contains($message, '余额不足')
                || str_contains($message, 'balance') && str_contains($message, 'insufficient');

            if ($insufficient) {
                if ($enough) {
                    return ['status' => 400, 'msg' => '余额不足'];
                }

                return ['status' => 200, 'msg' => '使用余额成功', 'data' => ['invoiceid' => $invoiceId]];
            }

            Log::warning('[zjmf-upstream] 余额支付失败', [
                'user_id' => (int) $user->id,
                'invoice_id' => $invoiceId,
                'error' => $message,
            ]);

            return ['status' => 400, 'msg' => $message];
        }
    }

    /**
     * 扣余额并在异常后按数据库状态恢复；返回本次调用是否实际完成了直接支付。
     * 供 V10 原生余额支付与旧 /apply_credit 共用，避免两份不同的错误恢复逻辑。
     */
    public function payOrRecover(Invoice $invoice, User $user, ?string $localIdentity = null): bool
    {
        try {
            retry(3, fn () => $this->payment->payByBalance($invoice, $user, [
                'trace_id' => 'zjmf:'.(int) $user->id.':'.$invoice->id,
                'operator' => '智简魔方财务API',
                'operator_name' => '智简魔方财务API',
                'local_purchase_identity' => $localIdentity,
            ]), 0, fn (\Throwable $error) => $error instanceof BusinessException && $error->getErrorCode() === 40900);
        } catch (\Throwable $exception) {
            if ((int) $invoice->refresh()->status !== InvoiceStatus::PAID) {
                throw $exception;
            }
            Log::warning('[zjmf-upstream] 余额支付异常后确认账单已付', [
                'invoice_id' => (int) $invoice->id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
        $invoice->refresh();

        return true;
    }

    /**
     * 扣余额；并发导致的已付或「扣款已提交、同步履约才抛错」按数据库已付状态继续，
     * 不能把真实已付账单误报成支付失败（否则下游会重复发起支付）。
     */
    private function payByBalanceOrRecover(Invoice $invoice, User $user): void
    {
        $this->payOrRecover($invoice, $user);
    }

    /**
     * 已付账单的回执：新购服务尚未生成、续费尚未履约时不得回 1001；
     * 已履约或已真实支付成功仍按原合同语义返回 1001 + hostid。
     *
     * @return array<string, mixed>
     */
    private function paidPaymentResult(Invoice $invoice): array
    {
        $invoiceId = (int) $invoice->id;
        $type = InvoiceType::normalize((string) $invoice->type);

        if ($type === InvoiceType::RENEW && ! $this->renewService->isRenewInvoiceFulfilled($invoice)) {
            return [
                'status' => 400,
                'msg' => '续费账单已支付，尚未履约，请勿重复支付',
                'data' => ['invoiceid' => $invoiceId],
            ];
        }

        $serviceId = $this->resolveServiceIdWithFulfillment($invoice);
        if ($serviceId <= 0 && $type === InvoiceType::NEW_PURCHASE) {
            return [
                'status' => 400,
                'msg' => '账单已支付，服务尚未生成，请重试原账单',
                'data' => ['invoiceid' => $invoiceId],
            ];
        }

        if ($serviceId > 0) {
            $this->cart->bindService($invoiceId, $serviceId);
        }

        return [
            'status' => 1001,
            'msg' => '支付完成',
            'data' => [
                'hostid' => $serviceId > 0 ? [$serviceId] : [],
                'invoiceid' => $invoiceId,
            ],
        ];
    }

    /**
     * 信用额支付：TuraIDC 暂不支持信用额记账，返回业务失败。
     *
     * 魔方财务在 apply_credit（余额不足）之后才调本接口，并把本响应的 msg
     * 作为下游开通失败的最终原因展示。此前返回「暂不支持信用额支付」会把
     * 真实原因（余额不足）掩盖掉，下游操作者无从排查。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function applyCreditLimit(User $user, array $data): array
    {
        $invoiceId = (int) ($data['invoiceid'] ?? 0);

        $invoice = Invoice::query()
            ->where('user_id', (int) $user->id)
            ->find($invoiceId);

        if (! $invoice instanceof Invoice) {
            return ['status' => 400, 'msg' => '账单不存在'];
        }

        if (LocalProxyRenewalService::owns($invoice)) {
            return ['status' => 400, 'msg' => '请从财务本地代理使用原账单余额支付'];
        }
        if (DownstreamOrderIdentity::isPurchaseInvoice($invoice)) {
            return ['status' => 400, 'msg' => DownstreamOrderIdentity::isLocalPurchase($invoice)
                ? '请从财务本地代理使用原账单余额支付'
                : '请使用 V10 协议原订单支付'];
        }

        return ['status' => 400, 'msg' => '上游账户余额不足，且暂不支持信用额支付，请为对接账户充值后重试'];
    }

    /**
     * 配置升级账单支付成功后，把升级后的配置写回服务主账单 config_snapshot，
     * 使下次 upgrade_config_post 的差价计算基于最新配置。
     */
    private function persistConfigUpgrade(Invoice $invoice): void
    {
        if ((string) $invoice->type !== InvoiceType::UPGRADE) {
            return;
        }

        $snapshot = is_array($invoice->config_pricing_snapshot ?? null) ? $invoice->config_pricing_snapshot : [];
        $meta = is_array($snapshot['meta'] ?? null) ? $snapshot['meta'] : [];
        if (($meta['kind'] ?? '') !== 'config_upgrade') {
            return;
        }

        $config = $meta['config'] ?? null;
        $serviceId = (int) $invoice->service_id;
        if (! is_array($config) || $serviceId <= 0) {
            return;
        }

        $service = Service::query()->with('invoice')->find($serviceId);
        if (! $service instanceof Service || ! $service->invoice instanceof Invoice) {
            return;
        }

        $current = is_array($service->invoice->config_snapshot ?? null) ? $service->invoice->config_snapshot : [];
        $kept = array_intersect_key($current, array_flip([
            'product_full_path', 'product_path_segments',
            'first_product_group_name', 'second_product_group_name', 'third_product_group_name',
        ]));

        $service->invoice->update(['config_snapshot' => array_merge($config, $kept)]);
    }

    private function resolveServiceId(Invoice $invoice): int
    {
        $invoice->loadMissing('service', 'order');

        if ($invoice->service instanceof Service) {
            return (int) $invoice->service->id;
        }

        if ($invoice->order instanceof Order) {
            $orderServiceId = (int) ($invoice->order->getAttribute('service_id') ?? 0);
            if ($orderServiceId > 0) {
                return $orderServiceId;
            }
        }

        return (int) ZjmfUpstreamBinding::query()
            ->where('invoice_id', (int) $invoice->id)
            ->value('service_id');
    }

    /**
     * 解析服务 id；解析不到且账单已付时补一次同步履约再重查。
     *
     * 魔方财务用本响应的 data.hostid[0] 回填本地 dcimid，之后暂停/续费/控制
     * 全部以该 id 调用。若履约走了异步队列（或同步开通失败被队列兜底），
     * 支付完成时服务还没创建，返回空 hostid 会让下游 dcimid 永远是 0，
     * 表现为「暂停失败 / 服务不存在」。履约内部有订单级锁与状态幂等，
     * 重复触发安全。
     */
    private function resolveServiceIdWithFulfillment(Invoice $invoice): int
    {
        $serviceId = $this->resolveServiceId($invoice);
        if ($serviceId > 0) {
            return $serviceId;
        }

        $orderId = (int) ($invoice->order?->id ?? 0);
        if ($orderId <= 0) {
            return 0;
        }

        try {
            ProcessPaidOrderFulfillmentJob::dispatchSync($orderId);
        } catch (\Throwable $exception) {
            Log::warning('[zjmf-upstream] 补偿履约失败', [
                'invoice_id' => (int) $invoice->id,
                'order_id' => $orderId,
                'error' => $exception->getMessage(),
            ]);

            return 0;
        }

        return $this->resolveServiceId($invoice->refresh());
    }

    /**
     * 支付成功后回填下游回调信息，供状态变更/工单回复推送使用。
     *
     * @param  array<string, mixed>  $data
     */
    private function recordDownstream(Invoice $invoice, array $data): void
    {
        $url = trim((string) ($data['downstream_url'] ?? ''));
        if ($url === '') {
            return;
        }

        // SSRF 防线：回推地址是后续状态推送的 POST 目标，不能指向内网/回环/保留地址。
        // 该调用位于 apply_credit 的支付成功分支里，绝不能抛出——抛了会被外层
        // 「余额支付失败」分支接住并返回 400，把已成功的支付说成失败。
        try {
            PublicHttpUrl::assertPublicTarget($url);
        } catch (BusinessException $exception) {
            Log::warning('[zjmf-upstream] 下游回推地址被拒绝', [
                'user_id' => (int) $invoice->user_id,
                'invoice_id' => (int) $invoice->id,
                'url' => $url,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        try {
            ZjmfUpstreamBinding::query()->updateOrCreate(
                ['user_id' => (int) $invoice->user_id, 'invoice_id' => (int) $invoice->id],
                [
                    'downstream_url' => rtrim($url, '/'),
                    'downstream_token' => (string) ($data['downstream_token'] ?? ''),
                    'downstream_id' => (int) ($data['downstream_id'] ?? 0),
                ]
            );
        } catch (\Throwable $exception) {
            Log::warning('[zjmf-upstream] 下游绑定记录失败', [
                'user_id' => (int) $invoice->user_id,
                'invoice_id' => (int) $invoice->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
