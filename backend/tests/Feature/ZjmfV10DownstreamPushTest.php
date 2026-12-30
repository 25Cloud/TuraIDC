<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\ZjmfUpstream\DownstreamDelivery;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use App\Services\ZjmfUpstream\ZjmfSyncSignature;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 财务选择 V10 的回推（financeV10）关键契约：
 * - nextduedate 用 Unix 秒；
 * - 先发 v2，明确拒签回退 legacy；V10 接收端只认 legacy 的整数 id，且不携带绑定 token；
 * - 创建通知遇到业务码 400「更新失败」只允许同事件再确认一次，仍失败转人工；
 * - 出口继续走 main 的 PublicHttpUrl + downstream_allowed_hosts 白名单。
 */
class ZjmfV10DownstreamPushTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.zjmf_upstream.downstream_allowed_hosts' => 'finance.example.test']);
        Http::preventStrayRequests();
    }

    public function test_finance_v10_create_push_uses_unix_time_integer_legacy_signature_without_token(): void
    {
        $token = bin2hex(random_bytes(16));
        $service = $this->makeService(ServiceStatus::ACTIVE);
        $binding = $this->makeBinding($service, $token);
        $expiresAt = (int) $service->expires_at->getTimestamp();
        $event = DownstreamDelivery::eventId();

        Http::fake([
            '*' => Http::sequence()
                ->push(['status' => 400, 'msg' => '签名验证失败'])
                ->push(['status' => 200, 'msg' => '更新成功']),
        ]);

        $delivered = app(ZjmfDownstreamPushService::class)->pushForService($service, ZjmfDownstreamPushService::TYPE_CREATE, $event);
        $this->assertTrue($delivered);

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        // 第一次 v2：Unix 秒、create、无 token、HMAC 校验通过。
        [$v2Request] = $recorded[0];
        $this->assertSame('https://finance.example.test/api/host/sync', $v2Request->url());
        $v2 = $v2Request->data();
        $this->assertSame((int) $binding->downstream_id, $v2['id']);
        $this->assertSame('create', $v2['type']);
        $this->assertSame($expiresAt, $v2['nextduedate']);
        $this->assertIsInt($v2['nextduedate']);
        $this->assertSame('2', $v2['signature_version']);
        $this->assertArrayNotHasKey('token', $v2);
        $this->assertTrue(ZjmfSyncSignature::verifyV2($v2, $token));

        // 第二次 legacy：整数 id、无绑定 token、md5 口径与 V10 接收端独立复算一致。
        [$legacyRequest] = $recorded[1];
        $legacy = $legacyRequest->data();
        $this->assertSame((int) $binding->downstream_id, $legacy['id']);
        $this->assertIsInt($legacy['id']);
        $this->assertSame($expiresAt, $legacy['nextduedate']);
        $this->assertArrayNotHasKey('token', $legacy);
        $this->assertArrayNotHasKey('signature_version', $legacy);
        $signed = ['id' => $legacy['id'], 'token' => $token, 'rand_str' => $legacy['rand_str']];
        ksort($signed, SORT_STRING);
        $this->assertSame(strtoupper(md5((string) json_encode($signed))), $legacy['signature']);

        $binding->refresh();
        $this->assertSame('delivered', $binding->payload[DownstreamDelivery::KEY]['status'] ?? null);
        $this->assertFalse((bool) ($binding->payload[DownstreamDelivery::KEY]['v10_create_recheck'] ?? false));
    }

    public function test_finance_v10_create_rechecks_once_on_update_failure_then_goes_manual(): void
    {
        $token = bin2hex(random_bytes(16));
        $service = $this->makeService(ServiceStatus::ACTIVE);
        $binding = $this->makeBinding($service, $token);
        $event = DownstreamDelivery::eventId();

        Http::fake([
            '*' => Http::response(['status' => 400, 'msg' => '更新失败']),
        ]);

        $delivered = app(ZjmfDownstreamPushService::class)->pushForService($service, ZjmfDownstreamPushService::TYPE_CREATE, $event);
        $this->assertFalse($delivered);
        $binding->refresh();
        $state = $binding->payload[DownstreamDelivery::KEY] ?? [];
        $this->assertSame('retry', $state['status'] ?? null);
        $this->assertTrue((bool) ($state['v10_create_recheck'] ?? false));
        $this->assertSame(1, (int) ($state['attempts'] ?? 0));
        $this->assertGreaterThan(now()->getTimestamp(), (int) ($state['next_at'] ?? 0));

        $this->travel(61)->seconds();
        $deliveredAgain = app(ZjmfDownstreamPushService::class)->pushForService($service, ZjmfDownstreamPushService::TYPE_CREATE, $event);
        $this->assertFalse($deliveredAgain);
        $binding->refresh();
        $state = $binding->payload[DownstreamDelivery::KEY] ?? [];
        $this->assertSame('manual', $state['status'] ?? null);
        $this->assertTrue((bool) ($state['v10_create_recheck'] ?? false));
        $this->assertSame(2, (int) ($state['attempts'] ?? 0));
        Http::assertSentCount(2);
    }

    public function test_finance_v10_skips_non_create_notifications_until_active(): void
    {
        $token = bin2hex(random_bytes(16));
        $service = $this->makeService(ServiceStatus::SUSPENDED);
        $this->makeBinding($service, $token);
        Http::fake(['*' => Http::response(['status' => 200, 'msg' => '更新成功'])]);

        $delivered = app(ZjmfDownstreamPushService::class)->pushForService($service, ZjmfDownstreamPushService::TYPE_SUSPEND);
        $this->assertFalse($delivered);
        Http::assertNothingSent();
    }

    public function test_finance_v10_sends_terminate_after_cancelled_with_unix_time_and_respects_event_order(): void
    {
        $token = bin2hex(random_bytes(16));
        $service = $this->makeService(ServiceStatus::ACTIVE);
        $binding = $this->makeBinding($service, $token);
        $expiresAt = (int) $service->expires_at->getTimestamp();
        Http::fake(['*' => Http::response(['status' => 200, 'msg' => '更新成功'])]);
        $push = app(ZjmfDownstreamPushService::class);

        $createEvent = DownstreamDelivery::eventId();
        $this->assertTrue($push->pushForService($service, ZjmfDownstreamPushService::TYPE_CREATE, $createEvent));
        usleep(2000);

        // 管理员回收成功：服务进入 CANCELLED，必须为 financeV10 放行 terminate 回推。
        $service->forceFill(['status' => ServiceStatus::CANCELLED, 'suspended_reason' => null])->save();
        $service->refresh();
        $terminateEvent = DownstreamDelivery::eventId();
        $this->assertTrue($push->pushForService($service, ZjmfDownstreamPushService::TYPE_TERMINATE, $terminateEvent));

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);
        $terminate = $recorded[1][0]->data();
        $this->assertSame('terminate', $terminate['type']);
        $this->assertSame('Deleted', $terminate['domainstatus']);
        $this->assertSame((int) $binding->downstream_id, $terminate['id']);
        $this->assertIsInt($terminate['id']);
        $this->assertSame($expiresAt, $terminate['nextduedate']);
        $this->assertIsInt($terminate['nextduedate']);
        $this->assertSame('2', $terminate['signature_version']);
        $this->assertArrayNotHasKey('token', $terminate);
        $this->assertTrue(ZjmfSyncSignature::verifyV2($terminate, $token));

        $binding->refresh();
        $state = $binding->payload[DownstreamDelivery::KEY] ?? [];
        $this->assertSame('delivered', $state['status'] ?? null);
        $this->assertSame('terminate', $state['type'] ?? null);
        $this->assertSame($terminateEvent, $state['event'] ?? null);

        // 同事件重复投递幂等：不再出网、不重复通知。
        $this->assertFalse($push->pushForService($service, ZjmfDownstreamPushService::TYPE_TERMINATE, $terminateEvent));
        Http::assertSentCount(2);

        // 旧 create 事件迟到不得覆盖已送达的 terminate，且仍受 create+ACTIVE 限制（当前 CANCELLED）。
        $this->assertFalse($push->pushForService($service, ZjmfDownstreamPushService::TYPE_CREATE, $createEvent));
        Http::assertSentCount(2);
        $binding->refresh();
        $this->assertSame('terminate', $binding->payload[DownstreamDelivery::KEY]['type'] ?? null);
        $this->assertSame($terminateEvent, $binding->payload[DownstreamDelivery::KEY]['event'] ?? null);
    }

    private function makeService(int $status): Service
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "v10-push-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => 'V10 Push Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        return Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'V10 Push Service '.$suffix,
            'domain' => 'v10-push-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'status' => $status,
            'locked_pricing' => [],
            'provision_data' => [
                'dedicated_ip' => '203.0.113.9',
                'assigned_ips' => ['203.0.113.9'],
                'os' => 'Debian 12',
                'connection_secret' => Crypt::encryptString((string) json_encode([
                    'hostname' => 'v10-push-'.$suffix.'.example.test',
                    'username' => 'root',
                    'password' => 'PushPass123',
                    'port' => 22,
                ])),
            ],
            'expires_at' => Carbon::create(2027, 1, 2, 3, 4, 5),
            'auto_renew' => 0,
        ]);
    }

    private function makeBinding(Service $service, string $token): ZjmfUpstreamBinding
    {
        $site = 'https://finance.example.test';
        $hostId = 2001;
        $clientId = 51;
        $key = DownstreamOrderIdentity::nativeKey((int) $service->user_id, $site, $hostId);

        return ZjmfUpstreamBinding::query()->create([
            'user_id' => (int) $service->user_id,
            'service_id' => (int) $service->id,
            'downstream_url' => $site,
            'downstream_token' => $token,
            'downstream_id' => $hostId,
            'domain' => (string) $service->domain,
            'payload' => [
                'downstream_system_type' => 'finance',
                'upstream_protocol' => 'v10',
                'downstream_client_id' => $clientId,
                'identity' => DownstreamOrderIdentity::nativeIdentity($key, $clientId, $token),
                'amount' => '30.00',
            ],
        ]);
    }
}
