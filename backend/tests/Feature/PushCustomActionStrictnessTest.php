<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use App\Services\ZjmfUpstream\PushService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PushCustomActionStrictnessTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_refresh_may_fall_back_to_idempotent_success(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'push-custom-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'custom_display_name' => 'Push Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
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
            'name' => 'Push Service '.$suffix,
            'domain' => 'push-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);

        $area = $this->createMock(ServiceConsoleAreaService::class);
        $area->method('proxyModuleAction')->willReturn(null);
        $push = new PushService($area);

        $rejected = $push->provisionCustom($user, (int) $service->id, ['id' => $service->id, 'func' => 'deleteResource']);
        $this->assertSame(400, $rejected['status']);
        $this->assertStringContainsString('不支持该操作或上游未返回结果', $rejected['msg']);

        $refresh = $push->provisionCustom($user, (int) $service->id, ['id' => $service->id, 'func' => 'refresh']);
        $this->assertSame(200, $refresh['status']);
        $this->assertSame(['id' => (int) $service->id], $refresh['data']);
    }
}
