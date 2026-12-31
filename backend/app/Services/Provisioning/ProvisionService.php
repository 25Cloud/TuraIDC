<?php

namespace App\Services\Provisioning;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Exceptions\RefundHoldException;
use App\Exceptions\UpstreamStockShortageException;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Jobs\ServiceConsoleSyncJob;
use App\Jobs\SyncSupplierBalanceJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\SupplierBalanceLog;
use App\Services\Finance\ServiceRefundHoldService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\Integrations\Support\ProviderErrorMapper;
use App\Services\ProductCatalog\ProductSyncService;
use App\Services\Supplier\SupplierBalanceService;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\Contracts\ProvidesOrderProvisioning;
use App\Services\Upstream\Contracts\ProvidesProvisioning;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use App\Services\ZjmfUpstream\LocalProxyRuntime;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use App\Support\ManualServiceStatusOverride;
use App\Support\ProductConfigOptionPresenter;
use App\Support\ProductProvisionHostname;
use App\Support\SensitiveDataSanitizer;
use App\Support\ServiceHostname;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProvisionService
{
    private const RANGE_TYPES = [4, 7, 9, 11, 14, 15, 16, 17, 18, 19];

    private const OS_TYPES = [5];

    private const TYPE_FIELD_MAP = [
        4 => 'ip_num',
        5 => 'os',
        6 => 'cpu',
        7 => 'cpu',
        8 => 'memory',
        9 => 'memory',
        10 => 'bw',
        11 => 'bw',
        12 => 'area',
        13 => 'system_disk_size',
        14 => 'system_disk_size',
        16 => 'cpu',
        17 => 'memory',
        18 => 'bw',
        19 => 'system_disk_size',
    ];

    private ?ServiceUpstreamBindingWriter $serviceBindingWriter = null;

    public function __construct(
        private ProviderResolver $providerResolver,
        private SettingService $settingService,
        private ?PluginBindingResolver $bindingResolver = null,
        private ?ProductSyncService $productSyncService = null,
    ) {}

    public function processPaidOrder(Order $order): ?Service
    {
        $order->loadMissing(['product.supplier', 'user', 'service']);

        if (! $order->exists || $order->type !== 'new' || ! $order->product) {
            return null;
        }

        $downstream = DownstreamOrderIdentity::isPurchaseOrder($order);
        $downstreamInvoice = null;
        if ($downstream) {
            $downstreamInvoice = Invoice::query()->where('order_id', $order->id)->where('user_id', $order->user_id)
                ->where(fn ($query) => $query->where('idempotency_key', 'like', 'zjmf10:n%')
                    ->orWhere('idempotency_key', 'like', 'zjmf10:l%'))->first();
            if (! $downstreamInvoice instanceof Invoice
                || ! DownstreamOrderIdentity::isPurchaseInvoice($downstreamInvoice)
                || (int) $downstreamInvoice->status !== InvoiceStatus::PAID
                || ! in_array((int) $order->status, [OrderStatus::PAID, OrderStatus::PROCESSING, OrderStatus::COMPLETED], true)
                || ! $order->service_id || (int) $downstreamInvoice->service_id !== (int) $order->service_id) {
                throw new ProvisionRetryNotAllowedException('原购买账单尚未支付或预留主机与原订单不一致，不能开通');
            }
        }

        $service = $this->ensureLocalService($order);
        $this->assertNoRefundHold($order, $service);

        // V10 的支付重放只能沿用原实例。失败留给人工核对，已有主机由状态同步完成订单。
        if ($downstream) {
            if ((int) $service->invoice_id !== (int) $downstreamInvoice->id) {
                throw new ProvisionRetryNotAllowedException('预留主机与原订单不一致，禁止再次开通');
            }
            if ((int) $order->status === OrderStatus::COMPLETED
                || in_array((int) $service->status, [ServiceStatus::CANCELLED, ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true)) {
                return $service;
            }
            if ((int) $service->status === ServiceStatus::PENDING) {
                $state = $service->provision_data;
                throw_if(! empty($state['provision_error']), new ProvisionRetryNotAllowedException('下游原订单开通失败，请核实主控结果'));
                if (! empty($state['last_provisioned_at']) && $this->resolveServiceUpstreamServiceId($service) !== null) {
                    return $service;
                }
            }
        }

        $manualOverride = $this->manualStatusOverrideFor($service);
        if ($manualOverride !== null && $manualOverride['status'] === ServiceStatus::CANCELLED) {
            // 管理员已手工取消：不再对该实例自动开通或完成订单，等待人工核对/清除覆盖。
            return $service;
        }

        // 管理员手动开通的服务在建单时就已就绪，事后付款只需完成订单，
        // 不能因为商品非自动开通就把已激活的服务打回待开通。
        if ($this->isAdminManualOrder($order) && $service->status !== ServiceStatus::PENDING) {
            $order->forceFill([
                'service_id' => $service->id,
                'status' => OrderStatus::COMPLETED,
                'service_snapshot' => $this->buildServiceSnapshot($service),
            ])->save();

            return $service;
        }

        $orderProduct = $order->product;
        if (! $orderProduct instanceof Product || ! $this->shouldAutoProvision(
            $orderProduct,
            ! ($downstreamInvoice instanceof Invoice && DownstreamOrderIdentity::isLocalPurchase($downstreamInvoice)),
        )) {
            $this->markPending($order, $service, '待人工开通');

            return $service;
        }

        if ($service->status === ServiceStatus::ACTIVE && $this->resolveServiceUpstreamServiceId($service) !== null) {
            $order->forceFill([
                'service_id' => $service->id,
                'status' => OrderStatus::COMPLETED,
                'service_snapshot' => $this->buildServiceSnapshot($service),
            ])->save();

            return $service;
        }

        $this->assertNoUnresolvedUpstreamProvisionInvoice($service);

        return $this->submitUpstreamProvision($order, $service);
    }

    /**
     * 基于账单直接开通（无订单场景的过渡桥接）
     * 优先尝试从 invoice->order 委托，若无 order 则用 invoice 自带字段构造上下文。
     */
    public function processPaidInvoice(Invoice $invoice): ?Service
    {
        $invoice->loadMissing(['order.product.supplier', 'order.user', 'order.service', 'product.supplier']);

        if ($invoice->order) {
            return $this->processPaidOrder($invoice->order);
        }

        if (! $invoice->product_id || (string) ($invoice->type ?? '') !== 'normal') {
            return null;
        }

        $product = $invoice->product;
        if (! $product) {
            return null;
        }

        Log::info('[自动开通] 基于账单开通（无关联订单）', [
            'invoice_id' => $invoice->id,
            'invoice_no' => $invoice->invoice_no,
            'product_id' => $product->id,
        ]);

        // 服务金额记录续费原价（未打代理折扣、未减优惠券）：续费计价会在此之上再叠加
        // 代理折扣与优惠券，写入实付额会导致代理用户每轮续费被二次叠加折扣。
        $renewBaseAmount = Service::resolveRenewBaseAmount(
            $invoice->amount,
            $invoice->discount ?? 0,
            is_array($invoice->config_pricing_snapshot ?? null) ? $invoice->config_pricing_snapshot : []
        );

        $service = Service::create([
            'user_id' => $invoice->user_id,
            'product_id' => $invoice->product_id,
            'name' => $invoice->display_product_name ?: '未命名服务',
            'domain' => '',
            'billing_cycle' => (string) ($invoice->billing_cycle ?? ''),
            'amount' => $renewBaseAmount,
            'locked_pricing' => Service::buildDefaultRenewPricing(
                is_array($product->pricing ?? null) ? $product->pricing : [],
                (string) ($invoice->billing_cycle ?? ''),
                $renewBaseAmount
            ),
            'status' => ServiceStatus::PENDING,
            'auto_renew' => 0,
            'provision_data' => [
                'created_from_invoice' => $invoice->invoice_no,
            ],
        ]);

        $invoice->forceFill(['service_id' => $service->id])->save();

        return $service;
    }

    public function retryFailedProvision(Order $order): Service
    {
        $order->loadMissing(['product.supplier', 'user', 'service']);

        $orderProduct = $order->product;
        if (! $order->exists || $order->type !== 'new' || ! $orderProduct instanceof Product) {
            throw new BusinessException('订单未关联可自动开通商品，无法重新提交上游购买');
        }

        $service = $this->ensureLocalService($order);
        if (! $this->shouldAutoProvision($orderProduct)) {
            throw new BusinessException('当前商品未接入自动开通上游，无法重新提交上游购买');
        }

        if ($service->status === ServiceStatus::ACTIVE && $this->resolveServiceUpstreamServiceId($service) !== null) {
            return $service;
        }

        // prepare 会清 provision_error 等开通标记，必须放到共享订单锁内、重读并复核 hold 后再做；
        // 否则 hold 命中前已经改了服务，孤儿单会被误认为已处理。
        return $this->submitUpstreamProvision($order, $service, true, prepareRetry: true);
    }

    public function retryFailedProvisionByInvoice(Invoice $invoice): Service
    {
        $invoice->loadMissing(['order', 'service']);

        if ($invoice->order instanceof Order) {
            return $this->retryFailedProvision($invoice->order);
        }

        throw new BusinessException('账单未关联订单，暂不支持重新提交上游开通');
    }

    /**
     * 管理员主动发起的上游开通（不检查 auto_setup，直接走完整购物车流程）
     */
    public function adminInitiatedProvision(Order $order): Service
    {
        $order->loadMissing(['product.supplier', 'user', 'service']);

        if (! $order->exists || ! $order->product) {
            throw new BusinessException('订单未关联商品，无法发起上游开通');
        }

        if (! $this->resolveProductSupplier($order->product) instanceof Supplier) {
            throw new BusinessException('当前商品未配置供应商，无法发起上游开通');
        }

        $service = $this->ensureLocalService($order);
        $this->assertNoRefundHold($order, $service);

        // 已经有上游实例标识（绑定或上次回填）就绝不再下一单：管理员手滑点两下也不该多买一台。
        throw_if(
            $this->resolveServiceUpstreamServiceId($service) !== null,
            new BusinessException('该服务已有上游实例，无需重复开通；如需同步状态请使用「刷新状态」')
        );

        $this->assertNoUnresolvedUpstreamProvisionInvoice($service);

        return $this->submitUpstreamProvision($order, $service, true);
    }

    /**
     * 同一订单的上游开通串行化。
     *
     * 队列履约（ProcessPaidOrderFulfillmentJob 的 WithoutOverlapping）、管理员手动「重新开通」、
     * 同步履约三条通道互相不认识：可能同时读到 upstream_host_id 为空、同时通过方法体内的
     * 幂等回查，然后先后 checkout——先到者落库 upstream_invoice_id/host_id，后到者不再复查
     * 就会再下一单，上游多出账单、平台二次扣供应商余额。
     *
     * 这里在进入开通逻辑前按订单加一把串行锁：后到者等待前到者跑完，再执行方法体时方法体
     * 开头的幂等回查就能看到已落库的上游实例并直接复用。锁不改变任何既有判断逻辑，
     * 单通道重试场景下没有竞争，语义与改动前一致。
     */
    private function submitUpstreamProvision(
        Order $order,
        Service $service,
        bool $throwOnFailure = false,
        bool $prepareRetry = false,
    ): Service {
        $run = function () use ($order, $service, $throwOnFailure, $prepareRetry): Service {
            $freshOrder = Order::query()->find((int) $order->id) ?? $order;
            $freshService = Service::query()->find((int) $service->id) ?? $service;
            if ($prepareRetry) {
                $this->assertNoRefundHold($freshOrder, $freshService);
                $this->assertNoUnresolvedUpstreamProvisionInvoice($freshService);
                $this->prepareServiceForProvisionRetry($freshOrder, $freshService);
                $freshService = $freshService->fresh() ?? $freshService;
            }

            return $this->submitUpstreamProvisionUnlocked($freshOrder, $freshService, $throwOnFailure);
        };

        // 未落库订单没有稳定锁键（部分过渡链路的内存模型），直接走原逻辑
        if (! $order->exists || (int) $order->id <= 0) {
            return $run();
        }

        $lockKey = "lock:order-provision:{$order->id}";

        return Cache::lock($lockKey, $this->supplierCartLockTtl())->block(
            $this->provisionSerializationWaitSeconds(),
            $run
        );
    }

    /**
     * 等待另一条通道跑完开通的上限（秒）。上游 checkout 通常数秒内返回，取 15 秒既能让
     * 后到者复用结果，又不会让请求无限挂着——超时会抛 LockTimeoutException，由上层转 500。
     */
    private function provisionSerializationWaitSeconds(): int
    {
        return 15;
    }

    private function submitUpstreamProvisionUnlocked(Order $order, Service $service, bool $throwOnFailure = false): Service
    {
        // 已持有订单开通串行锁，出站前以当前数据库 hold 为最终闸门。
        $this->assertNoRefundHold($order, $service);
        $this->markPending($order, $service);
        $providerKey = $this->resolveProviderKeyForProduct($order->product);

        try {
            $result = $this->provisionViaUpstream($order, $service);
            // 插件路径（ProvidesOrderProvisioning）的返回结构没有强制契约，缺键直接下标
            // 会触发 Undefined array key 警告并被转成 ErrorException；它不属于
            // ProvisionRetryNotAllowedException，队列会照常走满 $tries=3 重试，
            // 等于对上游重复下单。所以这里结构化取值一律带兜底。
            $hostDetail = is_array($result['host_detail'] ?? null) ? $result['host_detail'] : [];
            $requestedHost = (string) ($result['requested_host'] ?? '');
            $serviceStatus = $this->resolveServiceStatusFromUpstream($hostDetail);
            $markerService = $this->freshServiceOrSelf($service);
            $override = ManualServiceStatusOverride::forService($markerService);

            $provisionData = array_merge($this->latestServiceProvisionData($service), [
                'provider_key' => $providerKey,
                'supplier_id' => $this->resolveProductSupplierId($order->product),
                'requested_host' => $requestedHost !== '' ? $requestedHost : null,
                'upstream_invoice_id' => $result['upstream_invoice_id'] ?? null,
                'upstream_host_id' => $result['upstream_host_id'] ?? null,
                'upstream_host_ids' => $result['upstream_host_ids'] ?? null,
                'downstream_id' => $result['downstream_id'] ?? null,
                'upstream_product_id' => $result['upstream_product_id'] ?? $this->resolveUpstreamProductId($order->product),
                ...(isset($result['product_upstream_binding_id']) ? ['product_upstream_binding_id' => (int) $result['product_upstream_binding_id']] : []),
                'upstream_product_name' => trim((string) ($hostDetail['product_name'] ?? '')),
                'upstream_status' => (string) ($hostDetail['domainstatus'] ?? ''),
                'dedicated_ip' => (string) ($hostDetail['dedicatedip'] ?? ''),
                'assigned_ips' => is_array($hostDetail['assignedips'] ?? null) ? $hostDetail['assignedips'] : [],
                'host_config_option' => is_array($hostDetail['config_option'] ?? null) ? $hostDetail['config_option'] : [],
                'os' => (string) ($hostDetail['os'] ?? ''),
                'connection_secret' => $this->encryptConnectionCache([
                    'hostname' => (string) ($hostDetail['domain'] ?? $requestedHost),
                    'username' => (string) ($hostDetail['username'] ?? ''),
                    'password' => (string) ($hostDetail['password'] ?? ''),
                    'port' => (int) (($hostDetail['port'] ?? 0) ?: 0),
                    'internal_ip' => (string) ($hostDetail['internalip'] ?? $hostDetail['privateip'] ?? ''),
                ]),
                'connection_cached_at' => now()->format('Y-m-d H:i:s'),
                'last_provisioned_at' => now()->format('Y-m-d H:i:s'),
                'provision_error' => null,
            ]);
            $provisionData = ManualServiceStatusOverride::keepLegacyMarker($provisionData, $markerService);
            $persistedProvisionData = $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);
            $resolvedServiceStatus = ManualServiceStatusOverride::resolveStatus($override, $serviceStatus);
            $resolvedSuspendedReason = ManualServiceStatusOverride::resolveSuspendedReason($override, null);

            $service->forceFill([
                'status' => $resolvedServiceStatus,
                'name' => (string) ($service->name ?: $order->display_product_name ?: $order->product?->name ?: '未命名服务'),
                'domain' => (string) ($hostDetail['domain'] ?? $requestedHost),
                'expires_at' => $serviceStatus === ServiceStatus::PENDING && empty($hostDetail['nextduedate'])
                    && is_string($result['upstream_host_id'] ?? null) && ! ctype_digit($result['upstream_host_id'])
                    ? $service->expires_at
                    : $this->resolveServiceExpiry($hostDetail, $order),
                'suspended_reason' => $resolvedSuspendedReason,
                'provision_data' => $persistedProvisionData,
            ])->save();
            $this->serviceBindingWriter()->recordProvisionAttempt(
                $service,
                $order->product,
                $provisionData,
                'success',
                null,
                [
                    'order_id' => (int) $order->id,
                    'order_no' => (string) $order->order_no,
                    'supplier_id' => $this->resolveProductSupplierId($order->product),
                    'upstream_product_id' => $this->resolveUpstreamProductId($order->product),
                    'requested_host' => $result['requested_host'] ?? null,
                ],
                [
                    'upstream_invoice_id' => $result['upstream_invoice_id'] ?? null,
                    'upstream_host_id' => $result['upstream_host_id'] ?? null,
                    'upstream_host_ids' => $result['upstream_host_ids'] ?? null,
                ]
            );

            $order->forceFill([
                'service_id' => $service->id,
                'status' => $resolvedServiceStatus === ServiceStatus::ACTIVE ? OrderStatus::COMPLETED : OrderStatus::PROCESSING,
                'service_snapshot' => $this->buildServiceSnapshot($service),
            ])->save();

            // 开通成功：清掉账单上的「已付未履约」标记，否则财务会把它当成待退款单。
            $this->clearInvoiceRequiresRefundFlag($order);

            $this->dispatchPendingMofangStatusCheck($service, $provisionData);

            // 开通成功后刷新该上游余额：开通才是真正扣减上游余额的动作，此刻拉取
            // 才能拿到消耗后的真实值。异步进行，不拖慢开通链路，失败也不影响开通结果。
            $this->dispatchSupplierBalanceSync($order->product, (int) $order->id);

            // 同步状态给魔方财务下游（若该服务登记过回推目标）。同样异步旁路：
            // 下游仍可主动 host/header 兜底，推送失败不得影响开通结果。
            PushServiceToZjmfDownstreamJob::dispatch(
                (int) $service->id,
                ZjmfDownstreamPushService::TYPE_CREATE
            );

            return $service;
        } catch (\Throwable $exception) {
            $message = $exception instanceof BusinessException
                ? $exception->getMessage()
                : '上游开通失败，请检查供应商配置或日志';

            // 失败回写取数据库最新值：驱动在失败前可能已经落过检查点
            // （upstream_invoice_id / upstream_host_id / downstream_token），
            // 用调用方手里的旧快照整段覆盖会把它们抹掉，重试就只能重开一单。
            $provisionData = array_merge($this->latestServiceProvisionData($service), [
                'provider_key' => $providerKey,
                'supplier_id' => $this->resolveProductSupplierId($order->product),
                'upstream_product_id' => $this->resolveUpstreamProductId($order->product),
                'last_provision_attempt_at' => now()->format('Y-m-d H:i:s'),
                'provision_error' => $message,
            ]);
            $markerService = $this->freshServiceOrSelf($service);
            $override = ManualServiceStatusOverride::forService($markerService);
            $provisionData = ManualServiceStatusOverride::keepLegacyMarker($provisionData, $markerService);
            $persistedProvisionData = $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);
            $resolvedServiceStatus = ManualServiceStatusOverride::resolveStatus($override, ServiceStatus::PENDING);
            $resolvedSuspendedReason = ManualServiceStatusOverride::resolveSuspendedReason($override, mb_substr($message, 0, 200));
            $service->forceFill([
                'status' => $resolvedServiceStatus,
                'suspended_reason' => $resolvedSuspendedReason,
                'provision_data' => $persistedProvisionData,
            ])->save();
            $this->serviceBindingWriter()->recordProvisionAttempt(
                $service,
                $order->product,
                $provisionData,
                'failed',
                $message,
                [
                    'order_id' => (int) $order->id,
                    'order_no' => (string) $order->order_no,
                    'supplier_id' => $this->resolveProductSupplierId($order->product),
                    'upstream_product_id' => $this->resolveUpstreamProductId($order->product),
                ]
            );

            $order->forceFill([
                'service_id' => $service->id,
                'status' => OrderStatus::PROCESSING,
                'service_snapshot' => $this->buildServiceSnapshot($service),
            ])->save();

            Log::error('[自动开通] 支付后上游开通失败', [
                'order_id' => $order->id,
                'order_no' => $order->order_no,
                'service_id' => $service->id,
                'supplier_id' => $this->resolveProductSupplierId($order->product),
                'upstream_product_id' => $this->resolveUpstreamProductId($order->product),
                'message' => $message,
                // 非 BusinessException（Undefined array key、TypeError 等）的用户可见文案
                // 是固定兜底句，原始原因只在异常里。不记 raw_message 时，线上跑了多少轮
                // 都看不出开通到底为什么失败——上面那条缺键告警就是这么被藏起来的。
                'raw_message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            $this->notifyIfUpstreamBalanceInsufficient($order, $message);

            if ($throwOnFailure) {
                throw $exception instanceof BusinessException
                    ? $exception
                    : new BusinessException($message);
            }

            return $service;
        }
    }

    /**
     * 主控已创建实例但尚未给出明确状态时，稍后只读复查已有实例，避免等待全量状态同步。
     *
     * @param  array<string, mixed>  $provisionData
     */
    private function dispatchPendingMofangStatusCheck(Service $service, array $provisionData): void
    {
        $hostId = (int) ($provisionData['upstream_host_id'] ?? 0);
        $providerKey = trim((string) ($provisionData['provider_key'] ?? ''));
        $supplierId = (int) ($provisionData['supplier_id'] ?? 0);
        if ((int) $service->status !== ServiceStatus::PENDING
            || $providerKey !== ProviderKey::MOFANG_CLOUD_API
            || $hostId <= 0
            || $supplierId <= 0) {
            return;
        }

        try {
            $supplierPluginBindingId = $this->resolvePendingSupplierPluginBindingId($service, $providerKey, $hostId);
            $pending = [
                'host_id' => $hostId,
                'provider_key' => $providerKey,
                'supplier_id' => $supplierId,
                'supplier_plugin_binding_id' => $supplierPluginBindingId,
            ];
            $service->loadMissing('order.invoice');
            $pendingOrder = $service->order;
            $invoice = $pendingOrder instanceof Order ? $pendingOrder->invoice : null;
            if ($invoice instanceof Invoice && DownstreamOrderIdentity::isLocalPurchase($invoice)) {
                $pending['local_scope'] = app(LocalProxyRuntime::class)->provisioningScope($service);
            }
            ServiceConsoleSyncJob::dispatch((int) $service->id, (int) $service->user_id, array_filter(
                $pending,
                static fn (mixed $value): bool => $value !== null,
            ))->delay(now()->addMinute());
        } catch (\Throwable $exception) {
            Log::warning('[自动开通] 无法派发实例状态复查，等待定时同步', [
                'service_id' => (int) $service->id,
                'upstream_host_id' => $hostId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function resolvePendingSupplierPluginBindingId(Service $service, string $providerKey, int $hostId): ?int
    {
        try {
            $binding = DB::table('service_upstream_bindings')
                ->where('service_id', (int) $service->id)
                ->where('provider_key', $providerKey)
                ->where('upstream_service_id', (string) $hostId)
                ->orderByDesc('id')
                ->first(['supplier_plugin_binding_id']);
            $bindingId = (int) ($binding->supplier_plugin_binding_id ?? 0);

            return $bindingId > 0 ? $bindingId : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 开通成功后清掉账单上的 requires_refund 标记。
     *
     * 履约失败时会给已付账单打这个标记供人工核实退款；但如果管理员随后手动开通成功，
     * 标记还留着，财务就会把一台正常在跑的机器当成「已付未开通」去退款。
     */
    private function clearInvoiceRequiresRefundFlag(Order $order): void
    {
        try {
            $invoice = $order->invoice()->first();

            if (! $invoice instanceof Invoice) {
                return;
            }

            $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
            if (empty($snapshot['requires_refund'])) {
                return;
            }

            unset($snapshot['requires_refund']);
            $snapshot['requires_refund_cleared_at'] = now()->toDateTimeString();

            $invoice->forceFill(['config_snapshot' => $snapshot])->saveQuietly();

            Log::info('[自动开通] 服务已开通成功，清除账单的待退款标记', [
                'order_id' => (int) $order->id,
                'invoice_id' => (int) $invoice->id,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('[自动开通] 清除待退款标记失败', [
                'order_id' => (int) $order->id,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * 仅从 V10 结算事务调用。预留本地编号时不能查询主控、启动计费或提交开通。
     */
    public function reserveDownstreamService(Invoice $invoice, Product $product): Service
    {
        $order = $invoice->order()->where('user_id', $invoice->user_id)->where('product_id', $product->id)
            ->where('type', 'new')->where('status', OrderStatus::PENDING)->whereNull('service_id')->lockForUpdate()->first();
        if (! $order instanceof Order || ! DownstreamOrderIdentity::isPurchaseInvoice($invoice)
            || (int) $invoice->product_id !== (int) $product->id || $invoice->service_id
            || ! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)
            || $order->paid_at !== null || $invoice->paid_at !== null
            || (int) $order->quantity !== 1 || (int) $invoice->quantity !== 1
            || Service::withTrashed()->where(fn ($query) => $query->where('order_id', $order->id)
                ->orWhere('invoice_id', $invoice->id))->exists()) {
            throw new BusinessException('无法为原订单预留主机，请核对账单与订单');
        }

        $order->setRelation('product', $product);
        $service = $this->createLocalService($order, $invoice, true);
        // 预留编号是协议的一部分，不能沿用普通开通中允许失败的事后补绑。
        $invoice->forceFill(['service_id' => $service->id])->saveOrFail();
        $invoice->setRelation('order', $order);

        return $service;
    }

    private function ensureLocalService(Order $order): Service
    {
        if ($order->service) {
            return $order->service;
        }

        // 同步履约、队列重试、管理员手动开通可能同时到达同一个订单：三方都读到
        // order.service_id=null 时各建一条服务，等于一个订单开出多台实例、上游也多笔订单。
        // 这里按订单串行化，拿到锁后按服务表复查一次再创建。
        return Cache::lock("lock:order-local-service:{$order->id}", 30)->block(15, function () use ($order) {
            if ((int) $order->id > 0) {
                // 同一订单只会有一台实例：并发进来的第二方必须复用第一条，而不是再建一条。
                // 同时按 product_id 过滤，避免历史脏数据把不同商品的服务挂到这个订单上。
                $existing = Service::query()
                    ->where('order_id', (int) $order->id)
                    ->where('product_id', (int) $order->product_id)
                    ->latest('id')
                    ->first();

                if ($existing instanceof Service) {
                    $order->setRelation('service', $existing);

                    return $existing;
                }
            }

            return $this->createLocalService($order);
        });
    }

    private function createLocalService(Order $order, ?Invoice $invoice = null, bool $awaitingPayment = false): Service
    {
        $hostname = $this->resolveProvisionHostname($order);
        $instanceName = ServiceHostname::resolveInstanceNameFromProduct(
            $order->product,
            array_merge((array) ($order->config_snapshot ?? []), [
                'hostname' => $hostname,
            ]),
            trim((string) ($order->display_product_name ?? '')),
            trim((string) ($order->product_spec_snapshot ?? $order->display_product_name ?? $order->product?->name ?? ''))
        );

        // 服务金额记录续费原价（未打代理折扣、未减优惠券）：续费计价会在此之上再叠加
        // 代理折扣与优惠券，写入实付额会导致代理用户每轮续费被二次叠加折扣。
        $renewBaseAmount = Service::resolveRenewBaseAmount(
            $order->amount,
            $order->discount ?? 0,
            is_array($order->config_pricing_snapshot ?? null) ? $order->config_pricing_snapshot : []
        );

        $serviceData = [
            'user_id' => $order->user_id,
            'product_id' => (int) ($order->product?->id ?? $order->product_id),
            'order_id' => $order->id,
            'name' => $instanceName !== '' ? $instanceName : '未命名服务',
            'domain' => $hostname,
            'billing_cycle' => (string) $order->billing_cycle,
            'amount' => $renewBaseAmount,
            // 开通时快照标准续费周期价格，默认按购买时价格续费。
            'locked_pricing' => Service::buildDefaultRenewPricing(
                is_array($order->product?->pricing ?? null) ? $order->product->pricing : [],
                (string) $order->billing_cycle,
                $renewBaseAmount
            ),
            'status' => ServiceStatus::PENDING,
            'auto_renew' => 0,
            // 试用：服务一创建就带到期时间。自动开通成功后会由 resolveServiceExpiry 覆写
            // （上游给了 nextduedate 就以上游为准）；而待人工开通（markPending）不会走那段，
            // 没有这一行的话试用服务 expires_at 恒为 null，到期巡检永远不会暂停它。
            'expires_at' => (string) $order->billing_cycle === BillingCycle::ON_TRIAL && $order->product instanceof Product
                ? $order->product->trialExpiry()
                : null,
            'provision_data' => [
                'requested_config' => $this->sanitizeRequestedConfig(
                    array_merge((array) ($order->config_snapshot ?? []), [
                        'hostname' => $hostname,
                    ])
                ),
                'created_from_order' => $order->order_no,
            ],
        ];
        if ($invoice instanceof Invoice) {
            $serviceData['invoice_id'] = (int) $invoice->id;
        }
        if ($awaitingPayment) {
            $serviceData['provision_data']['zjmf_awaiting_payment'] = true;
        }
        $service = Service::create($serviceData);

        $order->forceFill([
            'service_id' => $service->id,
            'service_snapshot' => $this->buildServiceSnapshot($service),
        ])->save();

        return $service;
    }

    private function isAdminManualOrder(Order $order): bool
    {
        $snapshot = (array) $order->config_snapshot;

        return filter_var($snapshot['admin_manual'] ?? false, FILTER_VALIDATE_BOOL);
    }

    private function markPending(Order $order, Service $service, ?string $reason = null): void
    {
        $override = $this->manualStatusOverrideFor($service);
        $service->forceFill([
            'status' => ManualServiceStatusOverride::resolveStatus($override, ServiceStatus::PENDING),
            'suspended_reason' => ManualServiceStatusOverride::resolveSuspendedReason($override, $reason),
        ])->save();

        $order->forceFill([
            'service_id' => $service->id,
            'status' => OrderStatus::PROCESSING,
            'service_snapshot' => $this->buildServiceSnapshot($service),
        ])->save();
    }

    public function shouldAutoProvision(Product $product, bool $requireUpstreamProductId = false): bool
    {
        $this->ensureProductBinding($product);
        $hasUpstreamProduct = $this->resolveUpstreamProductId($product) > 0;
        $providerKey = $this->resolveProviderKeyForProduct($product);
        $providerOnlyAllowed = ! $requireUpstreamProductId && $providerKey === ProviderKey::MOFANG_CLOUD_API;

        return (int) $product->auto_setup === 1
            && $this->resolveProductSupplierId($product) > 0
            && ($hasUpstreamProduct || $providerOnlyAllowed)
            && $this->providerResolver->resolveForProduct($product)->supports(ProvidesProvisioning::class);
    }

    private function resolveProviderKeyForProduct(?Product $product): string
    {
        if ($product instanceof Product) {
            $this->ensureProductBinding($product);
            $resolved = $this->providerResolver->resolveForProduct($product);
            if ($resolved->key() !== null && trim($resolved->key()) !== '') {
                return (string) $resolved->key();
            }
        }

        return '';
    }

    private function provisionViaUpstream(Order $order, ?Service $service = null): array
    {
        $product = $order->product;
        $frozen = $order->config_pricing_snapshot['upstream_purchase_fingerprint'] ?? null;
        if ($frozen !== null && $product instanceof Product
            && $this->providerResolver->resolveForProduct($product)->supports(ProvidesManagedProductImport::class)
            && (! $service instanceof Service || $this->resolveServiceUpstreamServiceId($service) === null)) {
            $current = $this->pluginBindingResolver()->productPurchaseBinding($product)['fingerprint'] ?? null;
            throw_if($frozen !== $current, new ProvisionRetryNotAllowedException('订单的上游套餐绑定已变更，禁止按新规格开通，请人工核对'));
        }
        $supplier = $this->resolveProductSupplier($product);

        if (! $supplier instanceof Supplier) {
            throw new BusinessException('供应商信息不存在，无法自动开通');
        }

        $provisioning = $this->resolveProvisioningCapability($product);
        // 契约分层：实现 ProvidesOrderProvisioning 的驱动（如 ZJMF 财务适配器）内部
        // 完成整个开通会话；通用主机面板 transport 只会讲 REST 协议，走下方购物车流程。
        if ($provisioning instanceof ProvidesOrderProvisioning) {
            $this->resolveProvisionHostname($order);
            $cartLockKey = $this->supplierCartLockKey($supplier);

            try {
                return Cache::lock($cartLockKey, $this->supplierCartLockTtl())->block(10, function () use ($order, $supplier, $provisioning, $service) {
                    // 锁内基于 DB 最新状态复查幂等：并发"队列履约 + 管理员手动重试"时，
                    // 另一路径可能已 checkout 并提交 checkpoint（upstream_invoice_id/upstream_host_id 已落库）。
                    // 必须用 fresh 数据做幂等回查，避免基于旧内存值重复走购物车流程造成上游二次开通。
                    $freshService = ($service ?? $order->service)?->fresh();
                    if ($freshService instanceof Service) {
                        $this->assertNoUnresolvedUpstreamProvisionInvoice($freshService);
                    }

                    return $provisioning->provisionOrder($order, $supplier, $freshService ?? $service ?? $order->service);
                });
            } catch (UpstreamStockShortageException $exception) {
                // 上游的加购/结算是唯一的真实库存闸门，被「库存不足」拒绝说明本地快照
                // （上游 qty 只是展示口径）已经虚高。立即校准归零并写售罄覆盖，
                // 否则后续用户会继续按陈旧快照付款，付完才发现开不出来。
                // 异常原样上抛：重试与退款链路保持既有语义不变。
                $this->productSyncService()->markUpstreamStockShortage((int) $order->product_id);

                throw $exception;
            }
        }

        // 幂等键回查：如果 service 已有 upstream_host_id，先查上游确认 host 存在且 Active，
        // 直接返回而不重新走购物车流程，避免重复开通。
        $existingService = $service ?? $order->service;
        $existingHostId = $existingService instanceof Service ? $this->resolveReusableServiceUpstreamServiceId($existingService) : null;
        if ($existingService instanceof Service && $existingHostId !== null) {
            $existingHostValue = $this->upstreamServiceIdPayloadValue($existingHostId);
            try {
                $jwt = $provisioning->login($supplier);
                $detailResponse = $provisioning->get($supplier, "/v1/hosts/{$existingHostId}", $jwt);
                if (($detailResponse['status'] ?? 0) === 200) {
                    $detailPayload = $this->extractPayload($detailResponse);
                    $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                    Log::info('[幂等回查] 上游 host 已存在，跳过重复开通', [
                        'order_id' => $order->id,
                        'upstream_host_id' => $existingHostId,
                    ]);

                    $existingProvisionData = $this->serviceProvisionData($existingService);

                    return [
                        'requested_host' => (string) ($existingProvisionData['requested_host'] ?? ''),
                        'upstream_invoice_id' => (int) ($existingProvisionData['upstream_invoice_id'] ?? 0),
                        'upstream_host_ids' => $existingProvisionData['upstream_host_ids'] ?? [$existingHostValue],
                        'upstream_host_id' => $existingHostValue,
                        'host_detail' => $hostDetail,
                    ];
                }

                // 非 200 响应同样无法确认上游实例状态，与回查异常同口径阻断，防止重复开通
                Log::warning('[幂等回查] 上游 host 查询返回非 200，已阻断本次开通并转人工核实', [
                    'order_id' => $order->id,
                    'service_id' => (int) $existingService->id,
                    'upstream_host_id' => $existingHostId,
                    'response_status' => (int) ($detailResponse['status'] ?? 0),
                ]);

                throw new BusinessException(sprintf(
                    '上游实例标识 %s 回查未确认（非 200 响应），已暂停自动开通，请人工核实上游实例状态后再重试',
                    (string) $existingHostValue
                ));
            } catch (BusinessException $exception) {
                throw $exception;
            } catch (\Throwable $e) {
                // 本地已持有上游实例标识而回查失败（404/鉴权过期/网络异常等）时，
                // 无法确认上游是否已经开通成功；继续走清空购物车→加购→checkout 会重复开通
                // 并二次扣供应商余额。此处阻断本次开通并转人工队列——异常由
                // submitUpstreamProvision 落 provision_error（待处理标记），不再静默放行。
                Log::warning('[幂等回查] 上游 host 查询失败，已阻断本次开通并转人工核实', [
                    'order_id' => $order->id,
                    'service_id' => (int) $existingService->id,
                    'upstream_host_id' => $existingHostId,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);

                throw new BusinessException(sprintf(
                    '上游实例标识 %s 回查失败，已暂停自动开通，请人工核实上游实例状态后再重试',
                    (string) $existingHostValue
                ));
            }
        }

        $cartLockKey = $this->supplierCartLockKey($supplier);

        $startedAt = microtime(true);

        return Cache::lock($cartLockKey, $this->supplierCartLockTtl())->block(10, function () use ($order, $product, $supplier, $startedAt, $provisioning, $service) {
            $latency = [
                'cart_lock_wait_ms' => 0,
                'login_ms' => 0,
                'clear_cart_before_ms' => 0,
                'add_cart_ms' => 0,
                'get_cart_ms' => 0,
                'checkout_ms' => 0,
                'fund_invoice_ms' => 0,
                'find_host_ids_ms' => 0,
                'host_detail_ms' => 0,
                'clear_cart_after_ms' => 0,
            ];
            $result = 'failed';
            $requestedHost = '';
            $invoiceId = 0;
            $hostId = 0;
            $hostIds = [];
            $errorMessage = '';
            $errorClass = '';
            $jwt = null;

            $latency['cart_lock_wait_ms'] = $this->elapsedMilliseconds($startedAt);

            try {
                $stepStartedAt = microtime(true);
                $jwt = $provisioning->login($supplier);
                $latency['login_ms'] = $this->elapsedMilliseconds($stepStartedAt);

                $stepStartedAt = microtime(true);
                $provisioning->request($supplier, 'DELETE', '/v1/cart/clear', [], $jwt);
                $latency['clear_cart_before_ms'] = $this->elapsedMilliseconds($stepStartedAt);

                $payload = $this->buildUpstreamCartPayload($order);
                $requestedHost = (string) ($payload['host'] ?? '');

                $stepStartedAt = microtime(true);
                $addCartResponse = $this->addProductToUpstreamCart($provisioning, $supplier, $jwt, $payload);
                $latency['add_cart_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                $this->assertUpstreamSuccess($addCartResponse, [200], '加入上游购物车', $this->resolveProviderKeyForProduct($product));

                $stepStartedAt = microtime(true);
                $cartResponse = $provisioning->get($supplier, '/v1/cart', $jwt);
                $latency['get_cart_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                $this->assertUpstreamSuccess($cartResponse, [200], '读取上游购物车', $this->resolveProviderKeyForProduct($product));
                $cartPayload = $this->extractPayload($cartResponse);
                $gateway = $this->resolveGateway($cartPayload);

                $stepStartedAt = microtime(true);
                $checkoutResponse = $provisioning->post($supplier, '/v1/cart/checkout', [
                    'payment' => $gateway,
                    'position' => [0],
                ], $jwt);
                $latency['checkout_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                $this->assertUpstreamSuccess($checkoutResponse, [200, 1001], '上游购物车结算', $this->resolveProviderKeyForProduct($product));

                $checkoutPayload = $this->extractPayload($checkoutResponse);
                $invoiceId = $this->extractInvoiceId($checkoutResponse, $checkoutPayload);
                $hostIds = $this->extractHostIds($checkoutResponse, $checkoutPayload);

                // checkout 已在上游产生账单，从这里往后的任何失败都必须留下 checkpoint：
                // 否则 assertNoUnresolvedUpstreamProvisionInvoice() 读到 upstream_invoice_id=0 会放行，
                // 队列重试（$tries=3）就会重新走一遍"清空购物车→加购→checkout"，造成上游重复开通。
                $this->checkpointUpstreamInvoice($service ?? $order->service, $order, $invoiceId);

                if ($hostIds === [] && $invoiceId > 0 && ! $this->isCompletedCheckoutResponse($checkoutResponse)) {
                    $stepStartedAt = microtime(true);
                    $fundResponse = $provisioning->post($supplier, "/v1/invoices/{$invoiceId}/fund", [], $jwt);
                    $latency['fund_invoice_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                    $this->assertUpstreamSuccess($fundResponse, [200, 1001], '使用供应商余额支付上游账单', $this->resolveProviderKeyForProduct($product));
                    $fundPayload = $this->extractPayload($fundResponse);
                    $hostIds = $this->extractHostIds($fundResponse, $fundPayload);

                    if ($hostIds === []) {
                        $message = trim((string) ($fundResponse['msg'] ?? ''));
                        throw new BusinessException($message !== ''
                            ? "上游账单 {$invoiceId} 支付未完成：{$message}"
                            : "上游账单 {$invoiceId} 未支付完成，请检查供应商余额是否充足");
                    }
                }

                if ($hostIds === []) {
                    $stepStartedAt = microtime(true);
                    $hostIds = $this->findUpstreamHostIdsByName($provisioning, $supplier, $jwt, (string) $payload['host']);
                    $latency['find_host_ids_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                }

                if ($hostIds === []) {
                    throw new BusinessException('上游已接受订单，但未返回已开通的产品 ID');
                }

                $hostId = (int) $hostIds[0];

                $stepStartedAt = microtime(true);
                $detailResponse = $provisioning->get($supplier, "/v1/hosts/{$hostId}", $jwt);
                $latency['host_detail_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                $this->assertUpstreamSuccess($detailResponse, [200], '读取上游产品详情', $this->resolveProviderKeyForProduct($product));
                $detailPayload = $this->extractPayload($detailResponse);
                $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];

                $result = 'success';

                return [
                    'requested_host' => (string) $payload['host'],
                    'upstream_invoice_id' => $invoiceId,
                    'upstream_host_ids' => $hostIds,
                    'upstream_host_id' => $hostId,
                    'host_detail' => $hostDetail,
                ];
            } catch (\Throwable $exception) {
                // checkout/fund 之后失败属于「部分成功」——上游已建账单、可能已扣供应商
                // 余额并创建实例，但标识此前仅存于闭包内存。立即把已获得的上游账单/实例标识
                // 持久化到 provision_data，让重试守卫与幂等回查能看到，防止重复下单二次扣款。
                $this->persistPartialUpstreamProvisionIdentifiers(
                    $service ?? $order->service,
                    $invoiceId,
                    $hostIds,
                    (int) $order->id
                );

                $errorMessage = $exception->getMessage();
                $errorClass = $exception::class;

                throw $exception;
            } finally {
                $clearStartedAt = microtime(true);

                try {
                    if (is_string($jwt) && trim($jwt) !== '') {
                        $provisioning->request($supplier, 'DELETE', '/v1/cart/clear', [], $jwt);
                    }
                } catch (\Throwable $exception) {
                    Log::warning('[自动开通] 清理供应商购物车失败', [
                        'supplier_id' => $supplier->id,
                        'order_id' => $order->id,
                        'message' => $exception->getMessage(),
                    ]);
                } finally {
                    $latency['clear_cart_after_ms'] = $this->elapsedMilliseconds($clearStartedAt);
                }

                $logContext = array_merge($latency, [
                    'result' => $result,
                    'order_id' => (int) $order->id,
                    'order_no' => (string) $order->order_no,
                    'supplier_id' => (int) $supplier->id,
                    'upstream_product_id' => $this->resolveUpstreamProductId($product),
                    'requested_host' => $requestedHost,
                    'upstream_invoice_id' => $invoiceId,
                    'upstream_host_id' => $hostId,
                    'duration_ms' => $this->elapsedMilliseconds($startedAt),
                ]);

                if ($result === 'success') {
                    Log::info('[购买链路] 上游开通请求耗时', $logContext);
                } else {
                    $logContext['message'] = $errorMessage;
                    $logContext['exception'] = $errorClass;
                    Log::warning('[购买链路] 上游开通请求耗时', $logContext);
                }
            }
        });
    }

    private function buildUpstreamCartPayload(Order $order): array
    {
        $product = $order->product;
        $configSnapshot = array_merge(
            (array) (($product->purchase_requires ?? [])['upstream_default_config'] ?? []),
            (array) ($order->config_snapshot ?? [])
        );
        $hostname = $this->resolveProvisionHostname($order);
        $password = trim((string) ($configSnapshot['password'] ?? ''));

        if ($password === '') {
            $password = $this->generateProvisionPassword(
                $product instanceof Product ? $product : null,
            );
        }

        $configOptionMap = $this->buildUpstreamConfigOptionMap($product, $configSnapshot);

        return [
            'product_id' => $this->resolveUpstreamProductId($product),
            'billingcycle' => (string) $order->billing_cycle,
            'qty' => 1,
            'host' => $hostname,
            'password' => $password,
            'configoption' => $configOptionMap,
        ];
    }

    private function buildUpstreamConfigOptionMap(Product $product, array $configSnapshot): array
    {
        $result = [];
        $options = ProductConfigOptionPresenter::present($product->config_options);
        $selectableFieldCounts = $this->selectableFieldCounts($options);

        // present() 补出商品内唯一的 form_key：官网按它提交，快照里的键也是它，
        // 这里必须同一口径，否则虚拟主机/CDN 这类 field 被复用的商品取不到值。
        foreach ($options as $item) {
            $optionId = $this->resolveOptionId($item);
            $field = $this->parseField($item);
            $type = (int) ($item['option_type'] ?? -1);

            if ($optionId <= 0 || $field === '') {
                continue;
            }

            // 「流量说明」等提示项不参与上游 configoption 提交。
            if ($this->isTextConfigOption($item)) {
                continue;
            }

            if (in_array($type, self::RANGE_TYPES, true)) {
                $value = $this->resolveSelectedConfigValue($item, $configSnapshot, $selectableFieldCounts);
                if ($value === null || $value === '') {
                    continue;
                }
                $result[$optionId] = (int) $value;

                continue;
            }

            if ($field === 'os' && ! empty($configSnapshot['os_sub_id'])) {
                $result[$optionId] = (int) $configSnapshot['os_sub_id'];

                continue;
            }

            $selected = $this->resolveSelectedConfigValue($item, $configSnapshot, $selectableFieldCounts);
            if ($selected === null || $selected === '') {
                continue;
            }

            $subId = $this->resolveSubId($item, $selected);
            if ($subId !== null) {
                $result[$optionId] = $subId;
            }
        }

        return $result;
    }

    /**
     * 统计真实可提交配置项里每个原始 field 的出现次数，供唯一 field 回退判断。
     *
     * @param  array<int, array<string, mixed>>  $options
     * @return array<string, int>
     */
    private function selectableFieldCounts(array $options): array
    {
        $counts = [];

        foreach ($options as $item) {
            if ($this->isTextConfigOption($item)) {
                continue;
            }

            $field = trim((string) ($item['field'] ?? ''));
            if ($field !== '') {
                $counts[$field] = ($counts[$field] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isTextConfigOption(array $item): bool
    {
        return trim((string) ($item['option_mode'] ?? '')) === ProductConfigOptionPresenter::MODE_TEXT;
    }

    /**
     * 优先按商品内唯一 form_key 取值；缺失时只有原始 field 唯一才回退。
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $configSnapshot
     * @param  array<string, int>  $selectableFieldCounts
     */
    private function resolveSelectedConfigValue(array $item, array $configSnapshot, array $selectableFieldCounts): mixed
    {
        $formKey = trim((string) ($item['form_key'] ?? ''));
        $values = [];

        if ($formKey !== '') {
            $values[] = $configSnapshot[$formKey] ?? null;
        }

        $field = trim((string) ($item['field'] ?? ''));
        if ($field !== '' && ($selectableFieldCounts[$field] ?? 0) === 1) {
            $values[] = $configSnapshot[$field] ?? null;
        }

        foreach ($values as $value) {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }

            return $value;
        }

        return null;
    }

    private function resolveOptionId(array $item): int
    {
        foreach ([
            $item['id'] ?? null,
            $item['config_id'] ?? null,
            $item['extra']['id'] ?? null,
            $item['extra']['config_id'] ?? null,
        ] as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                return (int) $candidate;
            }
        }

        foreach ([(array) ($item['sub'] ?? []), (array) ($item['extra']['sub'] ?? [])] as $subList) {
            foreach ($subList as $sub) {
                $configId = $sub['config_id'] ?? $sub['configid'] ?? null;
                if (is_numeric($configId) && (int) $configId > 0) {
                    return (int) $configId;
                }
            }
        }

        return 0;
    }

    private function resolveSubId(array $item, mixed $selected): ?int
    {
        $selected = trim((string) $selected);
        if ($selected === '') {
            return null;
        }

        foreach ((array) ($item['sub'] ?? []) as $sub) {
            $subId = (int) ($sub['id'] ?? 0);
            $optionNameFirst = trim((string) ($sub['option_name_first'] ?? ''));
            $optionName = trim((string) ($sub['option_name'] ?? ''));

            if ($selected === (string) $subId || $selected === $optionNameFirst || $selected === $optionName) {
                return $subId > 0 ? $subId : null;
            }
        }

        // 商品名推导的紧凑数字兜底值（如 1核1G → cpu=1、memory=1）与
        // 上游子项文案「1核 vCPU」「1G」按开头数字对齐。完整订单值已在
        // 上面的精确匹配阶段命中，不会进入这里。
        if (is_numeric($selected)) {
            foreach ((array) ($item['sub'] ?? []) as $sub) {
                $subId = (int) ($sub['id'] ?? 0);
                if ($subId <= 0) {
                    continue;
                }

                foreach (['option_name_first', 'option_name', 'version'] as $labelKey) {
                    $label = trim((string) ($sub[$labelKey] ?? ''));
                    if ($label === '' || preg_match('/^(\d+(?:\.\d+)?)/u', $label, $matches) !== 1) {
                        continue;
                    }

                    if (abs((float) $matches[1] - (float) $selected) < 0.000001) {
                        return $subId;
                    }
                }
            }
        }

        return is_numeric($selected) ? (int) $selected : null;
    }

    private function parseField(array $item): string
    {
        // 商品内唯一的 form_key 优先。上游 field 会被复用到规格无关的项上
        // （虚拟主机与 CDN 的全部配置项都是 cpu），而 config_snapshot 的键
        // 来自官网表单，用 field 匹配取不到值。
        $formKey = trim((string) ($item['form_key'] ?? ''));
        if ($formKey !== '') {
            return $formKey;
        }

        $field = trim((string) ($item['field'] ?? ''));
        if ($field !== '') {
            return $field;
        }

        $type = (int) ($item['option_type'] ?? -1);
        if (isset(self::TYPE_FIELD_MAP[$type])) {
            return self::TYPE_FIELD_MAP[$type];
        }

        $source = (string) ($item['option_name'] ?? $item['spec_key'] ?? '');
        $parts = explode('|', $source);

        return trim((string) ($parts[0] ?? ''));
    }

    private function resolveGateway(array $cartPayload): string
    {
        $gateway = trim((string) ($cartPayload['default_gateway'] ?? ''));
        if ($gateway !== '') {
            return $gateway;
        }

        $gatewayList = $cartPayload['gateway_list'] ?? [];
        if (is_array($gatewayList)) {
            foreach ($gatewayList as $item) {
                $name = trim((string) ($item['name'] ?? ''));
                if ($name !== '') {
                    return $name;
                }
            }
        }

        throw new BusinessException('上游未配置可用支付网关，无法完成自动开通');
    }

    private function extractPayload(array $response): array
    {
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    private function extractInvoiceId(array $response, array $payload): int
    {
        return (int) ($payload['invoiceid'] ?? $response['invoiceid'] ?? 0);
    }

    private function extractHostIds(array $response, array $payload): array
    {
        $hostIds = $payload['hostid'] ?? $response['hostid'] ?? [];

        if (! is_array($hostIds)) {
            $hostIds = [$hostIds];
        }

        return array_values(array_filter(array_map(
            fn ($value) => is_numeric($value) && (int) $value > 0 ? (int) $value : null,
            $hostIds
        )));
    }

    private function assertUpstreamSuccess(array $response, array $allowedStatuses, string $action, string $providerKey = ''): void
    {
        $hasStatus = array_key_exists('status', $response)
            || array_key_exists('code', $response)
            || array_key_exists('status_code', $response);

        if (! $hasStatus) {
            return;
        }

        $status = $this->extractResponseStatus($response);
        if (in_array($status, $allowedStatuses, true)) {
            return;
        }

        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));
        Log::warning('[上游开通] 返回失败', [
            'action' => $action,
            'status' => $status,
            'message' => SensitiveDataSanitizer::sanitizeText($message),
        ]);

        throw new BusinessException(app(ProviderErrorMapper::class)->toUserMessage($providerKey, $action, $message));
    }

    private function addProductToUpstreamCart(object $provisioning, Supplier $supplier, string $jwt, array $payload): array
    {
        $requestPayload = $payload;
        if (($requestPayload['configoption'] ?? []) === []) {
            $requestPayload['configoption'] = (object) [];
        }

        return $provisioning->request(
            $supplier,
            'POST',
            '/v1/cart/products',
            (string) json_encode($requestPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $jwt,
            [
                'Content-Type: application/json',
                'Accept: application/json',
            ]
        );
    }

    private function isCompletedCheckoutResponse(array $response): bool
    {
        $status = $this->extractResponseStatus($response);

        return $status === 1001;
    }

    private function extractResponseStatus(array $response): int
    {
        return (int) ($response['status'] ?? $response['code'] ?? $response['status_code'] ?? 0);
    }

    private function findUpstreamHostIdsByName(object $provisioning, Supplier $supplier, string $jwt, string $hostname): array
    {
        $response = $provisioning->get($supplier, '/v1/hosts', $jwt, [
            'page' => 1,
            'limit' => 20,
            'keywords' => $hostname,
            'sort' => 'DESC',
        ]);

        $payload = $this->extractPayload($response);
        $hosts = is_array($payload['host'] ?? null) ? $payload['host'] : [];

        return array_values(array_filter(array_map(function ($host) use ($hostname) {
            if (! is_array($host)) {
                return null;
            }

            $domain = trim((string) ($host['domain'] ?? ''));
            if ($domain !== '' && $domain !== $hostname) {
                return null;
            }

            $id = (int) ($host['id'] ?? 0);

            return $id > 0 ? $id : null;
        }, $hosts)));
    }

    private function resolveServiceStatusFromUpstream(array $hostDetail): int
    {
        return match (strtolower(trim((string) ($hostDetail['domainstatus'] ?? '')))) {
            'active', 'on', 'off', 'task', 'wait_reboot', 'paused' => ServiceStatus::ACTIVE,
            'suspended', 'suspend' => ServiceStatus::SUSPENDED,
            'expired' => ServiceStatus::EXPIRED,
            'cancelled', 'deleted' => ServiceStatus::CANCELLED,
            default => ServiceStatus::PENDING,
        };
    }

    private function resolveServiceExpiry(array $hostDetail, Order $order): ?Carbon
    {
        $nextDueDate = $hostDetail['nextduedate'] ?? null;
        if (is_numeric($nextDueDate) && (int) $nextDueDate > 0) {
            return Carbon::createFromTimestamp((int) $nextDueDate, config('app.timezone'));
        }

        // 试用：上游没给 nextduedate 时按本地配置的天数算，上游给了就以上游为准
        // （上游试用时长可能与本地展示不同，实例真实到期时间以别处上游为准）。
        if ((string) $order->billing_cycle === BillingCycle::ON_TRIAL) {
            $trialExpiry = $order->product instanceof Product
                ? $order->product->trialExpiry()
                : null;

            return $trialExpiry instanceof Carbon ? $trialExpiry : now()->addDay();
        }

        return BillingCycle::advance(now(), (string) $order->billing_cycle);
    }

    private function sanitizeRequestedConfig(array $config): array
    {
        if (isset($config['password'])) {
            $config['password'] = '***';
        }

        return $config;
    }

    private function prepareServiceForProvisionRetry(Order $order, Service $service): void
    {
        $hostname = $this->resolveProvisionHostname($order);
        $provisionData = $this->serviceProvisionData($service, includeSecrets: true);

        foreach ([
            'upstream_status',
            'upstream_product_name',
            'dedicated_ip',
            'assigned_ips',
            'host_config_option',
            'os',
            'connection_secret',
            'connection_cached_at',
            'last_provisioned_at',
            'last_provision_attempt_at',
            'last_synced_at',
            'provision_error',
            'runtime_status',
            'runtime_description',
            'nat_remote_address',
            'nat_remote_host',
            'nat_remote_port',
            'nat_remote_checked_at',
            'manual_remark',
            'manually_provisioned',
            'manual_provisioned_at',
            'manual_provisioned_by_admin_id',
            'manual_provisioned_by_admin_name',
        ] as $key) {
            unset($provisionData[$key]);
        }

        $provisionData['requested_config'] = $this->sanitizeRequestedConfig(
            array_merge((array) ($order->config_snapshot ?? []), [
                'hostname' => $hostname,
            ])
        );

        $provisionData = $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);

        $markerService = $this->freshServiceOrSelf($service);
        $override = ManualServiceStatusOverride::forService($markerService);
        $provisionData = ManualServiceStatusOverride::keepLegacyMarker($provisionData, $markerService);
        $service->forceFill([
            'status' => ManualServiceStatusOverride::resolveStatus($override, ServiceStatus::PENDING),
            'domain' => $hostname !== '' ? $hostname : $service->domain,
            'suspended_reason' => ManualServiceStatusOverride::resolveSuspendedReason($override, null),
            'provision_data' => $provisionData,
        ])->save();
    }

    /**
     * 开通口令生成。
     *
     * 商品配置了 provision_credential_rule（对齐魔方 password_rule_*：长度 6-20 +
     * 大写/小写/数字/特殊字符至少选一）时按规则生成，并保证每个选中的
     * 字符类至少出现一次（魔方同语义）；未配置走系统默认口令。
     */
    private function generateProvisionPassword(?Product $product = null): string
    {
        $rule = is_array($product->purchase_requires ?? null)
            ? ($product->purchase_requires['provision_credential_rule'] ?? null)
            : null;

        if (! is_array($rule)) {
            $chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            $password = '';

            for ($i = 0; $i < 13; $i++) {
                $password .= $chars[random_int(0, strlen($chars) - 1)];
            }

            return substr($password.'Aa1', 0, 16);
        }

        // 特殊字符用安全子集：避开引号/反斜杠等容易被上游面板转义坑掉的字符
        $pools = [
            'uppercase' => 'ABCDEFGHJKLMNPQRSTUVWXYZ',
            'lowercase' => 'abcdefghijkmnopqrstuvwxyz',
            'digits' => '23456789',
            'special' => '!@#$%^&*()-_=+',
        ];

        $enabledPools = [];
        foreach ($pools as $key => $pool) {
            if (! empty($rule[$key])) {
                $enabledPools[] = $pool;
            }
        }

        $allChars = implode('', $enabledPools);
        $length = max(6, min(20, (int) ($rule['length'] ?? 13)));

        $password = '';
        // 先保证每个选中字符类至少出现一次（魔方 password_rule 至少选一的含义）
        foreach ($enabledPools as $pool) {
            $password .= $pool[random_int(0, strlen($pool) - 1)];
        }

        while (strlen($password) < $length) {
            $password .= $allChars[random_int(0, strlen($allChars) - 1)];
        }

        // 其余部分洗牌，避免「第一段永远是每类一个字符」的固定结构
        $chars = str_split($password);
        shuffle($chars);

        return implode('', $chars);
    }

    private function encryptConnectionCache(array $connection): string
    {
        return Crypt::encryptString((string) json_encode([
            'hostname' => trim((string) ($connection['hostname'] ?? '')),
            'username' => trim((string) ($connection['username'] ?? '')),
            'password' => (string) ($connection['password'] ?? ''),
            'port' => (int) (($connection['port'] ?? 0) ?: 0),
            'internal_ip' => trim((string) ($connection['internal_ip'] ?? '')),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function resolveProvisionHostname(Order $order): string
    {
        $configSnapshot = (array) ($order->config_snapshot ?? []);
        $hostnameConfig = $this->settingService->getProvisionHostnameConfig();
        // 商品级字符集约束（对齐魔方 host_rule_upper/lower/num）：主机名随机部分
        // 只能由允许的字符构成，系统池与上游池统一在此收口。
        $productRequires = is_array($order->product->purchase_requires ?? null)
            ? $order->product->purchase_requires
            : [];
        $hostnameCharset = is_array($productRequires['provision_hostname_charset'] ?? null)
            ? $productRequires['provision_hostname_charset']
            : [];
        if ($hostnameCharset !== []) {
            $filteredSystemPool = ProductProvisionHostname::filterPoolByCharset(
                (string) ($hostnameConfig['pool'] ?? ProductProvisionHostname::DEFAULT_POOL),
                $hostnameCharset
            );
            $hostnameConfig['pool'] = $filteredSystemPool;
        }
        $productHostnameRule = ProductProvisionHostname::fromPurchaseRequires(
            is_array($order->product->purchase_requires ?? null) ? $order->product->purchase_requires : []
        );
        $upstreamHostnameRule = $this->resolveUpstreamProvisionHostnameRule($order);
        if ($hostnameCharset !== [] && isset($upstreamHostnameRule['pool'])) {
            $upstreamHostnameRule['pool'] = ProductProvisionHostname::filterPoolByCharset(
                (string) $upstreamHostnameRule['pool'],
                $hostnameCharset
            );
        }
        $snapshotHostname = $this->settingService->normalizeHostname((string) ($configSnapshot['hostname'] ?? ''));
        $hostnameMode = (string) ($productHostnameRule['mode'] ?? ProductProvisionHostname::MODE_SYSTEM);
        $enforceSystemRule = (bool) ($hostnameConfig['enforce'] ?? false);
        $hostname = $enforceSystemRule
            ? $this->generateProvisionHostname(
                $order,
                ProductProvisionHostname::buildGenerationRule($hostnameConfig, [], $upstreamHostnameRule)
            )
            : match ($hostnameMode) {
                ProductProvisionHostname::MODE_FIXED => $this->settingService->normalizeHostname(
                    (string) ($productHostnameRule['value'] ?? ''),
                    true
                ),
                ProductProvisionHostname::MODE_PREFIX => $this->generateProvisionHostname(
                    $order,
                    ProductProvisionHostname::buildGenerationRule($hostnameConfig, $productHostnameRule, $upstreamHostnameRule)
                ),
                default => $upstreamHostnameRule !== []
                    ? $this->generateProvisionHostname(
                        $order,
                        ProductProvisionHostname::buildGenerationRule($hostnameConfig, [], $upstreamHostnameRule)
                    )
                    : $snapshotHostname,
            };

        if ($hostname === '' && $upstreamHostnameRule !== []) {
            $hostname = $this->generateProvisionHostname(
                $order,
                ProductProvisionHostname::buildGenerationRule($hostnameConfig, [], $upstreamHostnameRule)
            );
        }

        if ($hostname === '') {
            $hostname = $this->generateProvisionHostname(
                $order,
                ProductProvisionHostname::buildGenerationRule($hostnameConfig)
            );
        }

        // 最后一道收口：无论上面走的是系统规则、商品固定名还是上游规则，
        // 都不能把超过上限的主机名发给上游。上游会把它当 MySQL 用户名下发，
        // 超长直接导致虚拟主机的数据库管理登录失败（MySQL 5.6/5.7 用户名上限 16）。
        $hostname = ProductProvisionHostname::clamp(
            $hostname,
            (int) ($hostnameConfig['max_length'] ?? ProductProvisionHostname::DEFAULT_MAX_LENGTH)
        );

        if (($configSnapshot['hostname'] ?? '') !== $hostname) {
            $configSnapshot['hostname'] = $hostname;
            $order->forceFill([
                'config_snapshot' => $configSnapshot,
            ])->save();
        }

        return $hostname;
    }

    private function resolveUpstreamProvisionHostnameRule(Order $order): array
    {
        $product = $order->product;
        $supplier = $product instanceof Product ? $this->resolveProductSupplier($product) : null;

        if (! $product instanceof Product || ! $supplier instanceof Supplier) {
            return [];
        }

        if (! $this->shouldAutoProvision($product)) {
            return [];
        }

        $supplierProductId = $this->resolveUpstreamProductId($product);
        if ($supplierProductId <= 0) {
            return [];
        }

        $cacheKey = sprintf('provision:upstream_hostname_rule:%d:%d', (int) $supplier->id, $supplierProductId);
        $cachedRule = Cache::get($cacheKey);
        if (is_array($cachedRule) && $cachedRule !== []) {
            return $cachedRule;
        }

        $rule = (function () use ($product, $supplier, $supplierProductId) {
            try {
                $provisioning = $this->resolveProvisioningCapability($product);
                if (method_exists($provisioning, 'getProductProvisionConfig')) {
                    $response = $provisioning->getProductProvisionConfig($supplier, $supplierProductId);

                    return $this->extractUpstreamProvisionHostnameRule($response, $supplierProductId);
                }

                $jwt = $provisioning->login($supplier);
                $response = $provisioning->get($supplier, '/v1/productsconfig', $jwt, [
                    'product_id' => $supplierProductId,
                ]);

                return $this->extractUpstreamProvisionHostnameRule($response, $supplierProductId);
            } catch (\Throwable $exception) {
                Log::warning('[自动开通] 读取上游商品主机名规则失败，将回退本地主机名规则', [
                    'supplier_id' => (int) $supplier->id,
                    'upstream_product_id' => $supplierProductId,
                    'message' => $exception->getMessage(),
                    'exception' => $exception::class,
                ]);

                return [];
            }
        })();

        if ($rule === []) {
            Cache::forget($cacheKey);

            return [];
        }

        Cache::put($cacheKey, $rule, now()->addMinutes(30));

        return $rule;
    }

    private function resolveProvisioningCapability(?Product $product): object
    {
        throw_if(! $product instanceof Product, new BusinessException('商品信息不存在，无法解析供应商接口', 42200));

        return $this->providerResolver
            ->resolveForProduct($product)
            ->require(ProvidesProvisioning::class, '当前商品未接入可自动开通的供应商接口');
    }

    private function extractUpstreamProvisionHostnameRule(array $response, int $productId): array
    {
        $product = $this->extractUpstreamProductConfigData($response, $productId);
        if (! is_array($product)) {
            return [];
        }

        return $this->normalizeUpstreamProvisionHostnameRule($product);
    }

    private function extractUpstreamProductConfigData(array $response, int $productId): ?array
    {
        $payload = is_array($response['data'] ?? null) ? $response['data'] : $response;

        foreach ([
            $payload['products'] ?? null,
            $payload['product'] ?? null,
            $payload['items'] ?? null,
        ] as $candidate) {
            $matchedProduct = $this->matchUpstreamProductCandidate($candidate, $productId);
            if ($matchedProduct !== null) {
                return $matchedProduct;
            }
        }

        if ((int) ($payload['id'] ?? 0) === $productId) {
            return $payload;
        }

        foreach ((array) ($payload['first_group'] ?? []) as $firstGroup) {
            foreach ((array) ($firstGroup['group'] ?? []) as $group) {
                $matchedProduct = $this->matchUpstreamProductCandidate(
                    $group['products'] ?? $group['product'] ?? null,
                    $productId
                );

                if ($matchedProduct !== null) {
                    return $matchedProduct;
                }
            }
        }

        return null;
    }

    private function matchUpstreamProductCandidate(mixed $candidate, int $productId): ?array
    {
        if (! is_array($candidate)) {
            return null;
        }

        if ((int) ($candidate['id'] ?? 0) === $productId) {
            return $candidate;
        }

        foreach ($candidate as $item) {
            if (is_array($item) && (int) ($item['id'] ?? 0) === $productId) {
                return $item;
            }
        }

        return null;
    }

    private function normalizeUpstreamProvisionHostnameRule(array $product): array
    {
        $hostRule = $this->normalizeUpstreamHostRule($product['host'] ?? null);
        $hostRuleRule = is_array($hostRule['rule'] ?? null) ? $hostRule['rule'] : [];
        $productRule = is_array($product['rule'] ?? null) ? $product['rule'] : [];
        $effectiveRule = $hostRuleRule !== [] ? $hostRuleRule : $productRule;
        $show = (int) ($hostRule['show'] ?? $product['show'] ?? 1);
        $sampleHostname = $this->settingService->normalizeHostname((string) (
            $hostRule['host']
            ?? $hostRule['hostname']
            ?? $hostRuleRule['host']
            ?? $hostRuleRule['hostname']
            ?? ($hostRule === [] && is_string($product['host'] ?? null) ? $product['host'] : '')
        ), true);
        $prefix = $this->settingService->sanitizeHostnamePrefix((string) (
            $hostRule['prefix']
            ?? $hostRuleRule['prefix']
            ?? $product['prefix']
            ?? ''
        ));
        $length = $this->resolveUpstreamProvisionHostnameLength($hostRule, $effectiveRule, $product, $sampleHostname, $prefix);

        if ($prefix === '' && preg_match('/^[a-zA-Z]+/', $sampleHostname, $matches) === 1) {
            $prefix = $this->settingService->sanitizeHostnamePrefix((string) ($matches[0] ?? ''));
        }

        $pool = '';
        if ($this->resolveUpstreamProvisionHostnameFlag(
            $hostRule['num'] ?? null,
            $hostRuleRule['num'] ?? null,
            $productRule['num'] ?? null,
            $product['num'] ?? null
        ) === 1) {
            $pool .= '0123456789';
        }
        if ($this->resolveUpstreamProvisionHostnameFlag(
            $hostRule['upper'] ?? null,
            $hostRuleRule['upper'] ?? null,
            $productRule['upper'] ?? null,
            $product['upper'] ?? null
        ) === 1) {
            $pool .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        }
        if ($this->resolveUpstreamProvisionHostnameFlag(
            $hostRule['lower'] ?? null,
            $hostRuleRule['lower'] ?? null,
            $productRule['lower'] ?? null,
            $product['lower'] ?? null
        ) === 1) {
            $pool .= 'abcdefghijklmnopqrstuvwxyz';
        }

        if ($pool === '' && $sampleHostname !== '') {
            if (preg_match('/[0-9]/', $sampleHostname) === 1) {
                $pool .= '0123456789';
            }
            if (preg_match('/[A-Z]/', $sampleHostname) === 1) {
                $pool .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
            }
            if (preg_match('/[a-z]/', $sampleHostname) === 1) {
                $pool .= 'abcdefghijklmnopqrstuvwxyz';
            }
        }

        if ($show !== 1 && $prefix === '' && $sampleHostname === '') {
            return [];
        }

        $length = max($length, mb_strlen($prefix));
        if ($length <= 0) {
            $length = max(mb_strlen($sampleHostname), 12);
        }

        return [
            'prefix' => $prefix,
            'length' => max(ProductProvisionHostname::MIN_LENGTH, min(ProductProvisionHostname::MAX_LENGTH_CEILING, $length)),
            'pool' => $pool !== '' ? $pool : '0123456789',
        ];
    }

    private function normalizeUpstreamHostRule(mixed $host): array
    {
        if (is_array($host)) {
            return $host;
        }

        if (! is_string($host)) {
            return [];
        }

        $decoded = json_decode(trim($host), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 解析上游商品的主机名长度。
     *
     * 魔方财务产品设置里的 `len_num` 是「主机前缀 + 主机名长度」的**总位数**，
     * 不是前缀之后的随机位数。历史实现按 `len_num + 前缀长度` 计算，等于把前缀
     * 算了两遍：上游把前缀设成 `chengdumn`（8 位）再配 `len_num: 12` 时，
     * 我们生成 20 位、实际落库 21 位主机名，直接撞穿 MySQL 用户名 16 位上限，
     * 虚拟主机的数据库管理因此登录不了。
     *
     * 这里按总位数语义取值；最终上限由调用方 clamp，这里不再重复钳制，
     * 以免「上游说要 21 位」这类信息被提前抹掉而无法在日志里看到。
     */
    private function resolveUpstreamProvisionHostnameLength(
        array $hostRule,
        array $hostRuleRule,
        array $product,
        string $sampleHostname,
        string $prefix
    ): int {
        $length = $this->resolveUpstreamProvisionHostnameNumericValue([
            $hostRule['len_num'] ?? null,
            $hostRule['length'] ?? null,
            $product['len_num'] ?? null,
            $product['length'] ?? null,
        ]);

        $ruleLength = $this->resolveUpstreamProvisionHostnameNumericValue([
            $hostRuleRule['len_num'] ?? null,
            $hostRuleRule['length'] ?? null,
        ]);

        // len_num 已是总位数：直接取它，不再叠加前缀长度。
        if ($ruleLength > 0) {
            $length = max($length, $ruleLength);
        }

        if ($sampleHostname !== '') {
            $length = max($length, mb_strlen($sampleHostname));
        }

        if ($length <= 0) {
            $length = max(mb_strlen($prefix), 12);
        }

        return $length;
    }

    private function resolveUpstreamProvisionHostnameFlag(mixed ...$candidates): int
    {
        foreach ($candidates as $candidate) {
            if ($candidate === null || $candidate === '') {
                continue;
            }

            return (int) $candidate;
        }

        return 0;
    }

    private function resolveUpstreamProvisionHostnameNumericValue(array $candidates): int
    {
        foreach ($candidates as $candidate) {
            if ($candidate === null || $candidate === '' || ! is_numeric($candidate)) {
                continue;
            }

            return (int) $candidate;
        }

        return 0;
    }

    private function generateProvisionHostname(Order $order, array $config): string
    {
        $prefix = (string) ($config['prefix'] ?? 'srv');
        $maxLength = (int) ($config['max_length'] ?? ProductProvisionHostname::DEFAULT_MAX_LENGTH);
        $length = max((int) ($config['length'] ?? 12), mb_strlen($prefix));
        $pool = (string) ($config['pool'] ?? '0123456789');
        // 前缀 + 随机位的总长度必须收在上限内，否则前缀越长越多，最终越界。
        $length = min($length, max($maxLength, mb_strlen($prefix)));
        $randomLength = max($length - mb_strlen($prefix), 0);

        if ($randomLength === 0) {
            return $prefix;
        }

        return $prefix.$this->buildProvisionHostnameSuffix(
            "{$order->order_no}|{$order->id}|{$order->user_id}",
            $pool,
            $randomLength
        );
    }

    private function buildProvisionHostnameSuffix(string $seed, string $pool, int $length): string
    {
        $poolLength = strlen($pool);
        if ($poolLength <= 0 || $length <= 0) {
            return '';
        }

        $result = '';
        $cursor = 0;

        while (strlen($result) < $length) {
            $hash = hash('sha256', $seed.'|'.$cursor);
            $hashLength = strlen($hash);

            for ($index = 0; $index < $hashLength && strlen($result) < $length; $index += 2) {
                $segment = substr($hash, $index, 2);
                $offset = hexdec($segment) % $poolLength;
                $result .= $pool[$offset];
            }

            $cursor++;
        }

        return substr($result, 0, $length);
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    /**
     * 开通成功后异步刷新该商品所属上游的余额。
     *
     * 任何异常都吞掉：余额刷新是旁路动作，不能让它影响已经成功的开通结果；
     * 即便这一次没派发出去，15 分钟的定时同步也会补上。
     */
    private function dispatchSupplierBalanceSync(mixed $product, ?int $orderId = null): void
    {
        if (! $product instanceof Product) {
            return;
        }

        try {
            $supplierId = $this->resolveProductSupplierId($product);
            if ($supplierId > 0) {
                SyncSupplierBalanceJob::dispatch($supplierId, SupplierBalanceLog::SOURCE_PROVISION, $orderId);
            }
        } catch (\Throwable $exception) {
            Log::warning('[上游余额同步] 开通后触发刷新失败', [
                'product_id' => (int) $product->id,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * 开通失败且原因像是上游余额/额度不足时，邮件提醒管理员。
     *
     * 这类失败靠管理员给上游账户充值就能解决，与配置错误、参数不合法等失败的
     * 处置方式完全不同，值得单独提醒，否则只会淹没在通用失败日志里。
     */
    private function notifyIfUpstreamBalanceInsufficient(Order $order, string $message): void
    {
        try {
            $balanceService = app(SupplierBalanceService::class);
            if (! $balanceService->looksLikeInsufficientBalance($message)) {
                return;
            }

            $supplier = $order->product instanceof Product
                ? $this->resolveProductSupplier($order->product)
                : null;
            if (! $supplier instanceof Supplier) {
                return;
            }

            $balanceService->notifyProvisionFailure($supplier, [
                'order_no' => (string) $order->order_no,
                'product_name' => (string) ($order->product->name ?? ''),
                'user_name' => (string) ($order->user->username ?? $order->user->email ?? ''),
                'error_message' => $message,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('[上游余额通知] 开通失败提醒发送异常', [
                'order_id' => (int) $order->id,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function resolveProductSupplierId(Product $product): int
    {
        $this->ensureProductBinding($product);

        $supplierId = (int) (($this->pluginBindingResolver()->supplierIdForProduct($product) ?? 0) ?: 0);
        if ($supplierId > 0) {
            return $supplierId;
        }

        return 0;
    }

    private function resolveProductSupplier(Product $product): ?Supplier
    {
        $this->ensureProductBinding($product);

        $supplier = $this->pluginBindingResolver()->supplierForProduct($product);
        if ($supplier instanceof Supplier) {
            return $this->pluginBindingResolver()->supplierWithRuntimeCredentials($supplier);
        }

        return null;
    }

    private function resolveUpstreamProductId(Product $product): int
    {
        $this->ensureProductBinding($product);

        $upstreamProductId = $this->pluginBindingResolver()->upstreamProductIdForProduct($product);
        if ($upstreamProductId !== null) {
            return (int) $upstreamProductId;
        }

        return 0;
    }

    private function resolveServiceUpstreamServiceId(Service $service): ?string
    {
        $upstreamServiceId = $this->nonBlank($this->pluginBindingResolver()->upstreamServiceIdForService($service));
        if ($upstreamServiceId !== null) {
            return $upstreamServiceId;
        }

        return null;
    }

    private function resolveReusableServiceUpstreamServiceId(Service $service): ?string
    {
        // 与 assertNoUnresolvedUpstreamProvisionInvoice 保持同一口径——
        // 绑定缺失时回退 provision_data['upstream_host_id']（部分成功时已持久化的上游标识），
        // 保证这类服务在重试时先按标识回查上游幂等，而不是跳过回查直接重走购物车造成重复开通。
        $bound = $this->pluginBindingResolver()->upstreamServiceIdForService($service);
        if ($this->nonBlank($bound) !== null) {
            return $this->nonBlank($bound);
        }

        return $this->nonBlank($this->serviceProvisionData($service)['upstream_host_id'] ?? null);
    }

    private function upstreamServiceIdPayloadValue(string $upstreamServiceId): int|string
    {
        return ctype_digit($upstreamServiceId) ? (int) $upstreamServiceId : $upstreamServiceId;
    }

    private function nonBlank(mixed $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * checkout 成功后立即把上游账单号落库，让失败路径保留 checkpoint、
     * 让重试去核对已有账单而不是再结算一次购物车。
     *
     * 与 ZjmfProvisionService::checkpointUpstreamProvision() 同一意图：
     * 内置的主机面板接口驱动没有 provisionOrder()，走的是无 checkpoint 的内联分支，
     * 因此这里必须补齐，否则 $tries=3 的队列重试会在上游产生 3 笔已付款订单。
     */
    private function checkpointUpstreamInvoice(?Service $service, Order $order, int $upstreamInvoiceId): void
    {
        if ($upstreamInvoiceId <= 0 || ! $service instanceof Service || ! $service->exists) {
            return;
        }

        $freshService = $service->fresh() ?? $service;

        $freshService->forceFill([
            'provision_data' => array_merge($this->serviceProvisionData($freshService), [
                'provider_key' => $this->resolveProviderKeyForProduct($order->product),
                'supplier_id' => $this->resolveProductSupplierId($order->product),
                'upstream_product_id' => $this->resolveUpstreamProductId($order->product),
                'upstream_invoice_id' => $upstreamInvoiceId,
                'last_provision_attempt_at' => now()->format('Y-m-d H:i:s'),
            ]),
        ])->save();

        // 让调用方手里的实例与库内保持一致，避免后续基于旧内存值判断
        $service->setAttribute('provision_data', $freshService->provision_data);
    }

    /**
     * 重新向上游下单前的两道闸门：
     * 1. 上次开通结果未确认（上游可能已建单）——禁止再下单，必须先人工核实；
     * 2. 已建上游账单但没拿到实例标识——同样禁止直接重下。
     *
     * 两道闸门都用 ProvisionRetryNotAllowedException 上抛，让队列停止自动重试：
     * 「首轮同步履约 + $tries=3 队列重试」最多会把同一次购买在上游开出 4 笔一模一样的订单。
     */
    private function assertNoUnresolvedUpstreamProvisionInvoice(Service $service): void
    {
        $provisionData = $this->serviceProvisionData($service);
        $upstreamInvoiceId = (int) ($provisionData['upstream_invoice_id'] ?? 0);
        $upstreamHostId = $this->resolveServiceUpstreamServiceId($service)
            ?? $this->nonBlank($provisionData['upstream_host_id'] ?? null);
        $uncertainAt = trim((string) ($provisionData['upstream_provision_uncertain_at'] ?? ''));

        throw_if(
            $uncertainAt !== '',
            new ProvisionRetryNotAllowedException(sprintf(
                '上次上游开通（%s）结果未确认，已停止自动下单：请先到上游核实是否已生成订单，确认没有后由管理员发起开通',
                $uncertainAt
            ))
        );

        throw_if(
            $upstreamInvoiceId > 0 && $upstreamHostId === null,
            new ProvisionRetryNotAllowedException('已创建上游账单但未取得实例标识，请先核实上游账单状态后再处理，禁止直接重新下单')
        );
    }

    private function assertNoRefundHold(Order $order, Service $service): void
    {
        if ((int) $service->status !== ServiceStatus::PENDING) {
            return;
        }

        $hold = app(ServiceRefundHoldService::class)->activeHoldForProvision($service, (int) $order->id);
        if ($hold !== null) {
            throw new RefundHoldException;
        }

        if (in_array((int) $order->status, [OrderStatus::REFUNDED, OrderStatus::CANCELLED], true)) {
            throw new RefundHoldException('账单或订单已退款/取消，暂不能开通；请人工核对');
        }

        $invoice = (int) ($service->invoice_id ?? 0) > 0
            ? Invoice::query()->find((int) $service->invoice_id)
            : Invoice::query()->where('order_id', (int) $order->id)->orderByDesc('id')->first();
        if ($invoice instanceof Invoice && (int) $invoice->status !== InvoiceStatus::PAID) {
            throw new RefundHoldException('账单未支付或已退款/取消，暂不能开通；请人工核对');
        }
    }

    /**
     * 管理员已核实「上一轮上游开通没有在上游生成任何订单」后，清除不确定标记与残留账单号，
     * 允许重新发起一次上游采购。这是唯一的清除入口，不做任何自动清理。
     */
    public function clearUpstreamProvisionUncertainty(Service $service, string $reason = ''): Service
    {
        $provisionData = $this->serviceProvisionData($service, includeSecrets: true);
        $previousUncertainAt = trim((string) ($provisionData['upstream_provision_uncertain_at'] ?? ''));
        $previousInvoiceId = (int) ($provisionData['upstream_invoice_id'] ?? 0);

        foreach ([
            'upstream_provision_uncertain_at',
            'upstream_provision_uncertain_reason',
            'provision_error',
        ] as $key) {
            unset($provisionData[$key]);
        }

        // 没有实例标识时，残留的上游账单号本身就在拦路；管理员核实过上游无单，一并清掉。
        if ($this->nonBlank($provisionData['upstream_host_id'] ?? null) === null) {
            unset($provisionData['upstream_invoice_id'], $provisionData['upstream_host_ids']);
        }

        $service->forceFill([
            'provision_data' => $this->pluginBindingResolver()->sanitizeServiceProvisionData(
                ManualServiceStatusOverride::keepLegacyMarker($provisionData, $service)
            ),
            'suspended_reason' => ManualServiceStatusOverride::resolveSuspendedReason(
                ManualServiceStatusOverride::forService($service),
                null
            ),
        ])->save();

        Log::warning('[自动开通] 管理员确认上游未生成订单，已清除未确认标记', [
            'service_id' => (int) $service->id,
            'previous_uncertain_at' => $previousUncertainAt,
            'previous_upstream_invoice_id' => $previousInvoiceId,
            'reason' => $reason,
        ]);

        return $service;
    }

    /**
     * 内置驱动开通「部分成功」时持久化上游账单/实例标识。
     *
     * checkout/fund 已在上游产生账单（并扣供应商余额）、可能已创建实例，但此前这些标识仅存于
     * 闭包内存，失败路径只写 provision_error，导致重试守卫因 upstream_invoice_id=0 放行而
     * 重复下单。此处把已获得的标识立即落到 provision_data：
     * - 有账单无实例（invoice_id>0 且 host_ids 为空）：assertNoUnresolvedUpstreamProvisionInvoice
     *   会拦截重新下单，转人工核实上游账单；
     * - 已取得实例标识：重试走幂等回查（resolveReusableServiceUpstreamServiceId 的 provision_data
     *   兜底口径），上游已存在则直接复用，不存在则阻断转人工。
     */
    private function persistPartialUpstreamProvisionIdentifiers(?Service $service, int $invoiceId, array $hostIds, int $orderId): void
    {
        if (! $service instanceof Service || ($invoiceId <= 0 && $hostIds === [])) {
            return;
        }

        try {
            $latest = $service->fresh() ?? $service;
            $provisionData = $this->serviceProvisionData($latest);
            $payload = [
                'last_provision_attempt_at' => now()->format('Y-m-d H:i:s'),
            ];

            if ($invoiceId > 0 && (int) ($provisionData['upstream_invoice_id'] ?? 0) <= 0) {
                $payload['upstream_invoice_id'] = $invoiceId;
            }

            if ($hostIds !== []) {
                $existingHostIds = is_array($provisionData['upstream_host_ids'] ?? null)
                    ? array_map(intval(...), (array) $provisionData['upstream_host_ids'])
                    : [];
                $payload['upstream_host_ids'] = array_values(array_unique(array_merge($existingHostIds, array_map(intval(...), $hostIds))));

                if ((int) ($provisionData['upstream_host_id'] ?? 0) <= 0) {
                    $payload['upstream_host_id'] = (int) $hostIds[0];
                }
            }

            $service->forceFill([
                'provision_data' => array_merge($provisionData, $payload),
            ])->save();

            Log::warning('[自动开通] 上游开通部分成功，已落库上游账单/实例标识，重试需先按标识回查幂等', [
                'order_id' => $orderId,
                'service_id' => (int) $service->id,
                'upstream_invoice_id' => $invoiceId,
                'upstream_host_ids' => $hostIds,
            ]);
        } catch (\Throwable $persistException) {
            // 落库失败时保留原始开通异常向上抛，仅记录风险日志供人工核实
            Log::error('[自动开通] 上游开通部分成功的标识落库失败，存在重复下单风险，请人工核实上游账单', [
                'order_id' => $orderId,
                'upstream_invoice_id' => $invoiceId,
                'upstream_host_ids' => $hostIds,
                'message' => $persistException->getMessage(),
                'exception' => $persistException::class,
            ]);
        }
    }

    private function supplierCartLockTtl(): int
    {
        return max(90, (int) config('queue.turaidc_worker_timeout', 1200) + 60);
    }

    /**
     * 某方的购物车按上游登录账号共享，不能仅按本地 supplier_id 互斥。
     * 多条供应商记录复用同一上游地址和账号时，必须落到同一个分布式锁。
     */
    private function supplierCartLockKey(Supplier $supplier): string
    {
        $baseUrl = $this->normalizeUpstreamCartLockBaseUrl($supplier->upstreamBaseUrl());
        $accountName = strtolower(trim((string) ($supplier->api_username ?? '')));

        if ($baseUrl === '' || $accountName === '') {
            return "lock:supplier:cart:{$supplier->id}";
        }

        return 'lock:upstream:cart:'.hash('sha256', $baseUrl.'|'.$accountName);
    }

    private function normalizeUpstreamCartLockBaseUrl(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        if ($baseUrl === '') {
            return '';
        }

        $parts = parse_url($baseUrl);
        if ($parts === false || ! isset($parts['host'])) {
            return $baseUrl;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return "{$scheme}://{$host}{$port}{$path}";
    }

    private function pluginBindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= new PluginBindingResolver;
    }

    private function serviceBindingWriter(): ServiceUpstreamBindingWriter
    {
        return $this->serviceBindingWriter ??= app(ServiceUpstreamBindingWriter::class);
    }

    /**
     * 用 app() 惰性解析：本服务在部分测试中以 new 直接实例化，
     * 构造签名保持可选依赖，避免为库存校准新增硬依赖。
     */
    private function productSyncService(): ProductSyncService
    {
        return $this->productSyncService ??= app(ProductSyncService::class);
    }

    private function buildServiceSnapshot(Service $service): array
    {
        return [
            'instance_id' => (int) $service->id,
            'hostname' => (string) ($service->domain ?? ''),
        ];
    }

    private function ensureProductBinding(Product $product): void
    {
        app(UpstreamBindingWriter::class)->syncProductBinding($product);
    }

    private function freshServiceOrSelf(Service $service): Service
    {
        if (! $service->exists || (int) $service->getKey() <= 0) {
            return $service;
        }

        $fresh = Service::query()->find($service->getKey());

        return $fresh instanceof Service ? $fresh : $service;
    }

    /**
     * @return array{status: int, suspended_reason: ?string, raw: array<string, mixed>}|null
     */
    private function manualStatusOverrideFor(Service $service): ?array
    {
        return ManualServiceStatusOverride::forService($this->freshServiceOrSelf($service));
    }

    private function serviceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        $legacy = (array) ($service->provision_data ?? []);
        $projection = $this->pluginBindingResolver()->serviceProvisionProjection($service, $includeSecrets);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $includeSecrets
            ? $provisionData
            : $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);
    }

    /**
     * 基线取数据库最新值：与成功/失败回写同口径。
     *
     * 驱动类（尤其 zjmf_finance 插件）会在开通途中自行落库检查点
     * （upstream_invoice_id / upstream_host_id / downstream_token 等）。调用方手里的实例
     * 是进入本次开通前的快照，用它的 provision_data 拼数据写回会把那些检查点冲掉，
     * 重试时只剩主机名可依，上游幂等门失效后只能重开一单。
     *
     * 用基类按主键回查而不是 `$service->fresh()`：调用方可能传入 Service 的匿名子类
     * （测试夹具、驱动包装），Eloquent 会按类名推导表名，`fresh()` 会拼出一张不存在的表。
     */
    private function latestServiceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        if (! $service->exists || (int) $service->getKey() <= 0) {
            return $this->serviceProvisionData($service, $includeSecrets);
        }

        $latest = Service::query()->find($service->getKey());

        return $this->serviceProvisionData(
            $latest instanceof Service ? $latest : $service,
            $includeSecrets
        );
    }
}
