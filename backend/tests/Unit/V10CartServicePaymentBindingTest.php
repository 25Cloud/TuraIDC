<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Invoice;
use App\Services\Provisioning\ProvisionService;
use App\Services\ZjmfUpstream\V10CartService;
use PHPUnit\Framework\TestCase;

final class V10CartServicePaymentBindingTest extends TestCase
{
    public function test_payment_binding_contract_excludes_local_and_old_finance_purchase_invoices(): void
    {
        $service = new V10CartService($this->createStub(ProvisionService::class));

        $local = new Invoice([
            'type' => 'new',
            'idempotency_key' => 'zjmf10:l'.str_repeat('a', 56),
        ]);
        $oldFinance = new Invoice([
            'type' => 'new',
            'idempotency_key' => 'zjmf10:'.str_repeat('b', 56),
        ]);
        $renewal = new Invoice([
            'type' => 'renew',
            'idempotency_key' => 'zjmf10:n'.str_repeat('c', 56),
        ]);

        $this->assertNull($service->paymentBinding($local));
        $this->assertNull($service->paymentBinding($oldFinance));
        $this->assertNull($service->paymentBinding($renewal));
    }
}
