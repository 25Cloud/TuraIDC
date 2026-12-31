<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\Upstream\Contracts\ProvidesBatchStatusSync;
use App\Services\Upstream\Contracts\ProvidesBrowserConsole;
use App\Services\Upstream\Contracts\ProvidesCatalogStockSnapshot;
use App\Services\Upstream\Contracts\ProvidesConsoleAccess;
use App\Services\Upstream\Contracts\ProvidesConsoleActionPolicy;
use App\Services\Upstream\Contracts\ProvidesConsoleCatalog;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\Contracts\ProvidesDirectHostUpgrade;
use App\Services\Upstream\Contracts\ProvidesDirectInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesDirectUpgradeReconciliation;
use App\Services\Upstream\Contracts\ProvidesInstanceSecurityGroups;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\Contracts\ProvidesOrderProvisioning;
use App\Services\Upstream\Contracts\ProvidesProvisioning;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\Contracts\ProvidesSnapshotPolicies;
use App\Services\Upstream\Contracts\ProvidesStatusSync;
use App\Services\Upstream\Contracts\ValidatesUpstreamPurchase;
use Illuminate\Support\Facades\Validator;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsCatalog;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsClient;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsFulfillment;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsInstance;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsMonitor;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsSecurity;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsSnapshots;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsUpgrade;

final class KuaikuaiEcsPlugin implements ProvidesBatchStatusSync, ProvidesBrowserConsole, ProvidesCatalogStockSnapshot, ProvidesConsoleAccess, ProvidesConsoleActionPolicy, ProvidesConsoleRuntime, ProvidesDirectHostUpgrade, ProvidesDirectInvoiceRenewal, ProvidesDirectUpgradeReconciliation, ProvidesInstanceSecurityGroups, ProvidesManagedProductImport, ProvidesOrderProvisioning, ProvidesRenewal, ProvidesSnapshotPolicies, ValidatesUpstreamPurchase
{
    public const KEY = 'kuaikuai_ecs';

    public const CAPABILITIES = [
        ProvidesConsoleCatalog::class, ProvidesProvisioning::class, ProvidesOrderProvisioning::class,
        ProvidesRenewal::class, ProvidesDirectInvoiceRenewal::class, ProvidesStatusSync::class,
        ProvidesBatchStatusSync::class, ProvidesConsoleRuntime::class, ProvidesConsoleAccess::class,
        ProvidesBrowserConsole::class, ProvidesConsoleActionPolicy::class, ValidatesUpstreamPurchase::class,
        ProvidesManagedProductImport::class, ProvidesCatalogStockSnapshot::class,
        ProvidesDirectHostUpgrade::class, ProvidesInstanceSecurityGroups::class, ProvidesSnapshotPolicies::class,
        ProvidesDirectUpgradeReconciliation::class,
    ];

    private readonly KuaikuaiEcsClient $client;

    private readonly KuaikuaiEcsCatalog $catalog;

    private readonly KuaikuaiEcsInstance $instance;

    private readonly KuaikuaiEcsFulfillment $fulfillment;

    private array $productsBySupplier = [];

    private array $imagesBySupplier = [];

    private array $configurationRulesBySupplier = [];

    public function __construct()
    {
        $this->client = new KuaikuaiEcsClient;
        $this->catalog = new KuaikuaiEcsCatalog($this->client);
        $this->instance = new KuaikuaiEcsInstance($this->client);
        $this->fulfillment = new KuaikuaiEcsFulfillment($this->client, $this->catalog, $this->instance);
    }

    public function execute(array $request): array
    {
        $action = (string) ($request['action'] ?? '');
        $capability = (string) ($request['payload']['capability'] ?? '');
        $supported = in_array($capability, self::CAPABILITIES, true);
        $data = match ($action) {
            'server.metadata' => ['key' => self::KEY, 'label' => '快快弹性云', 'capabilities' => self::CAPABILITIES],
            'server.supports' => ['supported' => $supported],
            'server.resolve_capability' => ['resolved' => $supported ? $this : null],
            'server.supplier_form_schema' => $this->supplierFormSchema(),
            'server.health_check' => ['healthy' => true, 'message' => '快快弹性云插件加载正常'],
            'server.supplier.refresh_card' => $this->checkSupplier($request['context']['supplier'] ?? null),
            'server.supplier.bulk_connect' => $this->bulkConnect($request['context']['supplier'] ?? null, $request['payload'] ?? []),
            default => null,
        };

        return ['success' => $data !== null, 'action' => $action, 'message' => $data === null ? '不支持的插件动作' : '', 'data' => $data ?? []];
    }

    public function supplierFormSchema(): array
    {
        $fields = [
            ['key' => 'access_key', 'label' => '访问密钥（API Key）', 'type' => 'password', 'required' => true, 'secret' => true],
            ['key' => 'api_key', 'label' => '签名密钥（API Secret）', 'type' => 'password', 'required' => true, 'secret' => true],
        ];

        return ['help' => '每个代理账号配置一次，可批量按目录月租价上架多个套餐。', 'fields' => $fields];
    }

    public function login(Supplier $supplier): string
    {
        $this->client->assertConfigured($supplier);

        return self::KEY;
    }

    public function renderCard(Supplier $supplier, array $context = []): array
    {
        $remote = $context['remote'] ?? [];

        return [
            'title' => (string) $supplier->name,
            'subtitle' => '快快弹性云',
            'fields' => [['key' => 'lines', 'label' => '可用线路', 'value' => $remote['lines'] ?? '待检测']],
            'actions' => [
                ['key' => 'refresh_card', 'label' => '检测', 'action' => 'supplier.remote_metric.refresh', 'request_action' => 'server.supplier.refresh_card'],
                ['key' => 'bulk_connect', 'label' => '批量对接', 'action' => 'supplier.batch_connect', 'request_action' => 'server.supplier.bulk_connect'],
            ],
        ];
    }

    private function checkSupplier(mixed $supplier): array
    {
        throw_if(! $supplier instanceof Supplier, new BusinessException('缺少快快供应商配置'));
        $lines = $this->catalog->lines($supplier);
        throw_if($lines === [], new BusinessException('快快代理账号尚未开放可用线路'));

        return ['remote' => ['lines' => collect($lines)->take(12)->map(fn ($name, $id) => "{$name}（{$id}）")->implode('；')]];
    }

    private function bulkConnect(mixed $supplier, array $payload): array
    {
        throw_if(! $supplier instanceof Supplier || (int) $supplier->status !== 1, new BusinessException('请选择已启用的快快供应商'));
        $autoCreate = ! empty($payload['auto_create_groups']);
        $validator = Validator::make($payload, [
            'product_ids' => ['required', 'array', 'min:1', 'max:100'],
            'product_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'default_status' => ['required', 'integer', 'in:1'],
            'first_product_group_code' => ['required', 'string', 'max:50'],
            'first_product_group_id' => ['required', 'integer', 'min:1'],
            'auto_create_groups' => ['sometimes', 'boolean'],
            'second_product_group_id' => [$autoCreate ? 'nullable' : 'required', 'integer', 'min:1'],
            'third_product_group_id' => $autoCreate ? ['prohibited'] : ['required', 'integer', 'min:1'],
        ], [
            'product_ids.*' => '快快套餐编号无效或重复',
            'product_ids.max' => '单次最多对接 100 个套餐',
        ]);
        throw_if($validator->fails(), new BusinessException($autoCreate
            ? '自动创建目录时请选择一级或二级分类及套餐（单次最多 100 项），并确认对接后上架'
            : '请选择有效的三级商品分类及套餐（单次最多 100 项），并确认对接后上架'));

        return app(ProductCatalogService::class)->bulkConnectSupplierProducts($supplier, $validator->validated());
    }

    public function completePricing(array $pricing): array
    {
        $monthly = $this->catalog->positiveMoney($pricing[BillingCycle::MONTHLY] ?? null, '本站月售价');
        foreach (BillingCycle::EXTENDED_MONTHS as $cycle => $months) {
            $pricing[$cycle] ??= $this->catalog->formatMoney($monthly * $months);
        }

        return $pricing;
    }

    public function prepareProductImport(array $catalogProduct): array
    {
        $spec = $this->catalog->normalizeSpec($catalogProduct['purchase_spec'] ?? null);
        throw_if((int) ($catalogProduct['stock'] ?? 0) <= 0, new BusinessException('快快套餐已售罄，未上架'));
        $price = $this->catalog->formatMoney($this->catalog->positiveMoney($catalogProduct['monthly_price'] ?? null, '快快套餐默认月售价'));

        return [
            'pricing' => $this->completePricing([BillingCycle::MONTHLY => $price]),
            'product_config' => ['purchase_spec' => $spec, 'max_monthly_cost' => $price],
            'cpu_model' => $catalogProduct['cpu_model_name'] ?? '',
        ];
    }

    public function purchaseLine(string $parent, string $child, string $model): array
    {
        // 自动目录只剥离与实际在售机型一致的后缀，手工线路保留原名。
        $name = $child;
        if ($model !== '' && $child === $model) {
            $name = $parent;
        } elseif ($model !== '' && str_ends_with($child, ' · '.$model)) {
            $name = trim(substr($child, 0, -strlen(' · '.$model))) ?: $child;
        }

        // 按快快公开选购页的线路归属。未知线路保留在全部和其他地区。
        $region = match (true) {
            (bool) preg_match('/^(?:中国香港|香港|深圳|广州)/u', $name) => 'south',
            (bool) preg_match('/^(?:泉州|厦门|济南|宁波)/u', $name) => 'east',
            str_starts_with($name, '十堰') => 'central',
            (bool) preg_match('/^(?:美国洛杉矶|洛杉矶)/u', $name) => 'overseas',
            default => match ($parent) {
                '华南地区' => 'south',
                '华东地区' => 'east',
                '华中地区' => 'central',
                '海外地区', '海外' => 'overseas',
                default => 'other',
            },
        };

        return ['name' => $name, 'region' => $region];
    }

    public function validateProductSale(array $bindingConfig, array $pricing, array $options, bool $autoSetup): void
    {
        $this->catalog->normalizeSpec($bindingConfig['purchase_spec'] ?? null);
        $this->catalog->positiveMoney($bindingConfig['max_monthly_cost'] ?? null, '月采购上限');
        $this->catalog->positiveMoney($pricing[BillingCycle::MONTHLY] ?? null, '本站月售价');
        throw_if(! $autoSetup || array_filter(array_diff_key($pricing, BillingCycle::EXTENDED_MONTHS), fn ($amount) => (float) $amount > 0) !== [],
            new BusinessException('快快商品上架须开启自动开通，且只能设置支持的计费周期'));
        foreach ($options as $option) {
            if (($option['field'] ?? '') === 'os' && empty($option['hidden'])) {
                foreach ((array) ($option['sub'] ?? []) as $image) {
                    if (! empty($image['option_name_first']) && empty($image['hidden'])) {
                        return;
                    }
                }
            }
        }
        throw new BusinessException('请先同步并启用至少一个公共镜像');
    }

    public function getProductCatalog(Supplier $supplier): array
    {
        $products = $this->products($supplier);
        $groups = [];
        foreach ($products as $product) {
            $lineId = (string) $product['purchase_spec']['line_id'];
            $groups[$lineId] ??= ['key' => $lineId, 'label' => $product['group_name'], 'items' => []];
            $groups[$lineId]['items'][] = $product;
        }

        return ['products' => array_values($products), 'groups' => array_values($groups)];
    }

    private function products(Supplier $supplier): array
    {
        $supplierId = (int) $supplier->id;
        if (isset($this->productsBySupplier[$supplierId])) {
            return $this->productsBySupplier[$supplierId];
        }

        $lines = $this->catalog->lines($supplier);
        $plans = $this->catalog->allPlans($supplier, array_keys($lines));
        $inventory = $plans === [] ? [] : $this->catalog->inventory($supplier);
        $products = [];
        foreach ($plans as $id => ['spec' => $spec, 'plan' => $plan]) {
            $plan['line_name'] = $lines[$spec['line_id']];
            $this->configurationRulesBySupplier[$supplierId][$id] = $plan['configuration_rules'] ?? [];
            $products[$id] = $this->catalog->product($id, $spec, $plan, $this->catalog->stock($spec, $plan, $inventory));
        }

        return $this->productsBySupplier[$supplierId] = $products;
    }

    public function getProductConfigTemplate(Supplier $supplier, int $productId): array
    {
        $product = $this->products($supplier)[$productId] ?? null;
        throw_if($product === null, new BusinessException('快快套餐已变更或无法唯一识别'));
        $images = $this->imagesBySupplier[$supplier->id] ??= $this->catalog->images($supplier);

        return $this->catalog->template($product, $images, $this->configurationRulesBySupplier[$supplier->id][$productId] ?? []);
    }

    public function fetchBatchProductConfigOptions(Supplier $supplier, array $ids, int $chunkSize = 8, ?float $deadline = null): array
    {
        $products = $this->products($supplier);
        $result = [];
        foreach ($ids as $id) {
            if (isset($products[$id])) {
                $result[$id] = $this->getProductConfigTemplate($supplier, (int) $id)['config_options'];
            }
        }

        return $result;
    }

    public function fetchBatchProductStocks(Supplier $supplier, array $ids, int $chunkSize = 8): array
    {
        $products = $this->products($supplier);
        $result = [];
        foreach ($ids as $requestedId) {
            $value = (int) ($products[$requestedId]['stock'] ?? 0);
            $result[$requestedId] = ['stock' => $value, 'qty' => $value, 'stock_control' => 1];
        }

        return $result;
    }

    public function validatePurchase(Supplier $supplier, Product $product, string $billingCycle, array $config, int $quantity): void
    {
        $this->client->assertConfigured($supplier);
        $this->fulfillment->validatePurchase($supplier, $product, $billingCycle, $config, $quantity);
    }

    public function provisionOrder(Order $order, Supplier $supplier, ?Service $existingService = null): array
    {
        return $this->fulfillment->provision($order, $supplier, $existingService);
    }

    public function directRenewalCycles(): array
    {
        return array_keys(BillingCycle::EXTENDED_MONTHS);
    }

    public function renewInstance(Supplier $supplier, string $instanceId, string $billingCycle): array
    {
        return $this->fulfillment->renew($supplier, $instanceId, $billingCycle);
    }

    public function validateRenewal(Supplier $supplier, Service $service, string $instanceId, string $billingCycle): void
    {
        $this->fulfillment->validateRenewal($supplier, $service, $instanceId, $billingCycle);
    }

    public function syncServiceStatuses(Supplier $supplier, array $items, int $chunkSize = 10): array
    {
        $services = [];
        foreach ($items as $item) {
            try {
                $data = $this->instance->detail($supplier, (string) $item['host_id']);
                $services[$item['service_id']] = ['host' => $this->instance->host($supplier, $data), 'runtime' => $this->instance->runtime($data)];
            } catch (BusinessException $exception) {
                $services[$item['service_id']] = ['error' => $exception->getMessage()];
            }
        }

        return ['services' => $services];
    }

    public function consoleActions(): array
    {
        return ['on', 'off', 'reboot', 'password_reset', 'reinstall', 'vnc', 'upgrade'];
    }

    public function upgradeOptions(Service $service, Supplier $supplier, string $id): array
    {
        return (new KuaikuaiEcsUpgrade($this->client, $this->catalog, $this->instance))->options($service, $supplier, $id);
    }

    public function quoteUpgrade(Service $service, Supplier $supplier, string $id, int $productId, string $cycle): array
    {
        return (new KuaikuaiEcsUpgrade($this->client, $this->catalog, $this->instance))->quote($service, $supplier, $id, $productId, $cycle);
    }

    public function fulfillUpgrade(Service $service, Supplier $supplier, string $id, Order $order): void
    {
        (new KuaikuaiEcsUpgrade($this->client, $this->catalog, $this->instance))->fulfill($service, $supplier, $id, $order);
    }

    public function reconcileDirectUpgradeSuccess(Service $service, Supplier $supplier, string $hostId, Order $order, array $data): array
    {
        return (new KuaikuaiEcsUpgrade($this->client, $this->catalog, $this->instance))
            ->reconcileSuccess($service, $supplier, $hostId, $order, $data);
    }

    public function instanceSecurityGroups(Service $service, Supplier $supplier, string $id): array
    {
        return (new KuaikuaiEcsSecurity($this->client, $service, $supplier, $id))->groups();
    }

    public function instanceSecurityAction(Service $service, Supplier $supplier, string $id, string $action, array $payload): array
    {
        return $this->ok((new KuaikuaiEcsSecurity($this->client, $service, $supplier, $id))->action($action, $payload));
    }

    public function getSnapshots(Supplier $supplier, string $id, ?string $session = null): array
    {
        return $this->ok((new KuaikuaiEcsSnapshots($this->client, $supplier, $id))->panel());
    }

    public function createSnapshot(Supplier $supplier, string $id, array $data, ?string $session = null): array
    {
        (new KuaikuaiEcsSnapshots($this->client, $supplier, $id))->create($data);

        return $this->ok([], '快照创建任务已提交');
    }

    public function deleteSnapshot(Supplier $supplier, string $id, int $snapshotId, ?string $session = null): array
    {
        (new KuaikuaiEcsSnapshots($this->client, $supplier, $id))->change($snapshotId, false);

        return $this->ok([], '删除任务已提交');
    }

    public function restoreSnapshot(Supplier $supplier, string $id, int $snapshotId, ?string $session = null): array
    {
        (new KuaikuaiEcsSnapshots($this->client, $supplier, $id))->change($snapshotId, true);

        return $this->ok([], '回滚任务已提交，实例数据将被覆盖');
    }

    public function snapshotPolicyPanel(Service $service, Supplier $supplier, string $id): array
    {
        return (new KuaikuaiEcsSnapshots($this->client, $supplier, $id))->policyPanel($service);
    }

    public function snapshotPolicies(Service $service, Supplier $supplier, string $id): array
    {
        return (new KuaikuaiEcsSnapshots($this->client, $supplier, $id))->policies($service);
    }

    public function changeSnapshotPolicy(Service $service, Supplier $supplier, string $id, array $data): void
    {
        (new KuaikuaiEcsSnapshots($this->client, $supplier, $id))->changePolicy($service, $data);
    }

    public function getHostDetail(Supplier $supplier, string $id, ?string $session = null): array
    {
        return $this->ok(['host' => $this->instance->host($supplier, $this->instance->detail($supplier, $id))]);
    }

    public function getModuleStatus(Supplier $supplier, string $id, string $type = 'host', ?string $session = null): array
    {
        throw_if(! in_array($type, ['host', 'reinstall'], true), new BusinessException('快快未提供此任务的查询接口'));

        return $this->ok($this->instance->runtime($this->instance->detail($supplier, $id), $type));
    }

    public function getSupportedModules(Supplier $supplier, string $id, ?string $session = null): array
    {
        return $this->ok([['function' => 'charts', 'name' => '图表', 'select' => KuaikuaiEcsMonitor::TYPES]]);
    }

    public function getMonitorChart(Supplier $supplier, string $id, array $query, ?string $session = null): array
    {
        $type = (string) ($query['type'] ?? '');

        return $this->getMonitorCharts($supplier, $id, [$type => $query])[$type]['response'];
    }

    public function getMonitorCharts(Supplier $supplier, string $id, array $queries, ?string $session = null): array
    {
        return (new KuaikuaiEcsMonitor($this->client))->charts($supplier, $id, $queries);
    }

    public function powerAction(Supplier $supplier, string $id, string $action, ?string $session = null): array
    {
        $op = match ($action) {
            'on' => 1,
            'off' => 2,
            'reboot' => 3,
            default => throw new BusinessException('快快不支持该电源动作'),
        };
        $this->client->request($supplier, 'instance/control', ['instance_id' => KuaikuaiEcsClient::instanceId($id), 'operate' => $op]);

        return $this->ok([], '电源操作已提交');
    }

    public function resetPassword(Supplier $supplier, string $id, string $password, ?string $session = null): array
    {
        $this->client->request($supplier, 'instance/reset_pwd', [
            'instance_id' => KuaikuaiEcsClient::instanceId($id), 'password' => $this->client->encryptPassword($supplier, $password), 'type' => 1,
        ]);

        return $this->ok([], '密码重置已提交');
    }

    public function getReinstallOptions(Supplier $supplier, string $id, ?string $session = null): array
    {
        KuaikuaiEcsClient::instanceId($id);
        $images = array_values($this->catalog->images($supplier));

        return $this->ok(['os' => array_map(static fn (array $image): array => [
            'id' => $image['id'], 'os_id' => $image['id'], 'name' => $image['name'], 'os_type' => $image['group'],
        ], $images)]);
    }

    public function reinstall(Supplier $supplier, string $id, string $osId, ?string $session = null): array
    {
        $id = KuaikuaiEcsClient::instanceId($id);
        throw_if(! isset($this->catalog->images($supplier)[$osId]), new BusinessException('请选择启用的快快公共镜像'));
        $this->client->request($supplier, 'instance/reinstall', [
            'instance_id' => $id, 'mirror_type' => 1, 'mirror_id' => $osId, 'install_type' => 1,
        ]);

        return $this->ok([], '重装任务已提交');
    }

    public function getVncUrl(Supplier $supplier, string $id, ?string $session = null): array
    {
        $id = KuaikuaiEcsClient::instanceId($id);
        $data = $this->client->request($supplier, 'instance/console', ['instance_id' => $id]);
        $url = (string) ($data['url'] ?? '');
        $parts = parse_url($url);
        throw_if(($data['instance_id'] ?? '') !== $id || ! filter_var($url, FILTER_VALIDATE_URL)
            || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']), new BusinessException('快快未返回有效的远程控制台地址'));

        return $this->ok(['url' => $url]);
    }

    private function ok(array $data, string $message = ''): array
    {
        return ['status' => 200, 'msg' => $message, 'data' => $data];
    }
}
