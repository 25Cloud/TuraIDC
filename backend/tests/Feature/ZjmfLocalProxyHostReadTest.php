<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ZjmfUpstreamBinding;
use App\Services\User\AccountService;
use Illuminate\Support\Facades\Http;

final class ZjmfLocalProxyHostReadTest extends ZjmfLocalProxyTestCase
{
    public function test_detail_status_header_remote_info_and_ip_map_local_fields_without_returning_password(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '300.00');
        $secret = 'fixture-root-secret-'.bin2hex(random_bytes(8));
        Http::fake([
            'cloud.example.test/v1/clouds/88*' => Http::response([
                'id' => 88, 'status' => 'on', 'mainip' => '192.0.2.88', 'mainipv6' => '',
                'system' => 'Debian^Debian 12', 'osuser' => 'root', 'rootpassword' => $secret,
                'port' => 2222, 'ash' => 'ssh', 'bwlimit' => 100, 'traffic_usage' => 1.5,
            ]),
        ]);
        $host = $this->activeLocalHost();
        $serviceId = (int) $host->id;
        $auth = $this->login();
        $detailUrl = self::CONSOLE.'/mf_cloud/'.$serviceId;

        $detail = $this->getJson($detailUrl, $auth)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.id', $serviceId)->assertJsonPath('data.domainstatus', 'Active')
            ->assertJsonPath('data.ip', '192.0.2.88')->assertJsonPath('data.network_type', 'normal')
            ->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.raw')->json('data');
        $this->assertStringNotContainsString($secret, json_encode($detail, JSON_THROW_ON_ERROR));
        $this->assertSame('Debian 12', $detail['image']['name']);

        $status = $this->getJson($detailUrl.'/status', $auth)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.domainstatus', 'Active')->assertJsonPath('data.status', 'on')
            ->assertJsonPath('data.desc', '已开机')->json('data');
        $this->assertGreaterThan(0, $status['nextduedate']);
        $this->assertStringNotContainsString($secret, json_encode($status, JSON_THROW_ON_ERROR));

        $header = $this->getJson(self::BASE.'/host/header?host_id='.$serviceId, $auth)->assertOk()
            ->assertJsonPath('status', 200)->assertJsonPath('data.host_data.id', $serviceId)
            ->assertJsonPath('data.host_data.domainstatus', 'Active')
            ->assertJsonPath('data.host_data.dedicatedip', '192.0.2.88')->json('data.host_data');
        $this->assertArrayHasKey('password', $header);
        $this->assertSame('', $header['password']);
        $this->assertStringNotContainsString($secret, json_encode($header, JSON_THROW_ON_ERROR));

        $remote = $this->getJson($detailUrl.'/remote_info', $auth)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.password', '')->assertJsonPath('data.panel_pass', '')
            ->assertJsonPath('data.username', 'root')->assertJsonPath('data.port', 2222)->json('data');
        $this->assertStringNotContainsString($secret, json_encode($remote, JSON_THROW_ON_ERROR));

        $ips = $this->getJson($detailUrl.'/ip', $auth)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.dedicate_ip', '192.0.2.88')->assertJsonPath('data.count', 1)->json('data');
        $this->assertSame('192.0.2.88', $ips['list'][0]['ip']);
        $this->assertStringNotContainsString($secret, json_encode($ips, JSON_THROW_ON_ERROR));

        // 财务无法从本地代理读取到下游未授权的他人主机，也不会把已取消服务当 Active。
        $other = ZjmfUpstreamBinding::query()->where('service_id', $serviceId)->firstOrFail();
        $other->update(['downstream_token' => str_repeat('a', 32)]);
        $this->getJson($detailUrl, $auth)->assertOk()->assertJsonPath('status', 400);
        $this->getJson($detailUrl.'/status', $auth)->assertOk()->assertJsonPath('status', 400);
    }

    public function test_management_switch_controls_detail_header_and_network_reads_but_not_status_confirmation(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '300.00');
        $host = $this->activeLocalHost();
        $auth = $this->login();
        $detailUrl = self::CONSOLE.'/mf_cloud/'.$host->id;
        config(['services.zjmf_upstream.local_management_enabled' => false, 'services.zjmf_upstream.local_control_enabled' => false]);

        // 财务轮询开通/暂停状态必须可用；管理关闭时不能拿到详情/连接/Header。
        $this->getJson($detailUrl.'/status', $auth)->assertJsonPath('status', 200)
            ->assertJsonPath('data.domainstatus', 'Active')
            ->assertJsonMissingPath('data.power_status')->assertJsonMissingPath('data.nextduedate');
        foreach ([$detailUrl, $detailUrl.'/remote_info', $detailUrl.'/ip', self::BASE.'/host/header?host_id='.$host->id] as $url) {
            $this->getJson($url, $auth)->assertOk()->assertJsonPath('status', 400)
                ->assertJsonPath('msg', '暂未开放本地代理主机管理');
        }
        config(['services.zjmf_upstream.local_management_enabled' => true]);
        $this->getJson($detailUrl.'/ip', $auth)->assertOk()->assertJsonPath('status', 200);
    }

    public function test_host_routes_require_local_auth_and_an_integer_bound_host_id(): void
    {
        $this->getJson(self::CONSOLE.'/mf_cloud/1/status')->assertJsonPath('status', 405);
        $this->getJson(self::BASE.'/host/header?host_id=1')->assertJsonPath('status', 405);
        $auth = $this->login();
        config(['services.zjmf_upstream.local_management_enabled' => true]);
        foreach (['0', 'abc', '1x', '1.0'] as $id) {
            $this->getJson(self::CONSOLE.'/mf_cloud/'.$id.'/status', $auth)->assertOk()->assertJsonPath('status', 400);
        }
        $this->getJson(self::BASE.'/host/header?host_id=abc', $auth)->assertOk()->assertJsonPath('status', 400);
        $this->getJson(self::BASE.'/host/header?host_id=1', $auth)->assertOk()->assertJsonPath('status', 400);
    }
}
