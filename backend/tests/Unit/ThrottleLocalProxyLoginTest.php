<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Middleware\ThrottleLocalProxyLogin;
use App\Services\ZjmfUpstream\ZjmfUpstreamService;
use App\Support\UpstreamJwt;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class ThrottleLocalProxyLoginTest extends TestCase
{
    private const IP = '192.0.2.10';

    private Repository $cache;

    private RateLimiter $limiter;

    private ThrottleLocalProxyLogin $middleware;

    private int $calls = 0;

    private bool $accept = true;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::now());
        $this->cache = new Repository(new ArrayStore);
        $this->limiter = new RateLimiter($this->cache);
        $this->middleware = $this->makeMiddleware($this->limiter);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_verified_requests_can_repeat_bursts_but_have_fixed_window_caps(): void
    {
        $first = $this->login();
        $this->assertSame('20', $first->headers->get('X-RateLimit-Limit'));
        foreach ([24, 24, 12] as $size) {
            for ($i = 0; $i < $size; $i++) {
                $this->assertSame(200, $this->login()->getData(true)['status']);
            }
            $this->assertThrottled(fn () => $this->login());
            $this->advance(6);
        }

        $this->assertThrottled(fn () => $this->login());
        $this->advance(43);
        $this->assertSame(200, $this->login()->getData(true)['status']);
    }

    public function test_verified_marker_contains_no_password_material(): void
    {
        $this->login();
        $storage = json_encode($this->cache->getStore()->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('fixture', $storage);
        $this->assertStringNotContainsString(hash('sha256', 'fixture'), $storage);
        $this->assertStringContainsString('zjmf:local:login:verified:', $storage);
    }

    public function test_failed_password_evicts_warm_marker_and_keeps_the_original_shared_budget(): void
    {
        $this->login();
        $this->accept = false;
        $failed = $this->login();
        $this->assertSame(400, $failed->getData(true)['status']);
        $this->assertSame('20', $failed->headers->get('X-RateLimit-Limit'));
        $this->assertSame('18', $failed->headers->get('X-RateLimit-Remaining'));

        $this->accept = true;
        $this->assertSame('17', $this->login()->headers->get('X-RateLimit-Remaining'));
    }

    public function test_wrong_password_and_malformed_requests_keep_the_original_shared_budget(): void
    {
        $this->login();
        for ($i = 0; $i < 18; $i++) {
            $this->assertSame(400, $this->login(['password' => 'invalid-'.$i])->getData(true)['status']);
        }
        $this->assertSame(400, $this->login(['password' => []])->getData(true)['status']);
        $this->assertThrottled(fn () => $this->login(['password' => 'invalid']));
        $this->assertThrottled(fn () => $this->login(['username' => 'alias']));
        $legacyRequest = (new Request(server: ['REMOTE_ADDR' => self::IP]))
            ->setRouteResolver(fn () => new Route('POST', '/v10/api/v1/auth', []));
        $this->assertThrottled(fn () => (new ThrottleRequests($this->limiter))->handle($legacyRequest, fn () => new JsonResponse, 20, 1));
        $this->advance(61);
        $this->assertSame(200, $this->login()->getData(true)['status']);
    }

    public function test_successful_repeats_do_not_extend_the_marker_lifetime(): void
    {
        $this->login();
        $this->advance(119);
        $this->assertNull($this->login()->headers->get('X-RateLimit-Limit'));
        $this->advance(2);
        $this->assertSame('20', $this->login()->headers->get('X-RateLimit-Limit'));
    }

    public function test_distinct_warm_accounts_from_one_ip_share_the_verified_ip_cap(): void
    {
        $users = ['account' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4];
        foreach (array_keys($users) as $username) {
            $this->login(['username' => $username]);
        }
        foreach (array_keys($users) as $username) {
            for ($i = 0; $i < 24; $i++) {
                $this->assertSame(200, $this->login(['username' => $username])->getData(true)['status']);
            }
        }
        $this->advance(6);
        $this->assertThrottled(fn () => $this->login(['username' => 'account']));
        $this->assertSame('20', $this->login(ip: '192.0.2.11')->headers->get('X-RateLimit-Limit'));
        $this->assertSame(200, $this->login(ip: '192.0.2.11')->getData(true)['status']);
    }

    public function test_a_concurrent_increment_past_the_cap_is_rejected_before_login(): void
    {
        $this->login();
        $contended = $this->createMock(RateLimiter::class);
        $contended->method('tooManyAttempts')->willReturn(false);
        $contended->expects($this->once())->method('hit')->with('zjmf:local:login:burst:1:'.self::IP, 5)->willReturn(25);
        $this->middleware = $this->makeMiddleware($contended);

        $this->assertThrottled(fn () => $this->login());
    }

    private function makeMiddleware(RateLimiter $limiter): ThrottleLocalProxyLogin
    {
        $upstream = $this->createStub(ZjmfUpstreamService::class);
        $upstream->method('jwtKey')->willReturn('unit-test-only-key');
        $upstream->method('enabled')->willReturn(true);

        return new ThrottleLocalProxyLogin(new ThrottleRequests($limiter), $limiter, $this->cache, $upstream);
    }

    private function login(array $overrides = [], string $ip = self::IP): JsonResponse
    {
        $request = Request::create('/local/zjmf_api_login', 'POST', $overrides + [
            'username' => 'account',
            'password' => 'fixture',
        ], server: ['REMOTE_ADDR' => $ip]);
        $request->setRouteResolver(fn () => new Route('POST', '/local/zjmf_api_login', []));

        return $this->middleware->handle($request, function (Request $request): JsonResponse {
            $this->calls++;
            if ($this->accept === false || $request->input('password') !== 'fixture') {
                return new JsonResponse(['status' => 400]);
            }

            $id = match ($request->input('username')) {
                'second' => 2,
                'third' => 3,
                'fourth' => 4,
                default => 1,
            };

            return new JsonResponse([
                'status' => 200,
                'jwt' => UpstreamJwt::encode(['uid' => $id, 'exp' => time() + 7200], 'unit-test-only-key'),
            ]);
        });
    }

    private function assertThrottled(callable $request): void
    {
        $before = $this->calls;
        try {
            $request();
            $this->fail('预期请求被限流');
        } catch (ThrottleRequestsException $exception) {
            $this->assertSame(429, $exception->getStatusCode());
            $this->assertSame($before, $this->calls);
        }
    }

    private function advance(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }
}
