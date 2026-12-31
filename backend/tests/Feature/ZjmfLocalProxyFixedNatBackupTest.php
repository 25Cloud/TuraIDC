<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\ZjmfUpstreamBinding;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\LocalProxyImageMap;
use App\Services\ZjmfUpstream\LocalProxySnapshot;
use App\Services\ZjmfUpstream\V10CloudOptions;
use App\Services\ZjmfUpstream\V10ProductOptions;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

final class ZjmfLocalProxyFixedNatBackupTest extends ZjmfLocalProxyTestCase
{
    private const FINANCE_PRODUCT = 55;

    public function test_fixed_nat_settle_persists_minimal_backup_and_pay_keeps_it_without_snapshot_stale(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $this->fixedNatProduct();
        $site = $this->purchaseFixture();
        $images = $this->images();
        config(['services.zjmf_upstream.local_image_sources' => $this->registration($site['downstream_url'])]);
        $page = $this->page($images, (int) $site['config_version'], $site['config_hash']);
        $this->fakePage($page);
        $this->swap(LocalProxyImageMap::class, $this->mapper(['8.8.8.8']));

        $this->clearCart($site)->assertJsonPath('status', 200);
        $this->addCart($site)->assertJsonPath('status', 200);
        $invoice = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $binding = ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->sole();
        $backup = $binding->payload['snapshot']['previous_nat'] ?? null;
        $this->assertIsArray($backup);
        $expectedMap = [];
        foreach ($page['image'] as $row) {
            $expectedMap[(int) $row['id']] = (int) $row['upstream_id'];
        }
        $this->assertEquals([
            'image_ids' => $expectedMap,
            'node_id' => (int) $site['direct_upstream_node_id'],
            'config_version' => (int) $site['config_version'],
            'config_hash' => $site['config_hash'],
        ], $backup);
        $this->assertEqualsCanonicalizing(['image_ids', 'node_id', 'config_version', 'config_hash'], array_keys($backup));
        $encoded = json_encode($binding->payload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('rootpassword', $encoded);
        $this->assertStringNotContainsString('vnc_pass', $encoded);
        $this->assertStringNotContainsString('password', $encoded);
        $this->assertStringNotContainsString('downstream_token', $encoded);
        $this->assertCount(1, Http::recorded());
        // 相同结算重放只返回原单，不再抓取页面、不新建绑定、不覆盖已保存备份。
        $this->settleCart($site)->assertJsonPath('status', 200)->assertJsonPath('data.invoiceid', $invoice->id);
        $this->assertSame($backup, ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->sole()->payload['snapshot']['previous_nat']);
        $this->assertSame(1, Invoice::query()->where('user_id', $this->buyer->id)->count());

        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            'cloud.example.test/v1/user/check' => Http::sequence()->push(['id' => 0])->push(['id' => 71]),
            'cloud.example.test/v1/user' => Http::response(['status' => 'success']),
            'cloud.example.test/v1/image*' => Http::response(['data' => [['id' => 7, 'name' => 'Debian 12', 'status' => 1]]]),
            'cloud.example.test/v1/clouds' => Http::response(['id' => 88]),
            'cloud.example.test/v1/clouds/88*' => Http::response(['id' => 88, 'status' => 'on', 'mainip' => '192.0.2.88']),
            'cloud.example.test/*' => Http::response([]),
        ]);
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 200)->assertJsonPath('data.domainstatus', 'Active');
        $this->assertSame(ServiceStatus::ACTIVE, (int) $invoice->refresh()->service->status);
        $this->assertSame($backup, ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->sole()->payload['snapshot']['previous_nat']);
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
    }

    public function test_persisted_fixed_nat_backup_matches_after_upgrade_without_manual_previous_nat_but_rejects_mismatch_or_missing(): void
    {
        [$binding, $images, $basePage] = $this->activeFixedNatWithBackup();
        $version = (int) $binding->payload['snapshot']['config_version'];
        $oldHash = (string) $binding->payload['snapshot']['config_hash'];
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $newVersion = $version + 1;
        $newHash = str_repeat('e', 64);
        $upgradePage = $basePage;
        $upgradePage['config_version'] = $newVersion;
        $upgradePage['config_hash'] = $newHash;
        $upgradePage['config'] = ['nat_acl_limit_enable' => 1, 'default_nat_acl' => 1, 'nat_acl_limit' => 10];
        $natUpdate = ['config_hash' => $newHash, 'config_version' => $newVersion, 'limit' => 10];
        $selected = (int) $basePage['image'][1]['id'];
        $this->fakePage($upgradePage);
        $this->assertSame((int) $images[1]['id'], $this->mapper(['8.8.8.8'])->resolve(
            $binding, $images, $selected, $version, $hostUid, $natUpdate,
        ));

        // 持久备份与运维登记同时存在但不一致：拒绝，登记不能覆盖原单备份。
        $tampered = json_decode($this->registration($binding->downstream_url), true);
        $productMap = &$tampered[$this->buyer->id][$binding->downstream_url][$this->product->id];
        $productMap['previous_nat'] = [
            'image_ids' => [(int) $basePage['image'][0]['id'] => (int) $images[0]['id']],
            'node_id' => (int) $binding->payload['direct_upstream_node_id'],
            'config_version' => $version, 'config_hash' => $oldHash,
        ];
        unset($productMap);
        config(['services.zjmf_upstream.local_image_sources' => json_encode($tampered)]);
        try {
            $this->mapper(['8.8.8.8'])->resolve($binding, $images, $selected, $version, $hostUid, $natUpdate);
            $this->fail('登记备份与原单持久备份不一致必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('财务镜像来源与原单固定 NAT 备份不一致，已停止重装', $exception->getMessage());
        }

        // 手工登记与原单持久备份一致时允许。
        $duplicate = json_decode($this->registration($binding->downstream_url), true);
        $duplicate[$this->buyer->id][$binding->downstream_url][$this->product->id]['previous_nat'] = $binding->payload['snapshot']['previous_nat'];
        config(['services.zjmf_upstream.local_image_sources' => json_encode($duplicate)]);
        $this->assertSame((int) $images[1]['id'], $this->mapper(['8.8.8.8'])->resolve(
            $binding, $images, $selected, $version, $hostUid, $natUpdate,
        ));

        // 无任何备份（删掉持久备份且登记不含 previous_nat）仍必须拒绝。
        $noBackup = clone $binding;
        $payload = $noBackup->payload;
        unset($payload['snapshot']['previous_nat']);
        $noBackup->setAttribute('payload', $payload);
        config(['services.zjmf_upstream.local_image_sources' => $this->registration($binding->downstream_url)]);
        try {
            $this->mapper(['8.8.8.8'])->resolve($noBackup, $images, $selected, $version, $hostUid, $natUpdate);
            $this->fail('无持久备份且无登记备份必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('财务选配页与原单配置不一致，已停止重装', $exception->getMessage());
        }
    }

    public function test_failed_backup_fetch_rolls_back_fixed_nat_settlement_without_invoice_binding_or_stock_change(): void
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $this->fixedNatProduct();
        $site = $this->purchaseFixture();
        config(['services.zjmf_upstream.local_image_sources' => $this->registration($site['downstream_url'])]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://finance.example.test/shop/local_proxy/product/'.self::FINANCE_PRODUCT.'/mf_cloud/order_page?id='.self::FINANCE_PRODUCT => Http::response(['status' => 500])]);
        $this->swap(LocalProxyImageMap::class, $this->mapper(['8.8.8.8']));
        $this->clearCart($site)->assertJsonPath('status', 200);
        $this->addCart($site)->assertJsonPath('status', 200);
        $this->settleCart($site)->assertJsonPath('status', 400);
        $this->assertSame(0, Invoice::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame(0, Order::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame(0, ZjmfUpstreamBinding::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame(2, (int) $this->product->fresh()->stock);
    }

    public function test_ordinary_non_fixed_nat_purchase_never_fetches_or_saves_previous_nat(): void
    {
        $site = $this->purchaseFixture();
        $images = $this->images();
        config(['services.zjmf_upstream.local_image_sources' => $this->registration($site['downstream_url'])]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake();
        $this->swap(LocalProxyImageMap::class, $this->mapper(['8.8.8.8']));
        $invoice = $this->createInvoice($site);
        $binding = ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->sole();
        $this->assertArrayNotHasKey('previous_nat', $binding->payload['snapshot']);
        $this->assertCount(0, Http::recorded());
    }

    private function fixedNatProduct(): void
    {
        $this->product->update(['config_options' => [
            ...$this->product->config_options,
            ['field' => 'nat_acl_limit', 'option_type' => 2, 'sub' => [
                ['id' => 101, 'option_name' => '10', 'value' => '10'],
            ]],
        ]]);
    }

    /** @return array{0: ZjmfUpstreamBinding, 1: array, 2: array} */
    private function activeFixedNatWithBackup(): array
    {
        config(['services.zjmf_upstream.local_vpc_enabled' => true]);
        $this->fixedNatProduct();
        $site = $this->purchaseFixture();
        $images = $this->images();
        config(['services.zjmf_upstream.local_image_sources' => $this->registration($site['downstream_url'])]);
        $page = $this->page($images, (int) $site['config_version'], $site['config_hash']);
        $this->fakePage($page);
        $this->swap(LocalProxyImageMap::class, $this->mapper(['8.8.8.8']));
        $this->clearCart($site)->assertJsonPath('status', 200);
        $this->addCart($site)->assertJsonPath('status', 200);
        $invoice = Invoice::query()->findOrFail($this->settleCart($site)->assertJsonPath('status', 200)->json('data.invoiceid'));
        $binding = ZjmfUpstreamBinding::query()->where('invoice_id', $invoice->id)->sole();
        $this->assertArrayHasKey('previous_nat', $binding->payload['snapshot']);

        return [$binding, $images, $page];
    }

    /** @return array<int, array<string, mixed>> */
    private function images(): array
    {
        $cloud = new V10CloudOptions($this->product, app(V10ProductOptions::class)->definitions($this->product));
        [$payload] = app(LocalProxySnapshot::class)->build($cloud, $this->buyer);

        return $payload['image'];
    }

    private function page(array $images, int $version, string $hash): array
    {
        $page = [
            'kind' => 'v10_cloud', 'source' => 'finance_local_mf_cloud',
            'product_id' => self::FINANCE_PRODUCT, 'config_version' => $version, 'config_hash' => $hash,
            'config' => ['nat_acl_limit_enable' => 1, 'default_nat_acl' => 1, 'nat_acl_limit' => 10],
            'product' => [
                'id' => self::FINANCE_PRODUCT, 'server_type' => 'mf_cloud', 'upstream_pid' => $this->product->id,
                'zjmf_api_id' => 3,
            ],
            'image' => [],
        ];
        foreach ($images as $index => $image) {
            $page['image'][] = [
                'id' => 200 + $index, 'upstream_id' => (int) $image['id'], 'name' => $image['name'],
                'product_id' => self::FINANCE_PRODUCT, 'enable' => 1, 'charge' => 0, 'is_market' => 0, 'price' => '0.00',
            ];
        }

        return $page;
    }

    private function registration(string $site): string
    {
        return json_encode([
            $this->buyer->id => [$site => [$this->product->id => ['product_id' => self::FINANCE_PRODUCT]]],
        ], JSON_THROW_ON_ERROR);
    }

    private function fakePage(array $page): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://finance.example.test/shop/local_proxy/product/'.self::FINANCE_PRODUCT.'/mf_cloud/order_page?id='.self::FINANCE_PRODUCT => Http::response(['status' => 200, 'data' => $page]),
        ]);
    }

    private function mapper(array $addresses): LocalProxyImageMap
    {
        return new class($addresses) extends LocalProxyImageMap
        {
            public function __construct(private readonly array $addresses) {}

            protected function resolveCallbackAddresses(string $host): array
            {
                return $this->addresses;
            }
        };
    }
}
