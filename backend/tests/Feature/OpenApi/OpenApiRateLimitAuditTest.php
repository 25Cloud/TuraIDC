<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Http\Middleware\AuditOpenApi;
use App\Http\Middleware\WebApplicationFirewall;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\ApiKeyUsageLogService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

final class OpenApiRateLimitAuditTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '60', 'write_rate_limit' => '30']);
        config()->set('waf.enabled', true);
        config()->set('waf.observe_only', false);
    }

    private function user(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'email' => "open-api-limit-{$suffix}@example.com",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => '限流审计测试用户',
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
        return app(ApiKeyService::class)->createForUser($user, '限流审计密钥', $scopes);
    }

    public function test_read_limit_returns_retry_headers_and_writes_single_unassigned_audit_row(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '1']);
        $user = $this->user();
        [$key, $plain] = $this->key($user);

        $this->withToken($plain)
            ->withHeader('X-Request-Id', 'limit-read-first')
            ->getJson('/api/v2/open/products')
            ->assertOk()
            ->assertHeader('X-Request-Id', 'limit-read-first');

        // 人为把上次使用时间改旧：触发限流 429 时不得解析/更新这枚密钥。
        DB::table('api_keys')->where('id', $key->id)->update(['last_used_at' => '2020-01-01 00:00:00']);

        $response = $this->withToken($plain)
            ->withHeader('X-Request-Id', 'limit-read-429')
            ->getJson('/api/v2/open/products?marker='.urlencode('hidden-query-marker'))
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Limit', '1')
            ->assertHeader('X-Request-Id', 'limit-read-429')
            ->assertJsonPath('code', 42900)
            ->assertJsonPath('message', '请求过于频繁，请稍后再试');

        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertNotNull($response->headers->get('X-RateLimit-Remaining'));

        $rows = ApiKeyUsageLog::query()->where('request_id', 'limit-read-429')->get();
        $this->assertCount(1, $rows, '同一请求只应有一条审计记录');
        $row = $rows->first();
        $this->assertSame(0, (int) $row->api_key_id);
        $this->assertSame(0, (int) $row->user_id);
        $this->assertSame('GET', (string) $row->method);
        $this->assertSame('api/v2/open/products', (string) $row->path);
        $this->assertSame(429, (int) $row->status_code);
        $this->assertSame(42900, (int) $row->business_code);
        $this->assertSame(ApiKeyUsageLog::CHANNEL_OPEN_API, (string) $row->channel);
        $this->assertSame('127.0.0.1', (string) $row->ip);

        $attributes = (string) json_encode($row->getAttributes());
        $this->assertStringNotContainsString($plain, $attributes);
        $this->assertStringNotContainsString('hidden-query-marker', $attributes);
        $this->assertSame(
            '2020-01-01 00:00:00',
            (string) DB::table('api_keys')->where('id', $key->id)->value('last_used_at')
        );
    }

    public function test_generated_request_id_is_shared_by_429_response_and_audit(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '1']);

        // 首个请求不带令牌也没有 X-Request-Id，由认证链路生成并走 401。
        $first = $this->getJson('/api/v2/open/products')->assertStatus(401);
        $this->assertNotEmpty($first->headers->get('X-Request-Id'));

        $limited = $this->getJson('/api/v2/open/products')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 42900);

        $requestId = (string) $limited->headers->get('X-Request-Id');
        $this->assertNotEmpty($requestId);

        $rows = ApiKeyUsageLog::query()->where('request_id', $requestId)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(429, (int) $rows->first()->status_code);
        $this->assertSame(42900, (int) $rows->first()->business_code);
    }

    public function test_overlong_request_id_is_truncated_consistently_with_existing_rule(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '1']);
        $longId = str_repeat('a', 80);
        $expected = str_repeat('a', 64);

        $this->withHeader('X-Request-Id', $longId)->getJson('/api/v2/open/products')->assertStatus(401);

        $limited = $this->withHeader('X-Request-Id', $longId)
            ->getJson('/api/v2/open/products')
            ->assertStatus(429)
            ->assertHeader('X-Request-Id', $expected)
            ->assertJsonPath('code', 42900);

        $this->assertSame($expected, $limited->headers->get('X-Request-Id'));
        $this->assertDatabaseHas('api_key_usage_logs', [
            'request_id' => $expected,
            'status_code' => 429,
            'business_code' => 42900,
            'api_key_id' => 0,
            'user_id' => 0,
        ]);
        $this->assertDatabaseMissing('api_key_usage_logs', [
            'request_id' => $longId,
        ]);
    }

    public function test_write_limit_returns_headers_and_audits_without_key_attribution(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '100', 'write_rate_limit' => '1']);
        $user = $this->user();
        [$key, $plain] = $this->key($user, ['orders' => 'write']);

        $first = $this->withToken($plain)
            ->withHeader('X-Request-Id', 'limit-write-first')
            ->postJson('/api/v2/open/orders', ['note' => 'write-body-marker-1']);
        $this->assertNotSame(429, $first->status(), '首个写请求应通过写接口限流并进入认证');
        $this->assertSame((int) $key->id, (int) ApiKeyUsageLog::query()
            ->where('request_id', 'limit-write-first')->value('api_key_id'));

        DB::table('api_keys')->where('id', $key->id)->update(['last_used_at' => '2020-01-01 00:00:00']);

        $limited = $this->withToken($plain)
            ->withHeader('X-Request-Id', 'limit-write-429')
            ->postJson('/api/v2/open/orders?marker='.urlencode('hidden-write-query'), ['note' => 'write-body-marker-2'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Limit', '1')
            ->assertHeader('X-Request-Id', 'limit-write-429')
            ->assertJsonPath('code', 42900);

        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));

        $rows = ApiKeyUsageLog::query()->where('request_id', 'limit-write-429')->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame(0, (int) $row->api_key_id);
        $this->assertSame(0, (int) $row->user_id);
        $this->assertSame('POST', (string) $row->method);
        $this->assertSame('api/v2/open/orders', (string) $row->path);
        $this->assertSame(429, (int) $row->status_code);
        $this->assertSame(42900, (int) $row->business_code);

        $attributes = (string) json_encode($row->getAttributes());
        $this->assertStringNotContainsString($plain, $attributes);
        $this->assertStringNotContainsString('write-body-marker-2', $attributes);
        $this->assertStringNotContainsString('hidden-write-query', $attributes);
        $this->assertSame(
            '2020-01-01 00:00:00',
            (string) DB::table('api_keys')->where('id', $key->id)->value('last_used_at')
        );
    }

    public function test_waf_rejection_happens_before_audit_and_throttle_and_is_not_audited(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '1']);

        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === 'api/v2/open/products' && in_array('GET', $route->methods(), true));
        $this->assertNotNull($route);
        $middleware = app('router')->resolveMiddleware($route->gatherMiddleware());
        $wafIndex = array_search(WebApplicationFirewall::class, $middleware, true);
        $auditIndex = array_search(AuditOpenApi::class, $middleware, true);
        $throttleIndex = null;
        foreach ($middleware as $index => $name) {
            if (is_string($name) && str_starts_with($name, 'Illuminate\\Routing\\Middleware\\ThrottleRequests:open-api')) {
                $throttleIndex = $index;
                break;
            }
        }
        $this->assertIsInt($wafIndex);
        $this->assertIsInt($auditIndex);
        $this->assertIsInt($throttleIndex);
        $this->assertLessThan($auditIndex, $wafIndex, 'WAF 必须在审计中间件外层');
        $this->assertLessThan($throttleIndex, $auditIndex, '审计中间件必须在路由限流之前');

        $this->withHeader('User-Agent', 'sqlmap/1.7#stable')
            ->getJson('/api/v2/open/products')
            ->assertStatus(400)
            ->assertJsonPath('code', 40009);

        $this->assertSame(0, ApiKeyUsageLog::query()->count(), 'WAF 拦截不得写入开放接口审计');

        // WAF 拦截也不得消耗限流计数：限额 1 时首个正常请求仍应走到认证返回 401，而不是 429。
        $this->withHeader('User-Agent', 'Mozilla/5.0 TuraIDC Test')
            ->getJson('/api/v2/open/products')
            ->assertStatus(401)
            ->assertJsonPath('code', 40100);
        $this->assertSame(1, ApiKeyUsageLog::query()->count());
    }

    public function test_audit_write_failure_does_not_alter_original_429_response(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '1']);

        $this->getJson('/api/v2/open/products')->assertStatus(401);

        $this->app->instance(ApiKeyUsageLogService::class, new class extends ApiKeyUsageLogService
        {
            public function record(
                int $apiKeyId,
                int $userId,
                string $method,
                string $path,
                int $statusCode,
                string $ip,
                int $durationMs,
                string $channel = ApiKeyUsageLog::CHANNEL_OPEN_API,
                ?string $requestId = null,
                ?int $businessCode = null,
            ): ApiKeyUsageLog {
                throw new RuntimeException('audit database unavailable');
            }
        });

        $response = $this->withHeader('X-Request-Id', 'limit-read-audit-down')
            ->getJson('/api/v2/open/products')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Limit', '1')
            ->assertHeader('X-Request-Id', 'limit-read-audit-down')
            ->assertJsonPath('code', 42900)
            ->assertJsonPath('message', '请求过于频繁，请稍后再试');

        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }
}
