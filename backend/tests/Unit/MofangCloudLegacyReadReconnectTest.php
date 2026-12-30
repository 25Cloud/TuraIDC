<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiException;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiMode;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudCredentials;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\LegacyCloudClient;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\LegacyCloudOperations;

/**
 * 魔方云旧版端口列表/流量概览的只读建连重连边界。
 */
class MofangCloudLegacyReadReconnectTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(PluginFileLoader::class)->ensureLoaded(
            app(PluginScanner::class)->requireManifest('upstream', 'mofang_cloud')
        );

        Cache::flush();
    }

    #[DataProvider('approvedReads')]
    public function test_approved_reads_reconnect_at_most_once(string $path, array $query, array $changes, bool $recover): void
    {
        $attempts = 0;
        $urls = [];
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1'.$path.'*' => function (ClientRequest $request) use (&$attempts, &$urls, $changes, $recover) {
                $attempts++;
                $urls[] = $request->url();
                if ($attempts === 2 && $recover) {
                    return Http::response(['status' => 'success', 'data' => []]);
                }

                throw $this->connectException($request, $changes);
            },
        ]);

        try {
            $result = $this->client()->request('GET', $path, [], $query);
            $this->assertTrue($recover);
            $this->assertSame('success', $result['status']);
        } catch (CloudApiException $exception) {
            $this->assertFalse($recover);
            $this->assertTrue($exception->connectionFailed);
            $this->assertSame(CloudApiMode::Legacy, $exception->mode());
        }

        $this->assertSame(2, $attempts);
        $this->assertSame(
            array_fill(0, 2, 'https://cloud.test/v1'.$path.'?'.http_build_query($query)),
            $urls
        );
    }

    public static function approvedReads(): array
    {
        $list = ['list_type' => 'all'];
        $host = ['host_id' => 88];

        return [
            '端口列表建连超时后恢复' => ['/clouds/88/nat_acl', $list, ['errno' => 28], true],
            '流量概览建连被拒后恢复' => ['/net_info', $host, ['errno' => 7], true],
            '端口列表重连仍超时' => ['/clouds/88/nat_acl', $list, ['errno' => 28], false],
            '流量概览重连仍被拒' => ['/net_info', $host, ['errno' => 7], false],
        ];
    }

    #[DataProvider('invalidEvidence')]
    public function test_reconnect_requires_all_pre_connect_evidence(array $changes): void
    {
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1/clouds/88/nat_acl*' => function (ClientRequest $request) use (&$attempts, $changes) {
                $attempts++;

                throw $this->connectException($request, $changes);
            },
        ]);

        try {
            $this->client()->request('GET', '/clouds/88/nat_acl', [], ['list_type' => 'all']);
            $this->fail('证据不足时不能吞掉建连失败');
        } catch (CloudApiException $exception) {
            $this->assertTrue($exception->connectionFailed);
        }

        $this->assertSame(1, $attempts);
    }

    public static function invalidEvidence(): array
    {
        return [
            'errno 不在 7/28' => [['errno' => 35]],
            'errno 缺失' => [['errno' => null]],
            'request_size 非 0' => [['request_size' => 1]],
            'size_upload 非 0' => [['size_upload' => 0.5]],
            'size_upload 缺失' => [['size_upload' => null]],
            'http_code 非 0' => [['http_code' => 200]],
            'http_code 缺失' => [['http_code' => null]],
            'redirect_count 非 0' => [['redirect_count' => 1]],
            'connect_time 非 0' => [['connect_time' => 0.01]],
            'connect_time 缺失' => [['connect_time' => null]],
        ];
    }

    public function test_reconnect_requires_matching_method_and_full_url(): void
    {
        foreach (['method', 'url'] as $mismatch) {
            $attempts = 0;
            Http::preventStrayRequests();
            Http::fake([
                'cloud.test/v1/login*' => Http::response('"test-token"'),
                'cloud.test/v1/net_info*' => function (ClientRequest $request) use (&$attempts, $mismatch) {
                    $attempts++;
                    $method = $mismatch === 'method' ? 'POST' : $request->method();
                    $url = $mismatch === 'url' ? 'https://cloud.test/v1/net_info?host_id=99' : $request->url();

                    throw new ConnectException(
                        'fixture',
                        new Request($method, $url),
                        null,
                        $this->evidence([])
                    );
                },
            ]);

            try {
                $this->client()->request('GET', '/net_info', [], ['host_id' => 88]);
                $this->fail('目标不一致时不能重连：'.$mismatch);
            } catch (CloudApiException $exception) {
                $this->assertTrue($exception->connectionFailed);
            }

            $this->assertSame(1, $attempts);
        }
    }

    public function test_reconnect_requires_guzzle_connect_exception_as_previous(): void
    {
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1/net_info*' => function () use (&$attempts): never {
                $attempts++;

                throw new ConnectionException('not a guzzle connect exception');
            },
        ]);

        try {
            $this->client()->request('GET', '/net_info', [], ['host_id' => 88]);
            $this->fail('非 Guzzle ConnectException 不能重连');
        } catch (CloudApiException $exception) {
            $this->assertTrue($exception->connectionFailed);
        }

        $this->assertSame(1, $attempts);
    }

    #[DataProvider('nonRetryableRequests')]
    public function test_write_and_non_whitelisted_requests_never_reconnect(
        string $method,
        string $path,
        array $payload,
        array $query
    ): void {
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1*' => function (ClientRequest $request) use (&$attempts) {
                $attempts++;

                throw $this->connectException($request, []);
            },
        ]);

        try {
            $this->client()->request($method, $path, $payload, $query);
            $this->fail('未在白名单内的请求不能重试：'.$method.' '.$path);
        } catch (CloudApiException $exception) {
            $this->assertTrue($exception->connectionFailed);
        }

        $this->assertSame(1, $attempts);
    }

    public static function nonRetryableRequests(): array
    {
        return [
            '新增端口转发' => ['POST', '/clouds/88/nat_acl', ['name' => 'x'], []],
            '删除端口转发' => ['DELETE', '/nat_acl/4', [], ['hostid' => 88]],
            'VNC 写请求' => ['POST', '/clouds/88/vnc', [], []],
            '实例详情不是白名单' => ['GET', '/clouds/88', [], []],
            '端口列表带多余查询' => ['GET', '/clouds/88/nat_acl', [], ['list_type' => 'all', 'host_id' => 88]],
            '端口列表查询缺失' => ['GET', '/clouds/88/nat_acl', [], []],
            '端口列表非法实例号' => ['GET', '/clouds/0/nat_acl', [], ['list_type' => 'all']],
            '端口列表带载荷' => ['GET', '/clouds/88/nat_acl', ['x' => 1], ['list_type' => 'all']],
            '流量概览 host_id 为 0' => ['GET', '/net_info', [], ['host_id' => 0]],
            '流量概览 host_id 为字符串' => ['GET', '/net_info', [], ['host_id' => '88']],
            '流量概览缺少 host_id' => ['GET', '/net_info', [], []],
            '流量概览多余查询' => ['GET', '/net_info', [], ['host_id' => 88, 'page' => 1]],
            '流量概览带载荷' => ['GET', '/net_info', ['x' => 1], ['host_id' => 88]],
            '流量概览写方法' => ['POST', '/net_info', [], ['host_id' => 88]],
        ];
    }

    public function test_no_reconnect_when_remaining_time_budget_is_below_two_seconds(): void
    {
        $attempts = 0;
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now;
        };
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1/net_info*' => function (ClientRequest $request) use (&$attempts, &$now) {
                $attempts++;
                $now = 29_000_000_000;

                throw $this->connectException($request, []);
            },
        ]);

        try {
            (new LegacyCloudClient($this->legacyCredentials(), $clock))
                ->request('GET', '/net_info', [], ['host_id' => 88]);
            $this->fail('剩余预算不足时不能重试');
        } catch (CloudApiException $exception) {
            $this->assertTrue($exception->connectionFailed);
        }

        $this->assertSame(1, $attempts);
    }

    public function test_reconnect_is_allowed_when_exactly_two_seconds_budget_remains(): void
    {
        $attempts = 0;
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now;
        };
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1/net_info*' => function (ClientRequest $request) use (&$attempts, &$now) {
                $attempts++;
                $now = 28_000_000_000;

                throw $this->connectException($request, []);
            },
        ]);

        try {
            (new LegacyCloudClient($this->legacyCredentials(), $clock))
                ->request('GET', '/net_info', [], ['host_id' => 88]);
            $this->fail('重连仍失败必须抛出建连异常');
        } catch (CloudApiException $exception) {
            $this->assertTrue($exception->connectionFailed);
        }

        $this->assertSame(2, $attempts);
    }

    public function test_nat_rules_surface_connection_failure_and_recover_through_operations(): void
    {
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1/clouds/88/nat_acl*' => function (ClientRequest $request) use (&$attempts) {
                $attempts++;
                if ($attempts === 1) {
                    throw $this->connectException($request, ['errno' => 7]);
                }

                return Http::response(['status' => 'success', 'data' => []]);
            },
        ]);

        $rules = (new LegacyCloudOperations($this->client()))->natRules(88);

        $this->assertSame([], $rules);
        $this->assertSame(2, $attempts);
    }

    public function test_traffic_usage_recovers_through_operations(): void
    {
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1/net_info*' => function (ClientRequest $request) use (&$attempts) {
                $attempts++;
                if ($attempts === 1) {
                    throw $this->connectException($request, ['errno' => 28]);
                }

                return Http::response([
                    'meta' => ['traffic_quota' => 10, 'tmp_traffic' => 0, 'traffic_type' => 3],
                    'info' => ['30_day' => ['total' => 1073741824]],
                ]);
            },
        ]);

        $usage = (new LegacyCloudOperations($this->client()))->trafficUsage(88);
        $this->assertSame(2, $attempts);
        $this->assertSame(1.0, $usage['used']);
        $this->assertSame(10, $usage['limit']);
    }

    public function test_traffic_usage_surfaces_connection_failure_when_retry_still_fails(): void
    {
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1/net_info*' => function (ClientRequest $request) use (&$attempts) {
                $attempts++;

                throw $this->connectException($request, ['errno' => 28]);
            },
        ]);

        try {
            (new LegacyCloudOperations($this->client()))->trafficUsage(88);
            $this->fail('两次建连失败后不能吞错返回空流量');
        } catch (CloudApiException $exception) {
            $this->assertTrue($exception->connectionFailed);
        }
        $this->assertSame(2, $attempts);
    }

    public function test_nat_rules_surface_connection_failure_when_retry_still_fails(): void
    {
        $attempts = 0;
        Http::preventStrayRequests();
        Http::fake([
            'cloud.test/v1/login*' => Http::response('"test-token"'),
            'cloud.test/v1/clouds/88/nat_acl*' => function (ClientRequest $request) use (&$attempts) {
                $attempts++;

                throw $this->connectException($request, []);
            },
        ]);

        try {
            (new LegacyCloudOperations($this->client()))->natRules(88);
            $this->fail('两次建连失败后不能返回空规则列表');
        } catch (CloudApiException $exception) {
            $this->assertTrue($exception->connectionFailed);
        }
        $this->assertSame(2, $attempts);
    }

    private function connectException(ClientRequest $request, array $changes): ConnectException
    {
        return new ConnectException(
            'fixture',
            new Request($request->method(), $request->url()),
            null,
            $this->evidence($changes)
        );
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function evidence(array $changes): array
    {
        $evidence = [
            'errno' => 28,
            'request_size' => 0,
            'size_upload' => 0.0,
            'http_code' => 0,
            'redirect_count' => 0,
            'connect_time' => 0.0,
        ];
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($evidence[$key]);

                continue;
            }
            $evidence[$key] = $value;
        }

        return $evidence;
    }

    private function client(?Closure $clock = null): LegacyCloudClient
    {
        return new LegacyCloudClient($this->legacyCredentials(), $clock);
    }

    private function legacyCredentials(): CloudCredentials
    {
        return new CloudCredentials(
            supplierId: 1,
            baseUrl: 'https://cloud.test',
            account: 'user',
            secret: 'pass',
            mode: CloudApiMode::Legacy,
        );
    }
}
