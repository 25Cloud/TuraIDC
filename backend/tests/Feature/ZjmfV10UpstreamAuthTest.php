<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ApiKeyUsageLog;
use App\Models\User;
use App\Services\User\AccountService;
use App\Services\ZjmfUpstream\UpstreamApiCredentialService;
use App\Services\ZjmfUpstream\ZjmfUpstreamService;
use App\Support\UpstreamJwt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ZjmfV10UpstreamAuthTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v2/zjmf/v10';

    private const AUTH = self::BASE.'/api/v1/auth';

    private const ACCOUNT = self::BASE.'/console/v1/account';

    private User $user;

    private array $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.zjmf_upstream.enabled' => true]);
        $this->user = User::factory()->create();
        $this->credentials = app(UpstreamApiCredentialService::class)->enable($this->user);
        unset($this->credentials['login_url']);
    }

    public function test_form_login_returns_nested_jwt_and_only_the_callers_cash_balance(): void
    {
        app(AccountService::class)->updateAccount($this->user, ['cash_balance' => '123.45', 'credit_limit' => '900.00']);
        $other = User::factory()->create();
        $jwt = $this->login();
        $this->assertDatabaseHas('api_key_usage_logs', [
            'channel' => ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM, 'path' => ltrim(self::AUTH, '/'),
            'user_id' => $this->user->id, 'status_code' => 200,
        ]);
        $this->getJson(self::ACCOUNT.'?id='.$other->id, ['Authorization' => 'Bearer '.$jwt])
            ->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertExactJson([
                'status' => 200, 'msg' => '请求成功',
                'data' => ['account' => ['credit' => '123.45', 'currency_prefix' => '¥']],
            ]);
    }

    public function test_v10_and_finance_tokens_cannot_cross_protocols(): void
    {
        $native = $this->login();
        $finance = $this->post('/api/v2/zjmf/zjmf_api_login', $this->credentials)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonMissingPath('data.jwt')->json('jwt');
        $this->assertNotSame($native, $finance);
        $this->getJson('/api/v2/zjmf/cart/credit', ['Authorization' => 'Bearer '.$finance])
            ->assertOk()->assertJsonPath('status', 200);
        foreach (['/api/v2/zjmf/cart/credit', '/api/v2/zjmf/cart/all'] as $path) {
            $this->getJson($path, ['Authorization' => 'Bearer '.$native])
                ->assertOk()->assertJsonPath('status', 405);
        }
        $this->postJson('/api/v2/zjmf/apply_credit', [], ['Authorization' => 'Bearer '.$native])
            ->assertOk()->assertJsonPath('status', 405);
        foreach ([self::ACCOUNT, self::BASE.'/api/v1/product', self::BASE.'/api/v1/group/product', self::BASE.'/api/v1/product/1'] as $path) {
            $this->getJson($path, ['Authorization' => 'Bearer '.$finance])
                ->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
        }
    }

    public function test_expired_or_invalid_bearer_rejects_then_a_fresh_login_succeeds(): void
    {
        $service = app(ZjmfUpstreamService::class);
        $expired = UpstreamJwt::encode([
            'uid' => $this->user->id, 'is_api' => 1, 'exp' => time() - 1,
            'credential' => $service->credentialTag($this->user, '127.0.0.1', 'v10'),
        ], $service->jwtKey('v10'));
        $this->getJson(self::ACCOUNT)->assertOk()->assertJsonPath('status', 405);
        foreach (['Bearer '.$expired, 'Bearer '.$this->login().'x', 'Basic Bearer '.$this->login()] as $bad) {
            $this->getJson(self::ACCOUNT, ['Authorization' => $bad])->assertOk()->assertJsonPath('status', 405);
            $this->getJson(self::BASE.'/api/v1/product', ['Authorization' => $bad])
                ->assertOk()->assertJsonPath('status', 405);
        }
        $this->getJson(self::ACCOUNT, ['Authorization' => 'Bearer '.$this->login()])
            ->assertOk()->assertJsonPath('status', 200);
    }

    public function test_selection_page_token_cannot_read_supplier_data_from_another_source(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.15']);
        $headers = ['Authorization' => 'Bearer '.$this->login()];
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25']);
        foreach ([self::ACCOUNT, self::BASE.'/api/v1/product/1'] as $url) {
            $this->getJson($url, $headers + ['X-Forwarded-For' => '192.0.2.15'])
                ->assertOk()->assertJsonPath('status', 405)->assertJsonMissingPath('data');
        }
        $this->getJson(self::ACCOUNT, ['Authorization' => 'Bearer '.$this->login()])
            ->assertOk()->assertJsonPath('status', 200);
    }

    public function test_bulk_reads_do_not_use_the_existing_finance_catalog_or_account_quota(): void
    {
        $this->getJson(self::BASE.'/api/v1/product')->assertOk()->assertHeader('X-RateLimit-Remaining', '59');
        $this->getJson(self::BASE.'/api/v1/group/product')->assertOk()->assertHeader('X-RateLimit-Remaining', '58');

        $account = $this->getJson(self::ACCOUNT, ['Authorization' => 'Bearer '.$this->login()])
            ->assertOk()->assertJsonPath('status', 200);
        $finance = $this->post('/api/v2/zjmf/zjmf_api_login', $this->credentials)->json('jwt');
        $this->getJson('/api/v2/zjmf/cart/credit', ['Authorization' => 'Bearer '.$finance])
            ->assertOk()->assertJsonPath('status', 200)
            ->assertHeader('X-RateLimit-Remaining', $account->headers->get('X-RateLimit-Remaining'));
    }

    public function test_long_api_username_and_reset_revoke_the_cached_v10_session(): void
    {
        $this->credentials['username'] = 'zjmf_123456789_'.bin2hex(random_bytes(4));
        $this->user->forceFill(['api_username' => $this->credentials['username']])->save();
        $old = $this->login();
        $this->credentials = app(UpstreamApiCredentialService::class)->resetPassword($this->user);
        $this->getJson(self::ACCOUNT, ['Authorization' => 'Bearer '.$old])->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store')->assertJsonPath('status', 405);
        $this->getJson(self::ACCOUNT, ['Authorization' => 'Bearer '.$this->login()])
            ->assertOk()->assertJsonPath('status', 200);
    }

    public function test_login_and_reused_jwt_apply_the_same_credential_policy(): void
    {
        $headers = ['Authorization' => 'Bearer '.$this->login()];
        foreach ([
            ['api_ip_allowlist' => ['192.0.2.20']],
            ['api_expires_at' => now()->subMinute()],
            ['api_open' => 0],
            ['status' => 0],
        ] as $change) {
            $this->user->forceFill($change)->save();
            $this->post(self::AUTH, $this->credentials)->assertOk()->assertJsonPath('status', 400)
                ->assertJsonMissingPath('data.jwt');
            $this->getJson(self::ACCOUNT, $headers)->assertOk()->assertJsonPath('status', 405);
            $this->user->forceFill(['api_ip_allowlist' => [], 'api_expires_at' => null, 'api_open' => 1, 'status' => 1])->save();
        }
        config(['services.zjmf_upstream.enabled' => false]);
        $this->post(self::AUTH, $this->credentials)->assertOk()->assertJsonPath('status', 400);
        $this->getJson(self::ACCOUNT, $headers)->assertOk()->assertJsonPath('status', 405);
        $this->getJson(self::BASE.'/api/v1/product')->assertOk()->assertJsonPath('status', 405);
    }

    public function test_invalid_credentials_and_missing_signing_key_do_not_issue_tokens(): void
    {
        foreach ([[], ['username' => []], ['password' => []], ['password' => 'incorrect']] as $invalid) {
            $this->post(self::AUTH, $invalid === [] ? [] : $invalid + $this->credentials)
                ->assertOk()->assertJsonPath('status', 400)->assertJsonMissingPath('data.jwt');
        }
        $jwt = $this->login();
        config(['app.key' => '']);
        $this->post(self::AUTH, $this->credentials)->assertOk()->assertJsonPath('status', 400);
        $this->getJson(self::ACCOUNT, ['Authorization' => 'Bearer '.$jwt])->assertOk()->assertJsonPath('status', 405);
        $this->assertNull(UpstreamJwt::decode($jwt, ''));
        $this->expectException(\InvalidArgumentException::class);
        UpstreamJwt::encode(['uid' => $this->user->id], '');
    }

    private function login(): string
    {
        return $this->post(self::AUTH, $this->credentials)
            ->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('status', 200)->assertJsonMissingPath('jwt')
            ->assertJsonStructure(['data' => ['jwt']])->json('data.jwt');
    }
}
