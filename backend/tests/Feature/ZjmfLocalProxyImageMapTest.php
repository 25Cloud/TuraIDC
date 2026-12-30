<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Models\ZjmfUpstreamBinding;
use App\Services\ZjmfUpstream\LocalProxyImageMap;
use App\Services\ZjmfUpstream\LocalProxySnapshot;
use App\Services\ZjmfUpstream\ResolvesFinanceEndpoint;
use App\Services\ZjmfUpstream\V10CloudOptions;
use App\Services\ZjmfUpstream\V10ProductOptions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

final class ZjmfLocalProxyImageMapTest extends ZjmfLocalProxyTestCase
{
    private const FINANCE_PRODUCT = 55;

    private const PAGE_PATH = '/local_proxy/product/'.self::FINANCE_PRODUCT.'/mf_cloud/order_page';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.zjmf_upstream.local_control_enabled' => true]);
    }

    public function test_registered_financial_images_map_one_to_one_without_using_request_url(): void
    {
        [$binding, $images, $page] = $this->fixture();
        config(['services.zjmf_upstream.downstream_allowed_hosts' => 'finance.example.test,127.0.0.1']);
        $this->register($binding->downstream_url);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://finance.example.test'.$this->pagePath().'?*' => Http::response(['status' => 200, 'data' => $page]),
        ]);
        $map = $this->mapper(['8.8.8.8']);
        $version = (int) $binding->payload['snapshot']['config_version'];
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);

        $selected = (int) $page['image'][1]['id'];
        $this->assertSame((int) $images[1]['id'], $map->resolve($binding, $images, $selected, $version, $hostUid, null));
        $this->assertSame((int) $images[0]['id'], $map->resolve($binding, $images, (int) $page['image'][0]['id'], $version, $hostUid, null));
        $this->assertCount(2, Http::recorded());
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
            $this->assertStringNotContainsString('Authorization', json_encode($request->headers(), JSON_THROW_ON_ERROR));
            $this->assertStringNotContainsString('token', strtolower(json_encode($request->headers(), JSON_THROW_ON_ERROR)));
        }
    }

    public function test_registration_schema_user_site_and_private_dns_fail_closed_without_http(): void
    {
        [$binding, $images, $page] = $this->fixture();
        $version = (int) $binding->payload['snapshot']['config_version'];
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $selected = (int) $page['image'][0]['id'];
        $this->fakePage($page);

        foreach (['not-json', '[]', '{"1":"bad"}', '{"1":{"https://finance.example.test/shop":"bad"}}',
            '{"1":{"http://finance.example.test/shop":{"'.$this->product->id.'":55}}}',
            '{"1":{"https://finance.example.test/shop?x=1":{"'.$this->product->id.'":55}}}',
            '{"1":{"https://finance.example.test/shop":{"'.$this->product->id.'":"55"}}}',
            '{"1":{"https://finance.example.test/shop":{"'.$this->product->id.'":{"product_id":55,"other":1}}}}'] as $raw) {
            config(['services.zjmf_upstream.local_image_sources' => $raw]);
            try {
                $this->mapper(['8.8.8.8'])->resolve($binding, $images, $selected, $version, $hostUid, null);
                $this->fail('非法镜像来源登记必须拒绝: '.$raw);
            } catch (BusinessException $exception) {
                $this->assertSame('财务镜像来源配置无效，已停止重装', $exception->getMessage());
            }
        }
        Http::assertNothingSent();

        foreach ([
            [($this->buyer->id + 1), $binding->downstream_url, $this->product->id, 55],
            [$this->buyer->id, 'https://other.example.test/shop', $this->product->id, 55],
            [$this->buyer->id, $binding->downstream_url, $this->product->id + 1, 55],
        ] as [$user, $site, $product, $localProduct]) {
            config(['services.zjmf_upstream.local_image_sources' => json_encode([
                $user => [$site => [$product => ['product_id' => $localProduct]]],
            ])]);
            $this->assertNull($this->mapper(['8.8.8.8'])->resolve($binding, $images, $selected, $version, $hostUid, null));
        }
        Http::assertNothingSent();

        $this->register($binding->downstream_url);
        foreach ([['127.0.0.1'], ['10.0.0.5'], ['::ffff:10.0.0.1'], [], ['8.8.8.8', '192.168.1.2']] as $addresses) {
            try {
                $this->mapper($addresses)->resolve($binding, $images, $selected, $version, $hostUid, null);
                $this->fail('私网/空 DNS 不应发起财务页面请求');
            } catch (BusinessException $exception) {
                $this->assertSame('无法核实财务选配页，已停止重装', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
        $this->assertNotSame('', $version);
    }

    public function test_registered_page_rejects_redirect_oversize_unsupported_http_and_invalid_receipt(): void
    {
        [$binding, $images, $page] = $this->fixture();
        $this->register($binding->downstream_url);
        $version = (int) $binding->payload['snapshot']['config_version'];
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $selected = (int) $page['image'][0]['id'];
        $url = 'https://finance.example.test'.$this->pagePath().'?id='.self::FINANCE_PRODUCT;
        foreach ([
            Http::response('', 302, ['Location' => 'https://evil.example.test/']),
            Http::response(str_repeat('a', 2097153), 200),
            Http::response(['status' => 500, 'data' => $page]),
        ] as $response) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake([$url => $response]);
            try {
                $this->mapper(['8.8.8.8'])->resolve($binding, $images, $selected, $version, $hostUid, null);
                $this->fail('非法财务页面响应必须拒绝');
            } catch (BusinessException $exception) {
                $this->assertSame('无法核实财务选配页，已停止重装', $exception->getMessage());
                $this->assertStringNotContainsString('evil.example.test', $exception->getMessage());
            }
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([$url => static function (): never {
            throw new ConnectionException('SSL certificate problem: unable to get local issuer certificate');
        }]);
        try {
            $this->mapper(['8.8.8.8'])->resolve($binding, $images, $selected, $version, $hostUid, null);
            $this->fail('TLS/连接失败不得返回成功或泄露底层错误');
        } catch (BusinessException $exception) {
            $this->assertSame('无法核实财务选配页，已停止重装', $exception->getMessage());
            $this->assertStringNotContainsString('certificate', strtolower($exception->getMessage()));
        }
    }

    public function test_page_product_node_version_hash_image_fee_enable_market_hidden_missing_duplicate_mismatch_are_rejected(): void
    {
        [$binding, $images, $page] = $this->fixture();
        $this->register($binding->downstream_url);
        $version = (int) $binding->payload['snapshot']['config_version'];
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $selected = (int) $page['image'][0]['id'];
        $mutations = [
            'page product id' => fn (array $p) => ['product_id' => 56] + $p,
            'product upstream pid' => function (array $p) {
                $p['product']['upstream_pid'] = $this->product->id + 1;

                return $p;
            },
            'product node' => function (array $p) {
                $p['product']['zjmf_api_id'] = (int) $p['product']['zjmf_api_id'] + 1;

                return $p;
            },
            'old page version' => ['config_version' => $version + 1] + $page,
            'old page hash' => ['config_hash' => str_repeat('a', 64)] + $page,
            'image name mismatch' => $this->mutateRow($page, 0, ['name' => 'Other OS']),
            'charge enabled' => $this->mutateRow($page, 0, ['charge' => 1]),
            'market enabled' => $this->mutateRow($page, 0, ['is_market' => 1]),
            'price nonzero' => $this->mutateRow($page, 0, ['price' => '1.00']),
            'enable false' => $this->mutateRow($page, 0, ['enable' => 0]),
            'hidden row' => $this->mutateRow($page, 0, ['hidden' => 1]),
            'unavailable status' => $this->mutateRow($page, 0, ['status' => 0]),
            'duplicate local id' => $this->mutateRow($page, 1, ['id' => $page['image'][0]['id']]),
            'duplicate upstream id' => $this->mutateRow($page, 1, ['upstream_id' => $page['image'][0]['upstream_id']]),
            'missing row' => ['image' => [$page['image'][0]]] + $page,
            'extra row' => ['image' => [...$page['image'], $page['image'][0]]] + $page,
        ];
        foreach ($mutations as $label => $mutation) {
            $bad = is_callable($mutation) ? $mutation($page) : $mutation;
            $this->fakePage($bad);
            try {
                $this->mapper(['8.8.8.8'])->resolve($binding, $images, $selected, $version, $hostUid, null);
                $this->fail('页面不一致必须拒绝: '.$label);
            } catch (BusinessException $exception) {
                $this->assertContains($exception->getMessage(), [
                    '财务选配页与原单配置不一致，已停止重装',
                    '财务镜像编号或名称无法唯一对应，已停止重装',
                ], $label);
            }
        }
    }

    public function test_unregistered_multi_image_returns_null_and_single_image_legacy_behavior_is_unchanged(): void
    {
        [$binding, $images, $page] = $this->fixture();
        $version = (int) $binding->payload['snapshot']['config_version'];
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        config(['services.zjmf_upstream.local_image_sources' => '']);
        $this->fakePage($page);
        $this->assertNull($this->mapper(['8.8.8.8'])->resolve($binding, $images, (int) $page['image'][0]['id'], $version, $hostUid, null));
        Http::assertNothingSent();
        $this->assertCount(2, $images);
    }

    public function test_reinstall_endpoint_uses_registered_multi_image_map_and_rejects_unregistered_multi_image_before_master_write(): void
    {
        [$binding, $images, $page] = $this->fixture();
        $version = (int) $binding->payload['snapshot']['config_version'];
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $service = Service::query()->findOrFail($binding->service_id);
        $auth = $this->login();
        $form = [
            'image_id' => (string) $page['image'][1]['id'], 'port' => '22',
            'config_version' => (string) $version,
            'product_uid' => (string) ($binding->payload['snapshot']['product_uid'] ?? ''),
            'host_uid' => $hostUid, 'format_data_disk' => '0', '_idempotency_key' => 'mapped-reinstall',
        ];
        $pageUrl = 'https://finance.example.test'.$this->pagePath().'?id='.self::FINANCE_PRODUCT;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            $pageUrl => Http::response(['status' => 200, 'data' => $page]),
            'cloud.example.test/v1/clouds/88/status' => Http::response(['id' => 88, 'status' => 'on']),
            'cloud.example.test/v1/image*' => Http::response(['data' => [
                ['id' => 7, 'name' => $images[0]['name'], 'status' => 1],
                ['id' => 8, 'name' => $images[1]['name'], 'status' => 1],
            ]]),
            'cloud.example.test/v1/clouds/88/reinstall' => Http::response([
                'status' => 'success', 'data' => ['password' => 'Mapped-New9!', 'user' => 'root'],
            ]),
        ]);
        $this->swap(LocalProxyImageMap::class, $this->mapper(['8.8.8.8']));
        $this->register($binding->downstream_url);
        $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/reinstall', $form, $auth)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('msg', '重装系统指令已提交');
        $written = Http::recorded(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/clouds/88/reinstall'));
        $this->assertCount(1, $written);
        parse_str($written->first()[0]->body(), $sent);
        $this->assertSame('8', (string) ($sent['os'] ?? ''));
        $this->assertSame('22', (string) ($sent['port'] ?? ''));
        $this->assertSame('0', (string) ($sent['format_data_disk'] ?? ''));

    }

    public function test_reinstall_endpoint_rejects_unregistered_multi_image_without_finance_or_master_write(): void
    {
        [$binding, $images, $page] = $this->fixture();
        $service = Service::query()->findOrFail($binding->service_id);
        config(['services.zjmf_upstream.local_image_sources' => '']);
        $this->swap(LocalProxyImageMap::class, new LocalProxyImageMap);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake();
        $form = [
            'image_id' => (string) $page['image'][1]['id'], 'port' => '22',
            'config_version' => (string) $binding->payload['snapshot']['config_version'],
            'product_uid' => (string) ($binding->payload['snapshot']['product_uid'] ?? ''),
            'host_uid' => hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id),
            'format_data_disk' => '0', '_idempotency_key' => 'unregistered-reinstall',
        ];
        $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/reinstall', $form, $this->login())
            ->assertOk()->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '无法核对财务本地镜像与上游镜像的对应关系，已停止重装');
        Http::assertNothingSent();
    }

    public function test_fixed_nat_previous_mapping_is_accepted_only_when_archived_map_and_old_hash_match_exactly(): void
    {
        [$binding, $images, $page] = $this->fixture();
        $version = (int) $binding->payload['snapshot']['config_version'];
        $oldHash = (string) $binding->payload['snapshot']['config_hash'];
        $newVersion = $version + 1;
        $newHash = str_repeat('b', 64);
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $archived = [];
        foreach ($page['image'] as $row) {
            $archived[(int) $row['id']] = (int) $row['upstream_id'];
        }
        $page['config_version'] = $newVersion;
        $page['config_hash'] = $newHash;
        $page['config'] = ['nat_acl_limit_enable' => 1, 'default_nat_acl' => 1, 'nat_acl_limit' => 10];
        $natUpdate = ['config_hash' => $newHash, 'config_version' => $newVersion, 'limit' => 10];
        $selected = (int) $page['image'][0]['id'];

        foreach ([$archived, array_replace($archived, [999 => 22])] as $index => $previousMap) {
            config(['services.zjmf_upstream.local_image_sources' => json_encode([
                $this->buyer->id => [$binding->downstream_url => [$this->product->id => [
                    'product_id' => self::FINANCE_PRODUCT,
                    'previous_nat' => [
                        'image_ids' => $previousMap, 'node_id' => (int) $binding->payload['direct_upstream_node_id'],
                        'config_version' => $version, 'config_hash' => $oldHash,
                    ],
                ]]],
            ])]);
            $this->fakePage($page);
            if ($index === 0) {
                $this->assertSame((int) $images[0]['id'], $this->mapper(['8.8.8.8'])->resolve(
                    $binding, $images, $selected, $version, $hostUid, $natUpdate,
                ));
            } else {
                try {
                    $this->mapper(['8.8.8.8'])->resolve($binding, $images, $selected, $version, $hostUid, $natUpdate);
                    $this->fail('旧固定 NAT 映射不精确必须拒绝');
                } catch (BusinessException $exception) {
                    $this->assertSame('财务选配页与原单配置不一致，已停止重装', $exception->getMessage());
                }
            }
        }
    }

    public function test_public_ip_check_ignores_downstream_allowed_hosts_escape_and_blocks_private_mapped_special_addresses(): void
    {
        [$binding, $images, $page] = $this->fixture();
        config(['services.zjmf_upstream.downstream_allowed_hosts' => 'finance.example.test,127.0.0.1,10.0.0.5,::1,*']);
        $this->register($binding->downstream_url);
        $version = (int) $binding->payload['snapshot']['config_version'];
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $selected = (int) $page['image'][0]['id'];
        $this->fakePage($page);
        foreach ([
            ['127.0.0.1'], ['10.0.0.5'], ['::1'], ['::ffff:10.0.0.1'], ['2002:0a00:0001::1'],
            ['64:ff9b::10.0.0.1'], ['2001::1'], ['8.8.8.8', '169.254.169.254'],
        ] as $addresses) {
            try {
                $this->mapper($addresses)->resolve($binding, $images, $selected, $version, $hostUid, null);
                $this->fail('allowlist 不得放行私网/保留/映射地址: '.implode(',', $addresses));
            } catch (BusinessException $exception) {
                $this->assertSame('无法核实财务选配页，已停止重装', $exception->getMessage());
            }
        }
        Http::assertNothingSent();

        $probe = new class
        {
            use ResolvesFinanceEndpoint;

            public function options(string $url): ?array
            {
                return $this->financeCurlOptions($url, '财务选配页');
            }
        };
        foreach (['https://127.0.0.1/', 'https://[::1]/', 'https://[::ffff:10.0.0.1]/', 'https://[2002:0a00:0001::1]/', 'https://[64:ff9b::10.0.0.1]/'] as $literalUrl) {
            try {
                $probe->options($literalUrl);
                $this->fail('字面私网/保留 IP 即使 allowlist 命中也不得发出请求');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('目标', $exception->getMessage());
            }
        }
        // 公网地址仍正常通过并命中 allowlist 不影响严格校验。
        $this->fakePage($page);
        $this->assertSame((int) $images[0]['id'], $this->mapper(['8.8.8.8'])->resolve(
            $binding, $images, $selected, $version, $hostUid, null,
        ));
        Http::assertSentCount(1);
    }

    public function test_fixed_nat_previous_mapping_requires_persisted_snapshot_version_match_too(): void
    {
        [$binding, $images, $page] = $this->fixture();
        $version = (int) $binding->payload['snapshot']['config_version'];
        $oldHash = (string) $binding->payload['snapshot']['config_hash'];
        $newVersion = $version + 1;
        $newHash = str_repeat('d', 64);
        $hostUid = hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id);
        $archived = [];
        foreach ($page['image'] as $row) {
            $archived[(int) $row['id']] = (int) $row['upstream_id'];
        }
        $page['config_version'] = $newVersion;
        $page['config_hash'] = $newHash;
        $page['config'] = ['nat_acl_limit_enable' => 1, 'default_nat_acl' => 1, 'nat_acl_limit' => 10];
        $natUpdate = ['config_hash' => $newHash, 'config_version' => $newVersion, 'limit' => 10];
        $selected = (int) $page['image'][0]['id'];
        $register = function (int $previousVersion) use ($binding, $oldHash, $archived): void {
            config(['services.zjmf_upstream.local_image_sources' => json_encode([
                $this->buyer->id => [$binding->downstream_url => [$this->product->id => [
                    'product_id' => self::FINANCE_PRODUCT,
                    'previous_nat' => [
                        'image_ids' => $archived, 'node_id' => (int) $binding->payload['direct_upstream_node_id'],
                        'config_version' => $previousVersion, 'config_hash' => $oldHash,
                    ],
                ]]],
            ])]);
        };
        $this->fakePage($page);

        $wrongPrevious = $version - 1;
        if ($wrongPrevious < 1) {
            $version = 2;
            $binding->payload = ['snapshot' => ['config_version' => $version] + $binding->payload['snapshot']] + $binding->payload;
            $wrongPrevious = 1;
            $newVersion = $version + 1;
            $page['config_version'] = $newVersion;
            $natUpdate['config_version'] = $newVersion;
        }
        $register($wrongPrevious);
        try {
            $this->mapper(['8.8.8.8'])->resolve($binding, $images, $selected, $version, $hostUid, $natUpdate);
            $this->fail('登记备份版本与持久快照/请求版本不一致必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('财务选配页与原单配置不一致，已停止重装', $exception->getMessage());
        }

        $register($version);
        $wrongSnapshot = clone $binding;
        $payload = $wrongSnapshot->payload;
        $payload['snapshot']['config_version'] = $version + 1;
        $wrongSnapshot->setAttribute('payload', $payload);
        try {
            $this->mapper(['8.8.8.8'])->resolve($wrongSnapshot, $images, $selected, $version, $hostUid, $natUpdate);
            $this->fail('持久快照版本与请求版本不一致必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('财务选配页与原单配置不一致，已停止重装', $exception->getMessage());
        }

        $this->assertSame((int) $images[0]['id'], $this->mapper(['8.8.8.8'])->resolve(
            $binding, $images, $selected, $version, $hostUid, $natUpdate,
        ));
    }

    private function fixture(): array
    {
        $service = $this->activeLocalHost();
        $binding = ZjmfUpstreamBinding::query()->where('service_id', $service->id)->sole();
        $cloud = new V10CloudOptions($this->product, app(V10ProductOptions::class)->definitions($this->product));
        [$payload] = app(LocalProxySnapshot::class)->build($cloud, $this->buyer);
        $images = $payload['image'];
        $page = [
            'kind' => 'v10_cloud', 'source' => 'finance_local_mf_cloud',
            'product_id' => self::FINANCE_PRODUCT,
            'config_version' => $binding->payload['snapshot']['config_version'],
            'config_hash' => $binding->payload['snapshot']['config_hash'],
            'product' => [
                'id' => self::FINANCE_PRODUCT, 'server_type' => 'mf_cloud',
                'upstream_pid' => $this->product->id,
                'zjmf_api_id' => (int) $binding->payload['direct_upstream_node_id'],
            ],
            'image' => [],
        ];
        foreach ($images as $index => $image) {
            $page['image'][] = [
                'id' => 100 + $index, 'upstream_id' => (int) $image['id'], 'name' => $image['name'],
                'product_id' => self::FINANCE_PRODUCT, 'enable' => 1, 'charge' => 0, 'is_market' => 0, 'price' => '0.00',
            ];
        }

        return [$binding, $images, $page];
    }

    private function register(string $site): void
    {
        config(['services.zjmf_upstream.local_image_sources' => json_encode([
            $this->buyer->id => [$site => [$this->product->id => ['product_id' => self::FINANCE_PRODUCT]]],
        ])]);
    }

    private function fakePage(array $page): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://finance.example.test'.$this->pagePath().'?*' => Http::response(['status' => 200, 'data' => $page])]);
    }

    private function mutateRow(array $page, int $index, array $fields): array
    {
        $page['image'][$index] = array_replace($page['image'][$index], $fields);

        return $page;
    }

    private function pagePath(): string
    {
        return '/shop/local_proxy/product/'.self::FINANCE_PRODUCT.'/mf_cloud/order_page';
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
