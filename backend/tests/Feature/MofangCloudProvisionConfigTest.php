<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudClientFactory;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudCredentialsResolver;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\MofangCloudAdapter;

/**
 * 迁移商品开通参数回归：隐藏固定项只补唯一可确定的默认，显式快照优先，镜像名来自所选系统标签。
 */
class MofangCloudProvisionConfigTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        app(PluginFileLoader::class)->ensureLoaded(
            app(PluginScanner::class)->requireManifest('upstream', 'mofang_cloud')
        );
    }

    public function test_unique_hidden_fixed_config_becomes_provision_default(): void
    {
        $product = $this->product($this->osOptions([
            ['field' => 'node', 'hidden' => 1, 'sub_items' => [['value' => '7', 'hidden' => 0]]],
        ]));
        $params = $this->buildParams($this->order(['os_id' => '6234872']), $product);

        $this->assertSame('7', $params['config_options']['node']);
        $this->assertSame('6234872', $params['config_options']['os_id']);
    }

    public function test_multiple_hidden_candidates_are_not_guessed(): void
    {
        $product = $this->product($this->osOptions([
            ['field' => 'node', 'hidden' => 1, 'sub_items' => [
                ['value' => '7', 'hidden' => 0],
                ['value' => '8', 'hidden' => 0],
            ]],
        ]));
        $params = $this->buildParams($this->order(['os_id' => '6234872']), $product);

        $this->assertArrayNotHasKey('node', $params['config_options']);
    }

    public function test_explicit_order_snapshot_wins_over_hidden_default(): void
    {
        $product = $this->product($this->osOptions([
            ['field' => 'node', 'hidden' => 1, 'sub_items' => [['value' => '7', 'hidden' => 0]]],
        ]));
        $params = $this->buildParams($this->order(['os_id' => '6234872', 'node' => '9']), $product);

        $this->assertSame('9', $params['config_options']['node']);
    }

    public function test_selected_os_label_is_passed_without_changing_the_stored_selection(): void
    {
        $product = $this->product($this->osOptions());
        $params = $this->buildParams($this->order(['os_id' => '6234872']), $product);

        $this->assertSame('6234872', $params['os_id']);
        $this->assertSame('CentOS-7.6.1810-x64', $params['os_name']);
    }

    public function test_hidden_fixed_os_default_also_resolves_its_image_name(): void
    {
        $product = $this->product([
            ['field' => 'os', 'hidden' => 1, 'sub_items' => [
                ['id' => 6234872, 'value' => '6234872', 'version' => 'CentOS^CentOS-7.6.1810-x64'],
            ]],
        ]);
        $params = $this->buildParams($this->order([]), $product);

        $this->assertSame('6234872', $params['os_id']);
        $this->assertSame('CentOS-7.6.1810-x64', $params['os_name']);
    }

    public function test_explicit_snapshot_os_selection_controls_the_image_name(): void
    {
        $product = $this->product($this->osOptions());
        $params = $this->buildParams($this->order(['os_id' => '6234873']), $product);

        $this->assertSame('6234873', $params['os_id']);
        $this->assertSame('CentOS-8.1.1911-x64', $params['os_name']);
    }

    public function test_unmatched_os_selection_does_not_invent_an_image_name(): void
    {
        $product = $this->product($this->osOptions());
        $params = $this->buildParams($this->order(['os_id' => '62']), $product);

        $this->assertSame('62', $params['os_id']);
        $this->assertArrayNotHasKey('os_name', $params);
    }

    /**
     * @param  array<int, array<string, mixed>>  $extraGroups
     * @return array<int, array<string, mixed>>
     */
    private function osOptions(array $extraGroups = []): array
    {
        return array_merge([
            ['field' => 'os', 'submit_field' => 'os', 'sub_items' => [
                ['id' => 6234872, 'value' => '6234872', 'version' => 'CentOS^CentOS-7.6.1810-x64'],
                ['id' => 6234873, 'value' => '6234873', 'option_name' => 'CentOS^CentOS-8.1.1911-x64'],
            ]],
        ], $extraGroups);
    }

    /**
     * @param  array<int, array<string, mixed>>  $configOptions
     */
    private function product(array $configOptions): Product
    {
        $product = new Product;
        $product->forceFill([
            'id' => 501,
            'product_type' => 'server',
            'config_options' => $configOptions,
        ]);

        return $product;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function order(array $snapshot): Order
    {
        $order = new Order;
        $order->forceFill([
            'user_id' => 7,
            'config_snapshot' => $snapshot,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
        ]);

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildParams(Order $order, Product $product): array
    {
        $supplier = new Supplier;
        $supplier->id = 1;
        $method = new \ReflectionMethod(MofangCloudAdapter::class, 'buildProvisionParams');
        $method->setAccessible(true);

        /** @var array<string, mixed> $params */
        $params = $method->invoke($this->adapter(), $order, $product, $supplier);

        return $params;
    }

    private function adapter(): MofangCloudAdapter
    {
        $bindings = new class extends PluginBindingResolver
        {
            public function __construct() {}

            public function supplierBindingProjection(Supplier $supplier, bool $includeSecrets = false, ?string $providerKey = null): array
            {
                return [
                    'base_url' => 'https://cloud.test',
                    'account_name' => 'u',
                    'api_key' => 'p',
                    'provider_config' => ['api_mode' => 'legacy'],
                ];
            }
        };

        return new MofangCloudAdapter(new CloudClientFactory(new CloudCredentialsResolver($bindings)));
    }
}
