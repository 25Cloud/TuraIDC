<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Upstream\ProviderKey;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 客户端实例列表 / 详情透出「已删除」标签。
 *
 * 背景：status 字段仍为 4（已取消），只有 provision_data 里 provider_key + upstream_status
 * 明确表明魔方财务或魔方云已删除时才在展示层改成「已删除」，其它状态、其它供应商、普通取消一律不变。
 */
class ClientServiceDeletedStatusLabelTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private Product $product;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        Queue::fake();

        $suffix = bin2hex(random_bytes(4));
        $this->user = User::query()->create([
            'email' => 'deleted-label-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => 'Deleted Label '.$suffix,
            'status' => 1,
        ]);
        $this->product = Product::query()->create([
            'name' => 'Deleted Label Product '.$suffix,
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
            'order_no' => 'DELLBL'.strtoupper($suffix),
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
        DB::table('services')->where('user_id', (int) $this->user->id)->delete();
        DB::table('orders')->where('id', (int) $this->order->id)->delete();
        DB::table('products')->where('id', (int) $this->product->id)->delete();
        DB::table('user_accounts')->where('user_id', (int) $this->user->id)->delete();
        $this->user->forceDelete();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $provisionData
     */
    private function createService(int $status, array $provisionData): Service
    {
        return Service::query()->create([
            'user_id' => (int) $this->user->id,
            'product_id' => (int) $this->product->id,
            'order_id' => (int) $this->order->id,
            'name' => 'Deleted Label '.bin2hex(random_bytes(3)),
            'domain' => '',
            'billing_cycle' => 'monthly',
            'amount' => '19.90',
            'status' => $status,
            'locked_pricing' => ['monthly' => '19.90'],
            'provision_data' => $provisionData,
            'expires_at' => now()->addDays(30),
            'auto_renew' => 1,
        ]);
    }

    /**
     * 列表接口里按实例 ID 取回一行。
     *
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

        throw new \RuntimeException('列表里没有找到实例 #'.$serviceId);
    }

    /**
     * @return list<array{0: int, 1: array<string, mixed>, 2: string}>
     */
    public static function labelCases(): array
    {
        return [
            '魔方云明确已删除' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::MOFANG_CLOUD_API, 'upstream_status' => 'deleted'],
                '已删除',
            ],
            '魔方财务明确已删除' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::ZJMF_FINANCE_API, 'upstream_status' => 'deleted'],
                '已删除',
            ],
            '魔方云普通取消' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::MOFANG_CLOUD_API, 'upstream_status' => 'cancelled'],
                '已取消',
            ],
            '其它供应商明确已删除不推断' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::HOSTING_PANEL_API, 'upstream_status' => 'deleted'],
                '已取消',
            ],
            '已开通实例不受上游 deleted 影响' => [
                ServiceStatus::ACTIVE,
                ['provider_key' => ProviderKey::MOFANG_CLOUD_API, 'upstream_status' => 'deleted'],
                '已开通',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $provisionData
     */
    #[DataProvider('labelCases')]
    public function test_client_list_and_detail_use_the_display_label(int $status, array $provisionData, string $expected): void
    {
        $service = $this->createService($status, $provisionData);

        $item = $this->fetchListItem((int) $service->id);
        $this->assertSame($status, $item['status']);
        $this->assertSame($expected, $item['status_label'], '列表 status_label 应走 ServiceStatus::label');

        $this->getJson('/api/v2/client/services/'.$service->id)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.service.status', $status)
            ->assertJsonPath('data.service.status_label', $expected);
    }
}
