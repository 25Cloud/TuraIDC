<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\PaymentService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\CreditService;
use Illuminate\Testing\TestResponse;

final class ZjmfLocalProxyRenewalTest extends ZjmfLocalProxyTestCase
{
    private function renew(Service $service, array $fields = []): TestResponse
    {
        return $this->post(self::BASE.'/host/renew', $fields + [
            'hostid' => (string) $service->id, 'billingcycles' => '月付',
            'duration' => 31 * 86400, 'price_basis' => 'agent',
        ], $this->login())->assertOk();
    }

    private function pay(int $invoiceId, array $fields = []): TestResponse
    {
        return $this->post(self::CONSOLE.'/pay', $fields + [
            'invoiceid' => (string) $invoiceId, 'use_credit' => '1', 'enough' => '1',
        ], $this->login())->assertOk();
    }

    public function test_paid_receipt_survives_relogin_and_month_end_then_accepts_next_order(): void
    {
        $service = $this->activeLocalHost();
        $service->update(['expires_at' => '2031-01-31 12:00:00']);
        $key = ['idempotency_key' => 'renew-test-a'];
        $receipt = $this->renew($service, $key)->assertJsonPath('status', 200)
            ->assertJsonPath('data.invoice_status', 'Unpaid')->json('data');
        $id = $receipt['invoiceid'];
        $this->assertSame('28.00', $receipt['amount']);
        $this->renew($service, $key)->assertJsonPath('data', $receipt);
        $this->renew($service, ['duration' => 30 * 86400] + $key)->assertJsonPath('status', 400);
        $this->renew($service, ['idempotency_key' => 'another'])->assertJsonPath('status', 400);
        $due = strtotime('2031-02-28 12:00:00');
        $paid = $this->pay($id)->assertJsonPath('status', 200)->assertJsonPath('data.invoice_status', 'Paid')
            ->assertJsonPath('data.nextduedate', $due)->json('data');
        $this->pay($id)->assertJsonPath('data', $paid);
        $this->renew($service, $key)->assertJsonPath('data', $paid);
        $this->assertSame('244.00', $this->buyer->fresh()->balance);
        $this->assertSame($due, $service->refresh()->expires_at->timestamp);
        $this->getJson(self::BASE.'/host/header?host_id='.$service->id, $this->login())
            ->assertJsonPath('data.host_data.nextduedate', $due);
        $this->getJson(self::CONSOLE.'/mf_cloud/'.$service->id.'/status', $this->login())
            ->assertJsonPath('data.domainstatus', 'Active');
        $second = $this->renew($service, ['idempotency_key' => 'renew-test-b', 'duration' => 28 * 86400])
            ->assertJsonPath('status', 200)->json('data.invoiceid');
        $this->assertNotSame($id, $second);
        $this->pay($second)->assertJsonPath('data.nextduedate', strtotime('2031-03-28 12:00:00'));
        $this->assertSame('216.00', $this->buyer->fresh()->balance);
    }

    public function test_no_key_replays_pending_and_recent_payment_even_after_switches_off(): void
    {
        $service = $this->activeLocalHost();
        config(['services.zjmf_upstream.local_purchase_enabled' => false]);
        $id = $this->renew($service)->assertJsonPath('status', 200)->json('data.invoiceid');
        $this->renew($service)->assertJsonPath('data.invoiceid', $id);
        app(AccountService::class)->setCashBalance($this->buyer, '10.00');
        $this->pay($id)->assertJsonPath('status', 400);
        $this->assertSame(InvoiceStatus::UNPAID, Invoice::find($id)->status);
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $paid = $this->pay($id)->assertJsonPath('data.invoice_status', 'Paid')->json('data');
        config(['services.zjmf_upstream.local_management_enabled' => false]);
        $this->renew($service)->assertJsonPath('data', $paid);
        $this->pay($id)->assertJsonPath('data', $paid);
        $this->renew($service, ['idempotency_key' => 'new'])->assertJsonPath('status', 400);
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
    }

    public function test_delayed_finance_paid_job_recovers_paid_renewal_with_original_key(): void
    {
        $service = $this->activeLocalHost();
        $key = ['idempotency_key' => hash('sha256', 'fixture-renew-cycle'), 'duration' => '2592000'];
        $id = $this->renew($service, $key)->assertJsonPath('status', 200)->json('data.invoiceid');
        $this->pay($id)->assertJsonPath('status', 200);
        $due = $service->refresh()->expires_at->timestamp;
        $this->travel(1)->day();
        $this->renew($service, $key)->assertJsonPath('status', 200)
            ->assertJsonPath('data.invoiceid', $id)->assertJsonPath('data.invoice_status', 'Paid')
            ->assertJsonPath('data.nextduedate', $due);
        $this->assertSame(1, Invoice::where('service_id', $service->id)->where('type', InvoiceType::RENEW)->count());
        $this->assertSame('244.00', $this->buyer->fresh()->balance);
        $this->assertSame($due, $service->refresh()->expires_at->timestamp);
    }

    public function test_invalid_requests_wrong_invoice_and_payment_outside_local_protocol_are_denied(): void
    {
        $service = $this->activeLocalHost();
        $auth = $this->login();
        foreach ([['idempotency_key' => ['x']], ['price_basis' => 'retail'], ['billingcycles' => '季度'],
            ['duration' => 1], ['use_credit' => 1], ['hostid' => true], ['amount' => 0]] as $invalid) {
            $this->post(self::BASE.'/host/renew', $invalid + [
                'hostid' => $service->id, 'billingcycles' => 'monthly', 'duration' => 30 * 86400, 'price_basis' => 'agent',
            ], $auth)->assertJsonPath('status', 400);
        }
        $this->assertSame(0, Invoice::where('service_id', $service->id)->where('type', InvoiceType::RENEW)->count());
        $this->pay($service->invoice_id)->assertJsonPath('status', 400);
        $id = $this->renew($service, ['billingcycles' => '季付', 'duration' => 91 * 86400])->assertJsonPath('status', 200)->json('data.invoiceid');
        $invoice = Invoice::findOrFail($id);
        $this->assertSame('quarterly', $invoice->billing_cycle);
        foreach ([['enough' => 0], ['use_credit' => 0], ['amount' => 1], ['downstream_id' => 36]] as $invalid) {
            $this->pay($id, $invalid)->assertJsonPath('status', 400);
        }
        $payments = app(PaymentService::class);
        foreach ([
            fn () => $payments->payByBalance($invoice, $this->buyer),
            fn () => $payments->payByGateway($invoice, $this->buyer, 'alipay'),
            fn () => $payments->payByBalanceAndAlipay($invoice, $this->buyer, 1),
        ] as $pay) {
            try {
                $pay();
                $this->fail('不允许绕过原续费单入口付款');
            } catch (BusinessException $error) {
                $this->assertStringContainsString('财务本地代理', $error->getMessage());
            }
        }
        $invoice->update(['amount' => '0.01']);
        $this->pay($id)->assertJsonPath('status', 400);
        $this->assertSame('272.00', $this->buyer->fresh()->balance);
        $this->assertSame(InvoiceStatus::UNPAID, $invoice->refresh()->status);
    }

    public function test_closed_invoice_changed_due_date_and_changed_binding_are_not_reused(): void
    {
        $service = $this->activeLocalHost();
        $key = ['idempotency_key' => 'renew-retry'];
        $id = $this->renew($service, $key)->json('data.invoiceid');
        $binding = ZjmfUpstreamBinding::where('service_id', $service->id)->sole();
        $original = $binding->downstream_token;
        $binding->update(['downstream_token' => str_repeat('b', 32)]);
        $this->pay($id)->assertJsonPath('status', 400);
        $this->renew($service, $key)->assertJsonPath('status', 400);
        $binding->update(['downstream_token' => $original]);
        $service->update(['expires_at' => $service->expires_at->addDay()]);
        $this->pay($id)->assertJsonPath('status', 400);
        app(CheckoutService::class)->cancel(Invoice::findOrFail($id));
        $this->renew($service, $key)->assertJsonPath('status', 400);
        $this->pay($id)->assertJsonPath('status', 400);
        $this->assertSame('272.00', $this->buyer->fresh()->balance);
    }

    public function test_paid_unfulfilled_does_not_report_success_or_create_another_bill(): void
    {
        $service = $this->activeLocalHost();
        $key = ['idempotency_key' => 'pending'];
        $id = $this->renew($service, $key)->json('data.invoiceid');
        $invoice = Invoice::findOrFail($id);
        $invoice->forceFill(['paid_at' => now(), 'paid_amount' => $invoice->amount, 'status' => InvoiceStatus::PAID])->save();
        $this->pay($id)->assertJsonPath('status', 400)->assertJsonMissingPath('data.nextduedate');
        $this->renew($service, $key)->assertJsonPath('status', 400);
        $this->renew($service, ['billingcycles' => '季付', 'duration' => 90 * 86400])->assertJsonPath('status', 400);
        $this->assertSame(1, Invoice::where('service_id', $service->id)->where('type', InvoiceType::RENEW)->count());
        $this->assertSame('272.00', $this->buyer->fresh()->balance);
    }

    public function test_management_switch_blocks_new_operations_but_preserves_purchase_status_and_paid_receipt(): void
    {
        config(['services.zjmf_upstream.local_management_enabled' => true]);
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        app(AccountService::class)->setCashBalance($this->buyer, '300.00');
        $this->payInvoice($site, $invoice->id)->assertJsonPath('data.domainstatus', 'Active');
        $service = $invoice->refresh()->service;
        $first = $this->renew($service, ['idempotency_key' => 'first'])->json('data.invoiceid');
        $this->pay($first)->assertJsonPath('data.invoice_status', 'Paid');
        $this->assertSame($first, $service->refresh()->invoice_id);
        $second = $this->renew($service, ['idempotency_key' => 'second'])->json('data.invoiceid');

        config(['services.zjmf_upstream.local_management_enabled' => false, 'services.zjmf_upstream.local_purchase_enabled' => false]);
        $this->clearCart($site)->assertJsonPath('data.invoiceid', $invoice->id)->assertJsonPath('data.hostid', [$service->id]);
        $auth = $this->login();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.domainstatus', 'Active');
        foreach ([$path, $path.'/remote_info', $path.'/ip', self::BASE.'/host/header?host_id='.$service->id] as $uri) {
            $this->getJson($uri, $auth)->assertJsonPath('status', 400);
        }
        foreach (['suspend', 'unsuspend'] as $action) {
            $this->post($path.'/'.$action, [], $auth)->assertJsonPath('status', 400);
        }
        $this->post(self::BASE.'/host/cancel', ['id' => $service->id, 'type' => 'Immediate', 'reason' => '测试'], $auth)
            ->assertJsonPath('status', 400);
        $this->renew($service, ['idempotency_key' => 'second'])->assertJsonPath('status', 400);
        $this->pay($second)->assertJsonPath('status', 400);
        $this->pay($first)->assertJsonPath('data.invoice_status', 'Paid');
        $this->assertSame(InvoiceStatus::UNPAID, Invoice::findOrFail($second)->status);
        $this->assertSame('244.00', $this->buyer->fresh()->balance);
    }

    public function test_incomplete_provisioning_pending_action_or_ambiguous_binding_cannot_trigger_renewal(): void
    {
        $service = $this->activeLocalHost();
        $service->order->update(['status' => OrderStatus::PROCESSING]);
        $this->renew($service)->assertJsonPath('status', 400);
        $service->order->update(['status' => OrderStatus::COMPLETED]);
        $id = $this->renew($service)->assertJsonPath('status', 200)->json('data.invoiceid');
        $state = $service->provision_data;
        $service->update(['provision_data' => $state + ['zjmf_pending_lifecycle' => ['action' => 'suspend']]]);
        $this->pay($id)->assertJsonPath('status', 400);
        $service->update(['provision_data' => $state]);
        ZjmfUpstreamBinding::where('service_id', $service->id)->sole()->replicate()->save();
        $this->pay($id)->assertJsonPath('status', 400);
        $this->getJson(self::CONSOLE.'/mf_cloud/'.$service->id.'/status', $this->login())->assertJsonPath('status', 400);
        $this->assertSame(InvoiceStatus::UNPAID, Invoice::findOrFail($id)->status);
        $this->assertSame('272.00', $this->buyer->fresh()->balance);
    }

    public function test_existing_site_invoice_is_not_taken_over_or_cancelled(): void
    {
        $service = $this->activeLocalHost();
        $invoice = app(ServiceRenewService::class)->createRenewInvoiceForUser($this->buyer, $service->id, 'monthly');
        $this->renew($service)->assertJsonPath('status', 400);
        $this->pay($invoice->id)->assertJsonPath('status', 400);
        $this->assertSame(InvoiceStatus::UNPAID, $invoice->refresh()->status);
        $this->assertNull($invoice->idempotency_key);
    }

    public function test_no_key_paid_renewal_replays_beyond_ten_minutes_until_expiry_window_changes(): void
    {
        $service = $this->activeLocalHost();
        $service->update(['expires_at' => '2031-01-31 12:00:00']);
        $id = $this->renew($service)->assertJsonPath('data.invoice_status', 'Unpaid')->json('data.invoiceid');
        $paid = $this->pay($id)->assertJsonPath('data.invoice_status', 'Paid')->json('data');
        $invoice = Invoice::findOrFail($id);
        $this->assertSame(strtotime('2031-02-28 12:00:00'), $invoice->config_snapshot['local_due_after']);
        $this->assertSame('244.00', $this->buyer->fresh()->balance);

        // 超过原 10 分钟回放期仍是同一到期窗口：返回已履约原单，不新建也不重扣。
        $this->travel(2)->hours();
        $this->renew($service)->assertJsonPath('status', 200)->assertJsonPath('data', $paid);
        $this->renew($service)->assertJsonPath('data', $paid);
        $this->assertSame(1, Invoice::where('service_id', $service->id)->where('type', InvoiceType::RENEW)->count());
        $this->assertSame('244.00', $this->buyer->fresh()->balance);
        $this->assertSame(strtotime('2031-02-28 12:00:00'), $service->refresh()->expires_at->timestamp);

        // 到期时间进入下一窗口，原已付单不再覆盖该窗口，才允许下一笔无键续费。
        $service->update(['expires_at' => '2031-03-28 12:00:00']);
        $next = $this->renew($service)->assertJsonPath('status', 200)->assertJsonPath('data.invoice_status', 'Unpaid')->json('data.invoiceid');
        $this->assertNotSame($id, $next);
        $this->assertSame('244.00', $this->buyer->fresh()->balance);
        $this->pay($next)->assertJsonPath('data.invoice_status', 'Paid')
            ->assertJsonPath('data.nextduedate', strtotime('2031-04-28 12:00:00'));
        $this->assertSame('216.00', $this->buyer->fresh()->balance);
        $this->assertSame(2, Invoice::where('service_id', $service->id)->where('type', InvoiceType::RENEW)->count());
    }

    public function test_no_key_unpaid_reuse_and_keyed_paid_replay_remain_unchanged(): void
    {
        $service = $this->activeLocalHost();
        $unpaid = $this->renew($service)->assertJsonPath('data.invoice_status', 'Unpaid')->json('data.invoiceid');
        $this->travel(2)->hours();
        $this->renew($service)->assertJsonPath('data.invoiceid', $unpaid)->assertJsonPath('data.invoice_status', 'Unpaid');
        $this->pay($unpaid)->assertJsonPath('data.invoice_status', 'Paid');
        $this->assertSame(1, Invoice::where('service_id', $service->id)->where('type', InvoiceType::RENEW)->count());

        $key = ['idempotency_key' => 'keyed-next-cycle'];
        $keyed = $this->renew($service, $key)->assertJsonPath('data.invoice_status', 'Unpaid')->json('data.invoiceid');
        $paidKeyed = $this->pay($keyed)->assertJsonPath('data.invoice_status', 'Paid')->json('data');
        $service->update(['expires_at' => '2031-05-28 12:00:00']);
        $this->travel(1)->day();
        $this->renew($service, $key)->assertJsonPath('data.invoiceid', $keyed)
            ->assertJsonPath('data.invoice_status', 'Paid')->assertJsonPath('data.nextduedate', 1937707200);
        $this->assertSame($paidKeyed['invoiceid'], $keyed);
        $this->assertSame(2, Invoice::where('service_id', $service->id)->where('type', InvoiceType::RENEW)->count());
        $this->assertSame('216.00', $this->buyer->fresh()->balance);
    }

    public function test_old_protocol_credit_entries_reject_paid_local_renewal_before_payment_or_receipt(): void
    {
        $service = $this->activeLocalHost();
        $id = $this->renew($service, ['idempotency_key' => 'credit-guard'])->json('data.invoiceid');
        $this->pay($id)->assertJsonPath('data.invoice_status', 'Paid');
        $credit = app(CreditService::class);
        foreach ([
            ['invoiceid' => (string) $id, 'use_credit' => '1', 'enough' => '1'],
            ['invoiceid' => (string) $id, 'use_credit' => '1'],
        ] as $data) {
            $result = $credit->applyCredit($this->buyer, $data);
            $this->assertSame(400, $result['status']);
            $this->assertSame('请从财务本地代理使用原账单余额支付', $result['msg']);
        }
        $limit = $credit->applyCreditLimit($this->buyer, ['invoiceid' => (string) $id]);
        $this->assertSame(400, $limit['status']);
        $this->assertSame('请从财务本地代理使用原账单余额支付', $limit['msg']);
        $this->assertSame('244.00', $this->buyer->fresh()->balance);
        $this->assertSame(InvoiceStatus::PAID, Invoice::findOrFail($id)->status);
        $this->pay($id)->assertJsonPath('status', 200)->assertJsonPath('data.invoice_status', 'Paid');
        $this->assertSame('244.00', $this->buyer->fresh()->balance);
    }

    public function test_long_cycles_are_not_accepted_by_local_proxy_renewal(): void
    {
        $service = $this->activeLocalHost();

        foreach ([
            ['billingcycles' => '两年付', 'duration' => 24 * 31 * 86400],
            ['billingcycles' => '三年付', 'duration' => 36 * 31 * 86400],
            ['billingcycles' => 'biennially', 'duration' => 24 * 31 * 86400],
            ['billingcycles' => 'triennially', 'duration' => 36 * 31 * 86400],
        ] as $index => $fields) {
            $this->post(self::BASE.'/host/renew', $fields + [
                'hostid' => (string) $service->id,
                'price_basis' => 'agent',
                'idempotency_key' => 'long-cycle-'.$index,
            ], $this->login())->assertOk()->assertJsonPath('status', 400);
        }

        $this->assertSame(0, Invoice::where('service_id', $service->id)->where('type', InvoiceType::RENEW)->count());
    }
}
