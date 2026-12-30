<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\SupplierPluginBinding;
use App\Models\User;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

final class ZjmfLocalProxyNatTest extends ZjmfLocalProxyTestCase
{
    private const UPSTREAM = 'https://cloud.example.test/v1';

    private const RULES_URL = self::UPSTREAM.'/clouds/88/nat_acl';

    private const FORM = ['name' => 'app', 'int_port' => '8080', 'protocol' => '3'];

    private const DEFAULT_RULE = ['id' => 103, 'name' => '默认', 'int_port' => 22, 'ext_port' => 32022, 'protocol' => 1];

    private const FORWARDING = ['id' => 104, 'name' => 'app', 'int_port' => 8080, 'ext_port' => 31080, 'protocol' => 2];

    private const ENVELOPE = [
        'id' => '36', 'host_uid' => 'fixture-host', 'product_uid' => 'fixture-product',
        'config_version' => '1', '_trace_id' => 'fixture-trace', '_idempotency_key' => 'fixture-key',
        'uid' => '7', 'contactid' => '0', 'uname' => 'fixture', 'is_api' => '0',
    ];

    protected function activeLocalHost(): Service
    {
        $service = parent::activeLocalHost();
        $service->order->update(['config_snapshot' => ['nat_acl_limit' => 10] + $service->order->config_snapshot]);

        return $service;
    }

    public function test_non_nat_products_and_exhausted_quota_cannot_submit_rules(): void
    {
        $host = parent::activeLocalHost();
        $path = $this->endpoint($host);
        $auth = $this->login();
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $this->stubCloud([
            self::RULES_URL.'?list_type=all' => Http::response(['data' => [self::DEFAULT_RULE]]),
        ]);
        $this->post($path, self::FORM, $auth)->assertJsonPath('status', 400);
        Http::assertNothingSent();
        $host->order->update(['config_snapshot' => ['nat_acl_limit' => 1] + $host->order->config_snapshot]);
        $this->post($path, self::FORM, $auth)->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '当前主机不允许添加端口转发或已达配额');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::RULES_URL);
    }

    public function test_finance_native_list_is_available_without_enabling_control(): void
    {
        $host = $this->activeLocalHost();
        $auth = $this->login();
        config(['services.zjmf_upstream.local_control_enabled' => false]);
        $this->stubCloud([
            self::RULES_URL.'?list_type=all' => Http::response([
                'data' => [self::DEFAULT_RULE, self::FORWARDING + ['api_key' => 'fixture-secret']],
                'nat_host_ip' => '192.0.2.128',
            ]),
        ]);
        $path = $this->endpoint($host);

        $this->getJson($path.'?'.http_build_query(['action' => 'nat_acl'] + self::ENVELOPE), $auth)->assertOk()
            ->assertExactJson(['status' => 200, 'msg' => '请求成功', 'data' => [
                'count' => 2,
                'list' => [
                    ['id' => 104, 'name' => 'app', 'ip' => '192.0.2.128:31080', 'int_port' => '8080', 'protocol' => 2],
                    ['id' => 103, 'name' => '默认', 'ip' => '192.0.2.128:32022', 'int_port' => '22', 'protocol' => 1],
                ],
            ]]);
        $requests = Http::recorded()->count();
        $this->post($path, self::FORM + self::ENVELOPE, $auth)->assertOk()->assertJsonPath('status', 400);
        $this->deleteJson($path.'?nat_acl_id=104', [], $auth)->assertOk()->assertJsonPath('status', 400);
        config(['services.zjmf_upstream.local_management_enabled' => false]);
        $this->getJson($path, $auth)->assertOk()->assertJsonPath('status', 400);
        $this->assertCount($requests, Http::recorded());
    }

    public function test_inconsistent_nat_lists_cannot_be_exposed_or_used_for_writes(): void
    {
        $host = $this->activeLocalHost();
        $auth = $this->login();
        $path = $this->endpoint($host);
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $response = [];
        $this->stubCloud([
            self::RULES_URL.'?list_type=all' => function () use (&$response) {
                return Http::response($response);
            },
        ]);

        foreach ([
            ['host_id' => 89, 'data' => [self::FORWARDING]],
            ['data' => [['hostid' => 89] + self::FORWARDING]],
            ['data' => [['cloud_id' => 89] + self::FORWARDING]],
            ['data' => [['cloud_id' => '88', 'host_id' => '089'] + self::FORWARDING]],
            ['data' => [self::FORWARDING, ['id' => '104'] + self::DEFAULT_RULE]],
            ['success' => false, 'data' => [self::FORWARDING]],
        ] as $response) {
            $this->getJson($path, $auth)->assertJsonPath('status', 400)->assertJsonMissingPath('data.list');
            $this->delete($path.'?nat_acl_id=104', [], $auth)->assertJsonPath('status', 400);
            $this->post($path, self::FORM, $auth)->assertJsonPath('status', 400);
        }
        $this->assertDatabaseCount('zjmf_local_control_requests', 0);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && str_contains($request->url(), '/nat_acl'));

        $response = ['hostid' => '88', 'data' => [['cloud_id' => 88] + self::FORWARDING, self::DEFAULT_RULE]];
        $this->getJson($path, $auth)->assertJsonPath('status', 200)->assertJsonPath('data.count', 2);
    }

    public function test_nat_explicit_business_rejections_release_claim_and_same_key_retry_succeeds(): void
    {
        $host = $this->activeLocalHost();
        $auth = $this->login();
        $path = $this->endpoint($host);
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $rules = [self::DEFAULT_RULE];
        $posts = 0;
        $deletes = 0;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::UPSTREAM.'/login*' => Http::response('"session"'),
            self::RULES_URL.'?list_type=all' => function () use (&$rules) {
                return Http::response(['data' => $rules, 'nat_host_ip' => '192.0.2.128']);
            },
            self::RULES_URL => function (Request $request) use (&$rules, &$posts) {
                $posts++;
                if ($posts === 1) {
                    return Http::response(['status' => 'error', 'msg' => 'fixture-secret']);
                }
                $rules[] = ['id' => 104, 'ext_port' => 31080] + $request->data();

                return Http::response(['status' => 'success']);
            },
            self::UPSTREAM.'/nat_acl/104?hostid=88' => function () use (&$rules, &$deletes) {
                $deletes++;
                if ($deletes === 1) {
                    return Http::response(['status' => 'success', 'data' => ['ok' => false]]);
                }
                array_pop($rules);

                return Http::response(['status' => 'success']);
            },
        ]);
        $postForm = ['_idempotency_key' => 'explicit-post'] + self::FORM;
        $this->post($path, $postForm, $auth)->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控明确拒绝端口转发操作，未执行')->assertDontSee('fixture-secret');
        $this->assertDatabaseMissing('zjmf_local_control_requests', ['service_id' => $host->id, 'action' => 'nat_POST']);
        $this->post($path, $postForm, $auth)->assertJsonPath('status', 200);
        $this->assertSame(2, $posts);

        $deleteForm = ['_idempotency_key' => 'explicit-delete'];
        $this->delete($path.'?nat_acl_id=104', $deleteForm, $auth)->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '主控明确拒绝端口转发操作，未执行');
        $this->assertDatabaseMissing('zjmf_local_control_requests', ['service_id' => $host->id, 'action' => 'nat_DELETE']);
        $this->delete($path.'?nat_acl_id=104', $deleteForm, $auth)->assertJsonPath('status', 200);
        $this->assertSame(2, $deletes);
    }

    public function test_nat_unknown_result_blocks_new_keys_for_120_seconds_and_different_intent_is_unaffected(): void
    {
        $host = $this->activeLocalHost();
        $auth = $this->login();
        $path = $this->endpoint($host);
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $rules = [self::DEFAULT_RULE];
        $posts = 0;
        $deletes = 0;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::UPSTREAM.'/login*' => Http::response('"session"'),
            self::RULES_URL.'?list_type=all' => function () use (&$rules) {
                return Http::response(['data' => $rules, 'nat_host_ip' => '192.0.2.128']);
            },
            self::RULES_URL => function (Request $request) use (&$rules, &$posts) {
                $posts++;
                if ($posts === 1) {
                    throw new ConnectionException('fixture timeout');
                }
                $rules[] = ['id' => 104, 'ext_port' => 31080] + $request->data();

                return Http::response(['status' => 'success']);
            },
            self::UPSTREAM.'/nat_acl/104?hostid=88' => function () use (&$rules, &$deletes) {
                $deletes++;
                if ($deletes === 1) {
                    throw new ConnectionException('fixture timeout');
                }
                array_pop($rules);

                return Http::response(['status' => 'success']);
            },
        ]);
        $form = ['_idempotency_key' => 'nat-unknown'] + self::FORM;
        $this->post($path, $form, $auth)->assertJsonPath('status', 409);
        $this->travel(6)->seconds();
        $this->post($path, ['_idempotency_key' => 'nat-new-key'] + self::FORM, $auth)->assertJsonPath('status', 409);
        $this->assertSame(1, $posts);

        $otherIntent = ['name' => 'other-app', 'int_port' => '8081', 'protocol' => '1', '_idempotency_key' => 'nat-other'];
        $this->post($path, $otherIntent, $auth)->assertJsonPath('status', 200);
        $this->assertSame(2, $posts);

        $delete = ['_idempotency_key' => 'delete-unknown'];
        $this->delete($path.'?nat_acl_id=104', $delete, $auth)->assertJsonPath('status', 409);
        $this->travel(6)->seconds();
        $this->delete($path.'?nat_acl_id=104', ['_idempotency_key' => 'delete-new'], $auth)->assertJsonPath('status', 409);
        $this->assertSame(1, $deletes);
        $this->travel(115)->seconds();
        $this->delete($path.'?nat_acl_id=104', ['_idempotency_key' => 'delete-after-window'], $auth)->assertJsonPath('status', 200);
        $this->assertSame(2, $deletes);

        // 120 秒窗口结束后，同 intent 的 POST 换新键可按设计再次提交。
        $this->post($path, ['_idempotency_key' => 'nat-after-window'] + self::FORM, $auth)->assertJsonPath('status', 200);
        $this->assertSame(3, $posts);
    }

    public function test_original_template_gets_the_protected_rule_last_and_cannot_delete_it(): void
    {
        $host = $this->activeLocalHost();
        $path = $this->endpoint($host);
        $auth = $this->login();
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $protected = ['name' => 'SSH', 'can_delete' => false] + self::DEFAULT_RULE;
        $this->stubCloud([
            self::RULES_URL.'?list_type=all' => function () use (&$protected) {
                return Http::response(['data' => [$protected, self::FORWARDING]]);
            },
        ]);
        foreach ([['can_delete' => false], ['is_default' => 1]] as $flags) {
            $protected = ['name' => 'SSH'] + $flags + self::DEFAULT_RULE;
            $this->getJson($path, $auth)->assertJsonPath('data.list.0.id', 104)
                ->assertJsonPath('data.list.1.id', 103);
            $this->delete($path.'?nat_acl_id=103', [], $auth)->assertJsonPath('status', 400);
        }
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
    }

    public function test_finance_forms_write_only_bound_host_and_use_native_rule_ids(): void
    {
        $host = $this->activeLocalHost();
        $auth = $this->login();
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $path = $this->endpoint($host);
        $rules = [self::DEFAULT_RULE];
        $delete = self::UPSTREAM.'/nat_acl/104?hostid=88';
        $this->stubCloud([
            self::RULES_URL.'?list_type=all' => function () use (&$rules) {
                return Http::response(['data' => $rules, 'nat_host_ip' => '192.0.2.128']);
            },
            self::RULES_URL => function (Request $request) use (&$rules) {
                $rules[] = ['id' => 104, 'ext_port' => 31080] + $request->data();

                return Http::response('', 204);
            },
            $delete => function () use (&$rules) {
                array_pop($rules);

                return Http::response(['status' => 'success']);
            },
        ]);

        foreach ([['nat_acl_id' => 103], ['nat_acl_id' => 999]] as $query) {
            $this->delete($path.'?'.http_build_query($query + self::ENVELOPE), [], $auth)
                ->assertOk()->assertJsonPath('status', 400)->assertJsonPath('msg', '转发规则不存在或不可删除');
        }
        $this->post($path, ['ext_port' => '0', 'action' => 'nat_acl_create'] + self::FORM + self::ENVELOPE, $auth)
            ->assertOk()->assertJsonPath('status', 200);
        $this->post($path, self::FORM + self::ENVELOPE, $auth)->assertJsonPath('status', 200);
        $this->post($path, ['int_port' => 5555] + self::FORM + self::ENVELOPE, $auth)->assertJsonPath('status', 409);
        $this->getJson($path, $auth)->assertOk()->assertJsonPath('data.list.0.id', 104)
            ->assertJsonPath('data.list.0.protocol', 3);
        $this->delete($path.'?'.http_build_query(['nat_acl_id' => '104', 'action' => 'nat_acl_delete'] + self::ENVELOPE), [], $auth)
            ->assertOk()->assertJsonPath('status', 200);
        $this->delete($path.'?'.http_build_query(['nat_acl_id' => '104'] + self::ENVELOPE), [], $auth)
            ->assertJsonPath('status', 200);
        $this->getJson($path, $auth)->assertOk()->assertJsonPath('data.count', 1);

        $writes = Http::recorded(fn (Request $request) => str_contains($request->url(), '/nat_acl') && $request->method() !== 'GET')
            ->pluck(0)->all();
        $this->assertCount(2, $writes);
        $this->assertSame('POST', $writes[0]->method());
        $this->assertSame(self::RULES_URL, $writes[0]->url());
        $this->assertSame(self::FORM, $writes[0]->data());
        $this->assertSame('DELETE', $writes[1]->method());
        $this->assertSame($delete, $writes[1]->url());
        $this->assertSame([self::DEFAULT_RULE], $rules);
    }

    public function test_invalid_arguments_and_even_another_authorized_buyer_do_not_reach_the_controller(): void
    {
        $host = $this->activeLocalHost();
        $auth = $this->login();
        $path = $this->endpoint($host);
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $this->stubCloud([]);
        foreach ([
            ['name' => ['app']], ['name' => ' '], ['int_port' => 0], ['int_port' => 65536],
            ['ext_port' => -1], ['ext_port' => 65536], ['protocol' => 'tcp'], ['protocol' => true],
            ['protocol' => 4], ['host_id' => $host->id], ['func' => 'addNatAcl'],
        ] as $invalid) {
            $this->postJson($path, $invalid + self::FORM, $auth)->assertOk()->assertJsonPath('status', 400);
        }
        foreach ([['id' => 104], ['nat_acl_id' => '104x'], ['nat_acl_id' => [104]]] as $invalid) {
            $this->deleteJson($path, $invalid, $auth)->assertOk()->assertJsonPath('status', 400);
        }

        $other = User::factory()->create(['agent_group_id' => $this->buyer->agent_group_id]);
        $this->credentials = app(UpstreamApiCredentialService::class)->enable($other);
        config(['services.zjmf_upstream.local_products' => json_encode([
            $this->buyer->id => [$this->product->id], $other->id => [$this->product->id],
        ])]);
        $otherAuth = $this->login();
        $this->getJson($path, $otherAuth)->assertOk()->assertJsonPath('status', 400);
        $this->post($path, self::FORM, $otherAuth)->assertOk()->assertJsonPath('status', 400);
        $this->delete($path.'?nat_acl_id=104', [], $otherAuth)->assertOk()->assertJsonPath('status', 400);
        Http::assertNothingSent();
    }

    public function test_changed_controller_account_after_fetching_rules_blocks_the_write(): void
    {
        $host = $this->activeLocalHost();
        $auth = $this->login();
        config(['services.zjmf_upstream.local_control_enabled' => true]);
        $account = ServiceUpstreamBinding::query()->where('service_id', $host->id)->value('supplier_plugin_binding_id');
        $this->assertNotNull($account);
        $this->stubCloud([
            self::RULES_URL.'?list_type=all' => function () use ($account) {
                SupplierPluginBinding::query()->whereKey($account)->update(['account_name' => 'different-account']);

                return Http::response(['data' => [self::FORWARDING], 'nat_host_ip' => '192.0.2.128']);
            },
        ]);

        $this->delete($this->endpoint($host).'?nat_acl_id=104', [], $auth)
            ->assertOk()->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '实例或供应商账号绑定已变化，请刷新后重试');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
    }

    private function endpoint(Service $host): string
    {
        return self::CONSOLE.'/mf_cloud/'.$host->id.'/nat_acl';
    }

    private function stubCloud(array $stubs): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($stubs + [self::UPSTREAM.'/login*' => Http::response('"simulated-session"')]);
    }
}
