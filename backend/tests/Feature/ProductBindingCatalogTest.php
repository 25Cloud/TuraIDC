<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ProductCatalog\CpuModelCatalogService;
use App\Services\ProductCatalog\InstanceSpecCatalogService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductSiteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductBindingCatalogTest extends TestCase
{
    use DatabaseTransactions;

    public function test_catalog_product_queries_are_batched_and_site_lookup_does_not_load_binding_names(): void
    {
        $bindings = [];
        foreach (range(1, 12) as $index) {
            $bindings[] = ['product_id' => $this->createProduct($index % 2 ? '产品'.$index : null), 'status' => 1];
        }
        Setting::setValues('product', [
            'cpu_model_catalog' => json_encode($this->cpuCatalog($bindings)),
            'instance_spec_catalog' => json_encode([
                ['text' => '第一组', 'bindings' => array_slice($bindings, 0, 6)],
                ['text' => '第二组', 'bindings' => array_slice($bindings, 6)],
            ]),
        ]);
        $queries = [];
        DB::listen(static function ($event) use (&$queries): void {
            if (str_contains($event->sql, 'from `products`') || str_contains($event->sql, 'information_schema.tables')) {
                $queries[] = $event->sql;
            }
        });
        $product = (new Product)->forceFill(['id' => $bindings[0]['product_id']]);
        $this->assertSame('型号一', app(ProductSiteService::class)->cpuModelPayloadForProduct($product)['cpu_model_name']);
        $this->assertSame([], $queries, '官网读取型号不应加载管理端绑定展示信息');

        $models = app(CpuModelCatalogService::class)->getCatalog()[0]['models'];
        $this->assertSame('第二组', $models[1]['bindings'][11]['display_name']);
        $this->assertSame($models[0]['bindings'], $models[1]['bindings']);
        $this->assertLessThanOrEqual(3, count($queries));

        $queries = [];
        $specs = app(InstanceSpecCatalogService::class)->getCatalog();
        $this->assertSame('产品1', $specs[0]['bindings'][0]['display_name']);
        $this->assertSame('第二组', $specs[1]['bindings'][5]['display_name']);
        $this->assertLessThanOrEqual(3, count($queries));
    }

    public function test_full_length_duplicate_values_keep_their_unique_suffix_in_both_catalogs(): void
    {
        $value = str_repeat('a', 60);
        $entries = array_fill(0, 3, ['value' => $value, 'text' => '规格', 'name' => '型号']);
        $expected = [$value, str_repeat('a', 58).'_2', str_repeat('a', 58).'_3'];
        $specs = app(InstanceSpecCatalogService::class)->saveCatalog($entries);
        $groups = app(CpuModelCatalogService::class)->saveCatalog([['name' => '系列', 'models' => $entries]]);
        $this->assertSame($expected, array_column($specs, 'value'));
        $this->assertSame($expected, array_column($groups[0]['models'], 'value'));
    }

    public function test_page_without_cpu_bindings_batches_missing_names_and_refreshes_specs_after_save(): void
    {
        $ids = [$this->createProduct(null), $this->createProduct('自定义'), $this->createProduct(null)];
        $bindings = array_map(fn ($id) => ['product_id' => $id, 'status' => 1], $ids);
        Setting::setValues('product', ['cpu_model_catalog' => '[]', 'instance_spec_catalog' => '[]']);
        $products = Product::query()->whereKey($ids)->orderBy('id')->get(['id', 'purchase_requires', 'config_options']);
        $page = new LengthAwarePaginator($products, count($ids), 10);
        $site = app(ProductSiteService::class);
        $resolver = app(ProductDisplayNameResolver::class);
        $reads = 0;
        DB::listen(static function ($event) use (&$reads): void {
            if (str_contains($event->sql, 'from `products`')) {
                $reads++;
            }
        });
        $this->assertSame($page, $site->prepareSiteProductPage($page));
        foreach ($products as $index => $product) {
            $display = $resolver->resolveForProduct($product);
            $this->assertSame('', $product->cpu_model_name);
            $this->assertSame('', $display['instance_spec_text']);
            $this->assertSame($index === 1 ? '自定义' : '', $display['custom_display_name']);
        }
        $this->assertSame(1, $reads);
        app(InstanceSpecCatalogService::class)->saveCatalog([['text' => '新规格', 'bindings' => $bindings]]);
        $site->prepareSiteProductPage($page);
        $this->assertSame('新规格', $resolver->resolveForProduct($products[0])['instance_spec_text']);
    }

    public function test_both_catalogs_preserve_binding_order_fallbacks_and_distinct_status_rules(): void
    {
        $id = $this->createProduct('  星云   套餐  ');
        $deleted = $this->createProduct('已删除', true);
        $unnamed = $this->createProduct(null);
        $bindings = [
            ['product_id' => $id, 'status' => 'active', 'category_full_name' => '  华南 ', 'primary_price' => ['cycle' => ' monthly ', 'amount' => '9.5']],
            ['product_id' => $deleted, 'status' => 1, 'primary_price' => ['amount' => ' 面议 ']],
            ['product_id' => $id, 'status' => 1],
            ['product_id' => $unnamed, 'status' => '启用'],
        ];
        $spec = app(InstanceSpecCatalogService::class);
        $cpu = app(CpuModelCatalogService::class);
        Setting::setValue('product', 'instance_spec_catalog', json_encode([
            ['text' => '隐藏规格', 'status' => '隐藏', 'bindings' => $bindings],
            ['text' => '首个规格', 'bindings' => $bindings],
            ['text' => '后续规格', 'bindings' => $bindings],
        ]));

        $specRows = $spec->getCatalog('星云', 'bound');
        $this->assertCount(3, $specRows);
        $rows = $specRows[0]['bindings'];
        $this->assertSame([$id, $deleted, $unnamed], array_column($rows, 'product_id'));
        $this->assertSame([1, 1, 1], array_column($rows, 'status'));
        $this->assertSame(['星云 套餐', '未配置规格 #'.$deleted, '首个规格'], array_column($rows, 'display_name'));
        $this->assertSame('华南', $rows[0]['category_full_name']);
        $this->assertSame(['cycle' => 'monthly', 'amount' => '9.50'], $rows[0]['primary_price']);
        $this->assertSame('面议', $rows[1]['primary_price']['amount']);
        $this->assertSame('', $rows[1]['product_spec_display']);
        $this->assertSame('未配置规格 #'.$deleted, $rows[1]['cpu_memory_display']);
        $this->assertSame([], $spec->getCatalog('', 'unbound'));

        $saved = $cpu->saveCatalog($this->cpuCatalog($bindings));
        $this->assertSame($saved, $cpu->getCatalog());
        $cpuRows = $saved[0]['models'][0]['bindings'];
        $this->assertSame([0, 1, 0], array_column($cpuRows, 'status'));
        $this->assertSame(array_column($rows, 'display_name'), array_column($cpuRows, 'display_name'));
    }

    public function test_read_skips_invalid_bindings_but_save_rejects_them_without_overwriting_settings(): void
    {
        $bad = [null, ['product_id' => -1]];
        foreach ([
            [app(CpuModelCatalogService::class), $this->cpuCatalog($bad), 'CPU 分组「系列」下的型号「型号一」存在无效绑定商品'],
            [app(InstanceSpecCatalogService::class), [['text' => '标准', 'bindings' => $bad]], '实例规格「标准」存在无效绑定商品'],
        ] as [$service, $catalog, $message]) {
            $stored = json_encode($catalog);
            Setting::setValue('product', $service::SETTING_KEY, $stored);
            $item = $service->getCatalog()[0];
            $this->assertSame([], ($item['models'][0] ?? $item)['bindings']);
            try {
                $service->saveCatalog($catalog);
                $this->fail('无效绑定不能被保存');
            } catch (BusinessException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
            $this->assertSame($stored, Setting::getValue('product', $service::SETTING_KEY));
        }
    }

    public function test_site_cpu_lookup_preserves_first_match_inline_priority_and_split_fallback(): void
    {
        $id = $this->createProduct('测试商品');
        Setting::setValue('product', 'cpu_model_catalog', json_encode($this->cpuCatalog([['product_id' => $id, 'status' => 0]])));
        $site = app(ProductSiteService::class);
        $product = Product::query()->findOrFail($id);
        $split = (new Product)->forceFill(['id' => $id + 1, 'purchase_requires' => ['upstream_split' => ['source_product_id' => $id]]]);
        $expected = ['cpu_model_name' => '型号一', 'cpu_base_frequency' => '2.5', 'cpu_turbo_frequency' => '3.2'];
        $this->assertSame($expected, $site->cpuModelPayloadForProduct($product));
        $this->assertSame($expected, $site->cpuModelPayloadForProduct($split));
        $split->forceFill(['cpu_model' => '自定义', 'cpu_turbo' => '4.3']);
        $this->assertSame(['cpu_model_name' => '自定义', 'cpu_base_frequency' => '', 'cpu_turbo_frequency' => '4.3'], $site->cpuModelPayloadForProduct($split));
    }

    private function createProduct(?string $name, bool $deleted = false): int
    {
        return DB::table('products')->insertGetId([
            'product_type' => 'vps', 'pricing' => '{}', 'custom_display_name' => $name,
            'deleted_at' => $deleted ? now() : null,
        ]);
    }

    private function cpuCatalog(array $bindings): array
    {
        return [['name' => '系列', 'models' => [
            ['name' => '型号一', 'base_frequency' => ' 2.5 ', 'turbo_frequency' => '3.2', 'bindings' => $bindings],
            ['name' => '型号二', 'bindings' => $bindings],
        ]]];
    }
}
