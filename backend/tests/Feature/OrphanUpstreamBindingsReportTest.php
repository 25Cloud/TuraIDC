<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrphanUpstreamBindingsReportTest extends TestCase
{
    protected function tearDown(): void
    {
        // 自建的插件行与绑定行都要清掉，别留给后面的用例（外键是 RESTRICT）。
        DB::table('service_upstream_bindings')
            ->whereIn('service_id', (array) $this->serviceIds)
            ->delete();

        if ($this->pluginId > 0) {
            DB::table('integration_plugins')->where('id', $this->pluginId)->delete();
        }

        parent::tearDown();
    }

    /** @var list<int> */
    private array $serviceIds = [];

    private int $pluginId = 0;

    public function test_orphan_report_lists_stale_upstream_bindings_and_keeps_data_intact(): void
    {
        $suffix = bin2hex(random_bytes(4));

        $user = User::query()->create([
            'email' => 'orphan-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'name' => 'Orphan Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
        ]);

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Orphan Service '.$suffix,
            'domain' => 'orphan-'.$suffix.'.example.com',
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
        ]);
        $this->serviceIds[] = (int) $service->id;

        // 这条用例原先直接取 integration_plugins 的第一行，有两个坑：
        //   1. 表为空时拿到 0，插入 service_upstream_bindings 直接外键报错；
        //   2. 表里恰好有别的用例建的插件（例如 RainbowClientTest 的 rainbow）时，
        //      绑定行会引用它，那个用例的 tearDown 删插件就会撞外键。
        // 所以固定自建一行，既不依赖也不牵连其它用例的数据。
        $pluginId = (int) DB::table('integration_plugins')->insertGetId([
            'domain' => 'upstream',
            'slug' => 'orphan_report_'.$suffix,
            'plugin_key' => 'zjmf_finance_'.$suffix,
            'name' => 'Orphan Report Fixture',
            'version' => '1.0.0',
            'entry_class' => 'App\\Services\\Upstream\\Drivers\\ZjmfFinanceDriver',
            'status' => 1,
            'installed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->pluginId = $pluginId;

        // 同一服务两条绑定：88002 是最新（id 更大），88001 是孤儿。
        DB::table('service_upstream_bindings')->insert([
            [
                'service_id' => $service->id,
                'plugin_id' => $pluginId,
                'provider_key' => 'zjmf_finance_api',
                'upstream_service_id' => '88001',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'service_id' => $service->id,
                'plugin_id' => $pluginId,
                'provider_key' => 'zjmf_finance_api',
                'upstream_service_id' => '88002',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->artisan('services:orphan-upstream-bindings', ['--service-id' => (int) $service->id])
            ->expectsOutputToContain('1 个服务存在 1 条孤儿绑定');

        // 只读诊断：不删除任何绑定数据。
        $this->assertSame(2, DB::table('service_upstream_bindings')
            ->where('service_id', $service->id)
            ->count());
    }
}
