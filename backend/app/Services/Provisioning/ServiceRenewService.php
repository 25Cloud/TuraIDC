<?php

namespace App\Services\Provisioning;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceSuspensionService;
use App\Services\Finance\AgentDiscountService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\Integrations\Support\ProviderErrorMapper;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesContextualRenewalRecovery;
use App\Services\Upstream\Contracts\ProvidesDirectInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesRenewableCycleFiltering;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\Contracts\ProvidesRenewalQuote;
use App\Services\Upstream\Contracts\ProvidesRenewalRecovery;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use App\Support\ManualServiceStatusOverride;
use App\Support\Money;
use App\Support\OrderInvoiceNoGenerator;
use App\Support\SensitiveDataSanitizer;
use App\Support\UpstreamInstanceId;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ServiceRenewService
{
    private const EXPIRED_SUSPENDED_AT_KEY = 'expired_suspended_at';

    private const UPSTREAM_RENEW_UNAVAILABLE = '上游续费暂不可用，请联系管理员';

    private const RENEW_FULFILLMENT_STATUS_KEY = 'renew_fulfillment_status';

    private const RENEW_FULFILLMENT_PENDING = 'pending';

    private const RENEW_FULFILLMENT_PROCESSING = 'processing';

    private const RENEW_FULFILLMENT_SUCCEEDED = 'succeeded';

    private const RENEW_FULFILLMENT_FAILED = 'failed';

    private const RENEW_ATTEMPT_ACTION = 'renew';

    /** 续费完成时允许覆盖到锁内最新 provision_data 的字段白名单。 */
    private const RENEW_PROVISION_DATA_KEYS = [
        'last_renewed_at',
        'last_renew_billing_cycle',
        'last_renew_invoice_id',
        'last_renew_invoice_no',
        'last_renew_order_id',
        'last_renew_order_no',
        'last_renew_source',
        'renew_error',
        self::RENEW_FULFILLMENT_STATUS_KEY,
        'renew_invoice_id',
        'renew_invoice_no',
        'upstream_invoice_id',
        'upstream_status',
    ];

    private ?ServiceUpstreamBindingWriter $serviceBindingWriter = null;

    public function __construct(
        private InvoiceService $invoiceService,
        private ProviderResolver $providerResolver,
        private CouponService $couponService,
        private OperationLogService $operationLogService,
        private SettingService $settingService,
        private NotificationService $notificationService,
        private ?PluginBindingResolver $bindingResolver = null,
        private ?AgentDiscountService $agentDiscountService = null,
        private ?ServiceSuspensionService $suspensionService = null,
    ) {}

    public function previewForUser(User $user, int $serviceId, ?string $selectedBillingCycle = null, int $userCouponId = 0): array
    {
        $service = $this->findUserService($user, $serviceId);
        $service = $this->healServiceProductMapping($service);
        $renewConfig = $this->buildRenewConfig($user, $service);
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        $productPricing = Service::extractSupportedRenewPricing(
            is_array($effectiveProduct?->pricing ?? null) ? $effectiveProduct->pricing : []
        );
        $currentCycle = collect($renewConfig['cycles'])->firstWhere('billing_cycle', (string) $service->billing_cycle)
            ?? collect($renewConfig['cycles'])->first();
        $previewAmount = (float) ($currentCycle['amount'] ?? 0);
        $resolvedBillingCycle = trim((string) ($selectedBillingCycle ?: $renewConfig['default_cycle'] ?: $service->billing_cycle));
        $selectedCycleConfig = collect($renewConfig['cycles'])->firstWhere('billing_cycle', $resolvedBillingCycle);
        $selectedAmount = round((float) ($selectedCycleConfig['amount'] ?? $previewAmount), 2);
        $availableCoupons = $effectiveProduct instanceof Product
            ? $this->couponService->availableCouponsForCheckout((int) $user->id, $effectiveProduct, $resolvedBillingCycle, $selectedAmount, 'renew')
            : [];
        $selectedCoupon = null;
        if ($effectiveProduct instanceof Product && $userCouponId > 0) {
            try {
                $selectedCoupon = $this->couponService->previewOwnedCoupon(
                    $userCouponId,
                    (int) $user->id,
                    $effectiveProduct,
                    $resolvedBillingCycle,
                    $selectedAmount,
                    'renew'
                );
            } catch (\Throwable) {
                $selectedCoupon = null;
            }
        }

        $cycles = collect($renewConfig['cycles'])
            ->map(function (array $cycle) use ($effectiveProduct, $user, $userCouponId) {
                $amount = round((float) ($cycle['amount'] ?? 0), 2);
                $originalAmount = (string) ($cycle['original_amount'] ?? number_format($amount, 2, '.', ''));
                $discountAmount = '0.00';
                $finalAmount = number_format($amount, 2, '.', '');

                if ($effectiveProduct instanceof Product && $userCouponId > 0) {
                    try {
                        $couponPayload = $this->couponService->previewOwnedCoupon(
                            $userCouponId,
                            (int) $user->id,
                            $effectiveProduct,
                            (string) ($cycle['billing_cycle'] ?? ''),
                            $amount,
                            'renew'
                        );

                        if (is_array($couponPayload)) {
                            $discountAmount = (string) ($couponPayload['discount_amount'] ?? '0.00');
                            $finalAmount = (string) ($couponPayload['final_amount'] ?? $originalAmount);
                        }
                    } catch (\Throwable) {
                        // 单个周期不满足优惠条件时保留原价展示
                    }
                }

                return [
                    ...$cycle,
                    'original_amount' => $originalAmount,
                    'discount_amount' => $discountAmount,
                    'amount' => $finalAmount,
                ];
            })
            ->values()
            ->all();

        return [
            'service_id' => (int) $service->id,
            'service_name' => (string) $service->name,
            'billing_cycle' => (string) $service->billing_cycle,
            'billing_cycle_label' => $this->resolveBillingCycleLabel((string) $service->billing_cycle),
            'expires_at' => $service->expires_at?->format('Y-m-d H:i:s'),
            'renew_price' => number_format($previewAmount, 2, '.', ''),
            'auto_renew' => (int) $service->auto_renew,
            'supports_upstream' => $renewConfig['supports_upstream'],
            'upstream_host_id' => $renewConfig['host_id'],
            'cycles' => $cycles,
            'default_cycle' => $resolvedBillingCycle,
            'available_coupons' => $availableCoupons,
            'selected_user_coupon_id' => (int) ($selectedCoupon['user_coupon_id'] ?? 0),
            'selected_coupon' => $selectedCoupon,
            'has_locked_pricing' => $service->usesCustomRenewPricing($productPricing),
            'has_custom_renew_pricing' => $service->usesCustomRenewPricing($productPricing),
        ];
    }

    /**
     * @param  bool  $rejectBlockingPaidInvoice  手动续费路径为 true：命中「已支付但履约未完成」账单时拒绝复用并抛异常，
     *                                           避免把用户送去已支付账单的支付页得到「无需支付」死胡同；自动路径保持复用防双扣。
     */
    public function createRenewInvoiceForUser(User $user, int $serviceId, string $billingCycle, int $userCouponId = 0, array $context = [], bool $rejectBlockingPaidInvoice = false): Invoice
    {
        $service = $this->findUserService($user, $serviceId);
        $service = $this->healServiceProductMapping($service);

        // 已取消的服务不可续费：避免创建并支付续费账单后状态仍保持取消（收了钱不交付）。
        throw_if((int) $service->status === ServiceStatus::CANCELLED, new BusinessException('服务已取消，无法续费'));

        $renewConfig = $this->buildRenewConfig($user, $service);
        $cycle = trim($billingCycle);
        $cycleOption = collect($renewConfig['cycles'])->firstWhere('billing_cycle', $cycle);
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;

        throw_if($renewConfig['upstream_blocked'] ?? false, new BusinessException(self::UPSTREAM_RENEW_UNAVAILABLE));
        throw_if(! is_array($cycleOption), new BusinessException('当前服务不支持所选续费周期'));
        throw_if(! $effectiveProduct instanceof Product, new BusinessException('服务关联商品不存在，无法创建续费账单'));

        $amount = round((float) ($cycleOption['amount'] ?? 0), 2);
        throw_if($amount <= 0, new BusinessException('当前续费周期金额无效'));

        $blockingPaidInvoice = $this->findBlockingPaidRenewInvoice($user, $service, $cycle);
        if ($blockingPaidInvoice instanceof Invoice) {
            if ($rejectBlockingPaidInvoice) {
                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.invoice.create', [
                    'category' => 'renew',
                    'summary' => '拒绝重复创建续费账单（已支付处理中）',
                    'billing_cycle' => $cycle,
                    'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                    'amount' => number_format((float) $blockingPaidInvoice->amount, 2, '.', ''),
                    'invoice_id' => (int) $blockingPaidInvoice->id,
                    'invoice_no' => (string) $blockingPaidInvoice->invoice_no,
                    'reused_invoice' => false,
                    'paid_unfulfilled' => true,
                    'blocked_paid_invoice' => true,
                ], $context);

                throw new BusinessException('该周期已有一笔正在处理的续费（已支付），请勿重复支付，稍后可在服务控制台查看处理结果');
            }

            $blockingPaidInvoice->loadMissing(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service']);
            $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.invoice.create', [
                'category' => 'renew',
                'summary' => '获取已支付待处理续费账单',
                'billing_cycle' => $cycle,
                'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                'amount' => number_format((float) $blockingPaidInvoice->amount, 2, '.', ''),
                'invoice_id' => (int) $blockingPaidInvoice->id,
                'invoice_no' => (string) $blockingPaidInvoice->invoice_no,
                'reused_invoice' => true,
                'paid_unfulfilled' => true,
            ], $context);

            return $blockingPaidInvoice;
        }

        // 同一续费窗口内已履约（含自动续费先扣款）时拦截再建单，避免同周期双扣。
        $this->assertNoFulfilledRenewForCycle($service, $cycle);

        $existingInvoice = Invoice::query()
            ->where('user_id', $user->id)
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('billing_cycle', $cycle)
            ->where('status', InvoiceStatus::UNPAID)
            ->latest('id')
            ->first();

        if ($existingInvoice instanceof Invoice) {
            $existingAmount = round((float) $existingInvoice->amount + (float) ($existingInvoice->discount ?? 0), 2);
            $existingDiscount = round((float) ($existingInvoice->discount ?? 0), 2);
            $expectedCouponPayload = $this->couponService->previewOwnedCoupon(
                $userCouponId > 0 ? $userCouponId : null,
                (int) $user->id,
                $effectiveProduct,
                $cycle,
                $amount,
                OrderType::RENEW
            );
            $expectedDiscount = round((float) ($expectedCouponPayload['discount_amount'] ?? 0), 2);

            if ($existingAmount === $amount && $existingDiscount === $expectedDiscount && (int) $existingInvoice->product_id === (int) $effectiveProduct->id) {
                $existingInvoice->loadMissing(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service']);
                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.invoice.create', [
                    'category' => 'renew',
                    'summary' => '获取待支付续费账单',
                    'billing_cycle' => $cycle,
                    'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                    'amount' => number_format(max($amount - $expectedDiscount, 0), 2, '.', ''),
                    'invoice_id' => (int) $existingInvoice->id,
                    'invoice_no' => (string) $existingInvoice->invoice_no,
                    'reused_invoice' => true,
                ], $context);

                return $existingInvoice;
            }

            // 参数不一致的未付账单：交给下方建单事务在服务行锁内统一取消再重建，
            // 避免「事务外 cancel」与「建单」之间存在并发竞态窗口。
        }

        $sourceProvisionData = $this->serviceProvisionData($service);

        $invoice = DB::transaction(function () use ($user, $service, $cycle, $amount, $renewConfig, $cycleOption, $effectiveProduct, $userCouponId, $context, $sourceProvisionData) {
            // 锁服务行串行化并发续费建单：把「复用检查」与「建单」收敛到同一事务/锁内，
            // 杜绝检查-新建窗口内的 TOCTOU 双账单（手动续费/支付回调/履约重试路径无缓存锁保护）。
            Service::query()->lockForUpdate()->findOrFail($service->id);

            // 锁内重查可复用未付账单：并发请求在服务行锁释放后能看到前一请求已创建的账单并复用。
            $concurrentInvoice = Invoice::query()
                ->where('user_id', $user->id)
                ->where('service_id', $service->id)
                ->where('type', OrderType::RENEW)
                ->where('billing_cycle', $cycle)
                ->where('status', InvoiceStatus::UNPAID)
                ->latest('id')
                ->first();

            if ($concurrentInvoice instanceof Invoice) {
                $existingAmount = round((float) $concurrentInvoice->amount + (float) ($concurrentInvoice->discount ?? 0), 2);
                $existingDiscount = round((float) ($concurrentInvoice->discount ?? 0), 2);
                $expectedDiscount = round((float) ($this->couponService->previewOwnedCoupon(
                    $userCouponId > 0 ? $userCouponId : null,
                    (int) $user->id,
                    $effectiveProduct,
                    $cycle,
                    $amount,
                    OrderType::RENEW
                )['discount_amount'] ?? 0), 2);

                if ($existingAmount === $amount && $existingDiscount === $expectedDiscount && (int) $concurrentInvoice->product_id === (int) $effectiveProduct->id) {
                    return $concurrentInvoice->load(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service']);
                }

                // 同周期未付账单参数不一致：在服务行锁内取消后重建，避免残留同周期未付账单。
                app(CheckoutService::class)->cancel($concurrentInvoice, array_merge($context, [
                    'actor_type' => 'system',
                    'actor_user_id' => (int) $user->id,
                    'actor_name' => (string) ($user->display_name ?? $user->nickname ?? $user->email ?? ''),
                    'reason' => 'renew_invoice_replaced',
                ]));
            }

            $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($effectiveProduct);
            $productSpecDisplay = (string) ($displayPayload['product_spec_display'] ?? '');
            $couponPayload = $this->couponService->reserveOwnedCouponForInvoice(
                $userCouponId > 0 ? $userCouponId : null,
                (int) $user->id,
                $effectiveProduct,
                $cycle,
                $amount,
                'renew'
            );
            $discountAmount = round((float) ($couponPayload['discount_amount'] ?? 0), 2);
            $payableAmount = round(max($amount - $discountAmount, 0), 2);

            $invoice = Invoice::create([
                'invoice_no' => Invoice::generateInvoiceNo(),
                'user_id' => $user->id,
                'product_id' => $effectiveProduct->id,
                'product_spec_snapshot' => $productSpecDisplay,
                'product_type_snapshot' => (string) $effectiveProduct->product_type,
                'service_id' => $service->id,
                'type' => OrderType::RENEW,
                'amount' => $payableAmount,
                'discount' => $discountAmount,
                'paid_amount' => 0,
                'coupon_id' => $couponPayload['coupon_id'] ?? null,
                'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                'coupon_code' => $couponPayload['code'] ?? null,
                'billing_cycle' => $cycle,
                'config_snapshot' => array_filter([
                    'renew_service_id' => (int) $service->id,
                    'renew_service_name' => (string) $service->name,
                    'source_type' => (string) (($sourceProvisionData['source_type'] ?? '') ?: 'manual'),
                    'created_by' => (string) ($context['source'] ?? $context['operator'] ?? ''),
                    'auto_renew' => ! empty($context['auto_renew']) ? 1 : null,
                    'auto_renew_trace_id' => ! empty($context['auto_renew']) ? (string) ($context['trace_id'] ?? '') : null,
                    'upstream_host_id' => $renewConfig['host_id'],
                    'supports_upstream' => $renewConfig['supports_upstream'],
                    'local_renew_amount' => number_format($amount, 2, '.', ''),
                    'original_renew_amount' => (string) ($cycleOption['original_amount'] ?? number_format($amount, 2, '.', '')),
                    'agent_group_id' => $cycleOption['agent_group_id'] ?? null,
                    'agent_group_name' => $cycleOption['agent_group_name'] ?? null,
                    'customer_group_id' => $cycleOption['customer_group_id'] ?? null,
                    'customer_group_name' => $cycleOption['customer_group_name'] ?? null,
                    'discount_kind' => $cycleOption['discount_kind'] ?? null,
                    'product_discount_group_id' => $cycleOption['product_discount_group_id'] ?? null,
                    'agent_discount_rate' => $cycleOption['agent_discount_rate'] ?? 100,
                    'agent_discount_amount' => (string) ($cycleOption['agent_discount_amount'] ?? '0.00'),
                    'cost_rate' => $cycleOption['cost_rate'] ?? 0,
                    'cost_amount' => (string) ($cycleOption['cost_amount'] ?? '0.00'),
                    'upstream_amount' => (string) ($cycleOption['upstream_amount'] ?? ''),
                    'discount_amount' => number_format($discountAmount, 2, '.', ''),
                ], fn ($value) => ! in_array($value, ['', null], true)),
                'coupon_snapshot' => $couponPayload,
                'status' => InvoiceStatus::UNPAID,
                'due_date' => now()->addDays(7),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ]);

            $this->invoiceService->syncProjection($invoice);

            // 创建 shadow Order：续费需要同时产生订单，包含机器配置信息
            $orderNo = OrderInvoiceNoGenerator::deriveOrderNoFromInvoiceNo((string) $invoice->invoice_no)
                ?? Order::generateOrderNo();

            $order = Order::query()->create([
                'order_no' => $orderNo,
                'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
                'user_id' => $user->id,
                'product_id' => $effectiveProduct->id,
                'product_spec_snapshot' => $productSpecDisplay,
                'product_type_snapshot' => (string) $effectiveProduct->product_type,
                'service_id' => $service->id,
                'type' => OrderType::RENEW,
                'coupon_id' => $couponPayload['coupon_id'] ?? null,
                'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                'coupon_code' => $couponPayload['code'] ?? null,
                'amount' => $payableAmount,
                'discount' => $discountAmount,
                'paid_amount' => 0,
                'billing_cycle' => $cycle,
                'quantity' => 1,
                'config_snapshot' => $invoice->config_snapshot,
                'config_pricing_snapshot' => $invoice->config_pricing_snapshot,
                'coupon_snapshot' => $couponPayload,
                'status' => OrderStatus::PENDING,
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ]);

            // 双向绑定
            $invoice->forceFill(['order_id' => $order->id])->save();

            return $invoice->load(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service']);
        });
        $discountAmount = round((float) ($invoice->discount ?? 0), 2);
        $payableAmount = round((float) $invoice->amount, 2);

        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.invoice.create', [
            'category' => 'renew',
            'summary' => '创建续费账单',
            'billing_cycle' => $cycle,
            'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
            'amount' => number_format($payableAmount, 2, '.', ''),
            'discount' => number_format($discountAmount, 2, '.', ''),
            'invoice_id' => (int) $invoice->id,
            'invoice_no' => (string) $invoice->invoice_no,
            'reused_invoice' => false,
        ], $context);

        return $invoice;
    }

    public function createRenewOrderForUser(
        User $user,
        int $serviceId,
        string $billingCycle,
        int $userCouponId = 0,
        array $context = [],
        bool $requireBalanceForNewOrder = false,
    ): Order {
        $service = $this->findUserService($user, $serviceId);
        $service = $this->healServiceProductMapping($service);

        // 已取消的服务不可续费（与 createRenewInvoiceForUser 同一守卫）：避免收了钱不交付。
        throw_if((int) $service->status === ServiceStatus::CANCELLED, new BusinessException('服务已取消，无法续费'));

        $renewConfig = $this->buildRenewConfig($user, $service);
        $cycle = trim($billingCycle);
        $cycleOption = collect($renewConfig['cycles'])->firstWhere('billing_cycle', $cycle);
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;

        throw_if($renewConfig['upstream_blocked'] ?? false, new BusinessException(self::UPSTREAM_RENEW_UNAVAILABLE));
        throw_if(! is_array($cycleOption), new BusinessException('当前服务不支持所选续费周期'));
        throw_if(! $effectiveProduct instanceof Product, new BusinessException('服务关联商品不存在，无法创建续费订单'));

        $amount = round((float) ($cycleOption['amount'] ?? 0), 2);
        throw_if($amount <= 0, new BusinessException('当前续费周期金额无效'));

        // 复用已支付未履约续费账单：用户已付过钱，直接返回既有订单，防止自动续费重复建单扣款
        $blockingPaidInvoice = $this->findBlockingPaidRenewInvoice($user, $service, $cycle);
        if ($blockingPaidInvoice instanceof Invoice && $blockingPaidInvoice->order instanceof Order) {
            $reusedOrder = $blockingPaidInvoice->order->loadMissing([
                'invoice.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
                'invoice.service',
            ]);

            $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.order.create', [
                'category' => 'renew',
                'summary' => '获取已支付待处理续费订单',
                'billing_cycle' => $cycle,
                'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                'amount' => number_format((float) $blockingPaidInvoice->amount, 2, '.', ''),
                'order_id' => (int) $reusedOrder->id,
                'order_no' => (string) $reusedOrder->order_no,
                'invoice_id' => (int) $blockingPaidInvoice->id,
                'invoice_no' => (string) $blockingPaidInvoice->invoice_no,
                'reused_order' => true,
                'paid_unfulfilled' => true,
            ], $context);

            return $reusedOrder;
        }

        // 同一续费窗口内已履约（含自动续费先扣款）时拦截再建单，避免同周期双扣。
        $this->assertNoFulfilledRenewForCycle($service, $cycle);

        // 复用未付续费订单：金额与商品一致时直接支付既有订单，避免每次调度堆叠未付账单
        $existingOrder = Order::query()
            ->where('user_id', $user->id)
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('billing_cycle', $cycle)
            ->whereHas('invoice', fn ($query) => $query->where('status', InvoiceStatus::UNPAID))
            ->latest('id')
            ->first();

        if ($existingOrder instanceof Order) {
            $existingAmount = round((float) $existingOrder->amount + (float) ($existingOrder->discount ?? 0), 2);

            if ($existingAmount === $amount && (int) $existingOrder->product_id === (int) $effectiveProduct->id) {
                $reusedOrder = $existingOrder->loadMissing([
                    'invoice.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
                    'invoice.service',
                ]);
                $reusedInvoice = $reusedOrder->invoice;

                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.order.create', [
                    'category' => 'renew',
                    'summary' => '获取待支付续费订单',
                    'billing_cycle' => $cycle,
                    'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                    'amount' => number_format($amount, 2, '.', ''),
                    'order_id' => (int) $reusedOrder->id,
                    'order_no' => (string) $reusedOrder->order_no,
                    'invoice_id' => (int) ($reusedInvoice?->id ?? 0),
                    'invoice_no' => (string) ($reusedInvoice?->invoice_no ?? ''),
                    'reused_order' => true,
                ], $context);

                return $reusedOrder;
            }

            // 参数不一致的未付订单：交给下方建单事务在服务行锁内统一取消再重建，
            // 避免「事务外 cancel」与「建单」之间存在并发竞态窗口。
        }

        $sourceProvisionData = $this->serviceProvisionData($service);

        $order = DB::transaction(function () use ($user, $service, $cycle, $amount, $renewConfig, $cycleOption, $effectiveProduct, $userCouponId, $context, $sourceProvisionData, $requireBalanceForNewOrder) {
            // 锁服务行串行化并发续费建单：把「复用检查」与「建单」收敛到同一事务/锁内，
            // 杜绝检查-新建窗口内的 TOCTOU 双订单（手动续费/支付回调/履约重试路径无缓存锁保护）。
            Service::query()->lockForUpdate()->findOrFail($service->id);

            // 锁内重查可复用未付订单：并发请求在服务行锁释放后能看到前一请求已创建的订单并复用。
            $concurrentOrder = Order::query()
                ->where('user_id', $user->id)
                ->where('service_id', $service->id)
                ->where('type', OrderType::RENEW)
                ->where('billing_cycle', $cycle)
                ->whereHas('invoice', fn ($query) => $query->where('status', InvoiceStatus::UNPAID))
                ->latest('id')
                ->first();

            if ($concurrentOrder instanceof Order) {
                $existingAmount = round((float) $concurrentOrder->amount + (float) ($concurrentOrder->discount ?? 0), 2);
                if ($existingAmount === $amount && (int) $concurrentOrder->product_id === (int) $effectiveProduct->id) {
                    return $concurrentOrder->loadMissing([
                        'invoice.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
                        'invoice.service',
                    ]);
                }
            }

            // 全额余额检查只用于新建自动续费单；已有账单按扣款事务读到的剩余应付额结算。
            throw_if($requireBalanceForNewOrder && (float) $user->balance < $amount, new InsufficientBalanceException);

            // 同周期未付订单参数不一致：在服务行锁内取消其账单后重建，避免残留同周期未付订单。
            if ($concurrentOrder?->invoice instanceof Invoice) {
                app(CheckoutService::class)->cancel($concurrentOrder->invoice, array_merge($context, [
                    'actor_type' => 'system',
                    'actor_user_id' => (int) $user->id,
                    'actor_name' => (string) ($user->display_name ?? $user->nickname ?? $user->email ?? ''),
                    'reason' => 'renew_order_replaced',
                ]));
            }

            $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($effectiveProduct);
            $productSpecDisplay = (string) ($displayPayload['product_spec_display'] ?? '');
            $couponPayload = $this->couponService->reserveOwnedCouponForOrder(
                $userCouponId > 0 ? $userCouponId : null,
                (int) $user->id,
                $effectiveProduct,
                $cycle,
                $amount,
                OrderType::RENEW
            );
            $discountAmount = round((float) ($couponPayload['discount_amount'] ?? 0), 2);
            // 订单金额存「券后应付额」，与新购（CheckoutService）及另一条续费入口保持同一口径。
            // 支付回调的 assertBusinessPaymentComposition 直接比对 order.amount 与 invoice.amount，
            // 这里若存毛额，带券续费在回调时必然抛「订单与账单金额不一致」并整笔回滚。
            $payableAmount = round(max($amount - $discountAmount, 0), 2);

            $order = Order::query()->create([
                'order_no' => Order::generateOrderNo(),
                'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
                'user_id' => (int) $user->id,
                'product_id' => (int) $effectiveProduct->id,
                'product_spec_snapshot' => $productSpecDisplay,
                'product_type_snapshot' => (string) $effectiveProduct->product_type,
                'service_id' => (int) $service->id,
                'type' => OrderType::RENEW,
                'coupon_id' => $couponPayload['coupon_id'] ?? null,
                'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                'coupon_code' => $couponPayload['code'] ?? null,
                'amount' => $payableAmount,
                'discount' => $discountAmount,
                'paid_amount' => 0,
                'billing_cycle' => $cycle,
                'quantity' => 1,
                'config_snapshot' => array_filter([
                    'renew_service_id' => (int) $service->id,
                    'renew_service_name' => (string) $service->name,
                    'source_type' => (string) (($sourceProvisionData['source_type'] ?? '') ?: 'manual'),
                    'created_by' => (string) ($context['source'] ?? $context['operator'] ?? ''),
                    'auto_renew' => ! empty($context['auto_renew']) ? 1 : null,
                    'auto_renew_trace_id' => ! empty($context['auto_renew']) ? (string) ($context['trace_id'] ?? '') : null,
                    'upstream_host_id' => $renewConfig['host_id'],
                    'supports_upstream' => $renewConfig['supports_upstream'],
                    'local_renew_amount' => number_format($amount, 2, '.', ''),
                    'original_renew_amount' => (string) ($cycleOption['original_amount'] ?? number_format($amount, 2, '.', '')),
                    'agent_group_id' => $cycleOption['agent_group_id'] ?? null,
                    'agent_group_name' => $cycleOption['agent_group_name'] ?? null,
                    'customer_group_id' => $cycleOption['customer_group_id'] ?? null,
                    'customer_group_name' => $cycleOption['customer_group_name'] ?? null,
                    'discount_kind' => $cycleOption['discount_kind'] ?? null,
                    'product_discount_group_id' => $cycleOption['product_discount_group_id'] ?? null,
                    'agent_discount_rate' => $cycleOption['agent_discount_rate'] ?? 100,
                    'agent_discount_amount' => (string) ($cycleOption['agent_discount_amount'] ?? '0.00'),
                    'cost_rate' => $cycleOption['cost_rate'] ?? 0,
                    'cost_amount' => (string) ($cycleOption['cost_amount'] ?? '0.00'),
                    'upstream_amount' => (string) ($cycleOption['upstream_amount'] ?? ''),
                    'discount_amount' => number_format($discountAmount, 2, '.', ''),
                ], fn ($value) => ! in_array($value, ['', null], true)),
                'coupon_snapshot' => $couponPayload,
                'status' => OrderStatus::PENDING,
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ]);

            // order.amount 已是券后应付额，显式传入避免 createFromOrder 再减一次券。
            $invoice = $this->invoiceService->createFromOrder($order, $payableAmount);
            throw_if(
                ! empty($context['auto_renew']) && round((float) ($invoice->amount ?? 0), 2) <= 0,
                new BusinessException('自动续费金额异常，已拦截本次续费')
            );

            return $order->setRelation('invoice', $invoice)->load([
                'invoice.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
                'invoice.service',
            ]);
        });

        $invoice = $order->invoice;
        $discountAmount = round((float) ($invoice?->discount ?? $order->discount ?? 0), 2);
        // 订单金额即应付价，兜底直取；不再按旧「目录价 − 折扣」语义二次扣减折扣
        $payableAmount = round((float) ($invoice?->amount ?? $order->amount), 2);

        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.order.create', [
            'category' => 'renew',
            'summary' => '创建续费订单',
            'billing_cycle' => $cycle,
            'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
            'amount' => number_format($payableAmount, 2, '.', ''),
            'discount' => number_format($discountAmount, 2, '.', ''),
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'invoice_id' => (int) ($invoice instanceof Invoice ? $invoice->id : 0),
            'invoice_no' => (string) ($invoice instanceof Invoice ? $invoice->invoice_no : ''),
            'reused_order' => false,
        ], $context);

        return $order;
    }

    /**
     * 查询已支付但尚未履约完成的续费订单，供自动续费在扣款前复用，避免重复建单重复扣款。
     */
    public function findPaidUnfulfilledRenewOrder(User $user, Service $service, string $billingCycle): ?Order
    {
        $blockingPaidInvoice = $this->findBlockingPaidRenewInvoice($user, $service, trim($billingCycle));

        if ($blockingPaidInvoice instanceof Invoice && $blockingPaidInvoice->order instanceof Order) {
            return $blockingPaidInvoice->order->loadMissing(['invoice', 'invoice.service']);
        }

        return null;
    }

    public function updateAutoRenewForUser(User $user, int $serviceId, int $autoRenew, array $context = []): array
    {
        $service = $this->findUserService($user, $serviceId);
        $service = $this->healServiceProductMapping($service);
        $effectiveProduct = $this->resolveEffectiveProduct($service);
        $enabled = $autoRenew === 1 ? 1 : 0;

        $provisionData = $this->serviceProvisionData($service);
        $provisionData['initiative_renew'] = $enabled;

        $service->forceFill([
            'auto_renew' => $enabled,
            'provision_data' => $provisionData,
        ])->save();
        $this->serviceBindingWriter()->syncServiceState($service, $effectiveProduct, $provisionData);

        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.auto_update', [
            'category' => 'renew',
            'summary' => $enabled === 1 ? '开启自动续费' : '关闭自动续费',
            'auto_renew' => $enabled,
            'auto_renew_label' => $enabled === 1 ? '已开启' : '已关闭',
            'host_id' => $this->resolveUpstreamHostId($service),
        ], $context);

        return [
            'service_id' => (int) $service->id,
            'auto_renew' => $enabled,
        ];
    }

    public function processPaidRenewOrder(Order $order): ?Service
    {
        $order->loadMissing(['invoice', 'service.product.supplier', 'product.supplier']);

        if ($order->invoice instanceof Invoice) {
            return $this->processPaidRenewInvoice($order->invoice);
        }

        return null;
    }

    /**
     * 基于账单处理已支付续费（无订单场景的过渡桥接）
     */
    public function processPaidRenewInvoice(Invoice $invoice): ?Service
    {
        try {
            return Cache::lock("lock:renew:invoice:{$invoice->id}", 300)
                ->block(3, fn () => $this->processPaidRenewInvoiceLocked($invoice));
        } catch (LockTimeoutException) {
            Log::info('[服务续费·账单] 同一账单正在处理，跳过本次重复履约', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
            ]);

            return $invoice->fresh(['service.product.supplier'])?->service;
        }
    }

    private function processPaidRenewInvoiceLocked(Invoice $invoice): ?Service
    {
        $invoice = $invoice->fresh();
        if (! $invoice instanceof Invoice || (int) $invoice->status !== InvoiceStatus::PAID) {
            return null;
        }

        $invoice->loadMissing(['service.product.supplier', 'order.service.product.supplier', 'order.product.supplier']);

        $serviceId = (int) ($invoice->service_id ?? 0);
        if ($serviceId <= 0 && $invoice->order?->service) {
            $serviceId = (int) $invoice->order->service->id;
        }

        if ($serviceId <= 0) {
            Log::warning('[服务续费] 账单无关联服务，无法续费', ['invoice_id' => $invoice->id]);

            return null;
        }

        $service = Service::with(['product.supplier'])->find($serviceId);
        if (! $service instanceof Service) {
            return null;
        }

        if ($this->isRenewInvoiceFulfilled($invoice, $service)) {
            return $service->fresh(['product.supplier']) ?? $service;
        }

        if ($this->hasDirectRenewCheckpoint($invoice) && $this->resolveDirectRenewalTarget($service) === null) {
            $message = '上游续费结果待核实：实例绑定或直扣续费能力异常，已停止本地续费';
            $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_FAILED, [
                'renew_error' => $message,
            ]);
            Log::warning('[服务续费·账单] 直扣续费检查点存在但无法继续核实，禁止本地履约', [
                'invoice_id' => (int) $invoice->id,
                'service_id' => (int) $service->id,
                'message' => $message,
            ]);

            return $service->fresh(['product.supplier']) ?? $service;
        }

        $directRenewal = $this->providerResolver->resolveForService($service)->supports(ProvidesDirectInvoiceRenewal::class);
        $newerPaidInvoice = $directRenewal ? null : $this->findNewerPaidRenewInvoice($invoice, $service);
        if ($newerPaidInvoice instanceof Invoice) {
            Log::warning('[服务续费·账单] 已有较新的已支付续费账单，跳过旧账单处理', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'service_id' => (int) $service->id,
                'superseded_by_invoice_id' => (int) $newerPaidInvoice->id,
                'superseded_by_invoice_no' => (string) ($newerPaidInvoice->invoice_no ?? ''),
            ]);

            // 旧账单钱已收但不会履约，自动退余额（仅 PAID 状态执行一次，REFUNDED 幂等跳过）
            if ((int) $invoice->status === InvoiceStatus::PAID) {
                $this->autoRefundSupersededRenewInvoice($invoice);
            }

            return $service->fresh(['product.supplier']) ?? $service;
        }

        $service = $this->healServiceProductMapping($service);
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        $billingCycle = (string) ($invoice->billing_cycle ?? $service->billing_cycle);

        // 尝试上游续费
        if ($this->supportsUpstreamRenew($service, $effectiveProduct)) {
            $boundSupplier = $this->pluginBindingResolver()->supplierForService($service)
                ?? ($effectiveProduct instanceof Product
                    ? $this->pluginBindingResolver()->supplierForProduct($effectiveProduct)
                    : null);
            $supplier = $this->supplierWithRuntimeCredentials($boundSupplier);
            $hostId = $this->resolveUpstreamHostId($service);

            if ($supplier instanceof Supplier && $hostId !== null) {
                $existingProvisionData = $this->serviceProvisionData($service);
                // 上游账单号归属本续费单时一律走恢复路径：本地履约记账一旦被覆盖，
                // 只看 renew_invoice_id 会漏判「上游已收单」，重复提交上游续费会二次扣供应商余额。
                $hasCurrentUpstreamRenewInvoice = $this->resolveInvoiceUpstreamRenewId($service, $invoice) > 0;

                try {
                    if ($hasCurrentUpstreamRenewInvoice) {
                        throw new BusinessException('检测到当前续费账单已创建上游账单，正在恢复支付状态');
                    }

                    $renewal = $directRenewal
                        ? $this->providerResolver->resolveForService($service)->require(ProvidesDirectInvoiceRenewal::class)
                        : $this->resolveRenewalCapability($service, $effectiveProduct);
                    if ($renewal instanceof ProvidesDirectInvoiceRenewal) {
                        return $this->processDirectRenewal($renewal, $supplier, $service, $invoice, (string) $hostId, $billingCycle);
                    }
                    throw_if(! is_int($hostId), new BusinessException(self::UPSTREAM_RENEW_UNAVAILABLE));
                    $this->assertNoStaleRenewInflight($service, $invoice, $billingCycle);
                    $expectedAmount = null;
                    if ($renewal instanceof ProvidesRenewalQuote) {
                        try {
                            $expectedAmount = $renewal->renewalQuotes($supplier, $hostId)[$billingCycle] ?? null;
                        } catch (\Throwable $quoteException) {
                            // 报价拿不到或格式异常时不得继续采购，统一按未确认处理并落审计。
                            Log::warning('[服务续费] 上游续费报价失败，已停止采购', [
                                'invoice_id' => (int) $invoice->id,
                                'service_id' => (int) $service->id,
                                'host_id' => $hostId,
                                'billing_cycle' => $billingCycle,
                                'message' => $quoteException->getMessage(),
                                'exception' => $quoteException::class,
                            ]);
                            $expectedAmount = null;
                        }
                        $limits = $this->renewalCostLimits($service, $effectiveProduct instanceof Product ? $effectiveProduct : null);
                        $original = $invoice->config_snapshot['original_renew_amount'] ?? Money::format(Money::add($invoice->amount, $invoice->discount));
                        if (! $this->withinRenewalLimit($limits, $billingCycle, $original, $expectedAmount)) {
                            $this->blockUpstreamRenewalPurchase($invoice, $expectedAmount === null
                                ? '上游续费周期或金额未确认' : '上游续费报价异常或超过采购上限', [
                                    'billing_cycle' => $billingCycle,
                                    'quote_amount' => $expectedAmount,
                                    'limit_amount' => $limits === null ? $original : ($limits[$billingCycle] ?? null),
                                ]);
                        }
                    }

                    $service = $this->markRenewFulfillment($service, $invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                        'upstream_invoice_id' => null,
                        'renew_recovery_context' => [],
                        // 上游续费幂等标记：调用前落库，进程中断后重试能识别"可能已提交上游"，
                        // 避免崩溃/超时窗口内重复提交 /host/renew 造成二次扣供应商余额。
                        'renew_inflight' => [
                            'invoice_id' => (int) $invoice->id,
                            'billing_cycle' => $billingCycle,
                            'status' => 'pending_submit',
                            'upstream_invoice_id' => 0,
                            'started_at' => now()->format('Y-m-d H:i:s'),
                        ],
                        'last_renew_attempt_at' => now()->format('Y-m-d H:i:s'),
                        'renew_error' => null,
                    ]);
                    $paymentCompleted = true;
                    $upstreamFundError = '';
                    // 走通用 renewHost+fund 链路的上游必须返回真实账单号，不允许无账单型结果
                    $renewCompletedWithoutInvoice = false;

                    if ($renewal instanceof ProvidesInvoiceRenewal) {
                        $previousExpiry = $service->expires_at !== null && $service->expires_at !== ''
                            ? Carbon::parse($service->expires_at)->getTimestamp()
                            : null;
                        $renewResult = $renewal instanceof ProvidesRenewalQuote
                            ? $renewal->renewServiceInvoice($supplier, $hostId, $billingCycle, $expectedAmount, (string) $invoice->invoice_no, $previousExpiry)
                            : $renewal->renewServiceInvoice($supplier, $hostId, $billingCycle);
                        $upstreamInvoiceId = (int) ($renewResult['upstream_invoice_id'] ?? 0);
                        $hostDetail = is_array($renewResult['host_detail'] ?? null) ? $renewResult['host_detail'] : [];
                        $paymentCompleted = (bool) ($renewResult['payment_completed'] ?? true);
                        $upstreamFundError = trim((string) ($renewResult['fund_error'] ?? ''));
                        $renewRecoveryContext = is_array($renewResult['recovery_context'] ?? null)
                            ? $renewResult['recovery_context']
                            : [];
                        // 无账单型上游的续费动作即「恢复访问」，上游不产生账单号，
                        // 插件显式声明 renew_completed_without_invoice 表示上游续费已完成。
                        $renewCompletedWithoutInvoice = (bool) ($renewResult['renew_completed_without_invoice'] ?? false);

                        // 尽力对账：上游实扣金额与本地应收不一致时记 warning（不阻断续费）。
                        $this->reconcileRenewUpstreamAmount($invoice, $renewResult);

                        // 上游已返回续费账单 ID：立即落库并升级 inflight，缩小崩溃窗口，
                        // 避免进程在响应返回与本地落库之间中断时，重试重复提交 /host/renew。
                        $service = $this->markRenewFulfillment($service, $invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                            'upstream_invoice_id' => $upstreamInvoiceId,
                            'renew_recovery_context' => $renewRecoveryContext,
                            'renew_inflight' => [
                                'invoice_id' => (int) $invoice->id,
                                'billing_cycle' => $billingCycle,
                                'status' => 'submitted',
                                'upstream_invoice_id' => $upstreamInvoiceId,
                                'started_at' => now()->format('Y-m-d H:i:s'),
                            ],
                            'last_renew_attempt_at' => now()->format('Y-m-d H:i:s'),
                            'renew_error' => null,
                        ]);
                    } else {
                        $renewRecoveryContext = [];
                        $jwt = $renewal->login($supplier);
                        $renewResponse = $renewal->renewHost($supplier, $hostId, $billingCycle);
                        $this->assertUpstreamSuccess($renewResponse, [200], '提交上游续费', $this->resolveProviderKeyForService($service, $effectiveProduct));
                        $renewPayload = $this->extractPayload($renewResponse);
                        $upstreamInvoiceId = (int) ($renewPayload['invoiceid'] ?? $renewResponse['invoiceid'] ?? 0);

                        throw_if($upstreamInvoiceId <= 0, new BusinessException('上游未返回续费账单 ID'));

                        $service = $this->markRenewFulfillment($service, $invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                            'upstream_invoice_id' => $upstreamInvoiceId,
                            'renew_inflight' => [
                                'invoice_id' => (int) $invoice->id,
                                'billing_cycle' => $billingCycle,
                                'status' => 'submitted',
                                'upstream_invoice_id' => $upstreamInvoiceId,
                                'started_at' => now()->format('Y-m-d H:i:s'),
                            ],
                            'last_renew_attempt_at' => now()->format('Y-m-d H:i:s'),
                            'renew_error' => null,
                        ]);

                        $fundResponse = $renewal->post($supplier, "/v1/invoices/{$upstreamInvoiceId}/fund", [], $jwt);
                        $this->assertUpstreamSuccess($fundResponse, [200, 1001], '使用供应商余额支付续费账单', $this->resolveProviderKeyForService($service, $effectiveProduct));

                        $hostDetail = [];
                        try {
                            $detailResponse = $renewal->get($supplier, "/v1/hosts/{$hostId}", $jwt);
                            $this->assertUpstreamSuccess($detailResponse, [200], '读取上游续费结果', $this->resolveProviderKeyForService($service, $effectiveProduct));
                            $detailPayload = $this->extractPayload($detailResponse);
                            $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                        } catch (\Throwable $detailException) {
                            Log::warning('[服务续费·账单] 上游已完成续费，但读取实例详情失败，已按本地结果回写', [
                                'invoice_id' => $invoice->id,
                                'invoice_no' => $invoice->invoice_no ?? '',
                                'service_id' => $service->id,
                                'host_id' => $hostId,
                                'upstream_invoice_id' => $upstreamInvoiceId,
                                'message' => $detailException->getMessage(),
                                'exception' => $detailException::class,
                            ]);
                        }
                    }

                    // 无账单型上游（renew_completed_without_invoice）上游续费已实际完成，
                    // 不再因 upstream_invoice_id=0 命中硬校验而把成功续费记为失败、中止同账单重试；
                    // 其余上游仍强制要求返回真实上游账单号。
                    throw_if(
                        $upstreamInvoiceId <= 0 && ! $renewCompletedWithoutInvoice,
                        new BusinessException('上游未返回续费账单 ID')
                    );

                    throw_if(
                        ! $paymentCompleted,
                        new BusinessException($upstreamFundError !== ''
                            ? $upstreamFundError
                            : '上游续费账单未支付完成，请检查供应商余额')
                    );

                    $nextExpiresAt = $this->resolveRenewedExpiry($service, $billingCycle, $hostDetail);
                    $provisionData = $this->serviceProvisionData($service);
                    $provisionData['upstream_invoice_id'] = $upstreamInvoiceId;
                    $provisionData['upstream_status'] = (string) ($hostDetail['domainstatus'] ?? ($provisionData['upstream_status'] ?? ''));
                    $provisionData['initiative_renew'] = (int) $service->auto_renew;
                    $provisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
                    $provisionData['last_renew_billing_cycle'] = $billingCycle;
                    $provisionData['last_renew_invoice_id'] = (int) $invoice->id;
                    $provisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
                    $provisionData['last_renew_source'] = 'upstream';
                    $provisionData['renew_error'] = null;
                    $provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
                    $provisionData['renew_invoice_id'] = (int) $invoice->id;

                    return $this->finalizeRenewInvoiceSuccess($service, $invoice, $provisionData, $nextExpiresAt);
                } catch (\Throwable $exception) {
                    // 恢复：检查上游续费账单是否已生成或已支付（fund 后崩溃保护）
                    $currentService = $service->fresh(['product.supplier']) ?? $service;
                    $currentProvisionData = $this->serviceProvisionData($currentService);
                    $existingUpstreamInvoiceId = $this->resolveInvoiceUpstreamRenewId($currentService, $invoice);
                    $recoveryError = '';

                    if (
                        $existingUpstreamInvoiceId > 0
                        && isset($supplier)
                        && $supplier instanceof Supplier
                        && is_int($hostId)
                    ) {
                        try {
                            $renewal = $this->resolveRenewalCapability($currentService, $effectiveProduct);

                            // 恢复路径分两级：带上下文的驱动可做更精确的上游对账；
                            // 只实现基础恢复的驱动退回 recoverRenewInvoice。
                            if ($renewal instanceof ProvidesContextualRenewalRecovery) {
                                $recovery = $renewal->recoverRenewInvoiceWithContext(
                                    $supplier,
                                    $hostId,
                                    $existingUpstreamInvoiceId,
                                    is_array($currentProvisionData['renew_recovery_context'] ?? null)
                                        ? $currentProvisionData['renew_recovery_context']
                                        : [],
                                );
                            } elseif ($renewal instanceof ProvidesRenewalRecovery) {
                                $recovery = $renewal->recoverRenewInvoice($supplier, $hostId, $existingUpstreamInvoiceId);
                            } else {
                                $recovery = null;
                            }

                            if ($recovery !== null) {
                                throw_if(! is_array($recovery), new BusinessException('上游续费账单状态尚未确认，请稍后重试'));

                                $recoveryErrorMessage = trim((string) ($recovery['fund_error'] ?? ''));
                                throw_if(
                                    ($recovery['payment_completed'] ?? true) !== true,
                                    new BusinessException($recoveryErrorMessage !== ''
                                        ? $recoveryErrorMessage
                                        : '上游续费账单仍未支付完成，请检查供应商余额')
                                );

                                $recoveryHostDetail = is_array($recovery['host_detail'] ?? null) ? $recovery['host_detail'] : [];
                                $recoveredExpiresAt = $this->resolveRenewedExpiry($currentService, $billingCycle, $recoveryHostDetail);
                                $currentProvisionData['upstream_status'] = (string) ($recoveryHostDetail['domainstatus'] ?? '');
                                $currentProvisionData['renew_error'] = null;
                                $currentProvisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
                                $currentProvisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
                                $currentProvisionData['last_renew_billing_cycle'] = $billingCycle;
                                $currentProvisionData['last_renew_invoice_id'] = (int) $invoice->id;
                                $currentProvisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
                                $currentProvisionData['last_renew_source'] = 'upstream';
                                $currentProvisionData['renew_invoice_id'] = (int) $invoice->id;

                                Log::info('[服务续费·恢复] 上游续费恢复成功，本地完成履约', [
                                    'invoice_id' => $invoice->id,
                                    'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                ]);

                                return $this->finalizeRenewInvoiceSuccess($currentService, $invoice, $currentProvisionData, $recoveredExpiresAt);
                            }

                            $recoveryJwt = $renewal->login($supplier);

                            // 查询上游账单状态：上游把支付状态放在 data.invoices.status，
                            // data.status / 顶层 status 是业务码（200/1001 这类数字），按它读
                            // 会让已付账单永远不被识别，恢复链路只能走失败兜底。这里按
                            // invoices.status → invoice.status → 顶层（非数字）的顺序取，
                            // 数字业务码一律不算支付状态，缺失时留空走失败兜底。
                            $invoiceResponse = $renewal->get($supplier, "/v1/invoices/{$existingUpstreamInvoiceId}", $recoveryJwt);
                            $invoicePayload = $this->extractPayload($invoiceResponse);
                            $upstreamStatus = '';
                            foreach ([
                                $invoicePayload['invoices']['status'] ?? null,
                                $invoicePayload['invoice']['status'] ?? null,
                                $invoicePayload['status'] ?? null,
                            ] as $statusCandidate) {
                                $statusCandidate = is_string($statusCandidate) ? trim($statusCandidate) : '';
                                if ($statusCandidate !== '' && ! is_numeric($statusCandidate)) {
                                    $upstreamStatus = $statusCandidate;
                                    break;
                                }
                            }
                            $normalizedUpstreamStatus = mb_strtolower($upstreamStatus);

                            if ($normalizedUpstreamStatus === 'paid') {
                                // 上游已支付→本地完成履约
                                $recoveryHostDetail = [];
                                try {
                                    $detailResponse = $renewal->get($supplier, "/v1/hosts/{$hostId}", $recoveryJwt);
                                    $detailPayload = $this->extractPayload($detailResponse);
                                    $recoveryHostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                                } catch (\Throwable $recoveryDetailException) {
                                    Log::warning('[服务续费·恢复] 上游已支付续费，读取实例详情失败', [
                                        'invoice_id' => $invoice->id,
                                        'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                        'host_id' => $hostId,
                                        'message' => $recoveryDetailException->getMessage(),
                                    ]);
                                }

                                $recoveredExpiresAt = $this->resolveRenewedExpiry($currentService, $billingCycle, $recoveryHostDetail);
                                $currentProvisionData['upstream_status'] = (string) ($recoveryHostDetail['domainstatus'] ?? '');
                                $currentProvisionData['renew_error'] = null;
                                $currentProvisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
                                $currentProvisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
                                $currentProvisionData['last_renew_billing_cycle'] = $billingCycle;
                                $currentProvisionData['last_renew_invoice_id'] = (int) $invoice->id;
                                $currentProvisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
                                $currentProvisionData['last_renew_source'] = 'upstream';
                                $currentProvisionData['renew_invoice_id'] = (int) $invoice->id;

                                Log::info('[服务续费·恢复] 上游续费已支付，本地完成履约', [
                                    'invoice_id' => $invoice->id,
                                    'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                ]);

                                return $this->finalizeRenewInvoiceSuccess($currentService, $invoice, $currentProvisionData, $recoveredExpiresAt);
                            }

                            if ($normalizedUpstreamStatus === 'unpaid') {
                                // 上游账单未支付→重试余额支付
                                $fundResponse = $renewal->post($supplier, "/v1/invoices/{$existingUpstreamInvoiceId}/fund", [], $recoveryJwt);
                                $this->assertUpstreamSuccess($fundResponse, [200, 1001], '恢复：重试供应商余额支付续费账单', $this->resolveProviderKeyForService($currentService, $effectiveProduct));

                                $recoveryHostDetail = [];
                                try {
                                    $detailResponse = $renewal->get($supplier, "/v1/hosts/{$hostId}", $recoveryJwt);
                                    $detailPayload = $this->extractPayload($detailResponse);
                                    $recoveryHostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                                } catch (\Throwable $recoveryDetailException) {
                                    Log::warning('[服务续费·恢复] fund 重试成功，读取实例详情失败', [
                                        'invoice_id' => $invoice->id,
                                        'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                        'host_id' => $hostId,
                                        'message' => $recoveryDetailException->getMessage(),
                                    ]);
                                }

                                $recoveredExpiresAt = $this->resolveRenewedExpiry($currentService, $billingCycle, $recoveryHostDetail);
                                $currentProvisionData['upstream_status'] = (string) ($recoveryHostDetail['domainstatus'] ?? '');
                                $currentProvisionData['renew_error'] = null;
                                $currentProvisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
                                $currentProvisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
                                $currentProvisionData['last_renew_billing_cycle'] = $billingCycle;
                                $currentProvisionData['last_renew_invoice_id'] = (int) $invoice->id;
                                $currentProvisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
                                $currentProvisionData['last_renew_source'] = 'upstream';
                                $currentProvisionData['renew_invoice_id'] = (int) $invoice->id;

                                Log::info('[服务续费·恢复] 上游续费 fund 重试成功，本地完成履约', [
                                    'invoice_id' => $invoice->id,
                                    'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                ]);

                                return $this->finalizeRenewInvoiceSuccess($currentService, $invoice, $currentProvisionData, $recoveredExpiresAt);
                            }
                        } catch (\Throwable $recoveryException) {
                            $recoveryError = $recoveryException instanceof BusinessException
                                ? $recoveryException->getMessage()
                                : '上游续费恢复失败，请稍后重试';
                            Log::warning('[服务续费·恢复] 上游续费恢复尝试失败', [
                                'invoice_id' => $invoice->id,
                                'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                'host_id' => $hostId,
                                'message' => $recoveryException->getMessage(),
                                'exception' => $recoveryException::class,
                            ]);
                        }
                    }

                    $message = $recoveryError !== ''
                        ? $recoveryError
                        : ($exception instanceof BusinessException
                            ? $exception->getMessage()
                            : '上游续费失败，请联系管理员处理');

                    if ($directRenewal) {
                        $this->syncInvoiceRenewFulfillmentSnapshot($invoice->fresh() ?? $invoice, self::RENEW_FULFILLMENT_FAILED, [
                            'renew_error' => $message,
                        ]);
                        Log::error('[服务续费·账单] 直扣续费未完成', [
                            'invoice_id' => $invoice->id, 'service_id' => $service->id, 'host_id' => $hostId, 'message' => $message,
                        ]);

                        return $currentService;
                    }

                    if ($exception instanceof ProvisionRetryNotAllowedException && ($renewal ?? null) instanceof ProvidesRenewalQuote) {
                        // 预检失败时保留原服务的账单归属，防止把上一笔已支付账单当成本次续费。
                        $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_FAILED, [
                            'renew_error' => $message,
                            'last_renew_attempt_at' => now()->toDateTimeString(),
                        ]);
                        throw $exception;
                    }

                    $service = $this->markRenewFulfillment($currentService ?? $service, $invoice, self::RENEW_FULFILLMENT_FAILED, [
                        'renew_error' => $message,
                        'last_renew_attempt_at' => now()->format('Y-m-d H:i:s'),
                    ]);
                    $failureProvisionData = $this->serviceProvisionData($service);
                    $this->recordRenewInvoiceAttempt($service, $effectiveProduct, $invoice, $failureProvisionData, 'failed', $message, [
                        'upstream_host_id' => $hostId,
                        'upstream_invoice_id' => (int) ($failureProvisionData['upstream_invoice_id'] ?? 0) > 0
                            ? (int) $failureProvisionData['upstream_invoice_id']
                            : null,
                    ]);

                    Log::error('[服务续费·账单] 上游续费失败', [
                        'invoice_id' => $invoice->id,
                        'invoice_no' => $invoice->invoice_no ?? '',
                        'service_id' => $service->id,
                        'host_id' => $hostId,
                        'message' => $message,
                        'exception' => $exception::class,
                    ]);

                    return $service->fresh(['product.supplier']) ?? $service;
                }
            }
        }

        // 不支持上游续费或条件不满足时，走本地续费
        return $this->completeLocalRenewByInvoice($service, $invoice, $billingCycle);
    }

    /**
     * 无上游账单的直扣续费：按账单持久化提交检查点与上游确认的到期时间。
     *
     * 结果不明时不再重复扣费，也不虚构上游账单号；下一次续费会因检查点被阻断，
     * 退款守卫同样读取 direct_renew_checkpoint 拒绝未核实退款。
     */
    private function processDirectRenewal(
        ProvidesDirectInvoiceRenewal $renewal,
        Supplier $supplier,
        Service $service,
        Invoice $invoice,
        string $hostId,
        string $cycle
    ): Service {
        // 锁定同一实例的续费，即使出现两张不同的已付账单，也不在结果不明时再次扣费。
        return Cache::lock("lock:renew:direct:{$service->id}", 60)->block(5, function () use ($renewal, $supplier, $service, $invoice, $hostId, $cycle): Service {
            $service = $service->fresh() ?? $service;
            $invoice = $invoice->fresh() ?? $invoice;
            if ($this->isRenewInvoiceFulfilled($invoice, $service)) {
                return $service;
            }
            throw_if((int) $invoice->status !== InvoiceStatus::PAID
                || ! in_array((int) $service->status, [ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true),
                new BusinessException('当前账单或实例状态不允许向上游续费'));
            $boundSupplier = $this->pluginBindingResolver()->supplierForService($service)
                ?? ($service->product instanceof Product ? $this->pluginBindingResolver()->supplierForProduct($service->product) : null);
            throw_if((string) $this->resolveUpstreamHostId($service) !== $hostId
                || (int) $boundSupplier?->id !== (int) $supplier->id,
                new BusinessException('实例上游绑定已变化，请核对续费账单后处理'));
            throw_if(! in_array($cycle, $renewal->directRenewalCycles(), true), new BusinessException('当前上游不支持此续费周期'));

            $inflight = $this->findDirectRenewalInFlight($service);
            throw_if($inflight !== null && (int) $inflight->id !== (int) $invoice->id,
                new BusinessException('已有上游续费结果待核实，已停止再次提交，请核对供应商扣费记录'));
            $checkpoint = (array) ($invoice->config_snapshot['direct_renew_checkpoint'] ?? []);
            $nextDueAt = null;
            if ($checkpoint !== []) {
                throw_if((int) ($checkpoint['invoice_id'] ?? 0) !== (int) $invoice->id
                    || ($checkpoint['host_id'] ?? '') !== $hostId
                    || (int) ($checkpoint['supplier_id'] ?? 0) !== (int) $supplier->id
                    || ! is_int($checkpoint['next_due_at'] ?? null),
                    new BusinessException('已有上游续费结果待核实，已停止再次提交，请核对供应商扣费记录'));
                $nextDueAt = $checkpoint['next_due_at'];
            }
            if ($nextDueAt === null) {
                throw_if((int) $invoice->product_id !== (int) $service->product_id,
                    new BusinessException('实例规格与续费账单不符，请先核对账单'));
                $renewal->validateRenewal($supplier, $service, $hostId, $cycle);
                $previousDueAt = $service->expires_at !== null && $service->expires_at !== ''
                    ? Carbon::parse($service->expires_at)->getTimestamp()
                    : 0;
                $checkpoint = ['invoice_id' => (int) $invoice->id, 'host_id' => $hostId, 'supplier_id' => (int) $supplier->id];
                // 检查点以账单为准；服务详情和定时同步不会改写账单快照。
                $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_PROCESSING, ['direct_renew_checkpoint' => $checkpoint, 'renew_error' => null]);
                $result = $renewal->renewInstance($supplier, $hostId, $cycle);
                $nextDueAt = $result['next_due_at'];
                throw_if($nextDueAt <= max($previousDueAt, now()->timestamp),
                    new BusinessException('上游未确认到期时间延长，请先核对扣费记录'));
                $checkpoint['next_due_at'] = $nextDueAt;
                $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_PROCESSING, ['direct_renew_checkpoint' => $checkpoint]);
            }

            $service = $service->fresh() ?? $service;
            $data = $this->serviceProvisionData($service);
            unset($data['upstream_invoice_id']);
            // 续费响应只证明到期时间，不推断虚拟机的电源状态。
            $data['upstream_status'] = '';
            $data['last_renewed_at'] = now()->toDateTimeString();
            $data['last_renew_billing_cycle'] = $cycle;
            $data['last_renew_invoice_id'] = (int) $invoice->id;
            $data['last_renew_invoice_no'] = (string) $invoice->invoice_no;
            $data['last_renew_source'] = 'upstream';
            $data['renew_error'] = null;

            return $this->finalizeRenewInvoiceSuccess($service, $invoice, $data, Carbon::createFromTimestamp($nextDueAt, config('app.timezone')));
        });
    }

    /**
     * 人工复核上游扣费与到期时间后推进已停住的直扣续费账单。
     *
     * 这是 direct_renew_checkpoint 的唯一人工清点入口：必须显式给出上游确认的
     * 新到期时间和核对说明，不能由本地按月价推算，也不会再次调用上游扣费。
     */
    public function confirmDirectRenewalManually(Invoice $invoice, int $nextDueAt, string $reason, ?int $operatorId = null): Service
    {
        $reason = trim($reason);
        throw_if($reason === '', new BusinessException('人工确认直扣续费必须填写上游核实说明'));

        return Cache::lock("lock:renew:direct:{$invoice->service_id}", 60)->block(5, function () use ($invoice, $nextDueAt, $reason, $operatorId): Service {
            $invoice = $invoice->fresh();
            throw_if(! $invoice instanceof Invoice || (int) $invoice->status !== InvoiceStatus::PAID,
                new BusinessException('当前账单状态不允许人工确认续费'));
            $service = Service::with(['product.supplier'])->find((int) $invoice->service_id);
            throw_if(! $service instanceof Service, new BusinessException('续费账单未关联服务'));
            if ($this->isRenewInvoiceFulfilled($invoice, $service)) {
                return $service->fresh(['product.supplier']) ?? $service;
            }

            $checkpoint = is_array($invoice->config_snapshot['direct_renew_checkpoint'] ?? null)
                ? (array) $invoice->config_snapshot['direct_renew_checkpoint']
                : [];
            throw_if($checkpoint === [], new BusinessException('该账单没有待核实的直扣续费检查点'));
            throw_if((int) ($checkpoint['invoice_id'] ?? 0) !== (int) $invoice->id,
                new BusinessException('直扣续费检查点与账单不一致，禁止人工清点'));
            $previousDueAt = $service->expires_at !== null && $service->expires_at !== ''
                ? Carbon::parse($service->expires_at)->getTimestamp()
                : 0;
            throw_if($nextDueAt <= max($previousDueAt, now()->timestamp),
                new BusinessException('人工确认的上游到期时间未晚于当前到期时间'));

            $checkpoint['next_due_at'] = $nextDueAt;
            $checkpoint['manual_confirmed_at'] = now()->toDateTimeString();
            $checkpoint['manual_confirmed_reason'] = $reason;
            $checkpoint['manual_confirmed_by'] = $operatorId;
            $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                'direct_renew_checkpoint' => $checkpoint,
                'renew_error' => null,
            ]);

            $data = $this->serviceProvisionData($service);
            unset($data['upstream_invoice_id']);
            $data['upstream_status'] = '';
            $data['last_renewed_at'] = now()->toDateTimeString();
            $data['last_renew_billing_cycle'] = (string) $invoice->billing_cycle;
            $data['last_renew_invoice_id'] = (int) $invoice->id;
            $data['last_renew_invoice_no'] = (string) $invoice->invoice_no;
            $data['last_renew_source'] = 'upstream';
            $data['renew_error'] = null;

            Log::warning('[服务续费·人工确认] 管理员核实上游后清点直扣续费检查点', [
                'invoice_id' => (int) $invoice->id,
                'service_id' => (int) $service->id,
                'operator_id' => $operatorId,
                'reason' => $reason,
                'next_due_at' => $nextDueAt,
            ]);

            return $this->finalizeRenewInvoiceSuccess(
                $service,
                $invoice,
                $data,
                Carbon::createFromTimestamp($nextDueAt, config('app.timezone'))
            );
        });
    }

    private function hasDirectRenewCheckpoint(Invoice $invoice): bool
    {
        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $checkpoint = $snapshot['direct_renew_checkpoint'] ?? null;

        return is_array($checkpoint) && (int) ($checkpoint['invoice_id'] ?? 0) > 0;
    }

    /**
     * 仅在服务绑定、供应商和直扣续费能力都完整且实例标识为字符串时允许继续核实。
     *
     * @return array{0: string, 1: Supplier}|null
     */
    private function resolveDirectRenewalTarget(Service $service): ?array
    {
        $provider = $this->providerResolver->resolveForService($service);
        if (! $provider->supports(ProvidesDirectInvoiceRenewal::class)) {
            return null;
        }
        $bindings = $this->pluginBindingResolver();
        $boundHostId = $bindings->upstreamServiceIdForService($service);
        $supplierId = $bindings->supplierIdForService($service);
        if (! is_string($boundHostId) || trim($boundHostId) === '' || $supplierId === null) {
            return null;
        }
        $supplier = Supplier::query()->find($supplierId);
        if (! $supplier instanceof Supplier) {
            return null;
        }

        return [$boundHostId, $this->supplierWithRuntimeCredentials($supplier)];
    }

    private function findDirectRenewalInFlight(Service $service): ?Invoice
    {
        return Invoice::query()
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('status', InvoiceStatus::PAID)
            ->whereNotNull('config_snapshot->direct_renew_checkpoint->invoice_id')
            ->oldest('id')
            ->first();
    }

    private function completeLocalRenewByInvoice(Service $service, Invoice $invoice, string $billingCycle): Service
    {
        $provisionData = $this->serviceProvisionData($service);
        $provisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
        $provisionData['last_renew_billing_cycle'] = $billingCycle;
        $provisionData['last_renew_invoice_id'] = (int) $invoice->id;
        $provisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
        $provisionData['last_renew_source'] = 'local_invoice';
        $provisionData['renew_error'] = null;
        $provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
        $provisionData['renew_invoice_id'] = (int) $invoice->id;

        return $this->finalizeRenewInvoiceSuccess($service, $invoice, $provisionData, null);
    }

    private function finalizeRenewInvoiceSuccess(Service $service, Invoice $invoice, array $provisionData, ?Carbon $nextExpiresAt): Service
    {
        // 写回服务金额的是本次续费基准原价，不是折后应付额：把折后价当原价，
        // 下一轮续费会在折后价上再打一次代理折扣（优惠仅作用于本次账单）。
        $renewBaseAmount = Service::resolveRenewBaseAmount(
            $invoice->amount,
            $invoice->discount ?? 0,
            [],
            is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : []
        );

        [$nextExpiresAt, $previousStatus, $persistedProvisionData, $shouldRestoreAccess] = DB::transaction(function () use ($service, $invoice, $provisionData, $nextExpiresAt, $renewBaseAmount): array {
            // 锁内 fresh 行是唯一保存模型：保留并发写入的连接凭据、人工状态标记、
            // 自动续费开关和其它续费标记，只合并本次续费允许覆盖的字段。
            $current = Service::query()->lockForUpdate()->findOrFail($service->id);
            $previousStatus = (int) $current->status;
            $manualOverride = ManualServiceStatusOverride::forService($current);
            $resolvedStatus = ManualServiceStatusOverride::resolveStatus(
                $manualOverride,
                $this->resolveRenewedStatus($previousStatus)
            );

            // 本地续费按锁内最新到期时间顺延；上游续费仍以上游确认的到期结果为准。
            if (($provisionData['last_renew_source'] ?? null) === 'local_invoice') {
                $nextExpiresAt = $this->resolveRenewedExpiry(
                    $current,
                    (string) ($provisionData['last_renew_billing_cycle'] ?? $invoice->billing_cycle)
                );
            }

            $mergedProvisionData = $current->provision_data;
            $renewSource = (string) ($provisionData['last_renew_source'] ?? '');
            $allowedKeys = self::RENEW_PROVISION_DATA_KEYS;
            if ($renewSource !== 'upstream') {
                $allowedKeys = array_values(array_diff($allowedKeys, ['upstream_invoice_id', 'upstream_status']));
            }
            if ($renewSource !== 'local') {
                $allowedKeys = array_values(array_diff($allowedKeys, ['last_renew_order_id', 'last_renew_order_no']));
            }
            foreach ($allowedKeys as $key) {
                if (array_key_exists($key, $provisionData)) {
                    $mergedProvisionData[$key] = $provisionData[$key];
                }
            }
            if ($renewSource === 'upstream' || array_key_exists('initiative_renew', $mergedProvisionData)) {
                $mergedProvisionData['initiative_renew'] = (int) $current->auto_renew;
            }
            $mergedProvisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
            $mergedProvisionData['renew_invoice_id'] = (int) $invoice->id;
            $mergedProvisionData['renew_invoice_no'] = (string) $invoice->invoice_no;
            if (array_key_exists('direct_renew_checkpoint', (array) ($invoice->config_snapshot ?? []))) {
                $mergedProvisionData['direct_renew_checkpoint'] = null;
            }
            unset(
                $mergedProvisionData[self::EXPIRED_SUSPENDED_AT_KEY],
                $mergedProvisionData['expiry_suspend_requested'],
                $mergedProvisionData['expiry_suspend_confirmed_at']
            );
            $inflightInvoiceId = (int) data_get($mergedProvisionData, 'renew_inflight.invoice_id', 0);
            if ($inflightInvoiceId === 0 || $inflightInvoiceId === (int) $invoice->id) {
                unset($mergedProvisionData['renew_inflight']);
            }

            $resolvedSuspendedReason = $manualOverride !== null
                ? ($manualOverride['suspended_reason'] ?? null)
                : (in_array($previousStatus, [ServiceStatus::EXPIRED, ServiceStatus::SUSPENDED], true) ? null : $current->suspended_reason);

            $current->forceFill([
                'product_id' => (int) ($invoice->product_id ?: $current->product_id),
                'invoice_id' => (int) $invoice->id,
                'billing_cycle' => (string) ($invoice->billing_cycle ?? $current->billing_cycle),
                // 服务金额记录续费原价，优惠仅作用于本次账单，不能改变后续续费定价。
                'amount' => $renewBaseAmount,
                'expires_at' => $nextExpiresAt,
                'status' => $resolvedStatus,
                'provision_data' => $mergedProvisionData,
                'suspended_reason' => $resolvedSuspendedReason,
            ])->save();

            $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_SUCCEEDED, [
                'renew_invoice_id' => (int) $invoice->id,
                'renew_invoice_no' => (string) $invoice->invoice_no,
                'renew_error' => null,
                ...(array_key_exists('direct_renew_checkpoint', (array) ($invoice->config_snapshot ?? [])) ? ['direct_renew_checkpoint' => null] : []),
            ]);

            // 续费账单的影子订单履约成功后需一并完结，否则订单列表永远停留在"已付款"。
            // 只处理已付款的订单：历史遗留的未付订单可能挂在同一张账单上，不得被连带完结。
            $renewOrder = $invoice->order;
            if ($renewOrder instanceof Order && (int) $renewOrder->status === OrderStatus::PAID) {
                $renewOrder->forceFill([
                    'service_id' => (int) $current->id,
                    'status' => OrderStatus::COMPLETED,
                ])->save();
            }

            return [
                $nextExpiresAt,
                $previousStatus,
                $mergedProvisionData,
                $manualOverride === null && in_array($previousStatus, [ServiceStatus::EXPIRED, ServiceStatus::SUSPENDED], true),
            ];
        });

        $updatedService = $service->fresh(['product.supplier']) ?? $service;
        $this->serviceBindingWriter()->syncServiceState($updatedService, $updatedService->product, $persistedProvisionData);
        $this->recordRenewInvoiceAttempt($updatedService, $updatedService->product, $invoice, $persistedProvisionData, 'success', null, [
            'expires_at' => $nextExpiresAt?->format('Y-m-d H:i:s'),
            'service_status' => (int) $updatedService->status,
        ]);

        // 旁路通知魔方财务下游续费结果（未登记回推目标时自动跳过）
        PushServiceToZjmfDownstreamJob::dispatch(
            (int) $updatedService->id,
            ZjmfDownstreamPushService::TYPE_RENEW
        );

        // 仅在没有人工状态覆盖时才自动恢复访问；人工暂停/取消必须由管理员显式解除。
        if ($shouldRestoreAccess) {
            $this->sendUnsuspendNotificationIfNeeded($updatedService, $previousStatus);
            $this->suspensionService()->tryUnsuspendUpstream($updatedService, true);
        }

        return $updatedService;
    }

    private function completeLocalRenewal(Service $service, Order $order): Service
    {
        $nextExpiresAt = $this->resolveRenewedExpiry($service, (string) $order->billing_cycle);
        $provisionData = $this->serviceProvisionData($service);
        $provisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
        $provisionData['last_renew_billing_cycle'] = (string) $order->billing_cycle;
        $provisionData['last_renew_order_id'] = (int) $order->id;
        $provisionData['last_renew_order_no'] = (string) $order->order_no;
        $provisionData['last_renew_source'] = 'local';
        $provisionData['renew_error'] = null;

        return $this->finalizeRenewSuccess($service, $order, $provisionData, $nextExpiresAt);
    }

    private function buildRenewConfig(User $user, Service $service): array
    {
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        $cycles = [];
        $defaultCycle = trim((string) $service->billing_cycle);
        $hostId = $this->resolveUpstreamHostId($service);
        if ($this->findDirectRenewalInFlight($service) !== null) {
            return [
                'cycles' => [],
                'default_cycle' => $defaultCycle,
                'supports_upstream' => false,
                'host_id' => $hostId,
                'upstream_blocked' => true,
            ];
        }
        $supportsUpstream = $this->supportsUpstreamRenew($service, $effectiveProduct);
        $provider = $this->providerResolver->resolveForService($service);
        $renewSupplier = $this->pluginBindingResolver()->supplierForService($service)
            ?? ($effectiveProduct instanceof Product
                ? $this->pluginBindingResolver()->supplierForProduct($effectiveProduct)
                : null);
        $supportsUpstream = $supportsUpstream && $renewSupplier instanceof Supplier;
        if ($supportsUpstream && $provider->supports(ProvidesDirectInvoiceRenewal::class) && is_string($hostId)
            && (! in_array((int) $service->status, [ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true)
                || ! empty($service->provision_data['direct_upgrade_pending']))) {
            return [
                'cycles' => [],
                'default_cycle' => $defaultCycle,
                'supports_upstream' => false,
                'host_id' => $hostId,
                'upstream_blocked' => true,
            ];
        }
        $productPricing = is_array($effectiveProduct?->pricing ?? null) ? $effectiveProduct->pricing : [];
        $localPricing = Service::extractSupportedRenewPricing($productPricing);
        $renewCycles = Service::supportedRenewCyclesForPricing($productPricing);

        foreach ($renewCycles as $cycle => $label) {
            $cycleConfig = $service->getRenewPricingCycle($cycle, $localPricing);
            if (! is_array($cycleConfig) || empty($cycleConfig['enabled'])) {
                continue;
            }

            $localAmount = (float) ($cycleConfig['effective_amount'] ?? 0);
            if ($localAmount <= 0) {
                continue;
            }

            $agentPricing = $effectiveProduct instanceof Product
                ? ($this->agentDiscountService ??= new AgentDiscountService)->apply($effectiveProduct, $user, $localAmount)
                : [
                    'original_amount' => $localAmount,
                    'discounted_amount' => $localAmount,
                    'discount_amount' => 0.0,
                    'agent_group_id' => null,
                    'agent_group_name' => null,
                    'product_discount_group_id' => null,
                    'discount_rate' => 100.0,
                    'cost_rate' => 0.0,
                    'cost_amount' => 0.0,
                ];

            $cycles[] = [
                'billing_cycle' => $cycle,
                'billing_cycle_label' => $label,
                'original_amount' => number_format((float) $agentPricing['original_amount'], 2, '.', ''),
                'amount' => number_format((float) $agentPricing['discounted_amount'], 2, '.', ''),
                'discount_kind' => (string) ($agentPricing['discount_kind'] ?? ''),
                'agent_group_id' => $agentPricing['agent_group_id'] ?? null,
                'agent_group_name' => $agentPricing['agent_group_name'] ?? null,
                'customer_group_id' => $agentPricing['customer_group_id'] ?? null,
                'customer_group_name' => $agentPricing['customer_group_name'] ?? null,
                'product_discount_group_id' => $agentPricing['product_discount_group_id'],
                'agent_discount_rate' => $agentPricing['discount_rate'],
                'agent_discount_amount' => number_format((float) $agentPricing['discount_amount'], 2, '.', ''),
                'cost_rate' => $agentPricing['cost_rate'],
                'cost_amount' => number_format((float) $agentPricing['cost_amount'], 2, '.', ''),
                'upstream_amount' => '',
            ];
        }

        usort($cycles, fn (array $left, array $right) => BillingCycle::sortRank($left['billing_cycle']) <=> BillingCycle::sortRank($right['billing_cycle']));

        $cycles = $this->filterCyclesByUpstreamRenewable($service, $effectiveProduct, $supportsUpstream, $hostId, $cycles);

        if (! collect($cycles)->contains(fn (array $item) => $item['billing_cycle'] === $defaultCycle)) {
            $defaultCycle = (string) ($cycles[0]['billing_cycle'] ?? $defaultCycle);
        }

        return [
            'cycles' => array_values($cycles),
            'default_cycle' => $defaultCycle,
            'supports_upstream' => $supportsUpstream,
            'host_id' => $hostId,
            'upstream_blocked' => false,
        ];
    }

    /**
     * 有上游续费能力时，把本地可选周期收敛到上游认可的可续周期（/host/renewpage 口径）。
     *
     * 上游对「换周期续费」会校验商品定价，未启用该周期时返回「续费周期无效」；若不过滤，
     * 用户可以选中上游不支持的周期并完成本地扣款，履约在上游被拒后失败，形成「扣款成功、
     * 上游未续费」。预览、创建账单、创建订单、自动续费共用本配置，过滤在此一处收口。
     * 上游不可达或未提供该能力时回退本地集合；交集为空时同样回退并记录日志，防止口径漂移误伤。
     *
     * @param  list<array<string, mixed>>  $cycles
     * @return list<array<string, mixed>>
     */
    private function filterCyclesByUpstreamRenewable(
        Service $service,
        ?Product $effectiveProduct,
        bool $supportsUpstream,
        int|string|null $hostId,
        array $cycles,
    ): array {
        if (! $supportsUpstream || $hostId === null || $cycles === []) {
            return $cycles;
        }

        $supplier = $this->supplierWithRuntimeCredentials(
            $this->pluginBindingResolver()->supplierForService($service)
                ?? ($effectiveProduct instanceof Product
                    ? $this->pluginBindingResolver()->supplierForProduct($effectiveProduct)
                    : null),
        );
        if (! $supplier instanceof Supplier) {
            return $cycles;
        }

        try {
            $provider = $this->providerResolver->resolveForService($service);
            $renewal = $provider->supports(ProvidesDirectInvoiceRenewal::class)
                ? $provider->require(ProvidesDirectInvoiceRenewal::class)
                : $this->resolveRenewalCapability($service, $effectiveProduct);
        } catch (\Throwable) {
            return is_string($hostId) ? [] : $cycles;
        }

        if ($renewal instanceof ProvidesDirectInvoiceRenewal) {
            $allowed = $renewal->directRenewalCycles();

            return array_values(array_filter($cycles, fn (array $item): bool => in_array((string) $item['billing_cycle'], $allowed, true)));
        }

        if (! is_int($hostId)) {
            return $cycles;
        }

        if ($renewal instanceof ProvidesRenewalQuote) {
            try {
                $quotes = $renewal->renewalQuotes($supplier, $hostId);
            } catch (\Throwable $quoteException) {
                Log::warning('[服务续费] 上游续费报价失败，隐藏全部续费周期', [
                    'service_id' => (int) $service->id,
                    'host_id' => $hostId,
                    'message' => $quoteException->getMessage(),
                    'exception' => $quoteException::class,
                ]);
                $quotes = [];
            }
            $limits = $this->renewalCostLimits($service, $effectiveProduct);

            return array_values(array_filter($cycles, fn (array $item): bool => $this->withinRenewalLimit(
                $limits, (string) $item['billing_cycle'], $item['original_amount'] ?? null, $quotes[$item['billing_cycle']] ?? null,
            )));
        }

        if (! $renewal instanceof ProvidesRenewableCycleFiltering) {
            return $cycles;
        }

        $upstreamCycles = $renewal->renewableCycles($supplier, $hostId);
        if (! is_array($upstreamCycles) || $upstreamCycles === []) {
            return $cycles;
        }

        $filtered = array_values(array_filter(
            $cycles,
            fn (array $item): bool => in_array((string) $item['billing_cycle'], $upstreamCycles, true),
        ));
        if ($filtered === []) {
            Log::warning('[服务续费] 上游可续周期与本地定价周期无交集，保留本地周期集合', [
                'service_id' => (int) $service->id,
                'host_id' => $hostId,
                'upstream_cycles' => $upstreamCycles,
                'local_cycles' => array_column($cycles, 'billing_cycle'),
            ]);

            return $cycles;
        }

        return $filtered;
    }

    private function resolveRenewedExpiry(Service $service, string $billingCycle, array $hostDetail = []): ?Carbon
    {
        $nextDueDate = $hostDetail['nextduedate'] ?? null;
        $upstreamDue = $this->resolveUpstreamDueDate($nextDueDate);
        if ($upstreamDue instanceof Carbon) {
            return $upstreamDue;
        }

        $base = $service->expires_at instanceof Carbon && $service->expires_at->isFuture()
            ? $service->expires_at->copy()
            : now();

        return BillingCycle::advance($base, $billingCycle) ?? $base;
    }

    /**
     * 兼容上游到期字段的两种格式：秒级时间戳（ZJMF 常用）或 Y-m-d / Y-m-d H:i:s 日期字符串。
     * 上游若返回日期字符串而本地只认数值，会静默回退本地计算，与上游实际延期口径漂移。
     */
    private function resolveUpstreamDueDate(mixed $nextDueDate): ?Carbon
    {
        if ($nextDueDate === null || $nextDueDate === '') {
            return null;
        }

        if (is_numeric($nextDueDate)) {
            $timestamp = (int) $nextDueDate;

            return $timestamp > 0 ? Carbon::createFromTimestamp($timestamp, config('app.timezone')) : null;
        }

        try {
            return Carbon::parse(trim((string) $nextDueDate));
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveRenewedStatus(int $status): int
    {
        return in_array($status, [ServiceStatus::ACTIVE, ServiceStatus::PENDING, ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true)
            ? ServiceStatus::ACTIVE
            : $status;
    }

    private function finalizeRenewSuccess(Service $service, Order $order, array $provisionData, ?Carbon $nextExpiresAt): Service
    {
        $previousStatus = (int) $service->status;
        $resolvedStatus = $this->resolveRenewedStatus($previousStatus);
        unset($provisionData[self::EXPIRED_SUSPENDED_AT_KEY]);

        // 同 finalizeRenewInvoiceSuccess：服务金额写回续费原价，避免下一轮被二次叠加折扣。
        $renewBaseAmount = Service::resolveRenewBaseAmount(
            $order->amount,
            $order->discount ?? 0,
            [],
            is_array($order->config_snapshot ?? null) ? $order->config_snapshot : []
        );

        DB::transaction(function () use ($service, $order, $provisionData, $nextExpiresAt, $resolvedStatus, $previousStatus, $renewBaseAmount) {
            $service->forceFill([
                'product_id' => (int) ($order->product_id ?: $service->product_id),
                'order_id' => (int) $order->id,
                'billing_cycle' => (string) $order->billing_cycle,
                'amount' => $renewBaseAmount,
                'expires_at' => $nextExpiresAt,
                'status' => $resolvedStatus,
                'provision_data' => $provisionData,
                'suspended_reason' => in_array($previousStatus, [ServiceStatus::EXPIRED, ServiceStatus::SUSPENDED], true) ? null : $service->suspended_reason,
            ])->save();

            $order->forceFill([
                'service_id' => (int) $service->id,
                'status' => OrderStatus::COMPLETED,
            ])->save();
        });

        $updatedService = $service->fresh(['product.supplier', 'order']) ?? $service;
        $this->serviceBindingWriter()->syncServiceState($updatedService, $updatedService->product, $provisionData);
        $this->recordRenewOrderAttempt($updatedService, $updatedService->product, $order, $provisionData, 'success', null, [
            'expires_at' => $nextExpiresAt?->format('Y-m-d H:i:s'),
            'service_status' => (int) $updatedService->status,
        ]);
        $this->sendUnsuspendNotificationIfNeeded($updatedService, $previousStatus);

        // 旁路通知魔方财务下游续费结果（未登记回推目标时自动跳过）
        PushServiceToZjmfDownstreamJob::dispatch(
            (int) $updatedService->id,
            ZjmfDownstreamPushService::TYPE_RENEW
        );

        // 续费后自动解除上游暂停：本地状态已恢复 ACTIVE，上游若仍暂停则主动 unsuspend
        if (in_array($previousStatus, [ServiceStatus::EXPIRED, ServiceStatus::SUSPENDED], true)) {
            $this->suspensionService()->tryUnsuspendUpstream($updatedService, true);
        }

        return $updatedService;
    }

    private function isRenewOrderAlreadyCompleted(Order $order, Service $service): bool
    {
        if ((int) $order->status === OrderStatus::COMPLETED) {
            return true;
        }

        $provisionData = $this->serviceProvisionData($service);

        return (int) ($provisionData['last_renew_order_id'] ?? 0) === (int) $order->id;
    }

    public function isRenewInvoiceFulfilled(Invoice $invoice, ?Service $service = null): bool
    {
        $configSnapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        if (($configSnapshot[self::RENEW_FULFILLMENT_STATUS_KEY] ?? null) === self::RENEW_FULFILLMENT_SUCCEEDED
            && (int) ($configSnapshot['renew_invoice_id'] ?? 0) === (int) $invoice->id) {
            return true;
        }

        $service ??= $invoice->service instanceof Service
            ? $invoice->service
            : Service::query()->find((int) ($invoice->service_id ?? 0));

        if (! $service instanceof Service) {
            return false;
        }

        $provisionData = $this->serviceProvisionData($service);
        $fulfillmentStatus = (string) ($provisionData[self::RENEW_FULFILLMENT_STATUS_KEY]
            ?? $configSnapshot[self::RENEW_FULFILLMENT_STATUS_KEY]
            ?? '');

        // 履约明确失败的续费不算「已完成」：用户付了钱但服务没续上，
        // 此时若按已完成拦截续费，用户就永久无法再续。
        if ($fulfillmentStatus === self::RENEW_FULFILLMENT_FAILED) {
            return false;
        }

        if ((int) ($provisionData['last_renew_invoice_id'] ?? 0) === (int) $invoice->id) {
            return true;
        }

        return (int) ($provisionData['renew_invoice_id'] ?? 0) === (int) $invoice->id
            && $fulfillmentStatus === self::RENEW_FULFILLMENT_SUCCEEDED;
    }

    /**
     * 拦截"同一续费周期已被已履约账单覆盖"的重复续费，防止自动续费与手动续费对同一周期双扣。
     *
     * 判定口径：以最近一次已履约的同周期续费账单的支付时间推算其覆盖到期点，
     * 只有当该覆盖到期点**晚于服务当前到期时间**时才拦截——即这笔已收款尚未
     * 反映到 `expires_at` 上（自动续费已扣款但履约in-flight，此时用户再手动续费
     * 就是对同一周期二次收费）。
     *
     * 覆盖到期点已落在当前到期时间之内，说明该笔续费已完整体现为续费后的有效期，
     * 用户此时续费买的是下一周期（含提前续多期），属合法续费不得拦截。
     * 服务已过期（续费属于恢复动作）同样不受影响。
     *
     * 履约已成功但 `expires_at` 仍短于覆盖到期点时，视为数据漂移而非"正在续费"：
     * 用户已经付过款、这笔覆盖期本就该生效，此时拦住不放会让用户永久无法续费
     * （无任何自愈入口）。因此先把到期时间补齐到覆盖点再放行，并留日志便于追查漂移来源。
     */
    private function assertNoFulfilledRenewForCycle(Service $service, string $cycle): void
    {
        // 未知周期与不产生续期的周期（一次性/免费）不参与拦截
        if ((BillingCycle::months($cycle) ?? 0) <= 0) {
            return;
        }

        if ($service->expires_at === null || ! Carbon::parse($service->expires_at)->isFuture()) {
            return;
        }

        $latestPaid = Invoice::query()
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('billing_cycle', trim($cycle))
            ->where('status', InvoiceStatus::PAID)
            ->latest('id')
            ->first();

        if (! $latestPaid instanceof Invoice || ! $this->isRenewInvoiceFulfilled($latestPaid, $service)) {
            return;
        }

        $fulfilledAt = $latestPaid->paid_at ?? $latestPaid->updated_at;
        if ($fulfilledAt === null) {
            return;
        }

        // 已履约续费账单的覆盖到期点：按同一周期从支付时间推进，与服务续费后的
        // expires_at 口径一致（BillingCycle::advance）。
        $coveredUntil = BillingCycle::advance(Carbon::parse($fulfilledAt), $cycle);
        if (! $coveredUntil instanceof Carbon || ! $coveredUntil->gt(Carbon::parse($service->expires_at))) {
            return;
        }

        $provisionData = $this->serviceProvisionData($service);
        $configSnapshot = is_array($latestPaid->config_snapshot ?? null) ? $latestPaid->config_snapshot : [];
        $fulfillmentStatus = (string) ($provisionData[self::RENEW_FULFILLMENT_STATUS_KEY]
            ?? $configSnapshot[self::RENEW_FULFILLMENT_STATUS_KEY]
            ?? '');

        // 上游续费的到期时间以上游到期日为准：续费履约已按上游结果回写到期时间，
        // 本地估算（支付时间 + 周期）只在真正缺口（到期时间缺失或已过期）时用来补齐。
        // 拿本地估算覆盖上游口径会凭空多给或少给周期——上游给多久就生效多久。
        $expiresAtCoveredByUpstream = (string) ($provisionData['last_renew_source'] ?? '') === 'upstream'
            && $service->expires_at instanceof Carbon
            && $service->expires_at->isFuture();

        // 履约已确认成功：到期时间没跟上是漂移，补齐后放行，避免用户被永久拦死
        if ($fulfillmentStatus === self::RENEW_FULFILLMENT_SUCCEEDED) {
            if (! $expiresAtCoveredByUpstream) {
                $service->forceFill(['expires_at' => $coveredUntil])->save();

                Log::warning('[服务续费] 已履约续费的到期时间落后于覆盖期，已自动补齐', [
                    'service_id' => $service->id,
                    'invoice_id' => $latestPaid->id,
                    'invoice_no' => $latestPaid->invoice_no ?? '',
                    'billing_cycle' => $cycle,
                    'expires_at_before' => (string) $service->getOriginal('expires_at'),
                    'expires_at_after' => $coveredUntil->toDateTimeString(),
                ]);
            }

            return;
        }

        Log::warning('[服务续费] 拦截同周期重复续费：已有已收款未完整体现到期的账单', [
            'service_id' => $service->id,
            'invoice_id' => $latestPaid->id,
            'invoice_no' => $latestPaid->invoice_no ?? '',
            'billing_cycle' => $cycle,
            'fulfillment_status' => $fulfillmentStatus,
            'covered_until' => $coveredUntil->toDateTimeString(),
            'expires_at' => (string) $service->expires_at,
        ]);

        // 诊断信息只进日志：用户侧文案保持简洁，前端按原文案提示即可
        throw new BusinessException('当前续费周期已完成，请勿重复续费');
    }

    private function findBlockingPaidRenewInvoice(User $user, Service $service, string $cycle): ?Invoice
    {
        // 防双扣拦截不区分券选择：带券 A 的已付账单对换券 B / 去券请求同样生效，
        // 否则换券请求会绕过同周期防重造成并存扣款。
        $latestPaidInvoice = Invoice::query()
            ->where('user_id', $user->id)
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('billing_cycle', $cycle)
            ->where('status', InvoiceStatus::PAID)
            ->latest('id')
            ->first();

        if (! $latestPaidInvoice instanceof Invoice) {
            return null;
        }

        // 已支付但本地缺履约记录：先与上游对账补齐履约（上游已收款则按上游结果补记），
        // 补齐后本次续费放行；补不齐（上游不可达、上游账单号未知）才继续拦截。
        // 否则一笔早已履约的续费会把用户永久挡在同周期续费之外，且没有任何自愈入口。
        if (! $this->isRenewInvoiceFulfilled($latestPaidInvoice, $service)) {
            $this->reconcileUnfulfilledRenewInvoice($service, $latestPaidInvoice);
            $service->refresh();
        }

        return $this->isRenewInvoiceFulfilled($latestPaidInvoice, $service)
            ? null
            : $latestPaidInvoice;
    }

    /**
     * 取「属于本续费单」的上游续费账单号。
     *
     * 归属判定同时看本地履约记账与续费单快照：本地记账（renew_invoice_id）在后续写入中
     * 可能被覆盖丢失，只认本地字段会漏判「上游已经收单」的事实，进而重复提交上游续费，
     * 造成二次扣供应商余额。快照里的 renew_inflight.upstream_invoice_id 是同一笔上游账单
     * 的旁证，两者一致时视为已提交上游。
     */
    private function resolveInvoiceUpstreamRenewId(Service $service, Invoice $invoice): int
    {
        $provisionData = $this->serviceProvisionData($service);
        $upstreamInvoiceId = (int) ($provisionData['upstream_invoice_id'] ?? 0);
        if ($upstreamInvoiceId <= 0) {
            return 0;
        }

        if ((int) ($provisionData['renew_invoice_id'] ?? 0) === (int) $invoice->id) {
            return $upstreamInvoiceId;
        }

        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $inflight = is_array($snapshot['renew_inflight'] ?? null) ? $snapshot['renew_inflight'] : [];

        return (int) ($inflight['upstream_invoice_id'] ?? 0) === $upstreamInvoiceId
            ? $upstreamInvoiceId
            : 0;
    }

    /**
     * 已支付但本地无履约记录的续费账单：与上游对账并补齐本地履约。
     *
     * 场景：上游续费已付款成功，但本地履约记账在后续写入中被覆盖，导致「已支付未履约」
     * 判定永远为真。此处按上游账单号查一次支付状态：已支付则按上游结果补齐本地履约
     * （到期时间取上游 nextduedate，与上游口径一致），用户即可正常续下一周期。
     * 上游不可达或账单号未知时返回 false，保留原有拦截，避免在不确定状态下放行并重复扣款。
     */
    private function reconcileUnfulfilledRenewInvoice(Service $service, Invoice $invoice): bool
    {
        $upstreamInvoiceId = $this->resolveInvoiceUpstreamRenewId($service, $invoice);
        if ($upstreamInvoiceId <= 0) {
            return false;
        }

        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        if (! $effectiveProduct instanceof Product) {
            return false;
        }

        $boundSupplier = $this->pluginBindingResolver()->supplierForService($service)
            ?? $this->pluginBindingResolver()->supplierForProduct($effectiveProduct);
        $supplier = $boundSupplier instanceof Supplier
            ? $this->supplierWithRuntimeCredentials($boundSupplier)
            : null;
        $hostId = $this->resolveUpstreamHostId($service);
        if (! $supplier instanceof Supplier || ! is_int($hostId)) {
            return false;
        }

        try {
            $renewal = $this->resolveRenewalCapability($service, $effectiveProduct);
            $provisionData = $this->serviceProvisionData($service);
            $recoveryContext = is_array($provisionData['renew_recovery_context'] ?? null)
                ? $provisionData['renew_recovery_context']
                : [];

            if ($renewal instanceof ProvidesContextualRenewalRecovery) {
                $recovery = $renewal->recoverRenewInvoiceWithContext(
                    $supplier,
                    $hostId,
                    $upstreamInvoiceId,
                    $recoveryContext
                );
            } elseif ($renewal instanceof ProvidesRenewalRecovery) {
                $recovery = $renewal->recoverRenewInvoice($supplier, $hostId, $upstreamInvoiceId);
            } else {
                $recovery = null;
            }

            if (! is_array($recovery) || ($recovery['payment_completed'] ?? true) !== true) {
                return false;
            }

            $hostDetail = is_array($recovery['host_detail'] ?? null) ? $recovery['host_detail'] : [];
            $billingCycle = (string) ($invoice->billing_cycle ?? $service->billing_cycle);
            $nextExpiresAt = $this->resolveRenewedExpiry($service, $billingCycle, $hostDetail);

            $provisionData['upstream_status'] = (string) ($hostDetail['domainstatus'] ?? ($provisionData['upstream_status'] ?? ''));
            $provisionData['upstream_invoice_id'] = $upstreamInvoiceId;
            $provisionData['renew_error'] = null;
            $provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
            $provisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
            $provisionData['last_renew_billing_cycle'] = $billingCycle;
            $provisionData['last_renew_invoice_id'] = (int) $invoice->id;
            $provisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
            $provisionData['last_renew_source'] = 'upstream';
            $provisionData['renew_invoice_id'] = (int) $invoice->id;

            $this->finalizeRenewInvoiceSuccess($service, $invoice, $provisionData, $nextExpiresAt);

            Log::info('[服务续费·对账] 已支付续费缺履约记录，已按上游结果补齐履约', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'service_id' => (int) $service->id,
                'upstream_invoice_id' => $upstreamInvoiceId,
                'expires_at' => $nextExpiresAt?->format('Y-m-d H:i:s'),
            ]);

            return true;
        } catch (\Throwable $exception) {
            Log::warning('[服务续费·对账] 补齐履约失败，保留续费拦截', [
                'invoice_id' => (int) $invoice->id,
                'service_id' => (int) $service->id,
                'upstream_invoice_id' => $upstreamInvoiceId,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function findNewerPaidRenewInvoice(Invoice $invoice, ?Service $service = null): ?Invoice
    {
        $serviceId = (int) $invoice->service_id;
        if ($serviceId <= 0 && $service instanceof Service) {
            $serviceId = (int) $service->id;
        }

        if ($serviceId <= 0) {
            return null;
        }

        return Invoice::query()
            ->where('user_id', (int) $invoice->user_id)
            ->where('service_id', $serviceId)
            ->where('type', OrderType::RENEW)
            ->where('status', InvoiceStatus::PAID)
            ->where('id', '>', (int) $invoice->id)
            ->latest('id')
            ->first();
    }

    /**
     * 旧续费账单被更新的已支付账单取代时自动退余额；失败时标记 requires_refund 供人工处理。
     */
    private function autoRefundSupersededRenewInvoice(Invoice $invoice): void
    {
        try {
            $user = $invoice->user ?? User::query()->find((int) $invoice->user_id);

            throw_if(! $user instanceof User, new BusinessException('续费账单用户不存在，无法自动退款'));

            // 方法内延迟解析 PaymentService，避免构造器循环依赖（PaymentService 依赖本服务）
            app(PaymentService::class)->refundInvoiceToBalance($user, $invoice, [], [
                'actor_type' => 'system',
                'operator' => 'auto_refund',
                'actor_name' => '续费账单被更新账单取代自动退款',
                'source' => 'renew_superseded_auto_refund',
                'trace_id' => 'auto_refund:renew:'.$invoice->id,
            ]);

            Log::info('[服务续费·账单] 旧账单已被更新账单取代，自动退款完成', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
            ]);
        } catch (\Throwable $exception) {
            Log::error('[服务续费·账单] 旧账单自动退款失败，需人工处理', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            $configSnapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
            $invoice->forceFill([
                'config_snapshot' => array_merge($configSnapshot, ['requires_refund' => true]),
            ])->save();
        }
    }

    /**
     * 读取实例/商品绑定的分周期采购上限（provision_policy_json.product_config.max_cycle_costs）。
     *
     * 未配置时返回 null，由 withinRenewalLimit 回退到本地折扣前续费原价作为允许上限；
     * 已配置但缺少周期或格式异常时返回空表/异常值，不能放宽到本地售价。
     *
     * @return array<string, mixed>|null
     */
    private function renewalCostLimits(Service $service, ?Product $product): ?array
    {
        $config = [];
        $productBindingId = (int) DB::table('service_upstream_bindings')
            ->where('service_id', (int) $service->id)
            ->orderByDesc('id')
            ->value('product_upstream_binding_id');
        if ($productBindingId > 0) {
            $config = $this->productBindingPolicyConfig(
                DB::table('product_upstream_bindings')->where('id', $productBindingId)->value('provision_policy_json'),
            );
        }

        if (! array_key_exists('max_cycle_costs', $config) && $product instanceof Product) {
            $config = $this->productBindingPolicyConfig(
                DB::table('product_upstream_bindings')
                    ->where('product_id', (int) $product->id)
                    ->orderByDesc('status')
                    ->orderByDesc('id')
                    ->value('provision_policy_json'),
            );
        }

        // 已配置价表但周期缺失或格式异常时，不能放宽到本地售价。
        return array_key_exists('max_cycle_costs', $config)
            ? (is_array($config['max_cycle_costs']) ? $config['max_cycle_costs'] : [])
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function productBindingPolicyConfig(mixed $policy): array
    {
        $decoded = is_string($policy) && $policy !== '' ? json_decode($policy, true) : $policy;
        if (! is_array($decoded)) {
            return [];
        }

        $config = $decoded['product_config'] ?? [];

        return is_array($config) ? $config : [];
    }

    /**
     * 续费采购金额校验：报价与允许上限都必须是指定格式的有效正数，且报价不得超过上限。
     */
    private function withinRenewalLimit(?array $limits, string $cycle, mixed $original, mixed $quote): bool
    {
        $limit = $limits === null ? $original : ($limits[$cycle] ?? null);
        foreach ([$quote, $limit] as $amount) {
            if (! is_numeric($amount) || ! preg_match('/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/', (string) $amount)) {
                return false;
            }
        }

        return Money::round($quote) > 0 && Money::subtract($quote, $limit) <= 0;
    }

    private function blockUpstreamRenewalPurchase(Invoice $invoice, string $reason, array $context = []): never
    {
        $detail = [
            'invoice_id' => (int) $invoice->id,
            'invoice_no' => (string) ($invoice->invoice_no ?? ''),
            'reason' => $reason,
        ] + $context;
        Log::warning('[服务续费] 采购保护已拦截', $detail);
        $this->operationLogService->write(null, 'system', 'upstream.purchase.blocked', 'invoice', (int) $invoice->id, $detail);

        throw new ProvisionRetryNotAllowedException('采购保护已拦截：'.$reason.'，请人工核对上游账单');
    }

    /**
     * 续费幂等屏障：调用上游续费前检查是否残留上次中断的 inflight 标记。
     *
     * - submitted + 已知上游账单 ID：写回 upstream_invoice_id 并抛异常，让恢复路径接管支付。
     * - submitted + 未知账单 ID：中止自动重试（上游可能已扣款但本地无账单号），转人工核实，
     *   避免崩溃/超时窗口内重复提交 /host/renew 造成二次扣供应商余额。
     * - pending_submit：调用前落库、进程中断后无法区分「调用前崩溃」与「上游已受理、结果未落库」，
     *   保守中止自动重试（宁可人工核实也不重复提交上游），避免二次扣供应商余额。
     */
    private function assertNoStaleRenewInflight(Service $service, Invoice $invoice, string $billingCycle): void
    {
        $provisionData = $this->serviceProvisionData($service);
        $inflight = is_array($provisionData['renew_inflight'] ?? null) ? $provisionData['renew_inflight'] : null;

        if (! is_array($inflight) || (int) ($inflight['invoice_id'] ?? 0) !== (int) $invoice->id) {
            return;
        }

        $status = (string) ($inflight['status'] ?? '');
        $inflightUpstreamId = (int) ($inflight['upstream_invoice_id'] ?? 0);

        if ($status === 'submitted' && $inflightUpstreamId > 0) {
            $this->markRenewFulfillment($service, $invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                'upstream_invoice_id' => $inflightUpstreamId,
            ]);
            throw new BusinessException('检测到上次续费已创建上游账单，正在恢复支付状态');
        }

        if ($status === 'submitted') {
            throw new BusinessException('上次续费已在上游创建账单但账单号未确认，已中止自动重试，请人工核实');
        }

        if ($status === 'pending_submit') {
            // pending_submit 在调用上游前落库，进程中断后无法区分「调用前崩溃」与
            // 「上游已受理、结果未落库」。保守中止重试，宁可人工核实也不重复提交
            // /host/renew（上游重复创建账单会二次扣供应商余额）。
            throw new BusinessException('上次续费可能已提交上游但结果未确认，已中止自动重试，请人工核实供应商账单');
        }

        Log::info('[服务续费·幂等] 检测到未提交完成的续费尝试，允许重新发起', [
            'invoice_id' => (int) $invoice->id,
            'billing_cycle' => $billingCycle,
            'inflight_status' => $status,
        ]);
    }

    /**
     * 尽力对账：本地续费应收金额与上游实扣金额不一致时记 warning 日志。
     * 上游金额字段契约不确定，提取不到则静默跳过；差异 > 0.01 元视为不一致，仅告警不阻断。
     */
    /**
     * 尽力对账：上游实扣金额与本地口径不一致时告警（不阻断续费）。
     *
     * 对账口径按账单是否带代理折扣分两种：
     *  - 带代理折扣（config_snapshot.agent_discount_amount > 0）：代理折扣是本地让利，
     *    上游按原价实扣供应商余额，基准应为 original_renew_amount；差异为折扣差的
     *    情形不打告警（预期），与原价仍不一致才告警（真异常，如上游调价）。
     *  - 无代理折扣：沿用历史口径，与本地应收（折后 + 优惠券抵扣）比对。
     */
    private function reconcileRenewUpstreamAmount(Invoice $invoice, array $renewResult): void
    {
        $upstreamAmount = trim((string) ($renewResult['upstream_amount'] ?? ''));
        if ($upstreamAmount === '') {
            return;
        }

        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $agentDiscountAmount = (float) ($snapshot['agent_discount_amount'] ?? 0);
        $originalAmount = (float) ($snapshot['original_renew_amount'] ?? 0);
        $localAmount = round((float) $invoice->amount + (float) ($invoice->discount ?? 0), 2);
        $upstream = round((float) $upstreamAmount, 2);

        if ($agentDiscountAmount > 0 && $originalAmount > 0) {
            if (abs($upstream - $originalAmount) <= 0.01) {
                return;
            }

            Log::warning('[服务续费·对账] 上游实扣金额与本地原价不一致（已剔除代理折扣差）', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'local_original_amount' => $originalAmount,
                'local_discounted_amount' => $localAmount,
                'agent_discount_amount' => $agentDiscountAmount,
                'upstream_amount' => $upstream,
            ]);

            return;
        }

        if (abs($upstream - $localAmount) > 0.01) {
            Log::warning('[服务续费·对账] 上游实扣金额与本地应收不一致', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'local_amount' => $localAmount,
                'upstream_amount' => $upstream,
            ]);
        }
    }

    private function markRenewFulfillment(Service $service, Invoice $invoice, string $status, array $payload = []): Service
    {
        $statusPayload = array_merge([
            self::RENEW_FULFILLMENT_STATUS_KEY => $status,
            'renew_invoice_id' => (int) $invoice->id,
            'renew_invoice_no' => (string) $invoice->invoice_no,
        ], $payload);

        $provisionData = $this->serviceProvisionData($service);
        $service->forceFill([
            'provision_data' => array_merge($provisionData, $statusPayload),
        ])->save();
        $updatedService = $service->fresh(['product.supplier']) ?? $service;
        $this->serviceBindingWriter()->syncServiceState($updatedService, $updatedService->product, array_merge($provisionData, $statusPayload));

        $this->syncInvoiceRenewFulfillmentSnapshot($invoice, $status, $statusPayload);

        return $updatedService;
    }

    private function syncInvoiceRenewFulfillmentSnapshot(Invoice $invoice, string $status, array $payload = []): void
    {
        $configSnapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $invoice->forceFill([
            'config_snapshot' => array_merge($configSnapshot, [
                self::RENEW_FULFILLMENT_STATUS_KEY => $status,
            ], $payload),
        ])->save();
    }

    private function recordRenewInvoiceAttempt(
        Service $service,
        ?Product $product,
        Invoice $invoice,
        array $provisionData,
        string $attemptStatus,
        ?string $errorMessage = null,
        array $responseMeta = []
    ): void {
        $this->serviceBindingWriter()->recordProvisionAttempt(
            $service,
            $product,
            $provisionData,
            $attemptStatus,
            $errorMessage,
            $this->filterAttemptMeta([
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'billing_cycle' => (string) ($invoice->billing_cycle ?? ''),
                'source' => (string) ($provisionData['last_renew_source'] ?? ''),
                'trace_id' => (string) ($invoice->trace_id ?? ''),
                'auto_renew' => (int) ($provisionData['initiative_renew'] ?? 0),
            ]),
            $this->filterAttemptMeta(array_merge([
                'renew_invoice_id' => $provisionData['renew_invoice_id'] ?? null,
                'renew_invoice_no' => $provisionData['renew_invoice_no'] ?? null,
                'upstream_invoice_id' => $provisionData['upstream_invoice_id'] ?? null,
                'last_renewed_at' => $provisionData['last_renewed_at'] ?? null,
                'renew_fulfillment_status' => $provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] ?? null,
            ], $responseMeta)),
            self::RENEW_ATTEMPT_ACTION
        );
    }

    private function recordRenewOrderAttempt(
        Service $service,
        ?Product $product,
        Order $order,
        array $provisionData,
        string $attemptStatus,
        ?string $errorMessage = null,
        array $responseMeta = []
    ): void {
        $this->serviceBindingWriter()->recordProvisionAttempt(
            $service,
            $product,
            $provisionData,
            $attemptStatus,
            $errorMessage,
            $this->filterAttemptMeta([
                'order_id' => (int) $order->id,
                'order_no' => (string) $order->order_no,
                'billing_cycle' => (string) ($order->billing_cycle ?? ''),
                'source' => (string) ($provisionData['last_renew_source'] ?? ''),
                'trace_id' => (string) ($order->trace_id ?? ''),
            ]),
            $this->filterAttemptMeta(array_merge([
                'last_renewed_at' => $provisionData['last_renewed_at'] ?? null,
            ], $responseMeta)),
            self::RENEW_ATTEMPT_ACTION
        );
    }

    private function filterAttemptMeta(array $payload): array
    {
        return array_filter($payload, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    private function supportsUpstreamRenew(Service $service, ?Product $product = null): bool
    {
        $id = $this->resolveUpstreamHostId($service);
        if ($id === null) {
            return false;
        }
        $provider = $this->providerResolver->resolveForService($service);

        return (is_int($id) || $provider->supports(ProvidesDirectInvoiceRenewal::class))
            && $provider->supports(ProvidesRenewal::class);
    }

    private function resolveEffectiveProduct(Service $service): ?Product
    {
        $boundProductId = (int) (($this->pluginBindingResolver()->productIdForService($service) ?? 0) ?: 0);
        if ($boundProductId > 0) {
            $boundProduct = Product::query()->with('supplier')->find($boundProductId);
            if ($boundProduct instanceof Product) {
                return $boundProduct;
            }
        }

        $currentProduct = $service->product;
        $provisionData = $this->serviceProvisionData($service);
        $supplierId = (int) (
            ($this->pluginBindingResolver()->supplierIdForService($service) ?? 0)
            ?: ($currentProduct instanceof Product ? ($this->pluginBindingResolver()->supplierIdForProduct($currentProduct) ?? 0) : 0)
        );
        $upstreamProductId = (string) (
            $this->pluginBindingResolver()->upstreamProductIdForService($service)
            ?? ($currentProduct instanceof Product ? $this->pluginBindingResolver()->upstreamProductIdForProduct($currentProduct) : null)
            ?? ($provisionData['upstream_product_id'] ?? '')
        );

        if ($supplierId <= 0 || trim($upstreamProductId) === '') {
            return $currentProduct;
        }

        $boundProductId = $this->pluginBindingResolver()->productIdForSupplierAndUpstreamProduct($supplierId, $upstreamProductId);
        if ($boundProductId !== null) {
            $boundProduct = Product::query()
                ->with('supplier')
                ->whereKey($boundProductId)
                ->where('status', 1)
                ->first();

            if ($boundProduct instanceof Product) {
                return $boundProduct;
            }
        }

        return $currentProduct;
    }

    private function healServiceProductMapping(Service $service): Service
    {
        $matchedProduct = $this->resolveEffectiveProduct($service);

        if (! $matchedProduct instanceof Product || (int) $matchedProduct->id === (int) $service->product_id) {
            return $service;
        }

        $service->forceFill([
            'product_id' => (int) $matchedProduct->id,
        ])->save();

        $service->setRelation('product', $matchedProduct);

        return $service;
    }

    private function resolveUpstreamHostId(Service $service): int|string|null
    {
        $boundHostId = UpstreamInstanceId::normalize($this->pluginBindingResolver()->upstreamServiceIdForService($service));
        if ($boundHostId !== null) {
            return $boundHostId;
        }

        // 绑定投影与 provision_data 口径不一致时，绑定缺失的服务会被误判为「无上游实例」
        // 而静默降级为纯本地续费——本地顺延到期而上游主机不续费，会造成「上游到期停机、
        // 本地仍显示已开通」的状态背离。此处增加 provision_data['upstream_host_id'] 兜底，
        // 保证绑定缺失的服务仍按上游服务续费。
        $provisionData = $this->serviceProvisionData($service);

        return UpstreamInstanceId::normalize($provisionData['upstream_host_id'] ?? null);
    }

    private function resolveProviderKeyForService(Service $service, ?Product $product = null): string
    {
        if ($product instanceof Product) {
            $productKey = $this->providerResolver->resolveForProduct($product)->key();
            if ($productKey !== null && trim($productKey) !== '') {
                return trim($productKey);
            }
        }

        $serviceKey = $this->providerResolver->resolveForService($service)->key();

        return $serviceKey !== null ? trim($serviceKey) : '';
    }

    private function findUserService(User $user, int $serviceId): Service
    {
        return Service::query()
            ->with(['product.supplier', 'order'])
            ->where('user_id', $user->id)
            ->findOrFail($serviceId);
    }

    private function resolveBillingCycleLabel(string $billingCycle, string $fallback = ''): string
    {
        if ($fallback !== '') {
            return $fallback;
        }

        return BillingCycle::label($billingCycle, $billingCycle);
    }

    private function normalizeAmount(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    private function pluginBindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= new PluginBindingResolver;
    }

    private function supplierWithRuntimeCredentials(?Supplier $supplier): ?Supplier
    {
        return $supplier instanceof Supplier
            ? $this->pluginBindingResolver()->supplierWithRuntimeCredentials($supplier)
            : null;
    }

    private function serviceBindingWriter(): ServiceUpstreamBindingWriter
    {
        return $this->serviceBindingWriter ??= app(ServiceUpstreamBindingWriter::class);
    }

    private function suspensionService(): ServiceSuspensionService
    {
        return $this->suspensionService ??= app(ServiceSuspensionService::class);
    }

    private function serviceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->pluginBindingResolver()->serviceProvisionProjection($service, $includeSecrets);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $includeSecrets
            ? $provisionData
            : $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);
    }

    private function extractPayload(array $response): array
    {
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    private function assertUpstreamSuccess(array $response, array $allowedStatuses, string $action, string $providerKey = ''): void
    {
        $status = (int) ($response['status'] ?? $response['code'] ?? $response['status_code'] ?? 200);
        if (in_array($status, $allowedStatuses, true)) {
            return;
        }

        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));
        Log::warning('[上游续费] 返回失败', [
            'action' => $action,
            'status' => $status,
            'message' => SensitiveDataSanitizer::sanitizeText($message),
        ]);

        throw new BusinessException(app(ProviderErrorMapper::class)->toUserMessage($providerKey, $action, $message));
    }

    private function resolveRenewalCapability(Service $service, ?Product $product = null): object
    {
        if ($product instanceof Product) {
            $resolved = $this->providerResolver->resolveForProduct($product);
            if ($resolved->supports(ProvidesRenewal::class)) {
                return $resolved->require(ProvidesRenewal::class, '当前服务未接入可续费的供应商接口');
            }
        }

        return $this->providerResolver
            ->resolveForService($service)
            ->require(ProvidesRenewal::class, '当前服务未接入可续费的供应商接口');
    }

    private function sendUnsuspendNotificationIfNeeded(Service $service, int $previousStatus): void
    {
        $config = $this->settingService->getAutomationConfig();
        if (! $config['expire_unsuspend_notify_enabled']) {
            return;
        }

        if (! in_array($previousStatus, [ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true) || (int) $service->status !== ServiceStatus::ACTIVE) {
            return;
        }

        $service->loadMissing('user:id,email,nickname');
        $email = trim((string) ($service->user?->email ?? ''));
        if ($email === '') {
            return;
        }

        try {
            $this->notificationService->sendTemplateEmail($email, NotificationService::TEMPLATE_SERVICE_RESTORED, [
                'display_name' => (string) ($service->user?->display_name ?? '客户'),
                'service_name' => (string) $service->name,
                'expires_at' => $service->expires_at?->format('Y-m-d H:i:s') ?? '-',
            ]);
        } catch (\Throwable $exception) {
            Log::warning('[服务续费] 恢复通知发送失败', [
                'service_id' => $service->id,
                'email' => $email,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
