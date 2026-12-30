<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\User\UserService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminServiceAmountRenewPricingSyncTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 旧实例金额 52.10/月对应的各周期基础价；商品定价故意填成无关数值，
     * 确保续费基础价按实例金额折算而不是误用商品价格。
     *
     * @var array<string, string>
     */
    private const OLD_BASE_AMOUNTS = [
        'monthly' => '52.10',
        'quarterly' => '156.30',
        'semiannually' => '312.60',
        'annually' => '625.20',
    ];

    /**
     * 新实例金额 80.30/月对应的各周期基础价。
     *
     * @var array<string, string>
     */
    private const NEW_BASE_AMOUNTS = [
        'monthly' => '80.30',
        'quarterly' => '240.90',
        'semiannually' => '481.80',
        'annually' => '963.60',
    ];

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function billingCycleProvider(): array
    {
        return [
            'monthly' => ['monthly', self::OLD_BASE_AMOUNTS['monthly'], self::NEW_BASE_AMOUNTS['monthly']],
            'quarterly' => ['quarterly', self::OLD_BASE_AMOUNTS['quarterly'], self::NEW_BASE_AMOUNTS['quarterly']],
            'semiannually' => ['semiannually', self::OLD_BASE_AMOUNTS['semiannually'], self::NEW_BASE_AMOUNTS['semiannually']],
            'annually' => ['annually', self::OLD_BASE_AMOUNTS['annually'], self::NEW_BASE_AMOUNTS['annually']],
        ];
    }

    #[DataProvider('billingCycleProvider')]
    public function test_amount_change_syncs_manual_prices_tied_to_old_amount_across_cycles(
        string $billingCycle,
        string $oldAmount,
        string $newAmount
    ): void {
        $lockedPricing = [];
        foreach (self::OLD_BASE_AMOUNTS as $cycle => $baseAmount) {
            $lockedPricing[$cycle] = [
                'enabled' => true,
                'base_amount' => $baseAmount,
                'manual_amount' => $baseAmount,
            ];
        }

        [$user, $service] = $this->createServiceFixture($billingCycle, $oldAmount, $lockedPricing);

        $this->updateMeta($user, $service, ['amount' => $newAmount]);

        $service = $service->refresh();
        $expected = [];
        foreach (self::NEW_BASE_AMOUNTS as $cycle => $baseAmount) {
            $expected[$cycle] = [
                'enabled' => true,
                'base_amount' => $baseAmount,
                'manual_amount' => $baseAmount,
            ];
        }

        $this->assertSame(number_format((float) $newAmount, 2, '.', ''), (string) $service->amount);
        $this->assertLockedPricingEquals($expected, $service);
        foreach (self::NEW_BASE_AMOUNTS as $cycle => $baseAmount) {
            $this->assertEquals((float) $baseAmount, $service->getLockedPrice($cycle), "{$cycle} 应使用更新后的续费价");
        }
    }

    public function test_amount_change_keeps_independent_manual_override_while_updating_tied_cycles(): void
    {
        $lockedPricing = [
            'monthly' => ['enabled' => true, 'base_amount' => '52.10', 'manual_amount' => '40.00'],
            'quarterly' => ['enabled' => true, 'base_amount' => '156.30', 'manual_amount' => '156.30'],
            'semiannually' => ['enabled' => true, 'base_amount' => '312.60', 'manual_amount' => '300.00'],
            'annually' => ['enabled' => true, 'base_amount' => '625.20', 'manual_amount' => '625.20'],
        ];

        [$user, $service] = $this->createServiceFixture('monthly', '52.10', $lockedPricing);

        $this->updateMeta($user, $service, ['amount' => '80.30']);

        $service = $service->refresh();
        $this->assertLockedPricingEquals([
            'monthly' => ['enabled' => true, 'base_amount' => '80.30', 'manual_amount' => '40.00'],
            'quarterly' => ['enabled' => true, 'base_amount' => '240.90', 'manual_amount' => '240.90'],
            'semiannually' => ['enabled' => true, 'base_amount' => '481.80', 'manual_amount' => '300.00'],
            'annually' => ['enabled' => true, 'base_amount' => '963.60', 'manual_amount' => '963.60'],
        ], $service);
        $this->assertEquals(40.0, $service->getLockedPrice('monthly'));
        $this->assertEquals(300.0, $service->getLockedPrice('semiannually'));
        $this->assertEquals(240.9, $service->getLockedPrice('quarterly'));
        $this->assertEquals(963.6, $service->getLockedPrice('annually'));
    }

    public function test_unchanged_or_omitted_amount_does_not_modify_locked_pricing(): void
    {
        $lockedPricing = [
            // 故意保留历史快照里不一致的 base_amount，验证金额未变化时不会重写 locked_pricing。
            'monthly' => ['enabled' => true, 'base_amount' => '50.00', 'manual_amount' => '52.10'],
            'quarterly' => ['enabled' => true, 'base_amount' => '156.30', 'manual_amount' => '140.00'],
            'semiannually' => ['enabled' => true, 'base_amount' => '312.60', 'manual_amount' => '312.60'],
            'annually' => ['enabled' => true, 'base_amount' => '625.20', 'manual_amount' => '600.00'],
        ];

        [$user, $service] = $this->createServiceFixture('monthly', '52.10', $lockedPricing);

        $this->updateMeta($user, $service, ['amount' => '52.10']);
        $service = $service->refresh();
        $this->assertSame('52.10', (string) $service->amount);
        $this->assertLockedPricingEquals($lockedPricing, $service);

        $this->updateMeta($user, $service, ['service_name' => '仅修改名称不调整金额']);
        $service = $service->refresh();
        $this->assertSame('52.10', (string) $service->amount);
        $this->assertLockedPricingEquals($lockedPricing, $service);
        $this->assertSame('仅修改名称不调整金额', (string) $service->name);
    }

    public function test_explicit_locked_pricing_override_takes_priority_over_amount_sync(): void
    {
        $lockedPricing = [
            'monthly' => ['enabled' => true, 'base_amount' => '52.10', 'manual_amount' => '52.10'],
            'quarterly' => ['enabled' => true, 'base_amount' => '156.30', 'manual_amount' => '140.00'],
            'semiannually' => ['enabled' => true, 'base_amount' => '312.60', 'manual_amount' => '312.60'],
            'annually' => ['enabled' => true, 'base_amount' => '625.20', 'manual_amount' => '625.20'],
        ];

        [$user, $service] = $this->createServiceFixture('monthly', '52.10', $lockedPricing);

        $this->updateMeta($user, $service, [
            'amount' => '80.30',
            'locked_pricing' => [
                'monthly' => ['enabled' => true, 'manual_amount' => 60],
                'quarterly' => ['enabled' => true, 'manual_amount' => 140],
            ],
        ]);

        $service = $service->refresh();
        $this->assertLockedPricingEquals([
            'monthly' => ['enabled' => true, 'base_amount' => '80.30', 'manual_amount' => '60.00'],
            'quarterly' => ['enabled' => true, 'base_amount' => '240.90', 'manual_amount' => '140.00'],
            'semiannually' => ['enabled' => true, 'base_amount' => '481.80', 'manual_amount' => '481.80'],
            'annually' => ['enabled' => true, 'base_amount' => '963.60', 'manual_amount' => '963.60'],
        ], $service);
        $this->assertEquals(60.0, $service->getLockedPrice('monthly'));
        $this->assertEquals(140.0, $service->getLockedPrice('quarterly'));
    }

    public function test_unconfigured_locked_pricing_is_not_created_when_amount_changes(): void
    {
        [$user, $service] = $this->createServiceFixture('monthly', '52.10', []);

        $this->updateMeta($user, $service, ['amount' => '80.30']);

        $service = $service->refresh();
        $this->assertSame('80.30', (string) $service->amount);
        $this->assertSame([], $service->locked_pricing ?? []);
        $this->assertEquals(80.3, $service->getLockedPrice('monthly'));
        $this->assertEquals(240.9, $service->getLockedPrice('quarterly'));
    }

    /**
     * @param  array<string, array<string, mixed>>  $lockedPricing
     * @return array{0: User, 1: Service}
     */
    private function createServiceFixture(string $billingCycle, string $amount, array $lockedPricing): array
    {
        $suffix = bin2hex(random_bytes(4));

        $user = User::query()->create([
            'email' => 'service-amount-sync-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'name' => '续费价格同步测试商品 '.$suffix,
            'product_type' => 'server',
            'pricing' => [
                'monthly' => '9.90',
                'quarterly' => '29.70',
                'semiannually' => '59.40',
                'annually' => '118.80',
            ],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => '续费价格同步测试实例 '.$suffix,
            'domain' => 'service-amount-sync-'.$suffix.'.example.com',
            'billing_cycle' => $billingCycle,
            'amount' => $amount,
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => $lockedPricing,
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 1,
        ]);

        return [$user, $service];
    }

    /**
     * MySQL JSON 列会调整对象键顺序，这里按周期逐项比较内容。
     *
     * @param  array<string, array<string, mixed>>  $expected
     */
    private function assertLockedPricingEquals(array $expected, Service $service): void
    {
        $actual = $service->locked_pricing ?? [];

        $this->assertSame(count($expected), count($actual));
        foreach ($expected as $cycle => $entry) {
            $this->assertArrayHasKey($cycle, $actual);
            $this->assertSame($entry, $actual[$cycle]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateMeta(User $user, Service $service, array $data): void
    {
        $console = $this->createMock(ClientServiceConsoleService::class);
        $console->method('getDetailForUser')->willReturn([]);
        $this->app->instance(ClientServiceConsoleService::class, $console);

        app(UserService::class)->updateServiceMeta($user, (int) $service->id, $data);
    }
}
