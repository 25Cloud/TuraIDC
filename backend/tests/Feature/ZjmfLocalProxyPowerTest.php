<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\ServiceUpstreamBinding;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\ZjmfUpstream\LocalProxyPowerService;
use App\Services\ZjmfUpstream\LocalProxyRuntime;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class ZjmfLocalProxyPowerTest extends ZjmfLocalProxyTestCase
{
    private const CLOUD_HOST = 'https://cloud.example.test/v1/clouds/88/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.zjmf_upstream.local_control_enabled' => true]);
    }

    #[DataProvider('nativePowerActions')]
    public function test_native_power_forms_submit_once_to_bound_controller(string $action, string $endpoint, string $pending): void
    {
        Http::fake([self::CLOUD_HOST.$endpoint => Http::response(['status' => 'success'])]);
        $service = $this->activeLocalHost();
        $result = $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/'.$action, [
            'id' => '36',
            'client_operate_password' => 'fixture-only',
            'remember_operate_password' => '0',
            'host_uid' => 'fixture-host',
            'product_uid' => 'fixture-product',
            'config_version' => '1',
            '_trace_id' => str_repeat('a', 64),
            '_idempotency_key' => str_repeat('b', 64),
        ], $this->login())->assertOk()->json();

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('指令已提交', $result['msg']);
        $this->assertSame(['power_status' => 'operating'], $result['data']);
        $commands = Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/v1/clouds/'));
        $this->assertCount(1, $commands);
        [$command] = $commands->first();
        $this->assertSame(self::CLOUD_HOST.$endpoint, $command->url());
        $this->assertSame([], $command->data());
        $this->assertSame($pending, $service->refresh()->provision_data['runtime_status']);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
    }

    public static function nativePowerActions(): array
    {
        return [
            '开机' => ['on', 'on', 'starting'],
            '关机' => ['off', 'off', 'stopping'],
            '重启' => ['reboot', 'reboot', 'rebooting'],
            '强制关机' => ['hard_off', 'hardoff', 'stopping'],
            '强制重启' => ['hard_reboot', 'hard_reboot', 'rebooting'],
        ];
    }

    public function test_repeat_reboot_reuses_receipt_without_touching_pending_snapshot_or_sending_another_command(): void
    {
        Http::fake([self::CLOUD_HOST.'reboot' => Http::response(['status' => 'success'])]);
        $host = $this->activeLocalHost();
        $url = self::CONSOLE.'/mf_cloud/'.$host->id.'/reboot';
        $auth = $this->login();
        $form = ['_idempotency_key' => 'original'];
        $result = $this->post($url, $form, $auth)->assertJsonPath('status', 200)->json();
        $snapshot = $host->refresh()->provision_data;
        $this->post($url, $form, $auth)->assertExactJson($result);
        $this->assertSame($snapshot, $host->refresh()->provision_data);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->url() === self::CLOUD_HOST.'reboot'));
    }

    public function test_power_commands_and_native_polling_do_not_reuse_stale_power_state(): void
    {
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $states = Http::sequence();
        foreach (['on', 'task', 'wait_reboot', 'off'] as $state) {
            $states->push(['id' => 88, 'status' => $state, 'node_id' => 1, 'kvmid' => 'fixture-only']);
        }
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            rtrim(self::CLOUD_HOST, '/') => $states,
            self::CLOUD_HOST.'off' => Http::response(['status' => 'success']),
        ]);
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'on');
        $this->post($path.'/off', [], $auth)->assertJsonPath('status', 200);
        foreach (['operating', 'operating', 'off'] as $expected) {
            $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', $expected)
                ->assertJsonPath('data.domainstatus', 'Active');
            $this->travel(6)->seconds();
        }
        $this->assertSame('off', $service->refresh()->provision_data['runtime_status']);
        $this->assertTrue(app(ServiceTransformService::class)->canExecuteConsoleActions($service));
        Http::assertSequencesAreEmpty();
    }

    public function test_transient_status_failure_after_reboot_keeps_polling_without_replaying_command(): void
    {
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            self::CLOUD_HOST.'reboot' => Http::sequence()->push(['status' => 'success']),
            rtrim(self::CLOUD_HOST, '/') => Http::sequence()
                ->pushFailedConnection()
                ->push(['id' => 89, 'status' => 'on'])
                ->push(['id' => 88, 'status' => 'on']),
        ]);
        $this->post($path.'/reboot', [], $auth)->assertJsonPath('data.power_status', 'operating');
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'operating');
        $this->travel(6)->seconds();
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'pending');
        $this->assertSame('rebooting', $service->refresh()->provision_data['runtime_status']);
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'on');
        $this->assertSame('on', $service->refresh()->provision_data['runtime_status']);
        Http::assertSequencesAreEmpty();
    }

    public function test_reboot_poll_converges_without_using_display_cache_or_touching_connection_data(): void
    {
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $states = Http::sequence();
        foreach (['on', 'on', 'off', 'running'] as $state) {
            $states->push(['id' => 88, 'status' => $state]);
        }
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            rtrim(self::CLOUD_HOST, '/') => $states,
            self::CLOUD_HOST.'reboot' => Http::response(['status' => 'success']),
        ]);

        $this->post($path.'/reboot', [], $auth)->assertJsonPath('status', 200);
        $service->refresh();
        $before = $service->provision_data;
        $connections = $service->connectionSnapshots()->get()->map->getRawOriginal()->all();
        $this->assertSame('rebooting', $before['runtime_status']);
        $this->assertSame('on', app(LocalProxyRuntime::class)->snapshot($service)['power']['status']);
        $this->assertSame($before, $service->refresh()->provision_data);

        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'operating');
        $this->assertFalse(app(ServiceTransformService::class)->canExecuteConsoleActions($service->refresh()));
        $this->travel(6)->seconds();
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'operating');
        $this->assertSame('rebooting', $service->refresh()->provision_data['runtime_status']);
        $this->travel(6)->seconds();
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'on')
            ->assertJsonPath('data.domainstatus', 'Active');
        $this->assertSame(array_replace($before, ['runtime_status' => 'on', 'runtime_description' => '已开机']),
            $service->refresh()->provision_data);
        $this->assertSame($connections, $service->connectionSnapshots()->get()->map->getRawOriginal()->all());
        $this->assertTrue(app(ServiceTransformService::class)->canExecuteConsoleActions($service));
        Http::assertSequencesAreEmpty();
    }

    #[DataProvider('concurrentPowerChanges')]
    public function test_old_poll_cannot_overwrite_new_power_generation(bool $changeRevision): void
    {
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            self::CLOUD_HOST.'reboot' => Http::response(['status' => 'success']),
            rtrim(self::CLOUD_HOST, '/') => function () use ($service, $changeRevision) {
                if ($changeRevision) {
                    LocalProxyRuntime::invalidate((int) $service->id);
                } else {
                    $current = $service->fresh();
                    $current->update(['provision_data' => array_replace($current->provision_data, [
                        'last_power_action_requested_at' => now()->addSecond()->toDateTimeString(),
                    ])]);
                }

                return Http::response(['id' => 88, 'status' => 'on']);
            },
        ]);

        $this->post($path.'/reboot', [], $auth)->assertJsonPath('status', 200);
        $this->travel(6)->seconds();
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'operating');
        $this->assertSame('rebooting', $service->refresh()->provision_data['runtime_status']);
        $this->assertFalse(app(ServiceTransformService::class)->canExecuteConsoleActions($service));
    }

    public static function concurrentPowerChanges(): array
    {
        return [
            '同秒动作更新缓存世代' => [true],
            '缓存世代不变但持久动作标记已更新' => [false],
        ];
    }

    public function test_status_returning_after_rebind_cannot_release_pending_reboot(): void
    {
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            self::CLOUD_HOST.'reboot' => Http::response(['status' => 'success']),
            rtrim(self::CLOUD_HOST, '/') => function () use ($service) {
                ServiceUpstreamBinding::query()->where('service_id', $service->id)->update(['upstream_service_id' => '89']);

                return Http::response(['id' => 88, 'status' => 'on']);
            },
        ]);

        $this->post($path.'/reboot', [], $auth)->assertJsonPath('status', 200);
        $this->travel(6)->seconds();
        $this->getJson($path.'/status', $auth)->assertJsonPath('data.status', 'operating');
        $this->assertSame('rebooting', $service->refresh()->provision_data['runtime_status']);
        $this->assertFalse(app(ServiceTransformService::class)->canExecuteConsoleActions($service));
    }

    public function test_controller_explicit_rejection_releases_claim_and_same_key_can_retry(): void
    {
        $endpoint = self::CLOUD_HOST.'reboot';
        Http::fake([$endpoint => Http::sequence()
            ->push(['status' => 'error', 'msg' => 'fixture-internal-error'])
            ->push(['status' => 'success'])]);
        $service = $this->activeLocalHost();
        $state = $service->provision_data;

        $result = app(LocalProxyPowerService::class)->execute($this->buyer, (int) $service->id, 'reboot', 'retry-explicit');

        $this->assertSame(['status' => 400, 'msg' => '主控明确拒绝电源指令，未执行', 'data' => []], $result);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === $endpoint));
        $this->assertSame($state, $service->refresh()->provision_data);
        $this->assertDatabaseMissing('zjmf_local_control_requests', ['action' => 'reboot', 'service_id' => $service->id]);

        $retry = app(LocalProxyPowerService::class)->execute($this->buyer, (int) $service->id, 'reboot', 'retry-explicit');
        $this->assertSame(200, $retry['status']);
        $this->assertStringContainsString('指令已提交', $retry['msg']);
        $this->assertSame(['power_status' => 'operating'], $retry['data']);
        $this->assertCount(2, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === $endpoint));
        $this->assertSame('rebooting', $service->refresh()->provision_data['runtime_status']);
    }

    public function test_unknown_outbound_result_keeps_claim_and_same_key_stays_409_without_replay(): void
    {
        $endpoint = self::CLOUD_HOST.'reboot';
        Http::fake([$endpoint => Http::sequence()
            ->pushFailedConnection()
            ->push(['status' => 'success'])]);
        $service = $this->activeLocalHost();
        $before = $service->provision_data;

        $result = app(LocalProxyPowerService::class)->execute($this->buyer, (int) $service->id, 'reboot', 'unknown-key');
        $this->assertSame(409, $result['status']);
        $this->assertStringContainsString('勿重复提交', $result['msg']);
        $this->assertSame($before, $service->refresh()->provision_data);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === $endpoint));

        $replay = app(LocalProxyPowerService::class)->execute($this->buyer, (int) $service->id, 'reboot', 'unknown-key');
        $this->assertSame(409, $replay['status']);
        $this->assertStringContainsString('待核实', $replay['msg']);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === $endpoint));
        $this->assertDatabaseHas('zjmf_local_control_requests', ['action' => 'reboot', 'service_id' => $service->id, 'receipt' => null]);
    }

    public function test_rapid_different_key_same_action_is_blocked_without_second_outbound(): void
    {
        $service = $this->activeLocalHost();
        $endpoint = self::CLOUD_HOST.'reboot';
        Http::fake([$endpoint => Http::response(['status' => 'success'])]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            $endpoint => Http::response(['status' => 'success']),
        ]);
        $auth = $this->login();
        $url = self::CONSOLE.'/mf_cloud/'.$service->id.'/reboot';
        $this->post($url, ['_idempotency_key' => 'first'], $auth)->assertJsonPath('status', 200);
        $result = $this->post($url, ['_idempotency_key' => 'second'], $auth)->assertOk()->json();
        $this->assertSame(409, $result['status']);
        $this->assertStringContainsString('短时间内', $result['msg']);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === $endpoint));
    }

    public function test_power_denies_disabled_management_or_control_and_invalid_access_before_contacting_controller(): void
    {
        $service = $this->activeLocalHost();
        $id = (int) $service->id;
        $requests = Http::recorded()->count();
        $other = User::factory()->create();
        $allowed = 'services.zjmf_upstream.local_products';
        $products = [$this->buyer->id => [$this->product->id], $other->id => [$this->product->id]];
        config([$allowed => json_encode($products), 'services.zjmf_upstream.local_management_enabled' => false]);
        $this->assertDenied($this->buyer, $id, 'on', '暂未开放本地代理主机管理');

        config([
            'services.zjmf_upstream.local_management_enabled' => true,
            'services.zjmf_upstream.local_control_enabled' => false,
        ]);
        $this->assertDenied($this->buyer, $id, 'on');

        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $this->assertDenied($this->buyer, $id, 'status', '不支持的电源动作');
        $this->assertDenied($other, $id, 'on', '主机不存在或原购买绑定不一致');

        config([$allowed => json_encode([$this->buyer->id => [$this->product->id + 1]])]);
        $this->assertDenied($this->buyer, $id, 'on', '主机不存在或原购买绑定不一致');
        config([$allowed => json_encode($products)]);

        $service->order()->update(['status' => OrderStatus::PROCESSING]);
        $this->assertDenied($this->buyer, $id, 'on', '当前实例状态不支持该操作');
        $service->order()->update(['status' => OrderStatus::COMPLETED]);
        $service->update(['status' => ServiceStatus::SUSPENDED]);
        $this->assertDenied($this->buyer, $id, 'on', '当前实例状态不支持该操作');
        $service->update(['status' => ServiceStatus::ACTIVE]);

        $binding = ZjmfUpstreamBinding::query()->where('service_id', $id)->sole();
        $binding->update(['payload' => ['identity' => 'mismatched'] + $binding->payload]);
        $this->assertDenied($this->buyer, $id, 'on', '主机不存在或原购买绑定不一致');
        $this->assertCount($requests, Http::recorded());
    }

    private function assertDenied(User $user, int $id, string $action, ?string $message = null): void
    {
        try {
            app(LocalProxyPowerService::class)->execute($user, $id, $action);
            $this->fail('电源指令本应在主控调用前被拒绝');
        } catch (BusinessException $exception) {
            if ($message !== null) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }
}
