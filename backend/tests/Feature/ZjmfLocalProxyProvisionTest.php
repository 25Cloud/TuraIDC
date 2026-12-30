<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Jobs\ServiceConsoleSyncJob;
use App\Jobs\SyncSupplierBalanceJob;
use App\Models\Service;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\User\AccountService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class ZjmfLocalProxyProvisionTest extends ZjmfLocalProxyTestCase
{
    public static function uncertainStates(): array
    {
        return [['unknown'], ['task'], ['off']];
    }

    public static function untrustedReceipts(): array
    {
        return [
            'missing' => [['status' => 'success']],
            'bad suffix' => [['id' => '88oops']],
            'list' => [['id' => [88]]],
            'conflicting ids' => [['id' => 89, 'data' => ['id' => 88]]],
            'error despite id' => [['id' => 88, 'code' => 500]],
            'challenge despite id' => [['status' => 'success', 'data' => ['id' => 88, 'second_verify' => 1]]],
        ];
    }

    #[DataProvider('uncertainStates')]
    public function test_unknown_task_and_off_never_complete_until_a_stable_on_detail_is_read_from_the_same_host(string $state): void
    {
        [$service, $job] = $this->pendingPurchase(['id' => 88, 'status' => $state]);
        Http::fake([
            'cloud.example.test/v1/clouds/88' => Http::sequence()
                ->push(['id' => 88, 'status' => 'task'])
                ->push(['id' => 88, 'status' => 'off'])
                ->push(['id' => 89, 'status' => 'on'])
                ->push(['id' => 88, 'status' => 'off'])
                ->push(['id' => 88, 'status' => 'on', 'mainip' => '192.0.2.88']),
        ]);
        foreach ([1, 2, 3] as $attempt) {
            $this->check($job, $attempt)->assertReleased(60 * 2 ** ($attempt - 1));
            $this->assertSame(ServiceStatus::PENDING, (int) $service->fresh()->status);
            $this->assertSame(OrderStatus::PROCESSING, (int) $service->order->fresh()->status);
        }
        $this->check($job, 4)->assertNotReleased();
        $this->assertSame(ServiceStatus::PENDING, (int) $service->fresh()->status);
        $this->assertSame(OrderStatus::PROCESSING, (int) $service->order->fresh()->status);

        // 原订单状态查询端点再次只读确认同一台已开机实例，才完成订单；绝不重新下单。
        $this->travel(6)->seconds();
        $this->getJson(self::CONSOLE.'/mf_cloud/'.$service->id.'/status', $this->login())
            ->assertJsonPath('status', 200)->assertJsonPath('data.domainstatus', 'Active');
        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
        $this->assertSame(OrderStatus::COMPLETED, (int) $service->order->fresh()->status);
        $this->assertCount(5, Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/clouds/88')));
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
    }

    public function test_changed_controller_account_revoked_access_uncertain_receipt_and_wrong_host_binding_never_confirm_or_contact_master(): void
    {
        [$service, $job] = $this->pendingPurchase(['id' => 89, 'status' => 'on']);
        $state = $service->provision_data;
        $service->update(['provision_data' => ['upstream_provision_uncertain_at' => now()->toDateTimeString()] + $state]);
        $this->check($job, 1)->assertNotReleased();

        $service->update(['provision_data' => $state]);
        $service->upstreamBinding->supplierPluginBinding->update(['account_name' => 'other-fixture']);
        Http::fake(['cloud.example.test/v1/clouds/88' => Http::response(['id' => 88, 'status' => 'on'])]);
        $this->check($job, 2)->assertNotReleased();
        Http::assertNothingSent();
        $this->assertSame(ServiceStatus::PENDING, (int) $service->fresh()->status);
        $this->assertSame(OrderStatus::PROCESSING, (int) $service->order->fresh()->status);

    }

    public function test_wrong_host_binding_never_reads_another_instance_or_completes_original_order(): void
    {
        // 原始回执编号与实际主控实例绑定不同：状态端点不得改去读另一个实例。
        [$service] = $this->pendingPurchase(['id' => 88, 'status' => 'unknown']);
        $service->upstreamBinding->update(['upstream_service_id' => '89']);
        Http::fake(['cloud.example.test/v1/clouds/89' => Http::response(['id' => 89, 'status' => 'on'])]);
        $this->getJson(self::CONSOLE.'/mf_cloud/'.$service->id.'/status', $this->login())
            ->assertJsonPath('data.domainstatus', 'Pending');
        Http::assertNothingSent();
        $this->assertSame(OrderStatus::PROCESSING, (int) $service->order->fresh()->status);
    }

    #[DataProvider('untrustedReceipts')]
    public function test_original_order_remains_pending_without_repurchasing_when_create_receipt_is_untrusted(array $receipt): void
    {
        Http::fake(['cloud.example.test/v1/clouds' => Http::response($receipt + ['password' => 'private-response'])]);
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        Bus::fake([ServiceConsoleSyncJob::class, PushServiceToZjmfDownstreamJob::class, SyncSupplierBalanceJob::class]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('status', 400);
        $service = $invoice->refresh()->service;
        $this->assertNotEmpty($service->provision_data['upstream_provision_uncertain_at'] ?? null);
        $this->assertTrue((bool) ($invoice->config_snapshot['requires_refund'] ?? false));
        $this->assertStringNotContainsString('private-response', json_encode($service->provision_data, JSON_THROW_ON_ERROR));
        $this->assertNull($service->upstreamBinding);
        $before = Http::recorded()->count();
        $this->getJson(self::CONSOLE.'/mf_cloud/'.$service->id.'/status', $this->login())->assertJsonPath('status', 400);
        Http::assertSentCount($before);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/clouds')));
        $this->assertSame('72.00', $this->buyer->fresh()->balance);
        Bus::assertNotDispatched(ServiceConsoleSyncJob::class);
    }

    /** @return array{Service, ServiceConsoleSyncJob} */
    private function pendingPurchase(array $firstDetail): array
    {
        Http::fake(['cloud.example.test/v1/clouds/88' => Http::response($firstDetail)]);
        $site = $this->purchaseFixture();
        $invoice = $this->createInvoice($site);
        app(AccountService::class)->setCashBalance($this->buyer, '100.00');
        Bus::fake([ServiceConsoleSyncJob::class, PushServiceToZjmfDownstreamJob::class, SyncSupplierBalanceJob::class]);
        $this->payInvoice($site, $invoice->id)->assertJsonPath('data.paid', true)
            ->assertJsonPath('data.domainstatus', 'Pending')->assertJsonPath('data.hostid', [$invoice->service_id]);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/clouds')));
        $job = Bus::dispatched(ServiceConsoleSyncJob::class)->sole();
        $this->assertSame(4, $job->tries);
        $this->assertSame(88, $job->pendingProvision['host_id']);
        $this->assertIsString($job->pendingProvision['local_scope'] ?? null);
        config(['services.zjmf_upstream.local_purchase_enabled' => false, 'services.zjmf_upstream.local_management_enabled' => false]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['cloud.example.test/v1/login*' => Http::response('"simulated-session"')]);

        return [$invoice->refresh()->service, $job];
    }

    private function check(ServiceConsoleSyncJob $job, int $attempt): ServiceConsoleSyncJob
    {
        $this->travel(1)->minute();
        $check = (clone $job)->withFakeQueueInteractions();
        $check->job->attempts = $attempt;
        $check->handle(app(ServiceDetailService::class));

        return $check;
    }
}
