<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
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

    /**
     * 高层协议上游（put/get 为占位实现，如 TuraOpenApi）：suspend/unsuspend/terminate
     * 必须直接判「未提供」返回 400，不落待确认标记、不派发复核 Job。
     */
    #[Test]
    public function placeholder_rest_runtime_is_reported_unsupported_without_pending_marker(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture(new FakePlaceholderRestDriver);

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
            'reason' => 'x',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '当前主控未提供该操作');
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertNotContains('put', array_column($driver->calls, 0));
        $driver->calls = [];

        // 恢复：主控与本地均为「已暂停」时，上游没有该能力也必须明确 400
        $service->forceFill(['status' => ServiceStatus::SUSPENDED, 'suspended_reason' => '维护'])->save();
        $driver->state = 'Suspended';
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'unsuspend',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '当前主控未提供该操作');
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->refresh()->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertNotContains('put', array_column($driver->calls, 0));
        $driver->calls = [];

        // 删除：未实现终止契约同样直接明确 400
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'terminate',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '当前主控未提供该操作');
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->refresh()->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertNotContains('put', array_column($driver->calls, 0));

        // 下游删除通道同样直接明确 400
        $this->postJson('/api/v2/zjmf/host/cancel', [
            'id' => (int) $service->id,
            'type' => 'Immediate',
        ], $headers)->assertOk()->assertJsonPath('status', 400);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->refresh()->provision_data);
        Queue::assertNotPushed(ConfirmDownstreamLifecycleJob::class);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);
    }

    /**
     * 只有通用 REST 传输、没有具名契约的上游（如 KangHostx 类驱动）：
     * 经只读探测确认 put 是真实传输后，暂停/恢复仍走通用回退并正常收口。
     */
    #[Test]
    public function generic_rest_runtime_still_suspends_via_fallback_after_probe(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture(new FakeGenericRestDriver);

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
        // 先是一次只读探测（确认通用 REST 真实可用），然后才是暂停下发
        $this->assertSame([['get', '/v1/hosts/321'], ['put', '/v1/hosts/321/module/suspend']], $driver->calls);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);
    }

    /**
     * 上游同步抛「明确未下发/不支持」类业务异常：不是结果未知——清除待确认
     * 标记、回报真实原因（400）、不派发复核 Job；之后允许修正重试。
     */
    #[Test]
    public function definitive_unsupported_exception_clears_pending_and_reports_reason(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'definitive_reject';
        $payload = ['id' => (int) $service->id, 'func' => 'suspend'];

        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '上游明确说明未下发：主控不支持该操作');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['suspend', 321]], $driver->calls);
        Queue::assertNotPushed(ConfirmDownstreamLifecycleJob::class);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);

        // 明确拒绝后允许修正重试（此时才再次下发）
        $driver->mode = 'immediate';
        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 200);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->refresh()->status);
        $this->assertCount(2, $driver->calls);
    }

    /**
     * 删除已受理且只读详情明确「实例不存在」（HTTP 404 / confirmsMissingInstance 类）：
     * 收口为 CANCELLED、清理标记、推送 terminate，绝不重发删除。
     */
    #[Test]
    public function terminate_is_confirmed_when_detail_read_reports_missing_instance(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'terminate_then_missing';

        $this->postJson('/api/v2/zjmf/host/cancel', [
            'id' => (int) $service->id,
            'type' => 'Immediate',
            'reason' => '下游立即删除',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '已删除');
        $service->refresh();
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
        $this->assertSame('下游立即删除', (string) $service->suspended_reason);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['terminate', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);
    }

    /**
     * 待确认删除 + 复核只读详情明确缺失实例：同样收口为 CANCELLED，不重发删除；
     * 网络异常仍保留标记继续退避。
     */
    #[Test]
    public function recheck_confirms_terminated_instance_on_missing_detail_but_keeps_pending_on_network_error(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'timeout';
        $payload = ['id' => (int) $service->id, 'type' => 'Immediate', 'reason' => '首次删除'];

        $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400);
        $service->refresh();
        $this->assertArrayHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['terminate', 321]], $driver->calls);

        // 复核时详情明确缺失实例 → 收口 CANCELLED，不重发删除
        $driver->mode = 'immediate';
        $driver->detailMissing = true;
        $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 200);
        $service->refresh();
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
        $this->assertSame('首次删除', (string) $service->suspended_reason);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['terminate', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);

        // 对照：详情读取是网络/超时类异常 → 结果未知，标记保留，不收口
        [, $service2, $driver2, $headers2] = $this->makeBoundFixture();
        $driver2->mode = 'timeout';
        $payload2 = ['id' => (int) $service2->id, 'type' => 'Immediate', 'reason' => '再次删除'];
        $this->postJson('/api/v2/zjmf/host/cancel', $payload2, $headers2)
            ->assertOk()
            ->assertJsonPath('status', 400);
        $driver2->mode = 'immediate';
        $driver2->detailNetworkError = true;
        $this->postJson('/api/v2/zjmf/host/cancel', $payload2, $headers2)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '无法确认实例状态，请稍后复查');
        $service2->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service2->status);
        $this->assertArrayHasKey('zjmf_pending_lifecycle', (array) $service2->provision_data);
        $this->assertSame([['terminate', 321]], $driver2->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);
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
     * 无待确认标记、主控详情明确「已删除/已被删除」：terminate 直接收口 CANCELLED，
     * 不重发删除；重复请求幂等且不重复推送。
     */
    #[Test]
    public function terminate_without_pending_confirms_missing_instance_variants(): void
    {
        foreach (['云主机已删除', '实例已被删除'] as $message) {
            Queue::fake();
            [$user, $service, $driver, $headers] = $this->makeBoundFixture();
            $driver->detailMissing = true;
            $driver->detailMissingMessage = $message;
            $payload = ['id' => (int) $service->id, 'type' => 'Immediate', 'reason' => '下游删除'];

            $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
                ->assertOk()
                ->assertJsonPath('status', 200)
                ->assertJsonPath('msg', '已删除');
            $service->refresh();
            $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
            $this->assertSame('下游删除', (string) $service->suspended_reason);
            $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
            $this->assertSame([], $driver->calls);
            Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);

            // 重复删除按现实状态幂等成功，不重复推送
            $this->postJson('/api/v2/zjmf/host/cancel', $payload, $headers)
                ->assertOk()
                ->assertJsonPath('status', 200);
            Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);
        }
    }

    /**
     * 无待确认标记但详情读取是网络/5xx 等模糊失败：terminate 保持 400 且不改本地；
     * 暂停/恢复也不能把「实例缺失」当成功。
     */
    #[Test]
    public function terminate_without_pending_keeps_state_on_network_or_server_error(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->detailNetworkError = true;
        $this->postJson('/api/v2/zjmf/host/cancel', [
            'id' => (int) $service->id,
            'type' => 'Immediate',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '无法确认实例状态，请稍后复查');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([], $driver->calls);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);
        Queue::assertNotPushed(ConfirmDownstreamLifecycleJob::class);

        // 模糊 5xx 文本同样按未知处理，不得误判为已删除
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->detailThrowMessage = '服务器内部错误（HTTP 500）';
        $this->postJson('/api/v2/zjmf/host/cancel', [
            'id' => (int) $service->id,
            'type' => 'Immediate',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);

        // 暂停遇到实例缺失：明确失败，不得当成功
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->detailMissing = true;
        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控返回实例不存在或已被删除');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);
    }

    /**
     * 下发异常文本含「服务器内部错误」：属于结果未知（不是确定性拒绝），
     * 必须保留 pending、派发复核且不重发。
     */
    #[Test]
    public function server_error_text_keeps_pending_and_dispatches_recheck(): void
    {
        Queue::fake();
        [$user, $service, $driver, $headers] = $this->makeBoundFixture();
        $driver->mode = 'server_error';
        $payload = ['id' => (int) $service->id, 'func' => 'suspend', 'reason' => '维护'];

        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控操作结果待确认，请稍后查询原实例');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertArrayHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['suspend', 321]], $driver->calls);
        Queue::assertPushed(ConfirmDownstreamLifecycleJob::class, 1);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);

        // 主控实际完成后重试：只读确认收口，仍不重复下发
        $driver->mode = 'immediate';
        $driver->state = 'Suspended';
        $this->postJson('/api/v2/zjmf/provision/default', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 200);
        $service->refresh();
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertSame([['suspend', 321]], $driver->calls);
        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, 1);
    }

    /**
     * 通用 REST 能力探测遇网络/鉴权失败：文案不得断言「未提供」，
     * 应明确「无法确认」，且不落 pending、不派发复核。
     */
    #[Test]
    public function capability_probe_network_failure_reports_cannot_confirm_without_marker(): void
    {
        Queue::fake();
        $driver = new FakePlaceholderRestDriver;
        $driver->probeErrorMessage = '网络连接超时';
        [$user, $service, , $headers] = $this->makeBoundFixture($driver);

        $this->postJson('/api/v2/zjmf/provision/default', [
            'id' => (int) $service->id,
            'func' => 'suspend',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '无法确认主控是否支持该操作，请稍后重试');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', (array) $service->provision_data);
        $this->assertNotContains('put', array_column($driver->calls, 0));
        Queue::assertNotPushed(ConfirmDownstreamLifecycleJob::class);
        Queue::assertNotPushed(PushServiceToZjmfDownstreamJob::class);
    }

    /**
     * @return array{0:User,1:Service,2:FakeLifecycleDriver|FakePlaceholderRestDriver|FakeGenericRestDriver,3:array<string,string>}
     */
    private function makeBoundFixture(FakeLifecycleDriver|FakePlaceholderRestDriver|FakeGenericRestDriver $driver = new FakeLifecycleDriver): array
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

    /** immediate | delayed | timeout | reject | verify | terminate_then_missing | definitive_reject */
    public string $mode = 'immediate';

    public bool $detailMissing = false;

    public string $detailMissingMessage = '云主机不存在';

    public bool $detailNetworkError = false;

    public ?string $detailThrowMessage = null;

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
        if ($this->detailMissing) {
            throw new RuntimeException($this->detailMissingMessage);
        }
        if ($this->detailNetworkError) {
            throw new RuntimeException('网络连接超时');
        }
        if ($this->detailThrowMessage !== null) {
            throw new RuntimeException($this->detailThrowMessage);
        }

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

        if ($this->mode === 'terminate_then_missing') {
            // 删除受理成功，但随后的只读详情明确「实例不存在」。
            if ($action === 'terminate') {
                $this->detailMissing = true;
            }

            return ['status' => 200, 'msg' => '删除成功'];
        }
        if ($this->mode === 'timeout') {
            throw new RuntimeException('模拟主控响应丢失');
        }
        if ($this->mode === 'reject') {
            return ['status' => 403, 'msg' => '主控拒绝'];
        }
        if ($this->mode === 'definitive_reject') {
            throw new BusinessException('上游明确说明未下发：主控不支持该操作');
        }
        if ($this->mode === 'server_error') {
            throw new BusinessException('服务器内部错误（HTTP 500）');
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

/**
 * 高层协议上游模拟：get/put 为占位实现（同步抛「不支持」），类似 TuraOpenApi。
 */
final class FakePlaceholderRestDriver implements ProvidesConsoleRuntime, UpstreamDriver
{
    /** @var list<array<int, string|int>> */
    public array $calls = [];

    public string $state = 'Active';

    public ?string $probeErrorMessage = null;

    public function key(): string
    {
        return 'demo_servers';
    }

    public function label(): string
    {
        return 'Fake Placeholder REST Driver';
    }

    public function capabilities(): array
    {
        return [ProvidesConsoleRuntime::class];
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
        return 'fake-placeholder-jwt';
    }

    public function getHostDetail(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        $this->calls[] = ['detail', $hostId];

        return [
            'status' => 200,
            'data' => ['host' => ['id' => $hostId, 'domainstatus' => $this->state]],
        ];
    }

    public function get(Supplier $supplier, string $uri, ?string $jwt = null, array $query = [], array $headers = []): array
    {
        $this->calls[] = ['get', $uri];
        if ($this->probeErrorMessage !== null) {
            throw new RuntimeException($this->probeErrorMessage);
        }

        throw new BusinessException('当前上游链路不支持该操作（高层协议，不走通用 REST）');
    }

    public function put(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
    {
        $this->calls[] = ['put', $uri];

        throw new BusinessException('当前上游链路不支持该操作（高层协议，不走通用 REST）');
    }
}

/**
 * 仅通用 REST 传输的上游模拟（无具名契约，类似 KangHostx 类驱动）。
 */
final class FakeGenericRestDriver implements ProvidesConsoleRuntime, UpstreamDriver
{
    /** @var list<array{0:string,1:string}> */
    public array $calls = [];

    public string $state = 'Active';

    public function key(): string
    {
        return 'demo_servers';
    }

    public function label(): string
    {
        return 'Fake Generic REST Driver';
    }

    public function capabilities(): array
    {
        return [ProvidesConsoleRuntime::class];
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
        return 'fake-generic-jwt';
    }

    public function getHostDetail(Supplier $supplier, int $hostId, ?string $jwt = null): array
    {
        return [
            'status' => 200,
            'data' => ['host' => ['id' => $hostId, 'domainstatus' => $this->state]],
        ];
    }

    public function get(Supplier $supplier, string $uri, ?string $jwt = null, array $query = [], array $headers = []): array
    {
        $this->calls[] = ['get', $uri];

        return $this->getHostDetail($supplier, $this->hostIdFromUri($uri), $jwt);
    }

    public function put(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
    {
        $this->calls[] = ['put', $uri];
        if (str_contains($uri, '/module/suspend')) {
            $this->state = 'Suspended';
        }
        if (str_contains($uri, '/module/unsuspend')) {
            $this->state = 'Active';
        }

        return ['status' => 200, 'msg' => 'ok'];
    }

    private function hostIdFromUri(string $uri): int
    {
        preg_match('/\/v1\/hosts\/(\d+)/', $uri, $matches);

        return (int) ($matches[1] ?? 0);
    }
}
