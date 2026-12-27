<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\ZjmfUpstream\DownstreamDelivery;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 下游状态回推的持久化投递状态机：已送达不重发、网络失败退避重试、
 * 生命周期事件有序、按绑定/用户隔离、出口 SSRF 仍拦截。
 */
class ZjmfDownstreamDeliveryTest extends TestCase
{
    use DatabaseTransactions;

    private const PUBLIC_URL = 'http://93.184.216.34';

    private const OTHER_PUBLIC_URL = 'http://93.184.216.35';

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $productIds = [];

    /** @var list<int> */
    private array $serviceIds = [];

    protected function tearDown(): void
    {
        if ($this->serviceIds !== [] || $this->userIds !== []) {
            DB::connection()->table('zjmf_upstream_bindings')
                ->whereIn('service_id', $this->serviceIds)
                ->orWhereIn('user_id', $this->userIds)
                ->delete();
        }

        DB::connection()->table('invoices')->whereIn('user_id', $this->userIds)->delete();
        DB::connection()->table('orders')->whereIn('user_id', $this->userIds)->delete();
        DB::connection()->table('services')->whereIn('id', $this->serviceIds)->delete();
        DB::connection()->table('products')->whereIn('id', $this->productIds)->delete();
        DB::connection()->table('users')->whereIn('id', $this->userIds)->delete();

        parent::tearDown();
    }

    #[Test]
    public function successful_delivery_is_recorded_and_same_event_is_never_resent(): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'msg' => '更新成功'])]);

        [$service, $binding] = $this->makeServiceWithBinding(ServiceStatus::SUSPENDED);
        $event = $this->event(100);

        $job = $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event);
        $job->assertNotReleased();
        Http::assertSentCount(1);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('delivered', $state['status']);
        $this->assertSame($event, $state['event']);
        $this->assertSame($event, $state['delivered_event']);
        $this->assertSame(ZjmfDownstreamPushService::TYPE_SUSPEND, $state['delivered_type']);
        $this->assertNull($state['next_at']);
        $this->assertSame(1, $state['attempts']);

        // 同一事件再次被队列唤醒或人工补发，都只读已送达状态，不再出网。
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event)->assertNotReleased();
        $this->runJob(
            $service,
            ZjmfDownstreamPushService::TYPE_SUSPEND,
            $event,
            (int) $binding->id,
            true
        )->assertNotReleased();

        Http::assertSentCount(1);
        $binding->refresh();
        $this->assertSame(1, $this->deliveryState($binding)['attempts']);
    }

    #[Test]
    public function network_failure_stays_pending_and_releases_with_backoff_until_success(): void
    {
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(['status' => 200, 'msg' => '更新成功']);
        });

        [$service, $binding] = $this->makeServiceWithBinding(ServiceStatus::SUSPENDED);
        $event = $this->event(100);

        $job = $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event);
        $this->assertReleasedWithin($job, 59, 60);
        $this->assertSame(1, $calls);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('retry', $state['status']);
        $this->assertSame(1, $state['attempts']);
        $this->assertNull($state['delivered_event']);
        $this->assertEqualsWithDelta(now()->getTimestamp() + 60, $state['next_at'], 1);

        // 未到 next_at 时被提前唤醒：不发送，只按剩余时间释放，避免热循环。
        $this->travel(59)->seconds();
        $this->assertReleasedWithin(
            $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event),
            1,
            1
        );
        $this->assertSame(1, $calls);

        $this->travel(2)->seconds();
        $retry = $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event);
        $retry->assertNotReleased();
        $this->assertSame(2, $calls);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('delivered', $state['status']);
        $this->assertSame($event, $state['delivered_event']);
        $this->assertSame(ZjmfDownstreamPushService::TYPE_SUSPEND, $state['delivered_type']);
        $this->assertNull($state['next_at']);
        $this->assertSame(2, $state['attempts']);

        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event)->assertNotReleased();
        $this->assertSame(2, $calls);
    }

    #[Test]
    public function stale_create_retry_cannot_override_a_newer_suspend_event(): void
    {
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            $calls++;
            if ($calls <= 2) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(['status' => 200, 'msg' => '更新成功']);
        });

        [$service, $binding] = $this->makeServiceWithBinding(ServiceStatus::ACTIVE);
        $createEvent = $this->event(100);
        $suspendEvent = $this->event(200);

        $this->assertReleasedWithin(
            $this->runJob($service, ZjmfDownstreamPushService::TYPE_CREATE, $createEvent),
            59,
            60
        );
        $this->assertSame(1, $calls);

        $service->forceFill([
            'status' => ServiceStatus::SUSPENDED,
            'suspended_reason' => '到期未续费',
        ])->save();

        $this->assertReleasedWithin(
            $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $suspendEvent),
            59,
            60
        );
        $this->assertSame(2, $calls);

        // 旧 create 的退避已到期，但它已经不是最新事件：不得再发出，也不能覆盖 suspend。
        $this->travel(60)->seconds();
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_CREATE, $createEvent)->assertNotReleased();
        $this->assertSame(2, $calls);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame($suspendEvent, $state['event']);
        $this->assertSame(ZjmfDownstreamPushService::TYPE_SUSPEND, $state['type']);

        // suspend 自己的重试仍可成功，最终记录为已送达。
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $suspendEvent)->assertNotReleased();
        $this->assertSame(3, $calls);

        $sent = Http::recorded();
        $this->assertCount(1, $sent);
        $data = (array) $sent[0][0]->data();
        $this->assertSame(ZjmfDownstreamPushService::TYPE_SUSPEND, $data['type']);
        $this->assertSame('Suspended', $data['domainstatus']);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('delivered', $state['status']);
        $this->assertSame($suspendEvent, $state['delivered_event']);
        $this->assertSame(ZjmfDownstreamPushService::TYPE_SUSPEND, $state['delivered_type']);
    }

    #[Test]
    public function retry_backoff_is_capped_and_then_waits_for_manual_compensation(): void
    {
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls): never {
            $calls++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        [$service, $binding] = $this->makeServiceWithBinding(ServiceStatus::SUSPENDED);
        $event = $this->event(100);

        $this->assertReleasedWithin(
            $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event),
            59,
            60
        );
        $this->travel(60)->seconds();
        $this->assertReleasedWithin(
            $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event),
            299,
            300
        );
        $this->travel(300)->seconds();
        $this->assertReleasedWithin(
            $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event),
            899,
            900
        );
        $this->travel(900)->seconds();

        // 三轮退避耗尽后转人工，不再自动释放或继续出网。
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event)->assertNotReleased();
        $this->assertSame(4, $calls);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('manual', $state['status']);
        $this->assertNull($state['next_at']);
        $this->assertSame(4, $state['attempts']);

        $this->travel(900)->seconds();
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event)->assertNotReleased();
        $this->assertSame(4, $calls);
    }

    #[Test]
    public function terminate_is_the_final_state_and_older_events_are_discarded(): void
    {
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(['status' => 200, 'msg' => '删除成功']);
        });

        [$service, $binding] = $this->makeServiceWithBinding(ServiceStatus::ACTIVE);
        $createEvent = $this->event(100);
        $terminateEvent = $this->event(300);

        $this->assertReleasedWithin(
            $this->runJob($service, ZjmfDownstreamPushService::TYPE_CREATE, $createEvent),
            59,
            60
        );
        $this->assertSame(1, $calls);

        $service->forceFill([
            'status' => ServiceStatus::CANCELLED,
            'suspended_reason' => '用户删除',
        ])->save();

        $this->runJob($service, ZjmfDownstreamPushService::TYPE_TERMINATE, $terminateEvent)->assertNotReleased();
        $this->assertSame(2, $calls);

        $this->travel(60)->seconds();
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_CREATE, $createEvent)->assertNotReleased();
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $this->event(200))->assertNotReleased();
        $this->assertSame(2, $calls);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('delivered', $state['status']);
        $this->assertSame($terminateEvent, $state['delivered_event']);
        $this->assertSame(ZjmfDownstreamPushService::TYPE_TERMINATE, $state['delivered_type']);
    }

    #[Test]
    public function bindings_are_scoped_to_the_service_owner_and_other_bindings_are_untouched(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = $request->url();

            return Http::response(['status' => 200, 'msg' => '更新成功']);
        });

        $userA = $this->createUser();
        $serviceA = $this->createService($userA, ServiceStatus::SUSPENDED);
        $bindingA = $this->createBinding($serviceA, self::PUBLIC_URL, 1111, ['owner' => 'a']);

        $userB = $this->createUser();
        $serviceB = $this->createService($userB, ServiceStatus::SUSPENDED);
        $this->createBinding($serviceB, self::OTHER_PUBLIC_URL, 2222, ['owner' => 'b']);

        // 历史脏数据可能把 B 的绑定挂到 A 的服务上；归属过滤必须让它拿不到 A 的状态。
        $hijack = ZjmfUpstreamBinding::query()->create([
            'user_id' => (int) $userB->id,
            'service_id' => (int) $serviceA->id,
            'downstream_url' => self::OTHER_PUBLIC_URL,
            'downstream_token' => str_repeat('h', 32),
            'downstream_id' => 3333,
            'domain' => $serviceA->domain,
            'payload' => ['owner' => 'hijack'],
        ]);

        $this->runJob(
            $serviceA,
            ZjmfDownstreamPushService::TYPE_SUSPEND,
            $this->event(100)
        )->assertNotReleased();

        $this->assertCount(1, $sent);
        $this->assertStringStartsWith(self::PUBLIC_URL, $sent[0]);

        $bindingA->refresh();
        $this->assertSame('delivered', $this->deliveryState($bindingA)['status']);

        $hijack->refresh();
        $this->assertSame(['owner' => 'hijack'], $hijack->payload);

        $this->assertSame(0, ZjmfUpstreamBinding::query()
            ->where('service_id', (int) $serviceB->id)
            ->whereNotNull('payload->'.DownstreamDelivery::KEY)
            ->count());
    }

    #[Test]
    public function multiple_bindings_deliver_and_retry_independently(): void
    {
        $calls = [self::PUBLIC_URL => 0, self::OTHER_PUBLIC_URL => 0];
        Http::fake(function (Request $request) use (&$calls) {
            $url = str_starts_with($request->url(), self::PUBLIC_URL) ? self::PUBLIC_URL : self::OTHER_PUBLIC_URL;
            $calls[$url]++;
            if ($url === self::PUBLIC_URL && $calls[$url] === 1) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(['status' => 200, 'msg' => '更新成功']);
        });

        [$service, $first] = $this->makeServiceWithBinding(ServiceStatus::SUSPENDED, self::PUBLIC_URL);
        $second = $this->createBinding($service, self::OTHER_PUBLIC_URL, 2222, ['owner' => 'second']);
        $event = $this->event(100);

        $this->assertReleasedWithin(
            $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event),
            59,
            60
        );
        $this->assertSame(1, $calls[self::PUBLIC_URL]);
        $this->assertSame(1, $calls[self::OTHER_PUBLIC_URL]);

        $first->refresh();
        $second->refresh();
        $this->assertSame('retry', $this->deliveryState($first)['status']);
        $this->assertSame('delivered', $this->deliveryState($second)['status']);

        $this->travel(60)->seconds();
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event)->assertNotReleased();
        $this->assertSame(2, $calls[self::PUBLIC_URL]);
        $this->assertSame(1, $calls[self::OTHER_PUBLIC_URL]);

        $first->refresh();
        $second->refresh();
        $this->assertSame('delivered', $this->deliveryState($first)['status']);
        $this->assertSame('delivered', $this->deliveryState($second)['status']);
    }

    #[Test]
    public function private_downstream_target_is_rejected_at_the_outlet_without_sending(): void
    {
        Http::fake();

        [$service, $binding] = $this->makeServiceWithBinding(
            ServiceStatus::SUSPENDED,
            'http://10.0.0.5:8080'
        );

        $this->runJob(
            $service,
            ZjmfDownstreamPushService::TYPE_SUSPEND,
            $this->event(100)
        )->assertNotReleased();

        Http::assertNothingSent();

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('manual', $state['status']);
        $this->assertNull($state['next_at']);
        $this->assertNull($state['delivered_event']);
    }

    #[Test]
    public function permanent_4xx_goes_manual_and_manual_retry_can_recover(): void
    {
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            $calls++;
            if ($calls === 1) {
                return Http::response(['status' => 400, 'msg' => '主机不存在'], 400);
            }

            return Http::response(['status' => 200, 'msg' => '更新成功']);
        });

        [$service, $binding] = $this->makeServiceWithBinding(ServiceStatus::SUSPENDED);
        $event = $this->event(100);

        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event)->assertNotReleased();
        $this->assertSame(1, $calls);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('manual', $state['status']);
        $this->assertNull($state['next_at']);
        $this->assertStringContainsString('HTTP 400', $state['reason']);

        // 自动任务与队列都不再重试永久失败；人工指定绑定后才发一次。
        $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $event)->assertNotReleased();
        $this->assertSame(1, $calls);

        $this->runJob(
            $service,
            ZjmfDownstreamPushService::TYPE_SUSPEND,
            $event,
            (int) $binding->id,
            true
        )->assertNotReleased();
        $this->assertSame(2, $calls);

        $binding->refresh();
        $state = $this->deliveryState($binding);
        $this->assertSame('delivered', $state['status']);
        $this->assertSame($event, $state['delivered_event']);
    }

    #[Test]
    public function failure_logs_and_recorded_reason_do_not_leak_downstream_token(): void
    {
        Log::spy();

        $token = str_repeat('s', 32);
        Http::fake(function () use ($token): never {
            throw new ConnectionException('POST failed token='.$token);
        });

        [$service, $binding] = $this->makeServiceWithBinding(
            ServiceStatus::SUSPENDED,
            self::PUBLIC_URL,
            $token
        );

        $job = $this->runJob($service, ZjmfDownstreamPushService::TYPE_SUSPEND, $this->event(100));
        $this->assertReleasedWithin($job, 59, 60);

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $message === '[zjmf-upstream] 下游状态推送失败'
                && ! str_contains((string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $token)
        );

        $binding->refresh();
        $this->assertStringNotContainsString($token, (string) $this->deliveryState($binding)['reason']);
    }

    #[Test]
    public function retry_command_dispatches_due_and_manual_bindings(): void
    {
        Queue::fake();

        [$service, $binding] = $this->makeServiceWithBinding(ServiceStatus::SUSPENDED);
        $event = $this->event(100);
        $binding->payload = [
            DownstreamDelivery::KEY => [
                'event' => $event,
                'type' => ZjmfDownstreamPushService::TYPE_SUSPEND,
                'status' => 'retry',
                'attempts' => 1,
                'next_at' => now()->getTimestamp() - 1,
                'reason' => '未收到下游确认',
                'target' => 'test',
                'snapshot' => [ServiceStatus::SUSPENDED, '', null],
            ],
        ];
        $binding->save();

        $this->artisan('zjmf:retry-push', ['--binding' => (string) $binding->id])
            ->expectsOutput('已提交 1 个补发任务')
            ->assertExitCode(0);

        Queue::assertPushed(
            PushServiceToZjmfDownstreamJob::class,
            fn (PushServiceToZjmfDownstreamJob $job): bool => $job->serviceId === (int) $service->id
                && $job->type === ZjmfDownstreamPushService::TYPE_SUSPEND
                && $job->event === $event
                && $job->bindingId === (int) $binding->id
                && $job->manual === true
        );
    }

    #[Test]
    public function cart_settle_preserves_pending_and_delivered_delivery_state(): void
    {
        $suffix = bin2hex(random_bytes(4));
        [$user, $username, $password] = $this->createApiUser($suffix);
        $product = $this->createProduct($suffix);
        $jwt = $this->apiJwt($username, $password);

        $token = str_repeat('c', 32);
        $downstreamId = 97531;
        $base = [
            'cart_data' => [
                'pid' => (int) $product->id,
                'billingcycle' => 'monthly',
                'qty' => 1,
                'host' => 'settle-old-'.$suffix,
            ],
            'downstream_url' => self::PUBLIC_URL,
            'downstream_token' => $token,
            'downstream_id' => $downstreamId,
        ];

        $invoiceId = (int) $this->postJson('/api/v2/zjmf/cart/settle', $base, [
            'Authorization' => 'Bearer '.$jwt,
        ])->assertOk()->assertJsonPath('status', 200)->json('data.invoiceid');
        $this->assertGreaterThan(0, $invoiceId);

        $binding = ZjmfUpstreamBinding::query()
            ->where('user_id', (int) $user->id)
            ->where('invoice_id', $invoiceId)
            ->firstOrFail();

        $retryState = [
            'event' => $this->event(200),
            'type' => ZjmfDownstreamPushService::TYPE_SUSPEND,
            'status' => 'retry',
            'attempts' => 1,
            'next_at' => now()->getTimestamp() + 60,
            'reason' => '未收到下游确认',
            'target' => 'pending-target',
            'snapshot' => [ServiceStatus::SUSPENDED, '到期未续费', null],
            'delivered_event' => $this->event(100),
            'delivered_type' => ZjmfDownstreamPushService::TYPE_CREATE,
            'delivered_at' => now()->getTimestamp() - 10,
        ];
        $payload = $binding->payload;
        $payload[DownstreamDelivery::KEY] = $retryState;
        $payload['custom_flag'] = 'keep-me';
        $binding->payload = $payload;
        $binding->save();

        $second = $base;
        $second['cart_data']['host'] = 'settle-new-'.$suffix;
        $second['cart_data']['billingcycle'] = 'quarterly';
        $second['downstream_url'] = self::OTHER_PUBLIC_URL;
        $second['downstream_token'] = str_repeat('d', 32);

        $secondResponse = $this->postJson('/api/v2/zjmf/cart/settle', $second, [
            'Authorization' => 'Bearer '.$jwt,
        ])->assertOk()->assertJsonPath('status', 200);

        // 幂等键相同，settle 应复用同一账单与同一条绑定；这里也接受返回同一 invoiceid。
        $this->assertSame($invoiceId, (int) $secondResponse->json('data.invoiceid'));

        $binding->refresh();
        $this->assertSame('settle-new-'.$suffix, $binding->payload['host']);
        $this->assertSame('quarterly', $binding->payload['billingcycle']);
        $this->assertSame('keep-me', $binding->payload['custom_flag']);
        $this->assertEquals($retryState, $binding->payload[DownstreamDelivery::KEY]);
        $this->assertSame(self::OTHER_PUBLIC_URL, $binding->downstream_url);
        $this->assertSame(str_repeat('d', 32), $binding->downstream_token);

        // 已送达事件序同样不能被后续结算清掉或回退。
        $deliveredState = $retryState;
        $deliveredState['event'] = $this->event(300);
        $deliveredState['status'] = 'delivered';
        $deliveredState['next_at'] = null;
        $deliveredState['delivered_event'] = $this->event(300);
        $deliveredState['delivered_type'] = ZjmfDownstreamPushService::TYPE_TERMINATE;
        $payload = $binding->payload;
        $payload[DownstreamDelivery::KEY] = $deliveredState;
        $binding->payload = $payload;
        $binding->save();

        $third = $base;
        $third['cart_data']['host'] = 'settle-last-'.$suffix;
        $this->postJson('/api/v2/zjmf/cart/settle', $third, [
            'Authorization' => 'Bearer '.$jwt,
        ])->assertOk()->assertJsonPath('status', 200);

        $binding->refresh();
        $this->assertSame('settle-last-'.$suffix, $binding->payload['host']);
        $this->assertEquals($deliveredState, $binding->payload[DownstreamDelivery::KEY]);
        $this->assertSame($this->event(300), $binding->payload[DownstreamDelivery::KEY]['delivered_event']);
    }

    #[Test]
    public function locked_payload_merge_keeps_newer_delivery_state_and_rejects_forged_reserved_key(): void
    {
        [$service, $binding] = $this->makeServiceWithBinding(ServiceStatus::SUSPENDED);
        $newer = [
            'event' => $this->event(500),
            'type' => ZjmfDownstreamPushService::TYPE_TERMINATE,
            'status' => 'delivered',
            'attempts' => 1,
            'next_at' => null,
            'reason' => '',
            'target' => 'newer-target',
            'snapshot' => [ServiceStatus::CANCELLED, '', null],
            'delivered_event' => $this->event(500),
            'delivered_type' => ZjmfDownstreamPushService::TYPE_TERMINATE,
            'delivered_at' => now()->getTimestamp(),
        ];
        $payload = $binding->payload;
        $payload[DownstreamDelivery::KEY] = $newer;
        $payload['cart_marker'] = 'old-cart';
        $binding->payload = $payload;
        $binding->save();

        // 模拟一个持有旧 payload 的写者：合并方法必须重新读取锁内行，并以保留旧投递状态为先。
        app(DownstreamDelivery::class)->mergeBindingPayload(
            (int) $binding->id,
            ['domain' => 'cart-domain.example.test'],
            [
                'host' => 'cart-new-host',
                'cart_marker' => 'new-cart',
                DownstreamDelivery::KEY => [
                    'event' => $this->event(1),
                    'status' => 'retry',
                ],
            ]
        );

        $binding->refresh();
        $this->assertSame('new-cart', $binding->payload['cart_marker']);
        $this->assertSame('cart-new-host', $binding->payload['host']);
        $this->assertSame('cart-domain.example.test', $binding->domain);
        $this->assertEquals($newer, $binding->payload[DownstreamDelivery::KEY]);
    }

    /**
     * @return array{0: Service, 1: ZjmfUpstreamBinding}
     */
    private function makeServiceWithBinding(
        int $status,
        string $url = self::PUBLIC_URL,
        string $token = '',
        array $payload = [],
    ): array {
        $user = $this->createUser();
        $service = $this->createService($user, $status);
        $binding = $this->createBinding(
            $service,
            $url,
            random_int(1000, 99999),
            $payload,
            $token !== '' ? $token : str_repeat('b', 32)
        );

        return [$service, $binding];
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "zjmf-delivery-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $this->userIds[] = (int) $user->id;

        return $user;
    }

    /**
     * @return array{0: User, 1: string, 2: string}
     */
    private function createApiUser(string $suffix): array
    {
        $user = User::query()->create([
            'email' => "zjmf-delivery-api-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Zjmf Delivery Api',
        ]);
        $this->userIds[] = (int) $user->id;

        $username = 'zjmfdeliveryapi_'.$suffix;
        $password = 'ZjmfApi@123456';
        $user->forceFill([
            'api_open' => 1,
            'api_username' => $username,
            'api_password' => Hash::make($password),
            'status' => 1,
        ])->save();

        return [$user->refresh(), $username, $password];
    }

    private function apiJwt(string $username, string $password): string
    {
        return (string) $this->postJson('/api/v2/zjmf/zjmf_api_login', [
            'username' => $username,
            'password' => $password,
        ])->assertOk()->json('jwt');
    }

    private function createProduct(string $suffix): Product
    {
        $product = Product::query()->create([
            'name' => 'Zjmf Delivery Settle Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00', 'quarterly' => '80.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        return $product;
    }

    private function createService(User $user, int $status): Service
    {
        $suffix = bin2hex(random_bytes(4));
        $product = Product::query()->create([
            'name' => 'Zjmf Delivery Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Zjmf Delivery Service '.$suffix,
            'domain' => 'delivery-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'status' => $status,
            'suspended_reason' => $status === ServiceStatus::SUSPENDED ? '到期未续费' : null,
            'locked_pricing' => [],
            'provision_data' => [
                'dedicated_ip' => '203.0.113.9',
                'assigned_ips' => ['203.0.113.9'],
                'os' => 'Debian 12',
                'connection_secret' => Crypt::encryptString((string) json_encode([
                    'hostname' => 'delivery-'.$suffix.'.example.test',
                    'username' => 'root',
                    'password' => 'PushPass123',
                    'port' => 22,
                ])),
            ],
            'expires_at' => now()->addDays(10),
            'auto_renew' => 0,
        ]);
        $this->serviceIds[] = (int) $service->id;

        return $service;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createBinding(
        Service $service,
        string $url,
        int $downstreamId,
        array $payload = [],
        string $token = 'token-default-token-default-token12',
    ): ZjmfUpstreamBinding {
        return ZjmfUpstreamBinding::query()->create([
            'user_id' => (int) $service->user_id,
            'service_id' => (int) $service->id,
            'downstream_url' => $url,
            'downstream_token' => $token,
            'downstream_id' => $downstreamId,
            'domain' => (string) $service->domain,
            'payload' => $payload,
        ]);
    }

    private function runJob(
        Service $service,
        string $type,
        string $event,
        ?int $bindingId = null,
        bool $manual = false,
    ): PushServiceToZjmfDownstreamJob {
        $job = new PushServiceToZjmfDownstreamJob((int) $service->id, $type, $event, $bindingId, $manual);
        $job->withFakeQueueInteractions();
        $job->handle(app(ZjmfDownstreamPushService::class));

        return $job;
    }

    /**
     * @return array<string, mixed>
     */
    private function deliveryState(ZjmfUpstreamBinding $binding): array
    {
        $payload = is_array($binding->payload) ? $binding->payload : [];
        $state = $payload[DownstreamDelivery::KEY] ?? null;

        return is_array($state) ? $state : [];
    }

    private function event(int $sequence): string
    {
        return sprintf('%020d', $sequence).str_repeat('0', 8);
    }

    private function assertReleasedWithin(PushServiceToZjmfDownstreamJob $job, int $min, int $max): void
    {
        $job->assertReleased();
        $fake = $job->job;
        $this->assertInstanceOf(FakeJob::class, $fake);
        $this->assertGreaterThanOrEqual($min, $fake->releaseDelay);
        $this->assertLessThanOrEqual($max, $fake->releaseDelay);
    }
}
