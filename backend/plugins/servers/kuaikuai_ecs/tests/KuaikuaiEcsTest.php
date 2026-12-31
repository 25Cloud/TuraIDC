<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Tests;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Http\Requests\Admin\V2\UserService\StoreUserServiceRequest;
use App\Http\Requests\Admin\V2\UserService\UpdateUserServiceMetaRequest;
use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\Invoice;
use App\Models\OperationLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\Service;
use App\Models\ServiceRefundHold;
use App\Models\Supplier;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\ClientServiceConsole\ServiceSnapshotService;
use App\Services\ClientServiceConsole\ServiceUpgradeService;
use App\Services\ClientServiceConsole\ServiceVncService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\InvoiceRefundResourceGuard;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\SupplierPluginCardRenderer;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\ProductCatalog\ProductAdminService;
use App\Services\ProductCatalog\ProductSyncService;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Site\SiteProductQuoteService;
use App\Services\Upstream\Contracts\ProvidesDirectUpgradeReconciliation;
use App\Services\Upstream\ProviderResolver;
use App\Services\User\UserService;
use App\Services\ZjmfUpstream\V10CatalogService;
use App\Support\AdminPermissions;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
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

    public function test_upgrade_uses_the_same_instance_and_switches_renewal_pricing_only_after_payment(): void
    {
        [$service, $target, $upgrade, $invoice] = $this->upgradeFixture();
        $this->assertSame('26.80', (string) $invoice->amount);
        Sanctum::actingAs($service->user);
        $base = "/api/v2/client/services/{$service->id}";
        $this->getJson($base)->assertOk()->assertJsonPath('data.service.actions.upgrade', true)
            ->assertJsonPath('data.service.upstream.host_id', self::INSTANCE);
        $this->getJson("$base/upgrades")->assertOk()->assertJsonPath('data.options.0.requires_restart', true);
        $this->postJson("$base/upgrades/quotes", ['product_id' => $target->id, 'billing_cycle' => 'monthly'])
            ->assertOk()->assertJsonPath('data.quote.amount_total', '26.80');
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'upgrade');
        $order = $invoice->order;
        $result = $upgrade->processPaidUpgradeOrder($order);
        $this->assertSame($target->id, $result->product_id);
        $this->assertSame('156.00', $result->locked_pricing['monthly']['base_amount']);
        $this->assertSame(8, $result->provision_data['requested_config']['memory']);
        $stale = $this->renewInvoice($service);
        app(ServiceRenewService::class)->processPaidRenewInvoice($stale);
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'renew');
        $resolver = app(PluginBindingResolver::class);
        $this->assertSame('120.00', $resolver->productBindingConfigForService($result)['max_monthly_cost']);
        $this->assertSame(self::INSTANCE, $resolver->upstreamServiceIdForService($result));
        $upgrade->processPaidUpgradeOrder($order);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $this->endpoint($r) === 'upgrade'));
    }

    public function test_upgrade_rechecks_the_paid_invoice_before_sending_a_charge(): void
    {
        [, , $upgrade, $invoice] = $this->upgradeFixture();
        $invoice->update(['paid_amount' => '0.00']);
        try {
            $upgrade->processPaidUpgradeOrder($invoice->order);
            $this->fail('未足额支付的升配账单不能触发采购');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('升级支付', $exception->getMessage());
        }
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'upgrade');
    }

    public function test_lost_upgrade_response_cannot_charge_twice(): void
    {
        [$service, $target, $upgrade, $invoice] = $this->upgradeFixture(true);
        foreach ([1, 2] as $attempt) {
            try {
                $upgrade->processPaidUpgradeOrder($invoice->order->fresh());
                $this->fail('升级结果不明时禁止继续提交');
            } catch (BusinessException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
        $this->assertNotSame($target->id, $service->fresh()->product_id);
        $this->assertNotEmpty($service->fresh()->provision_data['direct_upgrade_pending']);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $this->endpoint($r) === 'upgrade'));
    }

    public function test_upgrade_rejects_unavailable_or_unrelated_target(): void
    {
        [$service, $target, $upgrade] = $this->upgradeFixture();
        $target->forceFill(['status' => 0])->save();
        $this->assertSame([], $upgrade->previewForUser($service->user, $service->id)['options']);
        try {
            $upgrade->quoteForUser($service->user, $service->id, ['product_id' => $target->id, 'billing_cycle' => 'monthly']);
            $this->fail('下架目标不可升级');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('不可升级', $exception->getMessage());
        }
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'upgrade');
    }

    public function test_upgrade_instance_lock_timeout_writes_no_state(): void
    {
        [$service, $target, $upgrade, $invoice] = $this->upgradeFixture();
        $fresh = $service->fresh();
        $fresh->forceFill(['provision_data' => array_replace((array) $fresh->provision_data, [
            'direct_upgrade_pending' => 4321,
            'kuaikuai_resources' => ['scope' => ['groups' => [18]]],
            'other_marker' => ['keep' => 1],
        ])])->save();
        $orderStatus = (int) $invoice->order->fresh()->status;

        // block() 用真实单调时间等待；释放测试冻结时间，避免锁等待永不超时。
        $this->travelBack();
        $lock = Cache::lock("lock:renew:direct:{$service->id}", 120);
        $this->assertTrue($lock->get());
        try {
            try {
                $upgrade->processPaidUpgradeOrder($invoice->order->fresh());
                $this->fail('实例锁被占用时必须拒绝升级');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('其他进程', $exception->getMessage());
            }

            $after = $service->fresh();
            $this->assertSame(4321, $after->provision_data['direct_upgrade_pending'] ?? null);
            $this->assertSame([18], $after->provision_data['kuaikuai_resources']['scope']['groups'] ?? null);
            $this->assertSame(['keep' => 1], $after->provision_data['other_marker'] ?? null);
            $this->assertArrayNotHasKey('upgrade_error', $after->provision_data ?? []);
            $this->assertSame($orderStatus, (int) $invoice->order->fresh()->status);
            $this->assertSame(0, collect(Http::recorded())
                ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')
                ->count());
        } finally {
            $lock->release();
        }
    }

    public function test_upgrade_failure_preserves_concurrent_markers_and_unknown_result_is_not_replayed(): void
    {
        $state = new \stdClass;
        $state->serviceId = 0;
        [$service, $target, $upgrade, $invoice] = $this->upgradeFixture(true, function () use ($state): void {
            $raw = (string) DB::table('services')->where('id', $state->serviceId)->value('provision_data');
            $data = json_decode($raw, true) ?: [];
            $data['kuaikuai_resources'] = ['scope' => ['groups' => [18], 'policies' => ['asp-test']]];
            $data['other_checkpoint'] = ['invoice_id' => 777, 'state' => 'pending'];
            DB::table('services')->where('id', $state->serviceId)->update(['provision_data' => json_encode($data)]);
        });
        $state->serviceId = (int) $service->id;

        try {
            $upgrade->processPaidUpgradeOrder($invoice->order->fresh());
            $this->fail('升级结果未确认时必须抛出');
        } catch (BusinessException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }

        $after = $service->fresh();
        $this->assertNotEmpty($after->provision_data['direct_upgrade_pending'] ?? null);
        $this->assertSame([18], $after->provision_data['kuaikuai_resources']['scope']['groups'] ?? null);
        $this->assertSame(['asp-test'], $after->provision_data['kuaikuai_resources']['scope']['policies'] ?? null);
        $this->assertSame(777, $after->provision_data['other_checkpoint']['invoice_id'] ?? null);
        $this->assertSame('pending', $after->provision_data['other_checkpoint']['state'] ?? null);
        $this->assertNotEmpty($after->provision_data['upgrade_error'] ?? null);
        $this->assertNotSame((int) $target->id, (int) $after->product_id);
        $this->assertNotEmpty($invoice->order->fresh()->config_snapshot['direct_upgrade_submitted_at'] ?? null);

        try {
            $upgrade->processPaidUpgradeOrder($invoice->order->fresh());
            $this->fail('未知结果第二次提交也不得重放');
        } catch (BusinessException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')
            ->count());
    }

    public function test_admin_manual_service_accepts_kuaikuai_string_host_and_legacy_int(): void
    {
        Http::fake(fn (Request $r) => $this->route($r));
        [$supplier, $product] = $this->fixture();
        $product->forceFill(['stock' => 5])->save();
        $user = User::factory()->create();
        $users = app(UserService::class);
        $context = ['operator_id' => 99, 'operator_name' => '管理员', 'trace_id' => 'trace-admin-host'];

        $created = $users->createManualService($user, [
            'product_id' => $product->id, 'billing_cycle' => 'monthly', 'source_type' => 'upstream',
            'status' => ServiceStatus::ACTIVE, 'auto_renew' => 0, 'create_order' => 0, 'create_invoice' => 0,
            'deduct_balance' => 0, 'upstream_host_id' => 'kk-AdminHost1',
            'expires_at' => now()->addMonth()->format('Y-m-d H:i:s'), 'name' => '管理员字符串实例',
        ], $context);
        $service = Service::query()->findOrFail((int) $created['id']);
        $this->assertSame('kk-AdminHost1', $service->provision_data['upstream_host_id'] ?? null);
        $this->assertSame('kk-AdminHost1', app(PluginBindingResolver::class)->upstreamServiceIdForService($service));

        $users->updateServiceMeta($user, (int) $service->id, ['upstream_host_id' => 'kk-AdminLinked2'], $context);
        $service->refresh();
        $this->assertSame('kk-AdminLinked2', $service->provision_data['upstream_host_id'] ?? null);
        $this->assertSame('kk-AdminLinked2', app(PluginBindingResolver::class)->upstreamServiceIdForService($service));
        $this->assertSame(['kk-AdminLinked2'], $service->provision_data['upstream_host_ids'] ?? null);
        $log = OperationLog::query()->where('action', 'service.console.meta.update')
            ->where('subject_id', (int) $service->id)->latest('id')->firstOrFail();
        $this->assertSame('kk-AdminHost1', $log->context['previous_upstream_host_id'] ?? null);
        $this->assertSame('kk-AdminLinked2', $log->context['upstream_host_id'] ?? null);

        // 非法/0 在服务层同样拒绝，且不破坏现有绑定。
        foreach (['0', '-5', 'bad id', 'a/b'] as $invalid) {
            try {
                $users->updateServiceMeta($user, (int) $service->id, ['upstream_host_id' => $invalid], $context);
                $this->fail('非法上游实例编号必须拒绝：'.$invalid);
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('有效的上游主机 ID', $exception->getMessage());
            }
        }
        $this->assertSame('kk-AdminLinked2', app(PluginBindingResolver::class)->upstreamServiceIdForService($service->fresh()));

        // 旧整数路径回归。
        $createdInt = $users->createManualService($user, [
            'product_id' => $product->id, 'billing_cycle' => 'monthly', 'source_type' => 'upstream',
            'status' => ServiceStatus::ACTIVE, 'auto_renew' => 0, 'create_order' => 0, 'create_invoice' => 0,
            'deduct_balance' => 0, 'upstream_host_id' => '112233',
            'expires_at' => now()->addMonth()->format('Y-m-d H:i:s'), 'name' => '管理员整数实例',
        ], $context);
        $intService = Service::query()->findOrFail((int) $createdInt['id']);
        $this->assertSame(112233, $intService->provision_data['upstream_host_id'] ?? null);
        $this->assertSame('112233', app(PluginBindingResolver::class)->upstreamServiceIdForService($intService));
        $users->updateServiceMeta($user, (int) $intService->id, ['upstream_host_id' => 445566], $context);
        $intService->refresh();
        $this->assertSame(445566, $intService->provision_data['upstream_host_id'] ?? null);
        $this->assertSame(['445566'], array_map('strval', (array) ($intService->provision_data['upstream_host_ids'] ?? [])));
        $intLog = OperationLog::query()->where('action', 'service.console.meta.update')
            ->where('subject_id', (int) $intService->id)->latest('id')->firstOrFail();
        $this->assertSame(112233, $intLog->context['previous_upstream_host_id'] ?? null);
        $this->assertSame(445566, $intLog->context['upstream_host_id'] ?? null);
    }

    public function test_admin_host_id_request_rules_accept_string_and_legacy_int_and_reject_invalid(): void
    {
        $updateRules = UpdateUserServiceMetaRequest::create('/test', 'PUT', [])->rules();
        $storeRules = StoreUserServiceRequest::create('/test', 'POST', ['source_type' => 'upstream'])->rules();
        foreach ([$updateRules, $storeRules] as $rules) {
            foreach (['123', 'kk-Admin_1', 'kk-CaseSensitive7'] as $valid) {
                $this->assertFalse(Validator::make(['upstream_host_id' => $valid, 'source_type' => 'upstream'], [
                    'upstream_host_id' => $rules['upstream_host_id'],
                ])->fails(), $valid);
            }
            foreach (['0', '-1', 'bad id', '01 23', 'a/b', 'kk!'] as $invalid) {
                $this->assertTrue(Validator::make(['upstream_host_id' => $invalid, 'source_type' => 'upstream'], [
                    'upstream_host_id' => $rules['upstream_host_id'],
                ])->fails(), $invalid);
            }
        }
    }

    public function test_snapshot_create_defaults_to_seven_days_and_system_disk_and_honors_explicit_overrides(): void
    {
        $addBodies = [];
        $state = new \stdClass;
        $state->disks = [
            ['disk_identity' => 'root-fixture', 'disk_property' => 1, 'disk_size' => 40],
            ['disk_identity' => 'data-fixture', 'disk_property' => 2, 'disk_size' => 60],
        ];
        Http::fake(function (Request $r) use (&$addBodies, $state) {
            $endpoint = $this->endpoint($r);
            if ($endpoint === 'instance/info') {
                return $this->ok(['instance_id' => self::INSTANCE, 'status' => 5, 'ip' => '203.0.113.20',
                    'end_time' => '2027-01-06', 'disks' => $state->disks]);
            }
            if ($endpoint === 'snapshot/list') {
                return $this->ok(['list' => [], 'total' => 0, 'page' => (int) ($r['page'] ?? 1)]);
            }
            if ($endpoint === 'snapshot/add') {
                $addBodies[] = $r->data();

                return $this->ok(['snapshot_identity' => 'sp-new']);
            }

            return $this->route($r);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        Sanctum::actingAs($service->user);
        $url = "/api/v2/client/services/{$service->id}/snapshots";

        $this->postJson($url, ['name' => '仅名称'])->assertOk();
        $this->assertCount(1, $addBodies);
        $this->assertSame('root-fixture', $addBodies[0]['disk_identity'] ?? null);
        $this->assertSame('2026-12-13', $addBodies[0]['end_time'] ?? null);
        $this->assertSame(2, $addBodies[0]['is_lasting'] ?? null);

        $this->postJson($url, ['name' => '显式覆盖', 'type' => 'snap', 'disk_key' => 'data-fixture', 'keep_days' => 30])->assertOk();
        $this->assertCount(2, $addBodies);
        $this->assertSame('data-fixture', $addBodies[1]['disk_identity'] ?? null);
        $this->assertSame('2027-01-05', $addBodies[1]['end_time'] ?? null);

        $state->disks = [
            ['disk_identity' => 'd1', 'disk_property' => 2, 'disk_size' => 20],
            ['disk_identity' => 'd2', 'disk_property' => 2, 'disk_size' => 30],
        ];
        $this->postJson($url, ['name' => '多盘无唯一默认'])->assertStatus(422);
        $this->assertCount(2, $addBodies);
    }

    public function test_upgrade_blocks_when_older_paid_renewal_is_unfulfilled_even_if_newer_is_fulfilled(): void
    {
        [$service, $target, $upgrade] = $this->upgradeFixture();
        $older = $this->renewInvoice($service);
        $newer = $this->renewInvoice($service);
        $snapshot = is_array($newer->config_snapshot) ? $newer->config_snapshot : [];
        $snapshot['renew_fulfillment_status'] = 'succeeded';
        $snapshot['renew_invoice_id'] = (int) $newer->id;
        $newer->forceFill(['config_snapshot' => $snapshot])->save();
        $this->assertNotSame((int) $older->id, (int) $newer->id);

        try {
            $upgrade->previewForUser($service->user, (int) $service->id);
            $this->fail('较早的已付未履约续费账单必须阻止升级');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请先完成已付款的续费', $exception->getMessage());
        }
    }

    public function test_security_group_create_requires_detail_verification_before_remembering(): void
    {
        Http::fake(function (Request $r) {
            $data = match ($this->endpoint($r)) {
                'instance/info' => ['instance_id' => self::INSTANCE, 'status' => 5, 'security_group_id' => 7,
                    'ip' => '203.0.113.20', 'end_time' => '2027-01-06'],
                'security_group/add' => ['group_id' => 18],
                'security_group/detail' => ['group_id' => 18, 'group_name' => '专用组', 'is_default' => 2, 'line_id' => 82],
                default => null,
            };

            return $data === null ? $this->route($r) : $this->ok($data);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        Sanctum::actingAs($service->user);
        $url = "/api/v2/client/services/{$service->id}/security-groups";

        $this->postJson($url, ['name' => '专用组'])->assertStatus(422);
        Http::assertSent(fn (Request $r) => $this->endpoint($r) === 'security_group/detail'
            && (int) ($r['group_id'] ?? 0) === 18);
        $scope = hash('sha256', implode(':', [$service->user_id, $service->id, $this->supplierId($service), self::INSTANCE]));
        $fresh = $service->fresh();
        $this->assertSame([], $fresh->provision_data['kuaikuai_resources'][$scope]['groups'] ?? []);
    }

    public function test_policy_create_requires_list_verification_before_remembering(): void
    {
        Http::fake(function (Request $r) {
            $data = match ($this->endpoint($r)) {
                'instance/info' => ['instance_id' => self::INSTANCE, 'status' => 5, 'ip' => '203.0.113.20',
                    'end_time' => '2027-01-06', 'disks' => [['disk_identity' => 'root-fixture', 'disk_property' => 1, 'disk_size' => 40]]],
                'snapshot_tactics/add' => ['tactics_identity' => 'asp-bad'],
                'snapshot_tactics/list' => ['list' => []],
                default => null,
            };

            return $data === null ? $this->route($r) : $this->ok($data);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        Sanctum::actingAs($service->user);
        $url = "/api/v2/client/services/{$service->id}/snapshot-policies/actions";

        $this->postJson($url, ['action' => 'create', 'name' => '每日', 'weekdays' => [1, 2], 'hours' => [0, 5],
            'keep_days' => 7, 'overwrite' => false])->assertStatus(422);
        Http::assertSent(fn (Request $r) => $this->endpoint($r) === 'snapshot_tactics/list');
        $scope = hash('sha256', implode(':', [$service->user_id, $service->id, $this->supplierId($service), self::INSTANCE]));
        $fresh = $service->fresh();
        $this->assertSame([], $fresh->provision_data['kuaikuai_resources'][$scope]['policies'] ?? []);
    }

    public function test_security_group_bad_records_do_not_break_groups_and_delete_retry_cleans_local_records(): void
    {
        Http::fake(function (Request $r) {
            $endpoint = $this->endpoint($r);
            if ($endpoint === 'instance/info') {
                return $this->ok(['instance_id' => self::INSTANCE, 'status' => 5, 'security_group_id' => 7,
                    'ip' => '203.0.113.20', 'end_time' => '2027-01-06']);
            }
            if ($endpoint === 'security_group/detail') {
                if ((int) ($r['group_id'] ?? 0) === 99) {
                    return Http::response(['code' => 404, 'message' => '未找到'], 200);
                }

                return $this->ok(['group_id' => 18, 'group_name' => '专用组', 'is_default' => 2, 'line_id' => 71]);
            }
            if ($endpoint === 'security_group/delete') {
                return $this->ok([]);
            }

            return $this->route($r);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $scope = hash('sha256', implode(':', [$service->user_id, $service->id, $this->supplierId($service), self::INSTANCE]));
        $fresh = $service->fresh();
        $data = is_array($fresh->provision_data) ? $fresh->provision_data : [];
        $data['kuaikuai_resources'][$scope]['groups'] = ['18', '99', 'bad-id'];
        $fresh->forceFill(['provision_data' => $data])->save();
        Sanctum::actingAs($service->user);
        $url = "/api/v2/client/services/{$service->id}/security-groups";

        $list = $this->getJson($url)->assertOk()->json('data.groups');
        $ids = array_map(fn (array $group): int => (int) ($group['id'] ?? 0), $list);
        $this->assertContains(7, $ids);
        $this->assertContains(18, $ids);
        $this->assertContains(99, $ids);

        // 18 上游仍存在：删除成功并清理本地；99 上游已不存在：重试可直接补清本地。
        $this->deleteJson("$url/18")->assertOk();
        $this->deleteJson("$url/99")->assertOk();
        $service->refresh();
        $remaining = $service->provision_data['kuaikuai_resources'][$scope]['groups'] ?? [];
        $this->assertNotContains('18', $remaining);
        $this->assertNotContains('99', $remaining);
        Http::assertSent(fn (Request $r) => $this->endpoint($r) === 'security_group/delete'
            && (int) ($r['group_id'] ?? 0) === 18);
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'security_group/delete'
            && (int) ($r['group_id'] ?? 0) === 99);
    }

    public function test_policy_delete_retry_cleans_local_when_upstream_already_missing(): void
    {
        $state = new \stdClass;
        $state->gone = false;
        Http::fake(function (Request $r) use ($state) {
            $data = match ($this->endpoint($r)) {
                'instance/info' => ['instance_id' => self::INSTANCE, 'status' => 5, 'ip' => '203.0.113.20',
                    'end_time' => '2027-01-06', 'disks' => [['disk_identity' => 'root-fixture', 'disk_property' => 1, 'disk_size' => 40]]],
                'snapshot_tactics/add' => ['tactics_identity' => 'asp-test'],
                'snapshot_tactics/list' => ['list' => $state->gone ? [] : [['tactics_identity' => 'asp-test', 'tactics_name' => '每日',
                    'disk_count' => 0, 'disk_details' => [], 'exec_week' => '1,2', 'exec_hour' => '0,5',
                    'keep_days' => 7, 'is_auto_cover' => 2]]],
                default => null,
            };

            return $data === null ? $this->route($r) : $this->ok($data);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        Sanctum::actingAs($service->user);
        $url = "/api/v2/client/services/{$service->id}/snapshot-policies/actions";
        $schedule = ['name' => '每日', 'weekdays' => [1, 2], 'hours' => [0, 5], 'keep_days' => 7, 'overwrite' => false];
        $this->postJson($url, ['action' => 'create'] + $schedule)->assertOk();
        $scope = hash('sha256', implode(':', [$service->user_id, $service->id, $this->supplierId($service), self::INSTANCE]));
        $this->assertSame(['asp-test'], $service->fresh()->provision_data['kuaikuai_resources'][$scope]['policies'] ?? null);

        $state->gone = true;
        $this->postJson($url, ['action' => 'delete', 'policy_id' => 'asp-test'])->assertOk();
        $this->assertSame([], $service->fresh()->provision_data['kuaikuai_resources'][$scope]['policies'] ?? []);
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'snapshot_tactics/delete');
    }

    public function test_admin_upgrade_reconciliation_success_and_idempotent_with_audit(): void
    {
        [$service, $target, $upgrade, $invoice] = $this->upgradeFixture(true);
        try {
            $upgrade->processPaidUpgradeOrder($invoice->order->fresh());
            $this->fail('升级结果未确认必须先失败留检查点');
        } catch (BusinessException) {
            $this->addToAssertionCount(1);
        }
        $order = $invoice->order->fresh();
        $this->assertNotEmpty($order->config_snapshot['direct_upgrade_submitted_at'] ?? null);
        $this->assertNotEmpty($service->fresh()->provision_data['direct_upgrade_pending'] ?? null);
        $oldProductId = (int) $service->fresh()->product_id;
        $adminNoPermission = $this->createAdmin([]);
        Sanctum::actingAs($adminNoPermission);
        $this->getJson('/api/v2/admin/upgrade-reconciliations')->assertStatus(403);

        $admin = $this->createAdmin([AdminPermissions::SERVICE_MANAGE]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v2/admin/upgrade-reconciliations')
            ->assertOk()
            ->assertJsonPath('data.list.0.order_id', (int) $order->id)
            ->assertJsonPath('data.list.0.target_product_id', (int) $target->id)
            ->assertJsonPath('data.list.0.amount', (string) $order->amount)
            ->assertJsonPath('data.list.0.pending_service', true);

        $payload = [
            'confirm' => true, 'reason' => '已核对上游升级回执', 'target_product_id' => (int) $target->id,
            'confirmed_amount' => (string) $order->amount,
            'upstream_result' => 'ticket=upgrade-ok-1 token=secret-abc password=p@ss',
        ];
        $url = "/api/v2/admin/upgrade-reconciliations/{$order->id}";
        $hold = ServiceRefundHold::query()->create([
            'service_id' => (int) $service->id, 'user_id' => (int) $service->user_id,
            'order_id' => (int) $order->id, 'invoice_id' => (int) $invoice->id,
            'reason' => 'refund_pending', 'created_by' => 'test', 'active_flag' => 1, 'released_at' => null,
        ]);
        $this->postJson($url.'/confirm-success', $payload)->assertStatus(422);
        $this->assertSame($oldProductId, (int) $service->fresh()->product_id);
        $this->assertNotEmpty($service->fresh()->provision_data['direct_upgrade_pending'] ?? null);
        $hold->forceFill(['active_flag' => null, 'released_at' => now(), 'release_reason' => 'test'])->save();

        $this->postJson($url.'/confirm-success', array_diff_key($payload, ['confirm' => true]))->assertStatus(422);
        $this->assertSame($oldProductId, (int) $service->fresh()->product_id);
        $this->assertNotEmpty($service->fresh()->provision_data['direct_upgrade_pending'] ?? null);

        $this->postJson($url.'/confirm-success', $payload, ['X-Request-Id' => 'trace-reconcile-ok'])->assertOk()
            ->assertJsonPath('data.result.status', 'succeeded')
            ->assertJsonPath('data.result.idempotent', false)
            ->assertJsonPath('data.result.order_status', OrderStatus::COMPLETED)
            ->assertJsonPath('data.result.service_product_id', (int) $target->id)
            ->assertJsonPath('data.result.target_product_id', (int) $target->id)
            ->assertJsonPath('data.result.amount', '156.00')
            ->assertJsonPath('data.result.invoice_status', InvoiceStatus::PAID);

        $fresh = $service->fresh();
        $this->assertSame((int) $target->id, (int) $fresh->product_id);
        $this->assertSame('156.00', (string) $fresh->amount);
        $this->assertSame('156.00', $fresh->locked_pricing['monthly']['base_amount'] ?? null);
        $this->assertSame(4, $fresh->provision_data['requested_config']['cpu'] ?? null);
        $this->assertSame(8, $fresh->provision_data['requested_config']['memory'] ?? null);
        $this->assertArrayNotHasKey('direct_upgrade_pending', $fresh->provision_data ?? []);
        $this->assertSame('succeeded', $fresh->provision_data['direct_upgrade_reconciliation']['status'] ?? null);
        $this->assertSame('120.00', app(PluginBindingResolver::class)->productBindingConfigForService($fresh)['max_monthly_cost'] ?? null);
        $this->assertSame('kk-CaseSensitive7', app(PluginBindingResolver::class)->upstreamServiceIdForService($fresh));
        $order->refresh();
        $this->assertSame(OrderStatus::COMPLETED, (int) $order->status);
        $this->assertArrayNotHasKey('direct_upgrade_submitted_at', $order->config_snapshot ?? []);
        $this->assertSame('succeeded', $order->config_snapshot['direct_upgrade_reconciliation']['status'] ?? null);
        $redactedResult = 'ticket=upgrade-ok-1 token=[REDACTED] password=[REDACTED]';
        $this->assertSame($redactedResult, $order->config_snapshot['direct_upgrade_reconciliation']['upstream_result'] ?? null);
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->status);
        $this->assertSame('succeeded', $invoice->config_snapshot['direct_upgrade_reconciliation']['status'] ?? null);
        $log = OperationLog::query()->where('action', 'service.console.host_upgrade.reconcile_success')
            ->where('subject_id', (int) $fresh->id)->latest('id')->firstOrFail();
        $this->assertSame((int) $admin->id, (int) ($log->context['operator_id'] ?? 0));
        $this->assertSame((int) $order->id, (int) ($log->context['order_id'] ?? 0));
        $this->assertSame('已核对上游升级回执', $log->context['reason'] ?? null);
        $this->assertSame($redactedResult, $log->context['upstream_result'] ?? null);
        $this->assertSame('trace-reconcile-ok', $log->context['trace_id'] ?? null);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());
        $this->assertNotNull(app(InvoiceRefundResourceGuard::class)->blockedReason($invoice->fresh()));
        $this->postJson($url.'/confirm-success', ['target_product_id' => (int) $target->id + 1] + $payload)->assertStatus(422);
        $this->postJson($url.'/confirm-success', ['confirmed_amount' => '25.00'] + $payload)->assertStatus(422);

        $this->postJson($url.'/confirm-success', $payload)->assertOk()
            ->assertJsonPath('data.result.status', 'succeeded')
            ->assertJsonPath('data.result.idempotent', true)
            ->assertJsonPath('data.result.service_product_id', (int) $target->id);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());
    }

    public function test_admin_upgrade_reconciliation_failure_clears_checkpoint_allows_retry_and_audits(): void
    {
        [$service, $target, $upgrade, $invoice] = $this->upgradeFixture(true);
        try {
            $upgrade->processPaidUpgradeOrder($invoice->order->fresh());
            $this->fail('升级结果未确认必须先失败留检查点');
        } catch (BusinessException) {
            $this->addToAssertionCount(1);
        }
        $order = $invoice->order->fresh();
        $oldProductId = (int) $service->fresh()->product_id;
        $oldAmount = (string) $service->fresh()->amount;
        $admin = $this->createAdmin([AdminPermissions::SERVICE_MANAGE]);
        Sanctum::actingAs($admin);
        $url = "/api/v2/admin/upgrade-reconciliations/{$order->id}";
        $this->postJson($url.'/confirm-failed', ['reason' => '未确认'])->assertStatus(422);
        $this->postJson($url.'/confirm-failed', ['confirm' => true, 'reason' => '确认上游未执行升级',
            'upstream_result' => 'ticket=upgrade-not-run'])->assertOk()
            ->assertJsonPath('data.result.status', 'failed')
            ->assertJsonPath('data.result.idempotent', false)
            ->assertJsonPath('data.result.retryable', true)
            ->assertJsonPath('data.result.refundable_invoice', true)
            ->assertJsonPath('data.result.service_product_id', $oldProductId)
            ->assertJsonPath('data.result.invoice_status', InvoiceStatus::PAID);

        $fresh = $service->fresh();
        $this->assertSame($oldProductId, (int) $fresh->product_id);
        $this->assertSame($oldAmount, (string) $fresh->amount);
        $this->assertArrayNotHasKey('direct_upgrade_pending', $fresh->provision_data ?? []);
        $this->assertSame('failed', $fresh->provision_data['direct_upgrade_reconciliation']['status'] ?? null);
        $this->assertStringContainsString('确认上游未执行升级', (string) ($fresh->provision_data['upgrade_error'] ?? ''));
        $order->refresh();
        $this->assertNotSame(OrderStatus::COMPLETED, (int) $order->status);
        $this->assertArrayNotHasKey('direct_upgrade_submitted_at', $order->config_snapshot ?? []);
        $this->assertSame('failed', $order->config_snapshot['direct_upgrade_reconciliation']['status'] ?? null);
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->status);
        $this->assertSame('failed', $invoice->config_snapshot['direct_upgrade_reconciliation']['status'] ?? null);
        $log = OperationLog::query()->where('action', 'service.console.host_upgrade.reconcile_failed')
            ->where('subject_id', (int) $fresh->id)->latest('id')->firstOrFail();
        $this->assertSame((int) $admin->id, (int) ($log->context['operator_id'] ?? 0));
        $this->assertSame('确认上游未执行升级', $log->context['reason'] ?? null);
        $this->assertSame('ticket=upgrade-not-run', $log->context['upstream_result'] ?? null);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());

        $this->postJson($url.'/confirm-failed', ['confirm' => true, 'reason' => '确认上游未执行升级'])->assertOk()
            ->assertJsonPath('data.result.status', 'failed')->assertJsonPath('data.result.idempotent', true);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());

        // 清理 pending 后管理员可重新发起升级预览（不自动重放上游扣费）。
        $options = app(ServiceUpgradeService::class)->previewForUser($service->user, (int) $service->id)['options'];
        $this->assertSame([(int) $target->id], array_column($options, 'product_id'));
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());

        $normalOrder = Order::query()->where('type', OrderType::NEW)->latest('id')->firstOrFail();
        $this->postJson("/api/v2/admin/upgrade-reconciliations/{$normalOrder->id}/confirm-failed", [
            'confirm' => true, 'reason' => '错误订单也必须拒绝',
        ])->assertStatus(422);
        $this->assertNull(collect($this->getJson('/api/v2/admin/upgrade-reconciliations')->assertOk()->json('data.list'))
            ->firstWhere('order_id', (int) $order->id));

        // 失败确认后重试发起新一次升级（模拟再次提交失败留检查点）：旧 failed 标记不能让列表误显已核实。
        try {
            $upgrade->processPaidUpgradeOrder($order->fresh());
            $this->fail('重试失败也必须再次留检查点');
        } catch (BusinessException) {
            $this->addToAssertionCount(1);
        }
        $retryItem = collect($this->getJson('/api/v2/admin/upgrade-reconciliations')->assertOk()->json('data.list'))
            ->firstWhere('order_id', (int) $order->id);
        $this->assertIsArray($retryItem);
        $this->assertFalse($retryItem['reconciled']);
        $this->assertSame('pending', $retryItem['reconciliation_status']);
        $this->assertTrue($retryItem['pending_service']);
        $this->assertSame(2, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());
    }

    public function test_purchase_lines_aggregate_managed_products_by_line_and_keep_ordinary_groups_unchanged(): void
    {
        Http::fake(fn (Request $r) => $this->route($r, secondInStock: true));
        $supplier = $this->supplier();
        $first = FirstProductGroup::query()->firstOrCreate(['code' => 'vps'], [
            'name' => '云服务器', 'slug' => 'kk-cloud', 'product_type' => 'cloud_server', 'is_visible' => 1,
        ]);
        $ids = array_map(fn (array $item): int => (int) $item['id'],
            (new KuaikuaiEcsPlugin)->getProductCatalog($supplier)['products']);
        $result = app(ProductSyncService::class)->bulkConnectSupplierProducts($supplier, [
            'first_product_group_code' => 'vps', 'first_product_group_id' => (int) $first->id,
            'second_product_group_id' => 0, 'third_product_group_id' => 0,
            'product_ids' => $ids, 'default_status' => 1, 'auto_create_groups' => true,
        ]);
        $this->assertSame(2, $result['created_count'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $managedProducts = Product::query()->whereIn('id', array_column($result['imported_products'], 'product_id'))
            ->orderBy('id')->get();
        foreach ($managedProducts as $managedProduct) {
            app(ProductAdminService::class)->toggleProductStatus($managedProduct);
        }
        $managedProducts->each->refresh();
        $this->assertCount(2, $managedProducts);

        // 同目录下增加一个普通未绑定上游的商品分组，验证混合来源不被误判为托管线路。
        $second = SecondProductGroup::query()->create(['first_product_group_id' => $first->id, 'name' => '普通分组', 'slug' => 'ordinary-group', 'is_visible' => 1]);
        $third = ThirdProductGroup::query()->create(['second_product_group_id' => $second->id, 'name' => '普通机型', 'slug' => 'ordinary-model', 'is_visible' => 1]);
        Product::query()->create([
            'custom_display_name' => '普通云服务器', 'product_type' => 'cloud_server', 'product_group_id' => $third->id,
            'pricing' => ['monthly' => '66.00'], 'setup_fee' => '0.00', 'config_options' => [], 'purchase_requires' => [],
            'stock' => -1, 'status' => 1, 'auto_setup' => 0,
        ]);

        $response = $this->getJson('/api/v2/site/product-groups?first_product_group_code=vps&page=1&page_size=50')->assertOk();
        $groups = collect($response->json('data.list') ?? $response->json('data') ?? [])
            ->keyBy(fn (array $group): int => (int) ($group['id'] ?? 0));
        $managedLines = [];
        foreach ($groups as $group) {
            if (! empty($group['purchase_lines'])) {
                $managedLines[] = $group;
            }
        }
        $this->assertCount(2, $managedLines);
        foreach ($managedLines as $group) {
            $this->assertCount(1, $group['purchase_lines']);
            $line = $group['purchase_lines'][0];
            $this->assertSame(1, $line['product_count']);
            $this->assertNotSame('', $line['model']);
            $this->assertArrayNotHasKey('upstream_product_id', $line);
            $this->assertArrayNotHasKey('max_monthly_cost', $line);
            $this->assertStringNotContainsString('max_monthly_cost', json_encode($line));
            $this->assertStringNotContainsString('fixture-identity', json_encode($line));
        }
        $ordinaryGroup = $groups->get((int) $second->id);
        $this->assertNotNull($ordinaryGroup);
        $this->assertArrayNotHasKey('purchase_lines', $ordinaryGroup);

        // 选定线路三级目录后只看该线路自己的商品与价格/库存，不与另一线路混淆。
        $lineIds = collect($managedLines)->map(fn (array $group): int => (int) ($group['purchase_lines'][0]['id'] ?? 0))->values()->all();
        foreach ($lineIds as $lineId) {
            $items = $this->getJson("/api/v2/site/product-groups/{$lineId}/products?level=3&page=1&page_size=50")
                ->assertOk()->json('data.list') ?? [];
            $this->assertCount(1, $items);
            $product = $managedProducts->first(fn (Product $item): bool => (int) $item->product_group_id === $lineId);
            $this->assertNotNull($product);
            $this->assertSame((int) $product->id, (int) ($items[0]['id'] ?? 0));
            $this->assertSame((string) $product->pricing['monthly'], (string) ($items[0]['price'] ?? $items[0]['monthly_price'] ?? $items[0]['pricing']['monthly'] ?? ''));
        }
        $this->assertNotSame((int) $managedProducts[0]->id, (int) $managedProducts[1]->id);

        // 二级分组一旦有直属普通商品，即使底下仍有托管线路商品也不得输出线路聚合。
        $directGroupId = (int) $managedLines[0]['id'];
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('products')->insert([
                'custom_display_name' => '直属普通商品', 'product_type' => 'cloud_server', 'product_group_id' => $directGroupId,
                'pricing' => json_encode(['monthly' => '55.00'], JSON_THROW_ON_ERROR), 'setup_fee' => '0.00',
                'config_options' => '[]', 'purchase_requires' => '[]', 'stock' => -1, 'status' => 1, 'auto_setup' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        $afterDirect = collect($this->getJson('/api/v2/site/product-groups?first_product_group_code=vps&page=1&page_size=50')
            ->assertOk()->json('data.list'))->firstWhere('id', $directGroupId);
        $this->assertIsArray($afterDirect);
        $this->assertSame(1, (int) ($afterDirect['direct_product_count'] ?? 0));
        $this->assertArrayNotHasKey('purchase_lines', $afterDirect);
    }

    public function test_reconcile_success_finalizes_half_success_service_switch_and_idempotent_and_failed_rejects_half_state(): void
    {
        // 模拟插件已切目标商品/清 pending/同步绑定，但外层订单提交前崩溃：订单仍 PROCESSING，submitted_at 仍在。
        [$service, $target, $upgrade, $invoice] = $this->upgradeFixture(true);
        try {
            $upgrade->processPaidUpgradeOrder($invoice->order->fresh());
            $this->fail('必须失败留检查点');
        } catch (BusinessException) {
            $this->addToAssertionCount(1);
        }
        $order = $invoice->order->fresh();
        $service->refresh()->load('product.supplier');
        $supplier = Supplier::query()->findOrFail($this->supplierId($service));
        $runtimeSupplier = app(PluginBindingResolver::class)->supplierWithRuntimeCredentials($supplier, providerKey: 'kuaikuai_ecs');
        $capability = app(ProviderResolver::class)->resolveForService($service)->require(ProvidesDirectUpgradeReconciliation::class);
        $capability->reconcileDirectUpgradeSuccess($service, $runtimeSupplier, self::INSTANCE, $order, [
            'target_product_id' => (int) $target->id, 'confirmed_amount' => (string) $order->amount,
            'reason' => '模拟插件已切换服务', 'upstream_result' => 'post-upstream-crash',
        ]);
        $halfService = $service->fresh();
        $this->assertSame((int) $target->id, (int) $halfService->product_id);
        $this->assertArrayNotHasKey('direct_upgrade_pending', $halfService->provision_data ?? []);
        $this->assertSame('156.00', (string) $halfService->amount);
        $this->assertSame(4, $halfService->provision_data['requested_config']['cpu'] ?? null);
        $this->assertSame(OrderStatus::PROCESSING, (int) $order->fresh()->status);
        $this->assertNotEmpty($order->fresh()->config_snapshot['direct_upgrade_submitted_at'] ?? null);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());

        $admin = $this->createAdmin([AdminPermissions::SERVICE_MANAGE]);
        Sanctum::actingAs($admin);
        $payload = ['confirm' => true, 'reason' => '核实半成功后收尾', 'target_product_id' => (int) $target->id,
            'confirmed_amount' => (string) $order->amount, 'upstream_result' => 'post-upstream-crash'];
        $url = "/api/v2/admin/upgrade-reconciliations/{$order->id}/confirm-success";
        $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.result.status', 'succeeded')
            ->assertJsonPath('data.result.idempotent', false)
            ->assertJsonPath('data.result.order_status', OrderStatus::COMPLETED)
            ->assertJsonPath('data.result.service_product_id', (int) $target->id);
        $order->refresh();
        $this->assertSame(OrderStatus::COMPLETED, (int) $order->status);
        $this->assertArrayNotHasKey('direct_upgrade_submitted_at', $order->config_snapshot ?? []);
        $this->assertSame('succeeded', $order->config_snapshot['direct_upgrade_reconciliation']['status'] ?? null);
        $this->assertSame('succeeded', $invoice->fresh()->config_snapshot['direct_upgrade_reconciliation']['status'] ?? null);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());
        $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.result.idempotent', true)
            ->assertJsonPath('data.result.order_status', OrderStatus::COMPLETED);
        $this->assertSame(1, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());

        // 同样模拟半成功状态，confirm-failed 必须拒绝且不能误标失败或清 submitted_at。
        [$service2, $target2, $upgrade2, $invoice2] = $this->upgradeFixture(true);
        try {
            $upgrade2->processPaidUpgradeOrder($invoice2->order->fresh());
            $this->fail('必须失败留检查点');
        } catch (BusinessException) {
            $this->addToAssertionCount(1);
        }
        $order2 = $invoice2->order->fresh();
        $service2->refresh()->load('product.supplier');
        $supplier2 = Supplier::query()->findOrFail($this->supplierId($service2));
        $runtime2 = app(PluginBindingResolver::class)->supplierWithRuntimeCredentials($supplier2, providerKey: 'kuaikuai_ecs');
        app(ProviderResolver::class)->resolveForService($service2)
            ->require(ProvidesDirectUpgradeReconciliation::class)
            ->reconcileDirectUpgradeSuccess($service2, $runtime2, self::INSTANCE, $order2, [
                'target_product_id' => (int) $target2->id, 'confirmed_amount' => (string) $order2->amount,
                'reason' => '模拟半成功', 'upstream_result' => 'post-upstream-crash',
            ]);
        Sanctum::actingAs($admin);
        $failUrl = "/api/v2/admin/upgrade-reconciliations/{$order2->id}/confirm-failed";
        $beforeCount = collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count();
        $this->postJson($failUrl, ['confirm' => true, 'reason' => '误标失败', 'upstream_result' => 'x'])->assertStatus(422);
        $this->assertSame($beforeCount, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'upgrade')->count());
        $this->assertSame((int) $target2->id, (int) $service2->fresh()->product_id);
        $this->assertArrayNotHasKey('direct_upgrade_pending', $service2->fresh()->provision_data ?? []);
        $this->assertNotSame('failed', $service2->fresh()->provision_data['direct_upgrade_reconciliation']['status'] ?? null);
        $order2->refresh();
        $this->assertNotSame(OrderStatus::COMPLETED, (int) $order2->status);
        $this->assertNotEmpty($order2->config_snapshot['direct_upgrade_submitted_at'] ?? null);
        $this->assertNotSame('failed', $order2->config_snapshot['direct_upgrade_reconciliation']['status'] ?? null);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice2->fresh()->status);
        $this->assertNotSame('failed', $invoice2->fresh()->config_snapshot['direct_upgrade_reconciliation']['status'] ?? null);
    }

    public function test_failed_upgrade_refund_allowed_while_pending_success_and_hold_blocked(): void
    {
        [$service, $target, $upgrade, $invoice] = $this->upgradeFixture(true);
        try {
            $upgrade->processPaidUpgradeOrder($invoice->order->fresh());
            $this->fail('必须失败留检查点');
        } catch (BusinessException) {
            $this->addToAssertionCount(1);
        }
        $admin = $this->createAdmin([AdminPermissions::SERVICE_MANAGE]);
        Sanctum::actingAs($admin);
        $order = $invoice->order->fresh();
        $this->createInvoicePayment($invoice);
        $guard = app(InvoiceRefundResourceGuard::class);
        $this->assertNotNull($guard->blockedReason($invoice->fresh()));
        try {
            app(PaymentService::class)->refundInvoiceToBalance($service->user->fresh(), $invoice->fresh(), [
                'amount' => (string) $invoice->amount, 'remark' => '未确认升级不可退',
            ], ['actor_type' => 'admin', 'actor_user_id' => (int) $admin->id, 'actor_name' => '管理员', 'trace_id' => 'refund-pending']);
            $this->fail('未确认升级单不可退');
        } catch (BusinessException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(0, Refund::query()->where('invoice_id', (int) $invoice->id)->count());

        $url = "/api/v2/admin/upgrade-reconciliations/{$order->id}";
        $this->postJson($url.'/confirm-failed', ['confirm' => true, 'reason' => '确认上游未执行升级',
            'upstream_result' => 'ticket=not-run'])->assertOk()
            ->assertJsonPath('data.result.refundable_invoice', true);
        $this->assertNull($guard->blockedReason($invoice->fresh()));
        $refund = app(PaymentService::class)->refundInvoiceToBalance($service->user->fresh(), $invoice->fresh(), [
            'amount' => (string) $invoice->amount, 'remark' => '核实升级未执行退款',
        ], ['actor_type' => 'admin', 'actor_user_id' => (int) $admin->id, 'actor_name' => '管理员', 'trace_id' => 'refund-failed-upgrade']);
        $this->assertIsArray($refund);
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(1, Refund::query()->where('invoice_id', (int) $invoice->id)->count());

        // 另一笔升级：hold 存在时 confirm-success 拒绝；成功后仍被退款守卫拦截。
        [$service2, $target2, $upgrade2, $invoice2] = $this->upgradeFixture(true);
        try {
            $upgrade2->processPaidUpgradeOrder($invoice2->order->fresh());
            $this->fail('必须失败留检查点');
        } catch (BusinessException) {
            $this->addToAssertionCount(1);
        }
        $order2 = $invoice2->order->fresh();
        $this->createInvoicePayment($invoice2);
        $oldProduct2 = (int) $service2->fresh()->product_id;
        $this->assertNotSame((int) $target2->id, $oldProduct2);
        $hold = ServiceRefundHold::query()->create([
            'service_id' => (int) $service2->id, 'user_id' => (int) $service2->user_id,
            'order_id' => (int) $order2->id, 'invoice_id' => (int) $invoice2->id,
            'reason' => 'refund_pending', 'created_by' => 'test', 'active_flag' => 1, 'released_at' => null,
        ]);
        Sanctum::actingAs($admin);
        $payload = ['confirm' => true, 'reason' => '核实成功但被 hold 拒绝', 'target_product_id' => (int) $target2->id,
            'confirmed_amount' => (string) $order2->amount, 'upstream_result' => 'ok'];
        $this->postJson("/api/v2/admin/upgrade-reconciliations/{$order2->id}/confirm-success", $payload)->assertStatus(422);
        $this->assertSame($oldProduct2, (int) $service2->fresh()->product_id);
        $this->assertNotEmpty($service2->fresh()->provision_data['direct_upgrade_pending'] ?? null);
        $this->assertNotSame(OrderStatus::COMPLETED, (int) $order2->fresh()->status);
        $hold->forceFill(['active_flag' => null, 'released_at' => now(), 'release_reason' => 'test'])->save();
        $this->postJson("/api/v2/admin/upgrade-reconciliations/{$order2->id}/confirm-success", $payload)->assertOk()
            ->assertJsonPath('data.result.status', 'succeeded');
        $this->assertSame((int) $target2->id, (int) $service2->fresh()->product_id);
        $this->assertNotNull($guard->blockedReason($invoice2->fresh()));
        try {
            app(PaymentService::class)->refundInvoiceToBalance($service2->user->fresh(), $invoice2->fresh(), [
                'amount' => (string) $invoice2->amount, 'remark' => '成功升级不可退',
            ], ['actor_type' => 'admin', 'actor_user_id' => (int) $admin->id, 'actor_name' => '管理员', 'trace_id' => 'refund-success-upgrade']);
            $this->fail('成功升级单不可退');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('请先在服务控制台处理资源', $exception->getMessage());
        }
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice2->fresh()->status);
        $this->assertSame(0, Refund::query()->where('invoice_id', (int) $invoice2->id)->count());
    }

    public function test_product_toggle_restore_preserves_binding_status_for_multi_binding_and_non_managed_products(): void
    {
        Http::fake(fn (Request $r) => $this->route($r));
        $supplier = $this->supplier();
        $first = FirstProductGroup::query()->firstOrCreate(['code' => 'vps'], [
            'name' => '云服务器', 'slug' => 'kk-cloud', 'product_type' => 'cloud_server', 'is_visible' => 1,
        ]);
        $ids = array_map(fn (array $item): int => (int) $item['id'],
            (new KuaikuaiEcsPlugin)->getProductCatalog($supplier)['products']);
        $result = app(ProductSyncService::class)->bulkConnectSupplierProducts($supplier, [
            'first_product_group_code' => 'vps', 'first_product_group_id' => (int) $first->id,
            'second_product_group_id' => 0, 'third_product_group_id' => 0,
            'product_ids' => $ids, 'default_status' => 1, 'auto_create_groups' => true,
        ]);
        $managed = Product::query()->findOrFail((int) $result['imported_products'][0]['product_id']);
        $this->assertSame(0, (int) $managed->status);
        $adminService = app(ProductAdminService::class);
        $adminService->toggleProductStatus($managed);
        $firstBinding = DB::table('product_upstream_bindings')->where('product_id', (int) $managed->id)
            ->orderByDesc('id')->first();
        $this->assertSame(1, (int) $firstBinding->status);
        $primaryId = (int) app(PluginBindingResolver::class)->productPurchaseBinding($managed->fresh())['id'];
        $this->assertSame((int) $firstBinding->id, $primaryId);

        $secondBinding = (array) $firstBinding;
        unset($secondBinding['id']);
        $secondBinding['upstream_product_id'] = 'fixture-second-binding';
        $secondBinding['status'] = 0;
        $secondBinding['created_at'] = now();
        $secondBinding['updated_at'] = now();
        DB::table('product_upstream_bindings')->insert($secondBinding);
        $secondBindingId = (int) DB::table('product_upstream_bindings')->where('product_id', (int) $managed->id)
            ->orderByDesc('id')->value('id');
        $original = DB::table('product_upstream_bindings')->where('product_id', (int) $managed->id)
            ->pluck('status', 'id')->map(fn ($status): int => (int) $status)->all();

        $adminService->toggleProductStatus($managed->fresh());
        $this->assertSame($original, DB::table('product_upstream_bindings')->where('product_id', (int) $managed->id)
            ->pluck('status', 'id')->map(fn ($status): int => (int) $status)->all());
        $this->assertSame($primaryId, (int) app(PluginBindingResolver::class)->productPurchaseBinding($managed->fresh())['id']);
        $adminService->toggleProductStatus($managed->fresh());
        $this->assertSame(1, (int) $managed->fresh()->status);
        $this->assertSame($original, DB::table('product_upstream_bindings')->where('product_id', (int) $managed->id)
            ->pluck('status', 'id')->map(fn ($status): int => (int) $status)->all());
        $this->assertSame($primaryId, (int) app(PluginBindingResolver::class)->productPurchaseBinding($managed->fresh())['id']);

        // 双托管绑定均停用后启用：只启用当前主绑定（原解析仍是同一主绑定），其他原状态不变。
        DB::table('product_upstream_bindings')->where('product_id', (int) $managed->id)->update(['status' => 0]);
        $managed->fresh()->forceFill(['status' => 0])->save();
        $primaryBeforeEnable = (int) app(PluginBindingResolver::class)->productPurchaseBinding($managed->fresh())['id'];
        $this->assertSame($secondBindingId, $primaryBeforeEnable);
        $adminService->toggleProductStatus($managed->fresh());
        $this->assertSame(1, (int) $managed->fresh()->status);
        $this->assertSame($secondBindingId, (int) app(PluginBindingResolver::class)->productPurchaseBinding($managed->fresh())['id']);
        $this->assertSame(1, (int) DB::table('product_upstream_bindings')->where('id', $secondBindingId)->value('status'));
        $this->assertSame(0, (int) DB::table('product_upstream_bindings')->where('id', (int) $firstBinding->id)->value('status'));

        // 删除后恢复托管商品，不切换绑定、不改写其他绑定状态。
        $managed->fresh()->delete();
        $restored = $adminService->restoreProduct($managed);
        $this->assertSame(1, (int) $restored->status);
        $this->assertSame($primaryBeforeEnable, (int) app(PluginBindingResolver::class)->productPurchaseBinding($restored)['id']);

        // 普通商品（V10/local 绑定）开关与恢复都不应改任何绑定状态。
        $ordinary = $managed->replicate();
        $ordinary->forceFill(['custom_display_name' => '普通供应商商品', 'status' => 1])->save();
        foreach ([
            ['provider_key' => 'zjmf_v10', 'upstream_product_id' => 'ordinary-v10', 'status' => 1],
            ['provider_key' => 'zjmf_local', 'upstream_product_id' => 'ordinary-local', 'status' => 0],
        ] as $bindingRow) {
            $row = (array) $firstBinding;
            unset($row['id']);
            $row['product_id'] = (int) $ordinary->id;
            $row['provider_key'] = $bindingRow['provider_key'];
            $row['upstream_product_id'] = $bindingRow['upstream_product_id'];
            $row['status'] = $bindingRow['status'];
            $row['created_at'] = now();
            $row['updated_at'] = now();
            DB::table('product_upstream_bindings')->insert($row);
        }
        $ordinaryBefore = DB::table('product_upstream_bindings')->where('product_id', (int) $ordinary->id)
            ->pluck('status', 'id')->map(fn ($status): int => (int) $status)->all();
        $ordinaryPrimaryBefore = (int) app(PluginBindingResolver::class)->productPurchaseBinding($ordinary)['id'];
        $adminService->toggleProductStatus($ordinary->fresh());
        $this->assertSame($ordinaryBefore, DB::table('product_upstream_bindings')->where('product_id', (int) $ordinary->id)
            ->pluck('status', 'id')->map(fn ($status): int => (int) $status)->all());
        $adminService->toggleProductStatus($ordinary->fresh());
        $this->assertSame($ordinaryBefore, DB::table('product_upstream_bindings')->where('product_id', (int) $ordinary->id)
            ->pluck('status', 'id')->map(fn ($status): int => (int) $status)->all());
        $this->assertSame($ordinaryPrimaryBefore, (int) app(PluginBindingResolver::class)->productPurchaseBinding($ordinary->fresh())['id']);
        $ordinary->fresh()->delete();
        $restoredOrdinary = $adminService->restoreProduct($ordinary);
        $this->assertSame($ordinaryBefore, DB::table('product_upstream_bindings')->where('product_id', (int) $ordinary->id)
            ->pluck('status', 'id')->map(fn ($status): int => (int) $status)->all());
        $this->assertSame($ordinaryPrimaryBefore, (int) app(PluginBindingResolver::class)->productPurchaseBinding($restoredOrdinary)['id']);
    }

    private function createInvoicePayment(Invoice $invoice): Payment
    {
        return Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $invoice->user_id,
            'order_id' => (int) ($invoice->order_id ?? 0),
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'trade_no' => 'TRADE-'.strtoupper(bin2hex(random_bytes(4))),
            'amount' => (string) $invoice->amount,
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => now()->subMinute(),
        ]);
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'kk-reconcile-'.$suffix,
            'label' => 'Kuaikuai Reconcile',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'kk-reconcile-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Kuaikuai Reconcile',
            'email' => 'kk-reconcile-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function upgradeFixture(bool $fail = false, ?\Closure $beforeFail = null): array
    {
        Http::fake(function (Request $request) use ($fail, $beforeFail) {
            $endpoint = $this->endpoint($request);
            if ($endpoint === 'instance/info') {
                return $this->ok(['instance_id' => self::INSTANCE, 'cpu_num' => 2, 'memory' => 4096, 'status' => 4,
                    'ip' => '203.0.113.20', 'end_time' => '2027-01-06']);
            }
            if (in_array($endpoint, ['query_price/upgrade', 'upgrade'], true)) {
                $this->assertSame(self::INSTANCE, $request['instance_id']);
                $this->assertSame(4, $request['cpu_num']);
                $this->assertSame(8, $request['memory']);

                return $endpoint === 'query_price/upgrade' ? $this->ok(['pay_price' => '26.80'])
                    : ($fail ? (static function () use ($beforeFail) {
                        if ($beforeFail !== null) {
                            $beforeFail();
                        }

                        return Http::response([], 504);
                    })() : $this->ok([]));
            }

            return $this->route($request);
        });
        [$supplier, $product, $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order);
        $target = $product->replicate();
        $target->forceFill(['stock' => 1, 'pricing' => ['monthly' => '156.00']])->save();
        $spec = array_replace(self::SPEC, ['cpu_num' => 4, 'memory' => 8]);
        $planId = (new KuaikuaiEcsCatalog(new KuaikuaiEcsClient))->planId($spec);
        app(UpstreamBindingWriter::class)->syncProductBinding($target, $supplier, $planId,
            productConfig: ['purchase_spec' => $spec, 'max_monthly_cost' => '120.00']);
        $upgrade = app(ServiceUpgradeService::class);
        $options = $upgrade->previewForUser($service->user, $service->id)['options'];
        $this->assertSame([$target->id], array_column($options, 'product_id'));
        $invoice = $upgrade->createInvoiceForUser($service->user, $service->id, ['product_id' => $target->id, 'billing_cycle' => 'monthly']);
        $invoice->forceFill(['status' => InvoiceStatus::PAID, 'paid_at' => now(), 'paid_amount' => $invoice->amount])->save();
        $invoice->order->forceFill(['status' => OrderStatus::PAID, 'paid_at' => now(), 'paid_amount' => $invoice->amount])->save();

        return [$service, $target, $upgrade, $invoice];
    }

    public function test_security_groups_are_bound_to_the_instance_and_rules_are_checked(): void
    {
        Http::fake(function (Request $r) {
            $data = match ($this->endpoint($r)) {
                'instance/info' => ['instance_id' => self::INSTANCE, 'status' => 5, 'security_group_id' => 7,
                    'ip' => '203.0.113.20', 'end_time' => '2027-01-06'],
                'security_group/add' => ['group_id' => 18],
                'security_group/detail' => ['group_id' => 18, 'group_name' => '专用组', 'is_default' => 2, 'line_id' => 71,
                    'ingress' => [['rule_id' => 9, 'protocol' => '1', 'start_port' => 443, 'end_port' => 443, 'cidr_list' => '192.0.2.0/24']]],
                'security_group/add_instance' => ['group_id' => 18, 'instance_id' => self::INSTANCE],
                'security_group/add_rule', 'security_group/delete_rule', 'security_group/delete' => [],
                default => null,
            };

            return $data === null ? $this->route($r) : $this->ok($data);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order);
        Sanctum::actingAs($service->user);
        $url = "/api/v2/client/services/{$service->id}/security-groups";
        $this->getJson($url)->assertOk()->assertJsonPath('data.groups.0.can_view', false);
        $this->postJson($url, ['name' => '专用组'])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.groups.1.id', 18);
        $this->getJson("$url/18/rules")->assertOk()->assertJsonPath('data.list.0.port', '443');
        $this->postJson("$url/18/rules", ['direction' => 'out', 'protocol' => 'TCP', 'port' => '80-90', 'ip' => '192.0.2.0/24'])->assertOk();
        $this->postJson("$url/18/apply")->assertOk();
        $this->deleteJson("$url/18/rules/9")->assertOk();
        $this->deleteJson("$url/18/rules/42")->assertStatus(404);
        $this->postJson("$url/7/apply")->assertStatus(422);
        $this->deleteJson("$url/7")->assertStatus(422);
        $this->deleteJson("$url/18")->assertOk();
        $this->getJson($url)->assertJsonCount(1, 'data.groups');
        Http::assertSent(fn (Request $r) => $this->endpoint($r) === 'security_group/add_rule'
            && $r['rule_type'] === 2 && $r['start_port'] === 80 && $r['end_port'] === 90);
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'security_group/list' || ($r['rule_id'] ?? null) === 42 || ($r['group_id'] ?? null) === 7);
    }

    public function test_snapshot_actions_and_policies_validate_disk_instance_and_owner(): void
    {
        $foreign = false;
        $attached = false;
        $policyDown = false;
        Http::fake(function (Request $r) use (&$foreign, &$attached, &$policyDown) {
            if ($policyDown && $this->endpoint($r) === 'snapshot_tactics/list') {
                return Http::response([], 503);
            }
            $snapshot = ['id' => 13, 'disk_identity' => 'root-fixture', 'snapshot_identity' => 'sp-test', 'status' => 1, 'snapshot_name' => '测试快照'];
            $data = match ($this->endpoint($r)) {
                'instance/info' => ['instance_id' => self::INSTANCE, 'status' => 5, 'ip' => '203.0.113.20', 'end_time' => '2027-01-06',
                    'disks' => [['disk_identity' => 'root-fixture', 'disk_property' => 1, 'disk_size' => 40],
                        ['disk_identity' => 'data-fixture', 'disk_property' => 2, 'disk_size' => 60]]],
                'snapshot/list' => ['list' => [$snapshot, ['id' => 14, 'disk_identity' => 'other'] + $snapshot], 'total' => 2],
                'snapshot/detail' => $snapshot + ['instance_id' => $foreign ? self::SECOND_INSTANCE : self::INSTANCE],
                'snapshot/add' => ['snapshot_identity' => 'sp-test'],
                'snapshot/revert', 'snapshot/delete', 'snapshot_tactics/update', 'snapshot_tactics/delete' => [],
                'snapshot_tactics/add' => ['tactics_identity' => 'asp-test'],
                'snapshot_tactics/list' => ['list' => [['tactics_identity' => 'asp-test', 'tactics_name' => '每日',
                    'disk_count' => $attached ? 1 : 0, 'disk_details' => $attached ? [['instance_id' => self::INSTANCE, 'disk_identity' => 'root-fixture']] : [],
                    'exec_week' => '1,2', 'exec_hour' => '0,5', 'keep_days' => 7, 'is_auto_cover' => 2]]],
                'snapshot_tactics/associated_disk' => [],
                default => null,
            };

            return $data === null ? $this->route($r) : $this->ok($data);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order);
        $base = "/api/v2/client/services/{$service->id}";
        $url = "$base/snapshots";
        $policies = "$base/snapshot-policies/actions";
        Sanctum::actingAs(User::factory()->create());
        $this->getJson($url)->assertStatus(404);
        Sanctum::actingAs($service->user);
        $this->getJson("$base/console/capabilities")->assertOk()->assertJsonPath('data.snapshot_supported', true)
            ->assertJsonPath('data.monitor_supported', true);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.snapshots')->assertJsonPath('data.disks.0.key', 'root-fixture');
        $create = ['name' => '测试快照', 'type' => 'snap', 'keep_days' => 7];
        $this->postJson($url, $create + ['disk_key' => 'other'])->assertStatus(422);
        $this->postJson($url, $create + ['disk_key' => 'root-fixture'])->assertOk();
        $this->postJson("$url/13/restore")->assertOk();
        $foreign = true;
        $this->deleteJson("$url/13")->assertStatus(422);
        $this->deleteJson("$url/14")->assertStatus(422);
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'snapshot/delete');
        $foreign = false;
        $this->deleteJson("$url/13")->assertOk();
        $schedule = ['name' => '每日', 'weekdays' => [1, 2], 'hours' => [0, 5], 'keep_days' => 7, 'overwrite' => false];
        $this->postJson($policies, ['action' => 'create', 'hours' => [24]] + $schedule)->assertStatus(422);
        $this->postJson($policies, ['action' => 'create'] + $schedule)->assertOk();
        $this->getJson($url)->assertJsonPath('data.policies.0.hours', [0, 5]);
        $policyDown = true;
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.snapshots')->assertJsonMissingPath('data.policies')
            ->assertJsonPath('data.disks.1.name', '数据盘 1 · 60 GB');
        $policyDown = false;
        $key = ['policy_id' => 'asp-test'];
        $this->postJson($policies, ['action' => 'update'] + $key + $schedule)->assertOk();
        $this->postJson($policies, ['action' => 'delete', 'policy_id' => 'asp-other'])->assertStatus(422);
        $this->postJson($policies, ['action' => 'attach', 'disk_key' => 'root-fixture'] + $key)->assertOk();
        $attached = true;
        $this->postJson($policies, ['action' => 'attach', 'disk_key' => 'root-fixture'] + $key)->assertOk();
        $this->postJson($policies, ['action' => 'delete'] + $key)->assertStatus(422);
        $this->postJson($policies, ['action' => 'detach', 'disk_key' => 'root-fixture'] + $key)->assertOk();
        $attached = false;
        $this->postJson($policies, ['action' => 'detach', 'disk_key' => 'root-fixture'] + $key)->assertOk();
        $this->postJson($policies, ['action' => 'delete'] + $key)->assertOk();
        $this->assertSame(2, collect(Http::recorded())
            ->filter(fn (array $pair): bool => $this->endpoint($pair[0]) === 'snapshot_tactics/associated_disk')
            ->count());
        Http::assertSent(fn (Request $r) => $this->endpoint($r) === 'snapshot_tactics/add'
            && $r['exec_hours'] === '[0,5]' && $r['exec_week'] === '[1,2]' && $r['is_auto_cover'] === 2);
        Http::assertNotSent(fn (Request $r) => ($r['disk_identity'] ?? '') === 'other' || ($r['tactics_identity'] ?? '') === 'asp-other');
    }

    public function test_snapshot_policy_panel_is_instance_scoped_and_does_not_scan_snapshot_history(): void
    {
        Http::fake(function (Request $r) {
            $data = match ($this->endpoint($r)) {
                'instance/info' => ['instance_id' => self::INSTANCE, 'status' => 5, 'ip' => '203.0.113.20', 'end_time' => '2027-01-06',
                    'disks' => [['disk_identity' => 'root-fixture', 'disk_property' => 1, 'disk_size' => 40]]],
                'snapshot_tactics/list' => ['list' => [['tactics_identity' => 'asp-test', 'tactics_name' => '每日',
                    'disk_count' => 0, 'disk_details' => [], 'exec_week' => '1,2', 'exec_hour' => '0,5',
                    'keep_days' => 7, 'is_auto_cover' => 2]]],
                'snapshot_tactics/add' => ['tactics_identity' => 'asp-test'],
                default => null,
            };

            return $data === null ? $this->route($r) : $this->ok($data);
        });
        [, , $order] = $this->fixture();
        $service = app(ProvisionService::class)->processPaidOrder($order->fresh());
        $snapshots = app(ServiceSnapshotService::class);
        $snapshots->changeSnapshotPolicyForUser($service->user, (int) $service->id, [
            'action' => 'create', 'name' => '每日', 'weekdays' => [1, 2], 'hours' => [0, 5],
            'keep_days' => 7, 'overwrite' => false,
        ], []);
        $panel = $snapshots->getSnapshotPoliciesForUser($service->user, (int) $service->id);
        $this->assertTrue((bool) ($panel['supported'] ?? false));
        $this->assertSame('root-fixture', $panel['disks'][0]['key'] ?? null);
        $this->assertSame([0, 5], $panel['policies'][0]['hours'] ?? null);
        Http::assertSent(fn (Request $r) => $this->endpoint($r) === 'snapshot_tactics/list');
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r) === 'snapshot/list');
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
        $supplier = Supplier::query()->create(['name' => '快快测试代理', 'code' => 'fixture-kuaikuai-'.bin2hex(random_bytes(3)), 'status' => 1]);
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
