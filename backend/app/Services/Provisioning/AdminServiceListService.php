<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Constants\ServiceStatus;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Support\DatabaseSchema;
use App\Support\ServiceHostname;
use App\Support\SqlLike;
use App\Support\UpstreamInstanceId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class AdminServiceListService
{
    public function __construct(
        private readonly ?ProductDisplayNameResolver $productDisplayNameResolver = null,
        private ?PluginBindingResolver $bindingResolver = null,
    ) {}

    /**
     * 管理端全量服务分页列表
     */
    public function paginate(array $filters = []): array
    {
        $pageSize = min(max((int) ($filters['page_size'] ?? 20), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);

        $query = Service::query()
            ->select([
                'id',
                'user_id',
                'product_id',
                'order_id',
                'invoice_id',
                'name',
                'domain',
                'billing_cycle',
                'amount',
                'status',
                'provision_data',
                'expires_at',
                'created_at',
                'auto_renew',
            ])
            ->with([
                'user:id,nickname,email,phone,status',
                // custom_display_name 必须一起 select：ProductDisplayNameResolver 在属性缺失时
                // 会退回按商品 ID 单查该列，列表每行一次 SELECT（52 行 = 52 次额外查询）。
                'product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires,custom_display_name',
                'product.productGroup:id,second_product_group_id,name,description,slug',
                'product.productGroup.secondProductGroup:id,first_product_group_id,name,description,slug',
                'product.productGroup.secondProductGroup.firstProductGroup:id,code,name,description,slug',
                'order:id,order_no,status,paid_at',
                'invoice:id,invoice_no,service_id,order_id,product_spec_snapshot,status,paid_at',
                'invoices:id,invoice_no,service_id,order_id,product_spec_snapshot,status,paid_at',
            ]);

        // 关键词搜索：服务名、主机名、主机 ID、IP、用户、账单等服务相关信息
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $this->applyKeywordSearch($query, $keyword);
        }

        // 状态筛选
        $status = $filters['status'] ?? '';
        if ($status !== '' && $status !== null) {
            $query->where('status', (int) $status);
        }

        $paginator = $query->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);
        $serviceIds = array_map(static fn (Service $service): int => (int) $service->id, $paginator->items());

        return [
            // 只读作用域要包住**整页**而不是每行：它内部的供应商绑定/商品绑定缓存
            // 在作用域退出时清空，包在单行上等于每行重新查一遍（20 行就是 20 次
            // service_upstream_bindings 的四表 join）。包到外层后再一次性预载绑定，
            // 整页只剩 1 条绑定查询。
            'list' => $this->bindingResolver()->withReadScope(function () use ($paginator, $serviceIds): array {
                $this->bindingResolver()->preloadServiceBindings($serviceIds);
                // 快照同样逐行查（每行各一次运行时 + 连接快照），一并批量预载。
                $this->bindingResolver()->preloadServiceSnapshots($serviceIds, true);

                return collect($paginator->items())
                    ->map(fn (Service $service) => $this->buildRow($service))
                    ->values()
                    ->all();
            }),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ];
    }

    private function transform(Service $service): array
    {
        // 单条渲染（详情页等）仍各自开作用域；列表走上面整页共享的那个。
        return $this->bindingResolver()->withReadScope(fn (): array => $this->buildRow($service));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRow(Service $service): array
    {
        $provisionData = $this->serviceProvisionData($service, includeSecrets: true);
        $connection = $this->resolveConnection($provisionData);
        $hostIps = $this->resolveHostIps($provisionData, $connection);
        $invoice = $this->resolvePrimaryInvoice($service);
        $order = $invoice ? null : $service->order;
        $productDisplayName = $this->resolveProductDisplayName($service);

        return [
            'id' => $service->id,
            'service_id' => (int) $service->id,
            'instance_id' => (int) $service->id,
            'name' => (string) $service->name,
            'product_display_name' => $productDisplayName,
            'product_full_path' => $this->resolveServiceProductPath($service, $productDisplayName),
            'domain' => ServiceHostname::resolveDisplayDomain($service, $provisionData),
            'requested_hostname' => (string) ($provisionData['requested_host'] ?? ''),
            'custom_hostname' => ServiceHostname::custom($provisionData),
            'has_custom_hostname' => ServiceHostname::hasCustom($provisionData),
            'status' => (int) $service->status,
            'status_label' => ServiceStatus::label((int) $service->status, $provisionData),
            'billing_cycle' => (string) $service->billing_cycle,
            'amount' => number_format((float) $service->amount, 2, '.', ''),
            'expires_at' => $service->expires_at?->format('Y-m-d H:i:s'),
            'created_at' => $service->created_at?->format('Y-m-d H:i:s'),
            'auto_renew' => (bool) $service->auto_renew,
            'upstream_host_id' => UpstreamInstanceId::normalize($provisionData['upstream_host_id'] ?? null) ?? 0,
            'upstream_host_id_text' => (string) ($provisionData['upstream_host_id'] ?? ''),
            'upstream_host_ids' => $this->normalizeStringList($provisionData['upstream_host_ids'] ?? []),
            'dedicated_ip' => (string) ($provisionData['dedicated_ip'] ?? ''),
            'host_ips' => $hostIps,
            'internal_ip' => (string) ($provisionData['internal_ip'] ?? ''),
            'host_username' => (string) ($provisionData['username'] ?? ($connection['username'] ?? '')),
            'connection' => [
                'hostname' => (string) ($connection['hostname'] ?? ''),
                'username' => (string) ($connection['username'] ?? ''),
                'internal_ip' => (string) ($connection['internal_ip'] ?? ''),
                'port' => (int) (($connection['port'] ?? 0) ?: 0),
            ],
            'os' => (string) ($provisionData['os'] ?? ''),
            'user' => [
                'id' => (int) ($service->user?->id ?? 0),
                'username' => (string) ($service->user?->nickname ?? ''),
                'email' => (string) ($service->user?->email ?? ''),
                'phone' => (string) ($service->user?->phone ?? ''),
                'status' => (int) ($service->user?->status ?? 0),
            ],
            'product' => [
                'id' => (int) ($service->product?->id ?? 0),
                'name' => (string) ($service->product?->name ?? ''),
                'type' => (string) ($service->product?->product_type ?? ''),
            ],
            'order' => [
                'id' => (int) ($order?->id ?? 0),
                'order_no' => (string) ($order?->order_no ?? ''),
            ],
            'invoice' => [
                'id' => (int) ($invoice?->id ?? 0),
                'invoice_no' => (string) ($invoice?->invoice_no ?? ''),
                'status' => (int) ($invoice?->status ?? 0),
                'paid_at' => $invoice?->paid_at?->format('Y-m-d H:i:s'),
            ],
        ];
    }

    private function resolveConnection(array $provisionData): array
    {
        $plainConnection = is_array($provisionData['connection'] ?? null)
            ? (array) $provisionData['connection']
            : [];
        $secretConnection = $this->readConnectionSecret($provisionData);
        $snapshotConnection = [
            'hostname' => $provisionData['hostname'] ?? ($provisionData['connection_cached_hostname'] ?? ''),
            'username' => $provisionData['username'] ?? '',
            'internal_ip' => $provisionData['internal_ip'] ?? '',
            'port' => $provisionData['port'] ?? ($provisionData['nat_remote_port'] ?? 0),
        ];
        $connection = array_merge($snapshotConnection, $secretConnection, $plainConnection);

        return [
            'hostname' => trim((string) ($connection['hostname'] ?? '')),
            'username' => trim((string) ($connection['username'] ?? '')),
            'internal_ip' => trim((string) ($connection['internal_ip'] ?? '')),
            'port' => (int) (($connection['port'] ?? 0) ?: 0),
        ];
    }

    private function resolveHostIps(array $provisionData, array $connection): array
    {
        return collect([
            $provisionData['dedicated_ip'] ?? '',
            $provisionData['internal_ip'] ?? '',
            $connection['internal_ip'] ?? '',
            ...(array) ($provisionData['assigned_ips'] ?? []),
        ])
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn (string $value) => $value !== '')
            ->unique()
            ->values()
            ->all();
    }

    private function normalizeStringList(mixed $value): array
    {
        if (! is_array($value)) {
            $value = $value === null || $value === '' ? [] : [$value];
        }

        return collect($value)
            ->map(fn ($item) => trim((string) $item))
            ->filter(fn (string $item) => $item !== '')
            ->values()
            ->all();
    }

    private function applyKeywordSearch(Builder $query, string $keyword): void
    {
        $likeKeyword = SqlLike::contains($keyword);
        $numericKeyword = $this->extractNumericKeyword($keyword);

        $query->where(function (Builder $builder) use ($keyword, $likeKeyword, $numericKeyword) {
            $builder->where('name', 'like', $likeKeyword)
                ->orWhere('domain', 'like', $likeKeyword);

            $snapshotMatchedServiceIds = $this->resolveSnapshotMatchedServiceIds($keyword);
            if ($snapshotMatchedServiceIds !== []) {
                $builder->orWhereIn('id', $snapshotMatchedServiceIds);
            }

            if ($numericKeyword !== null) {
                $builder->orWhere('id', $numericKeyword)
                    ->orWhere('user_id', $numericKeyword)
                    ->orWhere('order_id', $numericKeyword)
                    ->orWhere('invoice_id', $numericKeyword);
            }

            $builder
                ->orWhereHas('product', function (Builder $productQuery) use ($likeKeyword) {
                    $productQuery->where('name', 'like', $likeKeyword);
                })
                ->orWhereHas('order', function (Builder $orderQuery) use ($likeKeyword, $numericKeyword) {
                    $orderQuery->where(function (Builder $innerQuery) use ($likeKeyword, $numericKeyword) {
                        if ($numericKeyword !== null) {
                            $innerQuery->where('id', $numericKeyword)
                                ->orWhere('service_id', $numericKeyword);
                        }

                        $this->orWhereKeyword($innerQuery, 'order_no', $likeKeyword, $numericKeyword !== null);
                    });
                })
                ->orWhereHas('invoice', function (Builder $invoiceQuery) use ($likeKeyword, $numericKeyword) {
                    $this->applyInvoiceKeywordSearch($invoiceQuery, $likeKeyword, $numericKeyword);
                })
                ->orWhereHas('invoices', function (Builder $invoiceQuery) use ($likeKeyword, $numericKeyword) {
                    $this->applyInvoiceKeywordSearch($invoiceQuery, $likeKeyword, $numericKeyword);
                })
                ->orWhereHas('user', function (Builder $userQuery) use ($likeKeyword, $numericKeyword) {
                    $userQuery->where(function (Builder $innerQuery) use ($likeKeyword, $numericKeyword) {
                        if ($numericKeyword !== null) {
                            $innerQuery->where('id', $numericKeyword);
                        }

                        $this->orWhereKeyword($innerQuery, 'nickname', $likeKeyword, $numericKeyword !== null);
                        $innerQuery->orWhere('email', 'like', $likeKeyword)
                            ->orWhere('phone', 'like', $likeKeyword)
                            ->orWhere('real_name', 'like', $likeKeyword);
                    });
                });
        });
    }

    private function applyInvoiceKeywordSearch(Builder $query, string $likeKeyword, ?int $numericKeyword): void
    {
        $query->where(function (Builder $innerQuery) use ($likeKeyword, $numericKeyword) {
            if ($numericKeyword !== null) {
                $innerQuery->where('id', $numericKeyword)
                    ->orWhere('service_id', $numericKeyword)
                    ->orWhere('order_id', $numericKeyword);
            }

            $this->orWhereKeyword($innerQuery, 'invoice_no', $likeKeyword, $numericKeyword !== null);
            $innerQuery->orWhere('product_spec_snapshot', 'like', $likeKeyword);
        });
    }

    private function orWhereKeyword(Builder $query, string $column, string $likeKeyword, bool $hasPreviousCondition): void
    {
        if ($hasPreviousCondition) {
            $query->orWhere($column, 'like', $likeKeyword);

            return;
        }

        $query->where($column, 'like', $likeKeyword);
    }

    private function extractNumericKeyword(string $keyword): ?int
    {
        $normalized = trim($keyword);
        if (preg_match('/^(?:id[:：#]?\s*)?(\d+)$/i', $normalized, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private function resolveSnapshotMatchedServiceIds(string $keyword): array
    {
        $likeKeyword = SqlLike::contains($keyword);
        $ids = collect();

        $ids = $ids->merge(DB::table('service_upstream_bindings')
            ->where(function ($query) use ($likeKeyword): void {
                $query->where('upstream_service_id', 'like', $likeKeyword)
                    ->orWhere('upstream_account_id', 'like', $likeKeyword)
                    ->orWhere('status_snapshot', 'like', $likeKeyword)
                    ->orWhere('runtime_snapshot_json', 'like', $likeKeyword)
                    ->orWhere('connection_snapshot_json', 'like', $likeKeyword);
            })
            ->limit(500)
            ->pluck('service_id'));

        if (DatabaseSchema::hasTableOrView('service_runtime_snapshots')) {
            $ids = $ids->merge(DB::table('service_runtime_snapshots')
                ->where(function ($query) use ($likeKeyword): void {
                    $query->where('status_key', 'like', $likeKeyword)
                        ->orWhere('status_text', 'like', $likeKeyword)
                        ->orWhere('resource_json', 'like', $likeKeyword)
                        ->orWhere('metrics_json', 'like', $likeKeyword)
                        ->orWhere('snapshot_json', 'like', $likeKeyword);
                })
                ->limit(500)
                ->pluck('service_id'));
        }

        if (DatabaseSchema::hasTableOrView('service_connection_snapshots')) {
            $ids = $ids->merge(DB::table('service_connection_snapshots')
                ->where(function ($query) use ($likeKeyword): void {
                    $query->where('hostname', 'like', $likeKeyword)
                        ->orWhere('ip_address', 'like', $likeKeyword)
                        ->orWhere('connection_json', 'like', $likeKeyword);
                })
                ->limit(500)
                ->pluck('service_id'));
        }

        return $ids
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function readConnectionSecret(array $provisionData): array
    {
        $payload = trim((string) ($provisionData['connection_secret'] ?? ''));
        if ($payload === '') {
            return [];
        }

        try {
            $decoded = json_decode(Crypt::decryptString($payload), true);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function resolveServiceProductPath(Service $service, string $productDisplayName): string
    {
        $leafGroup = $service->product?->productGroup;
        $clean = [];
        foreach ([
            trim((string) ($leafGroup?->secondProductGroup?->firstProductGroup?->name ?? '')),
            trim((string) ($leafGroup?->secondProductGroup?->name ?? '')),
            trim((string) ($leafGroup?->name ?? '')),
            trim((string) $productDisplayName),
        ] as $segment) {
            $segment = trim((string) $segment);
            if ($segment === '' || in_array($segment, $clean, true)) {
                continue;
            }
            $clean[] = $segment;
        }

        return $clean !== [] ? implode('/', $clean) : $productDisplayName;
    }

    private function resolveProductDisplayName(Service $service): string
    {
        $provisionData = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $changedProductId = (int) ($provisionData['last_product_change_to_id'] ?? 0);

        // 管理端改绑过且当前商品就是最新改绑目标：按当前商品目录口径解析展示名，
        // 与用户端/详情保持一致；未改绑或改绑目标不是当前商品时仍沿用购买快照名。
        if ($changedProductId > 0 && $changedProductId === (int) $service->product_id) {
            $currentDisplayName = $this->resolveCurrentProductDisplayName($service);
            if ($currentDisplayName !== '') {
                return $currentDisplayName;
            }
        }

        $invoiceDisplayName = trim((string) ($this->resolvePrimaryInvoice($service)?->product_spec_snapshot ?? ''));
        if ($invoiceDisplayName !== '') {
            return $invoiceDisplayName;
        }

        $orderDisplayName = trim((string) ($service->order?->display_product_name ?? ''));
        if ($orderDisplayName !== '' && $orderDisplayName !== '未配置规格') {
            return $orderDisplayName;
        }

        return $this->resolveCurrentProductDisplayName($service);
    }

    private function resolveCurrentProductDisplayName(Service $service): string
    {
        if ($service->product instanceof Product) {
            $resolved = $this->resolveProductDisplayNameResolver()->resolveForProduct(
                $service->product,
                (array) ($service->order?->config_snapshot ?? [])
            );

            return trim((string) ($resolved['product_display_name'] ?? ''));
        }

        return '';
    }

    private ?ProductDisplayNameResolver $resolvedDisplayNameResolver = null;

    private function resolveProductDisplayNameResolver(): ProductDisplayNameResolver
    {
        // 每次 new 会丢掉解析器自带的 customDisplayNameCache，列表页因此按行重复查 products
        return $this->resolvedDisplayNameResolver
            ??= ($this->productDisplayNameResolver ?? app(ProductDisplayNameResolver::class));
    }

    private function serviceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->bindingResolver()->serviceProvisionProjection($service, $includeSecrets);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $includeSecrets
            ? $provisionData
            : $this->bindingResolver()->sanitizeServiceProvisionData($provisionData);
    }

    private function bindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= app(PluginBindingResolver::class);
    }

    private function resolvePrimaryInvoice(Service $service): ?Invoice
    {
        if ($service->invoice) {
            return $service->invoice;
        }

        return $service->invoices
            ->sortByDesc('id')
            ->first();
    }
}
