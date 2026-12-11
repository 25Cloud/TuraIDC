<?php

declare(strict_types=1);

namespace Tests\Feature;

require_once __DIR__.'/../Support/InstallsAutoRefundAddon.php';

use App\Constants\PaymentStatus;
use App\Models\IntegrationPlugin;
use App\Models\User;
use App\Services\Addons\AutoRefundPluginResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\InstallsAutoRefundAddon;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\AutoRefund\Models\AutoRefundApplication;
use TuraIDC\Plugins\Addons\AutoRefund\Services\AutoRefundService;

/**
 * 上游可见性复查。
 *
 * 上游 `api.php` 只有 query/submit/cancel，没有按申请查状态的接口，
 * 所以「同步上游审核结果」根本做不到——只能用「退款成立后上游销毁实例、
 * 该 hostid 从 query 列表消失」这一推断信号。
 *
 * 因此断言的重点是：**只写标记、不改状态、不动钱**。
 */
class AutoRefundUpstreamSyncTest extends TestCase
{
    use DatabaseTransactions;
    use InstallsAutoRefundAddon;

    private ?User $user = null;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->installAutoRefundAddon();
        $this->user = $this->makeRefundUser();
    }

    protected function tearDown(): void
    {
        $this->user = null;
        Cache::flush();

        parent::tearDown();
    }

    private function makeBridgeApplication(string $hostId, int $submittedMinutesAgo = 180): AutoRefundApplication
    {
        $fixture = $this->makeRefundService($this->user, [
            'host_id' => $hostId,
            'amount' => '100.00',
            'payment_status' => PaymentStatus::SUCCESS,
        ]);

        return $this->makeApplicationRow($this->user, $fixture['service']->id, [
            'upstream_product_id' => $hostId,
            'channel' => AutoRefundApplication::CHANNEL_BRIDGE,
            'status' => AutoRefundApplication::STATUS_PENDING_REVIEW,
            'submitted_at' => now()->subMinutes($submittedMinutesAgo),
        ]);
    }

    private function fakeUpstream(array $visibleHostIds, int $code = 200): void
    {
        $data = array_map(static fn (string $id): array => ['hostid' => $id], $visibleHostIds);

        Http::fake([
            self::TEST_API_BASE_URL => Http::response([
                'code' => $code,
                'msg' => $code === 200 ? 'ok' : 'upstream error',
                'data' => $data,
            ]),
        ]);
    }

    public function test_marks_absent_when_hostid_disappears_from_upstream(): void
    {
        $seen = $this->makeBridgeApplication('9001', 180);
        $gone = $this->makeBridgeApplication('9002', 180);

        // 上游可见列表里只剩 9001：9002 已经不在——疑似退款已成立
        $this->fakeUpstream(['9001']);

        $service = $this->app->make(AutoRefundService::class);
        $result = $service->recheckUpstreamPresence(olderThanMinutes: 60, limit: 50, apply: true);

        $this->assertSame(2, $result['checked']);
        $this->assertSame(1, $result['present']);
        $this->assertSame(1, $result['absent']);
        $this->assertEmpty($result['skipped']);
        $this->assertTrue($result['applied']);
        $this->assertCount(1, $result['absent_applications']);
        $this->assertSame($gone->id, $result['absent_applications'][0]['id']);

        $seen->refresh();
        $gone->refresh();

        // 写了标记
        $this->assertSame('present', (string) ($seen->response_meta['upstream_presence'] ?? ''));
        $this->assertSame('absent', (string) ($gone->response_meta['upstream_presence'] ?? ''));
        $this->assertNotNull($gone->response_meta['upstream_absent_at'] ?? null);

        // 推断不能动状态：仍留在待审核
        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, (string) $seen->status);
        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, (string) $gone->status);
        $this->assertNull($gone->settled_amount);
        // 余额纹丝不动
        $this->assertSame('0.00', (string) $this->user->fresh()->balance);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $gone = $this->makeBridgeApplication('9003', 180);
        $this->fakeUpstream([]);

        $service = $this->app->make(AutoRefundService::class);
        $result = $service->recheckUpstreamPresence(60, 50, apply: false);

        $this->assertSame(1, $result['checked']);
        $this->assertSame(1, $result['absent']);
        $this->assertFalse($result['applied']);

        $gone->refresh();
        $meta = (array) ($gone->response_meta ?? []);
        $this->assertArrayNotHasKey('upstream_presence', $meta);
        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, (string) $gone->status);
    }

    public function test_query_failure_marks_nothing_and_reports_skip(): void
    {
        $gone = $this->makeBridgeApplication('9004', 180);
        $this->fakeUpstream([], code: 500);

        $service = $this->app->make(AutoRefundService::class);
        $result = $service->recheckUpstreamPresence(60, 50, apply: true);

        $this->assertSame(1, $result['checked']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, $result['absent']);
        $this->assertStringContainsString('失败', $result['message']);

        $gone->refresh();
        $meta = (array) ($gone->response_meta ?? []);
        $this->assertArrayNotHasKey('upstream_presence', $meta);
    }

    public function test_recently_submitted_applications_are_not_rechecked(): void
    {
        // 提交 5 分钟前：低于 --older-than 阈值，避免刚提交就被误判
        $recent = $this->makeBridgeApplication('9005', 5);
        $this->fakeUpstream([]);

        $service = $this->app->make(AutoRefundService::class);
        $result = $service->recheckUpstreamPresence(60, 50, apply: true);

        $this->assertSame(0, $result['checked']);
        $this->assertStringContainsString('没有需要复查', $result['message']);

        $recent->refresh();
        $meta = (array) ($recent->response_meta ?? []);
        $this->assertArrayNotHasKey('upstream_presence', $meta);
    }

    public function test_resolver_returns_null_when_plugin_disabled(): void
    {
        // 插件目录在仓库里，resolver 靠 OptionalFeature 门控收敛：
        // 管理员停用后核心必须当作「没有这个能力」，而不是照旧每轮打上游。
        IntegrationPlugin::query()
            ->where('domain', 'addons')
            ->where('slug', 'auto_refund')
            ->update(['status' => IntegrationPlugin::STATUS_DISABLED]);

        Cache::flush();

        $resolver = $this->app->make(AutoRefundPluginResolver::class);
        $this->assertNull($resolver->resolve());
    }

    public function test_resolver_returns_sync_when_plugin_installed(): void
    {
        $this->installAutoRefundAddon();

        $resolver = $this->app->make(AutoRefundPluginResolver::class);
        $sync = $resolver->resolve();

        $this->assertNotNull($sync);
        $this->assertTrue($sync->syncable());
    }
}
