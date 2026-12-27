<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\Contracts\ProvidesRenewalQuote;
use App\Services\Upstream\Contracts\UpstreamDriver;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 上游续费采购保护回归：防上游续费涨价/换周期多扣，以及「已扣款但回包丢失后再扣一次」。
 *
 * 覆盖：
 * - 支付锁内 expected_invoice_amount 核价：金额与预期不一致拒绝且不扣款，旧调用（无预期值）保持原链路；
 * - 有报价能力（ProvidesRenewalQuote）的驱动：同价正常采购、超上限/异常格式/报价失败全部拦截并落审计，
 *   采购前把 expected_amount、幂等 reference、原到期时间传给驱动；
 * - 无报价能力的旧驱动：完全兼容原续费链路，不触发报价与上限守卫；
 * - 同一已支付续费账单重复履约只走一次上游采购（重复回调幂等）。
 */
class UpstreamRenewalGuardTest extends TestCase
{
    use DatabaseTransactions;

    /* ------------------------------- 支付核价 ------------------------------- */

    #[Test]
    public function pay_by_balance_accepts_expected_amount_matching_invoice(): void
    {
        [$user, $service] = $this->fixture();
        $user->forceFill(['balance' => '200.00'])->save();
        $invoice = app(ServiceRenewService::class)->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');

        $paid = app(PaymentService::class)->payByBalance($invoice, $user, [
            'trace_id' => 'guard-expected-ok',
            'expected_invoice_amount' => '20.00',
        ]);

        $this->assertSame(InvoiceStatus::PAID, (int) $paid->status);
        $this->assertSame('180.00', (string) $user->fresh()->balance);
    }

    #[Test]
    public function pay_by_balance_rejects_amount_mismatch_without_deducting(): void
    {
        [$user, $service] = $this->fixture();
        $user->forceFill(['balance' => '200.00'])->save();
        $invoice = app(ServiceRenewService::class)->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');

        try {
            app(PaymentService::class)->payByBalance($invoice, $user, [
                'trace_id' => 'guard-expected-bad',
                'expected_invoice_amount' => '19.99',
            ]);
            $this->fail('预期金额与账单不一致时必须拒绝支付');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('账单金额与预期不一致', $exception->getMessage());
        }

        $this->assertSame('200.00', (string) $user->fresh()->balance);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->fresh()->status);
    }

    #[Test]
    public function pay_by_balance_without_expected_amount_keeps_legacy_path(): void
    {
        [$user, $service] = $this->fixture();
        $user->forceFill(['balance' => '200.00'])->save();
        $invoice = app(ServiceRenewService::class)->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');

        app(PaymentService::class)->payByBalance($invoice, $user, ['trace_id' => 'guard-legacy']);

        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame('180.00', (string) $user->fresh()->balance);
    }

    #[Test]
    public function pay_by_balance_rechecks_expected_amount_against_locked_invoice_row(): void
    {
        [$user, $service] = $this->fixture();
        $user->forceFill(['balance' => '200.00'])->save();
        $invoice = app(ServiceRenewService::class)->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');

        // 模拟并发/上游变化在调用方拿到 Invoice 实例之后修改了账单金额
        Invoice::query()->whereKey($invoice->id)->update(['amount' => '25.00']);
        $this->assertSame('20.00', (string) $invoice->amount);

        try {
            app(PaymentService::class)->payByBalance($invoice, $user, ['expected_invoice_amount' => '20.00']);
            $this->fail('锁内必须按最新账单行金额核价，不能信任调用方内存中的旧金额');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('账单金额与预期不一致', $exception->getMessage());
        }

        $this->assertSame('200.00', (string) $user->fresh()->balance);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->fresh()->status);
    }

    #[Test]
    public function zero_amount_invoice_with_non_zero_expected_amount_is_rejected(): void
    {
        [$user, $service] = $this->fixture();
        $user->forceFill(['balance' => '200.00'])->save();
        // 人工构造 0 元账单：预期金额与实际账单都不为零时必须拒绝，而不是静默走 0 元收口
        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $service->product_id,
            'service_id' => (int) $service->id,
            'type' => 'renew',
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => 'monthly',
            'status' => InvoiceStatus::UNPAID,
            'due_date' => now()->addDay(),
        ]);

        try {
            app(PaymentService::class)->payByBalance($invoice, $user, ['expected_invoice_amount' => '10.00']);
            $this->fail('预期金额与 0 元账单不一致时必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('账单金额与预期不一致', $exception->getMessage());
        }

        $this->assertSame('200.00', (string) $user->fresh()->balance);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->fresh()->status);
    }

    #[Test]
    public function duplicate_balance_payment_of_paid_invoice_does_not_deduct_twice(): void
    {
        [$user, $service] = $this->fixture();
        $user->forceFill(['balance' => '200.00'])->save();
        $invoice = app(ServiceRenewService::class)->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');
        app(PaymentService::class)->payByBalance($invoice, $user, ['expected_invoice_amount' => '20.00']);

        try {
            app(PaymentService::class)->payByBalance($invoice, $user, ['expected_invoice_amount' => '20.00']);
            $this->fail('重复回调/重复支付同一已付账单必须被拦截');
        } catch (BusinessException) {
        }

        $this->assertSame('180.00', (string) $user->fresh()->balance);
    }

    /* ----------------------------- 报价采购守卫 ----------------------------- */

    #[Test]
    public function quote_capable_driver_purchases_when_quote_matches_renew_base(): void
    {
        $capability = new GuardQuoteCapability(quotes: ['monthly' => '20.00']);
        [$user, $service, $renewService] = $this->quoteFixture($capability);
        $service->forceFill(['expires_at' => now()->addDays(10)])->save();

        $invoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');
        $this->assertSame('20.00', (string) $invoice->amount);

        $invoice->forceFill([
            'status' => InvoiceStatus::PAID,
            'paid_amount' => '20.00',
            'paid_at' => now(),
            'config_snapshot' => array_merge($invoice->config_snapshot ?? [], ['fulfillment_pending' => true]),
        ])->save();

        $renewService->processPaidRenewInvoice($invoice);

        $this->assertSame(1, $capability->renewCalls);
        $this->assertSame('20.00', (string) $capability->lastRenewArgs['expected_amount']);
        $this->assertSame('monthly', $capability->lastRenewArgs['billing_cycle']);
        $this->assertSame((string) $invoice->invoice_no, $capability->lastRenewArgs['reference']);
        $this->assertSame($service->expires_at->getTimestamp(), $capability->lastRenewArgs['previous_expiry']);

        $service->refresh();
        $provisionData = is_array($service->provision_data) ? $service->provision_data : [];
        $this->assertSame('succeeded', (string) ($provisionData['renew_fulfillment_status'] ?? ''));
        $this->assertSame((int) $invoice->id, (int) ($provisionData['last_renew_invoice_id'] ?? 0));
    }

    #[Test]
    public function quote_capable_driver_blocks_purchase_when_quote_exceeds_renew_base(): void
    {
        $capability = new GuardQuoteCapability(quotes: ['monthly' => '20.00']);
        [$user, $service, $renewService] = $this->quoteFixture($capability, withAuditLog: true);

        $invoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');
        $invoice->forceFill(['status' => InvoiceStatus::PAID, 'paid_amount' => '20.00', 'paid_at' => now()])->save();

        // 建单后上游涨价一分钱：履约前重新报价，必须拦截且不发起上游采购
        $capability->quotes = ['monthly' => '20.01'];

        try {
            $renewService->processPaidRenewInvoice($invoice);
            $this->fail('报价超过本地续费基准时必须拦截采购');
        } catch (ProvisionRetryNotAllowedException $exception) {
            $this->assertStringContainsString('采购保护已拦截', $exception->getMessage());
            $this->assertStringContainsString('超过采购上限', $exception->getMessage());
        }

        $this->assertSame(0, $capability->renewCalls);
        $snapshot = $invoice->fresh()->config_snapshot;
        $this->assertSame('failed', (string) ($snapshot['renew_fulfillment_status'] ?? ''));
        $this->assertStringContainsString('采购保护已拦截', (string) ($snapshot['renew_error'] ?? ''));
        $service->refresh();
        $provisionData = is_array($service->provision_data) ? $service->provision_data : [];
        $this->assertSame(0, (int) ($provisionData['last_renew_invoice_id'] ?? 0));
    }

    #[Test]
    public function quote_capable_driver_blocks_purchase_on_untrusted_quote(): void
    {
        // 建单时报价正常，履约时报价格式被上游污染：不得拿异常金额继续采购
        $capability = new GuardQuoteCapability(quotes: ['monthly' => '20.00']);
        [$user, $service, $renewService] = $this->quoteFixture($capability, withAuditLog: true);

        $invoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');
        $invoice->forceFill(['status' => InvoiceStatus::PAID, 'paid_amount' => '20.00', 'paid_at' => now()])->save();
        $capability->quotes = ['monthly' => '20.00abc'];

        try {
            $renewService->processPaidRenewInvoice($invoice);
            $this->fail('报价格式异常时必须拦截采购');
        } catch (ProvisionRetryNotAllowedException $exception) {
            $this->assertStringContainsString('上游续费报价异常或超过采购上限', $exception->getMessage());
        }

        $this->assertSame(0, $capability->renewCalls);
    }

    #[Test]
    public function quote_capable_driver_blocks_purchase_when_quote_fetch_fails(): void
    {
        $capability = new GuardQuoteCapability(quotes: ['monthly' => '20.00']);
        [$user, $service, $renewService] = $this->quoteFixture($capability, withAuditLog: true);

        $invoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');
        $invoice->forceFill(['status' => InvoiceStatus::PAID, 'paid_amount' => '20.00', 'paid_at' => now()])->save();
        $capability->throwOnQuotes = true;

        try {
            $renewService->processPaidRenewInvoice($invoice);
            $this->fail('报价获取失败时必须拦截采购');
        } catch (ProvisionRetryNotAllowedException $exception) {
            $this->assertStringContainsString('采购保护已拦截', $exception->getMessage());
        }

        $this->assertSame(0, $capability->renewCalls);
    }

    #[Test]
    public function missing_quote_hides_cycle_and_blocks_invoice_creation(): void
    {
        // 上游只报了年付报价，月付周期无报价：不得让用户按本地价格直接建单采购
        $capability = new GuardQuoteCapability(quotes: ['annually' => '200.00']);
        [$user, $service, $renewService] = $this->quoteFixture($capability);

        try {
            $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');
            $this->fail('无上游报价的周期不得创建续费账单');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('不支持所选续费周期', $exception->getMessage());
        }

        $this->assertDatabaseMissing('invoices', ['service_id' => (int) $service->id, 'type' => 'renew']);
        $this->assertSame(0, $capability->renewCalls);
    }

    #[Test]
    public function duplicate_paid_fulfillment_submits_upstream_only_once(): void
    {
        $capability = new GuardQuoteCapability(quotes: ['monthly' => '20.00']);
        [$user, $service, $renewService] = $this->quoteFixture($capability);

        $invoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');
        $invoice->forceFill([
            'status' => InvoiceStatus::PAID,
            'paid_amount' => '20.00',
            'paid_at' => now(),
            'config_snapshot' => array_merge($invoice->config_snapshot ?? [], ['fulfillment_pending' => true]),
        ])->save();

        $renewService->processPaidRenewInvoice($invoice);
        // 重复回调/重复履约：不再向上游提交第二次采购
        $renewService->processPaidRenewInvoice($invoice);

        $this->assertSame(1, $capability->renewCalls);
        $this->assertSame('succeeded', (string) (($service->fresh()->provision_data ?? [])['renew_fulfillment_status'] ?? ''));
    }

    /* ----------------------------- 旧驱动兼容 ----------------------------- */

    #[Test]
    public function legacy_driver_without_quote_capability_keeps_original_flow(): void
    {
        $capability = new GuardLegacyInvoiceRenewalCapability;
        [$user, $service, $renewService] = $this->quoteFixture($capability);

        $invoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly');
        $this->assertSame('20.00', (string) $invoice->amount);
        $invoice->forceFill([
            'status' => InvoiceStatus::PAID,
            'paid_amount' => '20.00',
            'paid_at' => now(),
            'config_snapshot' => array_merge($invoice->config_snapshot ?? [], ['fulfillment_pending' => true]),
        ])->save();

        $renewService->processPaidRenewInvoice($invoice);

        $this->assertSame(1, $capability->renewCalls);
        $service->refresh();
        $provisionData = is_array($service->provision_data) ? $service->provision_data : [];
        $this->assertSame('succeeded', (string) ($provisionData['renew_fulfillment_status'] ?? ''));
        $this->assertSame(660002, (int) ($provisionData['upstream_invoice_id'] ?? 0));
    }

    /* -------------------------------- 夹具 -------------------------------- */

    /**
     * @return array{0: User, 1: Service, 2: ServiceRenewService}
     */
    private function fixture(): array
    {
        $user = User::query()->create([
            'email' => 'renew-guard-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => '续费守卫回归'.uniqid(),
            'product_type' => 'cloud_host',
            'status' => 1,
            'pricing' => ['monthly' => '20.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'auto_setup' => 0,
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'amount' => 20.00,
            'status' => ServiceStatus::ACTIVE,
            'expires_at' => now()->addMonth(),
        ]);

        return [$user, $service];
    }

    /**
     * 带自定义上游驱动（报价/旧账单续费能力）的完整续费编排。
     *
     * @return array{0: User, 1: Service, 2: ServiceRenewService}
     */
    private function quoteFixture(object $capability, bool $withAuditLog = false): array
    {
        [$user, $service] = $this->fixture();

        $operationLogService = $withAuditLog
            ? $this->createMock(OperationLogService::class)
            : $this->createMock(OperationLogService::class);

        if ($withAuditLog) {
            $operationLogService->expects($this->atLeastOnce())
                ->method('write')
                ->with(
                    null,
                    'system',
                    'upstream.purchase.blocked',
                    'invoice',
                    $this->anything(),
                    $this->callback(fn (array $detail): bool => str_contains((string) ($detail['reason'] ?? ''), '上游续费')),
                );
        }

        $driver = $capability instanceof ProvidesRenewalQuote
            ? new GuardQuoteDriver($capability)
            : new GuardLegacyRenewDriver($capability);

        $supplier = new Supplier(['name' => '守卫测试供应商']);
        $bindingResolver = new GuardQuoteBindingResolver($supplier, $driver::KEY);

        $renewService = new ServiceRenewService(
            new InvoiceService,
            new ProviderResolver(
                new ProviderRegistry([$driver]),
                $bindingResolver,
            ),
            $this->createMock(CouponService::class),
            $operationLogService,
            new class extends SettingService
            {
                public function getAutomationConfig(): array
                {
                    return array_merge(parent::defaultAutomationConfig(), [
                        'expire_unsuspend_notify_enabled' => false,
                    ]);
                }
            },
            $this->createMock(NotificationService::class),
            $bindingResolver,
        );

        return [$user, $service, $renewService];
    }
}

/* --------------------------------- 测试能力 --------------------------------- */

final class GuardQuoteCapability implements ProvidesRenewalQuote
{
    public int $renewCalls = 0;

    public ?array $lastRenewArgs = null;

    public function __construct(
        /** @var array<string, string> */
        public array $quotes = [],
        public bool $throwOnQuotes = false,
    ) {}

    /**
     * @return array<string, string>
     */
    public function renewalQuotes(Supplier $supplier, int $hostId): array
    {
        if ($this->throwOnQuotes) {
            throw new BusinessException('模拟上游报价接口不可达');
        }

        return $this->quotes;
    }

    public function renewServiceInvoice(Supplier $supplier, int $hostId, string $billingCycle, ?string $expectedAmount = null, ?string $reference = null, ?int $previousExpiry = null): array
    {
        $this->renewCalls++;
        $this->lastRenewArgs = [
            'host_id' => $hostId,
            'billing_cycle' => $billingCycle,
            'expected_amount' => $expectedAmount,
            'reference' => $reference,
            'previous_expiry' => $previousExpiry,
        ];

        return [
            'upstream_invoice_id' => 660001,
            'payment_completed' => true,
            'host_detail' => ['domainstatus' => 'Active', 'nextduedate' => '2030-01-01 00:00:00'],
        ];
    }
}

/** 模拟未实现报价能力的历史驱动：只提供账单化续费，编排层不得要求它先报价。 */
final class GuardLegacyInvoiceRenewalCapability implements ProvidesInvoiceRenewal
{
    public int $renewCalls = 0;

    public function renewServiceInvoice(Supplier $supplier, int $hostId, string $billingCycle): array
    {
        $this->renewCalls++;

        return [
            'upstream_invoice_id' => 660002,
            'payment_completed' => true,
            'host_detail' => ['domainstatus' => 'Active', 'nextduedate' => '2030-01-01 00:00:00'],
        ];
    }
}

abstract class GuardUpstreamDriverBase implements UpstreamDriver
{
    public function __construct(private readonly object $capability) {}

    public function supports(string $capability): bool
    {
        return in_array($capability, $this->capabilities(), true)
            || $this->capability instanceof $capability;
    }

    public function resolve(string $capability): ?object
    {
        return $this->supports($capability) ? $this->capability : null;
    }

    /**
     * @return array<int, class-string>
     */
    public function capabilities(): array
    {
        return [ProvidesRenewal::class];
    }
}

final class GuardQuoteDriver extends GuardUpstreamDriverBase
{
    public const KEY = 'test_renewal_guard_quote';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return '续费报价守卫测试能力';
    }

    /**
     * @return array<int, class-string>
     */
    public function capabilities(): array
    {
        return [ProvidesRenewal::class, ProvidesRenewalQuote::class];
    }
}

final class GuardLegacyRenewDriver extends GuardUpstreamDriverBase
{
    public const KEY = 'test_renewal_guard_legacy';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return '旧账单续费兼容测试能力';
    }

    /**
     * @return array<int, class-string>
     */
    public function capabilities(): array
    {
        return [ProvidesRenewal::class];
    }
}

final class GuardQuoteBindingResolver extends PluginBindingResolver
{
    public function __construct(
        private readonly Supplier $supplier,
        private readonly string $driverKey,
    ) {}

    public function providerKeyForService(Service $service): ?string
    {
        return $this->driverKey;
    }

    public function upstreamServiceIdForService(Service $service): ?string
    {
        return '88001';
    }

    public function supplierForService(Service $service): ?Supplier
    {
        return $this->supplier;
    }

    public function supplierForProduct(Product $product): ?Supplier
    {
        return $this->supplier;
    }

    public function supplierWithRuntimeCredentials(Supplier $supplier, bool $includeSecrets = true, ?string $providerKey = null): Supplier
    {
        return $supplier;
    }
}
