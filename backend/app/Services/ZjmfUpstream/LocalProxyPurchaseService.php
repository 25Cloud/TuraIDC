<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\InvoiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Finance\CheckoutService;
use App\Services\Provisioning\ProvisionService;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;

/** 财务本地代理每步都会重新登录。购物车按下游主机隔离，结算后只以原账单为准。 */
final class LocalProxyPurchaseService
{
    public function __construct(
        private readonly LocalProxyQuoteService $quotes,
        private readonly LocalProxyVpcService $vpcs,
        private readonly CheckoutService $checkout,
        private readonly ProvisionService $provisioning,
        private readonly V10CartService $reservations,
        private readonly CreditService $credit,
    ) {}

    public function purchase(User $user, array $ids, string $action, array $data, string $ip): array
    {
        if ($action === 'clear' && $data === []) {
            return [];
        }
        $product = (int) $data['direct_upstream_product_id'];
        if (! in_array($product, $ids, true) || $data['product_uid'] !== LocalProxySnapshot::productUid($product)) {
            throw new BusinessException('商品不可用');
        }

        $url = DownstreamOrderIdentity::normalizeSite($data['downstream_url']) ?? throw new BusinessException('下游站点地址无效');
        $host = (int) $data['downstream_host_id'];
        $client = (int) $data['downstream_client_id'];
        $node = (int) $data['direct_upstream_node_id'];
        $token = strtolower($data['downstream_token']);
        $key = DownstreamOrderIdentity::localKey((int) $user->id, $url, $host);
        $identity = DownstreamOrderIdentity::localIdentity($key, $client, $token, $node, $product);
        $snapshot = [
            'product_uid' => $data['product_uid'], 'config_version' => (int) $data['config_version'],
            'config_hash' => $data['config_hash'], 'config_version_source' => $data['config_version_source'],
        ];
        $site = compact('key', 'identity', 'url', 'host', 'client', 'node', 'token', 'snapshot');

        if ($action === 'pay') {
            $invoice = $this->find($user, $key);
            if (! $invoice || (int) $invoice->id !== (int) $data['invoiceid']) {
                throw new BusinessException('原账单不存在');
            }
            $binding = $this->binding($invoice, $identity);
            if ((int) $invoice->status !== InvoiceStatus::PAID) {
                LocalProxyAccess::assertPurchaseEnabled();
                $this->quotes->assertPaymentEnabled($invoice, $binding);
                $stored = $binding->payload['snapshot'] ?? null;
                if (! is_array($stored) || LocalProxySnapshot::digest($this->snapshotCore($stored)) !== LocalProxySnapshot::digest($this->snapshotCore($snapshot))) {
                    throw new BusinessException('snapshot_stale');
                }
                $this->credit->payOrRecover($invoice, $user, $identity);
            }

            return $this->result($invoice->refresh(), $identity);
        }

        return Cache::lock('zjmf:local:lock:'.$key, 60)->block(3, function () use ($user, $action, $site, $key, $identity, $snapshot, $data, $ip) {
            $invoice = $this->find($user, $key);
            if ($invoice) {
                if ($action === 'add') {
                    throw new BusinessException('该主机已有订单，请重新查单');
                }

                return $this->result($invoice, $identity);
            }
            LocalProxyAccess::assertPurchaseEnabled();
            $cache = Cache::store('redis_volatile');
            $slot = 'zjmf:local:cart:'.$key;
            $cart = $cache->get($slot);
            if (is_array($cart) && ($cart['identity'] ?? null) !== $identity) {
                throw new BusinessException('下游绑定不一致');
            }
            if ($action === 'clear') {
                $this->checkSite((int) $user->id, $site);
                $cache->put($slot, compact('identity', 'snapshot'), 120);

                return [];
            }
            if (! is_array($cart) || ($cart['snapshot'] ?? null) !== $snapshot) {
                throw new BusinessException('加购已失效，请重新查单');
            }
            if ($action === 'add') {
                $item = $this->quotes->cartItem($user, $data, $snapshot);
                if (isset($cart['item']) && $this->selection($cart['item']) !== $this->selection($item)) {
                    $cache->forget($slot);
                    throw new BusinessException('存在交错加购，请重新查单');
                }
                if (isset($item['local_vpc'])) {
                    $this->vpcs->claim($item['local_vpc'], $user, (int) $item['product_id'], (int) $snapshot['config_version'], $identity);
                }
                $cache->put($slot, $cart + ['item' => $item], 120);

                return [];
            }
            if ($action !== 'settle' || ! is_array($cart['item'] ?? null)) {
                throw new BusinessException('请先加购商品');
            }
            $invoice = $this->settle($user, $site, $cart['item'], $ip);
            $cache->forget($slot);

            return $this->result($invoice, $identity);
        });
    }

    private function find(User $user, string $key): ?Invoice
    {
        return Invoice::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
    }

    private function selection(array $item): array
    {
        return array_intersect_key($item, array_flip(['product_id', 'billing_cycle', 'config', 'selection', 'export_hash', 'local_vpc']));
    }

    private function checkSite(int $userId, array $site, bool $lock = false): void
    {
        $other = ZjmfUpstreamBinding::query()->where('user_id', $userId)
            ->where('downstream_id', $site['host'])->where('downstream_token', $site['token'])
            ->where('payload->downstream_system_type', 'finance')
            ->where('payload->upstream_protocol', 'local')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($other && $other->downstream_url !== $site['url']) {
            throw new BusinessException('该主机已绑定其他站点地址，请核对原订单');
        }
    }

    private function settle(User $user, array $site, array $item, string $ip): Invoice
    {
        $this->quotes->checkItem($user, $item, $site['snapshot']);
        try {
            return $this->checkout->create((int) $user->id, $item, [
                'idempotency_key' => $site['key'], 'trace_id' => $site['key'], 'ip_address' => $ip,
                'isolate_external_order' => true, 'exclude_setup_fee_from_renewal' => true,
                'enforce_upstream_purchase_fingerprint' => true,
            ], function (Invoice $invoice, Product $product) use ($site, $item): void {
                if ((int) $product->stock >= 0 && ($invoice->config_snapshot['stock_reserved'] ?? null) !== 1) {
                    throw new BusinessException('商品库存不足');
                }
                // 建单、预扣库存、预留服务和写入绑定必须同时成功。锁内再查一次跨站复用和配置。
                $buyer = User::query()->lockForUpdate()->findOrFail($invoice->user_id);
                $this->checkSite((int) $buyer->id, $site, true);
                $this->quotes->checkItem($buyer, $item, $site['snapshot'], true);
                if ($this->quotes->isIsolatedItem($invoice, $item)
                    && (config('services.zjmf_upstream.local_purchase_enabled') !== true
                        || config('services.zjmf_upstream.local_vpc_enabled') !== true)) {
                    throw new BusinessException('当前主控未提供独立客户隔离，本地代理暂不开放 VPC/固定 NAT 新购开通');
                }
                $service = $this->provisioning->reserveDownstreamService($invoice, $product);
                $fields = $this->quotes->provisionFields($invoice, $item, $site);
                if ($fields) {
                    $order = $invoice->order;
                    if (! $order instanceof Order) {
                        throw new BusinessException('原订单不存在');
                    }
                    $order->forceFill(['config_snapshot' => $fields + (array) $order->config_snapshot])->saveOrFail();
                }
                $binding = ZjmfUpstreamBinding::query()->create([
                    'user_id' => $invoice->user_id, 'service_id' => $service->id, 'invoice_id' => $invoice->id,
                    'downstream_url' => $site['url'], 'downstream_id' => $site['host'], 'downstream_token' => $site['token'],
                    'payload' => [
                        'downstream_system_type' => 'finance', 'upstream_protocol' => 'local',
                        'direct_upstream_node_id' => $site['node'], 'downstream_client_id' => $site['client'],
                        'identity' => $site['identity'], 'amount' => Money::format($invoice->amount),
                        'item' => $this->selection($item), 'snapshot' => $site['snapshot'],
                    ],
                ]);
                $this->captureFixedNatBackup($binding, $buyer, $product, $item);
            });
        } catch (UniqueConstraintViolationException $error) {
            return $this->find($user, $site['key']) ?? throw $error;
        }
    }

    private function binding(Invoice $invoice, ?string $identity): ZjmfUpstreamBinding
    {
        $bindings = ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->limit(2)->get();
        $binding = $bindings->first();
        if (! DownstreamOrderIdentity::isLocalPurchase($invoice) || $bindings->count() !== 1
            || ! $binding instanceof ZjmfUpstreamBinding || ! $binding->isFinanceLocal()
            || ! DownstreamOrderIdentity::bindingMatches($invoice, $binding)
            || ($identity !== null && ! hash_equals((string) ($binding->payload['identity'] ?? ''), $identity))
            || ! $binding->service_id || (int) $binding->service_id !== (int) $invoice->service_id) {
            throw new BusinessException('下游订单绑定不一致');
        }
        if (! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE, InvoiceStatus::PAID], true)) {
            throw new BusinessException('该下游订单已关闭，请核对原账单');
        }
        $this->reservations->assertReservation($invoice, $binding);
        if ((int) $invoice->status !== InvoiceStatus::PAID && ! DownstreamOrderIdentity::matchesAmount($invoice, $binding)) {
            throw new BusinessException('原订单金额已变更，请核对原账单');
        }

        return $binding;
    }

    /** @return array<string, mixed> */
    private function snapshotCore(array $snapshot): array
    {
        return array_intersect_key($snapshot, array_flip([
            'product_uid', 'config_version', 'config_hash', 'config_version_source',
        ]));
    }

    /**
     * 固定 NAT 新购：仅在服务端已登记可信财务站点且页面与当前原单版本/摘要完全一致时，
     * 把捕获的最小旧镜像映射写入原购买绑定；未登记不编造，已有备份不被重复/重试覆盖。
     */
    private function captureFixedNatBackup(
        ZjmfUpstreamBinding $binding,
        User $buyer,
        Product $product,
        array $item,
    ): void {
        $cloud = new V10CloudOptions($product, app(V10ProductOptions::class)->definitions($product));
        if ($cloud->fixedNatAclLimit() <= 0 && (int) ($item['config']['nat_acl_limit'] ?? 0) <= 0) {
            return;
        }
        $initialPayload = is_array($binding->payload) ? $binding->payload : [];
        $initialSnapshot = is_array($initialPayload['snapshot'] ?? null) ? $initialPayload['snapshot'] : [];
        if (array_key_exists('previous_nat', $initialSnapshot)) {
            return;
        }
        [$snapshotPayload] = app(LocalProxySnapshot::class)->build($cloud, $buyer);
        $images = is_array($snapshotPayload['image'] ?? null) ? $snapshotPayload['image'] : [];
        $version = (int) ($initialSnapshot['config_version'] ?? 0);
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $backup = app(LocalProxyImageMap::class)->capture($binding, $images, $version, $hostUid);
        if ($backup === null) {
            return;
        }

        $fresh = ZjmfUpstreamBinding::query()->lockForUpdate()->find($binding->id);
        if (! $fresh instanceof ZjmfUpstreamBinding
            || (int) $fresh->user_id !== (int) $buyer->id
            || (int) $fresh->invoice_id !== (int) $binding->invoice_id
            || (int) $fresh->service_id !== (int) $binding->service_id) {
            throw new BusinessException('固定 NAT 镜像备份与原订单绑定不一致');
        }
        $invoice = Invoice::query()->lockForUpdate()->find($fresh->invoice_id);
        $order = $invoice instanceof Invoice ? Order::query()->lockForUpdate()->find($invoice->order_id) : null;
        if (! $invoice instanceof Invoice || ! $order instanceof Order
            || (int) $invoice->user_id !== (int) $buyer->id || (int) $invoice->product_id !== (int) $product->id
            || (int) $invoice->service_id !== (int) $fresh->service_id
            || (int) $order->user_id !== (int) $buyer->id || (int) $order->product_id !== (int) $product->id
            || (int) $order->service_id !== (int) $fresh->service_id) {
            throw new BusinessException('固定 NAT 镜像备份与原订单不一致');
        }
        $payload = is_array($fresh->payload) ? $fresh->payload : [];
        $snapshot = is_array($payload['snapshot'] ?? null) ? $payload['snapshot'] : [];
        if (array_key_exists('previous_nat', $snapshot)) {
            // 并发/重试已有持久备份：不覆盖为后抓取到的较新值。
            return;
        }
        if (($snapshot['config_version'] ?? null) !== $version || ($snapshot['config_hash'] ?? null) !== ($initialSnapshot['config_hash'] ?? null)) {
            throw new BusinessException('固定 NAT 镜像备份与原单快照不一致');
        }
        $snapshot['previous_nat'] = $backup;
        $payload['snapshot'] = $snapshot;
        $fresh->payload = $payload;
        $fresh->saveOrFail();
    }

    private function result(Invoice $invoice, ?string $identity): array
    {
        $binding = $this->binding($invoice, $identity);
        $paid = (int) $invoice->status === InvoiceStatus::PAID;
        $data = [
            'invoiceid' => (int) $invoice->id, 'orderid' => (int) $invoice->order_id,
            'total' => Money::format($invoice->amount), 'paid' => $paid,
        ];
        if (! $paid) {
            return $data + ['hostid' => []];
        }
        $result = $this->reservations->paidPurchaseResult($invoice, $binding, (int) $binding->service_id);
        $status = $result['data']['domainstatus'];
        if (! in_array($status, ['Active', 'Pending'], true)) {
            throw new BusinessException($result['msg']);
        }

        // 原版会保存已支付待开通的主机编号，后续按编号查询状态。未付时不能提前返回该编号。
        return $data + ['hostid' => [(int) $binding->service_id], 'domainstatus' => $status];
    }
}
