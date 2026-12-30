<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\InvoiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Finance\CheckoutService;
use App\Services\Provisioning\ProvisionService;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;

/** 财务选择 V10 时，订单号用真实订单 ID，host_ids 用本系统预留的服务 ID。 */
final class V10CloudPurchaseService
{
    public function __construct(
        private readonly V10CloudCart $cart,
        private readonly V10CatalogService $catalog,
        private readonly V10CloudQuoteService $quotes,
        private readonly CheckoutService $checkout,
        private readonly ProvisionService $provisioning,
        private readonly V10CartService $reservations,
        private readonly CreditService $credit,
    ) {}

    public function clear(User $user, string $session, array $data): array
    {
        $result = ['status' => 200, 'msg' => '请求成功'];
        if ($data === []) {
            // 选配页的试加购不落购物车，空参清理不能删除同一供应商正在开通的商品。
            return $result;
        }

        $site = $this->site($user, $data);
        $invoice = $this->find($user, $site['key']);
        if ($invoice) {
            return $this->order($invoice, $session, $site['identity']);
        }

        $this->requireNewPurchase();
        $this->checkSite((int) $user->id, $site);
        $this->cart->begin($session, $site['identity']);

        return $result;
    }

    public function add(User $user, string $session, array $data, bool $trial): array
    {
        $cloud = $this->catalog->cloud((int) $data['product_id']);
        if ($trial || ! $this->cart->add($session, fn () => $this->quotes->cartItem($cloud, $user, $data))) {
            $this->quotes->quote($cloud, $user, $data);
        }

        return ['status' => 200, 'msg' => '商品校验成功'];
    }

    public function settle(User $user, string $session, array $data, string $ip): array
    {
        $site = $this->site($user, $data);
        $key = $site['key'];
        $invoice = $this->find($user, $key);
        $item = $this->cart->take($session, $site['identity'], $invoice !== null);
        if ($invoice && $item === null) {
            return $this->order($invoice, $session, $site['identity']);
        }

        $this->requireNewPurchase();
        $hash = hash('sha256', json_encode([$item['product_id'], $item['billing_cycle'], $item['config'], $item['selection']], JSON_THROW_ON_ERROR));
        if ($invoice) {
            return $this->order($invoice, $session, $site['identity'], $hash);
        }
        $this->assertAutomatic($this->catalog->cloud($item['product_id'])->product);

        try {
            $invoice = $this->checkout->create((int) $user->id, $item, [
                'idempotency_key' => $key,
                'isolate_external_order' => true,
                'exclude_setup_fee_from_renewal' => true,
                'enforce_upstream_purchase_fingerprint' => true,
                'trace_id' => $key,
                'ip_address' => $ip,
            ], function (Invoice $invoice, Product $product) use ($site, $item, $hash): void {
                $this->assertAutomatic($product);
                $this->quotes->checkCartItem($product, $item);
                // 站点变更会形成不同订单键。建单事务按账号串行复核，不能把同一绑定凭据用于另一站点。
                User::query()->lockForUpdate()->findOrFail($invoice->user_id, ['id']);
                $this->checkSite((int) $invoice->user_id, $site, true);
                $service = $this->provisioning->reserveDownstreamService($invoice, $product);
                ZjmfUpstreamBinding::query()->create([
                    'user_id' => $invoice->user_id,
                    'service_id' => $service->id,
                    'invoice_id' => $invoice->id,
                    'downstream_url' => $site['url'],
                    'downstream_id' => $site['host'],
                    'downstream_token' => $site['token'],
                    'payload' => [
                        'downstream_system_type' => 'finance', 'upstream_protocol' => 'v10',
                        'downstream_client_id' => $site['client'], 'identity' => $site['identity'],
                        'amount' => Money::format($invoice->amount),
                        'request_hash' => $hash,
                    ],
                ]);
            });
        } catch (UniqueConstraintViolationException $error) {
            $invoice = $this->find($user, $key) ?? throw $error;
        }

        return $this->order($invoice, $session, $site['identity'], $hash);
    }

    public function pay(User $user, string $session, int $orderId): array
    {
        $identity = $this->cart->paymentIdentity($session, $orderId);
        $invoice = Invoice::query()->where('user_id', $user->id)->where('order_id', $orderId)
            ->where('idempotency_key', 'like', 'zjmf10:n%')->first() ?? throw new BusinessException('订单不存在');
        $binding = $this->binding($invoice, $identity);
        if ((int) $invoice->status === InvoiceStatus::PAID) {
            return $this->paidResult($invoice, $binding, false);
        }
        $this->requireNewPurchase();
        $this->assertAutomatic($this->catalog->cloud((int) $invoice->product_id)->product);
        $paidNow = $this->credit->payOrRecover($invoice, $user);

        return $this->paidResult($invoice, $binding, $paidNow);
    }

    private function assertAutomatic(Product $product): void
    {
        if (! $this->provisioning->shouldAutoProvision($product, true)) {
            throw new BusinessException('该商品当前无法自动开通，请联系上游');
        }
    }

    private function checkSite(int $userId, array $site, bool $lock = false): void
    {
        $existing = ZjmfUpstreamBinding::query()->where('user_id', $userId)
            ->where('downstream_id', $site['host'])->where('downstream_token', $site['token'])
            ->where('payload->downstream_system_type', 'finance')
            ->where('payload->upstream_protocol', 'v10')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($existing && $existing->downstream_url !== $site['url']) {
            throw new BusinessException('该主机已绑定其他站点地址，请核对原订单');
        }
    }

    private function requireNewPurchase(): void
    {
        if (config('services.zjmf_upstream.v10_purchase_enabled') !== true) {
            throw new BusinessException('暂未开放自动开通');
        }
    }

    private function site(User $user, array $data): array
    {
        $url = DownstreamOrderIdentity::normalizeSite($data['downstream_url']) ?? throw new BusinessException('下游回推地址无效');
        $host = (int) $data['downstream_host_id'];
        $client = (int) $data['downstream_client_id'];
        $token = $data['downstream_token'];
        $key = DownstreamOrderIdentity::nativeKey((int) $user->id, $url, $host);
        $identity = DownstreamOrderIdentity::nativeIdentity($key, $client, $token);

        return compact('url', 'host', 'client', 'token', 'key', 'identity');
    }

    private function find(User $user, string $key): ?Invoice
    {
        return Invoice::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
    }

    private function binding(Invoice $invoice, string $identity): ZjmfUpstreamBinding
    {
        $bindings = ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->limit(2)->get();
        $binding = $bindings->first();
        if (! DownstreamOrderIdentity::isNativePurchase($invoice) || $bindings->count() !== 1
            || ! $binding->isFinanceUsingV10() || ! DownstreamOrderIdentity::bindingMatches($invoice, $binding)
            || ! hash_equals($identity, $binding->payload['identity'])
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

    private function order(Invoice $invoice, string $session, string $identity, ?string $hash = null): array
    {
        $binding = $this->binding($invoice, $identity);
        if ($hash !== null && $hash !== ($binding->payload['request_hash'] ?? null)) {
            throw new BusinessException('该下游订单已存在，商品或配置不一致');
        }
        if ((int) $invoice->status === InvoiceStatus::PAID) {
            // 财务会把查单成功且带订单号理解为继续付费。与原版一样中止重复开通。
            return $this->paidResult($invoice, $binding, false);
        }

        $orderId = (int) $invoice->order_id;
        $this->cart->allowPayment($session, $orderId, $identity);

        return ['status' => 200, 'msg' => '请求成功', 'data' => [
            'order_id' => $orderId, 'amount' => Money::format($invoice->amount),
            'host_ids' => [(int) $binding->service_id], 'customfields' => [],
        ]];
    }

    private function paidResult(Invoice $invoice, ZjmfUpstreamBinding $binding, bool $paidNow): array
    {
        $result = $this->reservations->paidPurchaseResult($invoice, $binding);

        // 财务的 Host::create 把所有 200 直接标为 Active，不能将已扣款仍待确认的服务报告为开通成功。
        return [
            'status' => $paidNow && $result['status'] === 1001 ? 200 : 400,
            'msg' => ! $paidNow && $result['status'] === 1001 ? '订单已支付并开通，请勿重复支付' : $result['msg'],
            'code' => 'Paid', 'data' => ['domainstatus' => $result['data']['domainstatus']],
        ];
    }
}
