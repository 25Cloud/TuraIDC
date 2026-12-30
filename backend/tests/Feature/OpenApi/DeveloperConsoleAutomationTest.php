<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Models\ApiKey;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\OpenBatchService;
use App\Services\OpenApi\OpenWebhookTransport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 登录态开发者控制台自动化代理：consoleKey 归属/有效期/scope/IP/账号检查，
 * 复用 Round4 OpenBatch/OpenWebhook 控制器且只能操作 consoleKey 自己拥有的记录。
 */
final class DeveloperConsoleAutomationTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private User $other;

    private ConsoleAutomationTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '120', 'write_rate_limit' => '100']);
        $this->owner = $this->createUser();
        $this->other = $this->createUser();
        $this->transport = new ConsoleAutomationTransport;
        $this->app->instance(OpenWebhookTransport::class, $this->transport);
    }

    public function test_console_proxy_requires_login_and_owned_active_key_with_scope_and_ip(): void
    {
        [$ownerKey] = $this->createKey($this->owner, '有效 consoleKey', $this->allScopes());
        [$otherKey] = $this->createKey($this->other, '他人 consoleKey', $this->allScopes());
        [$disabledKey] = $this->createKey($this->owner, '停用 consoleKey', $this->allScopes());
        $disabledKey->forceFill(['status' => ApiKey::STATUS_DISABLED])->save();
        [$expiredKey] = app(ApiKeyService::class)->createForUser(
            $this->owner,
            '过期 consoleKey',
            $this->allScopes(),
            now()->subMinute()->toDateTimeString()
        );
        [$limitedScopeKey] = $this->createKey($this->owner, '缺 scope', ['products' => 'read']);
        [$ipKey] = app(ApiKeyService::class)->createForUser(
            $this->owner,
            'IP 限制',
            $this->allScopes(),
            null,
            ['10.9.9.9']
        );
        $url = '/api/v2/client/developer/keys/%d/batches';

        $this->getJson(sprintf($url, $ownerKey->id))->assertUnauthorized();

        Sanctum::actingAs($this->owner);
        $this->getJson(sprintf($url, $ownerKey->id))->assertOk()->assertJsonPath('data.total', 0);
        foreach ([
            $otherKey,
            $disabledKey,
            $expiredKey,
            $limitedScopeKey,
            $ipKey,
        ] as $rejected) {
            $this->getJson(sprintf($url, $rejected->id))->assertForbidden()->assertJsonPath('code', 40300);
        }

        $disabledUser = $this->createUser();
        [$disabledUserKey] = $this->createKey($disabledUser, '停用账号', $this->allScopes());
        $disabledUser->forceFill(['status' => 0])->save();
        Sanctum::actingAs($disabledUser->fresh());
        $this->getJson(sprintf($url, $disabledUserKey->id))->assertForbidden()->assertJsonPath('code', 40300);
    }

    public function test_console_batch_proxy_is_scoped_to_console_key_ownership(): void
    {
        [$key1] = $this->createKey($this->owner, 'consoleKey 1', $this->allScopes());
        [$key2] = $this->createKey($this->owner, 'consoleKey 2', $this->allScopes());
        $service = $this->createService($this->owner);
        $batch = app(OpenBatchService::class)->submit(
            $key1,
            'batch_power',
            [
                'action' => 'on',
                'service_ids' => [(int) $service->id],
                'idempotency_key' => 'console-batch-'.Str::random(20),
            ],
            '127.0.0.1'
        );
        $batchId = (int) $batch['batch_id'];

        Sanctum::actingAs($this->owner);
        $base1 = "/api/v2/client/developer/keys/{$key1->id}";
        $base2 = "/api/v2/client/developer/keys/{$key2->id}";
        $this->getJson($base1.'/batches')->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.batch_id', $batchId);
        $this->getJson($base1."/batches/{$batchId}")->assertOk()
            ->assertJsonPath('data.batch_id', $batchId)
            ->assertJsonPath('data.counts.pending', 1);
        $this->getJson($base1."/batches/{$batchId}/items")->assertOk()
            ->assertJsonPath('data.list.0.service_id', (int) $service->id);

        $this->getJson($base2.'/batches')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson($base2."/batches/{$batchId}")->assertNotFound();
        $this->getJson($base2."/batches/{$batchId}/items")->assertNotFound();
        $this->postJson($base2."/batches/{$batchId}/cancel", $this->write(['confirm_batch_id' => $batchId]))
            ->assertNotFound();

        $this->postJson($base1."/batches/{$batchId}/cancel", $this->write(['confirm_batch_id' => $batchId]))
            ->assertOk()
            ->assertJsonPath('data.counts.cancelled', 1);
    }

    public function test_console_webhook_proxy_returns_signing_key_once_and_enforces_ownership(): void
    {
        [$key1] = $this->createKey($this->owner, 'consoleKey 1', $this->allScopes());
        [$key2] = $this->createKey($this->owner, 'consoleKey 2', $this->allScopes());
        Sanctum::actingAs($this->owner);
        $base1 = "/api/v2/client/developer/keys/{$key1->id}";
        $base2 = "/api/v2/client/developer/keys/{$key2->id}";

        $created = $this->postJson($base1.'/webhooks/create', $this->write([
            'events' => ['invoice.paid'],
            'endpoint' => 'https://receiver.example/console-hook',
        ]))->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.host', 'receiver.example');
        $webhookId = (int) $created->json('data.webhook_id');
        $secret = (string) $created->json('data.signing_key');
        $this->assertNotSame('', $secret);
        $stored = (string) DB::table('open_api_webhooks')->where('id', $webhookId)->value('signing_key');
        $this->assertNotSame($secret, $stored);
        $this->assertSame($secret, Crypt::decryptString($stored));

        $this->getJson($base1.'/webhooks')->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonMissingPath('data.list.0.signing_key')
            ->assertDontSee($secret)
            ->assertDontSee('/console-hook');
        $this->getJson($base1."/webhooks/{$webhookId}")->assertOk()
            ->assertJsonPath('data.webhook_id', $webhookId)
            ->assertJsonMissingPath('data.signing_key')
            ->assertDontSee($secret);
        $this->getJson($base1."/webhooks/{$webhookId}/deliveries")->assertOk()
            ->assertJsonPath('data.total', 0);

        $confirm = ['confirm_webhook_id' => $webhookId];
        foreach ([
            ['get', $base2."/webhooks/{$webhookId}"],
            ['get', $base2."/webhooks/{$webhookId}/deliveries"],
        ] as [$method, $url]) {
            $this->getJson($url)->assertNotFound();
        }
        foreach ([
            ['verify', $base2."/webhooks/{$webhookId}/verify"],
            ['pause', $base2."/webhooks/{$webhookId}/pause"],
            ['revoke', $base2."/webhooks/{$webhookId}/revoke"],
        ] as [$action, $url]) {
            $this->postJson($url, $this->write($confirm))->assertNotFound();
        }
        $this->postJson($base2."/webhooks/{$webhookId}/deliveries/1/retry", $this->write($confirm + [
            'confirm_delivery_id' => 1,
        ]))->assertNotFound();

        // consoleKey 已由认证中间件消费：带 consoleKey 路由参数的列表/创建请求可正常校验业务字段。
        $this->postJson($base1.'/webhooks/create', $this->write([
            'events' => ['orders'],
            'endpoint' => 'https://receiver.example/hook-2',
        ]))->assertUnprocessable();
    }

    /** @return array<string, string> */
    private function allScopes(): array
    {
        return array_fill_keys(ApiKeyService::AUTOMATION_READ_SCOPES, 'read')
            + array_fill_keys(ApiKeyService::AUTOMATION_WRITE_SCOPES, 'write')
            + ['services' => 'read', 'orders' => 'read', 'products' => 'read'];
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'email' => "developer-console-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Developer Console',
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
    private function createKey(User $user, string $name, array $scopes): array
    {
        return app(ApiKeyService::class)->createForUser($user, $name, $scopes);
    }

    private function createService(User $owner): Service
    {
        $product = Product::query()->create([
            'name' => 'Console Product '.bin2hex(random_bytes(3)),
            'product_type' => ProductType::CLOUD_SERVER,
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 3,
            'status' => 1,
            'pay_type' => 'recurring',
            'auto_setup' => 0,
        ]);

        return Service::query()->create([
            'user_id' => (int) $owner->id,
            'product_id' => (int) $product->id,
            'name' => 'Console Service '.bin2hex(random_bytes(3)),
            'domain' => 'console-'.bin2hex(random_bytes(3)).'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 1,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function write(array $data = []): array
    {
        return $data + ['confirm' => true, 'idempotency_key' => (string) Str::uuid()];
    }
}

/**
 * 仅用于控制台创建校验的 Webhook 传输替身：固定公网解析、不真正联网。
 */
final class ConsoleAutomationTransport extends OpenWebhookTransport
{
    protected function resolveCallbackAddresses(string $host): array
    {
        return ['1.1.1.1'];
    }

    protected function post(string $url, string $body, array $headers, array $options): array
    {
        return [204, ''];
    }
}
