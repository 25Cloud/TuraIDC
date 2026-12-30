<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Notification\UserNotificationService;
use App\Services\OpenApi\ApiAlerts;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\ApiMonitor;
use Closure;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

final class ApiAlertsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '100', 'write_rate_limit' => '100']);

        // 仅测试用打点路由：按 status 参数返回指定 HTTP 状态，用来模拟开放接口连续 5xx 与恢复成功。
        Route::middleware(['api', 'throttle:open-api', 'api.key:products,read'])
            ->get('/api/v2/open/__alert_probe', function (Request $request) {
                $status = (int) $request->query('status', 200);
                $code = $status === 200 ? 0 : ($status >= 500 ? 50000 : 42200);

                return response()->json([
                    'code' => $code,
                    'message' => 'probe',
                    'data' => null,
                ], $status);
            });
    }

    private function user(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'email' => "open-api-alert-{$suffix}@example.com",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => '开放接口告警测试用户',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ]);
    }

    /**
     * @param  array<string, string>  $scopes
     * @return array{0: ApiKey, 1: string}
     */
    private function key(User $user, array $scopes = ['products' => 'read']): array
    {
        return app(ApiKeyService::class)->createForUser($user, '告警测试密钥', $scopes);
    }

    private function hit(string $plain, int $status): TestResponse
    {
        return $this->withToken($plain)->getJson(
            '/api/v2/open/__alert_probe?status='.$status.'&note='.urlencode('body-secret-marker')
        );
    }

    /**
     * @return list<array{key_id:int,event:string}>
     */
    private function eventsFor(User $user): array
    {
        return UserNotification::query()
            ->where('user_id', $user->id)
            ->where('type', 'open_api')
            ->orderBy('id')
            ->get()
            ->map(fn (UserNotification $notification) => [
                'key_id' => (int) ($notification->data['key_id'] ?? 0),
                'event' => (string) ($notification->data['event'] ?? ''),
            ])
            ->all();
    }

    public function test_three_consecutive_server_failures_alert_once_and_success_sends_recovery(): void
    {
        $user = $this->user();
        [$key, $plain] = $this->key($user);

        $this->hit($plain, 500)->assertStatus(500)->assertJsonPath('code', 50000);
        $this->hit($plain, 503)->assertStatus(503)->assertJsonPath('code', 50000);
        $this->assertSame([], $this->eventsFor($user), '未达到连续失败阈值 3 前不得告警');

        $this->hit($plain, 500)->assertStatus(500)->assertJsonPath('code', 50000);
        $notifications = UserNotification::query()
            ->where('user_id', $user->id)
            ->where('type', 'open_api')
            ->get();
        $this->assertCount(1, $notifications);
        $this->assertSame('server', $notifications->first()->data['event']);
        $this->assertSame((int) $key->id, (int) $notifications->first()->data['key_id']);
        $this->assertSame('开放 API 异常提醒', $notifications->first()->title);
        $this->assertStringContainsString('API 密钥 #'.$key->id, (string) $notifications->first()->content);

        // 内容不得包含密钥明文、哈希、请求体/查询串、IP、价格或上游响应。
        $encoded = (string) json_encode($notifications->first()->getAttributes());
        $this->assertStringNotContainsString($plain, $encoded);
        $this->assertStringNotContainsString($key->secret_hash, $encoded);
        $this->assertStringNotContainsString('body-secret-marker', $encoded);
        $this->assertStringNotContainsString('127.0.0.1', $encoded);

        $this->assertSame(1, ApiKeyUsageLog::query()
            ->where('api_key_id', $key->id)->where('alert_event', 'server')->count());

        // 异常持续期间不重复告警，也不重复标记触发日志。
        $this->hit($plain, 501)->assertStatus(501);
        $this->assertCount(1, $this->eventsFor($user));
        $this->assertSame(1, ApiKeyUsageLog::query()
            ->where('api_key_id', $key->id)->where('alert_event', 'server')->count());

        // 2xx 成功即恢复，并发送一次恢复提醒。
        $this->hit($plain, 200)->assertOk()->assertJsonPath('code', 0);
        $events = $this->eventsFor($user);
        $this->assertSame([
            ['key_id' => (int) $key->id, 'event' => 'server'],
            ['key_id' => (int) $key->id, 'event' => 'server_recovered'],
        ], $events);
        $this->assertSame('开放 API 已恢复', UserNotification::query()
            ->where('user_id', $user->id)->orderByDesc('id')->first()->title);
        $this->assertSame(1, ApiKeyUsageLog::query()
            ->where('api_key_id', $key->id)->where('alert_event', 'server_recovered')->count());

        // 恢复后再次成功不得重复发送恢复提醒。
        $this->hit($plain, 200)->assertOk();
        $this->assertCount(2, $this->eventsFor($user));
    }

    public function test_alert_state_is_isolated_between_users_and_keys(): void
    {
        $userA = $this->user();
        $userB = $this->user();
        [$keyA1, $plainA1] = $this->key($userA);
        [$keyA2, $plainA2] = $this->key($userA);
        [$keyB, $plainB] = $this->key($userB);

        foreach ([1, 2, 3] as $_) {
            $this->hit($plainA1, 500)->assertStatus(500);
        }
        $this->assertSame([
            ['key_id' => (int) $keyA1->id, 'event' => 'server'],
        ], $this->eventsFor($userA));

        foreach ([1, 2] as $_) {
            $this->hit($plainA2, 500)->assertStatus(500);
            $this->hit($plainB, 500)->assertStatus(500);
        }
        $this->assertCount(1, $this->eventsFor($userA), '同一用户另一把密钥的失败不得累计到 keyA1');
        $this->assertSame([], $this->eventsFor($userB), '其他账号未到阈值不得收到告警');

        $this->hit($plainB, 500)->assertStatus(500);
        $this->assertSame([
            ['key_id' => (int) $keyB->id, 'event' => 'server'],
        ], $this->eventsFor($userB));

        $this->hit($plainA2, 500)->assertStatus(500);
        $this->assertSame([
            ['key_id' => (int) $keyA1->id, 'event' => 'server'],
            ['key_id' => (int) $keyA2->id, 'event' => 'server'],
        ], $this->eventsFor($userA));

        $this->hit($plainA2, 200)->assertOk();
        $this->assertSame([
            ['key_id' => (int) $keyA1->id, 'event' => 'server'],
            ['key_id' => (int) $keyA2->id, 'event' => 'server'],
            ['key_id' => (int) $keyA2->id, 'event' => 'server_recovered'],
        ], $this->eventsFor($userA));
        $this->assertCount(1, $this->eventsFor($userB), 'keyA2 恢复不得影响 keyB 的异常状态');

        $this->hit($plainA1, 200)->assertOk();
        $this->assertSame([
            ['key_id' => (int) $keyA1->id, 'event' => 'server'],
            ['key_id' => (int) $keyA2->id, 'event' => 'server'],
            ['key_id' => (int) $keyA2->id, 'event' => 'server_recovered'],
            ['key_id' => (int) $keyA1->id, 'event' => 'server_recovered'],
        ], $this->eventsFor($userA));
    }

    public function test_failure_reminders_are_cooled_down_for_30_minutes(): void
    {
        $user = $this->user();
        [$key, $plain] = $this->key($user);

        foreach ([1, 2, 3] as $_) {
            $this->hit($plain, 500)->assertStatus(500);
        }
        $this->hit($plain, 200)->assertOk();
        $this->assertCount(2, $this->eventsFor($user));

        // 29 分钟内再次连续失败：状态和事件照常记录，但不再发失败提醒/恢复提醒。
        $this->travel(29)->minutes();
        foreach ([1, 2, 3] as $_) {
            $this->hit($plain, 500)->assertStatus(500);
        }
        $this->assertCount(2, $this->eventsFor($user), '30 分钟冷却内不得重复提醒');
        $this->hit($plain, 200)->assertOk();
        $this->assertCount(2, $this->eventsFor($user));

        // 超过 30 分钟冷却后允许再次提醒。
        $this->travel(2)->minutes();
        foreach ([1, 2, 3] as $_) {
            $this->hit($plain, 500)->assertStatus(500);
        }
        $this->assertCount(3, $this->eventsFor($user));
        $this->hit($plain, 200)->assertOk();
        $this->assertCount(4, $this->eventsFor($user));
        $this->assertSame([
            ['key_id' => (int) $key->id, 'event' => 'server'],
            ['key_id' => (int) $key->id, 'event' => 'server_recovered'],
            ['key_id' => (int) $key->id, 'event' => 'server'],
            ['key_id' => (int) $key->id, 'event' => 'server_recovered'],
        ], $this->eventsFor($user));
    }

    public function test_rate_limit_and_4xx_are_neutral_never_counted_as_failure_or_recovery(): void
    {
        $user = $this->user();
        [$key, $plain] = $this->key($user);

        $this->hit($plain, 500)->assertStatus(500);
        $this->hit($plain, 500)->assertStatus(500);
        $this->assertCount(0, $this->eventsFor($user));

        // 把全局限流调到 1：当前 IP 已有 2 次计数，后续请求会在认证前被 429 拦下。
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '1']);
        $limited = $this->getJson('/api/v2/open/__alert_probe?status=200')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 42900);
        $this->assertNotEmpty($limited->headers->get('X-Request-Id'));
        $this->assertSame(0, UserNotification::query()->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('api_key_usage_logs', [
            'api_key_id' => 0,
            'user_id' => 0,
            'status_code' => 429,
            'business_code' => 42900,
            'request_id' => $limited->headers->get('X-Request-Id'),
        ]);

        // 429 不得清零此前累计的 2 次失败：恢复限额后的下一次 500 应刚好达到阈值 3。
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '100']);
        $this->hit($plain, 500)->assertStatus(500);
        $this->assertCount(1, $this->eventsFor($user));
        $this->assertSame('server', $this->eventsFor($user)[0]['event']);

        // 4xx 是中性事件：不得把已有异常误判为恢复。
        $this->hit($plain, 422)->assertStatus(422)->assertJsonPath('code', 42200);
        $this->assertCount(1, $this->eventsFor($user));

        $this->hit($plain, 200)->assertOk();
        $events = $this->eventsFor($user);
        $this->assertCount(2, $events);
        $this->assertSame('server_recovered', $events[1]['event']);
    }

    public function test_only_2xx_recovers_server_alert(): void
    {
        $user = $this->user();
        [$key, $plain] = $this->key($user);

        foreach ([1, 2, 3] as $_) {
            $this->hit($plain, 500)->assertStatus(500);
        }
        $this->assertSame([
            ['key_id' => (int) $key->id, 'event' => 'server'],
        ], $this->eventsFor($user));

        // 3xx 保持中性：不得清除异常计数或发送恢复提醒。
        $this->hit($plain, 302)->assertStatus(302);
        $this->assertCount(1, $this->eventsFor($user));
        $this->assertSame(0, ApiKeyUsageLog::query()
            ->where('api_key_id', $key->id)->where('alert_event', 'server_recovered')->count());

        $this->hit($plain, 200)->assertOk();
        $this->assertSame([
            ['key_id' => (int) $key->id, 'event' => 'server'],
            ['key_id' => (int) $key->id, 'event' => 'server_recovered'],
        ], $this->eventsFor($user));
    }

    public function test_notification_write_failure_does_not_change_api_response_or_skip_audit(): void
    {
        $user = $this->user();
        [$key, $plain] = $this->key($user);

        $notifications = $this->createMock(UserNotificationService::class);
        $notifications->method('create')->willThrowException(new RuntimeException('notification storage unavailable'));
        $this->app->instance(UserNotificationService::class, $notifications);

        foreach ([500, 503, 500] as $index => $status) {
            $this->hit($plain, $status)
                ->assertStatus($status)
                ->assertJsonPath('code', 50000)
                ->assertJsonPath('message', 'probe');
        }

        $this->assertSame(3, ApiKeyUsageLog::query()->where('api_key_id', $key->id)->count());
        $this->assertSame(1, ApiKeyUsageLog::query()
            ->where('api_key_id', $key->id)->where('alert_event', 'server')->count());
        $this->assertSame(0, UserNotification::query()->where('user_id', $user->id)->count());
    }

    public function test_failed_notification_is_retried_on_next_5xx_after_delivery_recovers(): void
    {
        $user = $this->user();
        [$key, $plain] = $this->key($user);

        $notifications = new class extends UserNotificationService
        {
            public bool $fail = true;

            public int $attempts = 0;

            public function create(
                int $userId,
                string $type,
                string $title,
                ?string $content = null,
                ?string $link = null,
                array $data = [],
                bool $marketing = false
            ): ?UserNotification {
                $this->attempts++;
                if ($this->fail) {
                    throw new RuntimeException('temporary notification outage');
                }

                return parent::create($userId, $type, $title, $content, $link, $data, $marketing);
            }
        };
        $this->app->instance(UserNotificationService::class, $notifications);

        foreach ([1, 2, 3] as $_) {
            $this->hit($plain, 500)->assertStatus(500)->assertJsonPath('message', 'probe');
        }
        $this->assertSame(1, $notifications->attempts);
        $this->assertSame(0, UserNotification::query()->where('user_id', $user->id)->count());
        $prefix = 'open:alerts:'.$user->id.':'.$key->id.':server';
        $this->assertFalse(Cache::has($prefix.':cooldown'), '投递失败后不得保留冷却');
        $this->assertFalse(Cache::has($prefix.':notified'), '投递失败后不得标记已通知');

        // 下一次 5xx 时故障恢复：active 已存在但尚未 notified，应重试并成功送达。
        $notifications->fail = false;
        $this->hit($plain, 500)->assertStatus(500)->assertJsonPath('message', 'probe');
        $this->assertSame(2, $notifications->attempts);
        $this->assertSame([
            ['key_id' => (int) $key->id, 'event' => 'server'],
        ], $this->eventsFor($user));
        $this->assertTrue(Cache::has($prefix.':cooldown'));
        $this->assertTrue(Cache::has($prefix.':notified'));
        $this->assertSame(1, ApiKeyUsageLog::query()
            ->where('api_key_id', $key->id)->where('alert_event', 'server')->count());

        // 成功送达后由 notified/冷却保护，后续 5xx 不再重复发送。
        $this->hit($plain, 502)->assertStatus(502);
        $this->assertSame(2, $notifications->attempts);

        $this->hit($plain, 200)->assertOk();
        $this->assertSame(3, $notifications->attempts);
        $this->assertSame([
            ['key_id' => (int) $key->id, 'event' => 'server'],
            ['key_id' => (int) $key->id, 'event' => 'server_recovered'],
        ], $this->eventsFor($user));
    }

    public function test_stale_failure_callback_after_concurrent_success_does_not_alert(): void
    {
        $user = $this->user();
        [$key] = $this->key($user);

        $entry = function (int $status) use ($key, $user): ApiKeyUsageLog {
            return ApiKeyUsageLog::query()->forceCreate([
                'api_key_id' => $key->id,
                'user_id' => $user->id,
                'channel' => ApiKeyUsageLog::CHANNEL_OPEN_API,
                'method' => 'GET',
                'path' => 'api/v2/open/products',
                'status_code' => $status,
                'ip' => '127.0.0.1',
                'duration_ms' => 1,
                'request_id' => 'stale-race-'.$status.'-'.bin2hex(random_bytes(4)),
                'business_code' => $status === 500 ? 50000 : 0,
                'created_at' => now(),
            ]);
        };
        $failureEntry = $entry(500);
        $successEntry = $entry(200);

        // 测试用缓存驱动：在失败回调真正拿到锁之前，插入一次并发成功请求清理计数。
        $store = new class extends ArrayStore
        {
            public ?Closure $beforeNextLock = null;

            public function lock($name, $seconds = 0, $owner = null)
            {
                return new class($this, $name, $seconds, $owner) extends ArrayLock
                {
                    public function get($callback = null)
                    {
                        if ($this->store->beforeNextLock !== null) {
                            $hook = $this->store->beforeNextLock;
                            $this->store->beforeNextLock = null;
                            $hook();
                        }

                        return parent::get($callback);
                    }
                };
            }
        };
        $hookCalls = 0;
        Cache::swap(new Repository($store));

        $alerts = app(ApiAlerts::class);
        $alerts->observe($key, 500);
        $alerts->observe($key, 500);
        // 重新挂载钩子：上面两次普通失败请求不应触发并发成功模拟。
        $store->beforeNextLock = function () use (&$hookCalls, $alerts, $key, $successEntry): void {
            $hookCalls++;
            $alerts->observe($key, 200, $successEntry);
        };
        $alerts->observe($key, 500, $failureEntry);

        $this->assertSame(1, $hookCalls, '前置：并发成功必须在失败回调拿锁前执行');
        $this->assertSame(0, UserNotification::query()->where('user_id', $user->id)->count());
        $this->assertNull($failureEntry->fresh()->alert_event, '陈旧失败回调不得标记告警事件');
        $prefix = 'open:alerts:'.$user->id.':'.$key->id.':server';
        $this->assertFalse(Cache::has($prefix.':active'));
        $this->assertNull(Cache::get($prefix.':failures'));
    }

    public function test_monitor_appends_scoped_alerts_and_platform_limit_without_changing_existing_fields(): void
    {
        $this->travelTo(now()->setDate(2032, 2, 2)->setTime(12, 30));

        $userA = $this->user();
        $userB = $this->user();
        [$keyA] = $this->key($userA);
        [$keyB] = $this->key($userB);
        $now = now();

        $log = function (int $userId, int $keyId, int $status, int $minutesAgo, ?string $alertEvent = null): void {
            ApiKeyUsageLog::query()->forceCreate([
                'api_key_id' => $keyId,
                'user_id' => $userId,
                'channel' => ApiKeyUsageLog::CHANNEL_OPEN_API,
                'method' => 'GET',
                'path' => 'api/v2/open/products',
                'status_code' => $status,
                'ip' => '203.0.113.10',
                'duration_ms' => 10,
                'request_id' => 'monitor-'.bin2hex(random_bytes(4)),
                'business_code' => $status === 200 ? 0 : 50000,
                'alert_event' => $alertEvent,
                'created_at' => now()->subMinutes($minutesAgo),
            ]);
        };

        $log($userA->id, $keyA->id, 500, 10, 'server');
        $log($userA->id, $keyA->id, 200, 9, 'server_recovered');
        $log($userB->id, $keyB->id, 500, 8, 'server');
        // 平台级未归属 429（认证前限流），随后 1 分钟前出现成功调用。
        ApiKeyUsageLog::query()->forceCreate([
            'api_key_id' => 0,
            'user_id' => 0,
            'channel' => ApiKeyUsageLog::CHANNEL_OPEN_API,
            'method' => 'GET',
            'path' => 'api/v2/open/products',
            'status_code' => 429,
            'ip' => '203.0.113.10',
            'duration_ms' => 1,
            'request_id' => 'monitor-pre-auth-429',
            'business_code' => 42900,
            'created_at' => $now->copy()->subMinutes(7),
        ]);
        $log($userA->id, $keyA->id, 200, 1);

        $monitor = app(ApiMonitor::class);
        $forUser = $monitor->forUser($userA->id, ['days' => 1]);
        foreach (['trend', 'summary', 'codes', 'recent', 'slow', 'keys', 'users', 'routes'] as $field) {
            $this->assertArrayHasKey($field, $forUser, "既有字段 {$field} 不得缺失");
        }
        $this->assertSame(3, (int) $forUser['summary']['calls']);
        $this->assertCount(2, $forUser['alerts']);
        $this->assertSame((int) $keyA->id, $forUser['alerts'][0]['key_id']);
        $this->assertSame('server_recovered', $forUser['alerts'][0]['event']);
        $this->assertSame('server', $forUser['alerts'][1]['event']);
        $this->assertSame([], $forUser['users']);
        $this->assertNull($forUser['limit']);

        $adminScoped = $monitor->forAdmin(['days' => 1, 'user_id' => $userA->id]);
        $this->assertCount(2, $adminScoped['alerts']);
        $this->assertNull($adminScoped['limit'], '按用户筛选时不得展示全站平台限流状态');

        $adminAll = $monitor->forAdmin(['days' => 1]);
        $this->assertCount(3, $adminAll['alerts']);
        $this->assertSame(5, (int) $adminAll['summary']['calls']);
        $this->assertNotNull($adminAll['limit']);
        $this->assertSame(
            $now->copy()->subMinutes(7)->format('Y-m-d H:i:s'),
            $adminAll['limit']['time']
        );
        $this->assertTrue($adminAll['limit']['quiet']);
    }
}
