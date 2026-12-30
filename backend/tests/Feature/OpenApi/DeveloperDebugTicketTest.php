<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Models\Setting;
use App\Models\User;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 在线 Debug 票据：默认关闭、一次性/过期、userId/keyId/scope/IP/path/template/release 绑定，
 * 禁止写操作与跨用户签发。与 console 模式并存互不串用。
 */
final class DeveloperDebugTicketTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::setValues('open_api', ['enabled' => '1']);
    }

    public function test_debug_is_default_closed_then_explicitly_enabled_and_bearer_still_works(): void
    {
        $owner = $this->createUser();
        [$key, $plain] = app(ApiKeyService::class)->createForUser($owner, 'debug key', ['products' => 'read']);
        $release = $this->publishDocs();
        Sanctum::actingAs($owner);

        $this->withToken($plain)->getJson('/api/v2/open/products')->assertOk();
        $this->flushHeaders();
        $this->getJson('/api/v2/client/developer/catalog')->assertOk()->assertJsonPath('data.live', []);
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/open/products',
            'release' => $release,
        ])->assertForbidden()->assertJsonPath('code', 40300);

        Setting::setValues('open_api', ['enabled' => '1', 'debug_enabled' => '1']);
        $catalog = $this->getJson('/api/v2/client/developer/catalog')->assertOk();
        $this->assertContains('/api/v2/open/products', $catalog->json('data.live'));
        $this->assertStringNotContainsString('draft_body', (string) $catalog->getContent());

        $ticket = (string) $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/open/products',
            'release' => $release,
        ])->assertOk()->json('data.ticket');
        $this->assertStringStartsWith('debug.', $ticket);
        $this->withToken($ticket)->getJson('/api/v2/open/products')->assertOk();
    }

    public function test_debug_ticket_is_single_use_expiring_and_bound_to_owner_scope_path_ip_and_release(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'debug_enabled' => '1']);
        $owner = $this->createUser();
        $this->owner = $owner;
        $other = $this->createUser();
        [$key] = app(ApiKeyService::class)->createForUser($owner, 'debug key', ['products' => 'read']);
        $release = $this->publishDocs();
        Sanctum::actingAs($owner);

        // 跨用户不能为别人的 key 签发；缺 scope 的路径拒绝；错误 release 冲突。
        Sanctum::actingAs($other);
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/open/products',
            'release' => $release,
        ])->assertForbidden();
        Sanctum::actingAs($owner);
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/open/balance',
            'release' => $release,
        ])->assertForbidden();
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/open/products',
            'release' => $release + 1,
        ])->assertStatus(409);

        // 单次使用。
        $ticket = $this->issueTicket((int) $key->id, '/api/v2/open/products', $release);
        $this->withToken($ticket)->getJson('/api/v2/open/products')->assertOk();
        $this->flushHeaders();
        $this->withToken($ticket)->getJson('/api/v2/open/products')->assertUnauthorized();
        $this->flushHeaders();

        // 45 秒后过期。
        $ticket = $this->issueTicket((int) $key->id, '/api/v2/open/products', $release);
        $this->travel(46)->seconds();
        $this->withToken($ticket)->getJson('/api/v2/open/products')->assertUnauthorized();
        $this->flushHeaders();

        // path 篡改：给 products 的票据请求 orders。
        $ticket = $this->issueTicket((int) $key->id, '/api/v2/open/products', $release);
        $this->withToken($ticket)->getJson('/api/v2/open/orders')->assertUnauthorized();
        $this->flushHeaders();

        // IP 绑定：同一票据从另一 IP 发出拒绝。
        $ticket = $this->issueTicket((int) $key->id, '/api/v2/open/products', $release);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->withToken($ticket)
            ->getJson('/api/v2/open/products')
            ->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->flushHeaders();

        // 发布新 release 后旧票据失效；旧版本号不能再签发。
        $ticket = $this->issueTicket((int) $key->id, '/api/v2/open/products', $release);
        $docs = app(OpenApiDocumentationService::class);
        $newRelease = $docs->publish((int) $docs->state()['revision'], '第二版', null);
        $this->withToken($ticket)->getJson('/api/v2/open/products')->assertUnauthorized();
        $this->flushHeaders();
        Sanctum::actingAs($owner);
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/open/products',
            'release' => $release,
        ])->assertStatus(409);
        $ticket = $this->issueTicket((int) $key->id, '/api/v2/open/products', (int) $newRelease['release_no']);
        $this->withToken($ticket)->getJson('/api/v2/open/products')->assertOk();
        $this->flushHeaders();

    }

    public function test_debug_ticket_rejects_writes_and_ip_restricted_key_and_non_whitelisted_path(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'debug_enabled' => '1']);
        $owner = $this->createUser();
        $this->owner = $owner;
        [$key] = app(ApiKeyService::class)->createForUser($owner, 'orders debug', ['orders' => 'read']);
        [$ipKey] = app(ApiKeyService::class)->createForUser($owner, 'ip debug', ['products' => 'read'], null, ['10.9.9.9']);
        $release = $this->publishDocs();
        Sanctum::actingAs($owner);

        // 签发只读 GET 订单票据后用于 POST /orders：level=write 不匹配，401 且票据被消费。
        $ticket = $this->issueTicket((int) $key->id, '/api/v2/open/orders', $release);
        $this->withToken($ticket)->postJson('/api/v2/open/orders', [])->assertUnauthorized();
        $this->flushHeaders();
        $this->withToken($ticket)->getJson('/api/v2/open/orders')->assertUnauthorized();

        // 写路径/非白名单路径无法签发。
        Sanctum::actingAs($owner);
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/open/orders',
            'release' => $release,
        ])->assertOk();
        $this->flushHeaders();
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/open/services/power',
            'release' => $release,
        ])->assertForbidden(); // 非白名单/写路径绝不能签发
        Sanctum::actingAs($owner);
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $key->id,
            'path' => '/api/v2/admin/open-api/docs',
            'release' => $release,
        ])->assertForbidden();
        $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => (int) $ipKey->id,
            'path' => '/api/v2/open/products',
            'release' => $release,
        ])->assertForbidden();

        // console 路由不接受 debug Bearer 作为登录态。
        $ticket = $this->issueTicket((int) $key->id, '/api/v2/open/orders', $release);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->withToken($ticket)->getJson("/api/v2/client/developer/keys/{$key->id}/batches")->assertUnauthorized();
    }

    private function issueTicket(int $keyId, string $path, int $release): string
    {
        $this->flushHeaders();
        Sanctum::actingAs($this->owner);

        return (string) $this->postJson('/api/v2/client/developer/ticket', [
            'key_id' => $keyId,
            'path' => $path,
            'release' => $release,
        ])->assertOk()->json('data.ticket');
    }

    private function publishDocs(): int
    {
        $docs = app(OpenApiDocumentationService::class);
        $sync = $docs->syncDraft();
        $release = $docs->publish((int) $sync['revision'], '调试测试发布', null);

        return (int) $release['release_no'];
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'email' => "debug-ticket-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Debug Ticket User',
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
}
