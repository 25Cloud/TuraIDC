<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Models\ApiKey;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use App\Rules\KnownApiScopeDomains;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\OpenBatchService;
use App\Services\OpenApi\OpenWebhookDispatcher;
use App\Services\OpenApi\OpenWebhookService;
use App\Services\OpenApi\OpenWebhookTransport;
use App\Services\Provisioning\ServiceRenewService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 开放接口批处理任务 + Webhook 后端。
 *
 * 旧 5 域不自动扩权到任何新危险动作；批处理逐台重授权/归属核对/不重放；
 * 续费批处理只建未付账单；Webhook 密钥加密、SSRF、签名证明、去重/退避/撤销。
 */
final class OpenAutomationTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v2/open/';

    private User $user;

    private ApiKey $key;

    private string $token;

    private Service $service;

    private AutomationTestReceiver $receiver;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '120', 'write_rate_limit' => '100']);
        $this->user = $this->createUser();
        [$this->key, $this->token] = app(ApiKeyService::class)->createForUser(
            $this->user,
            '自动化测试密钥',
            $this->allScopes()
        );
        $product = $this->createProduct();
        $this->service = Service::query()->create([
            'user_id' => (int) $this->user->id,
            'product_id' => (int) $product->id,
            'name' => 'Batch Service '.bin2hex(random_bytes(3)),
            'domain' => 'batch-'.bin2hex(random_bytes(3)).'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '1.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 1,
        ]);
        $this->receiver = new AutomationTestReceiver;
        $this->app->instance(OpenWebhookTransport::class, $this->receiver);
    }

    public function test_old_keys_are_denied_for_all_automation_operations(): void
    {
        [, $legacy] = app(ApiKeyService::class)->createForUser($this->user, '旧五域密钥', [
            'products' => 'read',
            'orders' => 'write',
            'services' => 'write',
            'finance' => 'read',
            'tickets' => 'write',
        ]);
        $write = [
            'confirm' => true,
            'idempotency_key' => (string) Str::uuid(),
        ];
        $confirm = $write + ['confirm_webhook_id' => 1, 'confirm_delivery_id' => 1];

        $operations = [
            ['GET', 'services/batch-status?service_ids=1', []],
            ['POST', 'batches/power', []],
            ['POST', 'batches/auto-renew', []],
            ['POST', 'batches/renewals', []],
            ['GET', 'batches', []],
            ['GET', 'batches/1', []],
            ['GET', 'batches/1/items', []],
            ['POST', 'batches/1/cancel', []],
            ['GET', 'webhooks/events', []],
            ['GET', 'webhooks', []],
            ['POST', 'webhooks/create', []],
            ['GET', 'webhooks/1', []],
            ['POST', 'webhooks/1/verify', []],
            ['POST', 'webhooks/1/test', []],
            ['POST', 'webhooks/1/pause', []],
            ['POST', 'webhooks/1/revoke', []],
            ['GET', 'webhooks/1/deliveries', []],
            ['GET', 'webhooks/1/deliveries/1', []],
            ['POST', 'webhooks/1/deliveries/1/retry', []],
        ];

        foreach ($operations as [$method, $path, $payload]) {
            $response = $method === 'GET'
                ? $this->withToken($legacy)->getJson(self::BASE.$path)
                : $this->withToken($legacy)->postJson(self::BASE.$path, $payload ?: $confirm);
            $response->assertForbidden()->assertJsonPath('code', 40300);
        }

        $this->assertSame(
            ['tickets' => 'write', 'batch_status' => 'read'],
            app(ApiKeyService::class)->normalizeScopes([
                'tickets' => 'write',
                'batch_power' => 'read',
                'webhooks' => 'write',
                'batch_status' => 'read',
            ])
        );
        $validator = Validator::make(
            ['scopes' => ['tickets' => 'write', 'batch_power' => 'read']],
            ['scopes' => ['required', 'array', new KnownApiScopeDomains], 'scopes.*' => ['string', 'in:read,write']]
        );
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('scopes', $validator->errors()->toArray());
    }

    public function test_batch_validates_before_creating_and_checks_key_and_owner_again(): void
    {
        $this->mock(ServicePowerService::class)->shouldNotReceive('powerActionForUser');
        $this->withToken($this->token);
        $id = (int) $this->service->id;
        $base = self::BASE.'batches/';

        $this->getJson(self::BASE."services/batch-status?service_ids={$id},999999999")
            ->assertOk()
            ->assertJsonPath('data.list.0.available', true)
            ->assertJsonPath('data.list.1.available', false);

        $body = $this->batchBody(['action' => 'reboot']);
        $this->postJson($base.'power', ['confirm_count' => 2] + $body)->assertStatus(422);
        $this->postJson($base.'power', [
            'service_ids' => [$id, $id],
            'confirm_count' => 2,
        ] + $body)->assertStatus(422);
        $this->postJson($base.'power', $this->batchBody([
            'action' => 'on',
            'service_ids' => [$id, 999999999],
            'confirm_count' => 2,
        ]))->assertNotFound();
        $this->assertDatabaseCount('open_api_batches', 0);

        $first = $this->postJson($base.'power', $body)
            ->assertOk()
            ->assertJsonPath('data.counts.pending', 1)
            ->assertJsonPath('data.status', 'queued');
        $batch = (int) $first->json('data.batch_id');
        $this->assertDatabaseHas('api_key_usage_logs', [
            'api_key_id' => (int) $this->key->id,
            'user_id' => (int) $this->user->id,
            'method' => 'POST',
            'path' => 'api/v2/open/batches/power',
            'status_code' => 200,
        ]);

        // 同一请求标识拒绝重放；同 key 未完成任务的 409 在续费批处理用例覆盖。
        $this->postJson($base.'power', $body)->assertStatus(409);

        [, $otherKeyToken] = app(ApiKeyService::class)->createForUser($this->user, '同一账号另一把密钥', $this->allScopes());
        $this->withToken($otherKeyToken);
        $this->getJson($base.$batch)->assertNotFound();
        $this->getJson($base.$batch.'/items')->assertNotFound();
        $this->postJson($base.$batch.'/cancel', $this->write(['confirm_batch_id' => $batch]))->assertNotFound();

        $this->withToken($this->token);
        $other = $this->createUser();
        $this->service->update(['user_id' => (int) $other->id]);
        app(OpenBatchService::class)->drain();

        $this->getJson($base.$batch)->assertOk()->assertJsonPath('data.counts.failed', 1);
        $this->getJson(self::BASE.'batches')->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_pending_items_cancel_and_uncertain_power_is_never_replayed(): void
    {
        $this->mock(ServicePowerService::class)
            ->shouldReceive('powerActionForUser')
            ->once()
            ->andThrow(new \RuntimeException('private-provider'));
        $this->withToken($this->token);
        $base = self::BASE.'batches/';

        $batch = (int) $this->postJson($base.'power', $this->batchBody(['action' => 'on']))
            ->assertOk()
            ->json('data.batch_id');
        $this->postJson($base.$batch.'/cancel', $this->write(['confirm_batch_id' => $batch]))
            ->assertOk()
            ->assertJsonPath('data.counts.cancelled', 1);

        $batch = (int) $this->postJson($base.'power', $this->batchBody(['action' => 'on']))
            ->assertOk()
            ->json('data.batch_id');
        $this->artisan('open-api:automation')->assertSuccessful();
        $this->artisan('open-api:automation')->assertSuccessful();

        $items = $this->getJson($base.$batch.'/items')
            ->assertOk()
            ->assertJsonPath('data.list.0.status', 'unknown')
            ->assertDontSee('private-provider');
        $this->assertStringNotContainsString('private-provider', $items->getContent());
        $this->postJson($base.$batch.'/cancel', $this->write(['confirm_batch_id' => $batch]))
            ->assertStatus(409);
    }

    public function test_revocation_stops_queued_power(): void
    {
        $this->mock(ServicePowerService::class)->shouldNotReceive('powerActionForUser');
        $this->withToken($this->token);
        $this->postJson(self::BASE.'batches/power', $this->batchBody(['action' => 'off']))
            ->assertOk();
        $this->key->update(['status' => ApiKey::STATUS_DISABLED]);
        app(OpenBatchService::class)->drain();

        $items = (string) DB::table('open_api_batches')->value('items');
        $this->assertStringContainsString('failed', $items);
    }

    public function test_batch_renewal_never_charges_balance(): void
    {
        $this->user->forceFill(['balance' => '100.00'])->save();
        $bill = $this->invoice($this->user);
        $renew = $this->mock(ServiceRenewService::class);
        $renew->shouldReceive('updateAutoRenewForUser')
            ->once()
            ->withArgs(fn ($u, $id, $enabled, $context) => $id === (int) $this->service->id && $enabled === 0)
            ->andReturn([]);
        $renew->shouldReceive('createRenewInvoiceForUser')
            ->once()
            ->withArgs(fn ($u, $id, $cycle, $coupon, $context, $reject) => $id === (int) $this->service->id
                && $cycle === 'monthly' && $coupon === 0 && $reject === true)
            ->andReturn($bill);
        $this->withToken($this->token);
        $base = self::BASE.'batches/';

        $id = (int) $this->postJson($base.'auto-renew', $this->batchBody(['auto_renew' => 0]))
            ->assertOk()
            ->json('data.batch_id');
        $this->postJson($base.'renewals', $this->batchBody(['billing_cycle' => 'monthly']))
            ->assertStatus(409);
        app(OpenBatchService::class)->drain();
        $this->getJson($base.$id)->assertOk()->assertJsonPath('data.counts.accepted', 1);

        $id = (int) $this->postJson($base.'renewals', $this->batchBody(['billing_cycle' => 'monthly']))
            ->assertOk()
            ->json('data.batch_id');
        app(OpenBatchService::class)->drain();
        $this->getJson($base.$id.'/items')
            ->assertOk()
            ->assertJsonPath('data.list.0.invoice_id', (int) $bill->id);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $bill->refresh()->status);
        $this->assertSame('100.00', (string) $this->user->fresh()->balance);
    }

    public function test_webhook_endpoint_validation_rejects_ssrf_and_unsafe_urls(): void
    {
        $this->withToken($this->token);
        $base = self::BASE.'webhooks/create';
        $invalid = [
            'http://receiver.example/hook',
            'https://localhost/hook',
            'https://receiver.example:81/hook',
            'https://receiver.example/hook?query=1',
            'https://private.example/hook',
            'https://receiver.example/hook/../secret',
        ];
        // 前 5 个在 5/min 创建限流内；校验均发生在控制器/服务，不产生订阅。
        foreach (array_slice($invalid, 0, 5) as $endpoint) {
            $this->postJson($base, $this->write([
                'endpoint' => $endpoint,
                'events' => ['invoice.paid'],
            ]))->assertStatus(422);
        }
        $this->assertDatabaseCount('open_api_webhooks', 0);
    }

    public function test_subscription_limit_secret_encryption_and_list_projection(): void
    {
        $this->withToken($this->token);
        $created = $this->postJson(self::BASE.'webhooks/create', $this->write([
            'events' => ['invoice.paid'],
            'endpoint' => 'https://receiver.example/hook-1',
        ]))->assertOk();
        $id = (int) $created->json('data.webhook_id');
        $secret = (string) $created->json('data.signing_key');
        $this->assertNotSame('', $secret);

        $stored = (string) DB::table('open_api_webhooks')->where('id', $id)->value('signing_key');
        $this->assertNotSame($secret, $stored);
        $this->assertSame($secret, Crypt::decryptString($stored));
        $this->getJson(self::BASE.'webhooks/'.$id)
            ->assertOk()
            ->assertDontSee($secret)
            ->assertDontSee('/hook-1');
        $this->getJson(self::BASE.'webhooks')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertDontSee($secret)
            ->assertDontSee('/hook-1');

        // 同地址重复登记 409；同 key 最多 3 条未撤销订阅（创建请求共 5 次上限内）。
        $this->postJson(self::BASE.'webhooks/create', $this->write([
            'events' => ['invoice.paid'],
            'endpoint' => 'https://receiver.example/hook-1',
        ]))->assertStatus(409);
        foreach ([2, 3] as $index) {
            $this->postJson(self::BASE.'webhooks/create', $this->write([
                'events' => ['invoice.paid'],
                'endpoint' => 'https://receiver.example/hook-'.$index,
            ]))->assertOk();
        }
        $this->postJson(self::BASE.'webhooks/create', $this->write([
            'events' => ['invoice.paid'],
            'endpoint' => 'https://receiver.example/hook-4',
        ]))->assertStatus(409);
    }

    public function test_event_permissions_public_destination_and_proof_of_possession(): void
    {
        $this->withToken($this->token);
        $this->getJson(self::BASE.'webhooks/events')
            ->assertOk()
            ->assertJsonCount(4, 'data.list');

        $id = $this->subscribe(['invoice.paid']);
        $this->receiver->proof = false;
        $this->postJson(self::BASE."webhooks/{$id}/verify", $this->write(['confirm_webhook_id' => $id]))
            ->assertOk();
        app(OpenWebhookDispatcher::class)->deliver();
        $this->getJson(self::BASE."webhooks/{$id}")->assertJsonPath('data.status', 'pending');
        $this->assertCount(1, $this->receiver->calls);

        $this->travel(2)->minutes();
        $this->receiver->privateAddress = true;
        $this->postJson(self::BASE."webhooks/{$id}/verify", $this->write(['confirm_webhook_id' => $id]))
            ->assertOk();
        app(OpenWebhookDispatcher::class)->deliver();
        $this->assertCount(1, $this->receiver->calls, '私网解析地址必须在发请求前被拒绝，不得产生第二次出站调用');
        $this->assertDatabaseHas('open_api_webhooks', ['id' => $id, 'status' => 'pending']);

        [, $other] = app(ApiKeyService::class)->createForUser($this->user, '另一把密钥', $this->allScopes());
        $this->withToken($other);
        $this->getJson(self::BASE."webhooks/{$id}")->assertNotFound();
        $this->getJson(self::BASE."webhooks/{$id}/deliveries")->assertNotFound();
    }

    public function test_signed_events_are_scoped_deduplicated_and_stop_when_paused_or_revoked(): void
    {
        $this->freezeTime();
        $this->withToken($this->token);
        $old = $this->invoice($this->user, InvoiceStatus::PAID);
        $old->forceFill(['paid_at' => now()->subDay()])->save();

        $id = $this->subscribe(['invoice.paid', 'notification.created', 'batch.finished', 'service.created']);
        $this->verify($id);
        $this->getJson(self::BASE."webhooks/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->travel(1)->minutes();
        $this->createPaidInvoice($this->createUser());
        $this->createPaidInvoice($this->user);
        UserNotification::query()->create([
            'user_id' => (int) $this->user->id,
            'type' => 'system',
            'title' => 'private-title',
            'content' => 'private-data',
        ]);
        $this->createService($this->user);
        $batch = (int) $this->postJson(self::BASE.'batches/power', $this->batchBody(['action' => 'on']))
            ->assertOk()
            ->json('data.batch_id');
        $this->postJson(self::BASE."batches/{$batch}/cancel", $this->write(['confirm_batch_id' => $batch]))
            ->assertOk();

        $worker = app(OpenWebhookDispatcher::class);
        $worker->collect();
        $worker->collect();
        $worker->deliver();

        $deliveries = DB::table('open_api_deliveries')->where('webhook_id', $id)->orderBy('id')->get();
        $business = $deliveries->filter(static fn ($row): bool => ! str_starts_with((string) $row->event, 'webhook.'))->values();
        // 1 条 verify 控制投递 + 4 条业务事件投递。
        $this->assertCount(5, $deliveries);
        $this->assertCount(4, $business);
        $this->assertEqualsCanonicalizing(
            ['invoice.paid', 'notification.created', 'batch.finished', 'service.created'],
            $business->pluck('event')->all()
        );
        $this->assertSame(5, DB::table('open_api_deliveries')->where('webhook_id', $id)->where('status', 'delivered')->count());
        // 1 次 verify 出站 + 4 次业务事件投递。
        $this->assertCount(5, $this->receiver->calls);

        foreach ($this->receiver->calls as [$body, $headers, $options]) {
            $this->assertStringNotContainsString('private-', $body);
            $this->assertSame(['receiver.example:443:1.1.1.1'], $options[CURLOPT_RESOLVE]);
            $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
            $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
            $timestamp = '';
            $signature = '';
            foreach ($headers as $header) {
                if (str_starts_with($header, 'X-Webhook-Timestamp: ')) {
                    $timestamp = substr($header, strlen('X-Webhook-Timestamp: '));
                }
                if (str_starts_with($header, 'X-Webhook-Signature: ')) {
                    $signature = substr($header, strlen('X-Webhook-Signature: '));
                }
            }
            $this->assertSame(
                'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $this->receiver->secret),
                $signature
            );
        }

        $confirm = ['confirm_webhook_id' => $id];
        $this->postJson(self::BASE."webhooks/{$id}/test", $this->write($confirm))->assertOk();
        $this->postJson(self::BASE."webhooks/{$id}/pause", $this->write($confirm))
            ->assertOk()
            ->assertJsonPath('data.status', 'paused');
        $worker->deliver();
        $this->assertCount(5, $this->receiver->calls);
        $this->assertDatabaseHas('open_api_deliveries', ['webhook_id' => $id, 'event' => 'webhook.test', 'status' => 'cancelled']);

        $this->postJson(self::BASE."webhooks/{$id}/revoke", $this->write($confirm))
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked');
        $this->assertDatabaseHas('open_api_webhooks', ['id' => $id, 'signing_key' => null, 'status' => 'revoked']);
        $this->postJson(self::BASE."webhooks/{$id}/verify", $this->write($confirm))->assertStatus(409);
    }

    public function test_failed_attempts_keep_event_identity_and_recheck_authorization(): void
    {
        $this->withToken($this->token);
        $id = $this->subscribe(['invoice.paid']);
        $this->verify($id);
        $this->travel(1)->minutes();
        $this->createPaidInvoice($this->user);

        $this->receiver->status = 500;
        $worker = app(OpenWebhookDispatcher::class);
        $worker->collect();
        $worker->deliver();
        $this->travel(2)->minutes();
        $worker->deliver();
        $this->travel(6)->minutes();
        $worker->deliver();

        $row = DB::table('open_api_deliveries')->where('event', 'invoice.paid')->firstOrFail();
        $url = self::BASE."webhooks/{$id}/deliveries/{$row->id}";
        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.attempts', 3)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.http_status', 500);
        // calls[0] 为 verify；calls[1..3] 为三次失败投递，event_id/body 不变。
        $this->assertCount(4, $this->receiver->calls);
        $this->assertSame($this->receiver->calls[1][0], $this->receiver->calls[3][0]);

        $this->postJson($url.'/retry', $this->write([
            'confirm_webhook_id' => $id,
            'confirm_delivery_id' => (int) $row->id,
        ]))->assertOk()->assertJsonPath('data.status', 'queued');

        // 重试后执行前撤掉事件读权限：worker 再次授权失败，暂停订阅并取消 queued，绝不重发。
        $this->key->update(['scopes' => ['webhook_manage' => 'write']]);
        $worker->deliver();
        $this->assertDatabaseHas('open_api_webhooks', ['id' => $id, 'status' => 'paused']);
        $this->assertDatabaseHas('open_api_deliveries', ['id' => (int) $row->id, 'status' => 'cancelled']);
        $this->assertCount(4, $this->receiver->calls);

        $this->postJson(self::BASE.'webhooks/create', $this->write([
            'events' => ['invoice.paid'],
            'endpoint' => 'https://receiver.example/invoice',
        ]))->assertForbidden();
    }

    public function test_timeout_is_terminal_unknown_without_auto_resend(): void
    {
        $this->withToken($this->token);
        $id = $this->subscribe(['invoice.paid']);
        $this->verify($id);
        $this->travel(1)->minutes();
        $this->createPaidInvoice($this->user);

        // 模拟接收端已处理但客户端 curl 超时/连接异常：transport 只给出 null 状态。
        $this->receiver->status = null;
        $worker = app(OpenWebhookDispatcher::class);
        $worker->collect();
        $worker->deliver();

        $row = DB::table('open_api_deliveries')->where('event', 'invoice.paid')->firstOrFail();
        $this->assertSame('unknown', (string) $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNull($row->next_attempt_at);
        $this->assertNull($row->http_status);
        // calls[0]=verify；calls[1]=唯一一次业务出站尝试。
        $this->assertCount(2, $this->receiver->calls);
        $eventId = (string) $row->event_id;

        // 超过 1/5 分钟退避窗口后 worker 仍不得自动重发，attempts/event_id 保持。
        $this->travel(10)->minutes();
        $worker->deliver();
        $this->assertCount(2, $this->receiver->calls);
        $fresh = DB::table('open_api_deliveries')->where('id', (int) $row->id)->firstOrFail();
        $this->assertSame('unknown', (string) $fresh->status);
        $this->assertSame(1, (int) $fresh->attempts);
        $this->assertSame($eventId, (string) $fresh->event_id);

        // unknown 是终态：人工 retry 规则不变（仅 failed 业务事件可重试），不会经此重发。
        $this->postJson(self::BASE."webhooks/{$id}/deliveries/{$row->id}/retry", $this->write([
            'confirm_webhook_id' => $id,
            'confirm_delivery_id' => (int) $row->id,
        ]))->assertStatus(409);
        $this->assertCount(2, $this->receiver->calls);
    }

    public function test_manual_retry_extends_failed_business_event_to_five_attempts_total(): void
    {
        $this->withToken($this->token);
        $id = $this->subscribe(['invoice.paid']);
        $this->verify($id);
        $this->travel(1)->minutes();
        $this->createPaidInvoice($this->user);

        $this->receiver->status = 500;
        $worker = app(OpenWebhookDispatcher::class);
        $worker->collect();
        // 自动尝试 3 次（首次 + 1/5 分钟退避）。
        $worker->deliver();
        $this->travel(2)->minutes();
        $worker->deliver();
        $this->travel(6)->minutes();
        $worker->deliver();
        $row = DB::table('open_api_deliveries')->where('event', 'invoice.paid')->firstOrFail();
        $this->assertSame(3, (int) $row->attempts);
        $this->assertSame('failed', (string) $row->status);

        $url = self::BASE."webhooks/{$id}/deliveries/{$row->id}/retry";
        $confirm = [
            'confirm_webhook_id' => $id,
            'confirm_delivery_id' => (int) $row->id,
        ];
        // 人工 retry 继续补到第 4、第 5 次尝试；第 6 次拒绝。
        $this->postJson($url, $this->write($confirm))->assertOk()->assertJsonPath('data.status', 'queued');
        $worker->deliver();
        $this->postJson($url, $this->write($confirm))->assertOk()->assertJsonPath('data.status', 'queued');
        $worker->deliver();
        $final = DB::table('open_api_deliveries')->where('id', (int) $row->id)->firstOrFail();
        $this->assertSame(5, (int) $final->attempts);
        $this->assertSame('failed', (string) $final->status);
        $this->postJson($url, $this->write($confirm))->assertStatus(409);
        $this->assertCount(6, $this->receiver->calls); // verify + 5 次业务尝试
    }

    public function test_concurrent_pause_after_claim_cancels_delivery_without_outbound(): void
    {
        $this->withToken($this->token);
        $id = $this->subscribe(['invoice.paid']);
        $this->verify($id);
        $this->travel(1)->minutes();
        $this->createPaidInvoice($this->user);

        $worker = app(OpenWebhookDispatcher::class);
        $worker->collect();
        $before = count($this->receiver->calls);
        $fired = false;
        Event::listen(OpenWebhookDispatcher::BEFORE_SEND_EVENT, function (int $hookId) use (&$fired, $id): void {
            if ($fired || $hookId !== $id) {
                return;
            }
            $fired = true;
            // 确定性模拟 claim 提交后、出站前并发 pause：真实调用服务层暂停。
            app(OpenWebhookService::class)->pause(
                $this->key,
                $id,
                'race-pause-'.bin2hex(random_bytes(8))
            );
        });
        $worker->deliver();

        $this->assertTrue($fired);
        $this->assertCount($before, $this->receiver->calls);
        $this->assertDatabaseHas('open_api_webhooks', ['id' => $id, 'status' => 'paused']);
        $row = DB::table('open_api_deliveries')->where('event', 'invoice.paid')->firstOrFail();
        $this->assertSame('cancelled', (string) $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNull($row->next_attempt_at);
    }

    public function test_concurrent_revoke_after_claim_prevents_outbound_before_cancel_pending(): void
    {
        $this->withToken($this->token);
        $id = $this->subscribe(['invoice.paid']);
        $this->verify($id);
        $this->travel(1)->minutes();
        $this->createPaidInvoice($this->user);

        $worker = app(OpenWebhookDispatcher::class);
        $worker->collect();
        $before = count($this->receiver->calls);
        $fired = false;
        Event::listen(OpenWebhookDispatcher::BEFORE_SEND_EVENT, function (int $hookId) use (&$fired, $id): void {
            if ($fired || $hookId !== $id) {
                return;
            }
            $fired = true;
            // 只先落库撤销/清密钥，暂不 cancelPending：验证 preflight 自己也会读到撤销状态并取消发送。
            DB::table('open_api_webhooks')->where('id', $id)->update([
                'status' => 'revoked',
                'signing_key' => null,
                'enabled_at' => null,
                'cursors' => null,
                'updated_at' => now(),
            ]);
        });
        $worker->deliver();

        $this->assertTrue($fired);
        $this->assertCount($before, $this->receiver->calls);
        $this->assertDatabaseHas('open_api_webhooks', ['id' => $id, 'status' => 'revoked', 'signing_key' => null]);
        $row = DB::table('open_api_deliveries')->where('event', 'invoice.paid')->firstOrFail();
        $this->assertSame('cancelled', (string) $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNull($row->next_attempt_at);
    }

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
            'email' => "open-automation-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Open Automation',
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

    private function createProduct(): Product
    {
        return Product::query()->create([
            'name' => 'Automation Product '.bin2hex(random_bytes(3)),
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
    }

    private function createService(User $owner): Service
    {
        return Service::query()->create([
            'user_id' => (int) $owner->id,
            'product_id' => (int) Product::query()->value('id'),
            'name' => 'Created Service '.bin2hex(random_bytes(3)),
            'domain' => 'created-'.bin2hex(random_bytes(3)).'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 1,
        ]);
    }

    private function invoice(User $owner, int $status = InvoiceStatus::UNPAID): Invoice
    {
        return Invoice::query()->create([
            'user_id' => (int) $owner->id,
            'invoice_no' => 'AUTO-'.Str::upper(Str::random(16)),
            'type' => InvoiceType::NEW_PURCHASE,
            'status' => $status,
            'amount' => '20.00',
            'paid_amount' => $status === InvoiceStatus::PAID ? '20.00' : '0.00',
            'product_id' => (int) Product::query()->value('id'),
            'quantity' => 1,
            'due_date' => now()->addDay(),
        ]);
    }

    private function createPaidInvoice(User $owner): Invoice
    {
        $invoice = $this->invoice($owner, InvoiceStatus::PAID);
        $invoice->forceFill(['paid_at' => now()])->save();

        return $invoice;
    }

    /** @param  array<string, mixed>  $data */
    private function write(array $data = []): array
    {
        return $data + ['confirm' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    /** @param  array<string, mixed>  $args */
    private function batchBody(array $args = []): array
    {
        return $this->write($args + [
            'service_ids' => [(int) $this->service->id],
            'confirm_count' => 1,
        ]);
    }

    /** @param  list<string>  $events */
    private function subscribe(array $events = ['invoice.paid']): int
    {
        $created = $this->postJson(self::BASE.'webhooks/create', $this->write([
            'events' => $events,
            'endpoint' => 'https://receiver.example/hook',
        ]))->assertOk();
        $id = (int) $created->json('data.webhook_id');
        $this->receiver->secret = (string) $created->json('data.signing_key');
        $this->assertNotSame(
            $this->receiver->secret,
            (string) DB::table('open_api_webhooks')->where('id', $id)->value('signing_key')
        );

        return $id;
    }

    private function verify(int $hook): void
    {
        $this->postJson(self::BASE."webhooks/{$hook}/verify", $this->write(['confirm_webhook_id' => $hook]))
            ->assertOk();
        app(OpenWebhookDispatcher::class)->deliver();
        $this->assertDatabaseHas('open_api_webhooks', ['id' => $hook, 'status' => 'active']);
    }
}

/**
 * 测试用 Webhook 传输替身：固定 DNS 解析结果并记录每次出站调用，不真正联网。
 */
final class AutomationTestReceiver extends OpenWebhookTransport
{
    public string $secret = '';

    public bool $proof = true;

    public bool $privateAddress = false;

    public ?int $status = 204;

    /** @var list<array{0: string, 1: list<string>, 2: array<int, mixed>}> */
    public array $calls = [];

    protected function resolveCallbackAddresses(string $host): array
    {
        if ($this->privateAddress || $host === 'private.example') {
            return ['1.1.1.1', '127.0.0.1'];
        }

        return ['1.1.1.1'];
    }

    protected function post(string $url, string $body, array $headers, array $options): array
    {
        $this->calls[] = [$body, $headers, $options];
        if ($this->status === null) {
            return [null, ''];
        }
        $id = (string) (json_decode($body, true, 8, JSON_THROW_ON_ERROR)['event_id'] ?? '');

        return [$this->status, $this->proof ? hash_hmac('sha256', $id, $this->secret) : ''];
    }
}
