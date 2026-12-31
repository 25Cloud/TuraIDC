<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\RefundHoldException;
use App\Jobs\ProcessPaidOrderFulfillmentJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Service;
use App\Models\ServiceRefundHold;
use App\Models\ServiceUpstreamDeletionEvidence;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceRefundResourceGuard;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Finance\ServiceDeletionEvidenceService;
use App\Services\Finance\ServiceRefundHoldService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\Order\OrderService;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Services\User\UserService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use ReflectionMethod;
use Tests\Fakes\TestPaymentGateway;
use Tests\TestCase;

class InvoiceRefundResourceGuardTest extends TestCase
{
    public function test_unprovisioned_pending_service_is_refundable(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);

        $this->assertNull(app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh()));
        $this->assertNotNull($service->fresh());
    }

    public function test_pending_service_with_upstream_evidence_is_blocked(): void
    {
        $cases = [
            'stored host id' => ['upstream_host_id' => 777],
            'stored host ids' => ['upstream_host_ids' => [777]],
            'upstream invoice id' => ['upstream_invoice_id' => 998],
            'uncertain provision' => ['upstream_provision_uncertain_at' => now()->format('Y-m-d H:i:s')],
            'renew in flight' => ['renew_inflight' => ['invoice_id' => 1, 'status' => 'pending_submit']],
        ];

        foreach ($cases as $label => $provisionData) {
            [$user, $product, $order, $invoice] = $this->paidFixture();
            $this->makeService($user, $product, [
                'order_id' => $order->id,
                'invoice_id' => $invoice->id,
                'status' => ServiceStatus::PENDING,
                'provision_data' => $provisionData,
            ]);

            $reason = app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh());
            $this->assertSame(InvoiceRefundResourceGuard::RESOURCE_BLOCKED, $reason, $label);
        }
    }

    public function test_pending_service_with_binding_host_is_blocked_by_real_binding_identity(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);

        $resolver = Mockery::mock(PluginBindingResolver::class);
        $resolver->shouldReceive('withReadScope')->andReturnUsing(static fn (callable $callback) => $callback());
        $resolver->shouldReceive('preloadServiceBindings')->once();
        $resolver->shouldReceive('serviceUpstreamIdentity')->once()->andReturn([
            'supplier_id' => 9,
            'upstream_host_id' => '777',
            'provider_key' => 'test_provider',
        ]);
        $this->app->instance(PluginBindingResolver::class, $resolver);

        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );
    }

    public function test_non_pending_and_soft_deleted_services_are_blocked(): void
    {
        foreach ([ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED, ServiceStatus::CANCELLED] as $status) {
            [$user, $product, $order, $invoice] = $this->paidFixture();
            $this->makeService($user, $product, [
                'order_id' => $order->id,
                'invoice_id' => $invoice->id,
                'status' => $status,
            ]);

            $this->assertSame(
                InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
                app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh()),
                'status='.$status
            );
        }

        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $service->delete();

        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );
    }

    public function test_reverse_linked_multi_instance_missing_and_cross_user_associations_are_blocked(): void
    {
        // 仅通过 services.invoice_id 反向关联
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $this->makeService($user, $product, [
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::ACTIVE,
        ]);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 仅通过 services.order_id 反向关联
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $this->makeService($user, $product, [
            'order_id' => $order->id,
            'status' => ServiceStatus::ACTIVE,
        ]);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 同单两个实例：一个 PENDING 可退、一个 ACTIVE 必须拦截
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $this->makeService($user, $product, [
            'order_id' => $order->id,
            'status' => ServiceStatus::ACTIVE,
        ]);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 账单/订单显式指向已不存在的实例
        [$user, $product, $order, $invoice] = $this->paidFixture();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('invoices')->where('id', (int) $invoice->id)->update(['service_id' => 999999999]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 关联实例属于其他用户
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $other = $this->makeUser('other');
        $this->makeService($other, $product, [
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 订单用户与账单用户不一致
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $other = $this->makeUser('other-order');
        $otherOrder = $this->makeOrder($other, $product);
        $invoice->forceFill(['order_id' => $otherOrder->id])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );
    }

    public function test_renewal_invoice_uses_fulfillment_not_base_service_active(): void
    {
        // 已确认失败且无上游账单/inflight：即使原实例 ACTIVE 也允许退款
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $invoice->forceFill(['config_snapshot' => array_merge($invoice->config_snapshot ?? [], [
            'renew_service_id' => $service->id,
            'renew_fulfillment_status' => 'failed',
        ])])->save();
        $service->forceFill(['provision_data' => array_merge($service->provision_data ?? [], [
            'renew_invoice_id' => $invoice->id,
            'renew_fulfillment_status' => 'failed',
        ])])->save();
        $this->assertNull(app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh()));

        // processing/在上游提交中：拦截
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $invoice->forceFill(['config_snapshot' => array_merge($invoice->config_snapshot ?? [], [
            'renew_service_id' => $service->id,
            'renew_fulfillment_status' => 'processing',
        ])])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RENEW_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 已履约
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $invoice->forceFill(['config_snapshot' => array_merge($invoice->config_snapshot ?? [], [
            'renew_service_id' => $service->id,
            'renew_fulfillment_status' => 'succeeded',
        ])])->save();
        $service->forceFill(['provision_data' => array_merge($service->provision_data ?? [], [
            'renew_invoice_id' => $invoice->id,
            'renew_fulfillment_status' => 'succeeded',
            'last_renew_invoice_id' => $invoice->id,
        ])])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RENEW_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 已产生上游续费账单或 inflight：拦截
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $invoice->forceFill(['config_snapshot' => array_merge($invoice->config_snapshot ?? [], [
            'renew_service_id' => $service->id,
            'renew_fulfillment_status' => 'failed',
            'upstream_invoice_id' => 9001,
        ])])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RENEW_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $invoice->forceFill(['config_snapshot' => array_merge($invoice->config_snapshot ?? [], [
            'renew_service_id' => $service->id,
            'renew_fulfillment_status' => 'failed',
            'renew_inflight' => ['invoice_id' => $invoice->id, 'status' => 'pending_submit'],
        ])])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RENEW_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 无履约记录但旧版本已有续费成功时间：拦截；无任何记录且没有尝试时间：视为未提交待履约允许
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $service->forceFill(['provision_data' => [
            'last_renewed_at' => now()->addMinute()->format('Y-m-d H:i:s'),
        ]])->save();
        $invoice->forceFill(['config_snapshot' => array_merge($invoice->config_snapshot ?? [], [
            'renew_service_id' => $service->id,
        ])])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RENEW_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );

        // 没有履约记录、没有上游账单/inflight/尝试记录：视为已付待履约可退
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $service->forceFill(['provision_data' => [
            'last_renewed_at' => now()->subDays(2)->format('Y-m-d H:i:s'),
        ]])->save();
        $this->assertNull(app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh()));
    }

    public function test_soft_deleted_failed_renew_target_is_blocked(): void
    {
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $invoice->forceFill(['config_snapshot' => array_merge($invoice->config_snapshot ?? [], [
            'renew_service_id' => $service->id,
            'renew_fulfillment_status' => 'failed',
        ])])->save();
        $service->forceFill(['provision_data' => array_merge($service->provision_data ?? [], [
            'renew_invoice_id' => $invoice->id,
            'renew_fulfillment_status' => 'failed',
        ])])->save();
        $service->delete();

        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh())
        );
    }

    public function test_admin_invoice_balance_refund_is_blocked_before_mutation_for_reverse_linked_active_service(): void
    {
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $this->makeService($user, $product, [
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::ACTIVE,
        ]);

        $beforeBalance = (string) $user->fresh()->balance;
        try {
            app(UserService::class)->refundInvoice($user->fresh(), (int) $invoice->id, [
                'refund_method' => 'balance',
                'amount' => '50.00',
                'remark' => 'should be blocked',
            ], $this->adminContext());
            $this->fail('账单退款应被资源守卫拦截');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请先在服务控制台处理资源', $exception->getMessage());
        }

        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->fresh()->status);
        $this->assertSame(OrderStatus::PAID, (int) $order->fresh()->status);
        $this->assertSame(0, Refund::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, ServiceRefundHold::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame($beforeBalance, (string) $user->fresh()->balance);
    }

    public function test_invoice_precheck_uses_same_guard(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $this->makeService($user, $product, [
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::ACTIVE,
        ]);

        $service = app(UserService::class);
        $reflection = new \ReflectionClass($service);
        $summaryMethod = $reflection->getMethod('buildInvoicePaymentSummary');
        $summaryMethod->setAccessible(true);
        $actionsMethod = $reflection->getMethod('resolveInvoiceRefundActions');
        $actionsMethod->setAccessible(true);
        $invoice = $invoice->fresh()->loadMissing(['service', 'order', 'payments']);

        $actions = (array) $actionsMethod->invoke(
            $service,
            $invoice,
            $summaryMethod->invoke($service, $invoice)
        );

        $this->assertFalse($actions['can_balance']);
        $this->assertFalse($actions['can_original']);
        $this->assertStringContainsString('请先在服务控制台处理资源', (string) $actions['blocked_reason']);
    }

    public function test_service_refund_entry_is_guarded_by_default_and_has_explicit_internal_opt_out(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'status' => ServiceStatus::ACTIVE,
        ]);

        try {
            app(UserService::class)->refundService($user->fresh(), (int) $service->id, [
                'refund_method' => 'balance',
                'amount' => '50.00',
                'remark' => 'should be blocked',
            ], $this->adminContext());
            $this->fail('服务入口退款应默认被资源守卫拦截');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请先在服务控制台处理资源', $exception->getMessage());
        }
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(0, Refund::query()->where('invoice_id', $invoice->id)->count());

        // 内部对账/插件结算显式豁免
        app(UserService::class)->refundService($user->fresh(), (int) $service->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => 'internal settlement',
        ], $this->adminContext(), false);

        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(1, Refund::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_pending_service_no_upstream_balance_refund_succeeds(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);

        app(UserService::class)->refundInvoice($user->fresh(), (int) $invoice->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => '未开通正常退款',
        ], $this->adminContext());

        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame('50.00', (string) $user->fresh()->balance);
        $this->assertSame(1, Refund::query()->where('invoice_id', $invoice->id)->count());

        try {
            app(UserService::class)->refundInvoice($user->fresh(), (int) $invoice->id, [
                'refund_method' => 'balance',
                'amount' => '50.00',
                'remark' => '重复退款',
            ], $this->adminContext());
            $this->fail('重复退款应被拒绝');
        } catch (BusinessException) {
            // 已退款账单由预检拒绝，不得再次动余额。
        }
        $this->assertSame('50.00', (string) $user->fresh()->balance);
        $this->assertSame(1, Refund::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_order_manual_refund_entry_also_uses_guard_by_default(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $this->makeService($user, $product, [
            'order_id' => $order->id,
            'status' => ServiceStatus::ACTIVE,
        ]);

        try {
            app(OrderService::class)->updateManualPaymentStatus($order->fresh(), [
                'action' => 'refund',
                'refund_method' => 'balance',
            ], $this->adminContext());
            $this->fail('订单手工退款入口应默认被资源守卫拦截');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请先在服务控制台处理资源', $exception->getMessage());
        }

        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(0, Refund::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_service_refund_entry_rejects_multiple_invoices(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $this->makeInvoice($user, $order, [
            'amount' => '30.00',
            'paid_amount' => '30.00',
        ]);

        try {
            app(UserService::class)->refundService($user->fresh(), (int) $service->id, [
                'refund_method' => 'balance',
                'amount' => '50.00',
            ], $this->adminContext());
            $this->fail('服务入口在多账单订单上不能按 HasOne 任取账单');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('关联多张账单', $exception->getMessage());
        }

        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(0, Refund::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_internal_auto_renew_superseded_refund_context_is_exempt(): void
    {
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);

        app(PaymentService::class)->refundInvoiceToBalance($user->fresh(), $invoice->fresh(), [
            'amount' => '50.00',
            'remark' => '旧续费账单被新账单取代自动退款',
        ], [
            'actor_type' => 'system',
            'operator' => 'auto_refund',
            'actor_name' => '续费账单被更新账单取代自动退款',
            'source' => 'renew_superseded_auto_refund',
            'trace_id' => 'auto_refund:renew:'.$invoice->id,
        ]);

        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(1, Refund::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_admin_original_refund_blocks_before_gateway_when_resource_is_active(): void
    {
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $this->makeService($user, $product, [
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::ACTIVE,
        ]);
        $gateway = $this->makeFakePaymentGateway(['enabled' => true]);
        $paymentService = $this->makePaymentService($gateway);

        try {
            $paymentService->refundOrder($order->fresh(), ['refund_method' => 'original'], $this->adminContext(), (int) $invoice->id);
            $this->fail('原路退款应被资源守卫拦截');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请先在服务控制台处理资源', $exception->getMessage());
        }

        $this->assertSame(0, $gateway->countCalls('refund'));
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(OrderStatus::PAID, (int) $order->fresh()->status);
    }

    public function test_multi_invoice_original_refund_only_targets_explicit_invoice(): void
    {
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $secondInvoice = $this->makeInvoice($user, $order, [
            'amount' => '30.00',
            'paid_amount' => '30.00',
        ]);
        $secondPayment = $this->makePayment($user, $order, $secondInvoice, [
            'amount' => '30.00',
        ]);
        $gateway = $this->makeFakePaymentGateway(['enabled' => true]);
        $paymentService = $this->makePaymentService($gateway);

        try {
            $paymentService->refundOrder($order->fresh(), ['refund_method' => 'balance'], $this->adminContext());
            $this->fail('未指定目标账单的多账单订单退款应被拦截');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('关联多张账单', $exception->getMessage());
        }

        $result = $paymentService->refundOrder(
            $order->fresh(),
            ['refund_method' => 'original'],
            $this->adminContext(),
            (int) $invoice->id,
        );

        $this->assertFalse((bool) ($result['already_refunded'] ?? false));
        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(InvoiceStatus::PAID, (int) $secondInvoice->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, (int) $payment->fresh()->status);
        $this->assertSame(PaymentStatus::SUCCESS, (int) $secondPayment->fresh()->status);
    }

    public function test_gateway_refund_landing_rechecks_resource_and_requires_manual_reconciliation(): void
    {
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $gateway = $this->makeFakePaymentGateway([
            'enabled' => true,
            'refund' => function () use ($user, $product, $order, $invoice): array {
                $this->makeService($user, $product, [
                    'invoice_id' => $invoice->id,
                    'order_id' => $order->id,
                    'status' => ServiceStatus::ACTIVE,
                ]);

                return [
                    'trade_no' => 'RACE-REFUND-TRADE',
                    'out_trade_no' => 'RACE-REFUND',
                    'refund_fee' => '50.00',
                ];
            },
        ]);
        $paymentService = $this->makePaymentService($gateway);

        try {
            $paymentService->refundOrder($order->fresh(), ['refund_method' => 'original'], $this->adminContext(), (int) $invoice->id);
            $this->fail('网关退款期间资源已交付时必须转人工对账');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请人工对账处理', $exception->getMessage());
        }

        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(1, Service::query()->where('invoice_id', $invoice->id)->where('status', ServiceStatus::ACTIVE)->count());
    }

    public function test_multi_invoice_balance_refunds_second_after_first_invoice_refunded(): void
    {
        [$user, $product, $order, $firstInvoice, $firstPayment] = $this->paidFixture();
        $secondInvoice = $this->makeInvoice($user, $order, [
            'amount' => '30.00',
            'paid_amount' => '30.00',
        ]);
        $secondPayment = $this->makePayment($user, $order, $secondInvoice, [
            'amount' => '30.00',
        ]);
        $paymentService = app(PaymentService::class);

        $first = $paymentService->refundInvoiceToBalance($user->fresh(), $firstInvoice->fresh(), [
            'amount' => '50.00',
            'remark' => '先退第一张账单',
        ], $this->adminContext());
        $this->assertFalse((bool) ($first['already_refunded'] ?? false));
        $this->assertSame(OrderStatus::REFUNDED, (int) $order->fresh()->status);

        $second = $paymentService->refundInvoiceToBalance($user->fresh(), $secondInvoice->fresh(), [
            'amount' => '30.00',
            'remark' => '第二张账单仍可退',
        ], $this->adminContext());

        $this->assertFalse((bool) ($second['already_refunded'] ?? false), '订单 REFUNDED 不能代表第二张账单已退款');
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $secondInvoice->fresh()->status);
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $firstInvoice->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, (int) $secondPayment->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, (int) $firstPayment->fresh()->status);
        $this->assertSame(1, Refund::query()->where('invoice_id', $firstInvoice->id)->count());
        $this->assertSame(1, Refund::query()->where('invoice_id', $secondInvoice->id)->count());
    }

    public function test_multi_invoice_gateway_refunds_second_after_first_order_refunded(): void
    {
        [$user, $product, $order, $firstInvoice, $firstPayment] = $this->paidFixture();
        $secondInvoice = $this->makeInvoice($user, $order, [
            'amount' => '30.00',
            'paid_amount' => '30.00',
        ]);
        $secondPayment = $this->makePayment($user, $order, $secondInvoice, [
            'amount' => '30.00',
        ]);
        $gateway = $this->makeFakePaymentGateway(['enabled' => true]);
        $paymentService = $this->makePaymentService($gateway);

        $first = $paymentService->refundOrder(
            $order->fresh(),
            ['refund_method' => 'original'],
            $this->adminContext(),
            (int) $firstInvoice->id,
        );
        $this->assertFalse((bool) ($first['already_refunded'] ?? false));
        $this->assertSame(OrderStatus::REFUNDED, (int) $order->fresh()->status);

        $second = $paymentService->refundOrder(
            $order->fresh(),
            ['refund_method' => 'original'],
            $this->adminContext(),
            (int) $secondInvoice->id,
        );

        $this->assertFalse((bool) ($second['already_refunded'] ?? false), '订单 REFUNDED 不能代表第二张账单已退款');
        $this->assertSame(2, $gateway->countCalls('refund'));
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $secondInvoice->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, (int) $secondPayment->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, (int) $firstPayment->fresh()->status);
    }

    public function test_gateway_landing_with_payment_refunded_but_missing_record_requires_manual_reconciliation(): void
    {
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $gateway = $this->makeFakePaymentGateway([
            'enabled' => true,
            'refund' => function () use ($payment): array {
                // 模拟并发路径只改了支付状态，却没有留下当前账单的有效退款记录。
                $payment->forceFill([
                    'status' => PaymentStatus::REFUNDED,
                    'callback_raw' => [],
                ])->save();

                return [
                    'trade_no' => 'RACE-EMPTY-RECORD',
                    'out_trade_no' => 'RACE-EMPTY',
                    'refund_fee' => '50.00',
                ];
            },
        ]);
        $paymentService = $this->makePaymentService($gateway);

        try {
            $paymentService->refundOrder($order->fresh(), ['refund_method' => 'original'], $this->adminContext(), (int) $invoice->id);
            $this->fail('缺少当前账单退款记录时不得标记账单已退');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请人工对账处理', $exception->getMessage());
        }

        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status, '缺少退款记录时账单不得被标为已退');
        $this->assertSame(PaymentStatus::REFUNDED, (int) $payment->fresh()->status);
    }

    public function test_balance_payment_refunded_but_missing_record_requires_manual_reconciliation(): void
    {
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $payment->forceFill([
            'status' => PaymentStatus::REFUNDED,
            'callback_raw' => [],
        ])->save();

        try {
            app(PaymentService::class)->refundInvoiceToBalance($user->fresh(), $invoice->fresh(), [
                'amount' => '50.00',
                'remark' => '缺少退款记录',
            ], $this->adminContext());
            $this->fail('支付记录缺少退款记录时必须人工对账');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请人工对账处理', $exception->getMessage());
        }

        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(0, Refund::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_finance_deleted_evidence_allows_balance_refund(): void
    {
        $fixture = $this->financeEvidenceFixture();
        $service = $fixture['service']->fresh();
        $invoice = $fixture['invoice']->fresh();

        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
        $this->assertTrue(app(ServiceDeletionEvidenceService::class)->confirmsFinanceDeletion($service));
        $this->assertNull(app(InvoiceRefundResourceGuard::class)->blockedReason($invoice));

        app(UserService::class)->refundInvoice($fixture['user']->fresh(), (int) $invoice->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => '财务上游已确认删除',
        ], $this->adminContext());

        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, (int) $fixture['payment']->fresh()->status);
        $this->assertSame(1, Refund::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_finance_deleted_evidence_allows_original_refund(): void
    {
        $fixture = $this->financeEvidenceFixture();
        $gateway = $this->makeFakePaymentGateway(['enabled' => true]);
        $paymentService = $this->makePaymentService($gateway);

        $result = $paymentService->refundOrder(
            $fixture['order']->fresh(),
            ['refund_method' => 'original'],
            $this->adminContext(),
            (int) $fixture['invoice']->id,
        );

        $this->assertFalse((bool) ($result['already_refunded'] ?? false));
        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $fixture['invoice']->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, (int) $fixture['payment']->fresh()->status);
    }

    public function test_finance_deleted_evidence_allows_service_entry_refund(): void
    {
        $fixture = $this->financeEvidenceFixture();

        app(UserService::class)->refundService($fixture['user']->fresh(), (int) $fixture['service']->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => '服务入口已删除退款',
        ], $this->adminContext());

        $this->assertSame(InvoiceStatus::REFUNDED, (int) $fixture['invoice']->fresh()->status);
        $this->assertSame(1, Refund::query()->where('invoice_id', $fixture['invoice']->id)->count());
    }

    public function test_manual_cancelled_or_legacy_sync_time_without_evidence_is_blocked(): void
    {
        // 手工改成 CANCELLED、无证据
        $manual = $this->financeEvidenceFixture(syncDeleted: false);
        $service = $manual['service']->fresh();
        $service->forceFill(['status' => ServiceStatus::CANCELLED])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($manual['invoice']->fresh())
        );

        // 旧版 last_synced_at / upstream_status=Deleted，但没有独立证据表记录
        $legacy = $this->financeEvidenceFixture(syncDeleted: false);
        $service = $legacy['service']->fresh();
        $provision = array_merge($service->provision_data ?? [], [
            'upstream_status' => 'Deleted',
            'last_synced_at' => now()->format('Y-m-d H:i:s'),
            'last_status_sync_at' => now()->format('Y-m-d H:i:s'),
        ]);
        $service->forceFill(['status' => ServiceStatus::CANCELLED, 'provision_data' => $provision])->save();
        app(ServiceUpstreamBindingWriter::class)->syncServiceState($service->fresh(), $legacy['product'], $provision);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($legacy['invoice']->fresh())
        );
        $this->assertSame(0, ServiceUpstreamDeletionEvidence::query()->where('service_id', $service->id)->count());
    }

    public function test_wrong_supplier_or_host_evidence_is_blocked(): void
    {
        $wrongSupplier = $this->financeEvidenceFixture();
        $evidence = ServiceUpstreamDeletionEvidence::query()
            ->where('service_id', $wrongSupplier['service']->id)
            ->whereNull('invalidated_at')
            ->firstOrFail();
        $evidence->forceFill(['supplier_id' => (int) $evidence->supplier_id + 1])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($wrongSupplier['invoice']->fresh())
        );

        $wrongHost = $this->financeEvidenceFixture();
        $evidence = ServiceUpstreamDeletionEvidence::query()
            ->where('service_id', $wrongHost['service']->id)
            ->whereNull('invalidated_at')
            ->firstOrFail();
        $evidence->forceFill(['upstream_host_id' => (string) ($wrongHost['host_id'] + 1)])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($wrongHost['invoice']->fresh())
        );
    }

    public function test_multi_host_another_active_soft_deleted_and_other_provider_are_blocked(): void
    {
        // 多主机
        $multiHost = $this->financeEvidenceFixture();
        $service = $multiHost['service']->fresh();
        $provision = array_merge($service->provision_data ?? [], [
            'upstream_host_ids' => [$multiHost['host_id'], $multiHost['host_id'] + 1],
        ]);
        $service->forceFill(['provision_data' => $provision])->save();
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($multiHost['invoice']->fresh())
        );

        // 同单另一台仍在运行
        $otherActive = $this->financeEvidenceFixture();
        $this->makeService($otherActive['user'], $otherActive['product'], [
            'order_id' => $otherActive['order']->id,
            'status' => ServiceStatus::ACTIVE,
        ]);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($otherActive['invoice']->fresh())
        );

        // 本地记录被软删
        $softDeleted = $this->financeEvidenceFixture();
        $softDeleted['service']->fresh()->delete();
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($softDeleted['invoice']->fresh())
        );

        // 魔方云 provider 不写入财务删除证据、也不得据此放行
        $mofang = $this->financeEvidenceFixture(providerKey: ProviderKey::MOFANG_CLOUD_API);
        $this->assertSame(0, ServiceUpstreamDeletionEvidence::query()->where('service_id', $mofang['service']->id)->count());
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($mofang['invoice']->fresh())
        );
    }

    public function test_new_active_sync_and_identity_mismatch_invalidate_evidence(): void
    {
        $active = $this->financeEvidenceFixture();
        $evidence = ServiceUpstreamDeletionEvidence::query()
            ->where('service_id', $active['service']->id)
            ->whereNull('invalidated_at')
            ->firstOrFail();
        $this->syncFinanceHost($active['service'], ['id' => $active['host_id'], 'domainstatus' => 'Active']);
        $this->assertNotNull($evidence->fresh()->invalidated_at);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($active['invoice']->fresh())
        );

        $mismatch = $this->financeEvidenceFixture();
        $evidence = ServiceUpstreamDeletionEvidence::query()
            ->where('service_id', $mismatch['service']->id)
            ->whereNull('invalidated_at')
            ->firstOrFail();
        $this->syncFinanceHost($mismatch['service'], ['id' => $mismatch['host_id'] + 1, 'domainstatus' => 'Deleted']);
        $service = $mismatch['service']->fresh();
        $this->assertNotNull($evidence->fresh()->invalidated_at);
        $this->assertSame(
            ServiceDeletionEvidenceService::IDENTITY_ERROR,
            $service->provision_data['status_sync_error'] ?? null
        );
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($mismatch['invoice']->fresh())
        );
    }

    public function test_manual_status_and_binding_changes_invalidate_evidence(): void
    {
        $statusChanged = $this->financeEvidenceFixture();
        $evidence = ServiceUpstreamDeletionEvidence::query()
            ->where('service_id', $statusChanged['service']->id)
            ->whereNull('invalidated_at')
            ->firstOrFail();
        app(UserService::class)->updateServiceMeta($statusChanged['user']->fresh(), (int) $statusChanged['service']->id, [
            'status' => ServiceStatus::ACTIVE,
        ], $this->adminContext());
        $this->assertNotNull($evidence->fresh()->invalidated_at);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($statusChanged['invoice']->fresh())
        );

        $bindingChanged = $this->financeEvidenceFixture();
        $evidence = ServiceUpstreamDeletionEvidence::query()
            ->where('service_id', $bindingChanged['service']->id)
            ->whereNull('invalidated_at')
            ->firstOrFail();
        app(UserService::class)->updateServiceMeta($bindingChanged['user']->fresh(), (int) $bindingChanged['service']->id, [
            'upstream_host_id' => $bindingChanged['host_id'] + 1,
        ], $this->adminContext());
        $this->assertNotNull($evidence->fresh()->invalidated_at);
        $this->assertSame(
            InvoiceRefundResourceGuard::RESOURCE_BLOCKED,
            app(InvoiceRefundResourceGuard::class)->blockedReason($bindingChanged['invoice']->fresh())
        );
    }

    public function test_empty_or_runtime_only_sync_does_not_create_evidence(): void
    {
        $fixture = $this->financeEvidenceFixture(syncDeleted: false);
        $service = $fixture['service']->fresh();
        $evidenceService = app(ServiceDeletionEvidenceService::class);

        $this->assertNull($evidenceService->recordFromHost($service, [], ServiceDeletionEvidenceService::SOURCE_HOST_DETAIL));
        $this->assertNull($evidenceService->recordFromHost(
            $service,
            ['id' => $fixture['host_id'], 'domainstatus' => ''],
            ServiceDeletionEvidenceService::SOURCE_STATUS_SYNC
        ));
        app(ServiceDetailService::class)->syncServiceFromRemote($service, [], ['status' => 'off'], []);

        $this->assertSame(0, ServiceUpstreamDeletionEvidence::query()->where('service_id', $service->id)->count());
    }

    public function test_status_sync_snapshot_captures_finance_deleted_evidence(): void
    {
        $fixture = $this->financeEvidenceFixture(syncDeleted: false);
        $service = $fixture['service']->fresh();
        $statusSync = new ServiceStatusSyncService(new ProviderResolver(new ProviderRegistry([])));
        $method = new ReflectionMethod($statusSync, 'syncServiceSnapshot');
        $method->setAccessible(true);

        $method->invoke(
            $statusSync,
            $service,
            ['id' => $fixture['host_id'], 'domainstatus' => 'Deleted'],
            ['status' => 'off'],
            null
        );

        $service = $service->fresh();
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
        $this->assertDatabaseHas('service_upstream_deletion_evidence', [
            'service_id' => (int) $service->id,
            'service_upstream_binding_id' => $fixture['binding_id'],
            'supplier_id' => (int) $fixture['supplier']->id,
            'upstream_host_id' => (string) $fixture['host_id'],
            'upstream_status' => 'deleted',
            'source' => ServiceDeletionEvidenceService::SOURCE_STATUS_SYNC,
            'invalidated_at' => null,
        ]);
        $this->assertNull(app(InvoiceRefundResourceGuard::class)->blockedReason($fixture['invoice']->fresh()));
    }

    public function test_pending_balance_refund_creates_and_keeps_active_hold(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);

        app(UserService::class)->refundInvoice($user->fresh(), (int) $invoice->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => '未交付退款',
        ], $this->adminContext());

        $hold = ServiceRefundHold::query()
            ->where('service_id', (int) $service->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->first();
        $this->assertNotNull($hold);
        $this->assertSame((int) $invoice->id, (int) $hold->invoice_id);
        $this->assertSame((int) $order->id, (int) $hold->order_id);
        $this->assertSame((int) $user->id, (int) $hold->user_id);
        $this->assertNull($hold->released_at);
        $this->assertSame('admin_refund_pending', $hold->reason);
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
    }

    public function test_gateway_refund_creates_hold_before_call_then_releases_on_failure_and_keeps_on_success(): void
    {
        // 网关失败：先验证 hold 已在网关调用前落库，失败后只释放本次新建 hold。
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $seenHoldBeforeGateway = false;
        $failingGateway = $this->makeFakePaymentGateway([
            'enabled' => true,
            'refund' => function () use (&$seenHoldBeforeGateway, $service): array {
                $seenHoldBeforeGateway = ServiceRefundHold::query()
                    ->where('service_id', (int) $service->id)
                    ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
                    ->exists();

                throw new BusinessException('易支付退款失败：余额不足');
            },
        ]);
        try {
            $this->makePaymentService($failingGateway)->refundOrder(
                $order->fresh(),
                ['refund_method' => 'original'],
                $this->adminContext(),
                (int) $invoice->id,
            );
            $this->fail('网关失败应抛出异常');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('易支付退款失败：余额不足', $exception->getMessage());
        }
        $this->assertTrue($seenHoldBeforeGateway, '网关调用前必须已有 active hold');
        $this->assertSame(0, ServiceRefundHold::query()
            ->where('service_id', (int) $service->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(0, ServiceRefundHold::query()
            ->where('service_id', (int) $service->id)
            ->where('released_at', null)
            ->count());
        try {
            app(ProvisionService::class)->processPaidOrder($order->fresh());
        } catch (RefundHoldException) {
            $this->fail('网关失败释放 hold 后应允许恢复开通流程');
        }

        // 网关成功：hold 保留，继续自动开通被 hold 阻止。
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $successGateway = $this->makeFakePaymentGateway(['enabled' => true]);
        $this->makePaymentService($successGateway)->refundOrder(
            $order->fresh(),
            ['refund_method' => 'original'],
            $this->adminContext(),
            (int) $invoice->id,
        );
        $this->assertSame(1, ServiceRefundHold::query()
            ->where('service_id', (int) $service->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);

        try {
            app(ProvisionService::class)->processPaidOrder($order->fresh());
            $this->fail('退款成功后的 hold 应阻止自动开通');
        } catch (RefundHoldException) {
            // 预期：不调用上游、不改订单状态、不写 provision_error。
        }
        $this->assertSame(OrderStatus::REFUNDED, (int) $order->fresh()->status);
        $this->assertArrayNotHasKey('provision_error', $service->fresh()->provision_data ?? []);

        // 即使人工释放了 hold，已退款订单/账单仍不能重新开通。
        app(ServiceRefundHoldService::class)->releaseActiveForInvoiceId((int) $invoice->id, 'manual_after_refund');
        try {
            app(ProvisionService::class)->processPaidOrder($order->fresh());
            $this->fail('已退款订单即使释放 hold 也不能重新开通');
        } catch (RefundHoldException $exception) {
            $this->assertStringContainsString('已退款/取消', $exception->getMessage());
        }
    }

    public function test_second_invoice_conflicts_with_active_hold_while_same_invoice_retry_reuses(): void
    {
        [$user, $product, $order, $firstInvoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $firstInvoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        // 第一张账单尚未完成退款，仅存在 active hold（例如网关结果未知待人工核对）。
        DB::transaction(function () use ($firstInvoice): void {
            app(ServiceRefundHoldService::class)->acquireForInvoice($firstInvoice->fresh(), [
                'refund_hold_reason' => 'unresolved_first_invoice',
            ]);
        });

        $secondInvoice = $this->makeInvoice($user, $order, [
            'amount' => '30.00',
            'paid_amount' => '30.00',
        ]);
        $this->makePayment($user, $order, $secondInvoice, ['amount' => '30.00']);
        try {
            app(UserService::class)->refundInvoice($user->fresh(), (int) $secondInvoice->id, [
                'refund_method' => 'balance',
                'amount' => '30.00',
                'remark' => '不同账单不得并行退款',
            ], $this->adminContext());
            $this->fail('已有其他账单 hold 时应冲突拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('其他退款处理中', $exception->getMessage());
        }
        $this->assertSame(InvoiceStatus::PAID, (int) $secondInvoice->fresh()->status);
        $this->assertSame(0, ServiceRefundHold::query()->where('invoice_id', $secondInvoice->id)->count());

        // 同 invoice 已有 active hold：幂等复用，不产生重复 hold。
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        DB::transaction(function () use ($invoice): void {
            app(ServiceRefundHoldService::class)->acquireForInvoice($invoice->fresh(), [
                'refund_hold_reason' => 'stale_same_invoice',
            ]);
        });
        $gateway = $this->makeFakePaymentGateway(['enabled' => true]);
        $this->makePaymentService($gateway)->refundOrder(
            $order->fresh(),
            ['refund_method' => 'original'],
            $this->adminContext(),
            (int) $invoice->id,
        );
        $this->assertSame(1, ServiceRefundHold::query()
            ->where('service_id', (int) $service->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
    }

    public function test_multiple_linked_pending_services_all_receive_holds_and_soft_deleted_is_included(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $s1 = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $s2 = $this->makeService($user, $product, [
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $s3 = $this->makeService($user, $product, [
            'status' => ServiceStatus::PENDING,
        ]);
        $invoice->forceFill(['service_id' => $s3->id])->save();
        $order->forceFill(['service_id' => $s1->id])->save();

        app(UserService::class)->refundInvoice($user->fresh(), (int) $invoice->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => '多实例退款',
        ], $this->adminContext());

        $this->assertSame(4, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        $this->assertSame(1, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('service_id', 0)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        foreach ([$s1->id, $s2->id, $s3->id] as $serviceId) {
            $this->assertSame(1, ServiceRefundHold::query()
                ->where('service_id', (int) $serviceId)
                ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
                ->count());
        }

        // hold 服务自身包含软删 PENDING 关联实例（退款资源守卫仍会先拦截软删退款）。
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $softDeleted = $this->makeService($user, $product, [
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $softDeleted->delete();
        DB::transaction(function () use ($invoice): void {
            app(ServiceRefundHoldService::class)->acquireForInvoice($invoice->fresh());
        });
        $this->assertSame(1, ServiceRefundHold::query()
            ->where('service_id', (int) $softDeleted->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
    }

    public function test_renewal_active_and_internal_opt_out_do_not_create_hold(): void
    {
        [$user, $product, $order, $invoice, $service] = $this->renewFixture();
        $invoice->forceFill(['config_snapshot' => array_merge($invoice->config_snapshot ?? [], [
            'renew_service_id' => $service->id,
            'renew_fulfillment_status' => 'failed',
        ])])->save();
        $service->forceFill(['provision_data' => array_merge($service->provision_data ?? [], [
            'renew_invoice_id' => $invoice->id,
            'renew_fulfillment_status' => 'failed',
        ])])->save();
        app(UserService::class)->refundInvoice($user->fresh(), (int) $invoice->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => '续费已确认未履约',
        ], $this->adminContext());
        $this->assertSame(0, ServiceRefundHold::query()->where('service_id', (int) $service->id)->count());

        [$user, $product, $order, $invoice] = $this->paidFixture();
        $pending = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        app(UserService::class)->refundService($user->fresh(), (int) $pending->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => '内部对账显式豁免',
        ], $this->adminContext(), false);
        $this->assertSame(0, ServiceRefundHold::query()->where('invoice_id', (int) $invoice->id)->count());
        $this->assertSame(0, ServiceRefundHold::query()
            ->where('service_id', (int) $pending->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
    }

    public function test_provision_entries_are_blocked_by_hold_without_failure_side_effects(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        DB::transaction(function () use ($invoice): void {
            app(ServiceRefundHoldService::class)->acquireForInvoice($invoice->fresh());
        });
        $beforeProvision = $service->fresh()->provision_data;
        $beforeOrderStatus = (int) $order->fresh()->status;
        $provisionService = app(ProvisionService::class);

        try {
            $provisionService->processPaidOrder($order->fresh());
            $this->fail('存在 active hold 时开通入口必须抛出受控 RefundHoldException');
        } catch (RefundHoldException) {
            // 预期
        }
        $service->refresh();
        $this->assertSame($beforeProvision, $service->provision_data);
        $this->assertSame($beforeOrderStatus, (int) $order->fresh()->status);

        // 人工“一键上游开通”入口同样在出站前被 hold 拦截。
        $adminFixture = $this->financeEvidenceFixture(syncDeleted: false);
        $adminService = $adminFixture['service']->fresh();
        $adminService->forceFill(['status' => ServiceStatus::PENDING])->save();
        ServiceRefundHold::query()->create([
            'service_id' => (int) $adminService->id,
            'user_id' => (int) $adminFixture['user']->id,
            'order_id' => (int) $adminFixture['order']->id,
            'invoice_id' => (int) $adminFixture['invoice']->id,
            'reason' => 'manual_test_hold',
            'active_flag' => ServiceRefundHold::ACTIVE_FLAG,
        ]);
        try {
            $provisionService->adminInitiatedProvision($adminFixture['order']->fresh());
            $this->fail('人工开通入口必须被 hold 拦截');
        } catch (RefundHoldException) {
            // 预期
        }

        // 人工释放后同一服务可恢复流程（无 hold，不再抛 RefundHoldException）。
        app(ServiceRefundHoldService::class)->releaseActiveForInvoiceId((int) $invoice->id, 'manual_release');
        $this->assertSame(0, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        try {
            $provisionService->processPaidOrder($order->fresh());
        } catch (RefundHoldException) {
            $this->fail('释放 hold 后不应再抛 RefundHoldException');
        }
    }

    public function test_fulfillment_job_stops_gracefully_on_refund_hold(): void
    {
        $paymentService = Mockery::mock(PaymentService::class);
        $paymentService->shouldReceive('processPaidOrderFulfillmentById')
            ->once()
            ->with(12345)
            ->andThrow(new RefundHoldException);
        $paymentService->shouldNotReceive('markOrderFulfillmentRequiresRefund');

        (new ProcessPaidOrderFulfillmentJob(12345))->handle($paymentService);

        $this->assertTrue(true);
    }

    public function test_gateway_timeout_with_no_pending_service_creates_primary_hold_and_blocks_concurrently_created_service(): void
    {
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $seenPrimaryHoldBeforeGateway = false;
        $service = null;
        $gateway = $this->makeFakePaymentGateway([
            'enabled' => true,
            'refund' => function () use (&$seenPrimaryHoldBeforeGateway, &$service, $user, $product, $order, $invoice): array {
                $seenPrimaryHoldBeforeGateway = ServiceRefundHold::query()
                    ->where('service_id', 0)
                    ->where('invoice_id', (int) $invoice->id)
                    ->where('order_id', (int) $order->id)
                    ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
                    ->exists();

                // 模拟网关等待期间并发 ensureLocalService 创建出 PENDING 实例。
                $service = $this->makeService($user, $product, [
                    'order_id' => $order->id,
                    'invoice_id' => $invoice->id,
                    'status' => ServiceStatus::PENDING,
                ]);

                // 超时/连接失败：上游可能已退款，不能按明确拒绝释放 hold。
                throw new BusinessException('易支付网关暂时不可用，请稍后重试');
            },
        ]);

        try {
            $this->makePaymentService($gateway)->refundOrder(
                $order->fresh(),
                ['refund_method' => 'original'],
                $this->adminContext(),
                (int) $invoice->id,
            );
            $this->fail('网关超时应抛出异常');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('网关暂时不可用', $exception->getMessage());
        }

        $this->assertTrue($seenPrimaryHoldBeforeGateway, '无 PENDING 服务时也必须先创建 invoice/order 级主 hold');
        $this->assertNotNull($service);
        $this->assertSame(1, ServiceRefundHold::query()
            ->where('service_id', 0)
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        $this->assertSame(0, ServiceRefundHold::query()
            ->where('service_id', (int) $service->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count(), '并发新建的 service 尚无 service 行 hold，但仍应被主 hold 阻止');
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->fresh()->status);

        try {
            app(ProvisionService::class)->processPaidOrder($order->fresh());
            $this->fail('并发新建的 PENDING 服务仍应被 invoice/order 级主 hold 拦截');
        } catch (RefundHoldException) {
            // 预期
        }
        $this->assertSame(OrderStatus::PAID, (int) $order->fresh()->status);
        $this->assertArrayNotHasKey('provision_error', $service->fresh()->provision_data ?? []);

        // 人工核对确认后才允许释放，释放后可恢复开通流程。
        app(ServiceRefundHoldService::class)->releaseActiveForInvoiceId((int) $invoice->id, 'manual_after_timeout');
        $this->assertSame(0, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        try {
            app(ProvisionService::class)->processPaidOrder($order->fresh());
        } catch (RefundHoldException) {
            $this->fail('人工释放主 hold 后不应再被 hold 阻断');
        }
    }

    public function test_refund_holds_command_list_release_confirm_reason_audit_and_reuse(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $acquired = DB::transaction(fn (): array => app(ServiceRefundHoldService::class)->acquireForInvoice($invoice->fresh(), [
            'refund_hold_reason' => 'manual_command_test',
        ]));
        $this->assertCount(2, $acquired['created_ids']);

        // list 可查看 active hold。
        $exit = Artisan::call('refund:holds', [
            'action' => 'list',
            '--invoice' => (string) $invoice->id,
        ]);
        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString((string) $invoice->id, $output);
        $this->assertStringContainsString('manual_command_test', $output);

        // 无 --confirm 禁止释放。
        $exit = Artisan::call('refund:holds', [
            'action' => 'release',
            '--invoice' => (string) $invoice->id,
            '--reason' => '人工核对确认',
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--confirm', Artisan::output());
        $this->assertSame(2, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());

        // 无 --reason 禁止释放。
        $exit = Artisan::call('refund:holds', [
            'action' => 'release',
            '--invoice' => (string) $invoice->id,
            '--confirm' => true,
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--reason', Artisan::output());
        $this->assertSame(2, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());

        // 显式确认 + 原因才释放；保留历史行并写结构化审计日志。
        Log::spy();
        $exit = Artisan::call('refund:holds', [
            'action' => 'release',
            '--invoice' => (string) $invoice->id,
            '--reason' => '人工核对确认',
            '--confirm' => true,
        ]);
        $this->assertSame(0, $exit);
        $this->assertSame(0, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        $releasedRows = ServiceRefundHold::query()->whereIn('id', $acquired['created_ids'])->get();
        $this->assertCount(2, $releasedRows);
        foreach ($releasedRows as $row) {
            $this->assertNull($row->active_flag);
            $this->assertNotNull($row->released_at);
            $this->assertSame('人工核对确认', $row->release_reason);
        }
        Log::shouldHaveReceived('warning')
            ->with('[退款hold人工释放]', Mockery::on(static function (array $context) use ($invoice, $acquired): bool {
                return ($context['actor_channel'] ?? null) === 'artisan'
                    && ! empty($context['actor'])
                    && ! empty($context['trace_id'])
                    && (int) ($context['filters']['invoice'] ?? 0) === (int) $invoice->id
                    && array_values($context['hold_ids'] ?? []) === array_values($acquired['created_ids'])
                    && ($context['released_count'] ?? 0) === 2
                    && ($context['reason'] ?? null) === '人工核对确认';
            }))
            ->once();

        // 释放后可重新发起退款并创建新 hold。
        app(UserService::class)->refundInvoice($user->fresh(), (int) $invoice->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => '释放后重新退款',
        ], $this->adminContext());
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(2, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());

        // 已成功退款账单的 hold 不能被针对其他账单/服务的释放误放。
        [$otherUser, $otherProduct, $otherOrder, $otherInvoice] = $this->paidFixture();
        $otherService = $this->makeService($otherUser, $otherProduct, [
            'order_id' => $otherOrder->id,
            'invoice_id' => $otherInvoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        DB::transaction(fn (): array => app(ServiceRefundHoldService::class)->acquireForInvoice($otherInvoice->fresh()));
        $exit = Artisan::call('refund:holds', [
            'action' => 'release',
            '--service' => (string) $otherService->id,
            '--reason' => '按服务释放',
            '--confirm' => true,
        ]);
        $this->assertSame(0, $exit);
        $this->assertSame(0, ServiceRefundHold::query()
            ->where('invoice_id', (int) $otherInvoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
        $this->assertSame(2, ServiceRefundHold::query()
            ->where('invoice_id', (int) $invoice->id)
            ->where('active_flag', ServiceRefundHold::ACTIVE_FLAG)
            ->count());
    }

    public function test_retry_failed_provision_keeps_provision_error_retry_count_and_status_when_hold_blocks_inside_lock(): void
    {
        $fixture = $this->financeEvidenceFixture(syncDeleted: false);
        $product = $fixture['product']->fresh();
        $product->forceFill(['auto_setup' => 1])->save();
        $service = $fixture['service']->fresh();
        $provision = array_merge($service->provision_data ?? [], [
            'provision_error' => '上游开通失败旧记录',
            'retry_count' => 2,
        ]);
        $service->forceFill([
            'status' => ServiceStatus::PENDING,
            'provision_data' => $provision,
        ])->save();
        $order = $fixture['order']->fresh();
        $order->forceFill([
            'status' => OrderStatus::PROCESSING,
            'service_id' => (int) $service->id,
        ])->save();
        DB::transaction(fn (): array => app(ServiceRefundHoldService::class)->acquireForInvoice($fixture['invoice']->fresh(), [
            'refund_hold_reason' => 'refund_locked_before_retry',
        ]));

        try {
            app(ProvisionService::class)->retryFailedProvision($order->fresh());
            $this->fail('retryFailedProvision 应被 active hold 拦截');
        } catch (RefundHoldException) {
            // 预期
        }

        $service = $service->fresh();
        $this->assertSame('上游开通失败旧记录', $service->provision_data['provision_error'] ?? null);
        $this->assertSame(2, (int) ($service->provision_data['retry_count'] ?? 0));
        $this->assertSame(ServiceStatus::PENDING, (int) $service->status);
        $this->assertSame(OrderStatus::PROCESSING, (int) $order->fresh()->status);
    }

    public function test_terminal_order_and_non_paid_invoice_statuses_block_provision(): void
    {
        [$user, $product, $order, $invoice] = $this->paidFixture();
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::PENDING,
        ]);
        $order->forceFill(['status' => OrderStatus::CANCELLED])->save();
        try {
            app(ProvisionService::class)->processPaidOrder($order->fresh());
            $this->fail('已取消订单不得开通');
        } catch (RefundHoldException $exception) {
            $this->assertStringContainsString('已退款/取消', $exception->getMessage());
        }

        foreach ([InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE] as $status) {
            [$user, $product, $order, $invoice] = $this->paidFixture();
            $service = $this->makeService($user, $product, [
                'order_id' => $order->id,
                'invoice_id' => $invoice->id,
                'status' => ServiceStatus::PENDING,
            ]);
            $invoice->forceFill(['status' => $status])->save();
            try {
                app(ProvisionService::class)->processPaidOrder($order->fresh());
                $this->fail('非已付账单不得开通');
            } catch (RefundHoldException $exception) {
                $this->assertStringContainsString('未支付或已退款/取消', $exception->getMessage());
            }
            $this->assertArrayNotHasKey('provision_error', $service->fresh()->provision_data ?? []);
        }
    }

    /**
     * @return array{
     *     user: User, product: Product, order: Order, invoice: Invoice, payment: Payment,
     *     service: Service, supplier: Supplier, binding_id: int, host_id: int
     * }
     */
    private function financeEvidenceFixture(
        bool $syncDeleted = true,
        string $providerKey = ProviderKey::ZJMF_FINANCE_API,
    ): array {
        [$user, $product, $order, $invoice, $payment] = $this->paidFixture();
        $pluginId = (int) DB::table('integration_plugins')
            ->where('domain', 'upstream')
            ->where('plugin_key', $providerKey)
            ->value('id');
        if ($pluginId <= 0) {
            $slug = $providerKey === ProviderKey::MOFANG_CLOUD_API ? 'mofang_cloud' : 'zjmf_finance';
            $this->activateIntegrationPluginForTest('upstream', $slug);
            $pluginId = (int) DB::table('integration_plugins')
                ->where('domain', 'upstream')
                ->where('plugin_key', $providerKey)
                ->value('id');
        }
        $this->assertGreaterThan(0, $pluginId);

        $suffix = bin2hex(random_bytes(4));
        $supplier = Supplier::query()->create([
            'name' => 'Deletion Evidence Supplier '.$suffix,
            'code' => 'deletion-evidence-'.$suffix,
            'interface_type' => $providerKey,
            'api_url' => 'https://deletion-evidence-'.$suffix.'.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
            'status' => 1,
            'sort_order' => 1,
        ]);
        $now = now();
        $supplierBindingId = (int) DB::table('supplier_plugin_bindings')->insertGetId([
            'supplier_id' => (int) $supplier->id,
            'plugin_id' => $pluginId,
            'provider_key' => $providerKey,
            'environment' => 'production',
            'status' => 1,
            'priority' => 1,
            'base_url' => 'https://deletion-evidence-'.$suffix.'.example.test',
            'account_name' => 'demo',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('product_upstream_bindings')->insert([
            'product_id' => (int) $product->id,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => $providerKey,
            'upstream_product_id' => '7001',
            'auto_setup' => 0,
            'status' => 1,
            'last_synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $hostId = 800000 + (int) $invoice->id;
        $provisionData = [
            'provider_key' => $providerKey,
            'supplier_id' => (int) $supplier->id,
            'upstream_product_id' => 7001,
            'upstream_host_id' => $hostId,
            'upstream_status' => 'Active',
            'runtime_status' => '',
            'status_sync_error' => null,
            'provision_error' => null,
        ];
        $service = $this->makeService($user, $product, [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => $provisionData,
        ]);
        $bindingId = (int) app(ServiceUpstreamBindingWriter::class)
            ->syncServiceState($service, $product, $provisionData);
        $this->assertGreaterThan(0, $bindingId);

        if ($syncDeleted) {
            $this->syncFinanceHost($service, ['id' => $hostId, 'domainstatus' => 'Deleted']);
        }

        return [
            'user' => $user,
            'product' => $product,
            'order' => $order,
            'invoice' => $invoice,
            'payment' => $payment,
            'service' => $service->fresh(),
            'supplier' => $supplier,
            'binding_id' => $bindingId,
            'host_id' => $hostId,
        ];
    }

    private function syncFinanceHost(Service $service, array $host, array $runtime = []): void
    {
        app(ServiceDetailService::class)->syncServiceFromRemote($service->fresh(), $host, $runtime, []);
    }

    /**
     * @return array{0: User, 1: Product, 2: Order, 3: Invoice, 4: Payment}
     */
    private function paidFixture(): array
    {
        $user = $this->makeUser('guard');
        $product = $this->makeProduct();
        $order = $this->makeOrder($user, $product);
        $invoice = $this->makeInvoice($user, $order);
        $payment = $this->makePayment($user, $order, $invoice);

        return [$user, $product, $order, $invoice, $payment];
    }

    /**
     * @return array{0: User, 1: Product, 2: Order, 3: Invoice, 4: Service}
     */
    private function renewFixture(): array
    {
        $user = $this->makeUser('renew');
        $product = $this->makeProduct();
        $service = $this->makeService($user, $product, [
            'status' => ServiceStatus::ACTIVE,
        ]);
        $order = $this->makeOrder($user, $product, ['type' => InvoiceType::RENEW]);
        $invoice = $this->makeInvoice($user, $order, [
            'type' => InvoiceType::RENEW,
            'service_id' => $service->id,
            'config_snapshot' => ['renew_service_id' => $service->id],
        ]);
        $this->makePayment($user, $order, $invoice);

        return [$user, $product, $order, $invoice, $service];
    }

    private function makeUser(string $prefix): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create([
            'email' => $prefix.'-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => $prefix.' '.$suffix,
        ]);
    }

    private function makeProduct(): Product
    {
        $suffix = bin2hex(random_bytes(4));

        return Product::query()->create([
            'custom_display_name' => 'Refund Guard Product '.$suffix,
            'product_type' => 'vps',
            'service_type_code' => 'vps',
            'pricing' => ['monthly' => '50.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'sort_order' => 1,
            'auto_setup' => 0,
        ]);
    }

    private function makeOrder(User $user, Product $product, array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'order_no' => Order::generateOrderNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'amount' => '50.00',
            'discount' => '0.00',
            'paid_amount' => '50.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ], $overrides));
    }

    private function makeInvoice(User $user, Order $order, array $overrides = []): Invoice
    {
        return Invoice::query()->create(array_merge([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'type' => 'normal',
            'amount' => '50.00',
            'discount' => '0.00',
            'paid_amount' => '50.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now()->subHour(),
            'due_date' => now()->addDay(),
        ], $overrides));
    }

    private function makePayment(User $user, Order $order, Invoice $invoice, array $overrides = []): Payment
    {
        return Payment::query()->create(array_merge([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'trade_no' => 'TRADE-'.strtoupper(bin2hex(random_bytes(4))),
            'amount' => (string) $invoice->amount,
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => now()->subHour(),
        ], $overrides));
    }

    private function makeService(User $user, Product $product, array $overrides = []): Service
    {
        $suffix = bin2hex(random_bytes(4));

        return Service::query()->create(array_merge([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Refund Guard Service '.$suffix,
            'domain' => 'guard-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '50.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
        ], $overrides));
    }

    private function adminContext(): array
    {
        return [
            'operator_type' => 'admin',
            'operator_id' => 1,
            'operator_name' => 'guard-admin',
            'trace_id' => 'guard-test-'.bin2hex(random_bytes(3)),
            'ip_address' => '127.0.0.1',
        ];
    }

    private function makePaymentService(?TestPaymentGateway $gateway = null): PaymentService
    {
        return new PaymentService(
            $this->createMock(ProvisionService::class),
            $this->makePaymentGatewayManagerForTest($gateway),
            $this->createMock(ServiceRenewService::class),
            $this->createMock(ReferralService::class),
            $this->createMock(PaidOrderBusinessFlowDispatcher::class),
            $this->createMock(AdminOrderNotificationService::class),
            $this->createMock(CouponService::class),
            new InvoiceService,
        );
    }
}
