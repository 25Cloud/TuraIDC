<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AgentGroup;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\LocalProxySnapshot;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use Illuminate\Support\Facades\Http;

/** `/local` 第一阶段只读目录/配置/报价快照契约（不包含下单或控制）。 */
final class ZjmfLocalProxyReadOnlyCatalogTest extends ZjmfLocalProxyTestCase
{
    public function test_relogin_and_repeat_sync_preserve_identity_and_never_place_an_order_or_leak_private_data(): void
    {
        app(AccountService::class)->setCashBalance($this->buyer, '123.45');
        $counts = [Invoice::count(), Order::count(), Payment::count()];
        $this->getJson(self::CONSOLE.'/cart', $this->login())->assertOk()->assertJsonPath('status', 200);
        $this->getJson(self::BASE.'/cart/credit', $this->login())->assertOk()->assertJsonPath('data.credit', '123.45')
            ->assertJsonPath('data.currency.prefix', '¥')->assertJsonPath('data.currency.code', 'CNY');
        // 3.8.1 添加供应商及手动检测时拼接双斜杠，进入导入页后使用单斜杠。
        $list = $this->getJson(self::BASE.'//cart/all', $this->login())->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('data.count', 1)->assertJsonPath('data.currency', 'CNY')
            ->assertJsonPath('data.products.0.name', '测试机房')
            ->assertJsonPath('data.products.0.products.0.hidden', 1)
            ->assertJsonPath('data.products.0.products.0.pay_type', '{"pay_type":"recurring"}')
            ->assertJsonMissingPath('data.products.0.products.0.other_params')->json('data.products.0.products.0');
        $data = $this->getJson($this->path, $this->login())->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('status', 200)->assertJsonPath('data.product.id', $this->product->id)
            ->assertJsonPath('data.product.pay_type', 'recurring_prepayment')->assertJsonPath('data.product.qty', 2)
            ->assertJsonPath('data.product.hidden', 1)
            ->assertJsonPath('data.product.description', '<p>公开描述</p>')
            ->assertJsonPath('data.allowed_proxy_modes', ['local_proxy'])->assertJsonPath('data.proxy_mode', 'local_proxy')
            ->assertJsonPath('data.local_proxy_module', 'mf_cloud')->assertJsonPath('data.source_type', 'finance')
            ->assertJsonPath('data.direct_upstream_product_id', $this->product->id)
            ->assertJsonPath('data.product_pricings.0', ['code' => 'CNY', 'monthly' => '28.00', 'quarterly' => '75.60'])
            ->assertJsonPath('data.other_params.duration.0.price', '28.00')
            ->assertJsonPath('data.other_params.duration.0.ratio', '10.00')
            ->assertJsonPath('data.other_params.duration.1.ratio', '27.00')
            ->assertJsonPath('data.other_params.price.1.price', '75.60')->assertJsonCount(2, 'data.other_params.image')
            ->assertJsonPath('data.other_params.recommend_config.0.bw', 10)->json('data');
        foreach (['product_uid', 'config_version', 'config_hash', 'allowed_proxy_modes', 'module', 'is_local_proxy'] as $field) {
            $this->assertSame($list[$field], $data[$field]);
        }
        $this->assertGreaterThan(0, $data['config_version']);
        $this->assertSame(LocalProxySnapshot::digest($data['other_params']), $data['config_hash']);
        $this->assertSame($data, $this->getJson($this->path, $this->login())->json('data'));
        $this->assertDoesNotMatchRegularExpression('/不可售|内部备注|内部镜像|onclick|jwt|password/', json_encode([$list, $data], JSON_UNESCAPED_UNICODE));
        $this->assertSame($counts, [Invoice::count(), Order::count(), Payment::count()]);
        $this->assertSame(2, $this->product->fresh()->stock);
        $this->assertSame('123.45', (string) $this->buyer->fresh()->balance);
        Http::assertNothingSent();
    }

    public function test_reprice_and_stock_changes_are_reflected_without_replacing_the_product(): void
    {
        $auth = $this->login();
        $old = $this->getJson($this->path, $auth)->assertJsonPath('status', 200)->json('data');
        $this->product->update(['pricing' => ['monthly' => '40.00'], 'stock' => 0]);
        $new = $this->getJson($this->path, $auth)->assertJsonPath('data.product.qty', 0)
            ->assertJsonPath('data.product_pricings.0.monthly', '36.00')->assertJsonCount(1, 'data.other_params.duration')
            ->assertJsonPath('data.other_params.duration.0.ratio', '1.00')->json('data');
        $this->assertSame($old['product_uid'], $new['product_uid']);
        $this->assertNotSame($old['config_hash'], $new['config_hash']);
        $this->getJson(self::LIST, $auth)->assertJsonPath('data.products.0.products.0.config_hash', $new['config_hash']);
    }

    public function test_each_area_maps_its_own_line_package_and_prices_with_one_shared_cycle_ratio(): void
    {
        $options = $this->product->config_options;
        $options[] = ['field' => 'area', 'option_type' => 12, 'sub' => [
            ['id' => 91, 'option_name' => 'CN^上海^一区', 'value' => 'sh1',
                'pricing' => ['monthly' => '10.00', 'quarterly' => '27.00']],
            ['id' => 92, 'option_name' => 'CN^上海^二区', 'value' => 'sh2'],
            ['id' => 93, 'option_name' => 'CN^北京^三区', 'value' => 'bj3',
                'pricing' => ['monthly' => '5.00', 'quarterly' => '13.50']],
        ]];
        $this->product->update(['config_options' => $options]);
        $auth = $this->login();
        $data = $this->getJson($this->path, $auth)->assertJsonPath('status', 200)
            ->assertJsonPath('data.product_pricings.0.monthly', '28.00')
            ->assertJsonPath('data.product_pricings.0.quarterly', '75.60')
            ->assertJsonPath('data.other_params.duration.1.price', '75.60')
            ->assertJsonPath('data.other_params.duration.1.ratio', '27.00')->json('data');
        $snapshot = $data['other_params'];
        $this->assertSame([91, 92, 93], array_column($snapshot['data_center'], 'id'));
        $this->assertSame([91, 92, 93], array_column($snapshot['line'], 'data_center_id'));
        $this->assertSame([91, 92, 93], array_column($snapshot['recommend_config'], 'line_id'));
        $this->assertSame(['一区 · 测试云主机', '二区 · 测试云主机', '测试云主机'], array_column($snapshot['recommend_config'], 'name'));
        $this->assertSame([0, 0, 0, 91, 92, 93], array_column($snapshot['option'], 'rel_id'));
        $this->assertCount(6, array_unique(array_column($snapshot['option'], 'id')));
        $this->assertCount(8, array_unique(array_column($snapshot['price'], 'id')));
        $prices = [];
        foreach ($snapshot['price'] as $price) {
            $prices[$price['rel_type']][$price['rel_id']][$price['duration_id']] = $price['price'];
        }
        $this->assertSame([0 => [1 => '0.00', 3 => '0.00']], $prices[0]);
        $this->assertSame([
            91 => [1 => '36.00', 3 => '97.20'],
            92 => [1 => '28.00', 3 => '75.60'],
            93 => [1 => '32.00', 3 => '86.40'],
        ], $prices[1]);
        $this->assertSame($data, $this->getJson($this->path, $auth)->json('data'));
        $this->getJson(self::LIST, $auth)->assertJsonPath('data.products.0.products.0.config_hash', $data['config_hash']);
        $this->getJson(self::BASE.'/cart/get_product_config?pid='.$this->product->id, $auth)
            ->assertJsonPath('data.product_pricings.0.monthly', 28);

        $options[5]['sub'][0]['pricing']['quarterly'] = '28.00';
        $this->product->update(['config_options' => $options]);
        $this->assertHidden($auth);
        $options[5]['sub'][0]['pricing']['quarterly'] = '27.00';
        $options[5]['sub'][2]['option_name'] = 'CN^上海^一区';
        $this->product->update(['config_options' => $options]);
        $this->assertHidden($auth);
        $options[5]['sub'][2]['option_name'] = 'JP^东京^三区';
        $this->product->update(['config_options' => $options]);
        $this->assertHidden($auth);
        Http::assertNothingSent();
    }

    public function test_snapshot_tracks_same_second_configuration_changes_and_account_discount(): void
    {
        $this->travelTo($this->product->updated_at);
        $auth = $this->login();
        $read = fn () => $this->getJson($this->path, $auth)->assertJsonPath('status', 200)->json('data');
        $first = $read();
        $options = $this->product->config_options;
        $options[4]['sub'][0]['option_name'] = '20Mbps';
        $options[4]['sub'][0]['value'] = '20';
        $this->product->update(['config_options' => $options]);
        $changed = $read();
        $this->assertSame(20, $changed['other_params']['recommend_config'][0]['bw']);
        $this->assertSame($first['product_pricings'], $changed['product_pricings']);
        $this->assertNotSame($first['config_hash'], $changed['config_hash']);

        AgentGroup::findOrFail($this->buyer->agent_group_id)->update(['default_discount_rate' => '90.00']);
        $this->app->forgetScopedInstances();
        $repriced = $read();
        $this->assertSame('31.50', $repriced['product_pricings'][0]['monthly']);
        $this->assertNotSame($changed['config_hash'], $repriced['config_hash']);
        $this->assertNotSame($first['config_version'], $changed['config_version']);
        $this->assertNotSame($changed['config_version'], $repriced['config_version']);
        foreach ([$changed, $repriced] as $data) {
            $this->assertSame($first['product_uid'], $data['product_uid']);
            $this->assertSame(LocalProxySnapshot::digest($data['other_params']), $data['config_hash']);
        }
        $this->assertSame($repriced, $read());
    }

    public function test_authorization_is_per_account_and_rechecked_on_every_read(): void
    {
        $auth = $this->login();
        $other = User::factory()->create();
        $credentials = app(UpstreamApiCredentialService::class)->enable($other);
        $this->post(self::LOGIN, $credentials)->assertJsonPath('status', 400)->assertJsonMissingPath('jwt');
        config(['services.zjmf_upstream.local_products' => json_encode([$this->buyer->id => [$this->product->id + 1]])]);
        $this->getJson($this->path, $auth)->assertExactJson(['status' => 400, 'msg' => '商品不可用']);
        $this->getJson(self::LIST, $auth)->assertJsonPath('data.count', 0);
        foreach (['', '*', '[[],[1]]', 'invalid', json_encode([$this->buyer->id => [$this->product->id, '2']])] as $value) {
            config(['services.zjmf_upstream.local_products' => $value]);
            $this->post(self::LOGIN, $this->credentials)->assertJsonPath('status', 400)->assertJsonMissingPath('jwt');
            $this->getJson($this->path, $auth)->assertJsonPath('status', 405);
        }
    }

    public function test_editor_costs_use_the_same_approved_discounted_product_as_import(): void
    {
        $path = self::BASE.'/cart/get_product_config';
        $id = $this->product->id;
        $auth = $this->login();
        $this->getJson($path.'?pid='.$id)->assertJsonPath('status', 405);
        $this->getJson($path.'?pid='.$id.'&price_basis=standard', $auth)->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store')->assertJsonPath('data.products.id', $id)
            ->assertJsonPath('data.product_pricings.0.monthly', 28)->assertJsonPath('data.product_pricings.0.quarterly', 75.6)
            ->assertJsonPath('data.product_pricings.0.annually', -1)->assertJsonPath('data.product_pricings.0.msetupfee', 0)
            ->assertJsonPath('data.flag', 0)->assertJsonMissingPath('data.other_params');
        foreach (['', '?pid[]='.$id, '?pid='.$id.'x', '?pid='.($id + 1)] as $query) {
            $this->getJson($path.$query, $auth)->assertExactJson(['status' => 400, 'msg' => '商品不可用']);
        }
        $this->product->update(['status' => 0]);
        $this->getJson($path.'?pid='.$id, $auth)->assertJsonPath('status', 400);
    }

    public function test_credential_expiry_and_password_rotation_invalidate_cached_tokens(): void
    {
        $auth = $this->login();
        $this->buyer->forceFill(['api_expires_at' => now()->subMinute()])->save();
        $this->getJson(self::LIST, $auth)->assertJsonPath('status', 405);
        $this->post(self::LOGIN, $this->credentials)->assertJsonPath('status', 400);
        $this->buyer->forceFill(['api_expires_at' => null])->save();
        app(UpstreamApiCredentialService::class)->resetPassword($this->buyer);
        $this->getJson(self::LIST, $auth)->assertJsonPath('status', 405);
    }

    public function test_each_request_checks_the_server_address_and_the_global_switch(): void
    {
        $auth = $this->login();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.40']);
        $this->getJson($this->path, $auth)->assertJsonPath('status', 405);
        $this->buyer->forceFill(['api_ip_allowlist' => ['192.0.2.41']])->save();
        $this->post(self::LOGIN, $this->credentials)->assertJsonPath('status', 400);
        config(['services.zjmf_upstream.enabled' => false]);
        $this->getJson($this->path, $auth)->assertJsonPath('status', 405);
        $this->post(self::LOGIN, $this->credentials)->assertJsonPath('status', 400);
    }

    public function test_visibility_and_incomplete_config_are_checked_in_both_paths(): void
    {
        $auth = $this->login();
        $leaf = $this->product->productGroup;
        $parent = $leaf->secondProductGroup;
        foreach ([$leaf, $parent, $parent->firstProductGroup] as $group) {
            $group->update(['is_visible' => 0]);
            $this->assertHidden($auth);
            $group->update(['is_visible' => 1]);
        }
        $variable = $this->product->config_options;
        $variable[1]['sub'][] = ['id' => 42, 'option_name' => '4核', 'value' => '4'];
        foreach ([['status' => 0], ['auto_setup' => 0], ['setup_fee' => 1], ['setup_fees' => ['monthly' => '1.00']], ['config_options' => $variable],
            ['config_options' => []], ['pricing' => ['monthly' => 0]]] as $change) {
            $before = $this->product->only(array_keys($change));
            $this->product->update($change);
            $this->assertHidden($auth);
            $this->product->update($before);
        }
        $this->getJson($this->path, $auth)->assertJsonPath('status', 200);
    }

    public function test_local_pricing_with_a_controller_binding_never_calls_the_remote_controller(): void
    {
        $id = $this->bindController();
        $auth = $this->login();
        $this->getJson(self::LIST, $auth)->assertJsonPath('data.count', 1);
        $this->getJson($this->path, $auth)->assertJsonPath('data.product_pricings.0.monthly', '28.00');
        $binding = $this->product->upstreamBindings()->findOrFail($id);
        $binding->update(['status' => 0]);
        $this->assertHidden($auth);
        $binding->update(['status' => 1, 'provider_key' => 'other_provider']);
        $this->assertHidden($auth);
        $binding->update(['status' => 1, 'upstream_product_id' => '123']);
        $this->assertHidden($auth);
        Http::assertNothingSent();
    }

    public function test_duration_ratios_preserve_non_integer_cycle_discounts_on_package_prices(): void
    {
        $options = $this->product->config_options;
        $options[4]['sub'][0]['pricing']['annually'] = '45.00';
        $this->product->update([
            'pricing' => ['monthly' => '30.00', 'quarterly' => '81.00', 'annually' => '300.00'],
            'config_options' => $options,
        ]);

        // 各档先加带宽费，再打八折；折后金额按分约分，不按周期月数取整。
        $prices = ['28.00', '75.60', '276.00'];
        $params = $this->getJson($this->path, $this->login())->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.product_pricings.0', [
                'code' => 'CNY', 'monthly' => '28.00', 'quarterly' => '75.60', 'annually' => '276.00',
            ])->json('data.other_params');

        $this->assertSame([1, 3, 12], array_column($params['duration'], 'num'));
        $this->assertSame(['70.00', '189.00', '690.00'], array_column($params['duration'], 'ratio'));
        $this->assertSame($prices, array_column($params['duration'], 'price'));
        $this->assertSame([1, 3, 12], array_column($params['price'], 'duration_id'));
        $this->assertSame($prices, array_column($params['price'], 'price'));
    }

    public function test_duration_ratios_scale_to_the_limit_and_hide_overflow_without_monthly_pricing(): void
    {
        $options = $this->product->config_options;
        $options[4]['sub'][0]['pricing']['annually'] = '25.00';
        $this->product->update([
            'pricing' => ['quarterly' => '81.01', 'annually' => '12474.99'],
            'config_options' => $options,
        ]);
        $auth = $this->login();
        $this->getJson(self::LIST, $auth)->assertOk()->assertJsonPath('data.count', 1);

        // 折后 7561 分和 999999 分互质，比例同除以 100 后恰好达到上限。
        $params = $this->getJson($this->path, $auth)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.product.cycle', 'quarterly')
            ->assertJsonPath('data.product_pricings.0', ['code' => 'CNY', 'quarterly' => '75.61', 'annually' => '9999.99'])
            ->json('data.other_params');
        $this->assertSame([3, 12], array_column($params['duration'], 'num'));
        $this->assertSame([1, 0], array_column($params['duration'], 'is_default'));
        $this->assertSame(['75.61', '9999.99'], array_column($params['duration'], 'ratio'));
        $this->assertSame(['75.61', '9999.99'], array_column($params['duration'], 'price'));
        $this->assertSame(['75.61', '9999.99'], array_column($params['price'], 'price'));

        // 年付折后增加一分，两档仍互质，商品应从列表和详情一起被丢弃。
        $this->product->update(['pricing' => ['quarterly' => '81.01', 'annually' => '12475.00']]);
        $this->assertHidden($auth);
    }
}
