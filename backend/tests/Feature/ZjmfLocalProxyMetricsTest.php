<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

final class ZjmfLocalProxyMetricsTest extends ZjmfLocalProxyTestCase
{
    public function test_native_charts_use_bound_devices_milliseconds_and_numeric_samples(): void
    {
        $path = self::CONSOLE.'/mf_cloud/'.$this->activeLocalHost()->id;
        $auth = $this->login();
        $this->freezeTime();
        $end = now()->timestamp;
        $start = $end - 604800;
        $time = now()->subHour();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            'cloud.example.test/v1/clouds/88' => Http::response(['id' => 88, 'status' => 'on', 'node_id' => 2, 'kvmid' => 'vm42', 'secret' => 'private']),
            'cloud.example.test/v1/statistics*' => Http::response([
                [$time->toIso8601String(), null, null, null],
                [$time->toIso8601String(), '1.5', 512, 128, '4.25', 'private'],
            ]),
            'cloud.example.test/v1/clouds/88/flow_data*' => Http::response([
                'unit' => 'GB', 'data' => [['time' => '2026-01-01 03:00:00', 'in' => 0.25, 'out' => '0', 'key' => 'private']],
            ]),
            'cloud.example.test/v1/net_info*' => Http::response([
                'meta' => ['traffic_quota' => 0, 'flow_reset_time' => '2026-02-01 03:00:00', 'extra' => 'private'],
            ]),
        ]);
        foreach ([
            'cpu' => ['value' => 1.5], 'memory' => ['total' => 512, 'used' => 128],
            'bw' => ['in_bw' => 1.5, 'out_bw' => 512],
            'disk_io' => ['read_bytes' => 1.5, 'write_bytes' => 512, 'read_iops' => 128, 'write_iops' => 4.25],
        ] as $type => $point) {
            $url = $path.'/chart?type='.$type.'&start_time='.$start;
            foreach (['a', 'b'] as $trace) {
                $this->getJson($url.'&_trace_id='.$trace, $auth)->assertOk()->assertJsonPath('status', 200)
                    ->assertJsonPath('data.list', [['time' => $time->timestamp] + $point])->assertDontSee('private');
            }
        }
        $calls = Http::recorded(fn ($r) => str_contains($r->url(), '/statistics?'));
        $this->assertCount(4, $calls);
        foreach ($calls as [$req]) {
            parse_str(parse_url($req->url(), PHP_URL_QUERY), $query);
            $this->assertSame('2', $query['node_id']);
            $this->assertSame('vm42', $query['kvm']);
            $this->assertSame($start.'000', $query['st']);
            $this->assertSame($end.'000', $query['et']);
        }
        Http::assertSent(fn ($r) => str_contains($r->url(), 'kvm_ifname=vm42.0'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'dev_name=vda'));
        $this->getJson($path.'/flow_data?start_time='.$start, $auth)
            ->assertJsonPath('data.list', [['time' => '2026-01-01 03:00:00', 'in' => 268435456, 'out' => 0]])->assertDontSee('private');
        $this->getJson($path.'/flow', $auth)->assertJsonPath('data', [
            'total' => '-', 'leave' => '-', 'reset_flow_date' => '2026-02-01 03:00:00',
        ])->assertDontSee('private');
    }

    public function test_invalid_devices_bad_units_and_unconfirmed_hosts_do_not_return_monitoring_data(): void
    {
        $path = self::CONSOLE.'/mf_cloud/'.$this->activeLocalHost()->id;
        $auth = $this->login();
        $start = now()->subDay()->timestamp;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $chart = $path.'/chart?type=cpu&start_time='.$start;
        $this->getJson($chart)->assertJsonPath('status', 405);
        config(['services.zjmf_upstream.local_management_enabled' => false]);
        $this->getJson($chart, $auth)->assertJsonPath('status', 400);
        config(['services.zjmf_upstream.local_management_enabled' => true]);
        foreach (['node_id=1', 'kvm_ifname=other', 'dev_name=vdb', 'host_id=9', 'type[]=bw',
            'type=net', 'start_time[]=1', 'start_time=1', 'end_time='.$start, 'start_time='.$start.'000'] as $query) {
            $this->getJson($chart.'&'.$query, $auth)->assertJsonPath('status', 400);
        }
        Http::assertNothingSent();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            'cloud.example.test/v1/clouds/88' => Http::sequence()
                ->push(['id' => 89, 'node_id' => 1, 'kvmid' => 'vm42'])
                ->push(['id' => 88, 'node_id' => 1, 'kvmid' => 'vm42']),
            'cloud.example.test/v1/statistics*' => Http::response(['second_verify' => true, 'data' => []]),
            'cloud.example.test/v1/clouds/88/flow_data*' => Http::response(['unit' => 'XB', 'data' => []]),
            'cloud.example.test/v1/net_info*' => Http::response(['error' => 'private']),
        ]);
        foreach ([$chart, $chart, $path.'/flow_data?start_time='.$start, $path.'/flow'] as $url) {
            $this->getJson($url, $auth)->assertJsonPath('status', 400)->assertJsonMissingPath('data.list')->assertDontSee('private');
        }
        Http::assertSequencesAreEmpty();
    }

    public function test_legacy_flow_data_accepts_missing_unit_and_numeric_timestamps_with_strict_samples(): void
    {
        $path = self::CONSOLE.'/mf_cloud/'.$this->activeLocalHost()->id;
        $auth = $this->login();
        $this->freezeTime();
        $now = now()->timestamp;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            'cloud.example.test/v1/clouds/88/flow_data*' => Http::sequence()
                ->push(['data' => [['time' => $now, 'in' => 1, 'out' => 0.5]]])
                ->push(['status' => 'success', 'unit' => 'MB', 'data' => [['time' => $now, 'in' => 2, 'out' => 0]]])
                ->push(['unit' => 'MB', 'data' => [['time' => 1234567890, 'in' => 1, 'out' => 1]]])
                ->push(['unit' => 'XB', 'data' => []])
                ->push(['unit' => 'GB', 'data' => [['time' => 'bad', 'in' => 1, 'out' => 0]]])
                ->push(['unit' => 'GB', 'data' => [['time' => $now, 'in' => -1, 'out' => 0]]])
                ->push(['unit' => 'GB', 'data' => [['time' => $now, 'in' => 'NaN', 'out' => 0]]]),
        ]);
        $time = date('Y-m-d H:i:s', $now);
        $first = $this->getJson($path.'/flow_data?start_time='.($now - 3600).'&end_time='.$now, $auth)
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.list.0', ['time' => $time, 'in' => 1073741824, 'out' => 536870912])->json('data.list.0');
        $this->assertSame(['time', 'in', 'out'], array_keys($first));
        $this->assertStringNotContainsString('password', json_encode($first, JSON_THROW_ON_ERROR));
        $this->getJson($path.'/flow_data?start_time='.($now - 3500).'&end_time='.$now, $auth)
            ->assertJsonPath('data.list.0.in', 2097152)->assertJsonPath('data.list.0.out', 0);
        $this->getJson($path.'/flow_data?start_time='.($now - 3400).'&end_time='.$now, $auth)
            ->assertJsonPath('data.list.0.time', date('Y-m-d H:i:s', 1234567890))
            ->assertJsonPath('data.list.0.in', 1048576)->assertJsonPath('data.list.0.out', 1048576);
        foreach ([$now - 3300, $now - 3200, $now - 3100, $now - 3000] as $start) {
            $this->getJson($path.'/flow_data?start_time='.$start.'&end_time='.$now, $auth)
                ->assertJsonPath('status', 400)->assertJsonMissingPath('data.list')->assertDontSee('NaN');
        }
        Http::assertSequencesAreEmpty();
    }
}
