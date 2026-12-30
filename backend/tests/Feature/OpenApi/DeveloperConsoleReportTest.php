<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\OpenApi\ApiKeyService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 开放接口开发者调用报告与洞察（客户端/管理端既有端点扩展）。
 */
final class DeveloperConsoleReportTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2032, 2, 2)->setTime(12, 30, 0));
        Setting::setValues('open_api', ['enabled' => '1']);
    }

    public function test_client_report_is_owned_key_scoped_filtered_and_paginated(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        [$key] = app(ApiKeyService::class)->createForUser($owner, '报告测试密钥', ['products' => 'read']);
        [$otherKey] = app(ApiKeyService::class)->createForUser($other, '他人密钥', ['products' => 'read']);

        $this->insertLog($owner->id, $key->id, [
            'status_code' => 422,
            'path' => 'api/v2/open/products/101/quotes',
            'ip' => '203.0.113.5',
            'duration_ms' => 120,
            'created_at' => now()->subHours(2)->toDateTimeString(),
            'request_id' => 'req-a',
            'business_code' => 42200,
            'quote_items' => 3,
            'quote_failed' => 2,
            'quote_reason' => 'mixed',
            'alert_event' => 'server',
        ]);
        $this->insertLog($owner->id, $key->id, [
            'status_code' => 500,
            'path' => 'api/v2/open/products/102/quotes',
            'ip' => '203.0.113.6',
            'duration_ms' => 80,
            'created_at' => now()->subHour()->toDateTimeString(),
            'request_id' => 'req-b',
            'business_code' => 50000,
        ]);
        $this->insertLog($owner->id, $key->id, [
            'status_code' => 404,
            'path' => 'api/v2/open/products/103/quotes',
            'ip' => '203.0.113.8',
            'duration_ms' => 40,
            'created_at' => now()->subDays(2)->toDateTimeString(),
            'request_id' => 'req-c',
            'business_code' => 40400,
        ]);
        // 伪造同 key 但错误归属、以及上游渠道日志：都必须被 channel + user_id + key_id 排除。
        $this->insertLog($other->id, $key->id, [
            'status_code' => 500,
            'path' => 'api/v2/open/products/999/quotes',
            'created_at' => now()->subMinutes(10)->toDateTimeString(),
            'request_id' => 'wrong-owner',
            'business_code' => 50000,
        ]);
        $this->insertLog($owner->id, $otherKey->id, [
            'status_code' => 500,
            'path' => 'api/v2/open/products/999/quotes',
            'created_at' => now()->subMinutes(9)->toDateTimeString(),
            'request_id' => 'other-key',
            'business_code' => 50000,
        ]);
        $this->insertLog($owner->id, $key->id, [
            'channel' => 'zjmf_upstream',
            'status_code' => 500,
            'path' => 'api/v2/open/products/999/quotes',
            'created_at' => now()->subMinutes(8)->toDateTimeString(),
            'request_id' => 'upstream-channel',
            'business_code' => 50000,
        ]);

        Sanctum::actingAs($owner);
        $base = "/api/v2/client/api-keys/{$key->id}/usage-logs";
        $all = $this->getJson($base)->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.page', 1)
            ->assertJsonPath('data.page_size', 50)
            ->assertJsonCount(7, 'data.trend')
            ->assertJsonPath('data.trend.6.calls', 2)
            ->assertJsonPath('data.trend.6.failures', 2)
            ->assertJsonPath('data.trend.4.calls', 1)
            ->assertJsonPath('data.insights.sample', 2)
            ->assertJsonPath('data.insights.sample_limit', 1000)
            ->assertJsonPath('data.insights.ranking.0.route', 'GET /api/v2/open/products/{id}/quotes')
            ->assertJsonPath('data.insights.ranking.0.calls', 2)
            ->assertJsonPath('data.insights.ranking.0.p95', 120)
            ->assertJsonPath('data.insights.ranking.0.failures', 2)
            ->assertJsonPath('data.insights.alerts.0.event', 'server')
            ->assertJsonPath('data.insights.alerts.0.request_id', 'req-a')
            ->assertJsonMissingPath('data.list.0.user_id')
            ->assertJsonMissingPath('data.list.0.api_key_id')
            ->assertJsonMissingPath('data.list.0.secret')
            ->assertJsonMissingPath('data.list.0.request_body')
            ->assertDontSee('wrong-owner')
            ->assertDontSee('other-key')
            ->assertDontSee('upstream-channel');
        $errors = $all->json('data.insights.ranking.0.errors');
        $this->assertSame(1, $errors[422] ?? null);
        $this->assertSame(1, $errors[500] ?? null);
        $missing = $all->json('data.insights.missing');
        $this->assertNotContains('products', $missing);
        $this->assertContains('orders', $missing);
        $this->assertContains('batches', $missing);
        $this->assertContains('notifications', $missing);
        $this->assertSame(
            ['id', 'created_at', 'request_id', 'method', 'path', 'status_code', 'business_code', 'duration_ms', 'ip', 'quote_items', 'quote_failed', 'quote_reason', 'alert_event'],
            array_keys($all->json('data.list.0'))
        );
        $this->assertSame('req-b', $all->json('data.list.0.request_id'));
        $this->assertSame('req-a', $all->json('data.list.1.request_id'));
        $this->assertSame('203.0.113.5', $all->json('data.list.1.ip'));
        $this->assertSame(3, $all->json('data.list.1.quote_items'));
        $this->assertSame(2, $all->json('data.list.1.quote_failed'));
        $this->assertSame('mixed', $all->json('data.list.1.quote_reason'));
        $this->assertSame('server', $all->json('data.list.1.alert_event'));

        $query = http_build_query([
            'from' => '2032-02-02',
            'to' => '2032-02-02',
            'status' => '4xx',
            'business_code' => 42200,
            'path' => '/products/101',
            'request_id' => 'req-a',
        ]);
        $this->getJson($base.'?'.$query)->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonCount(1, 'data.list')
            ->assertJsonPath('data.list.0.request_id', 'req-a');
        $this->getJson($base.'?status=errors&from=2032-02-02&to=2032-02-02')->assertOk()
            ->assertJsonPath('data.total', 2);
        $this->getJson($base.'?status=500&from=2032-02-02&to=2032-02-02')->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.request_id', 'req-b');
        $this->getJson($base.'?page=1&page_size=1')->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonCount(1, 'data.list')
            ->assertJsonPath('data.page_size', 1);

        foreach ([
            'page_size=101',
            'status=6xx',
            'from=2032-02-03&to=2032-02-02',
            'export=not-bool',
            'user_id='.$other->id,
        ] as $invalid) {
            $this->getJson($base.'?'.$invalid)->assertUnprocessable();
        }

        Sanctum::actingAs($other);
        $this->getJson($base)->assertNotFound();
    }

    public function test_insights_are_bounded_and_csv_export_is_capped_and_formula_safe(): void
    {
        $owner = $this->createUser();
        [$key] = app(ApiKeyService::class)->createForUser($owner, '大样本密钥', ['products' => 'read']);
        $ownerId = (int) $owner->id;
        $keyId = (int) $key->id;
        $createdAt = now()->subMinutes(10)->toDateTimeString();
        $rows = [];
        for ($i = 1; $i <= 1005; $i++) {
            $rows[] = [
                'api_key_id' => $keyId,
                'user_id' => $ownerId,
                'channel' => 'open_api',
                'method' => 'GET',
                'path' => 'api/v2/open/products/555/quotes',
                'status_code' => $i >= 906 ? 500 : 200,
                'ip' => '203.0.113.9',
                'duration_ms' => 42,
                'created_at' => $createdAt,
                'request_id' => 'sample-'.$i,
                'business_code' => $i >= 906 ? 50000 : 0,
                'quote_items' => null,
                'quote_failed' => null,
                'quote_reason' => null,
                'alert_event' => null,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('api_key_usage_logs')->insert($chunk);
        }

        Sanctum::actingAs($owner);
        $base = "/api/v2/client/api-keys/{$keyId}/usage-logs";
        $this->getJson($base)->assertOk()
            ->assertJsonPath('data.total', 1005)
            ->assertJsonPath('data.insights.sample', 1000)
            ->assertJsonPath('data.insights.sample_limit', 1000)
            ->assertJsonPath('data.insights.ranking.0.calls', 1000)
            ->assertJsonPath('data.insights.ranking.0.p95', 42)
            ->assertJsonPath('data.insights.ranking.0.failures', 100)
            ->assertJsonPath('data.insights.ranking.0.errors.500', 100);

        // 最新一条恶意公式路径：CSV 必须导最多 1000 行且该单元格加 ' 前缀。
        $this->insertLog($ownerId, $keyId, [
            'path' => "=cmd|' /C calc'!A0",
            'status_code' => 200,
            'duration_ms' => 1,
            'ip' => '203.0.113.7',
            'created_at' => now()->subMinute()->toDateTimeString(),
            'request_id' => 'csv-inject',
            'business_code' => 0,
        ]);
        $csv = $this->getJson($base.'?export=1')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="api-key-'.$keyId.'-usage-logs-', (string) $csv->headers->get('Content-Disposition'));
        $content = (string) $csv->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $lines = preg_split('/\r\n|\n|\r/', trim(substr($content, 3))) ?: [];
        $this->assertCount(1001, $lines, 'CSV 应为表头 + 最多 1000 条明细');
        $header = str_getcsv($lines[0], ',', '"', '');
        $this->assertCount(12, $header);
        $parsed = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_slice($lines, 1));
        $injected = array_values(array_filter($parsed, static fn (array $row): bool => ($row[1] ?? '') === 'csv-inject'));
        $this->assertCount(1, $injected);
        $this->assertSame("'=cmd|' /C calc'!A0", $injected[0][3]);
        $this->assertStringNotContainsString(',=cmd', $content);
    }

    public function test_admin_report_requires_existing_open_api_view_permission(): void
    {
        $owner = $this->createUser();
        [$key] = app(ApiKeyService::class)->createForUser($owner, '管理报告密钥', ['products' => 'read']);
        $this->insertLog($owner->id, $key->id, [
            'status_code' => 500,
            'path' => 'api/v2/open/products/88/quotes',
            'duration_ms' => 25,
            'created_at' => now()->subMinutes(5)->toDateTimeString(),
            'request_id' => 'admin-report-1',
            'business_code' => 50000,
        ]);
        $url = "/api/v2/admin/open-api/keys/{$key->id}/usage-logs";

        $this->getJson($url)->assertUnauthorized();
        $this->createAdmin(AdminPermissions::LOG_LIST);
        $this->getJson($url)->assertForbidden();

        $this->createAdmin(AdminPermissions::OPEN_API_VIEW);
        $this->getJson($url.'?status=500')->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.request_id', 'admin-report-1')
            ->assertJsonPath('data.insights.sample', 1)
            ->assertJsonCount(7, 'data.trend');
        $csv = $this->getJson($url.'?export=1')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('admin-report-1', (string) $csv->getContent());
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'email' => "open-report-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Open Report',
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

    private function createAdmin(string $permission): AdminUser
    {
        $name = 'report-admin-'.bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => $name,
            'label' => $name,
            'permissions' => [$permission],
        ]);
        $admin = AdminUser::query()->create([
            'username' => $name,
            'password' => bin2hex(random_bytes(16)),
            'role_id' => (int) $role->id,
            'email' => $name.'@example.test',
            'status' => 1,
        ]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertLog(int $userId, int $keyId, array $overrides = []): void
    {
        DB::table('api_key_usage_logs')->insert(array_merge([
            'api_key_id' => $keyId,
            'user_id' => $userId,
            'channel' => 'open_api',
            'method' => 'GET',
            'path' => 'api/v2/open/balance',
            'status_code' => 200,
            'ip' => '203.0.113.1',
            'duration_ms' => 10,
            'created_at' => now()->toDateTimeString(),
            'request_id' => null,
            'business_code' => null,
            'quote_items' => null,
            'quote_failed' => null,
            'quote_reason' => null,
            'alert_event' => null,
        ], $overrides));
    }
}
