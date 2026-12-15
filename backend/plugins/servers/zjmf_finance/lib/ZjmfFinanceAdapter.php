<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Models\Order;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\Upstream\Contracts\ProvidesBatchStatusSync;
use App\Services\Upstream\Contracts\ProvidesConsoleAccess;
use App\Services\Upstream\Contracts\ProvidesConsoleCatalog;
use App\Services\Upstream\Contracts\ProvidesConsoleNetwork;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\Contracts\ProvidesConsoleSecurity;
use App\Services\Upstream\Contracts\ProvidesContextualRenewalRecovery;
use App\Services\Upstream\Contracts\ProvidesHostSuspension;
use App\Services\Upstream\Contracts\ProvidesHostTermination;
use App\Services\Upstream\Contracts\ProvidesInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesOrderProvisioning;
use App\Services\Upstream\Contracts\ProvidesRenewableCycleFiltering;
use App\Services\Upstream\Contracts\ProvidesScheduledAuthRefresh;
use App\Services\Upstream\Contracts\ProvidesStatusSync;
use App\Services\Upstream\Contracts\ProvidesSupplierBalance;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;

final class ZjmfFinanceAdapter implements ProvidesBatchStatusSync, ProvidesConsoleAccess, ProvidesConsoleCatalog, ProvidesConsoleNetwork, ProvidesConsoleRuntime, ProvidesConsoleSecurity, ProvidesContextualRenewalRecovery, ProvidesHostSuspension, ProvidesHostTermination, ProvidesInvoiceRenewal, ProvidesOrderProvisioning, ProvidesRenewableCycleFiltering, ProvidesScheduledAuthRefresh, ProvidesStatusSync, ProvidesSupplierBalance
{
    private readonly ZjmfFinanceTransport $transport;

    private readonly ZjmfCatalogService $catalogService;

    private readonly ZjmfProvisionService $provisionService;

    private readonly ZjmfRenewService $renewService;

    private readonly ZjmfStatusService $statusService;

    private readonly ZjmfConsoleService $consoleService;

    private readonly ZjmfNetworkService $networkService;

    private readonly ZjmfSecurityService $securityService;

    private readonly ZjmfProductConfigGateway $productConfigGateway;

    public function __construct(
        HostingPanelApiTransport $transport,
        ZjmfCloudConfigTemplate $cloudConfigTemplate,
        private readonly ZjmfProductTypeMapper $productTypeMapper = new ZjmfProductTypeMapper,
        ?ZjmfFinanceTransport $zjmfTransport = null,
        ?ZjmfCatalogService $catalogService = null,
        ?ZjmfProvisionService $provisionService = null,
        ?ZjmfRenewService $renewService = null,
        ?ZjmfStatusService $statusService = null,
        ?ZjmfConsoleService $consoleService = null,
        ?ZjmfNetworkService $networkService = null,
        ?ZjmfSecurityService $securityService = null,
        ?ZjmfProductConfigGateway $productConfigGateway = null,
    ) {
        $this->transport = $zjmfTransport ?? new ZjmfFinanceTransport(
            $transport,
            new ZjmfAuthManager($transport)
        );
        $this->productConfigGateway = $productConfigGateway ?? new ZjmfProductConfigGateway($this->transport);
        $this->catalogService = $catalogService ?? new ZjmfCatalogService(
            $this->transport,
            $cloudConfigTemplate,
            $this->productTypeMapper,
            $this->productConfigGateway,
        );
        $this->provisionService = $provisionService ?? new ZjmfProvisionService(
            $this->transport,
            null,
            $this->productConfigGateway,
        );
        $this->renewService = $renewService ?? new ZjmfRenewService($this->transport);
        $this->statusService = $statusService ?? new ZjmfStatusService($this->transport);
        $this->consoleService = $consoleService ?? new ZjmfConsoleService($this->transport);
        $this->networkService = $networkService ?? new ZjmfNetworkService($this->transport, $this->consoleService);
        $this->securityService = $securityService ?? new ZjmfSecurityService($this->transport);
    }

    public function login(Supplier $supplier): string
    {
        return $this->transport->login($supplier);
    }

    public function refreshJwt(Supplier $supplier): string
    {
        return $this->transport->refreshJwt($supplier);
    }

    public function loginResponse(Supplier $supplier): array
    {
        return $this->transport->loginResponse($supplier);
    }

    public function getUserProfile(Supplier $supplier): array
    {
        return $this->transport->getUserProfile($supplier);
    }

    public function getBalance(Supplier $supplier): array
    {
        return $this->transport->getBalance($supplier);
    }

    public function getProductCatalog(Supplier $supplier): array
    {
        return $this->catalogService->getProductCatalog($supplier);
    }

    public function hydrateSelectedPricing(Supplier $supplier, array $products, array $selectedIds): array
    {
        return $this->catalogService->hydrateSelectedPricing($supplier, $products, $selectedIds);
    }

    /**
     * 给选中商品补试用配置（/cart/all 不含 ontrial，逐商品从 get_product_config 取）。
     * 与 hydrateSelectedPricing 同语义：能力端口在 Adapter 上转发，ProductSyncService
     * 通过 method_exists 探测后调用。
     */
    public function hydrateSelectedTrial(Supplier $supplier, array $products, array $selectedIds): array
    {
        return $this->catalogService->hydrateSelectedTrial($supplier, $products, $selectedIds);
    }

    public function fetchRealConfigOptions(Supplier $supplier, int $productId): array
    {
        return $this->catalogService->fetchRealConfigOptions($supplier, $productId);
    }

    public function fetchBatchProductConfigOptions(Supplier $supplier, array $productIds, int $chunkSize = 8): array
    {
        return $this->catalogService->fetchBatchProductConfigOptions($supplier, $productIds, $chunkSize);
    }

    public function fetchBatchProductStocks(Supplier $supplier, array $productIds, int $chunkSize = 8): array
    {
        return $this->catalogService->fetchBatchProductStocks($supplier, $productIds, $chunkSize);
    }

    public function getProductConfigTemplate(Supplier $supplier, int $productId): array
    {
        return $this->catalogService->getProductConfigTemplate($supplier, $productId);
    }

    public function provisionOrder(Order $order, Supplier $supplier, ?Service $existingService = null): array
    {
        return $this->provisionService->provisionOrder($order, $supplier, $existingService);
    }

    public function getProductProvisionConfig(Supplier $supplier, int $productId): array
    {
        return $this->provisionService->getProductProvisionConfig($supplier, $productId);
    }

    /**
     * 当前供应商实际生效的版本/接口档位（含实测回退结果）。
     */
    public function compatibilityProfile(Supplier $supplier): ZjmfCompatibilityProfile
    {
        return ZjmfCompatibilityProfile::fromSupplier($supplier);
    }

    /**
     * 读单个上游商品的配置（新老接口自动切换），返回 cart/get_product_config 同结构。
     *
     * @return array<string, mixed>
     */
    public function fetchProductConfig(Supplier $supplier, int $productId): array
    {
        return $this->productConfigGateway->fetch($supplier, $productId);
    }

    public function renewHost(Supplier $supplier, int $hostId, string $billingCycle): array
    {
        return $this->renewService->renewHost($supplier, $hostId, $billingCycle);
    }

    /**
     * 上游认可的该主机可续周期；null 表示上游不可达，调用方应回退本地周期集合。
     *
     * @return list<string>|null
     */
    public function renewableCycles(Supplier $supplier, int $hostId): ?array
    {
        return $this->renewService->renewableCycles($supplier, $hostId);
    }

    public function renewServiceInvoice(Supplier $supplier, int $hostId, string $billingCycle): array
    {
        return $this->renewService->renewServiceInvoice($supplier, $hostId, $billingCycle);
    }

    public function recoverRenewInvoice(Supplier $supplier, int $hostId, int $upstreamInvoiceId): ?array
    {
        return $this->renewService->recoverRenewInvoice($supplier, $hostId, $upstreamInvoiceId);
    }

    public function recoverRenewInvoiceWithContext(
        Supplier $supplier,
        int $hostId,
        int $upstreamInvoiceId,
        array $recoveryContext = [],
    ): ?array {
        return $this->renewService->recoverRenewInvoiceWithContext($supplier, $hostId, $upstreamInvoiceId, $recoveryContext);
    }

    public function syncServiceStatuses(Supplier $supplier, array $items, int $chunkSize = 10): array
    {
        return $this->statusService->syncServiceStatuses($supplier, $items, $chunkSize);
    }

    public function getHostDetail(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->getHostDetail($supplier, $hostId, $jwt);
    }

    public function getVncUrl(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->getVncUrl($supplier, $hostId, $jwt);
    }

    public function powerAction(Supplier $supplier, int $hostId, string $action, ?string $jwt = null): array
    {
        return $this->consoleService->powerAction($supplier, $hostId, $action, $jwt);
    }

    public function suspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->suspendHost($supplier, $hostId, $jwt);
    }

    public function unsuspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->unsuspendHost($supplier, $hostId, $jwt);
    }

    public function terminateHost(Supplier $supplier, int $hostId, string $reason = '', ?string $jwt = null): array
    {
        return $this->networkService->terminateHost($supplier, $hostId, $reason, $jwt);
    }

    public function getModuleStatus(Supplier $supplier, int $hostId, string $type = 'host', ?string $jwt = null): array
    {
        return $this->consoleService->getModuleStatus($supplier, $hostId, $type, $jwt);
    }

    public function getReinstallOptions(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->getReinstallOptions($supplier, $hostId, $jwt);
    }

    public function resetPassword(Supplier $supplier, int $hostId, string $password, ?string $jwt = null): array
    {
        return $this->consoleService->resetPassword($supplier, $hostId, $password, $jwt);
    }

    public function reinstall(Supplier $supplier, int $hostId, string $osId, ?string $jwt = null): array
    {
        return $this->consoleService->reinstall($supplier, $hostId, $osId, $jwt);
    }

    /**
     * 进入救援系统（魔方财务 func=rescue_system）。
     *
     * 服务层按 is_callable 探测方法名，此前驱动缺这个方法，救援按钮会回退到
     * 我们自家的 /v1/hosts/{id}/module/rescue —— 魔方上游没有该路由，必然 404。
     */
    public function rescue(Supplier $supplier, int $hostId, string $system, ?string $jwt = null, ?string $tempPassword = null): array
    {
        return $this->consoleService->rescue($supplier, $hostId, $system, $jwt, $tempPassword);
    }

    /** 退出救援系统（魔方财务 func=exit_rescue）。 */
    public function exitRescue(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->exitRescue($supplier, $hostId, $jwt);
    }

    /** 重装任务进度（GET /dcim/resintall_status）。 */
    public function getReinstallStatus(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->getReinstallStatus($supplier, $hostId, $jwt);
    }

    /** 取消正在执行的任务（POST /dcim/cancel_task）。 */
    public function cancelTask(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->cancelTask($supplier, $hostId, $jwt);
    }

    /** 上游模块声明的按钮（含 custom 自定义功能，如退出救援）。 */
    public function getModuleButtons(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->getModuleButtons($supplier, $hostId, $jwt);
    }

    /** 按日流量用量（GET /host/trafficusage）。 */
    public function getTrafficUsage(Supplier $supplier, int $hostId, array $query = [], ?string $jwt = null): array
    {
        return $this->consoleService->getTrafficUsage($supplier, $hostId, $query, $jwt);
    }

    /** 购买重装次数（POST /dcim/buy_reinstall_times）。 */
    public function buyReinstallTimes(Supplier $supplier, int $hostId, int $quantity = 1, ?string $jwt = null): array
    {
        return $this->consoleService->buyReinstallTimes($supplier, $hostId, $quantity, $jwt);
    }

    public function getSupportedModules(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->getSupportedModules($supplier, $hostId, $jwt);
    }

    /**
     * 上游 host/header 的原始载荷（含 module_* 字段），供中间层透传给自己的下游。
     *
     * @return array<string, mixed>
     */
    public function getHostHeaderPayload(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->consoleService->getHostHeaderPayload($supplier, $hostId, $jwt);
    }

    public function getMonitorChart(Supplier $supplier, int $hostId, array $query, ?string $jwt = null): array
    {
        return $this->consoleService->getMonitorChart($supplier, $hostId, $query, $jwt);
    }

    public function getMonitorCharts(Supplier $supplier, int $hostId, array $queries, ?string $jwt = null): array
    {
        return $this->consoleService->getMonitorCharts($supplier, $hostId, $queries, $jwt);
    }

    public function fetchCustomModulePage(
        Supplier $supplier,
        int $hostId,
        string $moduleKey,
        ?string $jwt = null,
        string $apiUrl = '',
    ): string {
        return $this->consoleService->fetchCustomModulePage($supplier, $hostId, $moduleKey, $jwt, $apiUrl);
    }

    public function getHostUpgradeConfigOptions(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->networkService->getHostUpgradeConfigOptions($supplier, $hostId, $jwt);
    }

    public function previewHostConfigUpgrade(Supplier $supplier, int $hostId, array $configOption, ?string $jwt = null): array
    {
        return $this->networkService->previewHostConfigUpgrade($supplier, $hostId, $configOption, $jwt);
    }

    public function checkoutHostConfigUpgrade(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->networkService->checkoutHostConfigUpgrade($supplier, $hostId, $jwt);
    }

    public function getHostUpgradePromoPreview(Supplier $supplier, int $hostId, string $promoCode, ?string $jwt = null): array
    {
        return $this->networkService->getHostUpgradePromoPreview($supplier, $hostId, $promoCode, $jwt);
    }

    public function removeHostUpgradePromoCode(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->networkService->removeHostUpgradePromoCode($supplier, $hostId, $jwt);
    }

    public function getHostUpgradeOptions(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->networkService->getHostUpgradeOptions($supplier, $hostId, $jwt);
    }

    public function previewHostUpgrade(Supplier $supplier, int $hostId, int $productId, string $billingCycle, ?string $jwt = null): array
    {
        return $this->networkService->previewHostUpgrade($supplier, $hostId, $productId, $billingCycle, $jwt);
    }

    public function applyHostUpgradePromoCode(Supplier $supplier, int $hostId, string $promoCode, ?string $jwt = null): array
    {
        return $this->networkService->applyHostUpgradePromoCode($supplier, $hostId, $promoCode, $jwt);
    }

    public function checkoutHostUpgrade(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->networkService->checkoutHostUpgrade($supplier, $hostId, $jwt);
    }

    public function buyFlowPacket(Supplier $supplier, string $rootUrl, int $flowPacketId, int $hostId, ?string $jwt = null): array
    {
        return $this->networkService->buyFlowPacket($supplier, $rootUrl, $flowPacketId, $hostId, $jwt);
    }

    public function fundInvoice(Supplier $supplier, int $invoiceId, ?string $jwt = null, string $action = '支付上游账单'): array
    {
        return $this->networkService->fundInvoice($supplier, $invoiceId, $jwt, $action);
    }

    public function purchaseTrafficPackage(
        Supplier $supplier,
        int $hostId,
        string $mode,
        array $configOption,
        int $flowPacketId,
        string $rootUrl,
        ?string $jwt = null,
    ): array {
        return $this->networkService->purchaseTrafficPackage($supplier, $hostId, $mode, $configOption, $flowPacketId, $rootUrl, $jwt);
    }

    public function purchaseHostUpgrade(Supplier $supplier, int $hostId, int $productId, string $billingCycle, string $promoCode = '', ?string $jwt = null): array
    {
        return $this->networkService->purchaseHostUpgrade($supplier, $hostId, $productId, $billingCycle, $promoCode, $jwt);
    }

    public function submitCustomModuleAction(Supplier $supplier, string $endpoint, array $payload, ?string $jwt = null): array
    {
        return $this->securityService->submitCustomModuleAction($supplier, $endpoint, $payload, $jwt);
    }

    public function getCustomModuleActionEndpoint(Supplier $supplier, int $hostId): string
    {
        return $this->consoleService->getCustomModuleActionEndpoint($supplier, $hostId);
    }

    public function post(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
    {
        return $this->transport->post($supplier, $uri, $payload, $jwt, $headers, $query);
    }

    public function get(Supplier $supplier, string $uri, ?string $jwt = null, array $query = [], array $headers = []): array
    {
        return $this->transport->get($supplier, $uri, $jwt, $query, $headers);
    }

    public function getText(Supplier $supplier, string $uri, ?string $jwt = null, array $query = [], array $headers = []): string
    {
        return $this->transport->getText($supplier, $uri, $jwt, $query, $headers);
    }

    public function parallelGet(Supplier $supplier, array $requests, ?string $jwt = null, array $headers = []): array
    {
        return $this->transport->parallelGet($supplier, $requests, $jwt, $headers);
    }

    public function put(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
    {
        return $this->transport->put($supplier, $uri, $payload, $jwt, $headers, $query);
    }

    public function delete(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
    {
        return $this->transport->delete($supplier, $uri, $payload, $jwt, $headers, $query);
    }

    public function requestText(
        Supplier $supplier,
        string $method,
        string $uri,
        array|string $payload = [],
        ?string $jwt = null,
        array $headers = [],
        array $query = []
    ): string {
        return $this->transport->requestText($supplier, $method, $uri, $payload, $jwt, $headers, $query);
    }

    public function request(
        Supplier $supplier,
        string $method,
        string $uri,
        array|string $payload = [],
        ?string $jwt = null,
        array $headers = [],
        array $query = []
    ): array {
        return $this->transport->request($supplier, $method, $uri, $payload, $jwt, $headers, $query);
    }

    /**
     * @return array<int, string>
     */
    public static function explicitlyDeclaredBridgeMethods(): array
    {
        return [
            'login',
            'refreshJwt',
            'loginResponse',
            'getUserProfile',
            'getBalance',
            'getProductCatalog',
            'getProductConfigTemplate',
            'fetchRealConfigOptions',
            'fetchBatchProductConfigOptions',
            'fetchBatchProductStocks',
            'provisionOrder',
            'getProductProvisionConfig',
            'renewHost',
            'renewServiceInvoice',
            'recoverRenewInvoice',
            'recoverRenewInvoiceWithContext',
            'syncServiceStatuses',
            'getHostDetail',
            'getVncUrl',
            'powerAction',
            'suspendHost',
            'unsuspendHost',
            'getModuleStatus',
            'getReinstallOptions',
            'resetPassword',
            'reinstall',
            'rescue',
            'exitRescue',
            'getReinstallStatus',
            'cancelTask',
            'getModuleButtons',
            'getTrafficUsage',
            'buyReinstallTimes',
            'getSupportedModules',
            'getMonitorChart',
            'getMonitorCharts',
            'fetchCustomModulePage',
            'getHostHeaderPayload',
            'getHostUpgradeConfigOptions',
            'previewHostConfigUpgrade',
            'checkoutHostConfigUpgrade',
            'getHostUpgradePromoPreview',
            'removeHostUpgradePromoCode',
            'getHostUpgradeOptions',
            'previewHostUpgrade',
            'applyHostUpgradePromoCode',
            'checkoutHostUpgrade',
            'buyFlowPacket',
            'fundInvoice',
            'purchaseTrafficPackage',
            'purchaseHostUpgrade',
            'submitCustomModuleAction',
            'getCustomModuleActionEndpoint',
            'post',
            'get',
            'getText',
            'parallelGet',
            'put',
            'delete',
            'requestText',
            'request',
        ];
    }
}
