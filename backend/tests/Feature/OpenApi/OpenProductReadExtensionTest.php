<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Constants\ProductType;
use App\Models\AgentGroup;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\SecondProductGroup;
use App\Models\Setting;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\QuoteDiagnosis;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * P1 商品选购/报价读 API：选购选项、批量选项、参考价、单件诊断、批量报价。
 *
 * 只读断言：隐藏项/成本/上游消息不外泄；本地读端点无上游 HTTP；
 * 批量报价逐件隔离并把统计落到既有审计列；旧单件成功契约不变。
 */
final class OpenProductReadExtensionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValues('open_api', [
            'enabled' => '1',
            'rate_limit' => '120',
            'write_rate_limit' => '30',
        ]);
    }

    public function test_product_read_endpoints_require_products_read_scope(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct();
        [$financeKey, $financePlain] = $this->createKey($user, ['finance' => 'read']);
        [, $productsPlain] = $this->createKey($user, ['products' => 'read']);

        $urls = [
            "/api/v2/open/products/{$product->id}/purchase-options",
            "/api/v2/open/products/batch-purchase-options?product_ids={$product->id}",
            "/api/v2/open/products/reference-prices?product_ids={$product->id}",
            "/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$product->id}",
            "/api/v2/open/products/{$product->id}/quotes?billing_cycle=monthly",
        ];

        foreach ($urls as $url) {
            $this->flushHeaders()->getJson($url)->assertUnauthorized();
            $this->withToken($financePlain)->getJson($url)->assertForbidden();
            $this->withToken($productsPlain)->getJson($url)->assertOk();
        }
        $this->assertSame((int) $user->id, (int) $financeKey->user_id);
    }

    public function test_purchase_options_and_batch_options_are_visible_and_hidden_safe(): void
    {
        Http::fake();
        $user = $this->createUser();
        [, $plain] = $this->createKey($user, ['products' => 'read']);

        $leaf = $this->visibleLeaf();
        $config = $this->pricedConfigOptions();
        $visible = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '10.00', 'quarterly' => '0.00'],
            'config_options' => $config,
        ]);
        $offSale = $this->createProduct([
            'product_group_id' => $leaf->id,
            'status' => 0,
        ]);
        $hiddenGroup = $this->createProduct([
            'product_group_id' => $this->visibleLeaf(0)->id,
        ]);
        $ungrouped = $this->createProduct(['product_group_id' => null]);

        $single = $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$visible->id}/purchase-options")
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.product_id', (int) $visible->id)
            ->assertJsonPath('data.billing_cycles.0.code', 'monthly')
            ->assertJsonPath('data.billing_cycles.0.label', '月付');
        $this->assertTrue($single->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($single->headers->hasCacheControlDirective('private'));

        $options = collect($single->json('data.config_options'))->keyBy('key');
        $this->assertSame(['os', 'bw', 'data_disk'], array_column($single->json('data.config_options'), 'key'));
        $this->assertSame('select', $options['os']['type']);
        $this->assertTrue($options['os']['required']);
        $this->assertSame([['value' => 'debian', 'label' => 'Debian 12']], $options['os']['choices']);
        $this->assertSame('range', $options['data_disk']['type']);
        $this->assertSame(0, $options['data_disk']['min']);
        $this->assertSame(100, $options['data_disk']['max']);
        $this->assertSame(10, $options['data_disk']['step']);
        $this->assertSame('G', $options['data_disk']['unit']);
        $this->assertStringNotContainsString('secret-image', $single->getContent());
        $this->assertStringNotContainsString('hidden_item', $single->getContent());
        $this->assertStringNotContainsString('secret-option', $single->getContent());
        $this->assertStringNotContainsString('购买须知', $single->getContent());

        $ids = "{$offSale->id},{$visible->id},{$visible->id},99999999,{$hiddenGroup->id},{$ungrouped->id}";
        $batch = $this->withToken($plain)
            ->getJson('/api/v2/open/products/batch-purchase-options?product_ids='.$ids)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonCount(5, 'data.list')
            ->assertJsonPath('data.list.0', ['product_id' => (int) $offSale->id, 'available' => false])
            ->assertJsonPath('data.list.1.product_id', (int) $visible->id)
            ->assertJsonPath('data.list.1.available', true)
            ->assertJsonPath('data.list.2', ['product_id' => 99999999, 'available' => false])
            ->assertJsonPath('data.list.3', ['product_id' => (int) $hiddenGroup->id, 'available' => false])
            ->assertJsonPath('data.list.4', ['product_id' => (int) $ungrouped->id, 'available' => false]);
        $this->assertStringNotContainsString('secret-image', $batch->getContent());
        $this->assertStringNotContainsString('secret-option', $batch->getContent());

        $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$hiddenGroup->id}/purchase-options")
            ->assertNotFound()
            ->assertJsonPath('code', 40400);

        $this->withToken($plain)
            ->getJson('/api/v2/open/products/batch-purchase-options?product_ids='.implode(',', range(1, 11)))
            ->assertStatus(422);
        $this->withToken($plain)
            ->getJson('/api/v2/open/products/batch-purchase-options?product_ids=0')
            ->assertStatus(422);
        $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$visible->id}/purchase-options?extra=1")
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_reference_prices_apply_agent_discount_and_per_cycle_setup_fee_without_upstream(): void
    {
        Http::fake();
        $user = $this->createUser();
        $agent = AgentGroup::query()->create([
            'name' => 'Open API Agent '.bin2hex(random_bytes(3)),
            'code' => 'openapi-'.bin2hex(random_bytes(4)),
            'status' => 1,
            'default_discount_rate' => '80.00',
        ]);
        $user->forceFill(['agent_group_id' => $agent->id])->save();
        [, $plain] = $this->createKey($user, ['products' => 'read']);

        $leaf = $this->visibleLeaf();
        $product = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '29.99', 'quarterly' => '0.00', 'annually' => '299.00', 'one_time' => '0.00'],
            'setup_fee' => '50.00',
            'setup_fees' => ['monthly' => '5.00', 'annually' => '20.00'],
        ]);
        $offSale = $this->createProduct(['product_group_id' => $leaf->id, 'status' => 0]);
        $noPrice = $this->createProduct(['product_group_id' => $leaf->id, 'pricing' => ['monthly' => '0.00']]);
        $hiddenGroup = $this->createProduct(['product_group_id' => $this->visibleLeaf(0)->id]);
        $ungrouped = $this->createProduct(['product_group_id' => null]);
        $ids = "{$offSale->id},{$product->id},{$product->id},99999999,{$hiddenGroup->id},{$ungrouped->id},{$noPrice->id}";

        $response = $this->withToken($plain)
            ->getJson('/api/v2/open/products/reference-prices?product_ids='.$ids)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonCount(6, 'data.list')
            ->assertJsonPath('data.list.0.available', false)
            ->assertJsonPath('data.list.1', [
                'product_id' => (int) $product->id,
                'available' => true,
                'prices' => [
                    ['billing_cycle' => 'monthly', 'amount' => '27.99'],
                    ['billing_cycle' => 'annually', 'amount' => '255.20'],
                ],
            ])
            ->assertJsonPath('data.list.2', ['product_id' => 99999999, 'available' => false])
            ->assertJsonPath('data.list.3', ['product_id' => (int) $hiddenGroup->id, 'available' => false])
            ->assertJsonPath('data.list.4', ['product_id' => (int) $ungrouped->id, 'available' => false])
            ->assertJsonPath('data.list.5', ['product_id' => (int) $noPrice->id, 'available' => false]);
        $this->assertStringNotContainsString('quote_token', $response->getContent());
        $this->assertStringNotContainsString('cost_amount', $response->getContent());

        $tooMany = implode(',', range(1, 51));
        foreach ([
            '/api/v2/open/products/reference-prices?product_ids='.$tooMany,
            '/api/v2/open/products/reference-prices?product_ids=0',
            '/api/v2/open/products/reference-prices?product_ids=1,,2',
            '/api/v2/open/products/reference-prices?product_ids=1&config[os]=1',
        ] as $invalid) {
            $this->withToken($plain)->getJson($invalid)->assertStatus(422);
        }

        Http::assertNothingSent();
    }

    public function test_show_and_quotes_share_visible_sale_boundary_for_hidden_group_and_type(): void
    {
        Http::fake();
        $user = $this->createUser();
        [, $plain] = $this->createKey($user, ['products' => 'read']);

        $visible = $this->createProduct([
            'product_group_id' => $this->visibleLeaf()->id,
            'pricing' => ['monthly' => '10.00'],
        ]);
        $hiddenGroup = $this->createProduct([
            'product_group_id' => $this->visibleLeaf(0)->id,
            'pricing' => ['monthly' => '10.00'],
        ]);

        // 基线：三层分组与类型均可见时，既有 show/quotes 保持原成功契约。
        $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$visible->id}")
            ->assertOk()
            ->assertJsonPath('data.id', (int) $visible->id);
        $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$visible->id}/quotes?billing_cycle=monthly")
            ->assertOk()
            ->assertJsonPath('data.total_amount', '10.00')
            ->assertJsonPath('data.quote_token', fn ($token): bool => is_string($token) && $token !== '');
        $this->withToken($plain)
            ->getJson('/api/v2/open/products/not-a-number')
            ->assertNotFound();
        $this->withToken($plain)
            ->getJson('/api/v2/open/products/not-a-number/quotes?billing_cycle=monthly')
            ->assertNotFound();

        // 隐藏三层分组：单件详情/报价与 purchase-options 同为 404；批量逐件不可用且不发 token。
        foreach ([
            "/api/v2/open/products/{$hiddenGroup->id}",
            "/api/v2/open/products/{$hiddenGroup->id}/quotes?billing_cycle=monthly",
            "/api/v2/open/products/{$hiddenGroup->id}/purchase-options",
        ] as $url) {
            $this->withToken($plain)->getJson($url)->assertNotFound()->assertJsonPath('code', 40400);
        }
        $this->withToken($plain)
            ->getJson("/api/v2/open/products/batch-purchase-options?product_ids={$hiddenGroup->id}")
            ->assertOk()
            ->assertJsonPath('data.list.0', ['product_id' => (int) $hiddenGroup->id, 'available' => false]);
        $hiddenQuote = $this->withToken($plain)
            ->getJson("/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$hiddenGroup->id}")
            ->assertOk()
            ->assertJsonPath('data.list.0', ['product_id' => (int) $hiddenGroup->id, 'available' => false]);
        $this->assertStringNotContainsString('quote_token', $hiddenQuote->getContent());

        // 商品类型被后台隐藏：根分组 code=vps 从 visibleValues() 消失，同一商品也必须不可见。
        $originalItems = ProductType::items();
        try {
            $hiddenItems = array_map(static function (array $item): array {
                if (($item['value'] ?? '') === 'vps') {
                    $item['is_hidden'] = true;
                }

                return $item;
            }, $originalItems);
            ProductType::saveItems($hiddenItems);
            ProductType::resetCache();
            $this->assertNotContains('vps', ProductType::visibleValues());

            foreach ([
                "/api/v2/open/products/{$visible->id}",
                "/api/v2/open/products/{$visible->id}/quotes?billing_cycle=monthly",
                "/api/v2/open/products/{$visible->id}/purchase-options",
            ] as $url) {
                $this->withToken($plain)->getJson($url)->assertNotFound()->assertJsonPath('code', 40400);
            }
            $this->withToken($plain)
                ->getJson("/api/v2/open/products/batch-purchase-options?product_ids={$visible->id}")
                ->assertOk()
                ->assertJsonPath('data.list.0', ['product_id' => (int) $visible->id, 'available' => false]);
            $hiddenTypeQuote = $this->withToken($plain)
                ->getJson("/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$visible->id}")
                ->assertOk()
                ->assertJsonPath('data.list.0', ['product_id' => (int) $visible->id, 'available' => false]);
            $this->assertStringNotContainsString('quote_token', $hiddenTypeQuote->getContent());
        } finally {
            ProductType::saveItems($originalItems);
            ProductType::resetCache();
        }

        // 恢复类型后既有端点恢复成功，确认测试静态缓存已清理。
        $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$visible->id}")
            ->assertOk()
            ->assertJsonPath('data.id', (int) $visible->id);

        Http::assertNothingSent();
    }

    public function test_batch_quotes_support_per_product_config_and_isolate_failures(): void
    {
        Http::fake();
        $user = $this->createUser();
        [$key, $plain] = $this->createKey($user, ['products' => 'read']);
        $leaf = $this->visibleLeaf();

        $options = [
            ['field' => 'bw', 'name' => '带宽', 'option_type' => 10, 'required' => 1, 'sub' => [
                ['id' => 21, 'option_name' => '10Mbps', 'value' => '10', 'pricing' => ['monthly' => '10.00']],
                ['id' => 22, 'option_name' => '20Mbps', 'value' => '20', 'pricing' => ['monthly' => '5.00']],
            ]],
            ['field' => 'secret', 'name' => '隐藏必选', 'option_type' => 2, 'required' => 1, 'hidden' => 1, 'sub' => [
                ['id' => 31, 'option_name' => 'secret-sub', 'value' => 'secret-value'],
            ]],
        ];
        $flexible = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '0.00'],
            'config_options' => $options,
        ]);
        $normal = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '15.00'],
            'config_options' => $options,
        ]);

        $url = '/api/v2/open/products/batch-quotes?billing_cycle=monthly'
            ."&product_ids={$flexible->id},{$normal->id},{$normal->id},99999999"
            ."&config_by_product[{$normal->id}][bw]=20";
        $response = $this->withToken($plain)
            ->withHeaders(['X-Request-Id' => 'batch-mixed-1'])
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonCount(3, 'data.list')
            ->assertJsonPath('data.list.0.product_id', (int) $flexible->id)
            ->assertJsonPath('data.list.0.available', false)
            ->assertJsonPath('data.list.0.reason', 'missing_config')
            ->assertJsonPath('data.list.0.requires_config', true)
            ->assertJsonPath('data.list.0.missing_fields', ['bw'])
            ->assertJsonPath('data.list.0.purchase_options_url', "/api/v2/open/products/{$flexible->id}/purchase-options")
            ->assertJsonPath('data.list.0.reference_prices_url', "/api/v2/open/products/reference-prices?product_ids={$flexible->id}")
            ->assertJsonPath('data.list.1.product_id', (int) $normal->id)
            ->assertJsonPath('data.list.1.available', true)
            ->assertJsonPath('data.list.1.subtotal_amount', '20.00')
            ->assertJsonPath('data.list.1.discount_amount', '0.00')
            ->assertJsonPath('data.list.1.total_amount', '20.00')
            ->assertJsonPath('data.list.1.quote_token', fn ($token): bool => is_string($token) && $token !== '')
            ->assertJsonPath('data.list.2', ['product_id' => 99999999, 'available' => false])
            ->assertDontSee('secret-sub')
            ->assertDontSee('hidden')
            ->assertDontSee('cost_amount');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $this->assertDatabaseHas('api_key_usage_logs', [
            'api_key_id' => (int) $key->id,
            'user_id' => (int) $user->id,
            'request_id' => 'batch-mixed-1',
            'path' => 'api/v2/open/products/batch-quotes',
            'status_code' => 200,
            'quote_items' => 3,
            'quote_failed' => 2,
            'quote_reason' => 'mixed',
        ]);
        $row = ApiKeyUsageLog::query()->where('request_id', 'batch-mixed-1')->firstOrFail();
        $this->assertStringNotContainsString('secret-sub', (string) json_encode($row->getAttributes()));
        $this->assertStringNotContainsString('[bw]', (string) json_encode($row->getAttributes()));

        // 整批全不可用仍 200；审计 reason 为单一枚举而不是把 HTTP 变 500/404。
        $this->withToken($plain)
            ->withHeaders(['X-Request-Id' => 'batch-all-fail-1'])
            ->getJson("/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$flexible->id}")
            ->assertOk()
            ->assertJsonPath('data.list.0.available', false)
            ->assertJsonPath('data.list.0.reason', 'missing_config');
        $this->assertDatabaseHas('api_key_usage_logs', [
            'request_id' => 'batch-all-fail-1',
            'status_code' => 200,
            'quote_items' => 1,
            'quote_failed' => 1,
            'quote_reason' => 'missing_config',
        ]);

        $badUrls = [
            '/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids='.implode(',', range(1, 11)),
            "/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$normal->id}&config_by_product[0][bw]=10",
            "/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$normal->id}&config_by_product[{$normal->id}]=scalar",
            "/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$normal->id}&config_by_product[{$normal->id}][bw][]=10",
            "/api/v2/open/products/batch-quotes?billing_cycle=monthly&quantity=2&product_ids={$normal->id}",
            "/api/v2/open/products/batch-quotes?product_ids={$normal->id}",
            "/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$normal->id}&unexpected=1",
            '/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids=0',
        ];
        foreach ($badUrls as $badUrl) {
            $this->withToken($plain)->getJson($badUrl)->assertStatus(422);
        }

        Http::assertNothingSent();
    }

    public function test_single_quote_keeps_success_contract_and_returns_visible_structured_diagnosis(): void
    {
        Http::fake();
        $user = $this->createUser();
        [, $plain] = $this->createKey($user, ['products' => 'read']);
        $leaf = $this->visibleLeaf();

        $success = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '12.00'],
            'setup_fee' => '1.00',
        ]);
        $ok = $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$success->id}/quotes?billing_cycle=monthly")
            ->assertOk()
            ->assertJsonPath('data.product_id', (int) $success->id)
            ->assertJsonPath('data.billing_cycle', 'monthly')
            ->assertJsonPath('data.original_total_amount', '13.00')
            ->assertJsonPath('data.agent_amount', '13.00')
            ->assertJsonPath('data.total_amount', '13.00')
            ->assertJsonPath('data.agent_discount_rate', '100.00')
            ->assertJsonPath('data.quote_token', fn ($token): bool => is_string($token) && $token !== '');
        $this->assertSame(
            ['product_id', 'billing_cycle', 'original_total_amount', 'agent_amount', 'total_amount', 'agent_discount_rate', 'quote_token'],
            array_keys($ok->json('data'))
        );
        $this->assertArrayNotHasKey('reason', $ok->json('data'));

        $flexible = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [
                ['field' => 'bw', 'name' => '带宽', 'option_type' => 10, 'required' => 1, 'sub' => [
                    ['id' => 21, 'option_name' => '10Mbps', 'value' => '10', 'pricing' => ['monthly' => '10.00']],
                    ['id' => 22, 'option_name' => '20Mbps', 'value' => '20', 'pricing' => ['monthly' => '20.00']],
                ]],
                ['field' => 'secret', 'name' => '隐藏必选', 'option_type' => 2, 'required' => 1, 'hidden' => 1, 'sub' => [
                    ['id' => 31, 'option_name' => 'secret-sub', 'value' => 'secret-value'],
                ]],
                ['field' => 'os', 'name' => '系统', 'option_type' => 5, 'required' => 1, 'sub' => [
                    ['id' => 41, 'option_name' => 'Debian', 'value' => 'debian'],
                    ['id' => 42, 'option_name' => 'Hidden Image', 'value' => 'hidden-image', 'hidden' => 1],
                ]],
            ],
        ]);
        // 缺必选配置（含一个隐藏必选项）：只报可见 bw，不误判成 invalid_cycle，也不出现 secret。
        $missing = $this->withToken($plain)
            ->withHeaders(['X-Request-Id' => 'single-missing-1'])
            ->getJson("/api/v2/open/products/{$flexible->id}/quotes?billing_cycle=monthly")
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('data.reason', 'missing_config')
            ->assertJsonPath('data.requires_config', true)
            ->assertJsonPath('data.missing_fields', ['bw', 'os'])
            ->assertJsonPath('data.purchase_options_url', "/api/v2/open/products/{$flexible->id}/purchase-options")
            ->assertJsonPath('data.reference_prices_url', "/api/v2/open/products/reference-prices?product_ids={$flexible->id}");
        $this->assertStringNotContainsString('secret-sub', $missing->getContent());
        $this->assertStringNotContainsString('hidden-image', $missing->getContent());
        $this->assertStringNotContainsString('quote_token', $missing->getContent());
        $this->assertDatabaseHas('api_key_usage_logs', [
            'request_id' => 'single-missing-1',
            'path' => "api/v2/open/products/{$flexible->id}/quotes",
            'status_code' => 422,
            'business_code' => 42200,
            'quote_reason' => 'missing_config',
        ]);

        // 隐藏取值不进入可见 choices；非法可见取值只报可见 bw。
        $invalid = $this->withToken($plain)->withHeaders(['X-Request-Id' => 'single-invalid-1'])
            ->getJson("/api/v2/open/products/{$flexible->id}/quotes?billing_cycle=monthly&config[bw]=777&config[secret]=secret-value")
            ->assertStatus(422)
            ->assertJsonPath('data.reason', 'invalid_config')
            ->assertJsonPath('data.invalid_fields', ['bw'])
            ->assertDontSee('secret-sub')
            ->assertDontSee('secret-value');

        $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$flexible->id}/quotes?billing_cycle=weekly")
            ->assertStatus(422)
            ->assertJsonPath('data.reason', 'invalid_cycle')
            ->assertJsonMissingPath('data.missing_fields')
            ->assertJsonMissingPath('data.invalid_fields');

        // 可见镜像全部不可选 => image_unavailable；不把隐藏镜像值带出。
        $noImage = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [
                ['field' => 'os', 'name' => '系统镜像', 'option_type' => 5, 'required' => 1, 'sub' => [
                    ['id' => 51, 'option_name' => 'Only Hidden', 'value' => 'only-hidden', 'hidden' => 1],
                ]],
            ],
        ]);
        $image = $this->withToken($plain)
            ->getJson("/api/v2/open/products/{$noImage->id}/quotes?billing_cycle=monthly")
            ->assertStatus(422)
            ->assertJsonPath('data.reason', 'image_unavailable')
            ->assertDontSee('only-hidden');
        $this->assertStringNotContainsString('Only Hidden', $image->getContent());

        // 弹性/零基础价/试用/免费周期不能被诊断提前判成 invalid_cycle。
        $diagnosis = app(QuoteDiagnosis::class);
        $this->assertSame('unavailable', $diagnosis->explain($flexible, 'monthly', ['bw' => '10', 'os' => 'debian'])['reason']);

        $rangeProduct = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [
                ['field' => 'data_disk', 'name' => '数据盘', 'option_type' => 19, 'required' => 1,
                    'qty_minimum' => 10, 'qty_maximum' => 100, 'qty_step' => 10, 'unit' => 'G',
                    'sub' => [['qty_minimum' => 10, 'qty_maximum' => 100, 'qty_step' => 10, 'pricing' => ['monthly' => '1.00']]],
                ],
            ],
        ]);
        $this->assertSame(
            ['reason' => 'missing_config', 'requires_config' => true, 'missing_fields' => ['data_disk']] + QuoteDiagnosis::linksFor((int) $rangeProduct->id),
            $diagnosis->explain($rangeProduct, 'monthly', [])
        );
        $this->assertSame(
            ['reason' => 'invalid_config', 'invalid_fields' => ['data_disk']] + QuoteDiagnosis::linksFor((int) $rangeProduct->id),
            $diagnosis->explain($rangeProduct, 'monthly', ['data_disk' => '200'])
        );

        $dependencyProduct = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '10.00'],
            'config_options' => [
                ['field' => 'os', 'name' => '系统', 'option_type' => 5, 'required' => 1, 'sub' => [
                    ['id' => 61, 'option_name' => 'Debian', 'value' => 'debian'],
                    ['id' => 62, 'option_name' => 'Windows', 'value' => 'windows'],
                ]],
                ['field' => 'bw', 'name' => '带宽', 'option_type' => 10, 'required' => 1,
                    'depends_on' => ['field' => 'os', 'values' => ['debian']],
                    'sub' => [['id' => 63, 'option_name' => '10Mbps', 'value' => '10', 'pricing' => ['monthly' => '5.00']]],
                ],
            ],
        ]);
        $this->assertSame(
            ['reason' => 'invalid_config', 'invalid_fields' => ['bw']] + QuoteDiagnosis::linksFor((int) $dependencyProduct->id),
            $diagnosis->explain($dependencyProduct, 'monthly', ['os' => 'windows', 'bw' => '10'])
        );

        $trial = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['monthly' => '10.00'],
            'trial_enabled' => 1,
            'trial_days' => 7,
            'trial_price' => '1.00',
            'trial_max_per_user' => 1,
        ]);
        $this->assertSame('unavailable', $diagnosis->explain($trial, 'ontrial', [])['reason']);

        $free = $this->createProduct([
            'product_group_id' => $leaf->id,
            'pricing' => ['free' => '0.00'],
            'pay_type' => 'free',
        ]);
        $this->assertSame('unavailable', $diagnosis->explain($free, 'free', [])['reason']);
        $this->assertSame('invalid_cycle', $diagnosis->explain($success, 'free', [])['reason']);
        $this->assertSame('invalid_cycle', $diagnosis->explain($free, 'ontrial', [])['reason']);

        Http::assertNothingSent();
    }

    public function test_batch_quote_token_roundtrips_through_order_creation(): void
    {
        Http::fake();
        $user = $this->createUser();
        [, $plain] = $this->createKey($user, ['products' => 'read', 'orders' => 'write']);
        $product = $this->createProduct([
            'product_group_id' => $this->visibleLeaf()->id,
            'pricing' => ['monthly' => '18.00'],
            'stock' => -1,
        ]);

        $quote = $this->withToken($plain)
            ->getJson("/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$product->id}")
            ->assertOk()
            ->assertJsonPath('data.list.0.available', true)
            ->json('data.list.0');
        $token = (string) $quote['quote_token'];
        $this->assertNotSame('', $token);

        $invoiceId = $this->withToken($plain)->postJson('/api/v2/open/orders', [
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config' => [],
            'quote_token' => $token,
            'idempotency_key' => 'open-p1-roundtrip-'.bin2hex(random_bytes(5)),
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 0)
            ->json('data.id');

        $this->assertDatabaseHas('invoices', [
            'id' => (int) $invoiceId,
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'amount' => '18.00',
        ]);
        Http::assertNothingSent();
    }

    public function test_batch_quotes_have_dedicated_throttle_and_keep_pre_auth_audit(): void
    {
        $user = $this->createUser();
        [, $plain] = $this->createKey($user, ['products' => 'read']);
        $product = $this->createProduct([
            'product_group_id' => $this->visibleLeaf()->id,
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [
                ['field' => 'bw', 'name' => '带宽', 'option_type' => 10, 'required' => 1, 'sub' => [
                    ['id' => 21, 'option_name' => '10Mbps', 'value' => '10', 'pricing' => ['monthly' => '10.00']],
                ]],
            ],
        ]);
        $url = "/api/v2/open/products/batch-quotes?billing_cycle=monthly&product_ids={$product->id}";

        for ($i = 1; $i <= 10; $i++) {
            $this->withToken($plain)
                ->withHeaders(['X-Request-Id' => 'batch-throttle-'.$i])
                ->getJson($url)
                ->assertOk();
        }

        $limited = $this->withToken($plain)
            ->withHeaders(['X-Request-Id' => 'batch-throttle-11'])
            ->getJson($url)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 42900);
        $this->assertNotEmpty($limited->headers->get('X-Request-Id'));
        $this->assertDatabaseHas('api_key_usage_logs', [
            'request_id' => 'batch-throttle-11',
            'method' => 'GET',
            'path' => 'api/v2/open/products/batch-quotes',
            'status_code' => 429,
            'business_code' => 42900,
        ]);
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'email' => "open-product-read-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Open Product Read',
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

    /**
     * @param  array<string, string>  $scopes
     * @return array{0: ApiKey, 1: string}
     */
    private function createKey(User $user, array $scopes = ['products' => 'read']): array
    {
        return app(ApiKeyService::class)->createForUser($user, '商品读接口测试', $scopes);
    }

    private function rootGroup(): FirstProductGroup
    {
        $root = FirstProductGroup::query()->where('code', 'vps')->first();
        if ($root instanceof FirstProductGroup) {
            if ((int) $root->is_visible !== 1) {
                $root->forceFill(['is_visible' => 1])->save();
            }

            return $root;
        }

        return FirstProductGroup::query()->create([
            'code' => 'vps',
            'name' => '云服务器',
            'slug' => 'vps',
            'description' => '云服务器',
            'sort_order' => 1,
            'is_visible' => 1,
            'is_system' => 1,
            'product_type' => ProductType::CLOUD_SERVER,
        ]);
    }

    private function visibleLeaf(int $visible = 1): ThirdProductGroup
    {
        $root = $this->rootGroup();
        $suffix = bin2hex(random_bytes(4));
        $second = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $root->id,
            'name' => '可用区 '.$suffix,
            'slug' => 'open-p1-second-'.$suffix,
            'description' => 'Open API P1 分组',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);

        return ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $second->id,
            'name' => '分组 '.$suffix,
            'slug' => 'open-p1-third-'.$suffix,
            'description' => 'Open API P1 分组',
            'sort_order' => 1,
            'is_visible' => $visible,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(array $overrides = []): Product
    {
        return Product::query()->create(array_merge([
            'name' => 'Open API P1 商品 '.bin2hex(random_bytes(4)),
            'product_type' => ProductType::CLOUD_SERVER,
            'product_group_id' => $this->visibleLeaf()->id,
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'setup_fees' => [],
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'pay_type' => 'recurring',
            'auto_setup' => 0,
        ], $overrides));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pricedConfigOptions(): array
    {
        return [
            ['field' => 'os', 'name' => '系统镜像', 'option_type' => 5, 'required' => 1, 'sub' => [
                ['id' => 11, 'option_name' => 'Debian 12', 'value' => 'debian', 'pricing' => ['monthly' => '2.00']],
                ['id' => 12, 'option_name' => 'Hidden Image', 'value' => 'secret-image', 'hidden' => 1],
            ]],
            ['field' => 'bw', 'name' => '带宽', 'option_type' => 10, 'required' => 1, 'sub' => [
                ['id' => 21, 'option_name' => '10Mbps', 'value' => '10', 'pricing' => ['monthly' => '5.00']],
                ['id' => 22, 'option_name' => '20Mbps', 'value' => '20', 'pricing' => ['monthly' => '8.00']],
            ]],
            ['field' => 'data_disk', 'name' => '数据盘', 'option_type' => 19, 'required' => 0,
                'qty_minimum' => 0, 'qty_maximum' => 100, 'qty_step' => 10, 'unit' => 'G',
                'sub' => [['qty_minimum' => 0, 'qty_maximum' => 100, 'qty_step' => 10, 'pricing' => ['monthly' => '0.10']]],
            ],
            ['field' => 'hidden_item', 'name' => '隐藏项', 'option_type' => 2, 'required' => 1, 'hidden' => 1, 'sub' => [
                ['id' => 31, 'option_name' => 'secret-option', 'value' => 'x'],
            ]],
            ['field' => 'notice', 'name' => '提示', 'option_type' => 2, 'option_mode' => 'text', 'required' => 0, 'sub' => [
                ['id' => 41, 'option_name' => '购买须知文本'],
            ]],
        ];
    }
}
