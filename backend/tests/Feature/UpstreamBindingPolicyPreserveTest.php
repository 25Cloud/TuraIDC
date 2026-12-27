<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\Upstream\ProviderKey;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 采购策略合并回归：常规绑定同步不得整列覆盖 provision_policy_json，
 * 必须保留 product_config.max_cycle_costs 等续费采购上限及其他上游设置。
 */
class UpstreamBindingPolicyPreserveTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateIntegrationPluginForTest('upstream', 'zjmf_finance');
    }

    #[Test]
    public function regular_sync_preserves_max_cycle_costs_and_other_policy_fields(): void
    {
        [$supplier, $product] = $this->fixture();
        $writer = app(UpstreamBindingWriter::class);
        $bindingId = $writer->syncProductBinding($product, $supplier, '1001', ['stock' => 5, 'source' => 'product_sync']);
        $this->assertIsInt($bindingId);

        $originalPolicy = [
            'purchase_requires' => [],
            'product_config' => [
                'max_cycle_costs' => ['monthly' => '49.00', 'annually' => '490.00'],
                'manual_note' => '管理员配置',
                'nested' => ['threshold' => 3],
            ],
            'upstream_settings' => [
                'auto_fund' => false,
                'ticket_delivery' => ['enabled' => true],
            ],
        ];
        DB::table('product_upstream_bindings')->where('id', $bindingId)->update([
            'provision_policy_json' => json_encode($originalPolicy, JSON_UNESCAPED_UNICODE),
        ]);

        // 常规同步：库存/快照变化触发 UPDATE，但采购策略本身没变化
        $writer->syncProductBinding($product, $supplier, '1001', ['stock' => 0, 'source' => 'scheduled_stock_sync']);

        $policy = $this->policy($bindingId);
        $this->assertSame(['monthly' => '49.00', 'annually' => '490.00'], $policy['product_config']['max_cycle_costs']);
        $this->assertSame('管理员配置', $policy['product_config']['manual_note']);
        $this->assertSame(['threshold' => 3], $policy['product_config']['nested']);
        $this->assertSame($originalPolicy['upstream_settings'], $policy['upstream_settings']);
        $this->assertSame([], $policy['purchase_requires']);
    }

    #[Test]
    public function purchase_requires_is_updated_without_losing_existing_product_config(): void
    {
        [$supplier, $product] = $this->fixture(['upstream_split' => ['source_product_id' => 11]]);
        $writer = app(UpstreamBindingWriter::class);
        $bindingId = $writer->syncProductBinding($product, $supplier, '1001', ['stock' => 5]);
        $this->assertIsInt($bindingId);

        DB::table('product_upstream_bindings')->where('id', $bindingId)->update([
            'provision_policy_json' => json_encode([
                'purchase_requires' => ['upstream_split' => ['source_product_id' => 11]],
                'product_config' => [
                    'max_cycle_costs' => ['monthly' => '49.00'],
                    'other_product_setting' => ['mode' => 'strict'],
                ],
                'upstream_settings' => ['keep' => true],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $product->forceFill([
            'purchase_requires' => [
                'upstream_split' => ['source_product_id' => 22],
                'extra' => ['flag' => true],
            ],
        ])->save();

        $writer->syncProductBinding($product, $supplier, '1001', ['stock' => 5]);

        $policy = $this->policy($bindingId);
        $this->assertEquals([
            'upstream_split' => ['source_product_id' => 22],
            'extra' => ['flag' => true],
        ], $policy['purchase_requires']);
        $this->assertSame(['monthly' => '49.00'], $policy['product_config']['max_cycle_costs']);
        $this->assertSame(['mode' => 'strict'], $policy['product_config']['other_product_setting']);
        $this->assertSame(['keep' => true], $policy['upstream_settings']);
    }

    #[Test]
    public function new_binding_creates_policy_with_purchase_requires_when_unconfigured(): void
    {
        [$supplier, $product] = $this->fixture(['upstream_split' => ['source_product_id' => 33]]);
        $writer = app(UpstreamBindingWriter::class);

        $bindingId = $writer->syncProductBinding($product, $supplier, '1001');
        $this->assertIsInt($bindingId);

        $this->assertSame([
            'purchase_requires' => ['upstream_split' => ['source_product_id' => 33]],
        ], $this->policy($bindingId));
    }

    #[Test]
    public function explicit_product_config_merges_with_existing_keys(): void
    {
        [$supplier, $product] = $this->fixture();
        $writer = app(UpstreamBindingWriter::class);
        $bindingId = $writer->syncProductBinding($product, $supplier, '1001');
        $this->assertIsInt($bindingId);

        DB::table('product_upstream_bindings')->where('id', $bindingId)->update([
            'provision_policy_json' => json_encode([
                'purchase_requires' => [],
                'product_config' => [
                    'max_cycle_costs' => ['monthly' => '49.00'],
                    'existing_key' => '保留',
                ],
                'upstream_settings' => ['version' => 2],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $writer->syncProductBinding($product, $supplier, '1001', null, null, [
            'max_cycle_costs' => ['monthly' => '55.00', 'annually' => '550.00'],
            'added_key' => true,
        ]);

        $policy = $this->policy($bindingId);
        $this->assertSame($policy['product_config']['max_cycle_costs'], ['monthly' => '55.00', 'annually' => '550.00']);
        $this->assertSame('保留', $policy['product_config']['existing_key']);
        $this->assertTrue($policy['product_config']['added_key']);
        $this->assertSame(['version' => 2], $policy['upstream_settings']);
    }

    /**
     * @return array{0: Supplier, 1: Product}
     */
    private function fixture(array $purchaseRequires = []): array
    {
        $suffix = bin2hex(random_bytes(4));
        $supplier = Supplier::query()->create([
            'name' => 'Policy Preserve Supplier '.$suffix,
            'code' => 'policy-'.$suffix,
            'interface_type' => ProviderKey::ZJMF_FINANCE_API,
            'api_url' => 'https://policy-'.$suffix.'.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
            'status' => 1,
            'sort_order' => 1,
        ]);

        $supplierBindingId = app(UpstreamBindingWriter::class)->syncSupplierBinding($supplier, [
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'base_url' => 'https://policy-'.$suffix.'.example.test',
            'account_name' => 'acct-'.$suffix,
            'api_key' => 'secret-'.$suffix,
            'status' => 1,
        ]);
        $this->assertIsInt($supplierBindingId);

        $product = Product::query()->create([
            'name' => 'Policy Preserve Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '99.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => $purchaseRequires,
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
            'supplier_id' => (int) $supplier->id,
            'supplier_product_id' => 1001,
        ]);

        return [$supplier, $product];
    }

    /**
     * @return array<string, mixed>
     */
    private function policy(int $bindingId): array
    {
        $decoded = json_decode(
            (string) DB::table('product_upstream_bindings')->where('id', $bindingId)->value('provision_policy_json'),
            true,
        );
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
