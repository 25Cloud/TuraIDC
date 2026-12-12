<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 「我的服务」列表的多 IP 下发。
 *
 * 背景：`transformListItem()` 此前只下发 `upstream.dedicated_ip`，
 * 于是多 IP 实例（IPv6 段、额外 IPv4）在列表里只能看到一个地址，
 * 用户必须进详情页才知道自己还有别的 IP。这里锁住列表必须带上 assigned_ips，
 * 以及上游脏数据的收敛口径。
 */
class ClientServiceListAssignedIpsTest extends TestCase
{
    private ?User $user = null;

    private ?Product $product = null;

    private ?Order $order = null;

    /** @var array<int, int> */
    private array $serviceIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = bin2hex(random_bytes(4));

        $this->user = User::query()->create([
            'email' => 'multi-ip-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Multi IP '.$suffix,
        ]);

        $this->product = Product::query()->create([
            'name' => 'Multi IP Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '19.90'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 5,
            'status' => 1,
            'sort_order' => 0,
            'provision_module' => null,
            'auto_setup' => 0,
        ]);

        $this->order = Order::query()->create([
            'order_no' => 'MULTIIP'.strtoupper($suffix),
            'user_id' => (int) $this->user->id,
            'product_id' => (int) $this->product->id,
            'type' => 'new',
            'amount' => '19.90',
            'discount' => '0.00',
            'paid_amount' => '19.90',
            'billing_cycle' => 'monthly',
            'config_snapshot' => [],
            'config_pricing_snapshot' => [],
            'coupon_snapshot' => [],
            'status' => OrderStatus::COMPLETED,
            'paid_at' => now(),
        ]);

        Sanctum::actingAs($this->user);
    }

    protected function tearDown(): void
    {
        // 服务先删：products 上有外键指向，顺序反了会撞约束
        if ($this->serviceIds !== []) {
            DB::table('services')->whereIn('id', $this->serviceIds)->delete();
        }

        DB::table('orders')->where('id', (int) ($this->order?->id ?? 0))->delete();
        DB::table('products')->where('id', (int) ($this->product?->id ?? 0))->delete();

        if ($this->user !== null) {
            DB::table('user_accounts')->where('user_id', (int) $this->user->id)->delete();
            $this->user->forceDelete();
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $provisionData
     */
    private function createService(array $provisionData): int
    {
        $service = Service::query()->create([
            'user_id' => (int) $this->user->id,
            'product_id' => (int) $this->product->id,
            'order_id' => (int) $this->order->id,
            'name' => 'Multi IP '.bin2hex(random_bytes(3)),
            'domain' => '',
            'billing_cycle' => 'monthly',
            'amount' => '19.90',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => ['monthly' => '19.90'],
            'provision_data' => $provisionData,
            'expires_at' => now()->addDays(30),
            'auto_renew' => 1,
        ]);

        $this->serviceIds[] = (int) $service->id;

        return (int) $service->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchListItem(int $serviceId): array
    {
        $response = $this->getJson('/api/v2/client/services?page=1&page_size=50')
            ->assertOk()
            ->assertJsonPath('code', 0);

        foreach ((array) $response->json('data.list') as $item) {
            if ((int) ($item['id'] ?? 0) === $serviceId) {
                return (array) $item;
            }
        }

        $this->fail('列表里没有找到刚创建的服务 #'.$serviceId);
    }

    public function test_list_item_exposes_assigned_ips_alongside_dedicated_ip(): void
    {
        $dedicated = '2408:871a:b000:2:0:1:0:28d';
        $assigned = [
            '2408:871a:b000:2:0:1:0:295',
            '2408:871a:b000:2:0:1:0:294',
            '2408:871a:b000:2:0:1:0:293',
        ];

        $serviceId = $this->createService([
            'dedicated_ip' => $dedicated,
            'assigned_ips' => $assigned,
            'upstream_status' => 'active',
        ]);

        $item = $this->fetchListItem($serviceId);

        $this->assertSame($dedicated, $item['upstream']['dedicated_ip']);
        $this->assertSame($assigned, $item['upstream']['assigned_ips']);
    }

    public function test_assigned_ips_normalizes_dirty_upstream_values(): void
    {
        // 上游常见三种脏数据：逗号拼串、把独立 IP 也塞进附加列表、带备注的非 IP 串
        $serviceId = $this->createService([
            'dedicated_ip' => '203.0.113.9',
            'assigned_ips' => '203.0.113.10, 203.0.113.11 203.0.113.9,5.6.7.8(备用，线路2)',
        ]);

        $item = $this->fetchListItem($serviceId);

        // 独立 IP 不在附加列表里重复出现；非 IP 的备注串被丢掉
        $this->assertSame(['203.0.113.10', '203.0.113.11'], $item['upstream']['assigned_ips']);
    }

    public function test_assigned_ips_is_empty_array_when_service_has_single_ip(): void
    {
        $serviceId = $this->createService([
            'dedicated_ip' => '198.51.100.7',
            'assigned_ips' => [],
        ]);

        $item = $this->fetchListItem($serviceId);

        $this->assertSame('198.51.100.7', $item['upstream']['dedicated_ip']);
        $this->assertSame([], $item['upstream']['assigned_ips']);
    }
}
