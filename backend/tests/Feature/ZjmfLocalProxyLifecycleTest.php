<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\ServiceStatus;
use App\Jobs\ConfirmDownstreamLifecycleJob;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\Invoice;
use App\Models\OperationLog;
use App\Models\Refund;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\Supplier;
use App\Models\ZjmfUpstreamBinding;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\ZjmfLifecycleRuntime;

final class ZjmfLocalProxyLifecycleTest extends ZjmfLocalProxyTestCase
{
    public function test_suspension_retries_only_read_controller_and_resume_honors_expiry(): void
    {
        $service = $this->activeLocalHost();
        $runtime = $this->fakeLifecycleRuntime($service);
        $auth = $this->login();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $payload = [
            'reason' => '代理商维护',
            'host_uid' => 'fixture-host', 'product_uid' => 'fixture-product', 'config_version' => 1,
            '_trace_id' => str_repeat('a', 64), '_idempotency_key' => str_repeat('b', 64),
        ];

        Sleep::fake();
        $runtime->mode = 'delayed';
        $this->post($path.'/suspend', $payload, $auth)->assertOk()->assertJsonPath('status', 400);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        Queue::assertPushed(ConfirmDownstreamLifecycleJob::class, 1);
        Bus::assertNotDispatched(PushServiceToZjmfDownstreamJob::class);

        $runtime->state = 'Suspended';
        $runtime->returnedId++;
        $this->post($path.'/suspend', $payload, $auth)->assertOk()->assertJsonPath('status', 400);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);

        $runtime->returnedId = $runtime->boundId;
        $this->post($path.'/suspend', ['reason' => '重试'] + $payload, $auth)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('data.domainstatus', 'Suspended');
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->refresh()->status);
        $this->assertSame($payload['reason'], $service->suspended_reason);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', $service->provision_data);

        $runtime->mode = 'immediate';
        $service->update(['suspended_reason' => Service::SUSPENDED_REASON_EXPIRED]);
        $this->post($path.'/unsuspend', [], $auth)->assertOk()->assertJsonPath('status', 400);
        $this->assertSame([['suspend', $runtime->boundId]], $runtime->calls);
        $service->update(['suspended_reason' => $payload['reason']]);
        $this->post($path.'/unsuspend', [], $auth)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('data.domainstatus', 'Active');
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->refresh()->status);
        $this->assertNull($service->suspended_reason);
        $this->assertSame([['suspend', $runtime->boundId], ['unsuspend', $runtime->boundId]], $runtime->calls);
    }

    public function test_native_lifecycle_waits_for_same_request_without_resending(): void
    {
        $service = $this->activeLocalHost();
        $runtime = $this->fakeLifecycleRuntime($service);
        $auth = $this->login();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $runtime->mode = 'delayed';
        Sleep::fake();
        foreach (['suspend' => 'Suspended', 'unsuspend' => 'Active'] as $action => $state) {
            Sleep::whenFakingSleep(function () use ($runtime, $state): void {
                $runtime->state = $state;
            });
            $this->post($path.'/'.$action, [], $auth)->assertJsonPath('status', 200)->assertJsonPath('data.domainstatus', $state);
            $this->assertArrayNotHasKey('zjmf_pending_lifecycle', $service->refresh()->provision_data);
        }
        $this->assertSame([['suspend', $runtime->boundId], ['unsuspend', $runtime->boundId]], $runtime->calls);
    }

    #[DataProvider('cancellationTypes')]
    public function test_cancellation_records_one_request_without_deleting_or_refunding(string $type, int $status): void
    {
        $service = $this->activeLocalHost();
        $service->update(['status' => $status]);
        Queue::fake();
        Bus::fake();
        $auth = $this->login();
        $balance = $this->buyer->fresh()->balance;
        $httpRequests = Http::recorded()->count();
        $path = self::BASE.'/host/cancel';
        $invoices = Invoice::query()->where('user_id', $this->buyer->id)->count();
        $payload = ['id' => (string) $service->id, 'type' => $type, 'reason' => '代理商删除'];

        foreach ([['type' => 'terminate'], ['id' => [$service->id]], ['reason' => ''], ['reason' => str_repeat('字', 256)]] as $invalid) {
            $this->post($path, $invalid + $payload, $auth)->assertOk()->assertJsonPath('status', 400);
        }
        $this->assertArrayNotHasKey('zjmf_local_cancel_request', $service->refresh()->provision_data);

        $accepted = $this->post($path, $payload, $auth)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonMissingPath('data.domainstatus')->json();
        $request = $service->refresh()->provision_data['zjmf_local_cancel_request'];
        $this->assertSame($type, $request['type']);
        $this->assertSame($payload['reason'], $request['reason']);
        $this->assertIsInt($request['requested_at']);

        $retry = ['reason' => '重试不能覆盖首笔', 'type' => $type === 'Immediate' ? 'Endofbilling' : 'Immediate'];
        $this->post($path, $retry + $payload, $auth)->assertOk()->assertExactJson($accepted);
        $this->assertSame($request, $service->refresh()->provision_data['zjmf_local_cancel_request']);
        $this->assertSame($status, (int) $service->status);
        $this->assertSame(InvoiceStatus::PAID, (int) $service->invoice->status);
        $this->assertSame($invoices, Invoice::query()->where('user_id', $this->buyer->id)->count());
        $this->assertSame($balance, $this->buyer->fresh()->balance);
        $this->assertFalse(Refund::query()->where('user_id', $this->buyer->id)->exists());
        $this->assertSame(1, OperationLog::query()->where('action', 'service.console.cancel_request')
            ->where('subject_id', $service->id)->count());
        $this->assertCount($httpRequests, Http::recorded());
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
    }

    public static function cancellationTypes(): array
    {
        return [
            '立即退订申请' => ['Immediate', ServiceStatus::ACTIVE],
            '到期退订申请' => ['Endofbilling', ServiceStatus::SUSPENDED],
        ];
    }

    public function test_rebind_after_initial_check_blocks_suspend_and_unsuspend_before_outbound(): void
    {
        $service = $this->activeLocalHost();
        $runtime = $this->fakeLifecycleRuntime($service);
        $auth = $this->login();
        $path = self::CONSOLE.'/mf_cloud/'.$service->id;
        $binding = ServiceUpstreamBinding::query()->where('service_id', $service->id)->sole();
        $originalHost = (string) $binding->upstream_service_id;

        $runtime->onRead = function () use ($binding): void {
            $binding->update(['upstream_service_id' => '89']);
        };
        $result = $this->post($path.'/suspend', ['reason' => '维护'], $auth)->assertOk()->json();
        $this->assertSame(400, $result['status']);
        $this->assertSame('实例绑定已变化，未提交操作', $result['msg']);
        $this->assertSame([], $runtime->calls);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', $service->refresh()->provision_data);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);

        $binding->update(['upstream_service_id' => $originalHost]);
        $runtime->mode = 'immediate';
        $this->post($path.'/suspend', ['reason' => '维护'], $auth)->assertJsonPath('status', 200);
        $this->assertSame([['suspend', $runtime->boundId]], $runtime->calls);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->refresh()->status);

        $runtime->state = 'Suspended';
        $binding->update(['upstream_service_id' => '89']);
        $result = $this->post($path.'/unsuspend', [], $auth)->assertOk()->json();
        $this->assertSame(400, $result['status']);
        $this->assertSame('实例绑定已变化，未提交操作', $result['msg']);
        $this->assertSame([['suspend', $runtime->boundId]], $runtime->calls);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->refresh()->status);

        $binding->update(['upstream_service_id' => $originalHost]);
        $token = ZjmfUpstreamBinding::query()->where('service_id', $service->id)->sole()->downstream_token;
        ZjmfUpstreamBinding::query()->where('service_id', $service->id)->update(['downstream_token' => str_repeat('b', 32)]);
        $result = $this->post($path.'/unsuspend', [], $auth)->assertOk()->json();
        $this->assertSame(400, $result['status']);
        $this->assertSame([['suspend', $runtime->boundId]], $runtime->calls);
        ZjmfUpstreamBinding::query()->where('service_id', $service->id)->update(['downstream_token' => $token]);

        $runtime->onRead = function () use ($binding): void {
            $binding->update(['upstream_service_id' => '89']);
        };
        $result = $this->post($path.'/unsuspend', [], $auth)->assertOk()->json();
        $this->assertSame(400, $result['status']);
        $this->assertSame('实例绑定已变化，未提交操作', $result['msg']);
        $this->assertSame([['suspend', $runtime->boundId]], $runtime->calls);
        $binding->update(['upstream_service_id' => $originalHost]);
        $this->assertArrayNotHasKey('zjmf_pending_lifecycle', $service->refresh()->provision_data);
    }

    private function fakeLifecycleRuntime(Service $service): ZjmfLifecycleRuntime
    {
        Queue::fake();
        Bus::fake([PushServiceToZjmfDownstreamJob::class]);
        $identity = app(PluginBindingResolver::class)->serviceUpstreamIdentity($service);
        $this->assertNotNull($identity);
        $supplier = Supplier::query()->findOrFail($identity['supplier_id']);
        $runtime = new ZjmfLifecycleRuntime;
        $runtime->boundId = $runtime->returnedId = (int) $identity['upstream_host_id'];
        $detail = $this->partialMock(ServiceDetailService::class);
        $detail->shouldReceive('resolveUpstreamContext')->andReturn([$runtime, $supplier, $runtime->boundId, '']);
        $detail->shouldReceive('forgetDetailCaches');

        return $runtime;
    }
}
