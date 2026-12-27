<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Jobs\ConfirmDownstreamLifecycleJob;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\Contracts\ProvidesHostSuspension;
use App\Services\Upstream\Contracts\ProvidesHostTermination;
use App\Services\Upstream\Contracts\UpstreamDriver;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\DownstreamLifecycleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * 下游暂停 / 恢复 / 删除落主控的协议回归。
 *
 * 纯本地面板保留原本地状态管理；可控上游实例必须先确认主控实际状态再改本地，
 * 失败/超时保留待确认标记且不重复下发，重复请求按现实状态幂等返回。
 */
class ZjmfDownstreamLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->activateIntegrationPluginForTest('upstream', 'demo_servers');
        app(PluginBindingResolver::class)->flushCaches();
    }

    #[Test]
    public function pure_local_service_keeps_local_suspend_unsuspend_terminate_behavior(): void
    {
        Queue::fake();
        $suffix = bin2hex(random_bytes(4));
        $user = $this->makeApiUser($suffix);
        $jwt = $this->apiJwt($suffix);
        $headers = ['Authorization' => 'Bearer '.$jwt];
        $service = $this->makeLocalService($user, $suffix);

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
            'reason' => '用户要求暂停',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 200);
        $service->refresh();
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->status);
        $this->assertSame('用户要求暂停', (string) $service->suspended_reason);

        // 已暂停重复请求保持幂等，不重复通知下游
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
            'reason' => 'again',
        ], $headers)->assertOk()->assertJsonPath('status', 200);
        $this->assertSame('用户要求暂停', (string) $service->refresh()->suspended_reason);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'unsuspend',
        ], $headers)->assertOk()->assertJsonPath('status', 200);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, fn (PushServiceToZjmfDownstreamJob $job) => $job->serviceId === (int) $service->id && $job->type === 'unsuspend');

        // 下游删除：纯本地仍走原本的本地取消 + 回推
        $this->postJson('/api/v2/zjmf/host/cancel', [
            'id' => (int) $service->id,
            'type' => 'Immediate',
            'reason' => '下游删除',
        ], $headers)->assertOk()->assertJsonPath('status', 200);
        $service->refresh();
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
        $this->assertSame('下游删除', (string) $service->suspended_reason);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, fn (PushServiceToZjmfDownstreamJob $job) => $job->serviceId === (int) $service->id && $job->type === 'terminate');
    }

    #[Test]
    public function controllable_upstream_suspend_and_unsuspend_are_confirmed_and_idempotent(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
            'reason' => '维护',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '暂停成功');
        $service->refresh();
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->status);
        $this->assertSame('维护', (string) $service->suspended_reason);
        $this->assertSame('Suspended', $driver->state);
        $this->assertSame([['suspend', 321]], $driver->calls);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);

        // 重复暂停按现实状态返回成功，不再次下发主控
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
            'reason' => 'again',
        ], $headers)->assertOk()->assertJsonPath('status', 200);
        $this->assertSame([['suspend', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'unsuspend',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '解除暂停成功');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertNull($service->suspended_reason);
        $this->assertSame('Active', $driver->state);
        $this->assertSame([['suspend', 321], ['unsuspend', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 2);

        // 重复恢复（下游重试）幂等成功，不重复下发
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'unsuspend',
        ], $headers)->assertOk()->assertJsonPath('status', 200);
        $this->assertSame([['suspend', 321], ['unsuspend', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 2);
    }

    #[Test]
    public function controllable_upstream_terminate_cancels_remote_instance_and_is_idempotent(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();

        // 非立即删除拒绝，主控不得被触碰
        $this->postJson('/api/v2/zjmf/host/cancel', [
            'id' => (int) $service->id,
            'type' => 'KuaiSu',
        ], $headers)->assertOk()->assertJsonPath('status', 400);
        $this->assertSame([], $driver->calls);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);

        $payload = ['id' => (int) $service->id, 'type' => 'Immediate', 'reason' => '下游立即删除'];
        $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '已删除');
        $service->refresh();
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
        $this->assertSame('下游立即删除', (string) $service->suspended_reason);
        $this->assertSame('Deleted', $driver->state);
        $this->assertSame([['terminate', 321]], $driver->calls);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, fn (PushServiceToZjmfDownstreamJob $job) => $job->serviceId === (int) $service->id && $job->type === 'terminate');
        $pushed = Queue::pushed(PushServiceToZjmfDownstreamJob::class)->count();

        // 已删除重试按现实状态返回成功，不再下发、不重复推送
        $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 200);
        $this->assertSame([['terminate', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, $pushed);
    }

    #[Test]
    public function delayed_upstream_result_keeps_pending_marker_and_only_rechecks(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'delayed';
        $payload = ['id' => (int) $service->id, 'func' => 'suspend', 'reason' => '维护'];

        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控操作结果待确认，请稍后查询原实例');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $pending = $service->provision_data['zjmf_pending_lifecycle'] ?? null;
        $this->assertIsArray($pending);
        $this->assertSame('suspend', $pending['action'] ?? null);
        $this->assertSame('维护', $pending['reason'] ?? null);
        $this->assertSame([['suspend', 321]], $driver->calls);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);

        // 同一操作重试：只读核对，不重复下发
        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400);
        $this->assertSame([['suspend', 321]], $driver->calls);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);

        // 前一次操作未确认时，另一种操作必须被拒绝
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'unsuspend',
        ], $headers)->assertOk()->assertJsonPath('status', 400);
        $this->assertSame([['suspend', 321]], $driver->calls);

        // 主控实际完成后再重试：按现实状态确认并更新本地，仍不重复下发
        $driver->state = 'Suspended';
        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 200);
        $service->refresh();
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->status);
        $this->assertSame('维护', (string) $service->suspended_reason);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['suspend', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);
    }

    #[Test]
    public function rejected_or_second_verify_upstream_request_clears_pending_without_touching_state(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $payload = ['id' => (int) $service->id, 'func' => 'suspend'];

        $driver->mode = 'reject';
        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控拒绝操作或需要额外验证，请核对实例');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['suspend', 321]], $driver->calls);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);

        // 主控要求二次验证同样视为未受理，撤销待确认标记
        $driver->mode = 'verify';
        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控拒绝操作或需要额外验证，请核对实例');
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->refresh()->provision_data);
        $this->assertCount(2, $driver->calls);

        // 明确拒绝后允许修正重试（此时才再次下发）
        $driver->mode = 'immediate';
        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 200);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->refresh()->status);
        $this->assertCount(3, $driver->calls);
        // 明确拒绝/二次验证不会派发只读复核任务
        Queue::assertNotPushed(ConfirmDownstreamLifecycleJob::class);
    }

    #[Test]
    public function unknown_result_dispatches_read_only_recheck_and_job_completes_projection(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'delayed';
        $payload = ['id' => (int) $service->id, 'func' => 'suspend', 'reason' => '维护'];

        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400);
        $service->refresh();
        $pending = $service->provision_data['zjmf_pending_lifecycle'] ?? null;
        $this->assertIsArray($pending);
        $this->assertSame([['suspend', 321]], $driver->calls);

        // 结果未知：只派发只读复核任务，带齐 service_id / requestId / 动作 / 标记指纹
        Queue::assertPushed(ConfirmDownstreamLifecycleJob::class, 1);
        $job = Queue::pushed(ConfirmDownstreamLifecycleJob::class)->first();
        $this->assertSame((int) $service->id, (int) $job->serviceId);
        $this->assertSame((string) $pending['id'], (string) $job->requestId);
        $this->assertSame('suspend', $job->requestedAction);
        $this->assertSame(DownstreamLifecycleService::pendingMarkerHash($pending), $job->markerHash);
        $this->assertSame((string) $pending['requested_at'], $job->requestedAt);

        // 主控实际完成后，复核任务只读确认并完成本地投影（不重复下发）
        $driver->state = 'Suspended';
        $job->withFakeQueueInteractions()->handle(app(DownstreamLifecycleService::class));
        $job->assertNotReleased();
        $service->refresh();
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->status);
        $this->assertSame('维护', (string) $service->suspended_reason);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['suspend', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);
    }

    #[Test]
    public function recheck_requeues_with_backoff_when_result_still_unknown(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'delayed';

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
        ], $headers)->assertOk()->assertJsonPath('status', 400);
        $job = Queue::pushed(ConfirmDownstreamLifecycleJob::class)->first();
        $job->withFakeQueueInteractions();

        // 仍未知：按退避重新入队（30/60/120/300），绝不重发原始动作
        $expectedDelays = [30, 60, 120, 300];
        foreach ($expectedDelays as $index => $delay) {
            $job->job->attempts = $index + 1;
            $job->handle(app(DownstreamLifecycleService::class));
            $job->assertReleased($delay);
            $this->assertSame([['suspend', 321]], $driver->calls);
            $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
            $this->assertArrayHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        }

        $this->assertSame(15, ConfirmDownstreamLifecycleJob::initialDelaySeconds());
        $this->assertNull($job->retryDelaySeconds(5));
    }

    #[Test]
    public function recheck_abandons_when_marker_replaced_action_hash_or_binding_changed(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'delayed';

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
        ], $headers)->assertOk()->assertJsonPath('status', 400);
        $service->refresh();
        $pending = $service->provision_data['zjmf_pending_lifecycle'];
        $this->assertIsArray($pending);
        $requestId = (string) $pending['id'];
        $job = Queue::pushed(ConfirmDownstreamLifecycleJob::class)->first();
        $job->withFakeQueueInteractions();
        $this->assertSame(1, count($driver->calls));

        // 标记已被新一轮操作替换（requestId 不匹配）→ 放弃，保留标记
        $provisionData = $service->provision_data;
        $provisionData['zjmf_pending_lifecycle']['id'] = 'replaced-marker-id';
        $service->forceFill(['provision_data' => $provisionData])->save();
        $job->handle(app(DownstreamLifecycleService::class));
        $job->assertNotReleased();
        $this->assertArrayHasKey('zjmf_pending_lifecycle', (array) $service->refresh()->provision_data);
        $this->assertSame(1, count($driver->calls));

        // 动作 / 指纹不匹配 → 放弃
        $lifecycle = app(DownstreamLifecycleService::class);
        $this->assertTrue($lifecycle->recheck((int) $service->id, 'replaced-marker-id', 'terminate'));
        $this->assertTrue($lifecycle->recheck(
            (int) $service->id,
            'replaced-marker-id',
            'suspend',
            'deadbeef'
        ));

        // 绑定变更 → 放弃自动复核，标记保留供人工处理
        DB::table('service_upstream_bindings')
            ->where('service_id', (int) $service->id)
            ->update(['upstream_service_id' => '999']);
        $this->assertTrue($lifecycle->recheck(
            (int) $service->id,
            'replaced-marker-id',
            'suspend',
            DownstreamLifecycleService::pendingMarkerHash($pending)
        ));
        $this->assertSame(1, count($driver->calls));
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        $this->assertArrayHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
    }

    #[Test]
    public function recheck_keeps_marker_and_stops_retrying_after_max_attempts(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'delayed';

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
        ], $headers)->assertOk()->assertJsonPath('status', 400);
        $job = Queue::pushed(ConfirmDownstreamLifecycleJob::class)->first();
        $job->withFakeQueueInteractions();
        $job->job->attempts = 5;

        $job->handle(app(DownstreamLifecycleService::class));
        $job->assertNotReleased();
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertArrayHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['suspend', 321]], $driver->calls);
    }

    #[Test]
    public function timeout_on_terminate_keeps_pending_and_never_resends_irreversible_action(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'timeout';
        $payload = ['id' => (int) $service->id, 'type' => 'Immediate', 'reason' => '首次删除'];

        $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控操作结果待确认，请稍后查询原实例');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $pending = $service->provision_data['zjmf_pending_lifecycle'] ?? null;
        $this->assertIsArray($pending);
        $this->assertSame('terminate', $pending['action'] ?? null);
        $this->assertSame([['terminate', 321]], $driver->calls);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);

        // 响应丢失后的重试：只读核对，绝不重复发送删除；也不能被其它动作绕过
        $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400);
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
        ], $headers)->assertOk()->assertJsonPath('status', 400);
        $this->assertSame([['terminate', 321]], $driver->calls);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        $this->assertArrayHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);

        // 主控实际已删除后重试：按现实状态确认并更新本地
        $driver->state = 'Deleted';
        $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 200);
        $service->refresh();
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
        $this->assertSame('首次删除', (string) $service->suspended_reason);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['terminate', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);
    }

    /**
     * @return array{0:User,1:Service,2:FakeLifecycleDriver,3:array<string,string>}
     */
    private function makeBoundFixture(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $pluginId = (int) DB::table('integration_plugins')
            ->where('domain', 'upstream')
            ->where('plugin_key', 'demo_servers')
            ->value('id');
        $this->assertGreaterThan(0, $pluginId);

        $user = $this->makeApiUser($suffix);

        $supplier = Supplier::query()->create([
            'name' => 'Lifecycle Demo Supplier '.$suffix,
            'code' => 'lifecycle-'.$suffix,
            'interface_type' => 'demo_servers',
            'api_url' => 'https://demo-'.$suffix.'.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
            'status' => 1,
            'sort_order' => 1,
        ]);

        $product = Product::query()->create([
            'name' => 'Lifecycle Demo Product '.$suffix,
            'product_type' => ProductType::CLOUD_SERVER,
            'pricing' => ['monthly' => '66.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 1,
            'supplier_id' => (int) $supplier->id,
            'supplier_product_id' => 42001,
            'provision_module' => 'demo_servers',
        ]);

        $supplierBindingId = (int) DB::table('supplier_plugin_bindings')->insertGetId([
            'supplier_id' => (int) $supplier->id,
            'plugin_id' => $pluginId,
            'provider_key' => 'demo_servers',
            'environment' => 'production',
            'status' => 1,
            'priority' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productBindingId = (int) DB::table('product_upstream_bindings')->insertGetId([
            'product_id' => (int) $product->id,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => 'demo_servers',
            'upstream_product_id' => '42001',
            'auto_setup' => 1,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Lifecycle Demo Service '.$suffix,
            'domain' => 'lifecycle-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '66.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);

        DB::table('service_upstream_bindings')->insert([
            'service_id' => (int) $service->id,
            'product_upstream_binding_id' => $productBindingId,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => 'demo_servers',
            'upstream_service_id' => '321',
            'status_snapshot' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $driver = new FakeLifecycleDriver;
        $registry = new ProviderRegistry([$driver]);
        $this->app->instance(ProviderRegistry::class, $registry);
        $this->app->instance(ProviderResolver::class, new ProviderResolver($registry));
        app(PluginBindingResolver::class)->flushCaches();

        return [$user, $service, $driver, ['Authorization' => 'Bearer '.$this->apiJwt($suffix)]];
    }

    private function makeLocalService(User $user, string $suffix): Service
    {
        $product = Product::query()->create([
            'name' => 'Lifecycle Local Product '.$suffix,
            'product_type' => ProductType::CDN,
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        return Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Lifecycle Local Service '.$suffix,
            'domain' => 'local-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);
    }

    private function makeApiUser(string $suffix): User
    {
        $user = User::query()->create([
            'email' => 'lifecycle-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Zjmf Lifecycle Api',
        ]);

        $user->forceFill([
            'api_open' => 1,
            'api_username' => 'lifecycle_'.$suffix,
            'api_password' => Hash::make('ZjmfApi@123456'),
            'status' => 1,
        ])->save();

        return $user->refresh();
    }

    private function apiJwt(string $suffix): string
    {
        return (string) $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => 'lifecycle_'.$suffix,
            'password' => 'ZjmfApi@123456',
        ])->assertOk()->json('jwt');
    }
}

/**
 * 可编排结果的可控上游测试驱动。
 */
final class FakeLifecycleDriver implements ProvidesConsoleRuntime, ProvidesHostSuspension, ProvidesHostTermination, UpstreamDriver
{
    /** @var list<array{0:string,1:int}> */
    public array $calls = [];

    public int $reads = 0;

    public int $returnedId = 321;

    public string $state = 'Active';

    /** immediate | delayed | timeout | reject | verify */
    public string $mode = 'immediate';

    public function key(): string
    {
        return 'demo_servers';
    }

    public function label(): string
    {
        return 'Fake Lifecycle Driver';
    }

    public function capabilities(): array
    {
        return [ProvidesConsoleRuntime::class, ProvidesHostSuspension::class, ProvidesHostTermination::class];
    }

    public function supports(string $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    public function resolve(string $capability): ?object
    {
        return $this->supports($capability) ? $this : null;
    }

    public function login(Supplier $supplier): string
    {
        return 'fake-lifecycle-jwt';
    }

    public function getHostDetail(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $this->reads++;

        return [
            'status' => 200,
            'data' => ['host' => ['id' => $this->returnedId, 'domainstatus' => $this->state]],
        ];
    }

    public function suspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->request('suspend', $hostId, 'Suspended');
    }

    public function unsuspendHost(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return $this->request('unsuspend', $hostId, 'Active');
    }

    public function terminateHost(Supplier $supplier, int $hostId, string $reason = '', ?string $jwt = null): array
    {
        return $this->request('terminate', $hostId, 'Deleted');
    }

    /**
     * @return array<string, mixed>
     */
    private function request(string $action, int $hostId, string $target): array
    {
        $this->calls[] = [$action, $hostId];

        if ($this->mode === 'timeout') {
            throw new RuntimeException('模拟主控响应丢失');
        }
        if ($this->mode === 'reject') {
            return ['status' => 403, 'msg' => '主控拒绝'];
        }
        if ($this->mode === 'verify') {
            return ['status' => 200, 'data' => ['second_verify' => ['required' => true]]];
        }
        if ($this->mode === 'immediate') {
            $this->state = $target;
        }

        return ['status' => 200, 'msg' => 'ok'];
    }
}
