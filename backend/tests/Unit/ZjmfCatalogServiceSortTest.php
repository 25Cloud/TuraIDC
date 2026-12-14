<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfAuthManager;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfCatalogService;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfCloudConfigTemplate;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfFinanceTransport;

/**
 * 上游商品目录的排序口径。
 *
 * 魔方的 order 是「组内相对序」：product_groups.order 各一级分组各自维护，
 * products.order 各二级分组各自维护，直接拿数字跨组比较会串组。这里锁住的是
 * 「一级分组下标 × 量级 + 二级分组 order」的复合序，以及排序接口不可用时的降级原序。
 */
class ZjmfCatalogServiceSortTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);
        Cache::flush();

        app(PluginFileLoader::class)->ensureLoaded(
            app(PluginScanner::class)->requireManifest('upstream', 'zjmf_finance')
        );
    }

    /** 排序字段应把商品按「二级分组 order → 组内 order」重排，分组本身也按 order 排 */
    public function test_catalog_sorts_products_and_groups_by_upstream_order(): void
    {
        $inner = new ZjmfCatalogProbeTransport($this->cartAllPayload(), $this->prolistPayload());

        $result = $this->makeService($inner)->getProductCatalog($this->makeSupplier());

        // /cart/all 的顺序是 香港(103,101,999) → 美国(201,202)；排序后美国(10) 整体在 香港(20) 之前
        $this->assertSame([202, 201, 101, 103, 999], array_column($result['products'], 'id'));
        $this->assertSame(1, $result['products'][0]['sort_order']);
        $this->assertSame(10, $result['products'][0]['upstream_group_sort']);

        // 不在排序接口里的商品（如上游已隐藏）排在同一分组内的最后，排序键仍贴着所属分组
        $this->assertSame(999, $result['products'][4]['id']);
        $this->assertNull($result['products'][4]['sort_order']);
        $this->assertSame(20, $result['products'][4]['upstream_group_sort']);

        $this->assertSame(['云服务器 / 美国', '云服务器 / 香港'], array_column($result['groups'], 'label'));
        $this->assertSame(10, $result['groups'][0]['sort_order']);
        $this->assertSame(20, $result['groups'][1]['sort_order']);
        // /cart/all 没给分组 id 时按「一级 / 二级」全名回退匹配排序接口的分组 id
        $this->assertSame(502, $result['groups'][0]['id']);
        $this->assertSame([202, 201], array_column($result['groups'][0]['items'], 'id'));
    }

    /** 分组名被上游改过（如加了后缀）时，仍应优先按上游分组 id 命中排序，而不是按名字匹配 */
    public function test_catalog_resolves_group_order_by_group_id_when_name_differs(): void
    {
        $cartAll = [
            'status' => 200,
            'data' => [
                'products' => [[
                    'id' => 41,
                    'name' => '云服务器',
                    'products' => [
                        [
                            'id' => 501,
                            'name' => '香港机房',
                            'products' => [['id' => 101, 'name' => '香港-A', 'type' => 'dcimcloud']],
                        ],
                        [
                            'id' => 502,
                            'name' => '美国机房',
                            'products' => [['id' => 201, 'name' => '美国-A', 'type' => 'dcimcloud']],
                        ],
                    ],
                ]],
            ],
        ];

        $result = $this->makeService(new ZjmfCatalogProbeTransport($cartAll, $this->prolistPayload()))
            ->getProductCatalog($this->makeSupplier(902));

        // 排序接口里的分组名是「美国 / 香港」，/cart/all 里叫「美国机房 / 香港机房」，只能靠 id 对上
        $this->assertSame(['云服务器 / 美国机房', '云服务器 / 香港机房'], array_column($result['groups'], 'label'));
        $this->assertSame(10, $result['groups'][0]['sort_order']);
        $this->assertSame(20, $result['groups'][1]['sort_order']);
        $this->assertSame([201, 101], array_column($result['products'], 'id'));
    }

    /**
     * 排序接口返回业务错误（老站没有 /cart/prolist）时只降级，不抛错。
     *
     * 排序键全缺失时按 ID 兜底——/cart/all 本身没有 ORDER BY，上游实际呈现也是 ID 序。
     */
    public function test_catalog_falls_back_to_id_order_when_sort_endpoint_returns_error(): void
    {
        $inner = new ZjmfCatalogProbeTransport($this->cartAllPayload(), ['status' => 400, 'msg' => 'NOT FOUND']);

        $result = $this->makeService($inner)->getProductCatalog($this->makeSupplier(903));

        $this->assertSame([101, 103, 201, 202, 999], array_column($result['products'], 'id'));
        $this->assertNull($result['products'][0]['sort_order']);
        $this->assertNull($result['products'][0]['upstream_group_sort']);
        // 分组排序值全缺失时保持分组出现的原序
        $this->assertSame(['云服务器 / 香港', '云服务器 / 美国'], array_column($result['groups'], 'label'));
        $this->assertNull($result['groups'][0]['sort_order']);
        $this->assertNull($result['groups'][0]['id']);
    }

    /** 排序接口直接抛异常时同样只降级，不影响目录本身 */
    public function test_catalog_falls_back_to_id_order_when_sort_endpoint_throws(): void
    {
        $inner = new ZjmfCatalogProbeTransport($this->cartAllPayload(), null, true);

        $result = $this->makeService($inner)->getProductCatalog($this->makeSupplier(904));

        $this->assertSame([101, 103, 201, 202, 999], array_column($result['products'], 'id'));
        $this->assertNull($result['products'][0]['upstream_group_sort']);
        $this->assertCount(2, $result['groups']);
    }

    /** 排序映射按供应商短缓存，弹窗反复打开不会每次都多打一遍上游 */
    public function test_sort_map_is_cached_between_catalog_reads(): void
    {
        $inner = new ZjmfCatalogProbeTransport($this->cartAllPayload(), $this->prolistPayload());
        $service = $this->makeService($inner);
        $supplier = $this->makeSupplier(905);

        $service->getProductCatalog($supplier);
        $service->getProductCatalog($supplier);

        $this->assertSame(['/zjmf_api_login', '/cart/all', '/cart/prolist', '/cart/all'], $inner->captured);
    }

    private function makeSupplier(int $supplierId = 901): Supplier
    {
        return (new Supplier)->forceFill([
            'id' => $supplierId,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);
    }

    private function makeService(ZjmfCatalogProbeTransport $inner): ZjmfCatalogService
    {
        return new ZjmfCatalogService(
            new ZjmfFinanceTransport($inner, new ZjmfAuthManager($inner)),
            new ZjmfCloudConfigTemplate,
        );
    }

    /**
     * /cart/all：一级分组 → 二级分组 → 商品，分组 id 只给字符串别名（3.8.0 的真实形态，不能当数字 id 用）。
     *
     * @return array<string, mixed>
     */
    private function cartAllPayload(): array
    {
        return [
            'status' => 200,
            'data' => [
                'products' => [[
                    'id' => 'cloud-first-group',
                    'name' => '云服务器',
                    'products' => [
                        [
                            'id' => 'group-hk',
                            'name' => '香港',
                            'products' => [
                                ['id' => 103, 'name' => '香港-C', 'type' => 'dcimcloud'],
                                ['id' => 101, 'name' => '香港-A', 'type' => 'dcimcloud'],
                                ['id' => 999, 'name' => '香港-隐藏', 'type' => 'dcimcloud'],
                            ],
                        ],
                        [
                            'id' => 'group-us',
                            'name' => '美国',
                            'products' => [
                                ['id' => 201, 'name' => '美国-A', 'type' => 'dcimcloud'],
                                ['id' => 202, 'name' => '美国-B', 'type' => 'dcimcloud'],
                            ],
                        ],
                    ],
                ]],
            ],
        ];
    }

    /**
     * /cart/prolist：fgs[].group[].products[]，二级分组与商品各自带 order。
     *
     * 第二个一级分组下也有一个「香港」分组，用来覆盖「同名分组按名字匹配不可靠」的情形：
     * 裸名会失效，但「一级 / 二级」全路径仍然唯一。
     *
     * @return array<string, mixed>
     */
    private function prolistPayload(): array
    {
        return [
            'status' => 200,
            'data' => [
                'fgs' => [
                    [
                        'id' => 41,
                        'name' => '云服务器',
                        'group' => [
                            [
                                'id' => 501,
                                'name' => '香港',
                                'order' => 20,
                                'products' => [
                                    ['id' => 101, 'gid' => 501, 'order' => 1],
                                    ['id' => 103, 'gid' => 501, 'order' => 2],
                                ],
                            ],
                            [
                                'id' => 502,
                                'name' => '美国',
                                'order' => 10,
                                'products' => [
                                    ['id' => 201, 'gid' => 502, 'order' => 2],
                                    ['id' => 202, 'gid' => 502, 'order' => 1],
                                ],
                            ],
                        ],
                    ],
                    [
                        'id' => 42,
                        'name' => '虚拟主机',
                        'group' => [
                            [
                                'id' => 601,
                                'name' => '香港',
                                'order' => 5,
                                'products' => [
                                    ['id' => 301, 'gid' => 601, 'order' => 1],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}

/**
 * 只回放 /zjmf_api_login、/cart/all、/cart/prolist 三条请求的桩传输层。
 */
final class ZjmfCatalogProbeTransport extends HostingPanelApiTransport
{
    /** @var list<string> */
    public array $captured = [];

    /**
     * @param  array<string, mixed>  $cartAllResponse
     * @param  array<string, mixed>|null  $prolistResponse
     */
    public function __construct(
        public array $cartAllResponse = [],
        public ?array $prolistResponse = null,
        public bool $prolistThrows = false,
    ) {
        parent::__construct();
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
        $this->captured[] = $uri;

        if ($uri === '/zjmf_api_login') {
            return ['status' => 200, 'jwt' => 'zjmf-sort-jwt'];
        }

        if ($uri === '/cart/all') {
            return $this->cartAllResponse;
        }

        if ($uri === '/cart/prolist') {
            if ($this->prolistThrows) {
                throw new \RuntimeException('上游 /cart/prolist 不可用');
            }

            return $this->prolistResponse ?? ['status' => 400, 'msg' => 'NOT FOUND'];
        }

        return ['status' => 400, 'msg' => 'unexpected uri'];
    }
}
