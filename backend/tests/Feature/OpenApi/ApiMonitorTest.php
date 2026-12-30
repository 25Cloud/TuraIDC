<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Http\Middleware\AuthenticateApiKey;
use App\Models\AdminUser;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\ApiKeyUsageLogService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

final class ApiMonitorTest extends TestCase
{
    use DatabaseTransactions;

    private const CLIENT = '/api/v2/client/api-keys/monitor';

    private const ADMIN = '/api/v2/admin/open-api/monitor';

    protected function setUp(): void
    {
        parent::setUp();

        // 固定到 12:30，验证 1 天窗按小时补零为 13 个桶（0:00..12:00）。
        $this->travelTo(now()->setDate(2032, 2, 2)->setTime(12, 30));
        Setting::setValues('open_api', ['enabled' => '1']);
    }

    private function user(): User
    {
        return User::query()->create([
            'email' => bin2hex(random_bytes(6)).'@example.test',
            'password' => bin2hex(random_bytes(16)),
            'status' => 1,
            'nickname' => '监控测试',
        ]);
    }

    private function admin(string $permission): AdminUser
    {
        $name = 'monitor-'.bin2hex(random_bytes(5));
        $role = Role::query()->create(['name' => $name, 'label' => $name, 'permissions' => [$permission]]);
        $admin = AdminUser::query()->create([
            'username' => $name,
            'password' => bin2hex(random_bytes(16)),
            'role_id' => $role->id,
            'email' => $name.'@example.test',
            'status' => 1,
        ]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * @param  array<string, string>  $scopes
     * @return array{0: ApiKey, 1: string}
     */
    private function key(User $user, string $name = '监控密钥', array $scopes = ['products' => 'read']): array
    {
        return app(ApiKeyService::class)->createForUser($user, $name, $scopes);
    }

    private function log(
        int $owner,
        int $key,
        int $status,
        int $ms,
        int $age = 0,
        ?string $requestId = 'auto',
        ?int $business = null,
        string $channel = ApiKeyUsageLog::CHANNEL_OPEN_API,
        string $method = 'GET',
        ?string $path = null,
    ): void {
        ApiKeyUsageLog::query()->forceCreate([
            'api_key_id' => $key,
            'user_id' => $owner,
            'channel' => $channel,
            'method' => $method,
            'path' => $path ?? "api/v2/open/products/{$ms}/quotes",
            'status_code' => $status,
            'ip' => '203.0.113.10',
            'duration_ms' => $ms,
            'request_id' => $requestId === 'auto' ? "req-{$status}-{$ms}" : $requestId,
            'business_code' => $business,
            'created_at' => now()->subDays($age),
        ]);
    }

    private function middlewareRequest(string $plain, string $requestId): Request
    {
        return Request::create('/api/v2/open/keys/self', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$plain,
            'HTTP_X_REQUEST_ID' => $requestId,
            'REMOTE_ADDR' => '127.0.0.1',
        ]);
    }

    public function test_client_monitor_is_scoped_to_login_user_and_rejects_user_id(): void
    {
        $this->getJson(self::CLIENT)->assertUnauthorized();

        $owner = $this->user();
        [$key1] = $this->key($owner, '主密钥');
        [$key2] = $this->key($owner, '备用密钥');
        $other = $this->user();
        [$otherKey, $otherPlain] = $this->key($other, '他人密钥');

        // 本人 open_api 调用：200 / 422 / 429 / 500 / 旧行(503, request_id 与 business_code 为 NULL)。
        $this->log($owner->id, $key1->id, 200, 12, 0, 'req-12', 0, path: 'api/v2/open/products/101/quotes');
        $this->log($owner->id, $key1->id, 422, 24, 0, 'req-24', 42200, path: 'api/v2/open/products/102/quotes');
        $this->log($owner->id, $key2->id, 429, 9, 0, 'req-9', 42900, path: 'api/v2/open/products/103/quotes');
        $this->log($owner->id, $key1->id, 500, 36, 0, 'req-36', 50000, path: 'api/v2/open/products/104/quotes');
        $this->log($owner->id, $key1->id, 503, 40, 0, null, null, path: 'api/v2/open/orders');

        // 他人数据、无效密钥的未归属 401、以及另一条渠道（魔方财务上游），都不应计入本人。
        $this->log($other->id, $otherKey->id, 500, 42, 0, 'req-42', 50000);
        $this->log(0, 0, 401, 50, 0, 'req-50', 40100);
        $this->log($owner->id, 0, 500, 30, 0, 'req-z', 50000, channel: ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM);

        Sanctum::actingAs($owner);
        $response = $this->getJson(self::CLIENT)->assertOk();
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $response
            ->assertJsonPath('data.summary.calls', 5)
            ->assertJsonPath('data.summary.success', 1)
            ->assertJsonPath('data.summary.failures', 4)
            ->assertJsonPath('data.summary.success_rate', 20)
            ->assertJsonPath('data.summary.avg_ms', 24)
            ->assertJsonPath('data.summary.p95', 40)
            ->assertJsonPath('data.summary.limited', 1)
            ->assertJsonPath('data.summary.server_errors', 2)
            ->assertJsonPath('data.summary.unassigned', 0)
            ->assertJsonPath('data.summary.sample', 5)
            ->assertJsonCount(13, 'data.trend')
            ->assertJsonPath('data.trend.12.calls', 5)
            ->assertJsonPath('data.trend.12.failures', 4)
            ->assertJsonPath('data.trend.12.limited', 1)
            ->assertJsonPath('data.trend.12.server_errors', 2)
            ->assertJsonPath('data.trend.12.unassigned', 0)
            ->assertJsonPath('data.trend.12.avg_ms', 24)
            ->assertJsonPath('data.routes.0.route', 'GET /api/v2/open/products/{id}/quotes')
            ->assertJsonPath('data.routes.0.calls', 4)
            ->assertJsonPath('data.routes.0.failures', 3)
            ->assertJsonPath('data.routes.0.avg_ms', 20)
            ->assertJsonPath('data.keys.0.name', '主密钥')
            ->assertJsonPath('data.keys.0.calls', 4)
            ->assertJsonPath('data.keys.0.failures', 3)
            ->assertJsonPath('data.keys.1.name', '备用密钥')
            ->assertJsonCount(0, 'data.users')
            ->assertJsonCount(4, 'data.recent')
            ->assertJsonCount(5, 'data.slow')
            ->assertJsonPath('data.recent.0.status', 503)
            ->assertJsonPath('data.recent.0.business', null)
            ->assertJsonPath('data.recent.0.request_id', null)
            ->assertJsonPath('data.recent.1.status', 500)
            ->assertJsonPath('data.recent.1.request_id', 'req-36')
            ->assertJsonMissingPath('data.recent.0.user_id')
            ->assertJsonMissingPath('data.recent.0.ip')
            ->assertJsonMissingPath('data.keys.0.secret_hash')
            ->assertJsonMissingPath('data.keys.0.user_id')
            ->assertJsonPath('data.days', 1)
            ->assertJsonPath('data.bucket', 'hour');

        // 状态码 × 业务码分组：旧行 business_code=NULL 也要正常展示；zjmf_upstream 的 500 不计入。
        $this->assertSame([
            ['status' => 422, 'business' => 42200, 'calls' => 1],
            ['status' => 429, 'business' => 42900, 'calls' => 1],
            ['status' => 500, 'business' => 50000, 'calls' => 1],
            ['status' => 503, 'business' => null, 'calls' => 1],
        ], $response->json('data.codes'));

        // 慢调用取样本内最慢 10 条：顺序 40(503) → 36(500) → 24(422) → 12(200) → 9(429)。
        $this->assertSame([40, 36, 24, 12, 9], array_column($response->json('data.slow'), 'ms'));

        // 响应不得出现密钥明文/哈希、邮箱、IP 等敏感字段。
        $content = (string) $response->getContent();
        foreach ([$key1->secret_hash, $key2->secret_hash, $otherKey->secret_hash, $otherPlain, $owner->email, $other->email, '203.0.113.10'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $content);
        }

        // 单密钥 + 状态码筛选。
        $this->getJson(self::CLIENT.'?key_id='.$key2->id.'&status=429')->assertOk()
            ->assertJsonPath('data.summary.calls', 1)
            ->assertJsonPath('data.summary.limited', 1)
            ->assertJsonPath('data.summary.p95', 9)
            ->assertJsonPath('data.keys.0.name', '备用密钥')
            ->assertJsonCount(1, 'data.codes')
            ->assertJsonPath('data.codes.0.status', 429)
            ->assertJsonPath('data.codes.0.business', 42900)
            ->assertJsonCount(1, 'data.recent')
            ->assertJsonPath('data.recent.0.request_id', 'req-9');

        // 传入他人密钥编号：只得到空统计，绝不回填他人密钥名。
        $this->getJson(self::CLIENT.'?key_id='.$otherKey->id)->assertOk()
            ->assertJsonPath('data.summary.calls', 0)
            ->assertJsonPath('data.summary.success_rate', null)
            ->assertJsonPath('data.summary.avg_ms', null)
            ->assertJsonPath('data.summary.p95', null)
            ->assertJsonPath('data.summary.sample', 0)
            ->assertJsonCount(0, 'data.keys')
            ->assertJsonCount(0, 'data.recent')
            ->assertJsonCount(0, 'data.slow')
            ->assertJsonCount(0, 'data.routes');

        // 状态码筛选只影响统计范围（500 不含 503）。
        $this->getJson(self::CLIENT.'?status=500')->assertOk()
            ->assertJsonPath('data.summary.calls', 1)
            ->assertJsonPath('data.summary.failures', 1)
            ->assertJsonPath('data.summary.server_errors', 1)
            ->assertJsonPath('data.recent.0.request_id', 'req-36');

        // 时间窗白名单与参数校验。
        $this->getJson(self::CLIENT.'?days=7')->assertOk()->assertJsonCount(7, 'data.trend');
        $this->getJson(self::CLIENT.'?days=30')->assertOk()->assertJsonCount(30, 'data.trend');
        $this->getJson(self::CLIENT.'?days=999')->assertUnprocessable();
        $this->getJson(self::CLIENT.'?status=399')->assertUnprocessable();
        $this->getJson(self::CLIENT.'?status=600')->assertUnprocessable();
        $this->getJson(self::CLIENT.'?key_id=0')->assertUnprocessable();
        $this->getJson(self::CLIENT.'?user_id='.$other->id)->assertUnprocessable();
        $this->getJson(self::CLIENT.'?user_id=')->assertUnprocessable();
        $this->getJson(self::CLIENT.'?user_id=0')->assertUnprocessable();

        // 切换登录人只能看到自己的数据。
        Sanctum::actingAs($other);
        $otherResponse = $this->getJson(self::CLIENT)->assertOk()
            ->assertJsonPath('data.summary.calls', 1)
            ->assertJsonPath('data.summary.failures', 1)
            ->assertJsonPath('data.keys.0.name', '他人密钥')
            ->assertJsonPath('data.recent.0.request_id', 'req-42');
        $this->assertSame((int) $otherKey->id, $otherResponse->json('data.keys.0.id'));
        $this->assertStringNotContainsString($owner->email, (string) $otherResponse->getContent());
        $this->assertStringNotContainsString($key1->secret_hash, (string) $otherResponse->getContent());
    }

    public function test_admin_monitor_uses_open_api_view_permission_and_reports_unassigned_traffic(): void
    {
        $this->getJson(self::ADMIN)->assertUnauthorized();

        // 无关权限必须被拒。
        $this->admin(AdminPermissions::LOG_LIST);
        $this->getJson(self::ADMIN)->assertForbidden();

        // 仅有开放 API 查看权限即可访问。
        $this->admin(AdminPermissions::OPEN_API_VIEW);

        $u12 = $this->user();
        $u13 = $this->user();
        [$k12, $p12] = $this->key($u12, '用户12的密钥');
        [$k13, $p13] = $this->key($u13, '用户13的密钥');

        $this->log($u12->id, $k12->id, 500, 15, 0, 'req-a1', 50000);
        $this->log($u13->id, $k13->id, 403, 18, 0, 'req-a2', 40300);
        $this->log(0, 0, 401, 30, 0, 'req-a3', 40100);
        $this->log($u13->id, $k13->id, 429, 22, 0, 'req-a4', 42900);
        $this->log($u12->id, $k12->id, 200, 8, 0, 'req-a5', 0);
        $this->log($u13->id, 0, 500, 50, 0, 'req-z1', 50000, channel: ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM);

        $response = $this->getJson(self::ADMIN)->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $response
            ->assertJsonPath('data.summary.calls', 5)
            ->assertJsonPath('data.summary.success', 1)
            ->assertJsonPath('data.summary.failures', 4)
            ->assertJsonPath('data.summary.success_rate', 20)
            ->assertJsonPath('data.summary.avg_ms', 19)
            ->assertJsonPath('data.summary.p95', 30)
            ->assertJsonPath('data.summary.limited', 1)
            ->assertJsonPath('data.summary.server_errors', 1)
            ->assertJsonPath('data.summary.unassigned', 1)
            ->assertJsonPath('data.summary.sample', 5)
            ->assertJsonPath('data.trend.12.calls', 5)
            ->assertJsonPath('data.trend.12.failures', 4)
            ->assertJsonPath('data.trend.12.limited', 1)
            ->assertJsonPath('data.trend.12.server_errors', 1)
            ->assertJsonPath('data.trend.12.unassigned', 1)
            ->assertJsonPath('data.keys.0.name', '用户12的密钥')
            ->assertJsonPath('data.keys.0.calls', 2)
            ->assertJsonPath('data.keys.0.failures', 1)
            ->assertJsonCount(2, 'data.users')
            ->assertJsonPath('data.users.0.id', $u12->id)
            ->assertJsonCount(4, 'data.recent')
            ->assertJsonPath('data.recent.0.user_id', $u13->id)
            ->assertJsonPath('data.recent.1.user_id', 0)
            ->assertJsonPath('data.recent.1.status', 401)
            ->assertJsonMissingPath('data.keys.0.secret_hash')
            ->assertJsonMissingPath('data.recent.0.ip');

        $this->assertSame([
            ['status' => 401, 'business' => 40100, 'calls' => 1],
            ['status' => 403, 'business' => 40300, 'calls' => 1],
            ['status' => 429, 'business' => 42900, 'calls' => 1],
            ['status' => 500, 'business' => 50000, 'calls' => 1],
        ], $response->json('data.codes'));

        $content = (string) $response->getContent();
        foreach ([$k12->secret_hash, $k13->secret_hash, $p12, $p13, $u12->email, $u13->email, '203.0.113.10'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $content);
        }

        // 管理端可按用户 + 密钥组合筛选；不匹配的组合返回空。
        $this->getJson(self::ADMIN.'?user_id='.$u12->id.'&key_id='.$k12->id)->assertOk()
            ->assertJsonPath('data.summary.calls', 2)
            ->assertJsonPath('data.keys.0.name', '用户12的密钥')
            ->assertJsonCount(1, 'data.users')
            ->assertJsonPath('data.users.0.id', $u12->id)
            ->assertJsonPath('data.recent.0.user_id', $u12->id)
            ->assertJsonPath('data.recent.0.request_id', 'req-a1');

        $this->getJson(self::ADMIN.'?user_id='.$u13->id.'&key_id='.$k12->id)->assertOk()
            ->assertJsonPath('data.summary.calls', 0)
            ->assertJsonPath('data.summary.success_rate', null)
            ->assertJsonCount(0, 'data.keys')
            ->assertJsonCount(0, 'data.users')
            ->assertJsonCount(0, 'data.recent');

        $this->getJson(self::ADMIN.'?status=429')->assertOk()
            ->assertJsonPath('data.summary.calls', 1)
            ->assertJsonPath('data.summary.limited', 1)
            ->assertJsonPath('data.codes.0.status', 429);

        $this->getJson(self::ADMIN.'?days=7')->assertOk()->assertJsonCount(7, 'data.trend');
        $this->getJson(self::ADMIN.'?days=30')->assertOk()->assertJsonCount(30, 'data.trend');
        $this->getJson(self::ADMIN.'?days=2')->assertUnprocessable();
        $this->getJson(self::ADMIN.'?status=600')->assertUnprocessable();
        $this->getJson(self::ADMIN.'?user_id=0')->assertUnprocessable();
    }

    public function test_calendar_buckets_are_filled_and_sample_does_not_cap_totals(): void
    {
        $user = $this->user();
        [$key] = $this->key($user, '趋势测试');
        Sanctum::actingAs($user);

        // 7 天前 12:30（仅 30 天窗包含）、6 天前 12:30（7/30 天窗起点桶）、今天、以及未来时间（所有窗口排除）。
        $this->log($user->id, $key->id, 500, 20, 7, 'req-age7', 50000);
        $this->log($user->id, $key->id, 403, 21, 6, 'req-age6', 40300);
        $this->log($user->id, $key->id, 200, 10, 0, 'req-today', 0, path: 'api/v2/open/products/5');
        $this->log($user->id, $key->id, 404, 99, -1, 'req-future', 40400);

        $row = (array) DB::table('api_key_usage_logs')->where('request_id', 'req-today')->first();
        unset($row['id']);
        DB::table('api_key_usage_logs')->insert(array_fill(0, 2000, $row));

        $today = $this->getJson(self::CLIENT)->assertOk()
            ->assertJsonCount(13, 'data.trend')
            ->assertJsonPath('data.summary.calls', 2001)
            ->assertJsonPath('data.summary.failures', 0)
            ->assertJsonPath('data.summary.server_errors', 0)
            ->assertJsonPath('data.summary.sample', 2000)
            ->assertJsonPath('data.summary.p95', 10)
            ->assertJsonPath('data.summary.avg_ms', 10)
            ->assertJsonPath('data.trend.12.calls', 2001)
            ->assertJsonPath('data.trend.12.failures', 0)
            ->assertJsonPath('data.routes.0.calls', 2000)
            ->assertJsonPath('data.routes.0.route', 'GET /api/v2/open/products/{id}');
        $this->assertEquals(100.0, (float) $today->json('data.summary.success_rate'));

        $week = $this->getJson(self::CLIENT.'?days=7')->assertOk()
            ->assertJsonCount(7, 'data.trend')
            ->assertJsonPath('data.summary.calls', 2002)
            ->assertJsonPath('data.summary.failures', 1)
            ->assertJsonPath('data.summary.server_errors', 0)
            ->assertJsonPath('data.summary.limited', 0)
            ->assertJsonPath('data.summary.sample', 2000)
            ->assertJsonPath('data.trend.0.calls', 1)
            ->assertJsonPath('data.trend.0.failures', 1)
            ->assertJsonPath('data.trend.0.server_errors', 0)
            ->assertJsonPath('data.trend.1.calls', 0)
            ->assertJsonPath('data.trend.1.failures', 0)
            ->assertJsonPath('data.trend.1.avg_ms', null)
            ->assertJsonPath('data.trend.1.success_rate', null)
            ->assertJsonPath('data.trend.6.calls', 2001)
            ->assertJsonPath('data.trend.6.failures', 0);
        $this->assertEquals(99.95, round((float) $week->json('data.summary.success_rate'), 2));

        $this->getJson(self::CLIENT.'?days=30')->assertOk()
            ->assertJsonCount(30, 'data.trend')
            ->assertJsonPath('data.summary.calls', 2003)
            ->assertJsonPath('data.summary.failures', 2)
            ->assertJsonPath('data.summary.server_errors', 1)
            ->assertJsonPath('data.summary.sample', 2000)
            ->assertJsonPath('data.trend.22.calls', 1)
            ->assertJsonPath('data.trend.22.failures', 1)
            ->assertJsonPath('data.trend.22.server_errors', 1)
            ->assertJsonPath('data.trend.23.calls', 1)
            ->assertJsonPath('data.trend.23.failures', 1)
            ->assertJsonPath('data.trend.23.server_errors', 0)
            ->assertJsonPath('data.trend.24.calls', 0)
            ->assertJsonPath('data.trend.29.calls', 2001);
    }

    public function test_middleware_records_request_id_business_code_and_exception_paths(): void
    {
        $user = $this->user();
        [$productsKey, $productsPlain] = $this->key($user, '中间件测试', ['products' => 'read']);
        [$ordersKey, $ordersPlain] = $this->key($user, '下单测试', ['orders' => 'write']);

        // 1) 成功响应：记录 200 + 业务码 0 + 请求编号，且不落密钥明文。
        $ok = $this->withToken($productsPlain)
            ->withHeader('X-Request-Id', 'trace-ok-001')
            ->getJson('/api/v2/open/keys/self')
            ->assertOk()
            ->assertJsonPath('code', 0);
        $this->assertSame('trace-ok-001', $ok->headers->get('X-Request-Id'));

        $log = ApiKeyUsageLog::query()->where('request_id', 'trace-ok-001')->firstOrFail();
        $this->assertSame((int) $productsKey->id, (int) $log->api_key_id);
        $this->assertSame((int) $user->id, (int) $log->user_id);
        $this->assertSame(ApiKeyUsageLog::CHANNEL_OPEN_API, (string) $log->channel);
        $this->assertSame('GET', (string) $log->method);
        $this->assertSame('api/v2/open/keys/self', (string) $log->path);
        $this->assertSame(200, (int) $log->status_code);
        $this->assertSame(0, (int) $log->business_code);
        $this->assertGreaterThanOrEqual(0, (int) $log->duration_ms);
        $encoded = (string) json_encode($log->getAttributes());
        $this->assertStringNotContainsString($productsPlain, $encoded);
        $this->assertStringNotContainsString($productsKey->secret_hash, $encoded);

        // 2) 未传 X-Request-Id 时自动生成，并与响应头保持一致。
        $auto = $this->withToken($productsPlain)->getJson('/api/v2/open/keys/self')->assertOk();
        $generatedId = (string) $auto->headers->get('X-Request-Id');
        $this->assertNotSame('', $generatedId);
        $autoLog = ApiKeyUsageLog::query()->where('request_id', $generatedId)->firstOrFail();
        $this->assertSame(200, (int) $autoLog->status_code);
        $this->assertSame(0, (int) $autoLog->business_code);

        // 3) 业务异常（scope 不足）：403/40300，归属到实际密钥，原响应保持原样。
        $this->withToken($productsPlain)
            ->withHeader('X-Request-Id', 'trace-403-001')
            ->getJson('/api/v2/open/balance')
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);
        $forbidden = ApiKeyUsageLog::query()->where('request_id', 'trace-403-001')->firstOrFail();
        $this->assertSame((int) $productsKey->id, (int) $forbidden->api_key_id);
        $this->assertSame((int) $user->id, (int) $forbidden->user_id);
        $this->assertSame(403, (int) $forbidden->status_code);
        $this->assertSame(40300, (int) $forbidden->business_code);

        // 4) 无效密钥：401/40100，api_key_id=0 进入「未归属」，明文不入库。
        $invalidSecret = 'tura-invalid-secret-marker-xyz';
        $this->withHeader('Authorization', 'Bearer '.$invalidSecret)
            ->withHeader('X-Request-Id', 'trace-401-001')
            ->getJson('/api/v2/open/keys/self')
            ->assertStatus(401)
            ->assertJsonPath('code', 40100);
        $unauthorized = ApiKeyUsageLog::query()->where('request_id', 'trace-401-001')->firstOrFail();
        $this->assertSame(0, (int) $unauthorized->api_key_id);
        $this->assertSame(0, (int) $unauthorized->user_id);
        $this->assertSame(401, (int) $unauthorized->status_code);
        $this->assertSame(40100, (int) $unauthorized->business_code);
        $this->assertStringNotContainsString($invalidSecret, (string) json_encode($unauthorized->getAttributes()));

        // 5) 参数校验异常（ValidationException）：422/42200，且请求体绝不落入审计。
        $bodyMarker = 'super-secret-body-marker-xyz';
        $this->withHeader('Authorization', 'Bearer '.$ordersPlain)
            ->withHeader('X-Request-Id', 'trace-422-001')
            ->postJson('/api/v2/open/orders', ['note' => $bodyMarker])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
        $validation = ApiKeyUsageLog::query()->where('request_id', 'trace-422-001')->firstOrFail();
        $this->assertSame((int) $ordersKey->id, (int) $validation->api_key_id);
        $this->assertSame('POST', (string) $validation->method);
        $this->assertSame('api/v2/open/orders', (string) $validation->path);
        $this->assertSame(422, (int) $validation->status_code);
        $this->assertSame(42200, (int) $validation->business_code);
        $this->assertStringNotContainsString($bodyMarker, (string) json_encode($validation->getAttributes()));

        // 6) 429 与未知异常仍记录对应状态/业务码后原样抛出。
        $middleware = $this->app->make(AuthenticateApiKey::class);

        try {
            $middleware->handle(
                $this->middlewareRequest($productsPlain, 'trace-429-direct'),
                static function (): never {
                    throw new ThrottleRequestsException('too many attempts');
                },
                'products',
                'read',
            );
            $this->fail('限流异常应原样抛出');
        } catch (ThrottleRequestsException) {
            // 预期：由全局异常处理器渲染 429。
        }
        $throttled = ApiKeyUsageLog::query()->where('request_id', 'trace-429-direct')->firstOrFail();
        $this->assertSame(429, (int) $throttled->status_code);
        $this->assertSame(42900, (int) $throttled->business_code);
        $this->assertSame((int) $productsKey->id, (int) $throttled->api_key_id);

        try {
            $middleware->handle(
                $this->middlewareRequest($productsPlain, 'trace-500-direct'),
                static function (): never {
                    throw new RuntimeException('boom');
                },
                'products',
                'read',
            );
            $this->fail('未知异常应原样抛出');
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }
        $failed = ApiKeyUsageLog::query()->where('request_id', 'trace-500-direct')->firstOrFail();
        $this->assertSame(500, (int) $failed->status_code);
        $this->assertSame(50000, (int) $failed->business_code);
        $this->assertSame((int) $productsKey->id, (int) $failed->api_key_id);
        $this->assertSame((int) $user->id, (int) $failed->user_id);
    }

    public function test_audit_write_failure_does_not_affect_original_response(): void
    {
        $user = $this->user();
        [$key, $plain] = $this->key($user, '审计写入失败', ['products' => 'read']);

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
                throw new RuntimeException('database unavailable');
            }
        });

        // 成功路径：审计写库抛异常，原响应仍是 200 + code=0。
        $ok = $this->withToken($plain)
            ->withHeader('X-Request-Id', 'trace-db-down-ok')
            ->getJson('/api/v2/open/keys/self')
            ->assertOk()
            ->assertJsonPath('code', 0);
        $this->assertSame('trace-db-down-ok', $ok->headers->get('X-Request-Id'));
        $this->assertFalse(ApiKeyUsageLog::query()->where('request_id', 'trace-db-down-ok')->exists());

        // 业务异常路径：原响应仍是 401 + code=40100，而不是 500。
        $this->withHeader('Authorization', 'Bearer tura-invalid-db-down')
            ->withHeader('X-Request-Id', 'trace-db-down-401')
            ->getJson('/api/v2/open/keys/self')
            ->assertStatus(401)
            ->assertJsonPath('code', 40100);

        // 鉴权失败原响应不受影响，密钥仍可正常使用。
        $this->assertSame((int) $key->id, (int) ApiKey::query()->findOrFail($key->id)->id);
    }
}
