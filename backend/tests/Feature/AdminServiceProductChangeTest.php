<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\ServiceStatus;
use App\Models\AdminUser;
use App\Models\Invoice;
use App\Models\OperationLog;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServiceOverviewService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Provisioning\AdminServiceListService;
use App\Services\Upstream\ProviderKey;
use App\Services\User\UserService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 管理端本地改绑实例商品：只改本地商品/金额/续费价快照与上游商品绑定指针，
 * 不调用上游、不改实例身份字段，并写审计日志。
 */
class AdminServiceProductChangeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        Queue::fake();
        $this->activateIntegrationPluginForTest('upstream', 'zjmf_finance');
    }

    public function test_admin_can_change_product_and_syncs_pricing_upstream_binding_and_audit_log(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);

        // 预热详情与概览缓存，改绑后必须立刻读到新商品。
        $console = app(ClientServiceConsoleService::class);
        $beforeDetail = $console->getBaseDetailForUser($user, $serviceId, true);
        $this->assertSame((int) $fx['current_product']->id, (int) ($beforeDetail['product']['id'] ?? 0));
        $this->assertSame('25.00', (string) ($beforeDetail['amount'] ?? ''));
        $overview = app(ServiceOverviewService::class);
        $beforeOverview = $overview->groupedOverviewForUser($user);
        $this->assertStringContainsString($fx['old_name'], (string) json_encode($beforeOverview, JSON_UNESCAPED_UNICODE));

        $beforeService = Service::query()->findOrFail($serviceId);
        $beforeExpiresAt = $beforeService->expires_at?->format('Y-m-d H:i:s');
        $beforeBinding = DB::table('service_upstream_bindings')->where('service_id', $serviceId)->first();
        $beforeRuntime = DB::table('service_runtime_snapshots')->where('service_id', $serviceId)->first();
        $beforeConnection = DB::table('service_connection_snapshots')->where('service_id', $serviceId)->first();
        $this->assertNotNull($beforeBinding);
        $this->assertNotNull($beforeRuntime);
        $this->assertNotNull($beforeConnection);
        $productBindingCount = DB::table('product_upstream_bindings')->count();
        $supplierBindingCount = DB::table('supplier_plugin_bindings')->count();
        $runtimeCount = DB::table('service_runtime_snapshots')->where('service_id', $serviceId)->count();
        $connectionCount = DB::table('service_connection_snapshots')->where('service_id', $serviceId)->count();

        $response = $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product', [
            'product_id' => (int) $fx['target_product']->id,
            'expected_product_id' => (int) $fx['current_product']->id,
            'reason' => '客户升级配置',
        ], ['X-Request-Id' => 'trace-product-change']);

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('message', '实例商品已更新')
            ->assertJsonPath('data.service.id', $serviceId)
            ->assertJsonPath('data.service.product.id', (int) $fx['target_product']->id)
            ->assertJsonPath('data.service.product.name', $fx['new_name'])
            ->assertJsonPath('data.service.product_display_name', $fx['new_name'])
            ->assertJsonPath('data.service.amount', '50.00')
            ->assertJsonPath('data.service.name', $fx['instance_name'])
            ->assertJsonPath('data.service.billing_cycle', 'monthly')
            ->assertJsonPath('data.service.auto_renew', 1)
            ->assertJsonPath('data.service.upstream.upstream_product_id', '1577')
            ->assertJsonPath('data.service.upstream.host_id', 9840);

        $cycles = collect((array) $response->json('data.service.renewal.cycles'))->keyBy('billing_cycle');
        $this->assertSame('50.00', (string) ($cycles['monthly']['effective_amount'] ?? ''));
        $this->assertSame('150.00', (string) ($cycles['quarterly']['effective_amount'] ?? ''));
        $this->assertSame('300.00', (string) ($cycles['semiannually']['effective_amount'] ?? ''));
        $this->assertSame('600.00', (string) ($cycles['annually']['effective_amount'] ?? ''));

        $service = Service::query()->findOrFail($serviceId);
        $this->assertSame((int) $fx['target_product']->id, (int) $service->product_id);
        $this->assertSame('50.00', number_format((float) $service->amount, 2, '.', ''));
        $locked = (array) $service->locked_pricing;
        foreach (['monthly' => '50.00', 'quarterly' => '150.00', 'semiannually' => '300.00', 'annually' => '600.00'] as $cycle => $amount) {
            $this->assertSame($amount, (string) ($locked[$cycle]['base_amount'] ?? ''));
            $this->assertNull($locked[$cycle]['manual_amount'] ?? null);
            $this->assertTrue((bool) ($locked[$cycle]['enabled'] ?? false));
        }
        $this->assertSame($fx['instance_name'], $service->name);
        $this->assertSame($fx['domain'], $service->domain);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertSame($beforeExpiresAt, $service->expires_at?->format('Y-m-d H:i:s'));
        $this->assertSame('monthly', $service->billing_cycle);
        $this->assertSame(1, (int) $service->auto_renew);
        $this->assertSame((int) $user->id, (int) $service->user_id);

        $provision = (array) $service->provision_data;
        $this->assertSame('upstream', $provision['source_type'] ?? null);
        $this->assertSame(ProviderKey::ZJMF_FINANCE_API, $provision['provider_key'] ?? null);
        $this->assertSame((int) $fx['supplier']->id, $provision['supplier_id'] ?? null);
        $this->assertSame(1577, $provision['upstream_product_id'] ?? null);
        $this->assertSame($fx['new_name'], $provision['upstream_product_name'] ?? null);
        $this->assertSame(9840, $provision['upstream_host_id'] ?? null);
        $this->assertSame([9840], $provision['upstream_host_ids'] ?? null);
        $this->assertSame((int) $fx['target_binding_id'], $provision['product_upstream_binding_id'] ?? null);
        $this->assertSame('on', $provision['upstream_status'] ?? null);
        $this->assertSame('on', $provision['runtime_status'] ?? null);
        $this->assertSame('Ubuntu 22.04', $provision['os'] ?? null);
        $this->assertSame('203.0.113.10', $provision['dedicated_ip'] ?? null);
        $this->assertSame('node.example.test', $provision['connection_cached_hostname'] ?? null);
        $this->assertSame(5001, $provision['upstream_invoice_id'] ?? null);
        $this->assertSame('acct-1', $provision['upstream_account_id'] ?? null);
        $this->assertNotEmpty($provision['last_product_change_at'] ?? null);
        $this->assertSame((int) $fx['current_product']->id, $provision['last_product_change_from_id'] ?? null);
        $this->assertSame((int) $fx['target_product']->id, $provision['last_product_change_to_id'] ?? null);
        $this->assertSame((int) $admin->id, $provision['last_product_change_by'] ?? null);
        $this->assertSame((string) $admin->username, $provision['last_product_change_by_name'] ?? null);
        $this->assertTrue((bool) ($provision['last_product_change_sync_renew_pricing'] ?? false));
        $this->assertSame('客户升级配置', $provision['last_product_change_reason'] ?? null);
        $this->assertSame('trace-product-change', $provision['trace_id'] ?? null);
        $this->assertSame((int) $admin->id, $provision['updated_from_admin_id'] ?? null);
        $this->assertSame((string) $admin->username, $provision['updated_from_admin_name'] ?? null);

        // 上游绑定：原地更新同一行，保留行 id、上游实例 ID 与快照行，不新增绑定/快照。
        $bindings = DB::table('service_upstream_bindings')->where('service_id', $serviceId)->get();
        $this->assertCount(1, $bindings);
        $binding = $bindings->first();
        $this->assertSame((int) $beforeBinding->id, (int) $binding->id);
        $this->assertSame('9840', (string) $binding->upstream_service_id);
        $this->assertSame((int) $fx['target_binding_id'], (int) $binding->product_upstream_binding_id);
        $this->assertSame((int) $fx['supplier_binding_id'], (int) $binding->supplier_plugin_binding_id);
        $this->assertSame(ProviderKey::ZJMF_FINANCE_API, (string) $binding->provider_key);
        $this->assertSame($runtimeCount, DB::table('service_runtime_snapshots')->where('service_id', $serviceId)->count());
        $this->assertSame($connectionCount, DB::table('service_connection_snapshots')->where('service_id', $serviceId)->count());
        $runtime = DB::table('service_runtime_snapshots')->where('service_id', $serviceId)->first();
        $connection = DB::table('service_connection_snapshots')->where('service_id', $serviceId)->first();
        $this->assertSame((int) $beforeRuntime->id, (int) $runtime->id);
        $this->assertSame((int) $beforeBinding->id, (int) $runtime->service_upstream_binding_id);
        $this->assertSame((int) $beforeConnection->id, (int) $connection->id);
        $this->assertSame((int) $beforeBinding->id, (int) $connection->service_upstream_binding_id);
        $this->assertSame($productBindingCount, DB::table('product_upstream_bindings')->count());
        $this->assertSame($supplierBindingCount, DB::table('supplier_plugin_bindings')->count());

        Http::assertNothingSent();
        Queue::assertNothingPushed();

        // 操作日志：动作、操作人、变更前后值、原因与中文摘要。
        $logs = OperationLog::query()
            ->where('action', 'service.console.product.change')
            ->where('module', 'service')
            ->where('subject_id', $serviceId)
            ->get();
        $this->assertCount(1, $logs);
        $log = $logs->first();
        $this->assertSame('admin', (string) $log->user_type);
        $this->assertSame((int) $admin->id, (int) $log->user_id);
        $detail = $log->context;
        $this->assertIsArray($detail);
        $this->assertSame((int) $fx['current_product']->id, $detail['previous_product_id'] ?? null);
        $this->assertSame((int) $fx['target_product']->id, $detail['product_id'] ?? null);
        $this->assertSame($fx['old_name'], $detail['previous_product_name'] ?? null);
        $this->assertSame($fx['new_name'], $detail['product_name'] ?? null);
        $this->assertSame('25.00', $detail['previous_amount'] ?? null);
        $this->assertSame('50.00', $detail['amount'] ?? null);
        $this->assertTrue((bool) ($detail['sync_renew_pricing'] ?? false));
        $this->assertSame(1574, $detail['previous_upstream_product_id'] ?? null);
        $this->assertSame(1577, $detail['upstream_product_id'] ?? null);
        $this->assertSame(9840, $detail['upstream_host_id'] ?? null);
        $this->assertSame('客户升级配置', $detail['product_change_reason'] ?? null);
        $this->assertSame('admin', $detail['actor_type'] ?? null);
        $this->assertSame((string) $admin->username, $detail['actor_name'] ?? null);
        $this->assertSame('trace-product-change', $detail['trace_id'] ?? null);

        $transformed = app(ServiceTransformService::class)->transformServiceOperationLog($log);
        $this->assertSame('修改实例商品', $transformed['action_label']);
        $this->assertStringContainsString($fx['old_name'], (string) $transformed['summary']);
        $this->assertStringContainsString($fx['new_name'], (string) $transformed['summary']);
        $this->assertStringContainsString('续费价已按新商品同步', (string) $transformed['summary']);
        $items = collect((array) $transformed['detail_items'])->pluck('value', 'label');
        $this->assertSame($fx['old_name'], $items['原商品'] ?? null);
        $this->assertSame($fx['new_name'], $items['新商品'] ?? null);
        $this->assertSame('客户升级配置', $items['商品变更原因'] ?? null);

        // 写后读本地详情、列表、概览均为新商品与新价，不触发远端同步。
        $afterDetail = $console->getBaseDetailForUser($user, $serviceId, true);
        $this->assertSame((int) $fx['target_product']->id, (int) ($afterDetail['product']['id'] ?? 0));
        $this->assertSame($fx['new_name'], (string) ($afterDetail['product_display_name'] ?? ''));
        $this->assertSame('50.00', (string) ($afterDetail['amount'] ?? ''));
        $this->assertSame('1577', (string) ($afterDetail['upstream']['upstream_product_id'] ?? ''));
        $this->assertSame(9840, (int) ($afterDetail['upstream']['host_id'] ?? 0));

        $list = app(UserService::class)->services($user, [], 20);
        $item = collect((array) ($list['list'] ?? []))->firstWhere('id', $serviceId);
        $this->assertIsArray($item);
        $this->assertSame($fx['new_name'], (string) ($item['product_display_name'] ?? ''));
        $this->assertSame($fx['new_name'], (string) ($item['product']['name'] ?? ''));
        $this->assertSame('50.00', (string) ($item['amount'] ?? ''));
        $this->assertSame($fx['instance_name'], (string) ($item['name'] ?? ''));

        $afterOverview = $overview->groupedOverviewForUser($user);
        $afterOverviewJson = (string) json_encode($afterOverview, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($fx['new_name'], $afterOverviewJson);
        $this->assertStringNotContainsString($fx['old_name'], $afterOverviewJson);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_product_change_preserves_existing_connection_secret_snapshot_and_connection_fields_without_leaking_secrets(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        $suffix = (string) $fx['suffix'];
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);

        $secretValues = [
            'connection_secret' => 'conn-secret-'.$suffix,
            'password' => 'P@ssword-'.$suffix.'-keep',
            'downstream_token' => 'ds-token-'.$suffix,
            'ticket_callback_token' => 'ticket-token-'.$suffix,
        ];
        $connectionHost = 'edge-'.$suffix.'.example.test';
        $checkedAt = '2026-12-01 10:00:00';
        $connectionJson = [
            'hostname' => $connectionHost,
            'requested_host' => 'srv-'.$suffix,
            'ip_address' => '198.51.100.24',
            'dedicated_ip' => '198.51.100.24',
            'port' => 2222,
            'nat_remote_port' => 2222,
            'os' => 'Debian 12',
            'username' => 'root',
            'internal_ip' => '10.0.0.8',
            'connection_cached_hostname' => $connectionHost,
            'connection_cached_at' => $checkedAt,
            'has_connection_secret' => true,
        ];
        $upstreamConnectionSnapshot = [
            'hostname' => $connectionHost,
            'ip_address' => '198.51.100.24',
            'port' => 2222,
            'os' => 'Debian 12',
            'username' => 'root',
            'connection_cached_hostname' => $connectionHost,
            'connection_cached_at' => $checkedAt,
            'custom_snapshot_marker' => 'keep-'.$suffix,
        ];
        DB::table('service_connection_snapshots')->where('service_id', $serviceId)->update([
            'hostname' => $connectionHost,
            'ip_address' => '198.51.100.24',
            'port' => 2222,
            'connection_json' => json_encode($connectionJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'secret_json' => Crypt::encryptString((string) json_encode($secretValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'has_secret_json' => json_encode(array_fill_keys(array_keys($secretValues), true), JSON_UNESCAPED_UNICODE),
            'checked_at' => $checkedAt,
            'updated_at' => $checkedAt,
        ]);
        DB::table('service_upstream_bindings')->where('service_id', $serviceId)->update([
            'connection_snapshot_json' => json_encode($upstreamConnectionSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        app(PluginBindingResolver::class)->forgetService($serviceId);

        $beforeBinding = DB::table('service_upstream_bindings')->where('service_id', $serviceId)->first();
        $beforeConnection = DB::table('service_connection_snapshots')->where('service_id', $serviceId)->first();
        $this->assertNotNull($beforeBinding);
        $this->assertNotNull($beforeConnection);
        $this->assertSame('9840', (string) $beforeBinding->upstream_service_id);
        $this->assertNotSame('', (string) $beforeConnection->secret_json);

        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.(string) json_encode(
                $event->context,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR
            );
        });

        $response = $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product', [
            'product_id' => (int) $fx['target_product']->id,
            'expected_product_id' => (int) $fx['current_product']->id,
            'reason' => '改绑保留连接密钥',
        ]);
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.service.product.id', (int) $fx['target_product']->id)
            ->assertJsonPath('data.service.upstream.upstream_product_id', '1577')
            ->assertJsonPath('data.service.upstream.host_id', 9840);

        $binding = DB::table('service_upstream_bindings')->where('service_id', $serviceId)->first();
        $this->assertNotNull($binding);
        $this->assertSame((int) $beforeBinding->id, (int) $binding->id);
        $this->assertSame('9840', (string) $binding->upstream_service_id);
        $this->assertSame((int) $fx['target_binding_id'], (int) $binding->product_upstream_binding_id);
        $this->assertSame((int) $fx['supplier_binding_id'], (int) $binding->supplier_plugin_binding_id);
        $this->assertSame(ProviderKey::ZJMF_FINANCE_API, (string) $binding->provider_key);
        $this->assertSame(
            (string) $beforeBinding->connection_snapshot_json,
            (string) $binding->connection_snapshot_json,
            '改绑商品不得重写服务绑定行的连接快照（地址/端口/OS 等应原样保留）'
        );

        $connection = DB::table('service_connection_snapshots')->where('service_id', $serviceId)->first();
        $this->assertNotNull($connection);
        $this->assertSame((int) $beforeConnection->id, (int) $connection->id);
        $this->assertSame((int) $beforeBinding->id, (int) $connection->service_upstream_binding_id);
        $this->assertSame((string) $beforeConnection->secret_json, (string) $connection->secret_json, '连接密钥密文必须原样保留');
        $this->assertSame((string) $beforeConnection->has_secret_json, (string) $connection->has_secret_json);
        $this->assertSame((string) $beforeConnection->connection_json, (string) $connection->connection_json);
        $this->assertSame($connectionHost, (string) $connection->hostname);
        $this->assertSame('198.51.100.24', (string) $connection->ip_address);
        $this->assertSame(2222, (int) $connection->port);
        $this->assertSame($checkedAt, (string) $connection->checked_at);

        $decryptedSecrets = json_decode((string) Crypt::decryptString((string) $connection->secret_json), true);
        $this->assertIsArray($decryptedSecrets);
        foreach ($secretValues as $key => $value) {
            $this->assertSame($value, $decryptedSecrets[$key] ?? null, '连接密钥 '.$key.' 必须保留');
        }
        $hasSecrets = json_decode((string) $connection->has_secret_json, true);
        $this->assertIsArray($hasSecrets);
        foreach (array_keys($secretValues) as $key) {
            $this->assertTrue((bool) ($hasSecrets[$key] ?? false), 'has_secret_json.'.$key.' 必须保持 true');
        }

        // 响应、操作日志与运行日志均不得出现连接密钥明文；services.provision_data 也不得回灌密钥或回调 token。
        $responseText = (string) $response->getContent();
        $operationLogs = OperationLog::query()
            ->where('action', 'service.console.product.change')
            ->where('subject_id', $serviceId)
            ->get();
        $this->assertCount(1, $operationLogs);
        $operationLogText = (string) json_encode(
            $operationLogs->map(static fn (OperationLog $log): array => $log->getAttributes())->all(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $loggedText = implode("\n", $logged);
        $service = Service::query()->findOrFail($serviceId);
        $provisionText = (string) json_encode((array) $service->provision_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($secretValues as $key => $value) {
            $this->assertStringNotContainsString($value, $responseText, '响应不得泄露 '.$key);
            $this->assertStringNotContainsString($value, $operationLogText, '操作日志不得泄露 '.$key);
            $this->assertStringNotContainsString($value, $loggedText, '运行日志不得泄露 '.$key);
            $this->assertStringNotContainsString($value, $provisionText, 'provision_data 不得回灌 '.$key);
        }
        $provision = (array) $service->provision_data;
        $this->assertArrayNotHasKey('downstream_token', $provision);
        $this->assertArrayNotHasKey('ticket_callback_token', $provision);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_same_product_is_idempotent_without_writes_or_logs_even_with_stale_expected_id(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        Sanctum::actingAs($this->createAdmin([AdminPermissions::USER_MANAGE]));
        $url = '/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product';

        $before = Service::query()->findOrFail($serviceId);
        $beforeUpdatedAt = $before->updated_at?->format('Y-m-d H:i:s');
        $beforeProvision = $before->provision_data;
        $productChangeLogCount = fn (): int => OperationLog::query()
            ->where('action', 'service.console.product.change')
            ->where('subject_id', $serviceId)
            ->count();

        $this->putJson($url, [
            'product_id' => (int) $fx['current_product']->id,
            'expected_product_id' => (int) $fx['current_product']->id,
            'reason' => '重复提交不应写日志',
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('message', '实例商品已更新')
            ->assertJsonPath('data.service.product.id', (int) $fx['current_product']->id);

        $after = Service::query()->findOrFail($serviceId);
        $this->assertSame($beforeUpdatedAt, $after->updated_at?->format('Y-m-d H:i:s'));
        $this->assertSame($beforeProvision, $after->provision_data);
        $this->assertSame(0, $productChangeLogCount());

        // 真正改绑一次后，再以同目标 + 旧 expected_product_id 重试：仍幂等成功、不写日志。
        $this->putJson($url, [
            'product_id' => (int) $fx['target_product']->id,
            'expected_product_id' => (int) $fx['current_product']->id,
        ])->assertOk()
            ->assertJsonPath('data.service.product.id', (int) $fx['target_product']->id);
        $afterChange = Service::query()->findOrFail($serviceId);
        $this->assertSame((int) $fx['target_product']->id, (int) $afterChange->product_id);
        $afterChangeUpdatedAt = $afterChange->updated_at?->format('Y-m-d H:i:s');
        $afterChangeProvision = $afterChange->provision_data;
        $logCountAfterChange = OperationLog::query()->where('action', 'service.console.product.change')->count();
        $this->assertSame(1, $logCountAfterChange);

        $this->putJson($url, [
            'product_id' => (int) $fx['target_product']->id,
            'expected_product_id' => (int) $fx['current_product']->id,
            'reason' => '刷新前的旧页面重试',
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.service.product.id', (int) $fx['target_product']->id);

        $afterRetry = Service::query()->findOrFail($serviceId);
        $this->assertSame($afterChangeUpdatedAt, $afterRetry->updated_at?->format('Y-m-d H:i:s'));
        $this->assertSame($afterChangeProvision, $afterRetry->provision_data);
        $this->assertSame($logCountAfterChange, OperationLog::query()->where('action', 'service.console.product.change')->count());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_can_keep_old_amount_and_locked_pricing_while_changing_product(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);
        $before = Service::query()->findOrFail($serviceId);
        $beforeLockedPricing = $before->locked_pricing;

        $response = $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product', [
            'product_id' => (int) $fx['target_product']->id,
            'sync_renew_pricing' => false,
        ]);

        $response->assertOk()
            ->assertJsonPath('message', '实例商品已更新')
            ->assertJsonPath('data.service.product.id', (int) $fx['target_product']->id)
            ->assertJsonPath('data.service.amount', '25.00');
        $cycles = collect((array) $response->json('data.service.renewal.cycles'))->keyBy('billing_cycle');
        $this->assertSame('25.00', (string) ($cycles['monthly']['effective_amount'] ?? ''));
        $this->assertSame('75.00', (string) ($cycles['quarterly']['effective_amount'] ?? ''));
        $this->assertSame('150.00', (string) ($cycles['semiannually']['effective_amount'] ?? ''));
        $this->assertSame('300.00', (string) ($cycles['annually']['effective_amount'] ?? ''));

        $service = Service::query()->findOrFail($serviceId);
        $this->assertSame((int) $fx['target_product']->id, (int) $service->product_id);
        $this->assertSame('25.00', number_format((float) $service->amount, 2, '.', ''));
        $this->assertSame($beforeLockedPricing, $service->locked_pricing);
        $this->assertSame(25.0, $service->getLockedPrice('monthly'));
        $this->assertSame(75.0, $service->getLockedPrice('quarterly'));
        $this->assertSame(150.0, $service->getLockedPrice('semiannually'));
        $this->assertSame(300.0, $service->getLockedPrice('annually'));
        $provision = (array) $service->provision_data;
        $this->assertSame(1577, $provision['upstream_product_id'] ?? null);
        $this->assertSame((int) $fx['target_binding_id'], $provision['product_upstream_binding_id'] ?? null);
        $this->assertFalse((bool) ($provision['last_product_change_sync_renew_pricing'] ?? true));
        $this->assertArrayNotHasKey('last_product_change_reason', $provision);

        $log = OperationLog::query()->where('action', 'service.console.product.change')->firstOrFail();
        $detail = $log->context;
        $this->assertFalse((bool) ($detail['sync_renew_pricing'] ?? true));
        $this->assertSame('25.00', $detail['previous_amount'] ?? null);
        $this->assertSame('25.00', $detail['amount'] ?? null);
        $this->assertStringContainsString('保留原金额￥25.00及原续费价', (string) ($detail['summary'] ?? ''));
        $this->assertDatabaseHas('service_upstream_bindings', [
            'service_id' => $serviceId,
            'product_upstream_binding_id' => (int) $fx['target_binding_id'],
            'upstream_service_id' => '9840',
        ]);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_rejects_missing_deleted_or_disabled_target_and_invalid_or_extra_payload_fields(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        Sanctum::actingAs($this->createAdmin([AdminPermissions::USER_MANAGE]));
        $url = '/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product';
        $before = Service::query()->findOrFail($serviceId);
        $beforeUpdatedAt = $before->updated_at?->format('Y-m-d H:i:s');

        // 缺少/非法 product_id。
        $this->putJson($url, [])->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '参数验证失败')
            ->assertJsonStructure(['data' => ['errors' => ['product_id']]]);
        $this->putJson($url, ['product_id' => 0])->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['product_id']]]);
        $this->putJson($url, ['product_id' => 'not-a-number'])->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['product_id']]]);
        $this->putJson($url, ['product_id' => (int) $fx['target_product']->id, 'reason' => str_repeat('长', 201)])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['reason']]]);
        $this->putJson($url, ['product_id' => (int) $fx['target_product']->id, 'sync_renew_pricing' => 'yes'])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['sync_renew_pricing']]]);

        // 不接受 meta 字段混入改绑请求。
        $extraResponse = $this->putJson($url, [
            'product_id' => (int) $fx['target_product']->id,
            'amount' => '0.01',
            'status' => ServiceStatus::SUSPENDED,
            'locked_pricing' => ['monthly' => ['base_amount' => '0.01']],
            'name' => '被拒绝的名称',
        ]);
        $extraResponse->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '参数验证失败');
        $errors = (array) $extraResponse->json('data.errors');
        foreach (['amount', 'status', 'locked_pricing', 'name'] as $field) {
            $this->assertArrayHasKey($field, $errors);
            $this->assertStringContainsString('修改实例商品请单独提交', (string) ($errors[$field][0] ?? ''));
        }

        // 目标商品不存在。
        $this->putJson($url, ['product_id' => 999999999])->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '目标商品不存在');

        // 目标商品停用。
        DB::table('products')->where('id', (int) $fx['target_product']->id)->update(['status' => 0]);
        $this->putJson($url, ['product_id' => (int) $fx['target_product']->id])->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '目标商品已停用，无法改绑');

        // 目标商品软删。
        DB::table('products')->where('id', (int) $fx['target_product']->id)->update([
            'status' => 1,
            'deleted_at' => now(),
        ]);
        $this->putJson($url, ['product_id' => (int) $fx['target_product']->id])->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '目标商品已删除，无法改绑');

        $this->assertServiceUntouched($fx, $beforeUpdatedAt);
    }

    public function test_rejects_cross_group_or_incompatible_product_type_service_type_console_or_pay_type(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        $targetId = (int) $fx['target_product']->id;
        Sanctum::actingAs($this->createAdmin([AdminPermissions::USER_MANAGE]));
        $url = '/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product';
        $before = Service::query()->findOrFail($serviceId);
        $beforeUpdatedAt = $before->updated_at?->format('Y-m-d H:i:s');

        $otherGroupId = $this->createGroupHierarchy($fx['suffix'].'-other')['third'];
        $scenarios = [
            ['column' => 'product_group_id', 'value' => $otherGroupId, 'message' => '只能改绑到同一商品分组的商品'],
            ['column' => 'product_type', 'value' => 'server', 'message' => '目标商品类型与当前商品不一致，不能改绑'],
            ['column' => 'service_type_code', 'value' => 'server', 'message' => '目标商品的服务类型与当前商品不一致，不能改绑'],
            ['column' => 'console_template', 'value' => 'port_mapping', 'message' => '目标商品的控制台类型与当前商品不一致，不能改绑'],
            ['column' => 'pay_type', 'value' => 'onetime', 'message' => '只能改绑到周期订阅（recurring）类型的商品'],
            ['column' => 'pay_type', 'value' => 'free', 'message' => '只能改绑到周期订阅（recurring）类型的商品'],
        ];
        $original = [
            'product_group_id' => (int) $fx['target_product']->product_group_id,
            'product_type' => 'vps',
            'service_type_code' => 'vps',
            'console_template' => 'compute',
            'pay_type' => 'recurring',
        ];

        foreach ($scenarios as $scenario) {
            DB::table('products')->where('id', $targetId)->update([$scenario['column'] => $scenario['value']]);
            $this->putJson($url, ['product_id' => $targetId])->assertStatus(422)
                ->assertJsonPath('code', 42200)
                ->assertJsonPath('message', fn (string $message): bool => str_contains($message, $scenario['message']));
            DB::table('products')->where('id', $targetId)->update([$scenario['column'] => $original[$scenario['column']]]);
        }

        $this->assertServiceUntouched($fx, $beforeUpdatedAt);
    }

    public function test_target_current_cycle_price_required_when_syncing_but_optional_when_keeping_old_price(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        $targetId = (int) $fx['target_product']->id;
        Sanctum::actingAs($this->createAdmin([AdminPermissions::USER_MANAGE]));
        $url = '/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product';
        $before = Service::query()->findOrFail($serviceId);
        $beforeUpdatedAt = $before->updated_at?->format('Y-m-d H:i:s');
        $beforeLockedPricing = $before->locked_pricing;

        // 目标商品只配置了季付，没有当前计费周期（月付）的有效价格。
        DB::table('products')->where('id', $targetId)->update([
            'pricing' => json_encode(['quarterly' => '150.00'], JSON_UNESCAPED_UNICODE),
        ]);
        $this->putJson($url, ['product_id' => $targetId])->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '月付')
                && str_contains($message, '无法同步续费价')
                && str_contains($message, '关闭续费价同步'));
        $this->assertServiceUntouched($fx, $beforeUpdatedAt);

        // 关闭续费价同步时，不要求目标商品配置当前周期价格，保留旧价即可改绑成功。
        $this->putJson($url, [
            'product_id' => $targetId,
            'sync_renew_pricing' => false,
        ])->assertOk()
            ->assertJsonPath('data.service.product.id', $targetId)
            ->assertJsonPath('data.service.amount', '25.00');

        $service = Service::query()->findOrFail($serviceId);
        $this->assertSame($targetId, (int) $service->product_id);
        $this->assertSame('25.00', number_format((float) $service->amount, 2, '.', ''));
        $this->assertSame($beforeLockedPricing, $service->locked_pricing);
        $this->assertSame((int) $fx['target_binding_id'], (int) DB::table('service_upstream_bindings')
            ->where('service_id', $serviceId)->value('product_upstream_binding_id'));
    }

    public function test_rejects_upstream_binding_missing_disabled_provider_mismatch_or_supplier_mismatch(): void
    {
        $scenarios = [
            'target binding disabled' => [
                function (array $fx): void {
                    DB::table('product_upstream_bindings')->where('id', $fx['target_binding_id'])->update(['status' => 0]);
                },
                '目标商品的上游绑定已停用，不能改绑',
            ],
            'target binding missing' => [
                function (array $fx): void {
                    DB::table('product_upstream_bindings')->where('id', $fx['target_binding_id'])->delete();
                },
                '目标商品未绑定可用的上游，当前实例已绑定上游，不能改绑',
            ],
            'target provider mismatch' => [
                function (array $fx): void {
                    DB::table('product_upstream_bindings')->where('id', $fx['target_binding_id'])->update([
                        'provider_key' => ProviderKey::HOSTING_PANEL_API,
                    ]);
                },
                '目标商品绑定的上游接口与当前实例不一致，不能改绑',
            ],
            'target supplier mismatch' => [
                function (array $fx): void {
                    $otherSupplier = $this->createSupplier($fx['suffix'].'-other');
                    $otherSupplierBindingId = $this->createSupplierPluginBinding($otherSupplier, ProviderKey::ZJMF_FINANCE_API);
                    DB::table('product_upstream_bindings')->where('id', $fx['target_binding_id'])->update([
                        'supplier_plugin_binding_id' => $otherSupplierBindingId,
                    ]);
                },
                '目标商品绑定的上游供应商与当前实例不一致，不能改绑',
            ],
        ];

        foreach ($scenarios as $label => [$mutate, $expectedMessage]) {
            $fx = $this->seedFixture();
            $mutate($fx);
            $user = $fx['user'];
            $serviceId = (int) $fx['service']->id;
            $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
            Sanctum::actingAs($admin);
            $before = Service::query()->findOrFail($serviceId);
            $beforeUpdatedAt = $before->updated_at?->format('Y-m-d H:i:s');

            $response = $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product', [
                'product_id' => (int) $fx['target_product']->id,
            ]);
            $response->assertStatus(422)->assertJsonPath('code', 42200);
            $this->assertSame($expectedMessage, (string) $response->json('message'), $label);
            $this->assertServiceUntouched($fx, $beforeUpdatedAt);
            $this->assertSame(0, OperationLog::query()->where('action', 'service.console.product.change')->count(), $label);
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_pure_local_service_can_change_to_bound_product_without_creating_upstream_binding(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        $targetId = (int) $fx['target_product']->id;

        DB::table('service_upstream_bindings')->where('service_id', $serviceId)->delete();
        DB::table('service_runtime_snapshots')->where('service_id', $serviceId)->delete();
        DB::table('service_connection_snapshots')->where('service_id', $serviceId)->delete();
        DB::table('services')->where('id', $serviceId)->update([
            'provision_data' => json_encode([
                'source_type' => 'manual',
                'created_from_admin' => true,
                'os' => 'Debian 12',
            ], JSON_UNESCAPED_UNICODE),
        ]);
        app(PluginBindingResolver::class)->forgetService($serviceId);

        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);
        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product', [
            'product_id' => $targetId,
        ])->assertOk()
            ->assertJsonPath('data.service.product.id', $targetId)
            ->assertJsonPath('data.service.amount', '50.00')
            // 纯本地服务没有服务绑定行，详情的 upstream_product_id 按现有转换口径回退读目标商品的绑定 SKU；
            // 这不是新写入的 provision_data 上游标记，host_id 仍为 0 且不会创建任何绑定行。
            ->assertJsonPath('data.service.upstream.upstream_product_id', '1577')
            ->assertJsonPath('data.service.upstream.host_id', 0);

        $service = Service::query()->findOrFail($serviceId);
        $this->assertSame($targetId, (int) $service->product_id);
        $this->assertSame('50.00', number_format((float) $service->amount, 2, '.', ''));
        $provision = (array) $service->provision_data;
        $this->assertSame('manual', $provision['source_type'] ?? null);
        $this->assertSame('Debian 12', $provision['os'] ?? null);
        $this->assertArrayNotHasKey('upstream_product_id', $provision);
        $this->assertArrayNotHasKey('upstream_product_name', $provision);
        $this->assertArrayNotHasKey('upstream_host_id', $provision);
        $this->assertArrayNotHasKey('upstream_host_ids', $provision);
        $this->assertArrayNotHasKey('product_upstream_binding_id', $provision);
        $this->assertSame(0, DB::table('service_upstream_bindings')->where('service_id', $serviceId)->count());
        $this->assertSame(0, DB::table('service_runtime_snapshots')->where('service_id', $serviceId)->count());
        $this->assertSame(0, DB::table('service_connection_snapshots')->where('service_id', $serviceId)->count());
        $this->assertSame((int) $fx['current_product']->id, $provision['last_product_change_from_id'] ?? null);
        $this->assertSame($targetId, $provision['last_product_change_to_id'] ?? null);
        $this->assertDatabaseHas('operation_logs', [
            'action' => 'service.console.product.change',
            'module' => 'service',
            'subject_id' => $serviceId,
        ]);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_expected_product_id_mismatch_returns_409_without_changes(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        Sanctum::actingAs($this->createAdmin([AdminPermissions::USER_MANAGE]));
        $before = Service::query()->findOrFail($serviceId);
        $beforeUpdatedAt = $before->updated_at?->format('Y-m-d H:i:s');

        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product', [
            'product_id' => (int) $fx['target_product']->id,
            'expected_product_id' => (int) $fx['current_product']->id + 12345,
        ])->assertStatus(409)
            ->assertJsonPath('code', 40900)
            ->assertJsonPath('message', '实例商品已发生变化，请刷新后重试');

        $this->assertServiceUntouched($fx, $beforeUpdatedAt);
        $this->assertSame(0, OperationLog::query()->where('action', 'service.console.product.change')->count());
    }

    public function test_legacy_service_with_only_provision_host_id_gets_service_binding_pinned_to_target_product_binding(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        $targetId = (int) $fx['target_product']->id;
        $targetBindingId = (int) $fx['target_binding_id'];
        $supplierBindingId = (int) $fx['supplier_binding_id'];

        // 旧数据：没有 service_upstream_bindings 行，也没有商品绑定指针，只有 provision_data 的上游主机 ID。
        DB::table('service_upstream_bindings')->where('service_id', $serviceId)->delete();
        DB::table('service_runtime_snapshots')->where('service_id', $serviceId)->delete();
        DB::table('service_connection_snapshots')->where('service_id', $serviceId)->delete();
        $legacyProvision = [
            'source_type' => 'upstream',
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'supplier_id' => (int) $fx['supplier']->id,
            'upstream_product_id' => 1574,
            'upstream_product_name' => $fx['old_name'],
            'upstream_host_id' => 9840,
            'upstream_host_ids' => [9840],
            'upstream_status' => 'on',
            'runtime_status' => 'on',
        ];
        DB::table('services')->where('id', $serviceId)->update([
            'provision_data' => json_encode($legacyProvision, JSON_UNESCAPED_UNICODE),
        ]);
        app(PluginBindingResolver::class)->forgetService($serviceId);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::USER_MANAGE]));
        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$serviceId.'/product', [
            'product_id' => $targetId,
        ])->assertOk()
            ->assertJsonPath('data.service.product.id', $targetId)
            ->assertJsonPath('data.service.upstream.upstream_product_id', '1577')
            ->assertJsonPath('data.service.upstream.host_id', 9840);

        $bindings = DB::table('service_upstream_bindings')->where('service_id', $serviceId)->get();
        $this->assertCount(1, $bindings);
        $binding = $bindings->first();
        $this->assertSame('9840', (string) $binding->upstream_service_id);
        $this->assertSame(ProviderKey::ZJMF_FINANCE_API, (string) $binding->provider_key);
        $this->assertSame($targetBindingId, (int) $binding->product_upstream_binding_id);
        $this->assertSame($supplierBindingId, (int) $binding->supplier_plugin_binding_id);

        $service = Service::query()->findOrFail($serviceId);
        $provision = (array) $service->provision_data;
        $this->assertSame(1577, $provision['upstream_product_id'] ?? null);
        $this->assertSame($targetBindingId, $provision['product_upstream_binding_id'] ?? null);
        $this->assertSame(9840, $provision['upstream_host_id'] ?? null);
        $runtimeRows = DB::table('service_runtime_snapshots')->where('service_id', $serviceId)->get();
        $this->assertCount(1, $runtimeRows);
        $this->assertSame((int) $binding->id, (int) $runtimeRows->first()->service_upstream_binding_id);
        $connectionRows = DB::table('service_connection_snapshots')->where('service_id', $serviceId)->get();
        $this->assertCount(1, $connectionRows);
        $this->assertSame((int) $binding->id, (int) $connectionRows->first()->service_upstream_binding_id);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_product_change_route_requires_auth_permission_and_service_ownership(): void
    {
        $fx = $this->seedFixture();
        $owner = $fx['user'];
        $serviceId = (int) $fx['service']->id;
        $url = '/api/v2/admin/users/'.$owner->id.'/services/'.$serviceId.'/product';
        $before = Service::query()->findOrFail($serviceId);
        $beforeUpdatedAt = $before->updated_at?->format('Y-m-d H:i:s');
        $payload = ['product_id' => (int) $fx['target_product']->id];

        $this->putJson($url, $payload)->assertUnauthorized()->assertJsonPath('code', 40100);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::SERVICE_MANAGE, AdminPermissions::USER_DETAIL]));
        $this->putJson($url, $payload)->assertForbidden()->assertJsonPath('code', 40300);
        $this->assertServiceUntouched($fx, $beforeUpdatedAt);

        $other = User::query()->create([
            'email' => 'product-change-other-'.$fx['suffix'].'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE, AdminPermissions::USER_DETAIL]);
        Sanctum::actingAs($admin);
        // 路径用户不是服务归属用户：按路径用户作用域查不到服务，返回 404。
        $this->putJson('/api/v2/admin/users/'.$other->id.'/services/'.$serviceId.'/product', $payload)->assertNotFound();
        // 路径用户是归属用户但服务属于另一个用户：同样查不到。
        $otherService = Service::query()->create([
            'user_id' => (int) $other->id,
            'product_id' => (int) $fx['current_product']->id,
            'name' => '别人的实例',
            'domain' => 'other-'.$fx['suffix'].'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '25.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => ['source_type' => 'manual'],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);
        $this->putJson('/api/v2/admin/users/'.$owner->id.'/services/'.$otherService->id.'/product', $payload)->assertNotFound();

        $this->assertServiceUntouched($fx, $beforeUpdatedAt);
        $this->assertSame(0, OperationLog::query()->where('action', 'service.console.product.change')->count());
        $this->assertSame((int) $fx['current_product']->id, (int) $otherService->refresh()->product_id);
    }

    /**
     * @return array<string, mixed>
     */
    public function test_admin_service_list_shows_current_product_name_after_change_and_keeps_snapshot_for_unchanged_services(): void
    {
        $fx = $this->seedFixture();
        $user = $fx['user'];
        $suffix = $fx['suffix'];
        $changedServiceId = (int) $fx['service']->id;
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);

        // 购买时发票快照名与商品当前名不同；随后商品再改名，未改绑实例仍应保持购买快照名。
        $changedSnapshotName = '购买快照 4核8G '.$suffix;
        $unchangedSnapshotName = '未改绑快照 2核2G '.$suffix;
        $changedInvoice = Invoice::query()->create([
            'invoice_no' => 'ADMPRCHG'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $fx['current_product']->id,
            'type' => 'normal',
            'amount' => '25.00',
            'paid_amount' => '25.00',
            'status' => InvoiceStatus::PAID,
            'billing_cycle' => 'monthly',
            'product_spec_snapshot' => $changedSnapshotName,
            'config_snapshot' => [],
            'due_date' => now()->addMonth(),
            'paid_at' => now()->subDay(),
        ]);
        $unchangedInvoice = Invoice::query()->create([
            'invoice_no' => 'ADMUNCHG'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $fx['current_product']->id,
            'type' => 'normal',
            'amount' => '25.00',
            'paid_amount' => '25.00',
            'status' => InvoiceStatus::PAID,
            'billing_cycle' => 'monthly',
            'product_spec_snapshot' => $unchangedSnapshotName,
            'config_snapshot' => [],
            'due_date' => now()->addMonth(),
            'paid_at' => now()->subDay(),
        ]);
        Service::query()->whereKey($changedServiceId)->update(['invoice_id' => (int) $changedInvoice->id]);
        $unchangedService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $fx['current_product']->id,
            'invoice_id' => (int) $unchangedInvoice->id,
            'name' => '未改绑实例 '.$suffix,
            'domain' => 'unchanged-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '25.00',
            'locked_pricing' => [],
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [
                'source_invoice_id' => (int) $unchangedInvoice->id,
                'dedicated_ip' => '10.0.0.9',
            ],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 1,
        ]);
        // 模拟购买后原商品改名：未改绑实例的列表展示仍应锁定在发票快照名。
        Product::query()->whereKey((int) $fx['current_product']->id)
            ->update(['custom_display_name' => '购买后改名商品 '.$suffix]);

        $list = app(AdminServiceListService::class);
        $before = collect((array) ($list->paginate(['keyword' => $suffix, 'page_size' => 20])['list'] ?? []))->keyBy('id');
        $this->assertCount(2, $before);
        $this->assertSame($changedSnapshotName, (string) ($before[$changedServiceId]['product_display_name'] ?? ''));
        $this->assertSame($unchangedSnapshotName, (string) ($before[(int) $unchangedService->id]['product_display_name'] ?? ''));

        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$changedServiceId.'/product', [
            'product_id' => (int) $fx['target_product']->id,
            'expected_product_id' => (int) $fx['current_product']->id,
            'reason' => '客户升级配置',
        ])->assertOk()->assertJsonPath('code', 0);

        $after = collect((array) ($list->paginate(['keyword' => $suffix, 'page_size' => 20])['list'] ?? []))->keyBy('id');
        $this->assertCount(2, $after);
        $this->assertSame($fx['new_name'], (string) ($after[$changedServiceId]['product_display_name'] ?? ''));
        $this->assertSame($unchangedSnapshotName, (string) ($after[(int) $unchangedService->id]['product_display_name'] ?? ''));

        // 再次改绑回原商品：last_product_change_to_id 跟随最新目标，列表展示当前商品名；
        // 未改绑实例仍锁定在各自购买快照名。
        $this->putJson('/api/v2/admin/users/'.$user->id.'/services/'.$changedServiceId.'/product', [
            'product_id' => (int) $fx['current_product']->id,
            'expected_product_id' => (int) $fx['target_product']->id,
            'reason' => '客户降回原配置',
        ])->assertOk()->assertJsonPath('code', 0);

        $afterSecond = collect((array) ($list->paginate(['keyword' => $suffix, 'page_size' => 20])['list'] ?? []))->keyBy('id');
        $this->assertCount(2, $afterSecond);
        $this->assertSame('购买后改名商品 '.$suffix, (string) ($afterSecond[$changedServiceId]['product_display_name'] ?? ''));
        $this->assertSame($unchangedSnapshotName, (string) ($afterSecond[(int) $unchangedService->id]['product_display_name'] ?? ''));
    }

    private function seedFixture(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $groups = $this->createGroupHierarchy($suffix);
        $user = $this->createUser($suffix);
        $supplier = $this->createSupplier($suffix);
        $supplierBindingId = $this->createSupplierPluginBinding($supplier, ProviderKey::ZJMF_FINANCE_API);
        $pluginId = $this->pluginIdFor(ProviderKey::ZJMF_FINANCE_API);

        $oldName = '4核8G20Mbps '.$suffix;
        $newName = '8核16G20Mbps '.$suffix;
        $currentProduct = $this->createProduct($groups['third'], $oldName, [
            'monthly' => '25.00',
            'quarterly' => '75.00',
            'semiannually' => '150.00',
            'annually' => '300.00',
        ]);
        $targetProduct = $this->createProduct($groups['third'], $newName, [
            'monthly' => '50.00',
            'quarterly' => '150.00',
            'semiannually' => '300.00',
            'annually' => '500.00',
        ]);
        $currentBindingId = $this->createProductBinding($currentProduct, $supplierBindingId, $pluginId, '1574');
        $targetBindingId = $this->createProductBinding($targetProduct, $supplierBindingId, $pluginId, '1577');

        $instanceName = '我的实例 '.$suffix;
        $domain = 'service-'.$suffix.'.example.test';
        $expiresAt = now()->addDays(12)->startOfSecond();
        $provisionData = [
            'source_type' => 'upstream',
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'supplier_id' => (int) $supplier->id,
            'upstream_product_id' => 1574,
            'upstream_product_name' => $oldName,
            'upstream_host_id' => 9840,
            'upstream_host_ids' => [9840],
            'product_upstream_binding_id' => $currentBindingId,
            'upstream_status' => 'on',
            'runtime_status' => 'on',
            'runtime_description' => '运行中',
            'os' => 'Ubuntu 22.04',
            'dedicated_ip' => '203.0.113.10',
            'assigned_ips' => ['203.0.113.10'],
            'connection_cached_hostname' => 'node.example.test',
            'connection_cached_at' => '2026-12-01 10:00:00',
            'last_synced_at' => '2026-12-01 10:00:00',
            'upstream_invoice_id' => 5001,
            'upstream_account_id' => 'acct-1',
        ];
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $currentProduct->id,
            'name' => $instanceName,
            'domain' => $domain,
            'billing_cycle' => 'monthly',
            'amount' => '25.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [
                'monthly' => ['enabled' => true, 'base_amount' => '25.00', 'manual_amount' => null],
                'quarterly' => ['enabled' => true, 'base_amount' => '75.00', 'manual_amount' => null],
                'semiannually' => ['enabled' => true, 'base_amount' => '150.00', 'manual_amount' => null],
                'annually' => ['enabled' => true, 'base_amount' => '300.00', 'manual_amount' => null],
            ],
            'provision_data' => $provisionData,
            'expires_at' => $expiresAt,
            'auto_renew' => 1,
        ]);
        $now = now();
        $bindingId = (int) DB::table('service_upstream_bindings')->insertGetId([
            'service_id' => (int) $service->id,
            'product_upstream_binding_id' => $currentBindingId,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'upstream_service_id' => '9840',
            'upstream_account_id' => 'acct-1',
            'runtime_snapshot_json' => json_encode([
                'provider_key' => ProviderKey::ZJMF_FINANCE_API,
                'runtime_status' => 'on',
                'runtime_description' => '运行中',
            ], JSON_UNESCAPED_UNICODE),
            'connection_snapshot_json' => json_encode([
                'hostname' => 'node.example.test',
                'ip_address' => '203.0.113.10',
            ], JSON_UNESCAPED_UNICODE),
            'status_snapshot' => 'on',
            'last_synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('service_runtime_snapshots')->insert([
            'service_id' => (int) $service->id,
            'service_upstream_binding_id' => $bindingId,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'status_key' => 'on',
            'status_text' => '运行中',
            'resource_json' => json_encode([], JSON_UNESCAPED_UNICODE),
            'metrics_json' => json_encode([], JSON_UNESCAPED_UNICODE),
            'snapshot_json' => json_encode([], JSON_UNESCAPED_UNICODE),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('service_connection_snapshots')->insert([
            'service_id' => (int) $service->id,
            'service_upstream_binding_id' => $bindingId,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'connection_type' => 'default',
            'hostname' => 'node.example.test',
            'ip_address' => '203.0.113.10',
            'port' => 22,
            'connection_json' => json_encode(['hostname' => 'node.example.test'], JSON_UNESCAPED_UNICODE),
            'secret_json' => null,
            'has_secret_json' => json_encode([], JSON_UNESCAPED_UNICODE),
            'checked_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'suffix' => $suffix,
            'groups' => $groups,
            'user' => $user,
            'supplier' => $supplier,
            'supplier_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'current_product' => $currentProduct,
            'target_product' => $targetProduct,
            'current_binding_id' => $currentBindingId,
            'target_binding_id' => $targetBindingId,
            'old_name' => $oldName,
            'new_name' => $newName,
            'instance_name' => $instanceName,
            'domain' => $domain,
            'service' => $service,
        ];
    }

    /**
     * @return array{first:int,second:int,third:int}
     */
    private function createGroupHierarchy(string $suffix): array
    {
        $now = now();
        $firstId = (int) DB::table('first_product_groups')->insertGetId([
            'code' => 'vps-'.$suffix,
            'product_type' => 'cloud_server',
            'name' => '测试一级分组 '.$suffix,
            'slug' => 'test-first-'.$suffix,
            'sort_order' => 1,
            'is_visible' => 1,
            'is_system' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $secondId = (int) DB::table('second_product_groups')->insertGetId([
            'first_product_group_id' => $firstId,
            'name' => '测试二级分组 '.$suffix,
            'slug' => 'test-second-'.$suffix,
            'sort_order' => 1,
            'is_visible' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $thirdId = (int) DB::table('third_product_groups')->insertGetId([
            'second_product_group_id' => $secondId,
            'name' => '测试三级分组 '.$suffix,
            'slug' => 'test-third-'.$suffix,
            'sort_order' => 1,
            'is_visible' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['first' => $firstId, 'second' => $secondId, 'third' => $thirdId];
    }

    private function createUser(string $suffix): User
    {
        return User::query()->create([
            'email' => 'product-change-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => 'Product Change '.$suffix,
            'status' => 1,
        ]);
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'product-change-'.$suffix,
            'label' => 'Product Change',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'product-change-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Product Change',
            'email' => 'product-change-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function createSupplier(string $suffix): Supplier
    {
        return Supplier::query()->create([
            'name' => '测试供应商 '.$suffix,
            'code' => 'product-change-supplier-'.$suffix,
            'interface_type' => ProviderKey::ZJMF_FINANCE_API,
            'api_url' => 'https://supplier-'.$suffix.'.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
            'status' => 1,
            'sort_order' => 1,
        ]);
    }

    private function createSupplierPluginBinding(Supplier $supplier, string $providerKey): int
    {
        $pluginId = $this->pluginIdFor($providerKey);
        $now = now();

        return (int) DB::table('supplier_plugin_bindings')->insertGetId([
            'supplier_id' => (int) $supplier->id,
            'plugin_id' => $pluginId,
            'provider_key' => $providerKey,
            'environment' => 'production',
            'status' => 1,
            'priority' => 1,
            'base_url' => 'https://supplier-'.$supplier->id.'.example.test',
            'account_name' => 'demo',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function pluginIdFor(string $providerKey): int
    {
        $id = DB::table('integration_plugins')
            ->where('domain', 'upstream')
            ->where('plugin_key', $providerKey)
            ->value('id');
        if ($id === null) {
            $id = DB::table('integration_plugins')
                ->where('domain', 'upstream')
                ->where('plugin_key', ProviderKey::ZJMF_FINANCE_API)
                ->value('id');
        }

        return (int) ($id ?? 0);
    }

    /**
     * @param  array<string, string>  $pricing
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(int $groupId, string $displayName, array $pricing, array $overrides = []): Product
    {
        return Product::query()->create(array_merge([
            'product_group_id' => $groupId,
            'custom_display_name' => $displayName,
            'product_type' => 'vps',
            'service_type_code' => 'vps',
            'console_template' => 'compute',
            'pricing' => $pricing,
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
            'pay_type' => 'recurring',
        ], $overrides));
    }

    private function createProductBinding(Product $product, int $supplierBindingId, int $pluginId, string $upstreamProductId): int
    {
        $now = now();

        return (int) DB::table('product_upstream_bindings')->insertGetId([
            'product_id' => (int) $product->id,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'upstream_product_id' => $upstreamProductId,
            'auto_setup' => 0,
            'status' => 1,
            'last_synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $fx
     */
    private function assertServiceUntouched(array $fx, string $expectedUpdatedAt): void
    {
        $service = Service::query()->findOrFail((int) $fx['service']->id);
        $this->assertSame((int) $fx['current_product']->id, (int) $service->product_id);
        $this->assertSame('25.00', number_format((float) $service->amount, 2, '.', ''));
        $this->assertSame($expectedUpdatedAt, $service->updated_at?->format('Y-m-d H:i:s'));
        $this->assertSame($fx['instance_name'], $service->name);
        $provision = (array) $service->provision_data;
        $this->assertSame(1574, $provision['upstream_product_id'] ?? null);
        $this->assertSame((int) $fx['current_binding_id'], $provision['product_upstream_binding_id'] ?? null);
        $this->assertArrayNotHasKey('last_product_change_at', $provision);
        $binding = DB::table('service_upstream_bindings')->where('service_id', (int) $fx['service']->id)->first();
        $this->assertNotNull($binding);
        $this->assertSame((int) $fx['current_binding_id'], (int) $binding->product_upstream_binding_id);
        $this->assertSame('9840', (string) $binding->upstream_service_id);
    }
}
