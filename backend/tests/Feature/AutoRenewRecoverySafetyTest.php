<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\ServiceStatus;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Automation\BillingAutomationService;
use App\Services\Notification\UserNotificationService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\System\NotificationService;
use App\Services\System\SettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AutoRenewRecoverySafetyTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // 其它非事务用例可能遗留 pending 账单；本事务内先中和，保证补偿计数只反映本用例数据。
        Invoice::query()
            ->where('status', InvoiceStatus::PAID)
            ->where('type', InvoiceType::RENEW)
            ->get()
            ->each(function (Invoice $invoice): void {
                $snapshot = is_array($invoice->config_snapshot) ? $invoice->config_snapshot : [];
                if (! array_key_exists('fulfillment_pending', $snapshot)
                    || in_array($snapshot['fulfillment_pending'], [false, 0, '', '0'], true)) {
                    return;
                }

                $snapshot['fulfillment_pending'] = false;
                $invoice->forceFill(['config_snapshot' => $snapshot])->saveQuietly();
            });
    }

    public function test_billing_recovery_finds_boolean_pending_and_preserves_fulfillment_snapshot(): void
    {
        [$user, $service] = $this->makeService();
        $invoice = $this->makePaidInvoice($user, $service, [
            'fulfillment_pending' => true,
            'renewal_review' => true,
            'requires_refund' => true,
        ]);
        [$otherUser, $otherService] = $this->makeService();
        $this->makePaidInvoice($otherUser, $otherService, ['fulfillment_pending' => false]);

        $this->mockAutomationConfig();
        $automation = app(BillingAutomationService::class);
        $this->assertSame(1, $automation->handle()['fulfillment_recovered']);

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->status);
        $this->assertFalse($invoice->config_snapshot['fulfillment_pending']);
        $this->assertSame('succeeded', $invoice->config_snapshot['renew_fulfillment_status'] ?? null);
        $this->assertSame((int) $invoice->id, (int) ($invoice->config_snapshot['renew_invoice_id'] ?? 0));
        $this->assertTrue($invoice->config_snapshot['requires_refund']);
        $this->assertArrayNotHasKey('renewal_review', $invoice->config_snapshot);
        $this->assertSame((int) $invoice->id, (int) $service->fresh()->invoice_id);
        $this->assertSame(0, $automation->handle()['fulfillment_recovered']);
    }

    public function test_billing_recovery_matches_boolean_and_legacy_truthy_json_values_on_mysql(): void
    {
        $truthyValues = [true, 1, 'true', '1'];
        $created = [];

        foreach ($truthyValues as $pendingValue) {
            [$user, $service] = $this->makeService();
            $created[] = $this->makePaidInvoice($user, $service, ['fulfillment_pending' => $pendingValue]);
        }

        [$falseUser, $falseService] = $this->makeService();
        $falseInvoice = $this->makePaidInvoice($falseUser, $falseService, ['fulfillment_pending' => false]);
        [$missingUser, $missingService] = $this->makeService();
        $missingInvoice = $this->makePaidInvoice($missingUser, $missingService, ['note' => 'missing pending']);

        $this->mockAutomationConfig();
        $automation = app(BillingAutomationService::class);
        $this->assertSame(count($truthyValues), $automation->handle()['fulfillment_recovered']);

        foreach ($created as $invoice) {
            $this->assertFalse($invoice->fresh()->config_snapshot['fulfillment_pending']);
            $this->assertSame('succeeded', $invoice->fresh()->config_snapshot['renew_fulfillment_status'] ?? null);
        }
        $this->assertFalse($falseInvoice->fresh()->config_snapshot['fulfillment_pending']);
        $this->assertArrayNotHasKey('renew_fulfillment_status', $missingInvoice->fresh()->config_snapshot);
        $this->assertSame(0, $automation->handle()['fulfillment_recovered']);
    }

    public function test_billing_recovery_keeps_pending_when_fulfillment_is_not_completed(): void
    {
        [$user, $service] = $this->makeService();
        $invoice = $this->makePaidInvoice($user, $service, ['fulfillment_pending' => true]);

        $settingService = $this->mock(SettingService::class);
        $settingService->shouldReceive('getAutomationConfig')->andReturn($this->automationConfig());
        $renewService = $this->mock(ServiceRenewService::class);
        $renewService->shouldReceive('isRenewInvoiceFulfilled')->twice()->andReturnFalse();
        $renewService->shouldReceive('processPaidRenewInvoice')->once()->andReturnNull();

        $automation = new BillingAutomationService(
            $settingService,
            $this->mock(NotificationService::class),
            $renewService,
            $this->mock(UserNotificationService::class),
        );

        $this->assertSame(0, $automation->handle()['fulfillment_recovered']);
        $this->assertTrue($invoice->fresh()->config_snapshot['fulfillment_pending']);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertArrayNotHasKey('renew_fulfillment_status', $invoice->fresh()->config_snapshot);
    }

    public function test_billing_recovery_does_not_refund_an_already_fulfilled_old_invoice(): void
    {
        [$user, $service] = $this->makeService(['expires_at' => now()->addDays(40)->setTime(12, 0)]);
        $oldInvoice = $this->makePaidInvoice($user, $service, [
            'fulfillment_pending' => true,
            'renew_fulfillment_status' => 'succeeded',
            'renew_invoice_id' => 0,
        ]);
        $oldInvoice->forceFill([
            'config_snapshot' => array_merge($oldInvoice->config_snapshot, [
                'renew_invoice_id' => (int) $oldInvoice->id,
            ]),
        ])->saveQuietly();

        $newerInvoice = $this->makePaidInvoice($user, $service, [
            'renew_fulfillment_status' => 'succeeded',
        ]);
        $newerInvoice->forceFill([
            'config_snapshot' => array_merge($newerInvoice->config_snapshot, [
                'renew_invoice_id' => (int) $newerInvoice->id,
            ]),
        ])->saveQuietly();
        $service->forceFill([
            'expires_at' => now()->addDays(70)->setTime(12, 0),
            'provision_data' => [
                'renew_fulfillment_status' => 'succeeded',
                'renew_invoice_id' => (int) $newerInvoice->id,
                'last_renew_invoice_id' => (int) $newerInvoice->id,
                'last_renew_source' => 'local_invoice',
            ],
        ])->save();

        $expiresBefore = $service->fresh()->expires_at->toDateTimeString();
        $this->mockAutomationConfig();
        $automation = app(BillingAutomationService::class);
        $this->assertSame(1, $automation->handle()['fulfillment_recovered']);

        $oldInvoice->refresh();
        $this->assertSame(InvoiceStatus::PAID, (int) $oldInvoice->status);
        $this->assertFalse($oldInvoice->config_snapshot['fulfillment_pending']);
        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertSame($expiresBefore, $service->fresh()->expires_at->toDateTimeString());
        $this->assertDatabaseMissing('account_transactions', [
            'user_id' => $user->id,
            'event_type' => 'invoice_refund',
        ]);
    }

    public function test_billing_recovery_keeps_requires_refund_without_renewal_review(): void
    {
        [$user, $service] = $this->makeService();
        $invoice = $this->makePaidInvoice($user, $service, [
            'fulfillment_pending' => true,
            'requires_refund' => true,
        ]);

        $this->mockAutomationConfig();
        $this->assertSame(1, app(BillingAutomationService::class)->handle()['fulfillment_recovered']);

        $snapshot = $invoice->fresh()->config_snapshot;
        $this->assertFalse($snapshot['fulfillment_pending']);
        $this->assertTrue($snapshot['requires_refund']);
        $this->assertSame('succeeded', $snapshot['renew_fulfillment_status'] ?? null);
    }

    public function test_process_paid_renew_invoice_ignores_a_cold_refunded_invoice_object(): void
    {
        [$user, $service] = $this->makeService(['expires_at' => now()->addDays(10)->setTime(12, 0)]);
        $invoice = $this->makePaidInvoice($user, $service, ['fulfillment_pending' => true]);
        $staleInvoice = Invoice::query()->findOrFail((int) $invoice->id);
        Invoice::query()->whereKey((int) $invoice->id)->update(['status' => InvoiceStatus::REFUNDED]);
        $expiresBefore = $service->fresh()->expires_at->toDateTimeString();

        $this->assertNull(app(ServiceRenewService::class)->processPaidRenewInvoice($staleInvoice));

        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertTrue($invoice->fresh()->config_snapshot['fulfillment_pending']);
        $this->assertSame($expiresBefore, $service->fresh()->expires_at->toDateTimeString());
        $this->assertArrayNotHasKey('last_renew_invoice_id', $service->fresh()->provision_data ?? []);
    }

    public function test_process_paid_renew_invoice_uses_persisted_amount_instead_of_stale_object(): void
    {
        [$user, $service] = $this->makeService(['amount' => '75.00', 'expires_at' => now()->addDays(10)->setTime(12, 0)]);
        $invoice = $this->makePaidInvoice($user, $service, ['fulfillment_pending' => true], [
            'amount' => '60.00',
            'discount' => '15.00',
            'paid_amount' => '60.00',
        ]);
        $staleInvoice = Invoice::query()->findOrFail((int) $invoice->id);
        $staleInvoice->amount = '999.00';
        $staleInvoice->discount = '0.00';

        $result = app(ServiceRenewService::class)->processPaidRenewInvoice($staleInvoice);

        $this->assertNotNull($result);
        $this->assertSame('75.00', (string) $service->fresh()->amount);
        $this->assertSame((int) $invoice->id, (int) ($service->fresh()->provision_data['last_renew_invoice_id'] ?? 0));
        $this->assertSame('succeeded', $service->fresh()->provision_data['renew_fulfillment_status'] ?? null);
    }

    /** @return array{User, Service} */
    private function makeService(array $overrides = []): array
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::factory()->create();
        $product = Product::query()->create([
            'name' => '续费恢复测试商品 '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '49.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $service = Service::query()->create(array_replace([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'name' => '续费恢复测试实例 '.$suffix,
            'domain' => $suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '49.00',
            'locked_pricing' => ['monthly' => '49.00'],
            'provision_data' => [],
            'status' => ServiceStatus::ACTIVE,
            'auto_renew' => 0,
            'expires_at' => now()->addDays(10)->setTime(12, 0),
        ], $overrides));

        return [$user, $service];
    }

    private function makePaidInvoice(User $user, Service $service, array $snapshot, array $overrides = []): Invoice
    {
        return Invoice::query()->create(array_replace([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $service->product_id,
            'service_id' => (int) $service->id,
            'type' => InvoiceType::RENEW,
            'billing_cycle' => 'monthly',
            'amount' => '49.00',
            'discount' => '0.00',
            'paid_amount' => '49.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDays(7),
            'config_snapshot' => $snapshot,
        ], $overrides));
    }

    private function mockAutomationConfig(): void
    {
        $this->mock(SettingService::class)
            ->shouldReceive('getAutomationConfig')
            ->andReturn($this->automationConfig());
    }

    private function automationConfig(): array
    {
        return array_replace(SettingService::defaultAutomationConfig(), [
            'renew_notice_enabled' => false,
            'renew_create_invoice_enabled' => false,
            'invoice_unpaid_reminder_enabled' => false,
        ]);
    }
}
