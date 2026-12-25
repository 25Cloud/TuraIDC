<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Models\Supplier;
use App\Services\Integrations\Support\ProviderErrorMapper;
use App\Services\Upstream\ProviderKey;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class ZjmfRenewService
{
    private const RENEWAL_DURATION_BY_BILLING_CYCLE = BillingCycle::RENEWABLE_MONTHS;

    private const RENEWABLE_CYCLES_CACHE_TTL_SECONDS = 300;

    private const UPSTREAM_HTTP_CODE_META_KEY = ZjmfUpstreamResponse::HTTP_CODE_META_KEY;

    public function __construct(
        private readonly ZjmfFinanceTransport $transport,
    ) {}

    public function renewHost(Supplier $supplier, int $hostId, string $billingCycle): array
    {
        return $this->submitRenewal($supplier, $hostId, $billingCycle, $this->transport->login($supplier));
    }

    /**
     * 上游认可的该主机可续周期（/host/renewpage 的 data.cycle）。
     *
     * 上游不可达、响应异常或结构不符合预期时返回 null，调用方应回退本地周期集合，
     * 保证续费预览/建单不因上游抖动而失败；上游明确返回的空列表会原样缓存并返回，
     * 表示该主机（如金额被单独改过的主机）只允许按当前周期续费。
     *
     * @return list<string>|null
     */
    public function renewableCycles(Supplier $supplier, int $hostId): ?array
    {
        $cacheKey = sprintf('zjmf_finance:renewable_cycles:%d:%d', (int) $supplier->id, $hostId);

        return Cache::remember(
            $cacheKey,
            now()->addSeconds(self::RENEWABLE_CYCLES_CACHE_TTL_SECONDS),
            fn (): ?array => $this->fetchRenewableCycles($supplier, $hostId),
        );
    }

    private function fetchRenewableCycles(Supplier $supplier, int $hostId): ?array
    {
        try {
            $response = $this->transport->getRenewPage($supplier, $hostId, $this->transport->login($supplier));
            $this->assertUpstreamSuccess($response, [200], '读取上游可续周期');
        } catch (\Throwable $exception) {
            Log::warning('[ZJMF 财务续费] 读取上游可续周期失败，续费周期回退本地集合', [
                'supplier_id' => (int) $supplier->id,
                'host_id' => $hostId,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return null;
        }

        $payload = $this->extractPayload($response);
        $cycles = $payload['cycle'] ?? $response['cycle'] ?? null;
        if (! is_array($cycles)) {
            Log::warning('[ZJMF 财务续费] 上游可续周期响应结构异常，续费周期回退本地集合', [
                'supplier_id' => (int) $supplier->id,
                'host_id' => $hostId,
            ]);

            return null;
        }

        $billingCycles = [];
        foreach ($cycles as $cycle) {
            $billingCycle = strtolower(trim((string) ($cycle['billingcycle'] ?? '')));
            if ($billingCycle !== '' && ! in_array($billingCycle, $billingCycles, true)) {
                $billingCycles[] = $billingCycle;
            }
        }

        return $billingCycles;
    }

    public function renewServiceInvoice(Supplier $supplier, int $hostId, string $billingCycle): array
    {
        $jwt = $this->transport->login($supplier);
        $renewResponse = $this->submitRenewal($supplier, $hostId, $billingCycle, $jwt);
        $this->assertUpstreamSuccess($renewResponse, [200], '提交上游续费');

        $renewPayload = $this->extractPayload($renewResponse);
        $upstreamInvoiceId = $this->extractInvoiceId($renewResponse, $renewPayload);
        throw_if($upstreamInvoiceId <= 0, new BusinessException('上游未返回续费账单 ID'));

        $payment = $this->extractPaymentMethod($renewResponse, $renewPayload);
        $recoveryContext = $this->buildRecoveryContext($payment);

        try {
            $paymentResponse = $this->payAndCheckInvoice($supplier, $upstreamInvoiceId, $payment, $jwt);
        } catch (\Throwable $exception) {
            return $this->pendingRenewalInvoice(
                $upstreamInvoiceId,
                $renewResponse,
                [],
                $recoveryContext,
                $exception instanceof BusinessException
                    ? $exception->getMessage()
                    : '使用供应商余额支付续费账单失败',
            );
        }

        $paymentStatus = $this->extractPaymentStatus($paymentResponse);
        $paymentCompleted = $this->isPaymentCompleted($paymentResponse);

        return [
            'upstream_invoice_id' => $upstreamInvoiceId,
            'upstream_amount' => $this->extractUpstreamAmount($renewResponse, $renewPayload),
            'renew_response' => $renewResponse,
            'fund_response' => $paymentResponse,
            'fund_status' => $paymentStatus,
            'payment_completed' => $paymentCompleted,
            'fund_error' => $paymentCompleted ? '' : '上游续费账单仍未支付完成，请检查供应商余额',
            'recovery_context' => $recoveryContext,
            'host_detail' => $paymentCompleted
                ? $this->readHostDetailSafely($supplier, $hostId, $jwt, $upstreamInvoiceId)
                : [],
        ];
    }

    /**
     * 尽力提取上游续费实扣金额用于对账：上游字段名不统一，尝试常见金额键，
     * 取到数值则返回两位小数字符串，取不到返回空串（不阻断续费流程）。
     *
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $payload
     */
    private function extractUpstreamAmount(array $response, array $payload): string
    {
        foreach ([$payload, $response, $this->extractPayload($response)] as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            foreach (['total', 'total_fee', 'amount', 'money', 'subtotal', 'order_amount'] as $key) {
                if (isset($candidate[$key]) && is_numeric($candidate[$key])) {
                    return number_format((float) $candidate[$key], 2, '.', '');
                }
            }
        }

        return '';
    }

    public function recoverRenewInvoice(Supplier $supplier, int $hostId, int $upstreamInvoiceId): ?array
    {
        return $this->recoverRenewInvoiceWithContext($supplier, $hostId, $upstreamInvoiceId);
    }

    public function recoverRenewInvoiceWithContext(
        Supplier $supplier,
        int $hostId,
        int $upstreamInvoiceId,
        array $recoveryContext = [],
    ): ?array {
        if ($upstreamInvoiceId <= 0) {
            return null;
        }

        $jwt = $this->transport->login($supplier);
        $paymentResponse = $this->checkInvoicePayment($supplier, $upstreamInvoiceId, $jwt);

        if (! $this->isPaymentCompleted($paymentResponse)) {
            $payment = trim((string) ($recoveryContext['payment'] ?? ''));
            if ($payment === '') {
                return $this->recoveredPendingInvoice($upstreamInvoiceId, $paymentResponse, '上游续费账单仍未支付完成，请检查供应商余额');
            }

            try {
                $paymentResponse = $this->payAndCheckInvoice($supplier, $upstreamInvoiceId, $payment, $jwt);
            } catch (\Throwable $exception) {
                return $this->recoveredPendingInvoice(
                    $upstreamInvoiceId,
                    [],
                    $exception instanceof BusinessException
                        ? $exception->getMessage()
                        : '恢复供应商余额支付续费账单失败',
                );
            }
        }

        $paymentCompleted = $this->isPaymentCompleted($paymentResponse);

        return [
            'upstream_invoice_id' => $upstreamInvoiceId,
            'fund_response' => $paymentResponse,
            'fund_status' => $this->extractPaymentStatus($paymentResponse),
            'host_detail' => $paymentCompleted
                ? $this->readHostDetailSafely($supplier, $hostId, $jwt, $upstreamInvoiceId)
                : [],
            'recovered' => true,
            'funded' => $paymentCompleted,
            'payment_completed' => $paymentCompleted,
            'fund_error' => $paymentCompleted ? '' : '上游续费账单仍未支付完成，请检查供应商余额',
        ];
    }

    private function submitRenewal(Supplier $supplier, int $hostId, string $billingCycle, string $jwt): array
    {
        return $this->transport->post($supplier, '/host/renew', $this->buildRenewPayload($hostId, $billingCycle), $jwt);
    }

    private function buildRenewPayload(int $hostId, string $billingCycle): array
    {
        $billingCycle = strtolower(trim($billingCycle));
        $duration = self::RENEWAL_DURATION_BY_BILLING_CYCLE[$billingCycle] ?? null;
        throw_if($duration === null, new BusinessException('不支持的续费周期'));

        return [
            'hostid' => $hostId,
            'billingcycles' => $billingCycle,
            'duration' => $duration,
        ];
    }

    private function payAndCheckInvoice(Supplier $supplier, int $upstreamInvoiceId, string $payment, string $jwt): array
    {
        $this->payInvoiceWithBalance($supplier, $upstreamInvoiceId, $payment, $jwt);

        return $this->checkInvoicePayment($supplier, $upstreamInvoiceId, $jwt);
    }

    private function payInvoiceWithBalance(Supplier $supplier, int $upstreamInvoiceId, string $payment, string $jwt): void
    {
        throw_if(trim($payment) === '', new BusinessException('上游未返回续费付款方式'));

        $this->transport->requestText($supplier, 'POST', '/pay', [
            'invoiceid' => $upstreamInvoiceId,
            'use_credit' => 1,
            'payment' => $payment,
            'use_credit_limit' => 0,
        ], $jwt, [], [
            'action' => 'billing',
            'pay' => 'true',
        ]);
    }

    private function checkInvoicePayment(Supplier $supplier, int $upstreamInvoiceId, string $jwt): array
    {
        // 账单查询必须保留 HTTP 状态：/check_order 既可能回业务码（1000 已付、1001 支付失败），
        // 也可能回账单对象（data.invoices.status=paid）；上游 5xx 时不能凭业务码判「已付」。
        $response = ZjmfUpstreamResponse::withHttpCode(
            $this->transport->requestWithMeta($supplier, 'POST', '/check_order', ['id' => $upstreamInvoiceId], $jwt)
        );
        $status = $this->extractPaymentStatus($response);

        // 业务码 0 表示上游没给判定，此时只按 HTTP 状态挡硬失败
        if (! in_array($status, [0, 200, 1000, 1001], true)
            || ! ZjmfUpstreamResponse::hasSuccessfulHttpStatus($response)) {
            $this->assertUpstreamSuccess($response, [200, 1000, 1001], '确认上游续费账单支付状态');
        }

        return $response;
    }

    private function pendingRenewalInvoice(
        int $upstreamInvoiceId,
        array $renewResponse,
        array $paymentResponse,
        array $recoveryContext,
        string $error,
    ): array {
        return [
            'upstream_invoice_id' => $upstreamInvoiceId,
            'renew_response' => $renewResponse,
            'fund_response' => $paymentResponse,
            'fund_status' => $this->extractPaymentStatus($paymentResponse),
            'payment_completed' => false,
            'fund_error' => $error,
            'recovery_context' => $recoveryContext,
            'host_detail' => [],
        ];
    }

    private function recoveredPendingInvoice(int $upstreamInvoiceId, array $paymentResponse, string $error): array
    {
        return [
            'upstream_invoice_id' => $upstreamInvoiceId,
            'fund_response' => $paymentResponse,
            'fund_status' => $this->extractPaymentStatus($paymentResponse),
            'host_detail' => [],
            'recovered' => true,
            'funded' => false,
            'payment_completed' => false,
            'fund_error' => $error,
        ];
    }

    private function readHostDetailSafely(Supplier $supplier, int $hostId, string $jwt, int $upstreamInvoiceId): array
    {
        try {
            $detailResponse = $this->transport->getHostDetail($supplier, $hostId, $jwt);
            $this->assertUpstreamSuccess($detailResponse, [200], '读取上游续费结果');
            $detailPayload = $this->extractPayload($detailResponse);

            return is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
        } catch (\Throwable $exception) {
            Log::warning('[ZJMF 财务续费] 上游续费已提交，读取实例详情失败', [
                'supplier_id' => (int) $supplier->id,
                'host_id' => $hostId,
                'upstream_invoice_id' => $upstreamInvoiceId,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return [];
        }
    }

    private function extractPayload(array $response): array
    {
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    private function extractInvoiceId(array $response, array $payload): int
    {
        return (int) ($payload['invoiceid'] ?? $response['invoiceid'] ?? 0);
    }

    private function extractPaymentMethod(array $response, array $payload): string
    {
        return trim((string) ($payload['payment'] ?? $response['payment'] ?? ''));
    }

    private function buildRecoveryContext(string $payment): array
    {
        return $payment === '' ? [] : ['payment' => $payment];
    }

    /**
     * 上游业务码（1000 支付成功、1001 支付失败）。这是**业务结果**，不是账单支付状态：
     * 账单状态字符串请用 {@see ZjmfUpstreamResponse::invoiceStatus()}。
     */
    private function extractPaymentStatus(array $response): int
    {
        $statuses = [];
        foreach ([$response, $this->extractPayload($response)] as $candidate) {
            foreach (['status', 'code', 'status_code'] as $key) {
                if (isset($candidate[$key]) && is_numeric($candidate[$key])) {
                    $statuses[] = (int) $candidate[$key];
                }
            }
        }

        foreach ($statuses as $status) {
            if (in_array($status, [1000, 1001], true)) {
                return $status;
            }
        }

        return $statuses[0] ?? 0;
    }

    /**
     * 上游「支付是否完成」：账单状态字符串优先（data.invoices.status=paid），
     * 只有上游完全没给字符串状态时才回退业务码 1000。
     * 真实魔方 `/check_order` 未付时回 `{"status":1001,"msg":"支付失败"}`——1001 不是已付；
     * 把它当已付会让余额不足的续费被记成成功（到期时间不动、也不重试）。
     * 顶层 `status` 是业务码（200/1001），不能单独当作支付状态。
     */
    private function isPaymentCompleted(array $response): bool
    {
        if (ZjmfUpstreamResponse::invoiceStatus($response) !== '') {
            return ZjmfUpstreamResponse::isInvoicePaid($response);
        }

        return $this->extractPaymentStatus($response) === 1000;
    }

    private function assertUpstreamSuccess(array $response, array $allowedStatuses, string $action): void
    {
        // 先看 HTTP：上游 5xx 且业务码看似正常时不得判成功
        if (ZjmfUpstreamResponse::hasHttpCodeMeta($response)
            && ! ZjmfUpstreamResponse::hasSuccessfulHttpStatus($response)) {
            $this->throwUpstreamFailure($response, $action, 'HTTP 状态异常');
        }

        $status = ZjmfUpstreamResponse::status($response, 200);
        if (in_array($status, $allowedStatuses, true)) {
            return;
        }

        $this->throwUpstreamFailure($response, $action);
    }

    private function throwUpstreamFailure(array $response, string $action, string $reason = ''): never
    {
        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));
        Log::warning('[ZJMF 财务续费] 返回失败', [
            'action' => $action,
            'status' => ZjmfUpstreamResponse::status($response),
            'http_code' => $response[self::UPSTREAM_HTTP_CODE_META_KEY] ?? null,
            'reason' => $reason,
            'message' => SensitiveDataSanitizer::sanitizeText($message),
        ]);

        throw new BusinessException(app(ProviderErrorMapper::class)->toUserMessage(ProviderKey::ZJMF_FINANCE_API, $action, $message));
    }
}
