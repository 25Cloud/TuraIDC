<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Services\ProductCatalog\CouponProductGroupQueryService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Support\AdminPermissions;
use App\Support\ProductGroupHierarchyFields;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CouponProductTreeMemoryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_large_coupon_product_tree_uses_minimal_projection_and_matches_full_resolution(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $first = $this->createFirstGroup($suffix);
        $second = $this->createSecondGroup($first, '优惠券树二级 '.$suffix, 1);
        $third = $this->createThirdGroup($second, '优惠券树三级 '.$suffix, 1);
        $hiddenThird = $this->createThirdGroup($second, '隐藏三级 '.$suffix, 2, 0);

        $suffixRow = 'row-'.$suffix;
        $bulkActiveIds = [];
        $bulkOffIds = [];
        $virtualIds = [];
        $virtualNullIds = [];
        $virtualCustomId = 0;
        $specialId = 0;
        $edgeIds = [];
        $edgeOutOfOrderId = 0;
        $edgeMissingCpuId = 0;
        $edgeMissingMemoryId = 0;
        $edgeJsonNullId = 0;
        $edgeObjectId = 0;
        $edgeScalarId = 0;
        $edgeSqlNullId = 0;
        $sortOrder = 1;

        $bulkConfig = json_encode($this->largeConfigOptions(4, 8192, false), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $virtualConfig = json_encode($this->largeConfigOptions(2, 2048, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $insert = function (?string $customName, int $status, mixed $configOptions) use ($first, $third, &$sortOrder): int {
            $id = (int) DB::table('products')->insertGetId([
                'product_group_id' => (int) $third->id,
                'service_type_code' => (string) $first->code,
                'custom_display_name' => $customName,
                'product_type' => (string) $first->code,
                'pricing' => json_encode(['monthly' => '12.00'], JSON_UNESCAPED_UNICODE),
                'purchase_requires' => '[]',
                'config_options' => is_array($configOptions)
                    ? json_encode($configOptions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : $configOptions,
                'stock' => -1,
                'status' => $status,
                'sort_order' => $sortOrder++,
                'auto_setup' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $id;
        };

        for ($i = 1; $i <= 210; $i++) {
            $bulkActiveIds[] = $insert("大配置商品 {$suffix} {$i}", 1, $this->largeConfigOptions(4, 8192, false));
        }
        for ($i = 1; $i <= 3; $i++) {
            $bulkOffIds[] = $insert("大配置下架商品 {$suffix} {$i}", 0, $this->largeConfigOptions(4, 8192, false));
        }
        for ($i = 1; $i <= 11; $i++) {
            $virtualId = $insert(null, 1, $this->largeConfigOptions(2, 2048, true));
            $virtualIds[] = $virtualId;
            $virtualNullIds[] = $virtualId;
        }
        $virtualCustomId = $insert("虚拟主机自定义 {$suffix}", 1, $this->largeConfigOptions(2, 2048, true));
        $virtualIds[] = $virtualCustomId;
        $specialId = $insert('2核2G', 1, $this->largeConfigOptions(4, 8192, false));

        $edgeOutOfOrderId = $insert("乱序配置 {$suffix}", 1, [
            ['field' => 'extra_1', 'name' => '无关扩展项', 'option_type' => 0, 'default_value' => 'x'],
            ['field' => 'memory', 'name' => '内存', 'option_type' => 9, 'default_value' => '4096'],
            ['field' => 'cpu', 'name' => 'CPU', 'option_type' => 6, 'default_value' => '8'],
        ]);
        $edgeMissingCpuId = $insert("缺少CPU配置 {$suffix}", 1, [
            ['field' => 'extra_1', 'name' => '无关扩展项', 'option_type' => 0, 'default_value' => 'x'],
            ['field' => 'memory', 'name' => '内存', 'option_type' => 9, 'default_value' => '2048'],
        ]);
        $edgeMissingMemoryId = $insert("缺少内存配置 {$suffix}", 1, [
            ['field' => 'extra_1', 'name' => '无关扩展项', 'option_type' => 0, 'default_value' => 'x'],
            ['field' => 'cpu', 'name' => 'CPU', 'option_type' => 6, 'default_value' => '4'],
        ]);
        $edgeJsonNullId = $insert("JSON空配置 {$suffix}", 1, 'null');
        $edgeObjectId = $insert(
            "非数组对象配置 {$suffix}",
            1,
            '{"field":"cpu","name":"CPU","default_value":"9"}',
        );
        $edgeScalarId = $insert("非数组标量配置 {$suffix}", 1, '"scalar-config"');
        $edgeSqlNullId = $insert("空列配置 {$suffix}", 1, null);
        $edgeIds = [
            $edgeOutOfOrderId,
            $edgeMissingCpuId,
            $edgeMissingMemoryId,
            $edgeJsonNullId,
            $edgeObjectId,
            $edgeScalarId,
            $edgeSqlNullId,
        ];

        $bulkIds = [...$bulkActiveIds, ...$bulkOffIds];
        $allIds = [...$bulkIds, ...$virtualIds, $specialId, ...$edgeIds];
        $this->assertCount(233, $allIds);

        $queryService = app(CouponProductGroupQueryService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $tree = $queryService->fullTree();
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        $productsQueryIs = static function (array $entry): bool {
            preg_match_all('/\sfrom\s+[`"]?([a-z_]+)[`"]?/i', $entry['query'], $matches);
            $tables = $matches[1] ?? [];

            return $tables !== [] && strtolower((string) end($tables)) === 'products';
        };
        $productQueries = $queries->filter($productsQueryIs);

        $mainQueries = $productQueries->filter(
            static fn (array $entry): bool => preg_match('/JSON_LENGTH\(config_options\)\s+AS\s+option_count/i', $entry['query']) === 1
        );
        $this->assertCount(1, $mainQueries);
        $mainSql = (string) $mainQueries->first()['query'];
        $this->assertMatchesRegularExpression('/JSON_SEARCH\(JSON_EXTRACT\(config_options/i', $mainSql);
        $this->assertMatchesRegularExpression('/JSON_TYPE\(config_options\)\s+AS\s+config_option_type/i', $mainSql);
        $this->assertMatchesRegularExpression('/JSON_EXTRACT\(config_options,\s*\'\$\[\*\]\.field\'\)\s+AS\s+option_fields/i', $mainSql);
        $this->assertMatchesRegularExpression('/JSON_EXTRACT\(config_options,\s*\'\$\[\*\]\.option_type\'\)\s+AS\s+option_types/i', $mainSql);
        $this->assertStringNotContainsString('select *', strtolower($mainSql));
        $this->assertStringNotContainsString('select `products`.*', $mainSql);

        $fallbackQueries = $productQueries->filter(static function (array $entry): bool {
            return str_contains($entry['query'], 'config_options')
                && ! str_contains($entry['query'], 'JSON_SEARCH')
                && preg_match('/where\s+(?:[`"]?products[`"]?\.)?[`"]?id[`"]?\s+in\s*\(/i', $entry['query']) === 1;
        });
        $this->assertGreaterThanOrEqual(1, $fallbackQueries->count());
        $fallbackIds = [];
        foreach ($fallbackQueries as $entry) {
            $bindings = $entry['bindings'];
            if ($bindings === []
                && preg_match('/where\s+(?:[`"]?products[`"]?\.)?[`"]?id[`"]?\s+in\s*\(([^)]+)\)/i', $entry['query'], $matches) === 1) {
                $bindings = array_map('intval', array_map('trim', explode(',', $matches[1])));
            }
            $this->assertLessThanOrEqual(50, count($bindings), '完整配置回读必须按 50 条分批');
            foreach ($bindings as $binding) {
                $fallbackIds[] = (int) $binding;
            }
        }
        $fallbackIds = array_values(array_unique($fallbackIds));
        $this->assertSame(
            $fallbackQueries->count(),
            (int) ceil(count($fallbackIds) / 50),
            '每个待回读商品只参与一个数组块，且块大小不超过 50'
        );

        foreach ([...$virtualIds, $specialId, ...$edgeIds] as $mustFallbackId) {
            $this->assertContains($mustFallbackId, $fallbackIds);
        }
        foreach ($bulkIds as $bulkId) {
            $this->assertNotContains($bulkId, $fallbackIds, '字段名唯一且顺序为 cpu/memory 的普通商品不应回读完整配置');
        }

        // 仅允许一次主查询 + 待回读批次；不得出现逐商品回查。
        $this->assertCount(1 + $fallbackQueries->count(), $productQueries);
        foreach ($productQueries as $entry) {
            $this->assertSame(
                0,
                preg_match('/where\s+[`"]?(?:products\.)?[`"]?id[`"]?\s*=\s*\?/i', $entry['query']),
                '大商品树查询不得退化为逐商品查询'
            );
        }

        $treeProducts = collect($tree['products'])->keyBy('id');
        $bulkProduct = $treeProducts->get($bulkActiveIds[0]);
        $this->assertNotNull($bulkProduct);
        $partialRaw = (string) $bulkProduct->getRawOriginal('config_options');
        $fullRaw = (string) DB::table('products')->where('id', $bulkActiveIds[0])->value('config_options');
        $this->assertGreaterThan(4000, strlen($fullRaw), '测试夹具应包含大体积 config_options');
        $this->assertLessThan((int) floor(strlen($fullRaw) * 0.2), strlen($partialRaw), '主查询投影应显著小于完整配置');
        $this->assertSame(['cpu', 'memory'], array_column($bulkProduct->config_options, 'field'));
        $this->assertSame(
            "大配置商品 {$suffix} 1",
            (string) ($bulkProduct->getAttribute('coupon_display')['product_display_name'] ?? ''),
        );

        // 状态与搜索过滤语义保持不变（tree 仍返回全部状态节点，分页查询按 status/keyword 筛选）。
        $allPage = $queryService->paginateProducts((int) $second->id, 2, ['keyword' => $suffix], 1, 300);
        $this->assertSame(count($allIds), $allPage->total());
        $activePage = $queryService->paginateProducts((int) $second->id, 2, ['keyword' => $suffix, 'status' => 1], 1, 300);
        $this->assertSame(count($allIds) - count($bulkOffIds), $activePage->total());
        foreach ($activePage->items() as $item) {
            $this->assertSame(1, (int) $item->status);
        }
        $offPage = $queryService->paginateProducts((int) $second->id, 2, ['keyword' => $suffix, 'status' => 0], 1, 300);
        $this->assertSame(count($bulkOffIds), $offPage->total());
        $offResultIds = array_map(static fn (Product $product): int => (int) $product->id, $offPage->items());
        sort($offResultIds);
        $expectedOffIds = $bulkOffIds;
        sort($expectedOffIds);
        $this->assertSame($expectedOffIds, $offResultIds);
        $this->assertSame(
            0,
            $queryService->paginateProducts((int) $second->id, 2, ['keyword' => 'missing-'.$suffix], 1, 300)->total(),
        );

        $batch = $queryService->batchProducts([['id' => (int) $third->id, 'level' => 3]]);
        $batchProducts = collect($batch['3:'.$third->id] ?? []);
        $this->assertCount(count($allIds), $batchProducts);
        $batchVirtual = $batchProducts->firstWhere('id', $virtualNullIds[0]);
        $this->assertSame('2 vCPU 2G', (string) ($batchVirtual?->getAttribute('coupon_display')['cpu_memory_display'] ?? ''));

        // 通过真实接口核对响应字段与完整解析器一致。
        Sanctum::actingAs($this->createAdmin([AdminPermissions::COUPON_LIST]));
        Cache::forget('coupon_product_group_tree_v1');
        $response = $this->getJson('/api/v2/admin/coupon-product-groups/tree')
            ->assertOk()
            ->assertJsonPath('code', 0);
        $data = (array) $response->json('data');
        $groups = collect($data['groups'] ?? [])->keyBy('node_key');
        $this->assertTrue($groups->has('third:'.$third->id));
        $this->assertTrue($groups->has('third:'.$hiddenThird->id));
        $this->assertSame(0, (int) ($groups->get('third:'.$hiddenThird->id)['status'] ?? -1));
        $this->assertSame(1, (int) ($groups->get('third:'.$third->id)['status'] ?? -1));

        $nodes = (array) ($data['products']['3:'.$third->id] ?? []);
        $this->assertCount(count($allIds), $nodes);
        $nodesById = collect($nodes)->keyBy('id');

        $fullProducts = Product::query()
            ->with('productGroup.secondProductGroup.firstProductGroup')
            ->whereIntegerInRaw('id', $allIds)
            ->get()
            ->keyBy('id');
        $resolver = app(ProductDisplayNameResolver::class);

        foreach ($nodes as $node) {
            $productId = (int) $node['id'];
            $full = $fullProducts->get($productId);
            $this->assertNotNull($full);
            $this->assertInstanceOf(Product::class, $full);
            $display = $resolver->resolveForProduct($full);
            $hierarchy = ProductGroupHierarchyFields::fromProduct($full);
            $expectedLabel = $this->firstFilled([
                $display['custom_display_name'] ?? '',
                $display['product_spec_display'] ?? '',
                $display['cpu_memory_display'] ?? '',
                $display['product_display_name'] ?? '',
                $display['combined_display_name'] ?? '',
                '未配置规格 #'.$productId,
            ]);

            $this->assertSame('product', $node['node_type']);
            $this->assertSame($productId, (int) $node['product_id']);
            $this->assertSame($expectedLabel, $node['label']);
            $this->assertSame($expectedLabel, $node['product_display_name']);
            $this->assertSame((string) ($display['custom_display_name'] ?? ''), $node['custom_display_name']);
            $this->assertSame((string) ($display['cpu_memory_display'] ?? ''), $node['cpu_memory_display']);
            $this->assertSame((string) ($display['product_spec_display'] ?? ''), $node['product_spec_display']);
            $this->assertSame((string) ($display['combined_display_name'] ?? ''), $node['combined_display_name']);
            $this->assertSame((string) ($hierarchy['service_type_code'] ?? ''), $node['product_type']);
            $this->assertSame((string) ($hierarchy['service_type_code'] ?? ''), $node['service_type_code']);
            $this->assertSame(
                implode(' / ', [$first->name, $second->name, $third->name]),
                $node['category_full_name'],
            );
            $this->assertSame((int) $first->id, (int) $node['first_product_group_id']);
            $this->assertSame((int) $second->id, (int) $node['second_product_group_id']);
            $this->assertSame((int) $third->id, (int) $node['third_product_group_id']);
            $this->assertSame((int) $third->id, (int) $node['effective_product_group_id']);
            $this->assertSame(3, (int) $node['effective_product_group_level']);
            $this->assertSame((int) $full->status, (int) $node['status']);
            $this->assertSame((int) $full->sort_order, (int) $node['sort_order']);
            $this->assertSame(['cycle' => 'monthly', 'amount' => '12.00'], $node['primary_price']);
        }

        $this->assertSame(
            [
                'id',
                'product_id',
                'node_type',
                'label',
                'product_display_name',
                'custom_display_name',
                'cpu_memory_display',
                'product_spec_display',
                'combined_display_name',
                'product_type',
                'service_type_code',
                'category_full_name',
                'first_product_group_id',
                'first_product_group_name',
                'second_product_group_id',
                'second_product_group_name',
                'third_product_group_id',
                'third_product_group_name',
                'effective_product_group_id',
                'effective_product_group_level',
                'primary_price',
                'status',
                'sort_order',
            ],
            array_keys($nodes[0]),
        );

        $bulkNode = $nodesById->get($bulkActiveIds[0]);
        $this->assertSame("大配置商品 {$suffix} 1", $bulkNode['label'] ?? null);
        $this->assertSame('4 vCPU 8G', $bulkNode['cpu_memory_display'] ?? null);

        $virtualNode = $nodesById->get($virtualNullIds[0]);
        $this->assertSame('2 vCPU 2G', $virtualNode['label'] ?? null);
        $this->assertSame('2 vCPU 2G', $virtualNode['cpu_memory_display'] ?? null);
        $this->assertSame('2 vCPU 2G', $virtualNode['product_spec_display'] ?? null);

        $virtualCustomNode = $nodesById->get($virtualCustomId);
        $this->assertSame("虚拟主机自定义 {$suffix}", $virtualCustomNode['label'] ?? null);
        $this->assertSame('2 vCPU 2G', $virtualCustomNode['cpu_memory_display'] ?? null);

        $specialNode = $nodesById->get($specialId);
        $this->assertSame('2核2G', $specialNode['label'] ?? null);

        $outOfOrderNode = $nodesById->get($edgeOutOfOrderId);
        $this->assertSame('8 vCPU 4G', $outOfOrderNode['cpu_memory_display'] ?? null);
        $this->assertSame('8 vCPU 4G', $outOfOrderNode['product_spec_display'] ?? null);
        $missingCpuNode = $nodesById->get($edgeMissingCpuId);
        $this->assertSame('2G', $missingCpuNode['cpu_memory_display'] ?? null);
        $missingMemoryNode = $nodesById->get($edgeMissingMemoryId);
        $this->assertSame('4 vCPU', $missingMemoryNode['cpu_memory_display'] ?? null);
        foreach ([
            [$edgeJsonNullId, "JSON空配置 {$suffix}"],
            [$edgeObjectId, "非数组对象配置 {$suffix}"],
            [$edgeScalarId, "非数组标量配置 {$suffix}"],
            [$edgeSqlNullId, "空列配置 {$suffix}"],
        ] as [$edgeId, $expectedEdgeName]) {
            $edgeNode = $nodesById->get($edgeId);
            $this->assertSame($expectedEdgeName, $edgeNode['label'] ?? null);
            $this->assertSame($expectedEdgeName, $edgeNode['cpu_memory_display'] ?? null);
        }

        foreach ($bulkOffIds as $offId) {
            $this->assertSame(0, (int) ($nodesById->get($offId)['status'] ?? -1));
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function largeConfigOptions(int $cpuValue, int $memoryValue, bool $reusedCpuField): array
    {
        $options = [];
        for ($i = 1; $i <= 16; $i++) {
            $subs = [];
            for ($j = 1; $j <= 4; $j++) {
                $subs[] = [
                    'id' => "extra{$i}_{$j}",
                    'value' => "extra{$i}_{$j}",
                    'option_name' => "扩容选项{$i}-{$j}",
                    'option_name_first' => "extra{$i}_{$j}",
                    'label' => "扩容选项{$i}-{$j}",
                ];
            }
            $options[] = [
                'field' => 'extra_'.$i,
                'name' => '无关扩展项'.$i,
                'option_type' => 0,
                'default_value' => '默认值'.$i,
                'parameter' => str_repeat('p', 120),
                'sub' => $subs,
            ];
        }

        if ($reusedCpuField) {
            $options[] = [
                'field' => 'cpu',
                'name' => '绑定域名数',
                'option_type' => 6,
                'default_value' => '9',
            ];
        }
        $options[] = [
            'field' => 'cpu',
            'name' => 'CPU',
            'option_type' => 6,
            'default_value' => (string) $cpuValue,
        ];
        $options[] = [
            'field' => 'memory',
            'name' => '内存',
            'option_type' => 9,
            'default_value' => (string) $memoryValue,
        ];

        return $options;
    }

    /**
     * @param  array<int, mixed>  $candidates
     */
    private function firstFilled(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function createFirstGroup(string $suffix): FirstProductGroup
    {
        return FirstProductGroup::query()->create([
            'code' => 'v2_coupon_'.$suffix,
            'name' => '优惠券树一级 '.$suffix,
            'slug' => 'v2-coupon-'.$suffix,
            'sort_order' => 1,
            'is_visible' => 1,
            'is_system' => 0,
            'legacy_product_type' => 'v2_coupon_'.$suffix,
        ]);
    }

    private function createSecondGroup(FirstProductGroup $firstGroup, string $name, int $sortOrder): SecondProductGroup
    {
        return SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => $name,
            'slug' => 'second-'.$firstGroup->id.'-'.$sortOrder.'-'.bin2hex(random_bytes(3)),
            'sort_order' => $sortOrder,
            'is_visible' => 1,
        ]);
    }

    private function createThirdGroup(SecondProductGroup $secondGroup, string $name, int $sortOrder, int $visible = 1): ThirdProductGroup
    {
        return ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => $name,
            'slug' => 'third-'.$secondGroup->id.'-'.$sortOrder.'-'.bin2hex(random_bytes(3)),
            'sort_order' => $sortOrder,
            'is_visible' => $visible,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'coupon-tree-memory-'.$suffix,
            'label' => 'Coupon Tree Memory',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'coupon-tree-memory-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Coupon Tree Memory',
            'email' => 'coupon-tree-memory-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }
}
