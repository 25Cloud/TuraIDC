<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Exceptions\UpstreamStockShortageException;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Support\ProviderErrorMapper;
use App\Services\Upstream\ProviderKey;
use App\Support\ProductConfigOptionPresenter;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Support\Facades\Log;

final class ZjmfProvisionService
{
    private const UPSTREAM_HTTP_CODE_META_KEY = ZjmfUpstreamResponse::HTTP_CODE_META_KEY;

    private const RANGE_TYPES = [4, 7, 9, 11, 14, 15, 16, 17, 18, 19];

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

    public function __construct(
        private readonly ZjmfFinanceTransport $transport,
        private ?PluginBindingResolver $bindingResolver = null,
        private readonly ?ZjmfProductConfigGateway $productConfigGateway = null,
    ) {}

    /**
     * 商品配置统一入口：新版上游只认 api/product/prodetail，老版本认
     * cart/get_product_config，用哪条由供应商档位 + 实测结果决定。
     */
    private function productConfig(): ZjmfProductConfigGateway
    {
        return $this->productConfigGateway ?? new ZjmfProductConfigGateway($this->transport);
    }

    public function provisionOrder(Order $order, Supplier $supplier, ?Service $existingService = null): array
    {
        $product = $order->product;
        if (! $product instanceof Product) {
            throw new BusinessException('商品信息不存在，无法自动开通');
        }

        // 上一轮开通失败时上游可能已经建出实例（结算成功但账单号解析不出来，或请求在返回途中断掉）。
        // 先按主机名把上游实例找回来复用，绝不重新下一单。
        if ($existingService && $this->resolveExistingHostId($existingService) <= 0) {
            $this->adoptExistingUpstreamHost($existingService, $supplier, $order, $product);
        }

        if ($existingService && $this->resolveExistingHostId($existingService) > 0) {
            $existingHostId = $this->resolveExistingHostId($existingService);
            $existingProvisionData = (array) ($existingService->provision_data ?? []);
            try {
                $jwt = $this->transport->login($supplier);
                $detailResponse = $this->responseWithHttpCode(
                    $this->transport->getHostDetailWithMeta($supplier, $existingHostId, $jwt)
                );
                $this->assertUpstreamSuccess($detailResponse, [200], '确认已创建的上游实例状态');
                $detailPayload = $this->extractPayload($detailResponse);
                $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                $this->assertHostDetailPresent($hostDetail, $existingHostId);
                $callback = ['token' => null, 'id' => null];

                // 幂等回查除确认 host 存在外，还需校验其上游账单已支付：
                // 若 host 在欠费/待支付模式下仍返回详情，本地会把服务确认成 ACTIVE、订单 COMPLETED，
                // 而上游账单实际未扣款，造成收入缺口；账单未付时重试供应商余额支付。
                $existingInvoiceId = (int) ($existingProvisionData['upstream_invoice_id'] ?? 0);
                if ($existingInvoiceId > 0) {
                    // 老版本能直接读 /v1/invoices/{id} 判断支付状态；3.8.0 起没有 /v1，
                    // fetchInvoice 返回 null，这时直接补一次余额支付：上游对已付账单回
                    // 「账单已处理」，payInvoiceWithCredit 会归一成 already_paid 成功。
                    $invoiceResponse = $this->transport->fetchInvoice($supplier, $existingInvoiceId, $jwt);
                    $invoicePaid = $invoiceResponse !== null && ZjmfUpstreamResponse::isInvoicePaid($invoiceResponse);

                    if (! $invoicePaid) {
                        $this->transport->payInvoiceWithCredit($supplier, $existingInvoiceId, $jwt);
                    }
                }

                Log::info('[ZJMF 财务开通] 上游 host 已存在，跳过重复开通', [
                    'order_id' => $order->id,
                    'upstream_host_id' => $existingHostId,
                ]);

                return [
                    'requested_host' => (string) ($existingProvisionData['requested_host'] ?? ''),
                    'upstream_invoice_id' => (int) ($existingProvisionData['upstream_invoice_id'] ?? 0),
                    'upstream_host_ids' => $existingProvisionData['upstream_host_ids'] ?? [$existingHostId],
                    'upstream_host_id' => $existingHostId,
                    'host_detail' => $hostDetail,
                    'downstream_token' => $callback['token'] ?? null,
                    'downstream_id' => $callback['id'] ?? null,
                ];
            } catch (\Throwable $exception) {
                Log::warning('[ZJMF 财务开通] 上游 host 幂等回查失败，已停止重复开通', [
                    'order_id' => $order->id,
                    'upstream_host_id' => $existingHostId,
                    'message' => $exception->getMessage(),
                ]);

                throw new BusinessException('无法确认已创建的上游实例状态，已停止重复开通，请稍后重试或先核实上游实例');
            }
        }

        $startedAt = microtime(true);
        $latency = [
            'login_ms' => 0,
            'clear_cart_before_ms' => 0,
            'product_config_ms' => 0,
            'add_cart_ms' => 0,
            'checkout_ms' => 0,
            'apply_credit_ms' => 0,
            'find_host_ids_ms' => 0,
            'host_detail_ms' => 0,
            'clear_cart_after_ms' => 0,
        ];
        $result = 'failed';
        $requestedHost = '';
        $invoiceId = 0;
        $hostId = 0;
        $errorMessage = '';
        $errorClass = '';
        $jwt = null;
        $cartCookieJar = [];

        try {
            $stepStartedAt = microtime(true);
            $jwt = $this->transport->login($supplier);
            $latency['login_ms'] = $this->elapsedMilliseconds($stepStartedAt);

            $stepStartedAt = microtime(true);
            $this->clearCart($supplier, $jwt, $cartCookieJar);
            $latency['clear_cart_before_ms'] = $this->elapsedMilliseconds($stepStartedAt);

            $upstreamProductId = $this->resolveProductUpstreamProductId($product);

            $stepStartedAt = microtime(true);
            $productConfigResponse = $this->productConfig()->fetch(
                $supplier,
                $upstreamProductId,
                $jwt,
                $cartCookieJar,
            );
            $latency['product_config_ms'] = $this->elapsedMilliseconds($stepStartedAt);
            $this->assertUpstreamSuccess($productConfigResponse, [200], '读取上游商品配置');

            $payload = $this->buildCartPayload(
                $order,
                $product,
                $this->resolveCurrencyId($order, $product, $this->extractPayload($productConfigResponse), $upstreamProductId)
            );
            $requestedHost = (string) ($payload['host'] ?? '');

            $stepStartedAt = microtime(true);
            $addCartResponse = $this->addProductToCart($supplier, $jwt, $payload, $cartCookieJar);
            $latency['add_cart_ms'] = $this->elapsedMilliseconds($stepStartedAt);
            $this->assertUpstreamSuccess($addCartResponse, [200], '加入上游购物车');
            $cartPosition = $this->extractCartPosition($addCartResponse, $this->extractPayload($addCartResponse));

            $stepStartedAt = microtime(true);
            $checkoutResponse = $this->requestCartWithSession(
                $supplier,
                'POST',
                '/cart/settle',
                [
                    'pos' => [$cartPosition],
                    'checkout' => 1,
                ],
                $jwt,
                $cartCookieJar,
                [
                    'Content-Type: application/x-www-form-urlencoded',
                    'Accept: application/json',
                ]
            );
            $latency['checkout_ms'] = $this->elapsedMilliseconds($stepStartedAt);
            $this->assertUpstreamSuccess($checkoutResponse, [200, 1001], '上游购物车结算');

            $checkoutPayload = $this->extractPayload($checkoutResponse);
            $invoiceId = $this->extractInvoiceId($checkoutResponse, $checkoutPayload);
            $hostIds = $this->extractHostIds($checkoutResponse, $checkoutPayload);
            $this->checkpointUpstreamProvision($existingService, $supplier, $product, $invoiceId, $hostIds, $requestedHost);

            if ($invoiceId <= 0) {
                // 结算返回成功却没有账单号：上游已经记下一笔订单，本地无法确认支付状态。
                // 先按主机名把它找回来写进 checkpoint，再落 uncertain 标记拦住所有自动重试。
                $recoveredHostIds = [];
                if ($requestedHost !== '') {
                    try {
                        $recoveredHostIds = $this->findHostIdsForProvision($supplier, $jwt, 0, $requestedHost);
                    } catch (\Throwable $lookupException) {
                        Log::warning('[ZJMF 财务开通] 结算后按主机名回查上游实例失败', [
                            'order_id' => (int) $order->id,
                            'requested_host' => $requestedHost,
                            'message' => $lookupException->getMessage(),
                        ]);
                    }
                }

                $this->markProvisionUncertain(
                    $existingService,
                    $supplier,
                    $product,
                    $requestedHost,
                    $recoveredHostIds,
                    '结算成功但未返回账单号'
                );

                throw new ProvisionRetryNotAllowedException('上游已接受结算但未返回账单号，已停止自动重试：请在上游核实这笔订单后处理');
            }

            if ($this->extractResponseStatus($checkoutResponse) !== 1001) {
                $stepStartedAt = microtime(true);
                $creditResponse = $this->requestCartWithSession(
                    $supplier,
                    'POST',
                    '/apply_credit',
                    [
                        'invoiceid' => $invoiceId,
                        'use_credit' => 1,
                        'enough' => 1,
                    ],
                    $jwt,
                    $cartCookieJar,
                    [
                        'Content-Type: application/x-www-form-urlencoded',
                        'Accept: application/json',
                    ]
                );
                $latency['apply_credit_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                $this->assertUpstreamSuccess($creditResponse, [200, 1001], '使用供应商余额支付上游账单');

                $creditPayload = $this->extractPayload($creditResponse);
                $hostIds = array_values(array_unique([
                    ...$hostIds,
                    ...$this->extractHostIds($creditResponse, $creditPayload),
                ]));
                $this->checkpointUpstreamProvision($existingService, $supplier, $product, $invoiceId, $hostIds, $requestedHost);
            }

            if ($hostIds === []) {
                $stepStartedAt = microtime(true);
                $hostIds = $this->findHostIdsForProvision($supplier, $jwt, $invoiceId, (string) $payload['host']);
                $latency['find_host_ids_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                $this->checkpointUpstreamProvision($existingService, $supplier, $product, $invoiceId, $hostIds, $requestedHost);
            }

            if ($hostIds === []) {
                throw new BusinessException('上游已接受订单，但未返回已开通的产品 ID');
            }

            $hostId = (int) $hostIds[0];

            $stepStartedAt = microtime(true);
            $detailResponse = $this->responseWithHttpCode(
                $this->transport->getHostDetailWithMeta($supplier, $hostId, $jwt)
            );
            $latency['host_detail_ms'] = $this->elapsedMilliseconds($stepStartedAt);
            $this->assertUpstreamSuccess($detailResponse, [200], '读取上游产品详情');
            $detailPayload = $this->extractPayload($detailResponse);
            $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
            $this->assertHostDetailPresent($hostDetail, $hostId);
            $callback = ['token' => null, 'id' => null];

            $result = 'success';

            return [
                'requested_host' => (string) $payload['host'],
                'upstream_invoice_id' => $invoiceId,
                'upstream_host_ids' => $hostIds,
                'upstream_host_id' => $hostId,
                'host_detail' => $hostDetail,
                'downstream_token' => $callback['token'] ?? null,
                'downstream_id' => $callback['id'] ?? null,
            ];
        } catch (\Throwable $exception) {
            $errorMessage = $exception->getMessage();
            $errorClass = $exception::class;

            throw $exception;
        } finally {
            $clearStartedAt = microtime(true);

            try {
                if (is_string($jwt) && trim($jwt) !== '') {
                    $this->clearCart($supplier, $jwt, $cartCookieJar);
                }
            } catch (\Throwable $exception) {
                Log::warning('[ZJMF 财务开通] 清理供应商购物车失败', [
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
                'provider_key' => ProviderKey::ZJMF_FINANCE_API,
                'upstream_product_id' => $this->resolveProductUpstreamProductId($product),
                'requested_host' => $requestedHost,
                'upstream_invoice_id' => $invoiceId,
                'upstream_host_id' => $hostId,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ]);

            if ($result === 'success') {
                Log::info('[ZJMF 财务开通] 上游开通请求耗时', $logContext);
            } else {
                $logContext['message'] = $errorMessage;
                $logContext['exception'] = $errorClass;
                Log::warning('[ZJMF 财务开通] 上游开通请求耗时', $logContext);
            }
        }
    }

    public function getProductProvisionConfig(Supplier $supplier, int $productId): array
    {
        return $this->productConfig()->fetch($supplier, $productId);
    }

    private function buildCartPayload(Order $order, Product $product, int $currencyId): array
    {
        $configSnapshot = array_merge(
            (array) (($product->purchase_requires ?? [])['upstream_default_config'] ?? []),
            (array) ($order->config_snapshot ?? [])
        );
        $hostname = $this->resolveRequestedHostname($order, $product);
        $password = trim((string) ($configSnapshot['password'] ?? ''));

        if ($password === '') {
            $password = $this->generateProvisionPassword();
        }

        $configOption = $this->buildConfigOptionMap($product, $configSnapshot);

        $payload = [
            'pid' => $this->resolveProductUpstreamProductId($product),
            'billingcycle' => (string) $order->billing_cycle,
            'qty' => 1,
            'configoption' => $configOption,
            'customfield' => (array) ($configSnapshot['customfield'] ?? []),
            'currencyid' => $currencyId,
            'host' => $hostname,
            'password' => $password,
            'checkout' => 0,
        ];

        $osSelectionId = $this->resolveOsSelectionId($product, $configOption);
        if ($osSelectionId > 0) {
            $payload['os'] = ['id' => $osSelectionId];
        }

        return $payload;
    }

    private function resolveExistingHostId(Service $service): int
    {
        $bindingHostId = $this->bindingResolver()->upstreamServiceIdForService($service);
        $provisionData = (array) ($service->provision_data ?? []);

        return (int) (($bindingHostId ?? '') ?: ($provisionData['upstream_host_id'] ?? 0) ?: 0);
    }

    /**
     * Persist upstream references before any later network call can fail.
     *
     * The supplied service instance is updated as well, allowing the core
     * failure path to retain the checkpoint and a retry to verify the existing
     * resource instead of checking out another cart.
     */
    private function checkpointUpstreamProvision(
        ?Service $service,
        Supplier $supplier,
        Product $product,
        int $upstreamInvoiceId,
        array $upstreamHostIds,
        string $requestedHost,
    ): void {
        if (! $service instanceof Service || ! $service->exists) {
            return;
        }

        $freshService = $service->fresh() ?? $service;
        $provisionData = (array) ($freshService->provision_data ?? []);
        $hostIds = array_values(array_filter(array_map('intval', $upstreamHostIds), fn (int $hostId) => $hostId > 0));
        $hostId = (int) ($hostIds[0] ?? $provisionData['upstream_host_id'] ?? 0);

        $freshService->forceFill([
            'provision_data' => array_merge($provisionData, array_filter([
                'provider_key' => ProviderKey::ZJMF_FINANCE_API,
                'supplier_id' => (int) $supplier->id,
                'requested_host' => trim($requestedHost) !== '' ? trim($requestedHost) : null,
                'upstream_invoice_id' => $upstreamInvoiceId > 0 ? $upstreamInvoiceId : null,
                'upstream_host_id' => $hostId > 0 ? $hostId : null,
                'upstream_host_ids' => $hostIds !== [] ? $hostIds : null,
                'upstream_product_id' => $this->resolveProductUpstreamProductId($product),
                'last_provision_attempt_at' => now()->format('Y-m-d H:i:s'),
            ], static fn (mixed $value): bool => $value !== null)),
        ])->save();

        $service->setAttribute('provision_data', $freshService->provision_data);
    }

    /**
     * 上一轮开通失败、本地又没有实例标识时，按主机名把上游可能已建好的实例找回来复用。
     *
     * 为什么必须这一步：`/cart/settle` 一旦成功，上游就已经有一笔订单了；只要本地解析不出
     * 账单号、或请求在返回途中断掉，本地就落不到任何 checkpoint，队列重试会重新走
     * 「加购 → 结算」，上游于是多出一笔一模一样的订单。主机名是本地生成、同一服务恒定的
     * 幂等锚点，用它回查最可靠。
     */
    private function adoptExistingUpstreamHost(Service $service, Supplier $supplier, Order $order, Product $product): void
    {
        $provisionData = (array) ($service->provision_data ?? []);
        $hasPriorAttempt = (int) ($provisionData['upstream_invoice_id'] ?? 0) > 0
            || trim((string) ($provisionData['last_provision_attempt_at'] ?? '')) !== ''
            || trim((string) ($provisionData['provision_error'] ?? '')) !== ''
            || trim((string) ($provisionData['upstream_provision_uncertain_at'] ?? '')) !== '';

        // 首次开通没有「上一轮」可查，直接走正常购买流程。
        if (! $hasPriorAttempt) {
            return;
        }

        $hostname = $this->resolveRequestedHostname($order, $product);
        if ($hostname === '') {
            return;
        }

        try {
            $jwt = $this->transport->login($supplier);
            $hostIds = array_values(array_filter(
                $this->findHostIdsForProvision($supplier, $jwt, (int) ($provisionData['upstream_invoice_id'] ?? 0), $hostname),
                fn (int $hostId): bool => ! $this->upstreamHostBoundToOtherService($hostId, (int) $service->id)
            ));

            if ($hostIds === []) {
                return;
            }

            $hostId = (int) $hostIds[0];
            $this->checkpointUpstreamProvision(
                $service,
                $supplier,
                $product,
                (int) ($provisionData['upstream_invoice_id'] ?? 0),
                [$hostId],
                $hostname
            );

            Log::warning('[ZJMF 财务开通] 上一轮已在上游建出实例，改为复用而不是重新下单', [
                'order_id' => (int) $order->id,
                'service_id' => (int) $service->id,
                'requested_host' => $hostname,
                'upstream_host_id' => $hostId,
            ]);
        } catch (\Throwable $exception) {
            // 有上一轮痕迹却查不动上游：无法确认是否已经建过单，继续结算就是赌博。
            // 与「已绑定实例但回查失败」同一口径——阻断并转人工。
            Log::warning('[ZJMF 财务开通] 回查上一轮上游实例失败，已停止本次开通', [
                'order_id' => (int) $order->id,
                'service_id' => (int) $service->id,
                'requested_host' => $hostname,
                'message' => $exception->getMessage(),
            ]);

            throw new ProvisionRetryNotAllowedException('无法确认上一轮是否已在上游生成实例，已停止自动开通，请先在上游核实');
        }
    }

    /**
     * 该上游实例是否已被别的本地服务占用：占用就不复用，避免把别人的机器绑过来。
     */
    private function upstreamHostBoundToOtherService(int $upstreamHostId, int $serviceId): bool
    {
        if ($upstreamHostId <= 0) {
            return false;
        }

        return ServiceUpstreamBinding::query()
            ->where('upstream_service_id', (string) $upstreamHostId)
            ->where('service_id', '!=', $serviceId)
            ->exists();
    }

    /**
     * 结算已成功但账单号拿不到：上游必然存在一笔订单，本地却无法确认支付状态。
     * 落 uncertain 标记，让编排层的闸门拦住所有自动重试，交管理员核实。
     */
    private function markProvisionUncertain(
        ?Service $service,
        Supplier $supplier,
        Product $product,
        string $requestedHost,
        array $recoveredHostIds,
        string $reason,
    ): void {
        if (! $service instanceof Service || ! $service->exists) {
            return;
        }

        $freshService = $service->fresh() ?? $service;
        $provisionData = (array) ($freshService->provision_data ?? []);
        $recoveredHostId = (int) ($recoveredHostIds[0] ?? 0);

        $freshService->forceFill([
            'provision_data' => array_merge($provisionData, array_filter([
                'provider_key' => ProviderKey::ZJMF_FINANCE_API,
                'supplier_id' => (int) $supplier->id,
                'requested_host' => trim($requestedHost) !== '' ? trim($requestedHost) : null,
                'upstream_host_ids' => $recoveredHostIds !== [] ? array_values($recoveredHostIds) : null,
                'upstream_host_id' => $recoveredHostId > 0 ? $recoveredHostId : null,
                'upstream_product_id' => $this->resolveProductUpstreamProductId($product),
                'upstream_provision_uncertain_at' => now()->format('Y-m-d H:i:s'),
                'upstream_provision_uncertain_reason' => $reason,
                'last_provision_attempt_at' => now()->format('Y-m-d H:i:s'),
            ], static fn (mixed $value): bool => $value !== null)),
        ])->save();

        $service->setAttribute('provision_data', $freshService->provision_data);

        Log::error('[ZJMF 财务开通] 开通结果未确认，已落 uncertain 标记并停止自动重试', [
            'service_id' => (int) $freshService->id,
            'supplier_id' => (int) $supplier->id,
            'requested_host' => $requestedHost,
            'recovered_host_ids' => $recoveredHostIds,
            'reason' => $reason,
        ]);
    }

    private function resolveRequestedHostname(Order $order, Product $product): string
    {
        $configSnapshot = array_merge(
            (array) (($product->purchase_requires ?? [])['upstream_default_config'] ?? []),
            (array) ($order->config_snapshot ?? [])
        );

        return trim((string) ($configSnapshot['hostname'] ?? $order->domain ?? ''));
    }

    private function resolveProductUpstreamProductId(Product $product): int
    {
        $upstreamProductId = $this->bindingResolver()->upstreamProductIdForProduct($product);

        if ($upstreamProductId !== null) {
            return (int) $upstreamProductId;
        }

        throw new BusinessException('商品上游绑定不存在，无法自动开通');
    }

    private function bindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= app(PluginBindingResolver::class);
    }

    private function buildConfigOptionMap(Product $product, array $configSnapshot): array
    {
        $result = [];
        $options = ProductConfigOptionPresenter::present($product->config_options);
        $selectableFieldCounts = $this->selectableFieldCounts($options);

        // present() 补出商品内唯一的 form_key：官网按它提交，config_snapshot
        // 里的键也是它，这里必须同一口径才能取到值。
        foreach ($options as $item) {
            $optionId = $this->resolveOptionId($item);
            $field = $this->parseField($item);
            $type = (int) ($item['option_type'] ?? -1);

            if ($optionId <= 0 || $field === '') {
                continue;
            }

            // 「流量说明」等提示项不参与上游 configoption 提交，即使其 field
            // 与真实规格项重名（上游常见把提示项也标成 cpu）也不能映射。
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
     * 统计真实可提交配置项里每个原始 field 的出现次数。
     *
     * present() 因 field 重名给出的 form_key 可能是 cpu#276032，而名称推导的
     * upstream_default_config 仍使用 cpu。只有该 field 在可提交项里唯一时，
     * 才允许回退读取原始 field，避免把同一个默认值误发给两个真实配置项。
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
     * 先按商品内唯一 form_key 取值；匹配不到时，只有原始 field 唯一才回退。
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

        // 商品名推导的兜底值是紧凑数字（如 1核1G → cpu=1、memory=1），
        // 上游子项文案可能是「1核 vCPU」「1G」（option_name_first 却是 1024）。
        // 数字型兜底值再与子项文案开头的数字比较；已有完整上下文的官网订单
        // 在前面精确匹配阶段就会命中，不受这一步影响。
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
        // （虚拟主机与 CDN 的全部配置项都是 cpu），用 field 会与官网提交的口径不一致。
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

    private function addProductToCart(Supplier $supplier, string $jwt, array $payload, array &$cookieJar): array
    {
        return $this->requestCartWithSession(
            $supplier,
            'POST',
            '/cart/add_to_shop',
            $payload,
            $jwt,
            $cookieJar,
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ]
        );
    }

    private function clearCart(Supplier $supplier, string $jwt, array &$cookieJar): void
    {
        $response = $this->requestCartWithSession(
            $supplier,
            'POST',
            '/cart/clear',
            [],
            $jwt,
            $cookieJar,
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ]
        );

        if ($this->hasSuccessfulUpstreamHttpStatus($response)
            && $this->extractResponseStatus($response) === 400
            && $this->isKnownEmptyCartResponse($response)) {
            return;
        }

        $this->assertUpstreamSuccess($response, [200], '清空上游购物车');
    }

    private function isKnownEmptyCartResponse(array $response): bool
    {
        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));

        return str_contains($message, '该订单已开通')
            && str_contains($message, '请勿重新开通');
    }

    private function requestCartWithSession(
        Supplier $supplier,
        string $method,
        string $uri,
        array|string $payload,
        string $jwt,
        array &$cookieJar,
        array $headers = [],
        array $query = []
    ): array {
        $meta = $this->transport->requestWithMeta(
            $supplier,
            $method,
            $uri,
            $payload,
            $jwt,
            $this->buildCartSessionHeaders($cookieJar, $headers),
            $query
        );

        $this->mergeResponseCookies($cookieJar, (array) ($meta['headers'] ?? []));

        return $this->responseWithHttpCode($meta);
    }

    private function buildCartSessionHeaders(array $cookieJar, array $headers = []): array
    {
        if ($cookieJar === []) {
            return $headers;
        }

        return array_merge($headers, ['Cookie: '.$this->formatCookieJar($cookieJar)]);
    }

    private function formatCookieJar(array $cookieJar): string
    {
        $pairs = [];

        foreach ($cookieJar as $name => $value) {
            $name = trim((string) $name);
            $value = trim((string) $value);

            if ($name !== '' && $value !== '') {
                $pairs[] = "{$name}={$value}";
            }
        }

        return implode('; ', $pairs);
    }

    private function mergeResponseCookies(array &$cookieJar, array $responseHeaders): void
    {
        foreach ($responseHeaders as $header) {
            $line = trim((string) $header);
            if (! str_starts_with(strtolower($line), 'set-cookie:')) {
                continue;
            }

            $cookie = trim(substr($line, strlen('set-cookie:')));
            [$pair, $attributes] = array_pad(explode(';', $cookie, 2), 2, '');
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            $name = trim($name);
            $value = trim($value);

            if ($name === '') {
                continue;
            }

            if ($value === '' || str_contains(strtolower($attributes), 'max-age=0')) {
                unset($cookieJar[$name]);

                continue;
            }

            $cookieJar[$name] = $value;
        }
    }

    private function extractPayload(array $response): array
    {
        return ZjmfUpstreamResponse::payload($response);
    }

    private function extractInvoiceId(array $response, array $payload): int
    {
        $invoice = is_array($payload['invoice'] ?? null) ? $payload['invoice'] : [];

        return (int) (
            $payload['invoiceid']
            ?? $payload['invoice_id']
            ?? $invoice['id']
            ?? $response['invoiceid']
            ?? $response['invoice_id']
            ?? 0
        );
    }

    private function extractCartPosition(array $response, array $payload): int
    {
        foreach ([
            $payload['i'] ?? null,
            $payload['position'] ?? null,
            $response['i'] ?? null,
            $response['position'] ?? null,
            $response['data'] ?? null,
        ] as $candidate) {
            if (is_numeric($candidate) && (int) $candidate >= 0) {
                return (int) $candidate;
            }
        }

        // The standard endpoint omits i on some Mofang Finance releases.
        // The cart is cleared under the supplier-scoped lock before adding one item.
        return 0;
    }

    private function extractHostIds(array $response, array $payload): array
    {
        $hostIds = $payload['hostid']
            ?? $payload['host_id']
            ?? $payload['hostids']
            ?? $payload['host_ids']
            ?? $response['hostid']
            ?? $response['host_id']
            ?? $response['hostids']
            ?? $response['host_ids']
            ?? [];

        if (! is_array($hostIds)) {
            $hostIds = [$hostIds];
        }

        return array_values(array_filter(array_map(
            fn ($value) => is_numeric($value) && (int) $value > 0 ? (int) $value : null,
            $hostIds
        )));
    }

    private function assertUpstreamSuccess(array $response, array $allowedStatuses, string $action): void
    {
        if (array_key_exists(self::UPSTREAM_HTTP_CODE_META_KEY, $response)
            && ! $this->hasSuccessfulUpstreamHttpStatus($response)) {
            $this->throwUpstreamFailure($response, $action);
        }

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

        $this->throwUpstreamFailure($response, $action);
    }

    private function hasSuccessfulUpstreamHttpStatus(array $response): bool
    {
        return ZjmfUpstreamResponse::hasSuccessfulHttpStatus($response);
    }

    private function throwUpstreamFailure(array $response, string $action): never
    {
        $status = $this->extractResponseStatus($response);
        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));
        Log::warning('[ZJMF 财务开通] 返回失败', [
            'action' => $action,
            'status' => $status,
            'http_code' => $response[self::UPSTREAM_HTTP_CODE_META_KEY] ?? null,
            'message' => SensitiveDataSanitizer::sanitizeText($message),
        ]);

        $userMessage = app(ProviderErrorMapper::class)->toUserMessage(ProviderKey::ZJMF_FINANCE_API, $action, $message);

        // 上游加购/结算是唯一的真实库存闸门：命中「库存不足」类文案时用分类异常上抛，
        // 编排层据此校准本地库存快照（上游 qty 只是展示口径）。
        // 用户文案与既有链路完全一致，只是异常类型不同。
        throw UpstreamStockShortageException::matches($message)
            ? new UpstreamStockShortageException($userMessage)
            : new BusinessException($userMessage);
    }

    private function extractResponseStatus(array $response): int
    {
        return ZjmfUpstreamResponse::status($response);
    }

    private function findHostIdsForProvision(Supplier $supplier, string $jwt, int $invoiceId, string $hostname): array
    {
        $response = $this->responseWithHttpCode($this->transport->requestWithMeta(
            $supplier,
            'GET',
            '/host/list',
            [],
            $jwt,
            [],
            [
                'show_type' => 'list',
                'orderby' => 'id',
                'sort' => 'DESC',
            ]
        ));
        $this->assertUpstreamSuccess($response, [200], '查询上游已开通产品');

        $payload = $this->extractPayload($response);
        $hosts = is_array($payload['list'] ?? null) ? $payload['list'] : [];

        return array_values(array_unique(array_filter(array_map(function ($host) use ($invoiceId, $hostname) {
            if (! is_array($host)) {
                return null;
            }

            $domain = trim((string) ($host['domain'] ?? ''));
            $hostInvoiceId = (int) ($host['invoice_id'] ?? $host['invoiceid'] ?? 0);
            $matchesInvoice = $invoiceId > 0 && $hostInvoiceId === $invoiceId;
            $matchesHostname = $hostname !== '' && $domain === $hostname;

            if (! $matchesInvoice && ! $matchesHostname) {
                return null;
            }

            $id = (int) ($host['id'] ?? 0);

            return $id > 0 ? $id : null;
        }, $hosts))));
    }

    /**
     * 保留底层 HTTP 状态，避免上游 4xx/5xx JSON 缺少业务状态码时被误判为成功。
     */
    private function responseWithHttpCode(array $meta): array
    {
        return ZjmfUpstreamResponse::withHttpCode($meta);
    }

    private function assertHostDetailPresent(array $hostDetail, int $hostId): void
    {
        if ($hostDetail !== []) {
            return;
        }

        Log::warning('[ZJMF 财务开通] 上游实例详情为空，已停止标记开通成功', [
            'upstream_host_id' => $hostId,
        ]);

        throw new BusinessException('上游未返回实例详情，无法确认开通结果，请稍后重试或先核实上游实例');
    }

    private function resolveCurrencyId(Order $order, Product $product, array $upstreamProductConfig, int $upstreamProductId): int
    {
        $configSnapshot = (array) ($order->config_snapshot ?? []);
        $candidates = [
            $configSnapshot['currencyid'] ?? null,
            $configSnapshot['currency_id'] ?? null,
            $product->getAttribute('currency_id'),
        ];

        foreach ((array) ($upstreamProductConfig['product_pricings'] ?? []) as $pricing) {
            if (! is_array($pricing)) {
                continue;
            }

            $pricedProductId = (int) ($pricing['relid'] ?? 0);
            if ($pricedProductId > 0 && $pricedProductId !== $upstreamProductId) {
                continue;
            }

            $candidates[] = $pricing['currency'] ?? $pricing['currencyid'] ?? $pricing['currency_id'] ?? null;
        }

        foreach ((array) ($product->config_options ?? []) as $option) {
            foreach ((array) ((array) $option)['sub'] as $subOption) {
                foreach ((array) (((array) $subOption)['pricings'] ?? []) as $pricing) {
                    if (is_array($pricing)) {
                        $candidates[] = $pricing['currency'] ?? $pricing['currencyid'] ?? $pricing['currency_id'] ?? null;
                    }
                }
            }
        }

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                return (int) $candidate;
            }
        }

        throw new BusinessException('无法确定上游商品币种，已停止创建上游订单');
    }

    private function resolveOsSelectionId(Product $product, array $configOption): int
    {
        foreach ((array) ($product->config_options ?? []) as $item) {
            $item = (array) $item;
            if ($this->parseField($item) !== 'os') {
                continue;
            }

            $optionId = $this->resolveOptionId($item);
            $selectionId = $configOption[$optionId] ?? null;
            if (is_numeric($selectionId) && (int) $selectionId > 0) {
                return (int) $selectionId;
            }
        }

        return 0;
    }

    private function generateProvisionPassword(): string
    {
        $chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';

        for ($i = 0; $i < 13; $i++) {
            $password .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return substr($password.'Aa1', 0, 16);
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
