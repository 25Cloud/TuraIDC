<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\AlertChannel;
use App\Constants\AlertLevel;
use App\Constants\AlertScene;
use App\Models\AdminUser;
use App\Models\AlertLog;
use App\Models\Role;
use App\Models\Setting;
use App\Services\System\AlertService;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 运维告警通道的行为契约。
 *
 * 重点覆盖三条硬约束，而不是只测「能发出去」：
 * 1. 开关关闭时绝不能发（否则配好之后一上线就刷群）；
 * 2. 同场景同对象在去重窗口内只发一次（否则上游余额不足会把群刷爆）；
 * 3. 通道失败不影响调用方（告警挂在支付回调与开通流程上，外抛会搞挂主业务）。
 */
class AlertChannelTest extends TestCase
{
    /** @var list<array{group_key: string, item_key: string, item_value: mixed}> */
    private array $originalRows = [];

    /** @var list<array{admin: int, role: int}> */
    private array $createdAdmins = [];

    /** @var list<int> 本用例写进 alert_logs 的记录，tearDown 清掉 */
    private array $createdLogIds = [];

    private const TOUCHED_KEYS = [
        'enabled',
        'webhook_wecom',
        'webhook_dingtalk',
        'webhook_feishu',
        'secret_dingtalk',
        'secret_feishu',
        'scene_supplier_low_balance_enabled',
        'scene_provision_failed_enabled',
        'scene_queue_backlog_enabled',
        'scene_payment_callback_anomaly_enabled',
        'scene_schedule_task_failed_enabled',
        'throttle_minutes',
        'timeout_seconds',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // 测试库不走 RefreshDatabase，逐项备份 settings 并在 tearDown 还原，
        // 避免告警开关残留影响后续用例（典型「单跑绿、整批红」）。
        foreach (self::TOUCHED_KEYS as $key) {
            $row = DB::table('settings')
                ->where('group_key', 'alert')
                ->where('item_key', $key)
                ->first(['item_value']);

            $this->originalRows[] = [
                'group_key' => 'alert',
                'item_key' => $key,
                'item_value' => $row?->item_value,
            ];
        }

        Setting::forgetCachedGroup('alert');
    }

    protected function tearDown(): void
    {
        if ($this->createdLogIds !== []) {
            DB::table('alert_logs')->whereIn('id', $this->createdLogIds)->delete();
        }

        foreach ($this->originalRows as $row) {
            $query = DB::table('settings')
                ->where('group_key', $row['group_key'])
                ->where('item_key', $row['item_key']);

            $row['item_value'] === null
                ? $query->delete()
                : $query->update(['item_value' => $row['item_value']]);
        }

        foreach ($this->createdAdmins as $created) {
            DB::table('admin_users')->where('id', $created['admin'])->delete();
            DB::table('roles')->where('id', $created['role'])->delete();
        }

        Setting::forgetCachedGroup('alert');

        parent::tearDown();
    }

    public function test_alert_is_skipped_when_master_switch_off(): void
    {
        Http::fake();

        $this->setAlertConfig([
            'enabled' => '0',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
            'scene_supplier_low_balance_enabled' => '1',
        ]);

        $sent = app(AlertService::class)->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足',
            ['供应商' => '测试供应商'],
            'supplier:1'
        );

        $this->assertFalse($sent);
        Http::assertNothingSent();
    }

    public function test_alert_is_skipped_when_scene_switch_off(): void
    {
        Http::fake();

        $this->setAlertConfig([
            'enabled' => '1',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
            // 总开关开、但余额场景关
            'scene_supplier_low_balance_enabled' => '0',
        ]);

        $sent = app(AlertService::class)->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足',
            [],
            'supplier:1'
        );

        $this->assertFalse($sent);
        Http::assertNothingSent();
    }

    public function test_same_scene_and_target_is_deduplicated_within_window(): void
    {
        Http::fake([
            'qyapi.weixin.qq.com/*' => Http::response(['errcode' => 0, 'errmsg' => 'ok']),
        ]);

        $this->setAlertConfig([
            'enabled' => '1',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
            'scene_supplier_low_balance_enabled' => '1',
            'throttle_minutes' => '5',
        ]);

        $service = app(AlertService::class);

        $first = $service->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足',
            [],
            'supplier:7'
        );
        $second = $service->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足',
            [],
            'supplier:7'
        );

        $this->assertTrue($first, '首次告警应发出');
        $this->assertFalse($second, '同一对象在去重窗口内不应重复发出');

        // 关键：只发一次，不是两次
        Http::assertSentCount(1);
    }

    public function test_different_targets_are_not_deduplicated_together(): void
    {
        Http::fake([
            'qyapi.weixin.qq.com/*' => Http::response(['errcode' => 0, 'errmsg' => 'ok']),
        ]);

        $this->setAlertConfig([
            'enabled' => '1',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
            'scene_supplier_low_balance_enabled' => '1',
            'throttle_minutes' => '5',
        ]);

        $service = app(AlertService::class);

        $service->send(AlertScene::SUPPLIER_LOW_BALANCE, AlertLevel::WARNING, 'A 供应商余额不足', [], 'supplier:1');
        $service->send(AlertScene::SUPPLIER_LOW_BALANCE, AlertLevel::WARNING, 'B 供应商余额不足', [], 'supplier:2');

        // A 的告警不能把 B 压掉——这是去重键必须带业务标识的原因
        Http::assertSentCount(2);
    }

    public function test_wecom_business_error_is_reported_as_failure(): void
    {
        // 企微即使 HTTP 200 也可能业务失败（key 失效）。只判 HTTP 状态会把
        // 「地址过期」误判成发送成功，是告警链路最常见的静默失效。
        Http::fake([
            'qyapi.weixin.qq.com/*' => Http::response(['errcode' => 93000, 'errmsg' => 'invalid webhook url']),
        ]);

        $this->setAlertConfig([
            'enabled' => '1',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=bad',
            'scene_supplier_low_balance_enabled' => '1',
        ]);

        $sent = app(AlertService::class)->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足',
            [],
            'supplier:9'
        );

        $this->assertFalse($sent, 'errcode 非 0 必须判为发送失败');

        $log = AlertLog::query()->where('scene', AlertScene::SUPPLIER_LOW_BALANCE)->latest('id')->first();
        $this->assertNotNull($log);
        $this->createdLogIds[] = (int) $log->id;
        $this->assertFalse((bool) $log->success);
        $this->assertStringContainsString('93000', (string) $log->error_message);
    }

    public function test_channel_failure_does_not_throw_to_caller(): void
    {
        // 告警挂在支付回调、开通流程上：通道炸了必须吞掉，
        // 否则会为了发一条通知而让一笔支付失败。
        Http::fake([
            'qyapi.weixin.qq.com/*' => fn () => throw new \RuntimeException('网络不可达'),
        ]);

        $this->setAlertConfig([
            'enabled' => '1',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
            'scene_supplier_low_balance_enabled' => '1',
        ]);

        $sent = app(AlertService::class)->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足',
            [],
            'supplier:11'
        );

        $this->assertFalse($sent, '通道异常时返回 false，但不抛异常');
    }

    public function test_alert_log_records_successful_delivery(): void
    {
        Http::fake([
            'qyapi.weixin.qq.com/*' => Http::response(['errcode' => 0, 'errmsg' => 'ok']),
        ]);

        $this->setAlertConfig([
            'enabled' => '1',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
            'scene_supplier_low_balance_enabled' => '1',
        ]);

        app(AlertService::class)->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足：测试供应商',
            ['当前余额' => '10.00'],
            'supplier:12'
        );

        $log = AlertLog::query()->where('scene', AlertScene::SUPPLIER_LOW_BALANCE)->latest('id')->first();
        $this->assertNotNull($log);
        $this->createdLogIds[] = (int) $log->id;

        $this->assertTrue((bool) $log->success);
        $this->assertSame(AlertChannel::WECOM, (string) $log->channel);
        $this->assertSame(AlertLevel::WARNING, (string) $log->level);
        $this->assertSame('10.00', (string) ($log->context['当前余额'] ?? ''));
    }

    public function test_dingtalk_signature_is_appended_when_secret_configured(): void
    {
        Http::fake([
            'oapi.dingtalk.com/*' => Http::response(['errcode' => 0, 'errmsg' => 'ok']),
        ]);

        $this->setAlertConfig([
            'enabled' => '1',
            'webhook_dingtalk' => 'https://oapi.dingtalk.com/robot/send?access_token=test',
            'secret_dingtalk' => 'SECtest123456',
            'scene_supplier_low_balance_enabled' => '1',
        ]);

        app(AlertService::class)->send(
            AlertScene::SUPPLIER_LOW_BALANCE,
            AlertLevel::WARNING,
            '上游余额不足',
            [],
            'supplier:13'
        );

        // 配了加签密钥就必须带 timestamp + sign，否则钉钉返回 errcode=310000
        Http::assertSent(function ($request): bool {
            $url = $request->url();

            return str_contains($url, 'timestamp=') && str_contains($url, 'sign=');
        });
    }

    public function test_config_endpoint_hides_webhook_secret(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::SETTINGS_VIEW]));

        $this->setAlertConfig([
            'enabled' => '1',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=SUPER_SECRET_KEY',
        ]);

        $response = $this->getJson('/api/v2/admin/alert/config')->assertOk();

        $raw = (string) $response->getContent();

        // webhook 地址里带 key，等价于凭据：接口绝不能回显原文，
        // 只回「是否已配置」，否则任何能打开设置页的管理员都能拿到推送凭据。
        $this->assertStringNotContainsString('SUPER_SECRET_KEY', $raw);
        $this->assertTrue((bool) $response->json('data.channels.0.configured'));
    }

    public function test_saving_empty_secret_preserves_existing_value(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::SETTINGS_MANAGE]));

        $original = 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=ORIGINAL';

        $this->setAlertConfig(['webhook_wecom' => $original]);

        // 前端拿不到原文，保存时提交空字符串必须视为「不修改」，
        // 否则管理员每次点保存都会把已配好的 webhook 清空。
        $this->putJson('/api/v2/admin/alert/config', [
            'webhook_wecom' => '',
            'enabled' => true,
        ])->assertOk();

        $this->assertSame($original, (string) Setting::getValue('alert', 'webhook_wecom'));
    }

    public function test_test_endpoint_reports_per_channel_result(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::SETTINGS_MANAGE]));

        Http::fake([
            'qyapi.weixin.qq.com/*' => Http::response(['errcode' => 0, 'errmsg' => 'ok']),
        ]);

        $this->setAlertConfig([
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
        ]);

        $response = $this->postJson('/api/v2/admin/alert/test', [
            'channel' => AlertChannel::WECOM,
        ])->assertOk();

        $this->assertTrue((bool) $response->json('data.results.0.success'));

        $log = AlertLog::query()->where('scene', AlertScene::CHANNEL_TEST)->latest('id')->first();
        if ($log !== null) {
            $this->createdLogIds[] = (int) $log->id;
        }
    }

    public function test_test_endpoint_works_even_when_master_switch_off(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::SETTINGS_MANAGE]));

        Http::fake([
            'qyapi.weixin.qq.com/*' => Http::response(['errcode' => 0, 'errmsg' => 'ok']),
        ]);

        // 总开关关着时点「发送测试」仍要能发：否则「关掉全部告警后想验证通道」
        // 会变成死路，管理员只能靠猜。
        $this->setAlertConfig([
            'enabled' => '0',
            'webhook_wecom' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=test',
        ]);

        $response = $this->postJson('/api/v2/admin/alert/test', [
            'channel' => AlertChannel::WECOM,
        ])->assertOk();

        $this->assertTrue((bool) $response->json('data.results.0.success'));

        $log = AlertLog::query()->where('scene', AlertScene::CHANNEL_TEST)->latest('id')->first();
        if ($log !== null) {
            $this->createdLogIds[] = (int) $log->id;
        }
    }

    public function test_alert_logs_endpoint_requires_settings_view_permission(): void
    {
        // 无任何权限的账号不能读台账：台账里有供应商名、订单号、客户名
        Sanctum::actingAs($this->createAdmin([]));

        $this->getJson('/api/v2/admin/alert/logs')->assertStatus(403);
    }

    /**
     * @param  array<string, string>  $values
     */
    private function setAlertConfig(array $values): void
    {
        Setting::setValues('alert', $values);
        Setting::forgetCachedGroup('alert');
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));

        $role = Role::query()->create([
            'name' => 'alert-test-'.$suffix,
            'label' => 'Alert Test',
            'permissions' => $permissions,
        ]);

        $admin = AdminUser::query()->create([
            'username' => 'alert-test-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);

        $this->createdAdmins[] = ['admin' => (int) $admin->id, 'role' => (int) $role->id];

        return $admin;
    }
}
