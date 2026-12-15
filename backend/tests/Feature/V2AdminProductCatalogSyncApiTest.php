<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 商品目录「同步上游」接口回归（目录树二级分组 / 三级分组 / 商品三个入口）。
 *
 * 四条口径：
 *
 *   1. scope 解析：商品→[id]；三级分组→该分组商品；二级分组→含其下全部
 *      三级分组的商品（与描述同步 inSecondProductGroup 同口径）；
 *   2. 「同步价格」= sync_pricing + sync_config_pricing 一起开（弹窗一个
 *      复选映射后端两个开关）；「同步配置」= sync_config_options；
 *   3. 开关缺省全开（弹窗默认全选，旧客户端不传也全跑）；全关报错；
 *   4. 未绑定上游的商品走逐商品「跳过」，不让整批失败；没有 product.sync
 *      权限的一律 403。
 */
class V2AdminProductCatalogSyncApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_it_resolves_a_second_level_group_scope_including_nested_third_groups(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_SYNC]));
        $secondGroup = $this->createSecondGroup();
        $thirdA = $this->createThirdGroup($secondGroup, 'A');
        $thirdB = $this->createThirdGroup($secondGroup, 'B');
        $productA = $this->createProductIn($thirdA);
        $productB = $this->createProductIn($thirdB);

        $response = $this->postJson('/api/v2/admin/products/catalog-sync', [
            'scope_type' => 'second_group',
            'scope_id' => (int) $secondGroup->id,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.scope_type', 'second_group')
            ->assertJsonPath('data.product_count', 2);

        $productIds = array_map('intval', (array) $response->json('data.product_ids'));
        $this->assertEqualsCanonicalizing([(int) $productA->id, (int) $productB->id], $productIds);

        // 默认全开：价格/配置与描述两段结果都在
        $this->assertArrayHasKey('pricing_config', (array) $response->json('data'));
        $this->assertArrayHasKey('description', (array) $response->json('data'));

        // 商品都没绑上游：逐商品跳过而不是整批失败
        $this->assertSame(0, (int) $response->json('data.pricing_config.synced_count'));
        $this->assertSame(2, (int) $response->json('data.pricing_config.skipped_count'));
        $this->assertSame(0, (int) $response->json('data.description.summary.synced'));
        $this->assertSame(2, (int) $response->json('data.description.summary.skipped'));
    }

    public function test_it_resolves_a_third_level_group_scope(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_SYNC]));
        $secondGroup = $this->createSecondGroup();
        $thirdGroup = $this->createThirdGroup($secondGroup);
        $inGroup = $this->createProductIn($thirdGroup);
        $otherThird = $this->createThirdGroup($secondGroup, 'other');
        $otherProduct = $this->createProductIn($otherThird);

        $response = $this->postJson('/api/v2/admin/products/catalog-sync', [
            'scope_type' => 'third_group',
            'scope_id' => (int) $thirdGroup->id,
        ])->assertOk();

        $productIds = array_map('intval', (array) $response->json('data.product_ids'));
        $this->assertEqualsCanonicalizing([(int) $inGroup->id], $productIds);
        $this->assertNotContains((int) $otherProduct->id, $productIds);
    }

    public function test_it_maps_the_price_checkbox_to_both_pricing_switches(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_SYNC]));
        $product = $this->createProduct();

        $response = $this->postJson('/api/v2/admin/products/catalog-sync', [
            'scope_type' => 'product',
            'scope_id' => (int) $product->id,
            // 弹窗只勾「同步价格」：商品价格 + 配置项价格两个开关都要开
            'sync_description' => false,
            'sync_pricing' => true,
            'sync_config_pricing' => true,
            'sync_config_options' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.pricing_config.sync_pricing', true)
            ->assertJsonPath('data.pricing_config.sync_config_pricing', true)
            ->assertJsonPath('data.pricing_config.sync_config_options', false);

        // 描述开关关闭：响应里不该出现描述结果段
        $this->assertArrayNotHasKey('description', (array) $response->json('data'));
    }

    public function test_it_rejects_when_every_switch_is_off(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_SYNC]));
        $product = $this->createProduct();

        $this->postJson('/api/v2/admin/products/catalog-sync', [
            'scope_type' => 'product',
            'scope_id' => (int) $product->id,
            'sync_description' => false,
            'sync_pricing' => false,
            'sync_config_options' => false,
            'sync_config_pricing' => false,
            'sync_trial' => false,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_it_rejects_an_empty_group_scope(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_SYNC]));
        $secondGroup = $this->createSecondGroup();

        $this->postJson('/api/v2/admin/products/catalog-sync', [
            'scope_type' => 'second_group',
            'scope_id' => (int) $secondGroup->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_it_requires_the_product_sync_permission(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct();

        $this->postJson('/api/v2/admin/products/catalog-sync', [
            'scope_type' => 'product',
            'scope_id' => (int) $product->id,
        ])->assertForbidden();
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'v2-catalog-sync-'.$suffix,
            'label' => 'V2 Catalog Sync',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'v2-catalog-sync-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'V2 Catalog Sync',
            'email' => 'v2-catalog-sync-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function createSecondGroup(): SecondProductGroup
    {
        $suffix = bin2hex(random_bytes(4));
        $firstGroup = FirstProductGroup::query()->create([
            'code' => 'catalog-sync-'.$suffix,
            'name' => 'Catalog Sync '.$suffix,
            'slug' => 'catalog-sync-'.$suffix,
            'description' => 'Catalog Sync',
            'sort_order' => 1,
            'is_visible' => 1,
            'is_system' => 0,
            'legacy_product_type' => 'catalog-sync-'.$suffix,
        ]);

        return SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => 'Catalog Sync Second '.$suffix,
            'slug' => 'catalog-sync-second-'.$suffix,
            'description' => 'Catalog Sync Second',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);
    }

    private function createThirdGroup(SecondProductGroup $secondGroup, string $tag = ''): ThirdProductGroup
    {
        $suffix = bin2hex(random_bytes(4));

        return ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => 'Catalog Sync Third '.$tag.' '.$suffix,
            'slug' => 'catalog-sync-third-'.$suffix,
            'description' => 'Catalog Sync Third',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);
    }

    private function createProductIn(ThirdProductGroup $thirdGroup): Product
    {
        $secondGroup = $thirdGroup->secondProductGroup ?: SecondProductGroup::query()->findOrFail((int) $thirdGroup->second_product_group_id);
        $firstGroup = $secondGroup->firstProductGroup ?: FirstProductGroup::query()->findOrFail((int) $secondGroup->first_product_group_id);

        return Product::query()->create([
            'product_group_id' => (int) $thirdGroup->id,
            'service_type_code' => (string) $firstGroup->code,
            'custom_display_name' => 'Catalog Sync Product',
            'product_type' => (string) $firstGroup->code,
            'pricing' => ['monthly' => '19.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'stock' => -1,
            'status' => 1,
            'sort_order' => 1,
            'auto_setup' => 1,
        ])->refresh();
    }

    private function createProduct(): Product
    {
        $secondGroup = $this->createSecondGroup();
        $thirdGroup = $this->createThirdGroup($secondGroup);

        return $this->createProductIn($thirdGroup);
    }
}
