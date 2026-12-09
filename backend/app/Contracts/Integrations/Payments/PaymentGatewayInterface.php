<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Payments;

use App\Services\Integrations\Payments\Data\PaymentPrecreateRequest;
use App\Services\Integrations\Payments\Data\PaymentPrecreateResult;
use App\Services\Integrations\Payments\Data\PaymentQueryResult;
use App\Services\Integrations\Payments\Data\PaymentRefundRequest;
use App\Services\Integrations\Payments\Data\PaymentRefundResult;
use Illuminate\Http\Response;

interface PaymentGatewayInterface
{
    public function key(): string;

    public function name(): string;

    public function isEnabled(): bool;

    public function matchesMerchantId(?string $merchantId): bool;

    public function precreate(PaymentPrecreateRequest $request): PaymentPrecreateResult;

    public function query(string $outTradeNo): PaymentQueryResult;

    public function refund(PaymentRefundRequest $request): PaymentRefundResult;

    /**
     * 该网关是否支持「原路退款」。
     *
     * 用于上游分发判断：后台点「原路退款」时先问网关有没有这个能力，
     * 而不是在业务层维护一张硬编码网关名单——后者每接一个网关都要回来改一次分发逻辑。
     */
    public function supportsRefund(): bool;

    public function verifyNotify(array $payload): bool;

    /**
     * 构建异步通知响应（各网关格式不同）。
     * 支付宝返回 text/plain "success"/"fail"，微信返回 application/xml。
     */
    public function buildNotifyResponse(bool $success): Response;
}
