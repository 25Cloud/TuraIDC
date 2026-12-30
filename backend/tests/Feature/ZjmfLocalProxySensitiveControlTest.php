<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Jobs\ConfirmLocalProxyPasswordResetJob;
use App\Models\ServiceUpstreamBinding;
use App\Models\SupplierPluginBinding;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\ClientServiceConsole\ServiceVncService;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\ZjmfUpstream\LocalProxySnapshot;
use App\Services\ZjmfUpstream\LocalProxySystemService;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use App\Services\ZjmfUpstream\V10CloudOptions;
use App\Services\ZjmfUpstream\V10ProductOptions;
use App\Support\CacheKey;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

final class ZjmfLocalProxySensitiveControlTest extends ZjmfLocalProxyTestCase
{
    private const LEGACY = 'https://cloud.example.test/v1/clouds/88/';

    private const PASSWORD = 'Fixture-Reset9!';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.zjmf_upstream.local_control_enabled' => true,
            'app.url' => 'https://api.example.test',
            'app.client_console_url' => 'https://console.example.test',
            'app.admin_url' => 'https://admin.example.test',
            'cache.stores.redis_volatile.driver' => 'array',
            'idc.vnc_relay.path' => '/ws/vnc',
        ]);
        Cache::purge('redis_volatile');
    }

    public function test_vnc_returns_only_origin_bound_short_relay_token_and_handshake_password(): void
    {
        $socket = 'wss://desktop.example.test/websockify?session=fixture-ticket';
        Http::fake([self::LEGACY.'vnc' => Http::response([
            'vnc_url' => $socket,
            'vnc_pass' => 'fixture-VNC~1',
            'password' => 'fixture-system-password',
            'raw' => ['should_not_leak' => 'fixture-upstream-ticket'],
        ])]);
        $service = $this->activeLocalHost();
        app(ServiceTransformService::class)->cacheSubmittedPasswordForService($service, 'fixture-system-password', 'root');
        $response = $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/vnc', [
            'id' => (string) ($service->id + 1),
            'client_operate_password' => 'fixture-finance-password',
            'client_operate_methods' => 'doGetVncUrl',
            'remember_operate_password' => '0',
            'more' => '1', 'action' => 'off', 'downstream_url' => 'https://forged.example.test',
        ], $this->login())->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('status', 200)->assertJsonPath('data.vnc_pass', 'fixture-VNC~1');

        $url = $response->json('data.vnc_url');
        $this->assertIsString($url);
        $this->assertStringStartsWith('wss://api.example.test:443/ws/vnc?', $url);
        $this->assertSame(['vnc_url', 'vnc_pass'], array_keys($response->json('data')));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['token'], array_keys($query));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{48}\z/', $query['token']);
        $response->assertDontSee('desktop.example.test', false)->assertDontSee('fixture-upstream-ticket', false)
            ->assertDontSee('fixture-system-password', false)->assertDontSee('fixture-finance-password', false);
        $ticket = app(ServiceVncService::class)->previewVncToken($query['token']);
        $this->assertSame((int) $service->id, $ticket['service_id']);
        $this->assertSame('desktop.example.test', $ticket['host']);
        $this->assertSame('websockify?session=fixture-ticket', $ticket['path']);
        $this->assertSame('https://finance.example.test', $ticket['allowed_origin']);
        $this->assertSame('relay', $ticket['token_scope']);
        $this->assertArrayNotHasKey('password', $ticket);
        $this->assertArrayNotHasKey('username', $ticket);
        $this->travel(61)->seconds();
        $this->assertFalse(Cache::store('redis_volatile')->has(CacheKey::vncToken($query['token'])));
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/vnc')));
    }

    public function test_vnc_and_sensitive_controls_reject_unsafe_data_disabled_switch_and_cross_user(): void
    {
        Http::fake([self::LEGACY.'vnc' => Http::response([
            'vnc_url' => 'wss://desktop.example.test/websockify?password=fixture-secret',
        ])]);
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        $this->post($path.'/vnc', ['more' => '0'], $auth)->assertJsonPath('status', 400)->assertJsonPath('msg', 'VNC 表单参数无效');
        $this->post($path.'/vnc', [], $auth)->assertJsonPath('status', 400)->assertJsonPath('data', [])->assertDontSee('fixture-secret');
        config(['services.zjmf_upstream.local_control_enabled' => false]);
        foreach ([
            [$path.'/vnc', []], [$path.'/reset_password', ['password' => self::PASSWORD]],
            [$path.'/rescue', ['type' => '1', 'password' => self::PASSWORD]], [$path.'/rescue_exit', []],
        ] as [$url, $data]) {
            $this->post($url, $data, $auth)->assertJsonPath('status', 400)->assertJsonPath('msg', '暂未开放本地代理主机控制');
        }
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $service->update(['status' => ServiceStatus::SUSPENDED]);
        $this->post($path.'/reset_password', ['password' => self::PASSWORD], $auth)
            ->assertJsonPath('status', 400)->assertJsonPath('msg', '当前实例状态不支持该操作');
        $this->post($path.'/rescue', ['type' => '1', 'password' => self::PASSWORD], $auth)->assertJsonPath('status', 400);
        $service->update(['status' => ServiceStatus::ACTIVE]);
        foreach (['', 'short1!', str_repeat('长', 101), "Line1!Pass\n"] as $bad) {
            $this->post($path.'/reset_password', ['password' => $bad], $auth)->assertJsonPath('status', 400);
        }
        foreach ([
            ['password' => self::PASSWORD, 'code' => '123'], ['password' => self::PASSWORD, 'client_operate_password' => 'x'],
            ['type' => '3', 'password' => self::PASSWORD], ['type' => '1', 'password' => ''],
            ['password' => self::PASSWORD, 'system' => 'windows'],
        ] as $bad) {
            $this->post($path.'/rescue', $bad, $auth)->assertJsonPath('status', 400);
        }
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/vnc')));
    }

    public function test_reset_password_sync_encrypts_only_connection_secret_and_never_logs_or_returns_plaintext(): void
    {
        Http::fake([self::LEGACY.'password' => Http::response(['status' => 'success', 'msg' => self::PASSWORD])]);
        $service = $this->activeLocalHost();
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logs): void {
            $logs[] = $message->message.' '.json_encode($message->context, JSON_UNESCAPED_UNICODE);
        });
        Queue::fake([ConfirmLocalProxyPasswordResetJob::class]);
        $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/reset_password', [
            'password' => self::PASSWORD, 'code' => '', 'client_operate_password' => '',
            'client_operate_methods' => 'rePassSub', 'remember_operate_password' => '0',
            '_idempotency_key' => 'reset-sync-key',
        ], $this->login())->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '重置密码指令已提交')->assertJsonPath('data', ['power_status' => 'operating'])
            ->assertDontSee(self::PASSWORD);
        $payload = [];
        parse_str(Http::recorded(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::LEGACY.'password')->sole()[0]->body(), $payload);
        $this->assertSame(['password' => self::PASSWORD], $payload);
        $state = $service->refresh()->provision_data;
        $this->assertSame(self::PASSWORD, app(ServiceTransformService::class)->readCachedConnection($state)['password']);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($state, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($service->connectionSnapshots()->get()->map->getRawOriginal()->all(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(self::PASSWORD, implode("\n", $logs));
        Queue::assertNotPushed(ConfirmLocalProxyPasswordResetJob::class);
    }

    public function test_async_reset_202_only_caches_after_hmac_verified_read_job_and_unknown_replay_does_not_send_again(): void
    {
        $service = $this->activeLocalHost();
        config(['queue.default' => 'database']);
        Queue::fake([ConfirmLocalProxyPasswordResetJob::class]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            self::LEGACY.'password' => Http::sequence()
                ->push(['request' => 'queued'], 202)
                ->push(['status' => 'success']),
            rtrim(self::LEGACY, '/') => Http::sequence()
                ->push(['id' => 88, 'status' => 'on', 'rootpassword' => 'old-password'])
                ->push(['id' => 88, 'status' => 'on', 'rootpassword' => self::PASSWORD]),
        ]);
        $before = $service->refresh()->provision_data;
        $auth = $this->login();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id.'/reset_password';
        $this->post($path, ['password' => self::PASSWORD, '_idempotency_key' => 'async-key'], $auth)
            ->assertJsonPath('status', 200)->assertJsonPath('msg', '重置密码指令已提交')
            ->assertJsonPath('data', ['power_status' => 'operating']);
        $this->assertSame($before, $service->refresh()->provision_data);
        $job = Queue::pushed(ConfirmLocalProxyPasswordResetJob::class)->sole();
        $this->assertNotSame('', $job->requestId);
        $this->assertStringNotContainsString(self::PASSWORD, serialize($job));
        // 延迟只读回查同一主机精确密码后才加密缓存，不覆盖其它字段。
        $system = app(LocalProxySystemService::class);
        $this->assertTrue($system->recheckPassword($this->buyer->id, (int) $service->id, $job->requestId));
        $state = $service->refresh()->provision_data;
        $this->assertSame(self::PASSWORD, app(ServiceTransformService::class)->readCachedConnection($state)['password']);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($state, JSON_THROW_ON_ERROR));

        // 已受理结果的同键重放只返回原固定回执，不再次出站或回查。
        $this->post($path, ['password' => self::PASSWORD, '_idempotency_key' => 'async-key'], $auth)
            ->assertJsonPath('status', 200)->assertJsonPath('msg', '重置密码指令已提交');
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::LEGACY.'password'));
    }

    public function test_reinstall_is_conservative_single_image_with_port_and_no_password_leak(): void
    {
        $newPassword = 'New-Reinstall9!';
        Http::fake([self::LEGACY.'reinstall' => Http::response([
            'status' => 'success',
            'data' => ['password' => $newPassword, 'user' => 'root'],
        ])]);
        $options = $this->product->config_options;
        $options[0]['sub'][1]['hidden'] = 1;
        $this->product->update(['config_options' => $options]);
        $service = $this->activeLocalHost();
        $binding = ZjmfUpstreamBinding::where('service_id', $service->id)->sole();
        $payload = $binding->payload;
        $cloud = new V10CloudOptions($this->product, app(V10ProductOptions::class)->definitions($this->product));
        [$snapshotPayload] = app(LocalProxySnapshot::class)->build($cloud, $this->buyer);
        $images = $snapshotPayload['image'] ?? [];
        $this->assertNotEmpty($images);
        $form = [
            'image_id' => (string) $images[0]['id'], 'port' => '22',
            'config_version' => (string) ($payload['snapshot']['config_version'] ?? ''),
            'product_uid' => (string) ($payload['snapshot']['product_uid'] ?? ''),
            'format_data_disk' => '0', 'app_preset_id' => '', 'ssh_key_id' => '',
            'password' => '', 'code' => '', 'client_operate_password' => '',
            '_idempotency_key' => 'reinstall-key', 'host_uid' => 'fixture-host',
        ];
        foreach ([
            ['format_data_disk' => '1'], ['ssh_key_id' => '9'], ['app_preset_id' => '2'],
            ['port' => '0'], ['port' => '65536'], ['image_id' => '999999'],
            ['image_id' => ['1']], ['code' => '1234'], ['password' => 'short'],
        ] as $invalid) {
            $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/reinstall', $invalid + $form, $this->login())
                ->assertJsonPath('status', 400)->assertDontSee($newPassword);
        }
        $this->assertCount(0, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/reinstall')));
        $response = $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/reinstall', $form, $this->login())
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('msg', '重装系统指令已提交')
            ->assertJsonPath('data', [])->assertDontSee($newPassword);
        $requests = Http::recorded(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::LEGACY.'reinstall');
        $this->assertCount(1, $requests);
        parse_str($requests->first()[0]->body(), $sent);
        $this->assertSame('7', $sent['os']);
        $this->assertSame('22', $sent['port']);
        $this->assertSame('0', $sent['format_data_disk']);
        $this->assertArrayNotHasKey('password', $sent);
        $state = $service->refresh()->provision_data;
        $this->assertSame($newPassword, app(ServiceTransformService::class)->readCachedConnection($state)['password']);
        $this->assertSame('root', app(ServiceTransformService::class)->readCachedConnection($state)['username']);
        $this->assertSame(22, app(ServiceTransformService::class)->readCachedConnection($state)['port']);
        $this->assertStringNotContainsString($newPassword, json_encode($state, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($newPassword, $response->getContent());
    }

    public function test_legacy_reinstall_without_receipt_password_updates_port_username_invalidates_old_password_and_recovers_by_read_only_sync(): void
    {
        $newPassword = 'Generated-Reinstall9!';
        $oldPassword = 'Old-Original9!';
        $options = $this->product->config_options;
        $options[0]['sub'][1]['hidden'] = 1;
        $this->product->update(['config_options' => $options]);
        $service = $this->activeLocalHost();
        app(ServiceTransformService::class)->cacheSubmittedPasswordForService($service, $oldPassword, 'olduser', 22);
        $state = $service->refresh()->provision_data;
        $state['nat_remote_port'] = 33333;
        $service->forceFill(['provision_data' => $state])->save();
        $binding = ZjmfUpstreamBinding::where('service_id', $service->id)->sole();
        $cloud = new V10CloudOptions($this->product, app(V10ProductOptions::class)->definitions($this->product));
        [$snapshotPayload] = app(LocalProxySnapshot::class)->build($cloud, $this->buyer);
        $images = $snapshotPayload['image'];

        config(['queue.default' => 'database']);
        Queue::fake([ConfirmLocalProxyPasswordResetJob::class]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            'cloud.example.test/v1/image*' => Http::response(['data' => [['id' => 7, 'name' => 'Debian 12', 'status' => 1]]]),
            rtrim(self::LEGACY, '/').'/status' => Http::response(['id' => 88, 'status' => 'on']),
            self::LEGACY.'reinstall' => Http::response(['status' => 'success', 'data' => ['user' => 'root']]),
            rtrim(self::LEGACY, '/') => Http::response([
                'id' => 88, 'status' => 'on', 'system' => 7, 'port' => 2222,
                'osuser' => 'root', 'rootpassword' => $newPassword,
            ]),
        ]);
        $form = [
            'image_id' => (string) $images[0]['id'], 'port' => '2222',
            'config_version' => (string) ($binding->payload['snapshot']['config_version'] ?? ''),
            'product_uid' => (string) ($binding->payload['snapshot']['product_uid'] ?? ''),
            'format_data_disk' => '0', '_idempotency_key' => 'legacy-no-password',
        ];
        $response = $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/reinstall', $form, $this->login())
            ->assertOk()->assertJsonPath('status', 200)->assertDontSee($oldPassword)->assertDontSee($newPassword);
        $this->assertStringContainsString('未返回可同步的密码', (string) $response->json('msg'));
        $this->assertSame(1, Http::recorded(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::LEGACY.'reinstall')->count());
        parse_str(Http::recorded(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::LEGACY.'reinstall')->sole()[0]->body(), $sent);
        $this->assertSame('2222', $sent['port']);
        $this->assertArrayNotHasKey('password', $sent);

        $after = $service->refresh()->provision_data;
        $connection = app(ServiceTransformService::class)->readCachedConnection($after);
        $this->assertSame('', $connection['password']);
        $this->assertSame('root', $connection['username']);
        $this->assertSame(2222, $connection['port']);
        $this->assertTrue((bool) ($after['connection_password_pending'] ?? false));
        $this->assertSame(33333, (int) ($after['nat_remote_port'] ?? 0));
        $this->assertStringNotContainsString($oldPassword, json_encode($after, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($newPassword, json_encode($after, JSON_THROW_ON_ERROR));
        $job = Queue::pushed(ConfirmLocalProxyPasswordResetJob::class)->sole();
        $this->assertNotSame('', $job->requestId);

        $system = app(LocalProxySystemService::class);
        $this->assertTrue($system->recheckPassword($this->buyer->id, (int) $service->id, $job->requestId));
        $recovered = $service->refresh()->provision_data;
        $this->assertSame($newPassword, app(ServiceTransformService::class)->readCachedConnection($recovered)['password']);
        $this->assertSame(2222, app(ServiceTransformService::class)->readCachedConnection($recovered)['port']);
        $this->assertFalse((bool) ($recovered['connection_password_pending'] ?? false));
        $this->assertStringNotContainsString($oldPassword, json_encode($recovered, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($newPassword, json_encode($recovered, JSON_THROW_ON_ERROR));
        $this->assertSame(33333, (int) ($recovered['nat_remote_port'] ?? 0));
    }

    public function test_dcims_reinstall_actual_shape_with_requested_password_and_port_caches_verified_connection(): void
    {
        $newPassword = 'Dcims-New9!';
        $oldPassword = 'Dcims-Old9!';
        $options = $this->product->config_options;
        $options[0]['sub'][1]['hidden'] = 1;
        $this->product->update(['config_options' => $options]);
        Http::fake(['https://dcims.example.test/api/v1/server/88/reinstall' => Http::response(['status' => 200, 'msg' => 'queued'])]);
        $service = $this->activeLocalHost();
        app(ServiceTransformService::class)->cacheSubmittedPasswordForService($service, $oldPassword, 'olduser', 22);
        $account = SupplierPluginBinding::query()->findOrFail(
            ServiceUpstreamBinding::query()->where('service_id', $service->id)->sole()->supplier_plugin_binding_id
        );
        $this->assertSame($account->id, app(UpstreamBindingWriter::class)->syncSupplierBinding($account->supplier, [
            'base_url' => 'https://dcims.example.test', 'api_key' => bin2hex(random_bytes(16)),
            'provider_config' => ['api_mode' => 'dcims'],
        ]));
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://dcims.example.test/api/v1/server/88/power_status*' => Http::response(['status' => 200, 'data' => ['power_status' => 'on']]),
            'https://dcims.example.test/api/v1/server/88/tasks*' => Http::response(['status' => 200, 'data' => ['list' => []]]),
            'https://dcims.example.test/api/v1/server/88?*' => Http::response(['status' => 200, 'data' => ['id' => 88]]),
            'https://dcims.example.test/api/v1/mirror_os/enable' => Http::response([
                'status' => 200, 'data' => [
                    'group' => [['id' => 2, 'name' => 'Debian']],
                    'os' => [['id' => 27, 'name' => 'Debian 12', 'group_id' => 2]],
                ],
            ]),
            'https://dcims.example.test/api/v1/server/88/reinstall' => Http::response(['status' => 200, 'msg' => 'queued']),
        ]);
        $binding = ZjmfUpstreamBinding::where('service_id', $service->id)->sole();
        $cloud = new V10CloudOptions($this->product, app(V10ProductOptions::class)->definitions($this->product));
        [$snapshotPayload] = app(LocalProxySnapshot::class)->build($cloud, $this->buyer);
        $images = $snapshotPayload['image'];
        $form = [
            'image_id' => (string) $images[0]['id'], 'port' => '2222', 'password' => $newPassword,
            'config_version' => (string) ($binding->payload['snapshot']['config_version'] ?? ''),
            'product_uid' => (string) ($binding->payload['snapshot']['product_uid'] ?? ''),
            'format_data_disk' => '0', '_idempotency_key' => 'dcims-reinstall',
        ];
        $this->post(self::CONSOLE.'/mf_cloud/'.$service->id.'/reinstall', $form, $this->login())
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('msg', '重装系统指令已提交')
            ->assertDontSee($oldPassword)->assertDontSee($newPassword);
        $requests = Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/server/88/reinstall'));
        $this->assertCount(1, $requests);
        $sent = $requests->first()[0]->data();
        $this->assertSame(27, (int) ($sent['mirror_os_id'] ?? 0));
        $this->assertSame(2222, (int) ($sent['remote_port'] ?? 0));
        $this->assertSame($newPassword, $sent['os_password'] ?? null);
        $state = $service->refresh()->provision_data;
        $connection = app(ServiceTransformService::class)->readCachedConnection($state);
        $this->assertSame($newPassword, $connection['password']);
        $this->assertSame(2222, $connection['port']);
        $this->assertStringNotContainsString($oldPassword, json_encode($state, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($newPassword, json_encode($state, JSON_THROW_ON_ERROR));
    }

    public function test_rescue_and_exit_forward_types_password_and_empty_delete_with_fixed_replay(): void
    {
        $password = ' Aa9+&:fixture ';
        Http::fake([self::LEGACY.'rescue' => Http::sequence()
            ->push(['status' => 'success', 'msg' => $password])
            ->push(['status' => 'success', 'msg' => $password])
            ->push(['request' => 'queued'], 202)]);
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        $form = ['_idempotency_key' => 'rescue-replay', 'type' => '1', 'password' => $password,
            'client_operate_methods' => 'rescueSub', 'action' => 'rescue_exit', 'system' => 'other', 'temp_pass' => 'ignored'];
        $first = $this->post($path.'/rescue', $form, $auth)->assertOk()->assertExactJson([
            'status' => 200, 'msg' => '发起救援系统成功', 'data' => [],
        ])->json();
        $this->post($path.'/rescue', $form, $auth)->assertExactJson($first);
        $this->post($path.'/rescue', ['password' => 'other-pass'] + $form, $auth)->assertJsonPath('status', 409);
        $this->post($path.'/rescue', ['type' => '2', '_idempotency_key' => 'rescue2'] + $form, $auth)
            ->assertJsonPath('status', 200)->assertJsonPath('msg', '发起救援系统成功');
        $this->post($path.'/rescue_exit', ['_idempotency_key' => 'exit-key', 'type' => '1', 'password' => $password], $auth)
            ->assertJsonPath('status', 200)->assertJsonPath('msg', '退出救援系统发起成功');
        $commands = Http::recorded(fn (Request $r) => $r->url() === self::LEGACY.'rescue')->values();
        $this->assertCount(3, $commands);
        foreach ([0 => 1, 1 => 2] as $index => $type) {
            $this->assertSame('POST', $commands[$index][0]->method());
            parse_str($commands[$index][0]->body(), $sent);
            $this->assertSame((string) $type, (string) $sent['type']);
            $this->assertSame($password, $sent['temp_pass']);
        }
        $this->assertSame('DELETE', $commands[2][0]->method());
        $this->assertSame('', $commands[2][0]->body());
    }

    public function test_sensitive_controls_reject_cross_user_and_drifted_binding_before_outbound(): void
    {
        Http::fake([
            self::LEGACY.'vnc' => Http::response(['status' => 'success']),
            self::LEGACY.'password' => Http::response(['status' => 'success']),
            self::LEGACY.'reinstall' => Http::response(['status' => 'success']),
            self::LEGACY.'rescue' => Http::response(['status' => 'success']),
        ]);
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $original = $this->login();
        $other = User::factory()->create(['agent_group_id' => $this->buyer->agent_group_id]);
        config(['services.zjmf_upstream.local_products' => json_encode([
            $this->buyer->id => [$this->product->id], $other->id => [$this->product->id],
        ])]);
        $this->credentials = app(UpstreamApiCredentialService::class)->enable($other);
        $otherAuth = $this->login();
        $requests = Http::recorded()->count();
        $forms = [
            'vnc' => ['more' => '1'],
            'reset_password' => ['password' => self::PASSWORD],
            'reinstall' => ['image_id' => '21', 'port' => '22', 'config_version' => '1', 'product_uid' => str_repeat('a', 64)],
            'rescue' => ['type' => '1', 'password' => self::PASSWORD],
            'rescue_exit' => [],
        ];
        foreach ($forms as $action => $data) {
            $this->post($path.'/'.$action, $data, $otherAuth)->assertOk()->assertJsonPath('status', 400)
                ->assertJsonPath('msg', '主机不存在或原购买绑定不一致');
        }
        $this->assertCount($requests, Http::recorded());

        ServiceUpstreamBinding::query()->where('service_id', $service->id)->sole()->update(['upstream_service_id' => '89']);
        foreach ($forms as $action => $data) {
            $this->post($path.'/'.$action, $data, $original)->assertOk()->assertJsonPath('status', 400)
                ->assertJsonPath('msg', '实例的主控账号绑定不一致');
        }
        $this->assertCount($requests, Http::recorded());
    }

    public function test_unknown_reset_blocks_new_key_after_five_seconds_and_same_key_409(): void
    {
        $service = $this->activeLocalHost();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            self::LEGACY.'password' => Http::sequence()
                ->pushFailedConnection()
                ->push(['status' => 'success']),
        ]);
        $path = self::CONSOLE.'/mf_cloud/'.$service->id.'/reset_password';
        $auth = $this->login();
        $this->post($path, ['password' => self::PASSWORD, '_idempotency_key' => 'unknown-reset'], $auth)
            ->assertJsonPath('status', 409)->assertDontSee(self::PASSWORD);
        $this->travel(6)->seconds();
        $this->post($path, ['password' => self::PASSWORD, '_idempotency_key' => 'new-key-after-unknown'], $auth)
            ->assertJsonPath('status', 409);
        $this->post($path, ['password' => self::PASSWORD, '_idempotency_key' => 'unknown-reset'], $auth)
            ->assertJsonPath('status', 409)->assertJsonPath('msg', '原控制请求结果待核实，请查看主机状态，勿重复提交');
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::LEGACY.'password'));
    }

    public function test_explicit_rejections_release_claims_for_same_key_retry_on_reset_and_rescue(): void
    {
        $service = $this->activeLocalHost();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            self::LEGACY.'password' => Http::sequence()
                ->push(['status' => 'error', 'msg' => 'fixture-secret-detail'])
                ->push(['status' => 'success']),
            self::LEGACY.'rescue' => Http::sequence()
                ->push(['error' => 'fixture-secret-detail'], 422)
                ->push(['status' => 'success']),
        ]);
        $auth = $this->login();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $reset = ['password' => self::PASSWORD, '_idempotency_key' => 'retry-reset'];
        $this->post($path.'/reset_password', $reset, $auth)->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控明确拒绝系统操作，未执行')
            ->assertDontSee('fixture-secret-detail')->assertDontSee(self::PASSWORD);
        $this->assertDatabaseMissing('zjmf_local_control_requests', ['service_id' => $service->id, 'action' => 'reset_password']);
        $this->post($path.'/reset_password', $reset, $auth)->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '重置密码指令已提交');
        $this->assertCount(2, Http::recorded(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::LEGACY.'password'));

        $rescue = ['type' => '1', 'password' => self::PASSWORD, '_idempotency_key' => 'retry-rescue'];
        $this->post($path.'/rescue', $rescue, $auth)->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '救援指令被拒绝，未提交')
            ->assertDontSee('fixture-secret-detail')->assertDontSee(self::PASSWORD);
        $this->assertDatabaseMissing('zjmf_local_control_requests', ['service_id' => $service->id, 'action' => 'rescue']);
        $this->post($path.'/rescue', $rescue, $auth)->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '发起救援系统成功');
        $this->assertCount(2, Http::recorded(fn (Request $r) => $r->method() === 'POST' && $r->url() === self::LEGACY.'rescue'));
    }
}
