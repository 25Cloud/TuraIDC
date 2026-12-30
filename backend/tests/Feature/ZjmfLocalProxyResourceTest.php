<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

final class ZjmfLocalProxyResourceTest extends ZjmfLocalProxyTestCase
{
    public function test_disk_keeps_stable_local_ids_across_reordering_and_resize_and_never_leaks_raw_secret(): void
    {
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        $secret = 'disk-fixture-secret';
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            'cloud.example.test/v1/clouds/88*' => Http::sequence()
                ->push(['id' => 88, 'status' => 'on', 'rootpassword' => $secret, 'disk' => [
                    ['id' => 7, 'size' => 30, 'type' => 'system', 'status' => 1, 'secret' => $secret],
                    ['id' => 9, 'size' => 20, 'type' => 'data', 'status' => 1],
                ]])
                ->push(['id' => 88, 'status' => 'on', 'rootpassword' => $secret, 'disk' => [
                    ['id' => 9, 'size' => 50, 'type' => 'data', 'status' => 0],
                    ['id' => 7, 'size' => 40, 'type' => 'system', 'status' => 1],
                ]]),
        ]);

        $first = $this->getJson($path.'/disk', $auth)->assertOk()->assertJsonPath('status', 200)->json('data.list');
        $this->assertCount(2, $first);
        $this->assertSame('system', $first[0]['type2']);
        $this->assertSame(30, $first[0]['size']);
        $this->assertSame('data', $first[1]['type2']);
        $this->assertSame(20, $first[1]['size']);
        $this->assertStringNotContainsString($secret, json_encode($first, JSON_THROW_ON_ERROR));
        $this->assertEqualsCanonicalizing([
            ['id' => $first[0]['id'], 'type2' => 'system', 'size' => 30, 'name' => '系统盘', 'status' => 1],
            ['id' => $first[1]['id'], 'type2' => 'data', 'size' => 20, 'name' => '数据盘', 'status' => 1],
        ], $first);

        $this->travel(11)->seconds();
        $second = $this->getJson($path.'/disk', $auth)->assertOk()->assertJsonPath('status', 200)->json('data.list');
        $this->assertSame($first[0]['id'], $second[0]['id']);
        $this->assertSame($first[1]['id'], $second[1]['id']);
        $this->assertSame([40, 50], array_column($second, 'size'));
        $this->assertSame([1, 0], array_column($second, 'status'));
        $this->assertStringNotContainsString($secret, json_encode($second, JSON_THROW_ON_ERROR));
    }

    public function test_disk_rejects_missing_system_disk_or_incomplete_primary_data_without_leaking_partial_rows(): void
    {
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"session"'),
            'cloud.example.test/v1/clouds/88*' => Http::sequence()
                ->push(['id' => 88, 'status' => 'on', 'disk' => [['id' => 9, 'size' => 20, 'type' => 'data', 'status' => 1]]])
                ->push(['id' => 89, 'status' => 'on', 'disk' => [['id' => 7, 'size' => 30, 'type' => 'system', 'status' => 1]]])
                ->push(['id' => 88, 'status' => 'on', 'disk' => []])
                ->push(['id' => 88, 'status' => 'on', 'disk' => [
                    ['id' => 7, 'size' => 30, 'type' => 'system', 'status' => 1],
                    ['id' => 9, 'size' => 0, 'type' => 'data', 'status' => 1],
                ]]),
        ]);
        foreach ([1, 2, 3, 4] as $attempt) {
            $this->getJson($path.'/disk', $auth)->assertOk()->assertJsonPath('status', 400)
                ->assertJsonMissingPath('data.list')->assertJsonMissingPath('data.0');
            $this->travel(11)->seconds();
        }
        config(['services.zjmf_upstream.local_management_enabled' => false]);
        $this->getJson($path.'/disk', $auth)->assertJsonPath('status', 400)->assertJsonPath('msg', '暂未开放本地代理主机管理');
    }

    public function test_real_data_filters_cpu_memory_samples_and_never_fakes_unknown_values(): void
    {
        $service = $this->activeLocalHost();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $auth = $this->login();
        $this->freezeTime();
        $time = now()->subMinute();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'cloud.example.test/v1/login*' => Http::response('"simulated-session"'),
            'cloud.example.test/v1/clouds/88*' => Http::response(['id' => 88, 'status' => 'on', 'rootpassword' => 'private-secret', 'node_id' => 2, 'kvmid' => 'vm42']),
            'cloud.example.test/v1/statistics*' => Http::response([
                [$time->toIso8601String(), '1.5', 512, 128, 'private'],
            ]),
        ]);
        $this->getJson($path.'/real_data', $auth)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data', ['cpu_usage' => 1.5, 'memory_usage' => 25])
            ->assertDontSee('private-secret')->assertDontSee('private');
        $this->assertCount(2, Http::recorded(fn ($request) => str_contains($request->url(), '/statistics?')));
    }
}
