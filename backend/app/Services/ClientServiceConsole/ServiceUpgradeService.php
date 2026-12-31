<?php

declare(strict_types=1);

namespace App\Services\ClientServiceConsole;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Exceptions\BusinessException;
use App\Exceptions\UpstreamStockShortageException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\InvoiceRefundResourceGuard;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\ServiceRefundHoldService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductSyncService;
use App\Services\System\OperationLogService;
use App\Services\Upstream\Contracts\ProvidesDirectHostUpgrade;
use App\Services\Upstream\Contracts\ProvidesDirectUpgradeReconciliation;
use App\Services\Upstream\ProviderResolver;
use App\Support\OrderInvoiceNoGenerator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ServiceUpgradeService
{
    private const ORDER_KIND = 'host_upgrade';

    private const UPGRADE_ATTEMPT_ACTION = 'upgrade';

    private readonly PluginBindingResolver $bindingResolver;

    public function __construct(
        private readonly ServiceDetailService $detailService,
        private readonly InvoiceService $invoiceService,
        private readonly OperationLogService $operationLogService,
        ?PluginBindingResolver $bindingResolver = null,
        private ?ServiceUpstreamBindingWriter $serviceBindingWriter = null,
    ) {
        $this->bindingResolver = $bindingResolver ?? new PluginBindingResolver;
    }

    public function previewForUser(User $user, int $serviceId): array
    {
        $service = $this->detailService->findUserService($user, $serviceId, ['product.supplier']);
        [$catalog, $supplier, $hostId, $jwt] = $this->detailService->resolveUpstreamContext($service);

        $response = $catalog instanceof ProvidesDirectHostUpgrade
            ? ['status' => 200, 'data' => $catalog->upgradeOptions($service, $supplier, (string) $hostId)]
            : $catalog->getHostUpgradeOptions($supplier, $hostId, $jwt);
        $this->detailService->assertSuccess($response, '读取产品升降级选项');
        $payload = $this->detailService->extractPayload($response);

        return [
            'service_id' => (int) $service->id,
            'service_name' => (string) $service->name,
            'upstream_host_id' => $hostId,
            'options' => $payload,
        ];
    }

    public function quoteForUser(User $user, int $serviceId, array $selection): array
    {
        $service = $this->detailService->findUserService($user, $serviceId, ['product.supplier']);
        [$catalog, $supplier, $hostId, $jwt] = $this->detailService->resolveUpstreamContext($service);

        $productId = (int) ($selection['product_id'] ?? 0);
        $billingCycle = trim((string) ($selection['billing_cycle'] ?? ''));
        throw_if($productId <= 0, new BusinessException('请选择目标商品', 42200));
        throw_if($billingCycle === '', new BusinessException('请选择目标周期', 42200));

        if ($catalog instanceof ProvidesDirectHostUpgrade) {
            throw_if(trim((string) ($selection['promo_code'] ?? '')) !== '', new BusinessException('当前升级不支持优惠码'));
            $response = ['status' => 200, 'data' => $catalog->quoteUpgrade($service, $supplier, (string) $hostId, $productId, $billingCycle)];
        } else {
            $response = $catalog->previewHostUpgrade($supplier, $hostId, $productId, $billingCycle, $jwt);
        }
        $this->detailService->assertSuccess($response, '预览产品升降级');
        $payload = $this->detailService->extractPayload($response);

        return [
            'service_id' => (int) $service->id,
            'service_name' => (string) $service->name,
            'upstream_host_id' => $hostId,
            'product_id' => $productId,
            'billing_cycle' => $billingCycle,
            'quote' => $payload,
        ];
    }

    public function createInvoiceForUser(User $user, int $serviceId, array $selection, array $context = []): Invoice
    {
        $service = $this->detailService->findUserService($user, $serviceId, ['product.supplier', 'product']);
        $product = $service->product;
        if (! $product instanceof Product) {
            throw new BusinessException('服务关联商品不存在，无法创建升降级账单');
        }

        $quote = $this->quoteForUser($user, $serviceId, $selection);
        $quotePayload = is_array($quote['quote'] ?? null) ? $quote['quote'] : [];
        $rawAmount = (float) ($quotePayload['amount_total'] ?? 0);
        // 差价是负数意味着目标配置更便宜：上游不退差价，账面上也不该出现负金额账单
        // （负金额会被支付链路算成「无需支付」并直接置为已付，等于白送一次降配）
        throw_if($rawAmount < 0, new BusinessException('目标配置低于当前配置，升级不支持退还差价；降级请联系客服处理'));
        $amount = number_format($rawAmount, 2, '.', '');
        $productId = (int) $quote['product_id'];
        $billingCycle = (string) $quote['billing_cycle'];
        $promoCode = trim((string) ($selection['promo_code'] ?? ''));

        $existingInvoice = Invoice::query()
            ->where('user_id', (int) $user->id)
            ->where('service_id', (int) $service->id)
            ->where('type', OrderType::UPGRADE)
            ->where('status', InvoiceStatus::UNPAID)
            ->latest('id')
            ->first();

        if ($existingInvoice instanceof Invoice) {
            $sameKind = (string) data_get($existingInvoice->config_pricing_snapshot ?? [], 'meta.kind', '') === self::ORDER_KIND;
            $sameProduct = (int) data_get($existingInvoice->config_pricing_snapshot ?? [], 'meta.product_id', 0) === $productId;
            $sameCycle = (string) data_get($existingInvoice->config_pricing_snapshot ?? [], 'meta.billing_cycle', '') === $billingCycle;
            $samePromo = (string) data_get($existingInvoice->config_pricing_snapshot ?? [], 'meta.promo_code', '') === $promoCode;
            $sameAmount = round((float) ($existingInvoice->amount ?? 0), 2) === round((float) $amount, 2);

            $sameBinding = ($quotePayload['binding_hash'] ?? null) === data_get($existingInvoice->config_pricing_snapshot, 'meta.quote.binding_hash');
            if ($sameKind && $sameProduct && $sameCycle && $samePromo && $sameAmount && $sameBinding) {
                $this->ensureHostUpgradeOrderForInvoice($existingInvoice);

                return $existingInvoice->fresh(['product', 'service', 'order'])
                    ?? $existingInvoice->loadMissing(['product', 'service', 'order']);
            }

            app(CheckoutService::class)->cancel($existingInvoice, array_merge($context, [
                'actor_type' => (string) ($context['actor_type'] ?? 'system'),
                'actor_user_id' => (int) ($context['actor_user_id'] ?? $user->id),
                'actor_name' => (string) ($context['actor_name'] ?? ($user->email ?? 'system')),
                'reason' => 'host_upgrade_invoice_replaced',
            ]));
        }

        $invoice = DB::transaction(function () use ($service, $product, $context, $quote, $quotePayload, $productId, $billingCycle, $promoCode, $amount) {
            $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($product);
            $productSpecDisplay = (string) ($displayPayload['product_spec_display'] ?? '');

            $invoice = Invoice::query()->create([
                'invoice_no' => Invoice::generateInvoiceNo(),
                'user_id' => (int) $service->user_id,
                'product_id' => (int) $product->id,
                'product_spec_snapshot' => $productSpecDisplay,
                'product_type_snapshot' => (string) $product->product_type,
                'service_id' => (int) $service->id,
                'type' => OrderType::UPGRADE,
                'amount' => $amount,
                'discount' => '0.00',
                'paid_amount' => '0.00',
                'billing_cycle' => $billingCycle,
                'quantity' => 1,
                'config_snapshot' => [
                    'upgrade_product_id' => $productId,
                    'billing_cycle' => $billingCycle,
                ],
                'config_pricing_snapshot' => [
                    'base_amount' => '0.00',
                    'config_amount' => $amount,
                    'setup_fee' => '0.00',
                    'items' => [[
                        'field' => 'upgrade_product_id',
                        'label' => '升降级商品',
                        'value_label' => (string) ($quotePayload['name'] ?? $productId),
                        'amount' => $amount,
                    ]],
                    'meta' => [
                        'kind' => self::ORDER_KIND,
                        'mode' => 'host_upgrade',
                        'product_id' => $productId,
                        'billing_cycle' => $billingCycle,
                        'promo_code' => $promoCode,
                        'upstream_host_id' => $quote['upstream_host_id'] ?? 0,
                        'quote' => $quotePayload,
                    ],
                ],
                'status' => InvoiceStatus::UNPAID,
                'due_date' => now()->addDays(7),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ]);

            $this->invoiceService->syncProjection($invoice);
            $this->createHostUpgradeOrderForInvoice($invoice, $service, $product, $productSpecDisplay);

            return $invoice->load(['product', 'service', 'order']);
        });

        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.host_upgrade.invoice.create', [
            'category' => 'upgrade',
            'summary' => '创建产品升降级账单',
            'amount' => $amount,
            'invoice_id' => (int) $invoice->id,
            'invoice_no' => (string) $invoice->invoice_no,
            'order_id' => (int) ($invoice->order_id ?? 0),
            'target_product_id' => $productId,
            'billing_cycle' => $billingCycle,
            'promo_code' => $promoCode,
        ], $context);

        return $invoice;
    }

    /**
     * 为历史或异常缺失内部 Order 的主机升降级账单恢复履约投影。
     *
     * 正常创建路径在同一事务内已创建 Order；此方法只承担旧未付账单
     * 或支付回调竞争窗口的保护，不能把 invoice-only 语义扩展到其他账单类型。
     */
    public function ensureHostUpgradeOrderForInvoice(Invoice $invoice): ?Order
    {
        if ((string) data_get($invoice->config_pricing_snapshot ?? [], 'meta.kind', '') !== self::ORDER_KIND) {
            return null;
        }

        $invoice->loadMissing(['order', 'service', 'product']);
        if ($invoice->order instanceof Order) {
            return $invoice->order;
        }

        if (! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::PAID], true)) {
            return null;
        }

        $service = $invoice->service;
        if (! $service instanceof Service) {
            $this->logMissingHostUpgradeOrderContext($invoice);

            return null;
        }

        $product = $invoice->product;
        if (! $product instanceof Product) {
            $product = $service->product;
        }

        if (! $product instanceof Product) {
            $this->logMissingHostUpgradeOrderContext($invoice);

            return null;
        }

        return DB::transaction(function () use ($invoice, $service, $product): ?Order {
            $lockedInvoice = Invoice::query()
                ->lockForUpdate()
                ->with('order')
                ->find((int) $invoice->id);

            if (! $lockedInvoice instanceof Invoice) {
                return null;
            }

            if ($lockedInvoice->order instanceof Order) {
                return $lockedInvoice->order;
            }

            if ((string) data_get($lockedInvoice->config_pricing_snapshot ?? [], 'meta.kind', '') !== self::ORDER_KIND
                || ! in_array((int) $lockedInvoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::PAID], true)) {
                return null;
            }

            $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($product);
            $productSpecDisplay = (string) ($lockedInvoice->product_spec_snapshot
                ?: $displayPayload['product_spec_display']);

            return $this->createHostUpgradeOrderForInvoice($lockedInvoice, $service, $product, $productSpecDisplay);
        });
    }

    private function createHostUpgradeOrderForInvoice(
        Invoice $invoice,
        Service $service,
        Product $product,
        string $productSpecDisplay,
    ): Order {
        $orderNo = OrderInvoiceNoGenerator::deriveOrderNoFromInvoiceNo((string) $invoice->invoice_no)
            ?? Order::generateOrderNo();

        $order = Order::query()->create([
            'order_no' => $orderNo,
            'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
            'user_id' => (int) $invoice->user_id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => $productSpecDisplay,
            'product_type_snapshot' => (string) $product->product_type,
            'service_id' => (int) $service->id,
            'type' => OrderType::UPGRADE,
            'amount' => (string) $invoice->amount,
            'discount' => (string) ($invoice->discount ?? '0.00'),
            'paid_amount' => (string) ($invoice->paid_amount ?? '0.00'),
            'billing_cycle' => (string) ($invoice->billing_cycle ?: 'one_time'),
            'quantity' => 1,
            'config_snapshot' => (array) ($invoice->config_snapshot ?? []),
            'config_pricing_snapshot' => (array) ($invoice->config_pricing_snapshot ?? []),
            'coupon_snapshot' => (array) ($invoice->coupon_snapshot ?? []),
            'status' => (int) $invoice->status === InvoiceStatus::PAID ? OrderStatus::PAID : OrderStatus::PENDING,
            'paid_at' => $invoice->paid_at,
            'trace_id' => (string) ($invoice->trace_id ?? ''),
        ]);

        $invoice->forceFill(['order_id' => (int) $order->id])->save();

        return $order;
    }

    private function logMissingHostUpgradeOrderContext(Invoice $invoice): void
    {
        Log::error('[产品升降级] 无法恢复履约订单，账单缺少服务或商品', [
            'invoice_id' => (int) $invoice->id,
            'invoice_no' => (string) $invoice->invoice_no,
            'service_id' => (int) ($invoice->service_id ?? 0),
            'product_id' => (int) ($invoice->product_id ?? 0),
            'trace_id' => (string) ($invoice->trace_id ?? ''),
        ]);
    }

    public function processPaidUpgradeOrder(Order $order): ?Service
    {
        try {
            return Cache::lock("lock:host-upgrade:order:{$order->id}", 300)
                ->block(3, fn () => $this->processPaidUpgradeOrderLocked($order));
        } catch (LockTimeoutException) {
            // 不能返回服务快照当「已履约」：调用方 PaymentService::provisionPaidOrder
            // 拿到返回值后无条件 return true，等于把实际没执行的升级标成完成，
            // 还会清掉 fulfillment_pending，管理员再也看不到待处理。
            // 抛普通业务异常交给队列退避重试；重试时对方若已完成，
            // processPaidUpgradeOrderLocked 里的「订单已完成即幂等边界」会直接返回，
            // 不会重复升降级。
            Log::warning('[产品升降级] 同一订单正被其他进程处理，交给队列重试', [
                'order_id' => (int) $order->id,
                'order_no' => (string) ($order->order_no ?? ''),
            ]);

            throw new BusinessException('该订单的升降级正在其他进程执行，稍后重试');
        }
    }

    private function processPaidUpgradeOrderLocked(Order $order): ?Service
    {
        $order->refresh()->loadMissing(['service.product.supplier']);
        $service = $order->service;
        if (! $service instanceof Service) {
            return null;
        }

        // 已完成的订单是上游操作的幂等边界，不能因重复回调或任务重放再次升降级。
        if ((int) $order->status === OrderStatus::COMPLETED) {
            return $service->fresh(['product.supplier', 'order']) ?? $service;
        }

        $meta = (array) data_get($order->config_pricing_snapshot ?? [], 'meta', []);
        $productId = (int) ($meta['product_id'] ?? 0);
        $billingCycle = trim((string) ($meta['billing_cycle'] ?? ''));
        $promoCode = trim((string) ($meta['promo_code'] ?? ''));

        throw_if($productId <= 0, new BusinessException('升降级订单缺少目标商品', 42200));
        throw_if($billingCycle === '', new BusinessException('升降级订单缺少目标周期', 42200));

        $attemptRequestMeta = $this->upgradeAttemptRequestMeta($order, $productId, $billingCycle, $promoCode);
        [$catalog, $supplier, $hostId, $jwt] = $this->detailService->resolveUpstreamContext($service);
        $resolvedHostId = $hostId;
        $invoiceId = 0;

        try {
            if ($catalog instanceof ProvidesDirectHostUpgrade) {
                Cache::lock("lock:renew:direct:{$service->id}", 120)->block(5, function () use ($catalog, $service, $supplier, $hostId, $order): void {
                    $catalog->fulfillUpgrade($service->refresh(), $supplier, (string) $hostId, $order->refresh());
                });
                $service->refresh()->load('product');
                $hostDetail = [];
            } elseif (is_callable([$catalog, 'purchaseHostUpgrade'])) {
                $purchaseResult = $catalog->purchaseHostUpgrade(
                    $supplier,
                    $hostId,
                    $productId,
                    $billingCycle,
                    $promoCode,
                    $jwt
                );
                $invoiceId = (int) ($purchaseResult['upstream_invoice_id'] ?? 0);
                $hostDetail = is_array($purchaseResult['host_detail'] ?? null) ? $purchaseResult['host_detail'] : [];
            } else {
                $previewResponse = $catalog->previewHostUpgrade($supplier, $hostId, $productId, $billingCycle, $jwt);
                $this->detailService->assertSuccess($previewResponse, '提交产品升降级预览');

                if ($promoCode !== '') {
                    $promoResponse = $catalog->applyHostUpgradePromoCode($supplier, $hostId, $promoCode, $jwt);
                    $this->detailService->assertSuccess($promoResponse, '应用产品升降级优惠码');
                }

                $checkoutResponse = $catalog->checkoutHostUpgrade($supplier, $hostId, $jwt);
                $this->detailService->assertSuccess($checkoutResponse, '生成产品升降级账单');
                $checkoutPayload = $this->detailService->extractPayload($checkoutResponse);
                $invoiceId = (int) ($checkoutPayload['invoiceid'] ?? $checkoutResponse['invoiceid'] ?? 0);
                throw_if($invoiceId <= 0, new BusinessException('上游未返回产品升降级账单 ID', 42200));

                $fundResponse = $catalog->post($supplier, "/v1/invoices/{$invoiceId}/fund", [], $jwt);
                $this->detailService->assertSuccess($fundResponse, '使用供应商余额支付产品升降级账单');

                $detailResponse = $catalog->getHostDetail($supplier, $hostId, $jwt);
                $this->detailService->assertSuccess($detailResponse, '读取产品升降级结果');
                $detailPayload = $this->detailService->extractPayload($detailResponse);
                $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
            }
            if ($hostDetail !== []) {
                $this->detailService->syncServiceFromRemote($service, $hostDetail);
                $service->refresh();
            }

            [$freshService, $provisionData] = DB::transaction(function () use ($service, $order, $invoiceId, $productId, $billingCycle): array {
                $lockedService = Service::query()->lockForUpdate()->findOrFail($service->id);
                // 只合并本次升级允许写入的字段，保留并发写入的资源 marker / checkpoint。
                $provisionData = $this->serviceProvisionData($lockedService);
                $provisionData['last_upgrade_kind'] = self::ORDER_KIND;
                $provisionData['last_upgrade_order_id'] = (int) $order->id;
                $provisionData['last_upgrade_invoice_id'] = $invoiceId;
                $provisionData['last_upgrade_product_id'] = $productId;
                $provisionData['last_upgrade_billing_cycle'] = $billingCycle;
                $provisionData['upgrade_error'] = null;
                $provisionData['last_upgraded_at'] = now()->format('Y-m-d H:i:s');

                $lockedService->forceFill(['provision_data' => $provisionData])->save();
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                $lockedOrder->forceFill(['status' => OrderStatus::COMPLETED])->save();

                return [$lockedService, $provisionData];
            });
            $service = $freshService->fresh(['product.supplier']) ?? $freshService;
            $this->serviceBindingWriter()->syncServiceState($service, $service->product, $provisionData);
            $this->serviceBindingWriter()->recordProvisionAttempt(
                $service,
                $service->product,
                $provisionData,
                'success',
                null,
                $attemptRequestMeta,
                $this->filterAttemptMeta([
                    'upstream_host_id' => $resolvedHostId !== null && $resolvedHostId !== '' ? $resolvedHostId : null,
                    'upstream_invoice_id' => $invoiceId > 0 ? $invoiceId : null,
                    'last_upgraded_at' => $provisionData['last_upgraded_at'] ?? null,
                ]),
                self::UPGRADE_ATTEMPT_ACTION
            );

            $this->operationLogService->writeServiceConsoleLog($service, 'service.console.host_upgrade.purchase', [
                'category' => 'upgrade',
                'summary' => '产品升降级已完成',
                'amount' => (string) number_format((float) ($order->amount ?? 0), 2, '.', ''),
                'order_id' => (int) $order->id,
                'order_no' => (string) $order->order_no,
                'target_product_id' => $productId,
                'billing_cycle' => $billingCycle,
                'promo_code' => $promoCode,
            ], [
                'actor_type' => 'system',
                'actor_user_id' => 0,
                'actor_name' => 'system',
            ]);

            return $service->fresh(['product.supplier', 'order']) ?? $service;
        } catch (\Throwable $exception) {
            // 未取得实例锁说明另一升级正在执行：不是本次失败，绝不能写任何服务状态。
            if ($exception instanceof LockTimeoutException) {
                throw $exception;
            }
            $this->calibrateTargetStockForUpgrade($order, $exception);

            [$freshService, $provisionData] = DB::transaction(function () use ($service, $order, $exception): array {
                $lockedService = Service::query()->lockForUpdate()->findOrFail($service->id);
                // 异常回写前重读当前行，只合并本次失败字段；不得整包覆盖并发 marker/resources/checkpoint。
                $provisionData = $this->serviceProvisionData($lockedService);
                $provisionData['upgrade_error'] = $exception instanceof BusinessException ? $exception->getMessage() : '产品升降级失败，请联系管理员处理';
                $provisionData['last_upgrade_attempt_at'] = now()->format('Y-m-d H:i:s');
                $provisionData['last_upgrade_kind'] = self::ORDER_KIND;

                $lockedService->forceFill(['provision_data' => $provisionData])->save();
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                $lockedOrder->forceFill(['status' => OrderStatus::PROCESSING])->save();

                return [$lockedService, $provisionData];
            });
            $service = $freshService->fresh(['product.supplier']) ?? $freshService;
            $this->serviceBindingWriter()->syncServiceState($service, $service->product, $provisionData);
            $this->serviceBindingWriter()->recordProvisionAttempt(
                $service,
                $service->product,
                $provisionData,
                'failed',
                (string) ($provisionData['upgrade_error'] ?? ''),
                $attemptRequestMeta,
                $this->filterAttemptMeta([
                    'upstream_host_id' => $resolvedHostId !== null && $resolvedHostId !== '' ? $resolvedHostId : null,
                    'upstream_invoice_id' => $invoiceId > 0 ? $invoiceId : null,
                ]),
                self::UPGRADE_ATTEMPT_ACTION
            );

            Log::error('[产品升降级] 上游执行失败', [
                'order_id' => (int) $order->id,
                'order_no' => (string) $order->order_no,
                'service_id' => (int) $service->id,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
            if ($catalog instanceof ProvidesDirectHostUpgrade) {
                throw $exception;
            }

            return $service->fresh(['product.supplier', 'order']) ?? $service;
        }
    }

    /**
     * 升级被上游以「库存不足/已下架」类文案拒绝后的库存校准，与开通链路同款：
     * 快照归零 + 售罄覆盖，阻断假快照继续招单、用户付款后卡升级。
     *
     * 必须校准「目标商品」而不是订单上的商品：升级单的 product_id 是服务当前的
     * 旧商品（账单从当前服务复制而来），目标商品只存在于
     * config_pricing_snapshot.meta.product_id。归零错商品会错杀仍在售的旧商品库存。
     */
    private function calibrateTargetStockForUpgrade(Order $order, \Throwable $exception): void
    {
        if (! $exception instanceof UpstreamStockShortageException) {
            return;
        }

        $targetProductId = (int) data_get($order->config_pricing_snapshot ?? [], 'meta.product_id', 0);

        // meta 缺失时静默跳过：能进入上游购买路径的履约请求已由前置校验保证 meta 有效，
        // 这里的守卫只是防止老数据把无关商品误归零。
        if ($targetProductId <= 0) {
            return;
        }

        app(ProductSyncService::class)->markUpstreamStockShortage($targetProductId);
    }

    private function serviceBindingWriter(): ServiceUpstreamBindingWriter
    {
        return $this->serviceBindingWriter ??= app(ServiceUpstreamBindingWriter::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceProvisionData(Service $service): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->bindingResolver->serviceProvisionProjection($service);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $this->bindingResolver->sanitizeServiceProvisionData($provisionData);
    }

    /**
     * @return array<string, mixed>
     */
    private function upgradeAttemptRequestMeta(Order $order, int $productId, string $billingCycle, string $promoCode): array
    {
        return $this->filterAttemptMeta([
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'kind' => self::ORDER_KIND,
            'target_product_id' => $productId,
            'billing_cycle' => $billingCycle,
            'promo_code' => $promoCode,
            'trace_id' => (string) ($order->trace_id ?? ''),
        ]);
    }

    /**
     * 管理员待核实的直扣升级订单列表（只读，不调用上游）。
     *
     * @return list<array<string, mixed>>
     */
    public function pendingDirectUpgradeReconciliations(int $limit = 100): array
    {
        $limit = max(1, min($limit, 200));
        $orders = Order::query()
            ->where('type', OrderType::UPGRADE)
            ->whereIn('status', [OrderStatus::PAID, OrderStatus::PROCESSING])
            ->with(['invoice', 'service.product.supplier'])
            ->orderByDesc('id')
            ->limit($limit * 3)
            ->get();
        $items = [];
        foreach ($orders as $order) {
            $service = $order->service;
            if (! $service instanceof Service) {
                continue;
            }
            $snapshot = is_array($order->config_snapshot ?? null) ? $order->config_snapshot : [];
            $submitted = trim((string) ($snapshot['direct_upgrade_submitted_at'] ?? ''));
            $pendingId = (int) ($service->provision_data['direct_upgrade_pending'] ?? 0);
            if ($submitted === '' && $pendingId !== (int) $order->id) {
                continue;
            }
            $meta = (array) data_get($order->config_pricing_snapshot ?? [], 'meta', []);
            $targetId = (int) ($meta['product_id'] ?? 0);
            $target = $targetId > 0 ? Product::query()->find($targetId) : null;
            $invoice = $order->invoice;
            $reconcile = is_array($snapshot['direct_upgrade_reconciliation'] ?? null)
                ? $snapshot['direct_upgrade_reconciliation']
                : [];
            $hasCurrentPendingAttempt = $pendingId === (int) $order->id || $submitted !== '';
            $items[] = [
                'order_id' => (int) $order->id,
                'order_no' => (string) $order->order_no,
                'order_status' => (int) $order->status,
                'user_id' => (int) $order->user_id,
                'service_id' => (int) $service->id,
                'service_name' => (string) $service->name,
                'invoice_id' => $invoice instanceof Invoice ? (int) $invoice->id : 0,
                'invoice_no' => $invoice instanceof Invoice ? (string) $invoice->invoice_no : '',
                'invoice_status' => $invoice instanceof Invoice ? (int) $invoice->status : 0,
                'amount' => number_format((float) $order->amount, 2, '.', ''),
                'billing_cycle' => (string) ($meta['billing_cycle'] ?? ''),
                'current_product_id' => (int) $service->product_id,
                'current_product_name' => $this->productDisplayName($service->product),
                'target_product_id' => $targetId,
                'target_product_name' => $target instanceof Product
                    ? (string) ($target->custom_display_name ?: ($target->name ?? ''))
                    : '',
                'upstream_host_id' => $meta['upstream_host_id'] ?? null,
                'submitted_at' => $submitted,
                'pending_service' => $pendingId === (int) $order->id,
                'reconciled' => ! $hasCurrentPendingAttempt && ($reconcile['status'] ?? '') !== ''
                    && ($reconcile['confirmed_at'] ?? '') !== '',
                'reconciliation_status' => $hasCurrentPendingAttempt ? 'pending' : (string) ($reconcile['status'] ?? ''),
            ];
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /**
     * 管理员核实上游已升级成功后人工推进本地订单/服务/发票结果；绝不调用上游升级或扣费。
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function confirmDirectUpgradeSuccess(int $orderId, array $data, array $context = []): array
    {
        throw_if($orderId <= 0, new BusinessException('升级订单编号无效'));
        throw_if(($data['confirm'] ?? false) !== true && filter_var($data['confirm'] ?? false, FILTER_VALIDATE_BOOL) !== true,
            new BusinessException('请明确确认上游已经升级成功'));
        $reason = $this->redactSensitiveText(trim((string) ($data['reason'] ?? '')));
        $upstreamResult = $this->redactSensitiveText(trim((string) ($data['upstream_result'] ?? '')));
        $targetProductId = (int) ($data['target_product_id'] ?? 0);
        $confirmedAmount = trim((string) ($data['confirmed_amount'] ?? ''));
        throw_if($reason === '', new BusinessException('请填写人工核实说明'));
        throw_if($targetProductId <= 0, new BusinessException('请确认升级目标商品'));
        throw_if(! is_numeric($confirmedAmount), new BusinessException('请确认升级金额'));

        $result = Cache::lock("lock:host-upgrade:order:{$orderId}", 60)->block(5, function () use (
            $orderId, $reason, $upstreamResult, $targetProductId, $confirmedAmount, $context
        ): array {
            return DB::transaction(function () use ($orderId, $reason, $upstreamResult, $targetProductId, $confirmedAmount, $context): array {
                $order = Order::query()->lockForUpdate()->findOrFail($orderId);
                $order->loadMissing('invoice');
                $serviceId = (int) ($order->service_id ?? 0);
                throw_if($serviceId <= 0, new BusinessException('升级订单未关联服务'));
                $service = Service::query()->lockForUpdate()->findOrFail($serviceId);
                $service->load(['product.supplier']);
                $meta = (array) data_get($order->config_pricing_snapshot ?? [], 'meta', []);
                $metaProductId = (int) ($meta['product_id'] ?? 0);
                $invoice = $order->invoice;

                throw_if($order->type !== OrderType::UPGRADE || ($meta['kind'] ?? '') !== self::ORDER_KIND,
                    new BusinessException('不是本站主机规格升级订单'));
                throw_if($metaProductId <= 0 || $metaProductId !== $targetProductId
                    || (int) ($meta['quote']['product_id'] ?? 0) !== $metaProductId,
                    new BusinessException('确认的目标商品与升级单不一致'));
                throw_if((string) ($meta['billing_cycle'] ?? '') !== (string) $service->billing_cycle,
                    new BusinessException('升级单计费周期与实例不一致'));
                $orderAmount = number_format((float) $order->amount, 2, '.', '');
                throw_if(number_format((float) $confirmedAmount, 2, '.', '') !== $orderAmount,
                    new BusinessException('确认金额与升级单金额不一致'));

                $holdService = app(ServiceRefundHoldService::class);
                $hold = $holdService->activeHoldForProvision($service, (int) $order->id)
                    ?? $holdService->activeHoldForOrder((int) $order->id)
                    ?? ($invoice instanceof Invoice ? $holdService->activeHoldForInvoice((int) $invoice->id) : null);
                throw_if($hold !== null, new BusinessException('该升级账单存在退款处理中 hold，禁止确认升级成功'));

                // 已本地成功：幂等返回，不重复写状态。
                if ((int) $order->status === OrderStatus::COMPLETED
                    && empty($service->provision_data['direct_upgrade_pending'])
                    && (int) $service->product_id === $metaProductId) {
                    return ['service' => $service->fresh(['product.supplier']), 'order' => $order->fresh(),
                        'invoice' => $invoice, 'idempotent' => true];
                }

                $pendingId = (int) ($service->provision_data['direct_upgrade_pending'] ?? 0);
                $submittedAt = trim((string) ($order->config_snapshot['direct_upgrade_submitted_at'] ?? ''));
                $hasPendingCheckpoint = $pendingId === (int) $order->id && $submittedAt !== '';
                $hasHalfSuccessCheckpoint = $pendingId === 0 && $submittedAt !== ''
                    && (int) $service->product_id === $targetProductId;
                throw_if(! $hasPendingCheckpoint && ! $hasHalfSuccessCheckpoint,
                    new BusinessException('该升级单没有待核实的升级检查点'));
                throw_if(! $invoice instanceof Invoice || (int) $invoice->status !== InvoiceStatus::PAID || ! $invoice->paid_at
                    || $invoice->type !== OrderType::UPGRADE || (int) $invoice->service_id !== (int) $service->id
                    || (int) $invoice->user_id !== (int) $service->user_id
                    || $invoice->paid_amount !== $order->amount || $invoice->amount !== $order->amount
                    || $order->paid_amount !== $order->amount || empty($order->paid_at)
                    || ! in_array((int) $order->status, [OrderStatus::PAID, OrderStatus::PROCESSING], true),
                    new BusinessException('升级支付或账单信息不符，禁止确认成功'));
                $supplierId = $this->bindingResolver->supplierIdForService($service);
                $supplier = $supplierId !== null ? Supplier::query()->find($supplierId) : null;
                $hostId = $this->bindingResolver->upstreamServiceIdForService($service);
                throw_if(! $supplier instanceof Supplier || $hostId === null || trim($hostId) === ''
                    || (string) $hostId !== (string) ($meta['upstream_host_id'] ?? ''),
                    new BusinessException('实例上游绑定与升级单不一致'));
                $provider = app(ProviderResolver::class)->resolveForService($service);
                $capability = $provider->require(ProvidesDirectHostUpgrade::class, '当前供应商不支持直扣升级核实');
                throw_unless($capability instanceof ProvidesDirectUpgradeReconciliation,
                    new BusinessException('当前供应商不支持升级结果人工核实'));
                $runtimeSupplier = $this->bindingResolver->supplierWithRuntimeCredentials($supplier, providerKey: $provider->key());
                $applied = $capability->reconcileDirectUpgradeSuccess($service, $runtimeSupplier, (string) $hostId, $order, [
                    'target_product_id' => $targetProductId,
                    'confirmed_amount' => $orderAmount,
                    'reason' => $reason,
                    'upstream_result' => $upstreamResult,
                ]);

                $service->refresh()->load(['product.supplier']);
                $provisionData = (array) $service->provision_data;
                unset($provisionData['direct_upgrade_pending']);
                $provisionData['last_upgrade_kind'] = self::ORDER_KIND;
                $provisionData['last_upgrade_order_id'] = (int) $order->id;
                $provisionData['last_upgrade_invoice_id'] = (int) $invoice->id;
                $provisionData['last_upgrade_product_id'] = $targetProductId;
                $provisionData['last_upgrade_billing_cycle'] = (string) $service->billing_cycle;
                $provisionData['upgrade_error'] = null;
                $provisionData['last_upgraded_at'] = now()->format('Y-m-d H:i:s');
                $provisionData['direct_upgrade_reconciliation'] = [
                    'status' => 'succeeded', 'confirmed_at' => now()->format('Y-m-d H:i:s'),
                    'operator_id' => (int) ($context['operator_id'] ?? 0), 'reason' => $reason,
                    'upstream_result' => $upstreamResult, 'target_product_id' => $targetProductId,
                    'confirmed_amount' => $orderAmount,
                ];
                $service->forceFill(['provision_data' => $provisionData])->save();

                $orderSnapshot = (array) $order->config_snapshot;
                unset($orderSnapshot['direct_upgrade_submitted_at']);
                $orderSnapshot['direct_upgrade_reconciliation'] = [
                    'status' => 'succeeded', 'confirmed_at' => now()->format('Y-m-d H:i:s'),
                    'operator_id' => (int) ($context['operator_id'] ?? 0), 'reason' => $reason,
                    'upstream_result' => $upstreamResult, 'target_product_id' => $targetProductId,
                    'confirmed_amount' => $orderAmount, 'order_id' => (int) $order->id,
                ];
                $order->forceFill(['status' => OrderStatus::COMPLETED, 'config_snapshot' => $orderSnapshot])->save();
                $invoiceSnapshot = is_array($invoice->config_snapshot) ? $invoice->config_snapshot : [];
                $invoiceSnapshot['direct_upgrade_reconciliation'] = [
                    'status' => 'succeeded', 'confirmed_at' => now()->format('Y-m-d H:i:s'),
                    'order_id' => (int) $order->id, 'operator_id' => (int) ($context['operator_id'] ?? 0),
                    'reason' => $reason, 'upstream_result' => $upstreamResult,
                ];
                $invoice->forceFill(['config_snapshot' => $invoiceSnapshot])->save();
                $this->serviceBindingWriter()->syncServiceState($service, $service->product instanceof Product ? $service->product : null, $provisionData);

                return ['service' => $service->fresh(['product.supplier']), 'order' => $order->fresh(),
                    'invoice' => $invoice->fresh(), 'idempotent' => false, 'applied' => $applied];
            });
        });

        $service = $result['service'];
        $order = $result['order'];
        $invoice = $result['invoice'];
        $applied = is_array($result['applied'] ?? null) ? $result['applied'] : [];
        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.host_upgrade.reconcile_success', [
            'category' => 'upgrade',
            'summary' => '管理员核实升级成功后补齐本地结果',
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'invoice_id' => $invoice instanceof Invoice ? (int) $invoice->id : 0,
            'invoice_no' => $invoice instanceof Invoice ? (string) $invoice->invoice_no : '',
            'target_product_id' => (int) ($applied['product_id'] ?? $data['target_product_id'] ?? 0),
            'amount' => (string) ($applied['amount'] ?? number_format((float) $order->amount, 2, '.', '')),
            'confirmed_amount' => number_format((float) $order->amount, 2, '.', ''),
            'upstream_host_id' => (string) ($order->config_pricing_snapshot['meta']['upstream_host_id'] ?? ''),
            'operator_id' => (int) ($context['operator_id'] ?? 0),
            'reason' => $reason,
            'upstream_result' => $upstreamResult,
            'idempotent' => (bool) ($result['idempotent'] ?? false),
        ], array_replace($context, ['operator_id' => (int) ($context['operator_id'] ?? 0)]));

        return [
            'idempotent' => (bool) ($result['idempotent'] ?? false),
            'status' => 'succeeded',
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'order_status' => (int) $order->status,
            'service_id' => (int) $service->id,
            'service_product_id' => (int) $service->product_id,
            'service_product_name' => $this->productDisplayName($service->product),
            'invoice_id' => $invoice instanceof Invoice ? (int) $invoice->id : 0,
            'invoice_status' => $invoice instanceof Invoice ? (int) $invoice->status : 0,
            'target_product_id' => (int) $service->product_id,
            'amount' => number_format((float) $service->amount, 2, '.', ''),
            'service' => $service,
        ];
    }

    /**
     * 管理员确认上游未执行/可安全判失败后清理待核实检查点；保留已付账单供退款或人工重试。
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function confirmDirectUpgradeFailure(int $orderId, array $data, array $context = []): array
    {
        throw_if($orderId <= 0, new BusinessException('升级订单编号无效'));
        throw_if(($data['confirm'] ?? false) !== true && filter_var($data['confirm'] ?? false, FILTER_VALIDATE_BOOL) !== true,
            new BusinessException('请明确确认上游未执行升级或可安全判失败'));
        $reason = $this->redactSensitiveText(trim((string) ($data['reason'] ?? '')));
        $upstreamResult = $this->redactSensitiveText(trim((string) ($data['upstream_result'] ?? '')));
        throw_if($reason === '', new BusinessException('请填写人工核实说明'));

        $result = Cache::lock("lock:host-upgrade:order:{$orderId}", 60)->block(5, function () use (
            $orderId, $reason, $upstreamResult, $context
        ): array {
            return DB::transaction(function () use ($orderId, $reason, $upstreamResult, $context): array {
                $order = Order::query()->lockForUpdate()->findOrFail($orderId);
                $order->loadMissing('invoice');
                $serviceId = (int) ($order->service_id ?? 0);
                throw_if($serviceId <= 0, new BusinessException('升级订单未关联服务'));
                $service = Service::query()->lockForUpdate()->findOrFail($serviceId);
                $service->load(['product.supplier']);
                $meta = (array) data_get($order->config_pricing_snapshot ?? [], 'meta', []);
                $invoice = $order->invoice;
                $orderSnapshot = (array) $order->config_snapshot;
                throw_if($order->type !== OrderType::UPGRADE || ($meta['kind'] ?? '') !== self::ORDER_KIND,
                    new BusinessException('不是本站主机规格升级订单'));
                $metaProductId = (int) ($meta['product_id'] ?? 0);
                throw_if((int) $order->status === OrderStatus::COMPLETED
                    || ($metaProductId > 0 && (int) $service->product_id === $metaProductId),
                    new BusinessException('升级单已本地成功，不能标记失败，请核对'));
                $reconcile = is_array($orderSnapshot['direct_upgrade_reconciliation'] ?? null)
                    ? $orderSnapshot['direct_upgrade_reconciliation']
                    : [];
                $pendingId = (int) ($service->provision_data['direct_upgrade_pending'] ?? 0);
                $submittedAt = trim((string) ($orderSnapshot['direct_upgrade_submitted_at'] ?? ''));

                if (($reconcile['status'] ?? '') === 'failed' && $pendingId === 0 && $submittedAt === '') {
                    return ['service' => $service->fresh(['product.supplier']), 'order' => $order->fresh(),
                        'invoice' => $invoice, 'idempotent' => true];
                }
                throw_if($pendingId !== (int) $order->id || $submittedAt === '',
                    new BusinessException('该升级单没有待核实的升级检查点'));
                throw_if(! $invoice instanceof Invoice || (int) $invoice->status !== InvoiceStatus::PAID || ! $invoice->paid_at
                    || $invoice->type !== OrderType::UPGRADE || (int) $invoice->service_id !== (int) $service->id
                    || (int) $invoice->user_id !== (int) $service->user_id
                    || $invoice->paid_amount !== $order->amount || $invoice->amount !== $order->amount
                    || $order->paid_amount !== $order->amount || empty($order->paid_at),
                    new BusinessException('升级支付或账单信息不符，禁止标记失败'));

                $serviceData = (array) $service->provision_data;
                unset($serviceData['direct_upgrade_pending']);
                $serviceData['upgrade_error'] = '管理员已核实上游未执行升级：'.$reason;
                $serviceData['last_upgrade_attempt_at'] = now()->format('Y-m-d H:i:s');
                $serviceData['last_upgrade_kind'] = self::ORDER_KIND;
                $serviceData['direct_upgrade_reconciliation'] = [
                    'status' => 'failed', 'confirmed_at' => now()->format('Y-m-d H:i:s'),
                    'operator_id' => (int) ($context['operator_id'] ?? 0), 'reason' => $reason,
                    'upstream_result' => $upstreamResult,
                ];
                $service->forceFill(['provision_data' => $serviceData])->save();
                unset($orderSnapshot['direct_upgrade_submitted_at']);
                $orderSnapshot['direct_upgrade_reconciliation'] = [
                    'status' => 'failed', 'confirmed_at' => now()->format('Y-m-d H:i:s'),
                    'operator_id' => (int) ($context['operator_id'] ?? 0), 'reason' => $reason,
                    'upstream_result' => $upstreamResult, 'order_id' => (int) $order->id,
                ];
                $order->forceFill(['status' => OrderStatus::PAID, 'config_snapshot' => $orderSnapshot])->save();
                $invoiceSnapshot = is_array($invoice->config_snapshot) ? $invoice->config_snapshot : [];
                $invoiceSnapshot['direct_upgrade_reconciliation'] = [
                    'status' => 'failed', 'confirmed_at' => now()->format('Y-m-d H:i:s'),
                    'order_id' => (int) $order->id, 'operator_id' => (int) ($context['operator_id'] ?? 0),
                    'reason' => $reason, 'upstream_result' => $upstreamResult,
                ];
                $invoice->forceFill(['config_snapshot' => $invoiceSnapshot])->save();

                return ['service' => $service->fresh(['product.supplier']), 'order' => $order->fresh(),
                    'invoice' => $invoice->fresh(), 'idempotent' => false];
            });
        });

        $service = $result['service'];
        $order = $result['order'];
        $invoice = $result['invoice'];
        $refundableInvoice = $invoice instanceof Invoice
            && app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh()) === null;
        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.host_upgrade.reconcile_failed', [
            'category' => 'upgrade',
            'summary' => '管理员核实升级失败后清理检查点',
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'invoice_id' => $invoice instanceof Invoice ? (int) $invoice->id : 0,
            'invoice_no' => $invoice instanceof Invoice ? (string) $invoice->invoice_no : '',
            'amount' => number_format((float) $order->amount, 2, '.', ''),
            'operator_id' => (int) ($context['operator_id'] ?? 0),
            'reason' => $reason,
            'upstream_result' => $upstreamResult,
            'idempotent' => (bool) ($result['idempotent'] ?? false),
        ], $context);

        return [
            'idempotent' => (bool) ($result['idempotent'] ?? false),
            'status' => 'failed',
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'order_status' => (int) $order->status,
            'service_id' => (int) $service->id,
            'service_product_id' => (int) $service->product_id,
            'invoice_id' => $invoice instanceof Invoice ? (int) $invoice->id : 0,
            'invoice_status' => $invoice instanceof Invoice ? (int) $invoice->status : 0,
            'retryable' => true,
            'refundable_invoice' => $refundableInvoice,
            'service' => $service,
        ];
    }

    private function productDisplayName(?object $product): string
    {
        return $product instanceof Product
            ? (string) ($product->custom_display_name ?: ($product->name ?? ''))
            : '';
    }

    /** 人工核实自由文本进审计/证据快照前，基本脱敏密码、token、secret 等值。 */
    private function redactSensitiveText(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = preg_replace_callback(
            '/(?i)(["\']?)(password|passwd|pwd|token|access[_-]?token|refresh[_-]?token|secret|client[_-]?secret|api[_-]?key|apikey|authorization)\1(\s*[:=]\s*)("[^"]*"|\'[^\']*\'|Bearer\s+[^\s,;&]+|[^\s,;&]+)/',
            static fn (array $matches): string => $matches[1].$matches[2].$matches[1].$matches[3].'[REDACTED]',
            $text
        ) ?? $text;
        $text = preg_replace('/(?i)\bBearer\s+[A-Za-z0-9._~+\/-]+=*/', 'Bearer [REDACTED]', $text) ?? $text;

        return $text;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function filterAttemptMeta(array $payload): array
    {
        return array_filter($payload, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }
}
