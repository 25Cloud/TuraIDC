<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Supplier;

/**
 * 上游续费预览能力。
 *
 * 续费提交会产生真实的上游扣款。实现该能力的驱动必须在提交前返回
 * 目标周期和上游金额，编排层据此执行本地采购保护。
 */
interface ProvidesRenewalQuote extends ProvidesInvoiceRenewal
{
    /** @return array<string, string> 按周期索引的有效金额，单位元。 */
    public function renewalQuotes(Supplier $supplier, int $hostId): array;

    public function renewServiceInvoice(Supplier $supplier, int $hostId, string $billingCycle, ?string $expectedAmount = null, ?string $reference = null, ?int $previousExpiry = null): array;
}
