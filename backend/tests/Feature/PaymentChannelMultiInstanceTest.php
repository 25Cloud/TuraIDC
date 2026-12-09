<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\IntegrationPlugin;
use App\Models\Role;
use App\Services\Integrations\Payments\PaymentChannelService;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Support\AdminPermissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 支付渠道多实例：同一插件下配多套上游（易支付本体 + GorixPay）。
 *
 * 关键约束（也是本文件要锁住的三件事）：
 *  1. 没有渠道实例时行为不变——读插件自身配置，存量部署零影响；
 *  2. 有实例时按 channel_key 取配置，两个实例的密钥互不覆盖；
 *  3. 编辑实例时密钥留空表示「不修改」，不能把已存私钥清空。
 */
class PaymentChannelMultiInstanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 测试库是共享的、不带 RefreshDatabase：不清表会让上一个用例的渠道残留到下一个。
        // integration_plugins 被 gateway_logs 等表外键引用，truncate 前必须临时关掉外键检查。
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ([
                'integration_plugin_bindings',
                'integration_plugin_configs',
                'integration_plugin_runtime_logs',
                'gateway_logs',
                'integration_plugins',
            ] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->truncate();
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    public function test_resolved_config_falls_back_to_plugin_config_without_channels(): void
    {
        $plugin = $this->installEpayPlugin();
        $service = app(PaymentChannelService::class);

        $list = $service->listForPlugin($plugin);

        // 没有任何 binding 时给一条「默认配置」投影，管理端不会看到空列表
        $this->assertCount(1, $list);
        $this->assertTrue($list[0]['is_default_config']);
        $this->assertSame('merchant-10001', $list[0]['config']['merchant_id'] ?? null);
        // 密钥不随列表下发
        $this->assertArrayNotHasKey('merchant_key', $list[0]['config'] ?? []);

        // 不带 channel_key 时拿到的就是插件配置（改造前行为）
        $resolved = $service->resolvedConfig($plugin);
        $this->assertSame('merchant-10001', $resolved['merchant_id']);
        $this->assertSame('secret-key', $resolved['merchant_key']);
    }

    public function test_multiple_channels_keep_separate_credentials(): void
    {
        $plugin = $this->installEpayPlugin();
        $service = app(PaymentChannelService::class);

        $service->save($plugin, 'epay-main', '易支付主站', [
            'enabled' => true,
            'merchant_id' => 'pid-main',
            'api_endpoint' => 'https://zpayz.cn',
            'sign_type' => 'MD5',
            'payment_types' => ['alipay'],
        ], [
            'merchant_key' => 'key-main',
        ], 1, 0);

        $service->save($plugin, 'gorix', 'GorixPay', [
            'enabled' => true,
            'merchant_id' => 'pid-gorix',
            'api_endpoint' => 'https://gorix.example.test',
            'sign_type' => 'MD5',
            'payment_types' => ['alipay', 'wxpay'],
        ], [
            'merchant_key' => 'key-gorix',
        ], 1, 1);

        $main = $service->resolvedConfig($plugin, 'epay-main');
        $gorix = $service->resolvedConfig($plugin, 'gorix');

        $this->assertSame('pid-main', $main['merchant_id']);
        $this->assertSame('key-main', $main['merchant_key']);
        $this->assertSame('https://zpayz.cn', $main['api_endpoint']);

        $this->assertSame('pid-gorix', $gorix['merchant_id']);
        $this->assertSame('key-gorix', $gorix['merchant_key']);
        $this->assertSame('https://gorix.example.test', $gorix['api_endpoint']);

        // 两个实例的密钥不能串
        $this->assertNotSame($main['merchant_key'], $gorix['merchant_key']);

        $list = $service->listForPlugin($plugin);
        $this->assertCount(2, $list);
        // priority 升序：epay-main(0) 在前
        $this->assertSame('epay-main', $list[0]['channel_key']);
        $this->assertSame('gorix', $list[1]['channel_key']);
        $this->assertSame('epay-main', $service->defaultChannelKey($plugin));
    }

    public function test_editing_channel_without_secret_keeps_existing_secret(): void
    {
        $plugin = $this->installEpayPlugin();
        $service = app(PaymentChannelService::class);

        $service->save($plugin, 'gorix', 'GorixPay', [
            'enabled' => true,
            'merchant_id' => 'pid-gorix',
            'api_endpoint' => 'https://gorix.example.test',
            'sign_type' => 'MD5',
            'payment_types' => ['alipay'],
        ], ['merchant_key' => 'original-key']);

        // 只改显示名，不提交密钥
        $service->save($plugin, 'gorix', 'GorixPay 新名字', [
            'enabled' => true,
            'merchant_id' => 'pid-gorix',
            'api_endpoint' => 'https://gorix.example.test',
            'sign_type' => 'MD5',
            'payment_types' => ['alipay'],
        ], []);

        $resolved = $service->resolvedConfig($plugin, 'gorix');
        $this->assertSame('original-key', $resolved['merchant_key']);

        $list = $service->listForPlugin($plugin);
        $this->assertCount(1, $list);
        $this->assertSame('GorixPay 新名字', $list[0]['name']);
    }

    public function test_runtime_execute_honours_channel_key(): void
    {
        $plugin = $this->installEpayPlugin();
        $service = app(PaymentChannelService::class);

        $service->save($plugin, 'gorix', 'GorixPay', [
            'enabled' => true,
            'merchant_id' => 'pid-gorix',
            'api_endpoint' => 'https://gorix.example.test',
            'sign_type' => 'MD5',
            'payment_types' => ['alipay'],
        ], ['merchant_key' => 'key-gorix']);

        // 运行时按 channel_key 解析配置：enabled 判定用的就是该渠道的配置
        $runtime = app(PluginRuntimeRegistry::class);
        $withChannel = $runtime->execute('payment', 'epay', 'payment.is_enabled', [], ['channel_key' => 'gorix']);
        $this->assertTrue((bool) ($withChannel['data']['enabled'] ?? false));

        // 不存在的渠道回退插件默认配置，不能抛异常把下单打断
        $fallback = $runtime->execute('payment', 'epay', 'payment.is_enabled', [], ['channel_key' => 'not-exists']);
        $this->assertTrue((bool) ($fallback['data']['enabled'] ?? false));
    }

    public function test_channel_api_requires_manage_permission(): void
    {
        $this->ensurePluginTables();
        $plugin = $this->installEpayPlugin();

        $payload = [
            'channel_key' => 'gorix',
            'name' => 'GorixPay',
            'status' => 1,
            'config' => [
                'enabled' => true,
                'merchant_id' => 'pid-gorix',
                'api_endpoint' => 'https://gorix.example.test',
                'sign_type' => 'MD5',
                'payment_types' => ['alipay'],
            ],
            'secrets' => ['merchant_key' => 'key-gorix'],
        ];

        $this->getJson('/api/v2/admin/integration-plugins/'.$plugin->id.'/channels')
            ->assertUnauthorized()
            ->assertJsonPath('code', 40100);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::INTEGRATION_PLUGIN_VIEW]));

        $this->getJson('/api/v2/admin/integration-plugins/'.$plugin->id.'/channels')
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 只有查看权限不能改收款账户
        $this->postJson('/api/v2/admin/integration-plugins/'.$plugin->id.'/channels', $payload)
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        Sanctum::actingAs($this->createAdmin([AdminPermissions::INTEGRATION_PLUGIN_MANAGE]));

        $this->postJson('/api/v2/admin/integration-plugins/'.$plugin->id.'/channels', $payload)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.channel.channel_key', 'gorix')
            ->assertJsonPath('data.channel.name', 'GorixPay');

        $this->getJson('/api/v2/admin/integration-plugins/'.$plugin->id.'/channels')
            ->assertOk()
            ->assertJsonPath('data.default_channel', 'gorix');

        $this->deleteJson('/api/v2/admin/integration-plugins/'.$plugin->id.'/channels/gorix')
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    private function installEpayPlugin(): IntegrationPlugin
    {
        $this->ensurePluginTables();

        $scanner = app(PluginScanner::class);
        $installer = app(PluginInstaller::class);
        $configRepository = app(PluginConfigRepository::class);

        $manifest = $scanner->requireManifest('payment', 'epay');
        $plugin = $installer->install('payment', 'epay');
        $configRepository->save($plugin, $manifest, [
            'enabled' => true,
            'api_endpoint' => 'https://zpayz.cn',
            'merchant_id' => 'merchant-10001',
            'sign_type' => 'MD5',
            'merchant_key' => 'secret-key',
            'payment_types' => ['alipay'],
        ]);
        $plugin = $plugin->fresh('config') ?? $plugin;

        return $installer->enable($plugin);
    }

    private function ensurePluginTables(): void
    {
        if (! Schema::hasTable('integration_plugins')) {
            Schema::create('integration_plugins', function (Blueprint $table): void {
                $table->id();
                $table->string('domain');
                $table->string('slug');
                $table->string('plugin_key');
                $table->string('name');
                $table->string('version')->default('1.0.0');
                $table->unsignedTinyInteger('status')->default(0);
                $table->string('manifest_hash')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('integration_plugin_configs')) {
            Schema::create('integration_plugin_configs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('plugin_id');
                $table->json('config_json')->nullable();
                $table->longText('secret_json')->nullable();
                $table->json('has_secret_json')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('integration_plugin_bindings')) {
            Schema::create('integration_plugin_bindings', function (Blueprint $table): void {
                $table->id();
                $table->string('domain', 32);
                $table->unsignedBigInteger('plugin_id');
                $table->string('binding_type', 50);
                $table->string('bindable_type', 120)->default('global');
                $table->unsignedBigInteger('bindable_id')->default(0);
                $table->string('binding_key', 120);
                $table->string('provider_key', 120)->nullable();
                $table->integer('priority')->default(0);
                $table->unsignedTinyInteger('status')->default(1);
                $table->json('config_json')->nullable();
                $table->longText('secret_json')->nullable();
                $table->json('has_secret_json')->nullable();
                $table->json('runtime_policy_json')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->string('backfill_batch_id', 64)->nullable();
                $table->timestamps();
                $table->unique(['domain', 'binding_type', 'bindable_type', 'bindable_id', 'binding_key'], 'plugin_bindings_unique');
            });
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'channel-admin-'.$suffix,
            'label' => 'Channel Admin',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'channel-admin-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Channel Admin',
            'email' => 'channel-admin-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }
}
