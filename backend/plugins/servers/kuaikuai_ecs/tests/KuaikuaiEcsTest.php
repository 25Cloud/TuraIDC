<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Tests;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Models\FirstProductGroup;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\ClientServiceConsole\ServiceVncService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\InvoiceRefundResourceGuard;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\SupplierPluginCardRenderer;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\ProductCatalog\ProductAdminService;
use App\Services\ProductCatalog\ProductSyncService;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Site\SiteProductQuoteService;
use App\Services\ZjmfUpstream\V10CatalogService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\KuaikuaiEcsPlugin;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsCatalog;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib\KuaikuaiEcsClient;

final class KuaikuaiEcsTest extends TestCase
{
    use DatabaseTransactions;

    private const INSTANCE = 'kk-CaseSensitive7';

    private const SECOND_INSTANCE = 'kk-AnotherLine8';

    private const UBUNTU_IMAGE = 'fixture-ubuntu-2404';

    private const SECRET = 'fixture-key-for-aes-tests-only!!';

    private const SPEC = [
        'line_id' => 71, 'cpu_model_id' => 29, 'cpu_num' => 2, 'memory' => 4, 'net_type_id' => 5,
        'bandwidth' => 8, 'system_disk_size' => 40, 'protect' => 0,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32))]);
        $this->travelTo(now('Asia/Shanghai')->setDate(2026, 12, 6)->setTime(14, 15, 16));
        $this->activateIntegrationPluginForTest('upstream', 'kuaikuai_ecs');
        Bus::fake();
        Http::preventStrayRequests();
    }

    public function test_catalog_exposes_default_monthly_price_and_excludes_ambiguous_purchase_parameters(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        $supplier = $this->supplier();
        $runtime = new KuaikuaiEcsPlugin;
        $result = $runtime->execute(['action' => 'server.supplier.refresh_card', 'context' => ['supplier' => $supplier]]);
        $this->assertStringContainsString('测试线路（71）', $result['data']['remote']['lines']);
        $items = $runtime->getProductCatalog($supplier)['products'];
        $this->assertCount(2, $items);
        [$item, $soldOut] = $items;
        $this->assertSame('43.00', $item['monthly_price']);
        $this->assertSame(['测试线路', 'Xeon Platinum 8272CL/8275CL'], $item['remote_group_path']);
        $this->assertSame(['71', '29'], $item['remote_group_keys']);
        $this->assertSame(['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'], $item['billing_cycles']);
        $this->assertSame(1, $item['stock']);
        $this->assertSame(0, $soldOut['stock']);
        $this->assertStringContainsString('<li>系统盘：均衡型SSD 40 GB</li>', $item['description']);
        $this->assertStringContainsString('<li>固定带宽：8 Mbps</li>', $item['description']);
        $this->assertStringNotContainsString('默认防护', $item['description']);
        $template = $runtime->getProductConfigTemplate($supplier, $item['id']);
        $images = $template['config_options'][0]['sub'];
        $this->assertSame(['Debian', 'Ubuntu', 'Ubuntu'], array_column($images, 'os_group'));
        $this->assertSame(['0001', '0014', self::UBUNTU_IMAGE], array_column($images, 'option_name_first'));
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'region/enable_mirror_list'
            && $request->data()['mirror_type'] === 1);
        Http::assertNotSent(fn (Request $request) => $this->isWrite($request));
    }

    public function test_empty_secret_stops_before_sending_request(): void
    {
        Http::fake();
        $supplier = $this->supplier();
        $supplier->api_key = '';
        try {
            (new KuaikuaiEcsPlugin)->getProductCatalog($supplier);
            $this->fail('空签名密钥必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('签名密钥', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_managed_import_creates_groups_products_and_keeps_existing_on_second_run(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        $supplier = $this->supplier();
        $runtime = new KuaikuaiEcsPlugin;
        $catalog = $runtime->getProductCatalog($supplier)['products'];
        $ids = array_map(fn (array $item): int => (int) $item['id'], $catalog);

        $first = FirstProductGroup::query()->firstOrCreate(['code' => 'vps'], [
            'name' => '云服务器', 'slug' => 'kk-cloud', 'product_type' => 'cloud_server', 'is_visible' => 1,
        ]);

        $payload = [
            'first_product_group_code' => 'vps',
            'first_product_group_id' => (int) $first->id,
            'second_product_group_id' => 0,
            'product_ids' => $ids,
            'default_status' => 1,
            'auto_create_groups' => true,
        ];
        $result = app(ProductSyncService::class)->bulkConnectSupplierProducts($supplier, $payload);
        $this->assertSame(1, $result['created_count'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $result['skipped_count']);
        $this->assertArrayHasKey('created_group_count', $result);

        $product = Product::query()->where('custom_display_name', 'like', '%8272CL%')->firstOrFail();
        $this->assertCyclePrices('43.00', $product->pricing);
        $this->assertSame('Xeon Platinum 8272CL/8275CL', $product->cpu_model);
        $this->assertSame(1, (int) $product->auto_setup);
        $this->assertSame(0, (int) $product->status);
        $binding = app(PluginBindingResolver::class)->productPurchaseBinding($product);
        $this->assertSame('43.00', $binding['config']['max_monthly_cost']);
        $this->assertSame(71, $binding['config']['purchase_spec']['line_id']);
        $this->assertSame(1, (int) $product->stock);

        // 重复导入保留既有售价/上限/状态
        $product->forceFill(['pricing' => ['monthly' => '99.00'], 'status' => 1])->save();
        app(UpstreamBindingWriter::class)->syncProductBinding($product, $supplier, (string) $binding['upstream_product_id'],
            productConfig: ['purchase_spec' => self::SPEC, 'max_monthly_cost' => '88.00']);
        $second = app(ProductSyncService::class)->bulkConnectSupplierProducts($supplier, $payload);
        $this->assertSame(0, $second['created_count']);
        $this->assertSame(2, $second['skipped_count']);
        $product->refresh();
        $this->assertSame('99.00', $product->pricing['monthly']);
        $this->assertSame('88.00', app(PluginBindingResolver::class)->productPurchaseBinding($product)['config']['max_monthly_cost']);
        $this->assertSame(1, (int) $product->status);
    }

    public function test_quote_and_checkout_validate_image_cycle_and_freeze_binding(): void
    {
        Http::fake(fn (Request $request) => $this->route($request, secondInStock: true));
        [$supplier, $product, $oldOrder, $oldInvoice] = $this->fixture();
        $oldOrder->forceFill(['status' => OrderStatus::CANCELLED])->save();
        $oldInvoice->forceFill(['status' => InvoiceStatus::CANCELLED])->save();
        $user = User::factory()->create();
        $quotes = app(SiteProductQuoteService::class);

        $quote = $quotes->quoteForUser($product, ['billing_cycle' => 'monthly', 'quantity' => 1, 'config' => ['os' => '0001']], $user);
        $this->assertSame('95.00', $quote['total_amount']);
        Http::assertNotSent(fn (Request $request) => $this->isWrite($request));

        foreach ([
            ['billing_cycle' => 'monthly', 'quantity' => 1, 'config' => []],
            ['billing_cycle' => 'monthly', 'quantity' => 2, 'config' => ['os' => '0001']],
        ] as $invalid) {
            try {
                $quotes->quoteForUser($product, $invalid, $user);
                $this->fail('非法镜像或未开放周期必须拒绝报价');
            } catch (BusinessException) {
                $this->addToAssertionCount(1);
            }
        }

        // 换绑后，旧报价令牌不再能结算。
        $catalog = new KuaikuaiEcsCatalog(new KuaikuaiEcsClient);
        $spec = $catalog->normalizeSpec(['line_id' => 82, 'cpu_model_id' => 6, 'cpu_num' => 4, 'memory' => 8] + self::SPEC);
        app(UpstreamBindingWriter::class)->syncProductBinding($product, $supplier, $catalog->planId($spec),
            productConfig: ['purchase_spec' => $spec, 'max_monthly_cost' => '65.00']);
        try {
            app(CheckoutService::class)->create($user->id, [
                'product_id' => $product->id, 'billing_cycle' => 'monthly', 'quantity' => 1,
                'config' => ['os' => '0001'], 'quote_token' => $quote['quote_token'],
            ], ['idempotency_key' => 'kk-rebind-checkout']);
            $this->fail('换绑后旧报价必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('报价', $exception->getMessage());
        }
    }

    public function test_paid_order_provisions_instance_with_signed_string_id(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        [, $product, $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $this->assertInstanceOf(Service::class, $service);
        $this->assertSame('kk-CaseSensitive7', $service->provision_data['upstream_host_id']);
        $this->assertSame((int) $product->id, (int) $service->product_id);
        $this->assertNotNull($service->provision_data['product_upstream_binding_id']);
        $binding = app(PluginBindingResolver::class)->upstreamServiceIdForService($service);
        $this->assertSame('kk-CaseSensitive7', $binding);
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'buy'
            && $request['mirror_id'] === '0001'
            && $request['months'] === 1
            && $request['client_token'] === hash('sha256', 'kuaikuai-ecs:'.$this->supplierId($service).':'.$order->id.':'.$order->order_no));
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'query_price/buy'
            && $request['system_disk_data'] === '{"type":"SSD","size":40}');
    }

    public function test_purchase_cost_above_limit_never_submits_buy(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'query_price/buy') {
                return $this->ok(['pay_price' => '76.00']);
            }

            return $this->route($request);
        });
        [, $product, $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $this->assertInstanceOf(Service::class, $service);
        $this->assertStringContainsString('采购价超过', (string) ($service->provision_data['provision_error'] ?? ''));
        $this->assertSame(null, app(PluginBindingResolver::class)->upstreamServiceIdForService($service->fresh()));
        Http::assertNotSent(fn (Request $request) => $this->endpoint($request) === 'buy');
    }

    public function test_control_actions_use_string_instance_and_only_declared_actions(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $user = User::query()->findOrFail($service->user_id);
        $power = app(ServicePowerService::class);
        $existingSupplier = app(PluginBindingResolver::class)->supplierWithRuntimeCredentials(
            app(PluginBindingResolver::class)->supplierForService($service)
        );

        $power->powerActionForUser($user, (int) $service->id, 'reboot');
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'instance/control'
            && $request['instance_id'] === 'kk-CaseSensitive7' && $request['operate'] === 3);

        try {
            $power->powerActionForUser($user, (int) $service->id, 'hard_reboot');
            $this->fail('未声明动作必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('不支持', $exception->getMessage());
        }
        app(ServiceStatusSyncService::class)->syncServices(Service::query()->whereKey($service->id)->get());
        $service->refresh();

        $power->resetPasswordForUser($user, (int) $service->id, ['password' => 'Abcd1234!']);
        Http::assertSent(function (Request $request) use ($existingSupplier) {
            if ($this->endpoint($request) !== 'instance/reset_pwd') {
                return false;
            }
            $this->assertSame('kk-CaseSensitive7', $request['instance_id']);
            $this->assertNotSame('Abcd1234!', $request['password']);
            $this->assertSame('Abcd1234!', (new KuaikuaiEcsClient)->decryptPassword($existingSupplier, (string) $request['password']));

            return true;
        });

        $power->reinstallForUser($user, (int) $service->id, ['os_id' => '0001']);
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'instance/reinstall'
            && $request['instance_id'] === 'kk-CaseSensitive7' && $request['mirror_id'] === '0001');

        $vnc = app(ServiceVncService::class)->getVncUrlForUser($user, (int) $service->id);
        $this->assertSame('https://console.example.test/view?ticket=fixture', $vnc['url']);
    }

    public function test_monitor_uses_one_signed_request_and_keeps_string_instance(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'instance/monitor') {
                $this->assertSame('kk-CaseSensitive7', $request['instance_id']);

                return $this->ok([['timestamp' => '2026-12-06T14:05:00+0800', 'cpu_used' => '6.18%',
                    'memory_kbs' => 1024, 'memory_int_free_kbs' => 256, 'disk_io_read' => 4, 'disk_io_write' => 5,
                    'network_kbs_read' => 1, 'network_kbs_write' => 2]]);
            }

            return $this->route($request);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $user = User::query()->findOrFail($service->user_id);
        $start = now()->subHour()->valueOf();
        $end = now()->valueOf();
        $result = app(ClientServiceConsoleService::class)->getMonitorForUser($user, (int) $service->id, [
            'type' => 'cpu', 'start' => $start, 'end' => $end, 'fresh' => true,
        ]);
        $this->assertTrue((bool) ($result['supported'] ?? false));
        $this->assertSame('cpu', $result['selected_type'] ?? null);
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'instance/monitor'
            && $request['instance_id'] === 'kk-CaseSensitive7');
    }

    public function test_paid_renewal_uses_remote_expiry_and_is_idempotent(): void
    {
        Http::fake(fn (Request $request) => $this->route($request, renewPrice: '65.00'));
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $renewal = $this->renewInvoice($service);
        $renew = app(ServiceRenewService::class);
        $preview = $renew->previewForUser(User::query()->findOrFail($service->user_id), (int) $service->id);
        $this->assertSame('kk-CaseSensitive7', $preview['upstream_host_id']);
        $this->assertCount(6, $preview['cycles']);
        $processed = $renew->processPaidRenewInvoice($renewal);
        $this->assertSame('2027-02-06 23:59:59', $processed->expires_at?->format('Y-m-d H:i:s'));
        $this->assertSame('upstream', $processed->provision_data['last_renew_source']);
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'renew'
            && $request['instance_id'] === 'kk-CaseSensitive7' && $request['months'] === 1);

        $again = $renew->processPaidRenewInvoice($renewal->fresh());
        $this->assertSame('2027-02-06 23:59:59', $again->expires_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'renew')
            ->count());
    }

    public function test_status_sync_accepts_string_instance_id(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $summary = app(ServiceStatusSyncService::class)->syncServices(Service::query()->whereKey($service->id)->get());
        $this->assertSame(1, $summary['synced']);
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'instance/info'
            && $request['instance_id'] === 'kk-CaseSensitive7');
    }

    public function test_checkout_with_options_uses_same_selection_for_cost_check_and_purchase(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        [, $product, $oldOrder, $oldInvoice] = $this->fixture();
        $oldOrder->forceFill(['status' => OrderStatus::CANCELLED])->save();
        $oldInvoice->forceFill(['status' => InvoiceStatus::CANCELLED])->save();
        $user = User::factory()->create();
        $purchase = ['billing_cycle' => 'monthly', 'quantity' => 1, 'config' => [
            'os' => '0001', 'system_disk_size' => 50, 'bw' => 11,
        ]];
        $quote = app(SiteProductQuoteService::class)->quoteForUser($product, $purchase, $user);
        $this->assertSame('106.00', $quote['total_amount']);
        $this->assertSame('11.00', $quote['config_amount']);
        $items = collect($quote['items'])->keyBy('field');
        $this->assertSame('5.00', $items['system_disk_size']['amount'] ?? null);
        $this->assertSame('6.00', $items['bw']['amount'] ?? null);
        $invoice = app(CheckoutService::class)->create($user->id, $purchase + [
            'product_id' => $product->id, 'quote_token' => $quote['quote_token'],
        ], ['idempotency_key' => 'kk-options-checkout']);
        $invoice->update(['status' => InvoiceStatus::PAID, 'paid_at' => now()]);
        $order = $invoice->order()->firstOrFail();
        $order->update(['status' => OrderStatus::PAID, 'paid_at' => now()]);
        $this->assertSame('11.00', (string) ($order->config_pricing_snapshot['unit_config_amount'] ?? ''));
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $this->assertSame('kk-CaseSensitive7', app(PluginBindingResolver::class)->upstreamServiceIdForService($service));
        $this->assertSame('11.00', $service->provision_data['kuaikuai_option_cost'] ?? null);
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'query_price/buy'
            && $request['bandwidth'] === 11
            && $request['system_disk_data'] === '{"type":"SSD","size":50}'
            && $request['months'] === 1);
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'buy'
            && $request['bandwidth'] === 11
            && $request['system_disk_data'] === '{"type":"SSD","size":50}'
            && $request['mirror_id'] === '0001');
    }

    public function test_uncertain_renewal_keeps_checkpoint_and_blocks_retry_and_refund(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'renew') {
                return Http::response(['code' => 500, 'message' => '上游超时'], 500);
            }

            return $this->route($request);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $renewal = $this->renewInvoice($service);
        $renew = app(ServiceRenewService::class);
        $renew->processPaidRenewInvoice($renewal);
        $renewal->refresh();
        $this->assertSame('kk-CaseSensitive7', $renewal->config_snapshot['direct_renew_checkpoint']['host_id'] ?? null);
        $this->assertArrayNotHasKey('next_due_at', $renewal->config_snapshot['direct_renew_checkpoint'] ?? []);
        $this->assertSame('2027-01-06 23:59:59', $service->fresh()->expires_at?->format('Y-m-d H:i:s'));

        $renew->processPaidRenewInvoice($renewal->fresh());
        $preview = $renew->previewForUser(User::query()->findOrFail($service->user_id), (int) $service->id);
        $this->assertSame([], $preview['cycles']);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'renew')
            ->count());
        $this->assertStringContainsString('待核实', (string) app(InvoiceRefundResourceGuard::class)->blockedReason($renewal->fresh()));
    }

    public function test_renewal_quote_over_limit_stops_before_checkpoint(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'query_price/renew') {
                return $this->ok(['pay_price' => '66.00']);
            }

            return $this->route($request);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $renewal = $this->renewInvoice($service);
        app(ServiceRenewService::class)->processPaidRenewInvoice($renewal);
        $renewal->refresh();
        $this->assertArrayNotHasKey('direct_renew_checkpoint', $renewal->config_snapshot ?? []);
        $this->assertSame('2027-01-06 23:59:59', $service->fresh()->expires_at?->format('Y-m-d H:i:s'));
        Http::assertNotSent(fn (Request $request) => $this->endpoint($request) === 'renew');
    }

    public function test_plugin_bulk_connect_action_imports_selected_products_with_permission_payload(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        $supplier = $this->supplier();
        $first = FirstProductGroup::query()->firstOrCreate(['code' => 'vps'], [
            'name' => '云服务器', 'slug' => 'kk-cloud', 'product_type' => 'cloud_server', 'is_visible' => 1,
        ]);
        $ids = array_map(fn (array $item): int => (int) $item['id'], (new KuaikuaiEcsPlugin)->getProductCatalog($supplier)['products']);
        $result = (new KuaikuaiEcsPlugin)->execute([
            'action' => 'server.supplier.bulk_connect',
            'context' => ['supplier' => $supplier],
            'payload' => [
                'first_product_group_code' => 'vps',
                'first_product_group_id' => (int) $first->id,
                'second_product_group_id' => null,
                'product_ids' => $ids,
                'default_status' => 1,
                'auto_create_groups' => true,
            ],
        ]);
        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['data']['created_count']);
        $this->assertSame(1, $result['data']['skipped_count']);
        $this->assertNotSame('', (string) ($result['data']['skipped_items'][0]['reason'] ?? ''));

        // 错误组合（自动建目录却传三级分类）在插件边界被拒绝。
        try {
            (new KuaikuaiEcsPlugin)->execute([
                'action' => 'server.supplier.bulk_connect',
                'context' => ['supplier' => $supplier],
                'payload' => [
                    'first_product_group_code' => 'vps', 'first_product_group_id' => (int) $first->id,
                    'second_product_group_id' => 0, 'third_product_group_id' => 1,
                    'product_ids' => [$ids[0]], 'default_status' => 1, 'auto_create_groups' => true,
                ],
            ]);
            $this->fail('自动建目录不应接受三级分类');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('自动创建目录', $exception->getMessage());
        }
    }

    public function test_product_admin_update_keeps_managed_cycle_set_and_cost_limit(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        [$supplier, $product] = $this->fixture();
        $admin = app(ProductAdminService::class);
        $third = ThirdProductGroup::query()->findOrFail((int) $product->product_group_id);
        $second = SecondProductGroup::query()->findOrFail((int) $third->second_product_group_id);
        $hierarchy = [
            'first_product_group_id' => (int) $second->first_product_group_id,
            'second_product_group_id' => (int) $second->id,
            'third_product_group_id' => (int) $third->id,
        ];
        $updated = $admin->updateProduct($product, [
            'custom_display_name' => '快快改价商品', 'product_type' => 'cloud_server', 'console_template' => 'compute',
            ...$hierarchy,
            'pricing' => ['monthly' => '90.00'],
            'config_options' => $product->config_options, 'purchase_requires' => [],
            'stock' => 1, 'status' => 1, 'auto_setup' => 1, 'setup_fee' => '0.00',
            'upstream_binding' => [
                'supplier_id' => (int) $supplier->id,
                'upstream_product_id' => app(PluginBindingResolver::class)->upstreamProductIdForProduct($product),
                'max_monthly_cost' => '70.00',
            ],
        ]);
        $this->assertSame('90.00', $updated->pricing['monthly'] ?? null);
        $this->assertSame('2280.00', $updated->pricing['biennially'] ?? null);
        $this->assertSame('3420.00', $updated->pricing['triennially'] ?? null);
        $this->assertCount(6, $updated->pricing);
        $binding = app(PluginBindingResolver::class)->productPurchaseBinding($updated->fresh());
        $this->assertSame('70.00', $binding['config']['max_monthly_cost']);
        $this->assertSame(71, $binding['config']['purchase_spec']['line_id']);

        // 管理端不允许把固定套餐换绑到其他上游编号。
        try {
            $admin->updateProduct($updated->fresh(), [
                'custom_display_name' => '快快改价商品', 'product_type' => 'cloud_server', 'console_template' => 'compute',
                ...$hierarchy,
                'pricing' => ['monthly' => '90.00'], 'config_options' => $product->config_options,
                'purchase_requires' => [], 'stock' => 1, 'status' => 1, 'auto_setup' => 1, 'setup_fee' => '0.00',
                'upstream_binding' => [
                    'supplier_id' => (int) $supplier->id, 'upstream_product_id' => '999999',
                ],
            ]);
            $this->fail('已对接固定套餐不能换绑');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('不可换绑', $exception->getMessage());
        }
    }

    public function test_downstream_detail_reads_string_instance_and_renders_supplier_card(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        [$supplier, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $user = User::query()->findOrFail($service->user_id);
        $detail = app(ServiceDetailService::class)->getDetailForUser($user, (int) $service->id, true);
        $this->assertSame('kk-CaseSensitive7', $detail['upstream']['host_id'] ?? null);
        $this->assertSame('203.0.113.20', $detail['upstream']['dedicated_ip'] ?? null);
        $card = app(SupplierPluginCardRenderer::class)->render($supplier, [
            'binding' => app(PluginBindingResolver::class)->supplierBindingProjection($supplier),
            'remote' => ['lines' => '测试线路（71）'],
        ]);
        $this->assertSame('快快测试代理', $card['title'] ?? null);
        $this->assertSame('测试线路（71）', $card['fields'][0]['value'] ?? null);
    }

    public function test_lost_buy_response_keeps_uncertain_checkpoint_and_blocks_retry(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'buy') {
                return Http::response(['code' => 500, 'message' => '上游超时'], 500);
            }

            return $this->route($request);
        });
        [$supplier, $product, $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $this->assertNotNull($service->provision_data['upstream_provision_uncertain_at'] ?? null);
        $this->assertSame(null, app(PluginBindingResolver::class)->upstreamServiceIdForService($service->fresh()));
        try {
            app(ProvisionService::class)->retryFailedProvision($order->fresh());
            $this->fail('结果未确认时禁止自动重发');
        } catch (ProvisionRetryNotAllowedException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'buy')
            ->count());
    }

    public function test_six_cycle_option_prices_are_explicit_and_match_cost_limit(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'query_price/buy') {
                $this->assertSame(24, $request->data()['months'] ?? null);

                return $this->ok(['pay_price' => '1824.00']);
            }

            return $this->route($request);
        });
        [, $product, $oldOrder, $oldInvoice] = $this->fixture();
        $oldOrder->forceFill(['status' => OrderStatus::CANCELLED])->save();
        $oldInvoice->forceFill(['status' => InvoiceStatus::CANCELLED])->save();
        $user = User::factory()->create();
        $config = ['os' => '0001', 'system_disk_size' => 50, 'bw' => 11];
        $quotes = app(SiteProductQuoteService::class);

        $biennial = $quotes->quoteForUser($product, ['billing_cycle' => 'biennially', 'quantity' => 1, 'config' => $config], $user);
        $this->assertSame('2544.00', $biennial['total_amount']);
        $this->assertSame('264.00', $biennial['config_amount']);
        $biennialItems = collect($biennial['items'])->keyBy('field');
        $this->assertSame('120.00', $biennialItems['system_disk_size']['amount'] ?? null);
        $this->assertSame('144.00', $biennialItems['bw']['amount'] ?? null);

        $triennial = $quotes->quoteForUser($product, ['billing_cycle' => 'triennially', 'quantity' => 1, 'config' => $config], $user);
        $this->assertSame('3816.00', $triennial['total_amount']);
        $this->assertSame('396.00', $triennial['config_amount']);
        $triennialItems = collect($triennial['items'])->keyBy('field');
        $this->assertSame('180.00', $triennialItems['system_disk_size']['amount'] ?? null);
        $this->assertSame('216.00', $triennialItems['bw']['amount'] ?? null);

        $invoice = app(CheckoutService::class)->create($user->id, [
            'product_id' => $product->id, 'billing_cycle' => 'biennially', 'quantity' => 1,
            'config' => $config, 'quote_token' => $biennial['quote_token'],
        ], ['idempotency_key' => 'kk-biennial-checkout']);
        $invoice->update(['status' => InvoiceStatus::PAID, 'paid_at' => now()]);
        $order = $invoice->order()->firstOrFail();
        $order->update(['status' => OrderStatus::PAID, 'paid_at' => now()]);
        $this->assertSame('264.00', (string) ($order->config_pricing_snapshot['unit_config_amount'] ?? ''));
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $this->assertSame('kk-CaseSensitive7', app(PluginBindingResolver::class)->upstreamServiceIdForService($service));
        $this->assertSame('11.00', $service->provision_data['kuaikuai_option_cost'] ?? null);
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'query_price/buy'
            && $request['bandwidth'] === 11 && $request['months'] === 24
            && $request['system_disk_data'] === '{"type":"SSD","size":50}');
        Http::assertSent(fn (Request $request) => $this->endpoint($request) === 'buy'
            && $request['bandwidth'] === 11 && $request['months'] === 24
            && $request['system_disk_data'] === '{"type":"SSD","size":50}');
    }

    public function test_expired_status_sync_and_provision_mapping(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'instance/info') {
                return $this->ok([
                    'instance_id' => self::INSTANCE, 'status' => 6, 'ip' => '203.0.113.20',
                    'end_time' => '2027-01-06', 'system_name' => 'Debian 12',
                ]);
            }

            return $this->route($request);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $this->assertSame(ServiceStatus::EXPIRED, (int) $service->status);
        $service->forceFill(['status' => ServiceStatus::ACTIVE])->save();
        $summary = app(ServiceStatusSyncService::class)->syncServices(Service::query()->whereKey($service->id)->get());
        $this->assertSame(1, $summary['synced']);
        $this->assertSame(ServiceStatus::EXPIRED, (int) $service->fresh()->status);
    }

    public function test_pending_direct_renew_checkpoint_never_falls_back_to_local_renewal(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'renew') {
                return Http::response(['code' => 500, 'message' => '上游超时'], 500);
            }

            return $this->route($request);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $renewal = $this->renewInvoice($service);
        $renew = app(ServiceRenewService::class);
        $renew->processPaidRenewInvoice($renewal);
        $renewal->refresh();
        $this->assertSame('kk-CaseSensitive7', $renewal->config_snapshot['direct_renew_checkpoint']['host_id'] ?? null);
        $before = '2027-01-06 23:59:59';
        $this->assertSame($before, $service->fresh()->expires_at?->format('Y-m-d H:i:s'));
        $guard = app(InvoiceRefundResourceGuard::class);

        DB::table('service_upstream_bindings')->where('service_id', $service->id)->update(['provider_key' => 'kuaikuai_disabled']);
        $blockedByCapability = $renew->processPaidRenewInvoice($renewal->fresh());
        $this->assertSame($before, $blockedByCapability?->expires_at?->format('Y-m-d H:i:s'));
        $renewal->refresh();
        $this->assertNotEmpty($renewal->config_snapshot['direct_renew_checkpoint'] ?? null);
        $this->assertSame('failed', $renewal->config_snapshot['renew_fulfillment_status'] ?? null);
        $this->assertStringContainsString('待核实', (string) $guard->blockedReason($renewal->fresh()));

        DB::table('service_upstream_bindings')->where('service_id', $service->id)
            ->update(['provider_key' => 'kuaikuai_ecs', 'upstream_service_id' => '']);
        $blockedByBinding = $renew->processPaidRenewInvoice($renewal->fresh());
        $this->assertSame($before, $blockedByBinding?->expires_at?->format('Y-m-d H:i:s'));
        $renewal->refresh();
        $this->assertNotEmpty($renewal->config_snapshot['direct_renew_checkpoint'] ?? null);
        $this->assertSame('failed', $renewal->config_snapshot['renew_fulfillment_status'] ?? null);
        $this->assertStringContainsString('待核实', (string) $guard->blockedReason($renewal->fresh()));

        DB::table('service_upstream_bindings')->where('service_id', $service->id)
            ->update(['upstream_service_id' => 'kk-CaseSensitive7']);
        $nextDue = Carbon::parse('2027-02-06 23:59:59', config('app.timezone'))->timestamp;
        $confirmed = $renew->confirmDirectRenewalManually($renewal->fresh(), $nextDue, '已核对上游扣费与到期时间', 1);
        $this->assertSame('2027-02-06 23:59:59', $confirmed->expires_at?->format('Y-m-d H:i:s'));
        $renewal->refresh();
        $this->assertEmpty($renewal->config_snapshot['direct_renew_checkpoint'] ?? null);
        $this->assertSame('succeeded', $renewal->config_snapshot['renew_fulfillment_status'] ?? null);
        $this->assertTrue($renew->isRenewInvoiceFulfilled($renewal->fresh(), $confirmed));
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'renew')
            ->count());
    }

    public function test_upstream_confirmed_checkpoint_finishes_without_recharging(): void
    {
        Http::fake(function (Request $request) {
            if ($this->endpoint($request) === 'renew') {
                return Http::response(['code' => 500, 'message' => '上游超时'], 500);
            }

            return $this->route($request);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $renewal = $this->renewInvoice($service);
        $renew = app(ServiceRenewService::class);
        $renew->processPaidRenewInvoice($renewal);
        $renewal->refresh();
        $snapshot = $renewal->config_snapshot;
        $checkpoint = $snapshot['direct_renew_checkpoint'];
        $checkpoint['next_due_at'] = Carbon::parse('2027-02-06 23:59:59', config('app.timezone'))->timestamp;
        $snapshot['direct_renew_checkpoint'] = $checkpoint;
        $snapshot['renew_fulfillment_status'] = 'processing';
        $renewal->forceFill(['config_snapshot' => $snapshot])->save();

        $done = $renew->processPaidRenewInvoice($renewal->fresh());
        $this->assertSame('2027-02-06 23:59:59', $done?->expires_at?->format('Y-m-d H:i:s'));
        $renewal->refresh();
        $this->assertEmpty($renewal->config_snapshot['direct_renew_checkpoint'] ?? null);
        $this->assertSame('succeeded', $renewal->config_snapshot['renew_fulfillment_status'] ?? null);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'renew')
            ->count());
    }

    public function test_product_admin_restore_revalidates_managed_sale(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        [, $product] = $this->fixture();
        $admin = app(ProductAdminService::class);
        $options = $product->config_options;

        $product->forceFill(['status' => 1, 'config_options' => []])->save();
        $product->delete();
        $invalidRestored = $admin->restoreProduct(Product::withTrashed()->findOrFail($product->id));
        $this->assertFalse($invalidRestored->trashed());
        $this->assertSame(0, (int) $invalidRestored->status);

        $invalidRestored->forceFill(['config_options' => $options, 'status' => 1])->save();
        $invalidRestored->delete();
        $validRestored = $admin->restoreProduct(Product::withTrashed()->findOrFail($invalidRestored->id));
        $this->assertFalse($validRestored->trashed());
        $this->assertSame(1, (int) $validRestored->status);
    }

    public function test_product_admin_update_preserves_and_refills_long_cycles_and_cost_limit(): void
    {
        Http::fake(fn (Request $request) => $this->route($request));
        [$supplier, $product] = $this->fixture();
        $admin = app(ProductAdminService::class);
        $third = ThirdProductGroup::query()->findOrFail((int) $product->product_group_id);
        $second = SecondProductGroup::query()->findOrFail((int) $third->second_product_group_id);
        $hierarchy = [
            'custom_display_name' => '托管改价', 'product_type' => 'cloud_server', 'console_template' => 'compute',
            'first_product_group_id' => (int) $second->first_product_group_id,
            'second_product_group_id' => (int) $second->id,
            'third_product_group_id' => (int) $third->id,
            'config_options' => $product->config_options, 'purchase_requires' => [],
            'stock' => 1, 'status' => 1, 'auto_setup' => 1, 'setup_fee' => '0.00',
            'upstream_binding' => [
                'supplier_id' => (int) $supplier->id,
                'upstream_product_id' => app(PluginBindingResolver::class)->upstreamProductIdForProduct($product),
            ],
        ];
        $product->forceFill(['pricing' => [
            'monthly' => '95.00', 'quarterly' => '285.00', 'semiannually' => '570.00',
            'annually' => '1140.00', 'biennially' => '2000.00', 'triennially' => '3000.00',
        ]])->save();
        $updated = $admin->updateProduct($product->fresh(), $hierarchy + [
            'pricing' => ['monthly' => '95.00', 'quarterly' => '285.00', 'semiannually' => '570.00', 'annually' => '1140.00'],
        ]);
        $this->assertSame('2000.00', $updated->pricing['biennially']);
        $this->assertSame('3000.00', $updated->pricing['triennially']);
        $this->assertSame('65.00', app(PluginBindingResolver::class)->productPurchaseBinding($updated->fresh())['config']['max_monthly_cost']);

        $updated->forceFill(['pricing' => ['monthly' => '95.00']])->save();
        $refilled = $admin->updateProduct($updated->fresh(), $hierarchy + ['pricing' => ['monthly' => '96.00']]);
        $this->assertCyclePrices('96.00', $refilled->pricing);
        $this->assertSame('65.00', app(PluginBindingResolver::class)->productPurchaseBinding($refilled->fresh())['config']['max_monthly_cost']);
    }

    public function test_long_renewal_cycles_are_scoped_and_explicit_prices_win(): void
    {
        $explicit = Service::buildDefaultRenewPricing([
            'monthly' => '95.00', 'quarterly' => '285.00', 'biennially' => '2000.00', 'triennially' => '3000.00',
        ], 'monthly', '95.00');
        $this->assertSame('2000.00', $explicit['biennially']['base_amount']);
        $this->assertSame('3000.00', $explicit['triennially']['base_amount']);

        $four = Service::buildDefaultRenewPricing([
            'monthly' => '95.00', 'quarterly' => '285.00', 'semiannually' => '570.00', 'annually' => '1140.00',
        ], 'monthly', '95.00');
        $this->assertSame(['monthly', 'quarterly', 'semiannually', 'annually'], array_keys($four));

        $user = User::factory()->create();
        $third = $this->group();
        $second = $third->secondProductGroup;
        $product = Product::query()->create([
            'custom_display_name' => '普通四周期商品', 'product_type' => 'cloud_server',
            'product_group_id' => $third->id,
            'pricing' => ['monthly' => '50.00', 'quarterly' => '150.00', 'semiannually' => '300.00', 'annually' => '600.00'],
            'setup_fee' => '0.00', 'config_options' => [], 'purchase_requires' => [],
            'stock' => -1, 'status' => 1, 'auto_setup' => 0,
        ]);
        $service = Service::query()->create([
            'user_id' => $user->id, 'product_id' => $product->id, 'name' => '普通续费实例', 'domain' => '',
            'billing_cycle' => 'monthly', 'amount' => '50.00', 'locked_pricing' => [],
            'status' => ServiceStatus::ACTIVE, 'expires_at' => now()->addMonth(), 'auto_renew' => 0,
            'provision_data' => [],
        ]);
        $renew = app(ServiceRenewService::class);
        $this->assertCount(4, $renew->previewForUser($user, $service->id)['cycles']);
        foreach (['biennially', 'triennially'] as $cycle) {
            try {
                $renew->createRenewInvoiceForUser($user, $service->id, $cycle);
                $this->fail('普通商品不得续费长周期');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('不支持所选续费周期', $exception->getMessage());
            }
        }

        $product->forceFill(['pricing' => [
            'monthly' => '50.00', 'quarterly' => '150.00', 'semiannually' => '300.00', 'annually' => '600.00',
            'biennially' => '1000.00', 'triennially' => '1500.00',
        ]])->save();
        $this->assertSame(['monthly', 'quarterly', 'semiannually', 'annually'], array_values(V10CatalogService::cycles($product->fresh())));
    }

    private function renewInvoice(Service $service): Invoice
    {
        return Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(), 'user_id' => $service->user_id, 'product_id' => $service->product_id,
            'service_id' => $service->id, 'type' => 'renew', 'amount' => '95.00', 'paid_amount' => '95.00',
            'status' => InvoiceStatus::PAID, 'billing_cycle' => 'monthly', 'paid_at' => now(), 'due_date' => now()->addDay(),
        ]);
    }

    private function supplierId(Service $service): int
    {
        return (int) app(PluginBindingResolver::class)->supplierIdForService($service);
    }

    private function supplier(): Supplier
    {
        $supplier = Supplier::query()->create(['name' => '快快测试代理', 'code' => 'fixture-kuaikuai', 'status' => 1]);
        $config = ['access_key' => 'fixture-identity'];
        app(UpstreamBindingWriter::class)->syncSupplierBinding($supplier, [
            'provider_key' => 'kuaikuai_ecs', 'api_key' => self::SECRET, 'provider_config' => $config,
        ]);

        return app(PluginBindingResolver::class)->supplierWithRuntimeCredentials($supplier);
    }

    private function fixture(): array
    {
        $supplier = $this->supplier();
        $catalog = new KuaikuaiEcsCatalog(new KuaikuaiEcsClient);
        $id = $catalog->planId(self::SPEC);
        $item = $catalog->product($id, self::SPEC, $this->plan(), 1);
        $product = Product::query()->create([
            'custom_display_name' => '快快固定规格测试商品', 'product_type' => 'cloud_server', 'console_template' => 'compute',
            'pricing' => ['monthly' => '95.00', 'quarterly' => '285.00', 'semiannually' => '570.00',
                'annually' => '1140.00', 'biennially' => '2280.00', 'triennially' => '3420.00'], 'setup_fee' => '0.00',
            'config_options' => (new KuaikuaiEcsPlugin)->getProductConfigTemplate($supplier, $id)['config_options'],
            'purchase_requires' => [], 'stock' => 1, 'status' => 1, 'auto_setup' => 1, 'product_group_id' => $this->group()->id,
        ]);
        app(UpstreamBindingWriter::class)->syncProductBinding($product, $supplier, $id,
            productConfig: ['purchase_spec' => self::SPEC, 'max_monthly_cost' => '65.00']);
        $user = User::factory()->create();
        $order = Order::query()->create([
            'order_no' => Order::generateOrderNo(), 'user_id' => $user->id, 'product_id' => $product->id,
            'type' => 'new', 'amount' => '95.00', 'paid_amount' => '95.00', 'status' => OrderStatus::PAID,
            'billing_cycle' => 'monthly', 'quantity' => 1, 'paid_at' => now(),
            'config_snapshot' => ['os' => '0001', 'stock_reserved' => 1, 'product_full_path' => '云服务器/测试'],
            'config_pricing_snapshot' => ['upstream_purchase_fingerprint' => app(CheckoutService::class)->managedUpstreamPurchaseFingerprint($product)],
        ]);
        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(), 'user_id' => $user->id, 'product_id' => $product->id,
            'order_id' => $order->id, 'type' => 'new', 'amount' => '95.00', 'paid_amount' => '95.00',
            'status' => InvoiceStatus::PAID, 'billing_cycle' => 'monthly', 'paid_at' => now(), 'due_date' => now()->addDay(),
        ]);

        return [$supplier, $product, $order, $invoice];
    }

    private function route(Request $request, bool $secondInStock = false, string $renewPrice = '45.00')
    {
        $this->assertSame('POST', $request->method());
        $this->assertSame(['fixture-identity'], $request->header('Identity'));
        $data = $request->data();
        $this->assertSame('2026-12-06 14:15:16', $data['request_time']);
        $this->assertSame(1, $data['sign_type']);
        $signed = array_diff_key($data, ['sign' => true, 'sign_type' => true]);
        ksort($signed, SORT_STRING);
        $this->assertSame(md5(implode('&', array_map(fn ($key, $value) => "$key=$value", array_keys($signed), $signed)).'&key='.self::SECRET), $data['sign']);
        $endpoint = $this->endpoint($request);
        $instance = $data['instance_id'] ?? self::INSTANCE;
        if (str_starts_with($endpoint, 'instance/') || $endpoint === 'renew' || $endpoint === 'query_price/renew') {
            $this->assertContains($data['instance_id'], $secondInStock ? [self::INSTANCE, self::SECOND_INSTANCE] : [self::INSTANCE]);
        }

        return $this->ok(match ($endpoint) {
            'region/enable_line_list' => [['id' => 71, 'name' => '测试线路'], ['id' => 82, 'name' => '第二线路']],
            'region/inventory' => [
                ['line_id' => 71, 'is_sellout' => 2, 'cpu_model_list' => [['cpu_model_id' => 29, 'is_sellout' => 2]]],
                ['line_id' => 82, 'is_sellout' => $secondInStock ? 2 : 1, 'cpu_model_list' => [['cpu_model_id' => 6, 'is_sellout' => 2]]],
            ],
            'config/plan_list' => $this->planCatalog((int) $data['line_id']),
            'region/enable_mirror_list' => [
                ['name' => 'Debian', 'children' => [['id' => '0001', 'name' => 'Debian 12']]],
                ['name' => 'Ubuntu', 'children' => [
                    ['id' => '0014', 'name' => 'Ubuntu 22.04'],
                    ['id' => self::UBUNTU_IMAGE, 'name' => 'Ubuntu 24.04'],
                ]],
            ],
            'query_price/buy' => ['pay_price' => (int) ($data['bandwidth'] ?? 0) === 11 ? '76.00' : 42],
            'query_price/renew' => ['pay_price' => $renewPrice],
            'buy' => [$data['line_id'] === 82 ? self::SECOND_INSTANCE : self::INSTANCE],
            'renew' => ['instance_id' => $instance, 'end_time' => '2027-02-06 23:59:59'],
            'instance/info' => ['instance_id' => $instance, 'status' => 5, 'ip' => '203.0.113.20', 'end_time' => '2027-01-06', 'system_name' => 'Debian 12'],
            'instance/control', 'instance/reset_pwd', 'instance/reinstall' => ['instance_id' => self::INSTANCE],
            'instance/console' => ['instance_id' => self::INSTANCE, 'url' => 'https://console.example.test/view?ticket=fixture'],
            default => $this->fail("未声明的请求：{$endpoint}"),
        });
    }

    private function plan(array $overrides = []): array
    {
        return $overrides + ['line_id' => 71, 'line_name' => '测试线路', 'cpu_model_id' => 29, 'cpu' => 2, 'memory' => 4,
            'cpu_model_name' => 'Xeon Platinum 8272CL/8275CL',
            'net_type_id' => 5, 'bill_method' => 1, 'system_disk_type' => 'SSD', 'system_disk_default_size' => 40,
            'default_bandwidth' => 8, 'default_protect' => 0, 'is_sellout' => 2, 'base_price' => 43];
    }

    private function planCatalog(int $lineId): array
    {
        $balanced = ['system_disk_type' => '均衡型SSD', 'option_refs' => ['disk_rule' => 'disk_balanced', 'bandwidth_rule' => 'bandwidth_test']];
        $enhanced = ['system_disk_type' => '增强型SSD', 'option_refs' => ['disk_rule' => 'disk_enhanced']];
        $rules = [
            'disk_balanced' => [
                ['disk_property' => 1, 'disk_type' => 'SSD', 'disk_type_name' => '均衡型SSD', 'default_size' => 40,
                    'max_size' => 60, 'increments' => 10, 'increments_price' => 5],
                ['disk_property' => 1, 'disk_type' => 'SSD-1', 'disk_type_name' => '读取型SSD'],
                ['disk_property' => 2, 'disk_type' => 'SSD', 'disk_type_name' => '数据盘SSD', 'default_size' => 20,
                    'max_size' => 60, 'increments' => 10, 'increments_price' => 5, 'default_price' => 10, 'max_num' => 2],
            ],
            'disk_enhanced' => [['disk_property' => 1, 'disk_type' => 'SSD', 'disk_type_name' => '增强型SSD']],
        ];
        $plans = $lineId === 71 ? [
            $this->plan($balanced),
            $this->plan(['system_disk_type' => '读取型SSD'] + $balanced),
            $this->plan(['cpu' => 4, 'system_disk_type' => '数据盘SSD'] + $balanced),
            $this->plan(['cpu' => 6, 'option_refs' => ['disk_rule' => 'unknown']] + $balanced),
        ] : [
            $this->plan([
                'line_id' => 82, 'line_name' => '第二线路', 'cpu_model_id' => 6, 'cpu_model_name' => 'AMD R9-9950X',
                'cpu' => 4, 'memory' => 8, 'base_price' => 84,
            ]),
            $this->plan(['line_id' => 82, 'cpu' => 6, 'available_zone_id' => 1] + $enhanced),
            $this->plan(['line_id' => 82, 'cpu' => 6, 'available_zone_id' => 2] + $enhanced),
        ];

        return ['plans' => $plans, 'options' => [
            'disk_rules' => $rules,
            'bandwidth_rules' => ['bandwidth_test' => [
                'default_size' => 8, 'max_size' => 14, 'default_increments' => 1, 'default_increments_price' => 2,
                'tier_rules' => [
                    ['start_size' => 8, 'end_size' => 10, 'increments' => 1, 'increments_price' => 1],
                    ['start_size' => 10, 'end_size' => 14, 'increments' => 1, 'increments_price' => 4],
                ],
            ]],
        ]];
    }

    private function importPayload(array $ids): array
    {
        $third = $this->group();
        $second = $third->secondProductGroup;
        $first = $second->firstProductGroup;

        return [
            'first_product_group_code' => $first->code,
            'first_product_group_id' => $first->id,
            'second_product_group_id' => $second->id,
            'third_product_group_id' => $third->id,
            'product_ids' => $ids,
            'default_status' => 1,
        ];
    }

    private function group(): ThirdProductGroup
    {
        $first = FirstProductGroup::query()->firstOrCreate(['code' => 'vps'], [
            'name' => '云服务器', 'slug' => 'kuaikuai-cloud', 'product_type' => 'cloud_server', 'is_visible' => 1,
        ]);
        $second = SecondProductGroup::query()->firstOrCreate(['slug' => 'kuaikuai-fixture'], [
            'first_product_group_id' => $first->id, 'name' => '快快测试', 'is_visible' => 1,
        ]);

        return ThirdProductGroup::query()->firstOrCreate(['slug' => 'kuaikuai-fixture'], [
            'second_product_group_id' => $second->id, 'name' => '弹性云', 'is_visible' => 1,
        ]);
    }

    private function endpoint(Request $request): string
    {
        return substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/api/v1/'));
    }

    private function assertCyclePrices(string $price, array $prices): void
    {
        $this->assertCount(6, $prices);
        foreach (['monthly' => 1, 'quarterly' => 3, 'semiannually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36] as $cycle => $months) {
            $this->assertSame(number_format((float) $price * $months, 2, '.', ''), $prices[$cycle]);
        }
    }

    private function isWrite(Request $request): bool
    {
        return in_array($this->endpoint($request), ['buy', 'renew', 'instance/control', 'instance/reset_pwd', 'instance/reinstall'], true);
    }

    private function ok(array $data)
    {
        return Http::response(['code' => 200, 'message' => '成功', 'data' => $data]);
    }
}
