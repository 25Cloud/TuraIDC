<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\ClientServiceConsole\ServiceVncService;
use App\Services\System\OperationLogService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ServiceVncSeparatePassCredentialTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_separate_vnc_pass_reaches_only_the_authenticated_response(): void
    {
        $runtime = new class
        {
            public function getVncUrl(Supplier $supplier, int $hostId, string $jwt): array
            {
                return ['status' => 200, 'data' => [
                    'url' => 'wss://vnc.example.test/websockify?token=upstream%2Btoken',
                    'pass' => 'vnc-session-pass',
                ]];
            }
        };
        $service = new Service;
        $service->forceFill(['id' => 321, 'user_id' => 1, 'provision_data' => []]);

        $vncService = $this->makeVncService($runtime, $service, ['password' => 'instance-login-pass']);
        $result = $vncService->getVncUrlForUser($this->user(), 321);

        $this->assertSame('vnc-session-pass', $result['vnc_credentials']['password']);
        $this->assertStringNotContainsString('vnc-session-pass', $result['url']);
        $this->assertStringNotContainsString('upstream%2Btoken', $result['url']);

        parse_str((string) parse_url($result['url'], PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('token', $query);
        $this->assertArrayNotHasKey('password', $vncService->previewVncToken($query['token']));

        $publicPayload = $vncService->resolvePublicVncTokenPayload($query['token']);
        $this->assertArrayNotHasKey('password', $publicPayload);
        $this->assertArrayNotHasKey('path', $publicPayload);
        $relayParams = $vncService->resolveVncToken($publicPayload['token']);
        $this->assertSame('websockify?token=upstream%2Btoken', $relayParams['path']);
        $this->assertSame('1', $relayParams['encrypt']);
        $this->assertArrayNotHasKey('password', $relayParams);
        $this->assertSame([], $service->provision_data);
    }

    public function test_separate_vnc_pass_preserves_special_characters(): void
    {
        $secret = 'p@ss#&=+%中文 /!-';
        $runtime = new class($secret)
        {
            public function __construct(private readonly string $secret) {}

            public function getVncUrl(Supplier $supplier, int $hostId, string $jwt): array
            {
                return ['status' => 200, 'data' => [
                    'url' => 'wss://vnc.example.test/websockify?token=upstream-token',
                    'pass' => $this->secret,
                ]];
            }
        };
        $service = new Service;
        $service->forceFill(['id' => 321, 'user_id' => 1, 'provision_data' => []]);

        $result = $this->makeVncService($runtime, $service, ['password' => 'instance-login-pass'])
            ->getVncUrlForUser($this->user(), 321);

        $this->assertSame($secret, $result['vnc_credentials']['password']);
        $this->assertStringNotContainsString($secret, $result['url']);
        $this->assertStringNotContainsString(rawurlencode($secret), $result['url']);
    }

    public function test_url_embedded_password_wins_over_separate_pass(): void
    {
        $runtime = new class
        {
            public function getVncUrl(Supplier $supplier, int $hostId, string $jwt): array
            {
                return ['status' => 200, 'data' => [
                    'url' => 'wss://vnc.example.test/websockify?password=url-secret',
                    'pass' => 'response-secret',
                ]];
            }
        };
        $service = new Service;
        $service->forceFill(['id' => 321, 'user_id' => 1, 'provision_data' => []]);

        $result = $this->makeVncService($runtime, $service, ['password' => 'instance-login-pass'])
            ->getVncUrlForUser($this->user(), 321);

        $this->assertSame('url-secret', $result['vnc_credentials']['password']);
        $this->assertStringNotContainsString('response-secret', $result['url']);
    }

    public function test_without_separate_pass_keeps_cached_instance_password(): void
    {
        $runtime = new class
        {
            public function getVncUrl(Supplier $supplier, int $hostId, string $jwt): array
            {
                return ['status' => 200, 'data' => [
                    'url' => 'wss://vnc.example.test/websockify?token=upstream-token',
                ]];
            }
        };
        $service = new Service;
        $service->forceFill(['id' => 321, 'user_id' => 1, 'provision_data' => []]);

        $result = $this->makeVncService($runtime, $service, ['password' => 'instance-login-pass'])
            ->getVncUrlForUser($this->user(), 321);

        $this->assertSame('instance-login-pass', $result['vnc_credentials']['password']);
    }

    private function makeVncService(object $runtime, Service $service, array $cachedConnection): ServiceVncService
    {
        $detailService = $this->getMockBuilder(ServiceDetailService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findUserService', 'resolveUpstreamContext'])
            ->getMock();
        $detailService->method('findUserService')->willReturn($service);
        $detailService->method('resolveUpstreamContext')
            ->willReturn([$runtime, new Supplier, 99, 'test-session']);

        $transformService = $this->createMock(ServiceTransformService::class);
        $transformService->method('canExecuteConsoleActions')->willReturn(true);
        $transformService->method('supportsConsoleAction')->willReturn(true);
        $transformService->method('readCachedConnection')->willReturn($cachedConnection);
        $transformService->method('transformDetail')->willReturn([]);

        return new ServiceVncService(
            $this->createMock(OperationLogService::class),
            $detailService,
            $transformService,
        );
    }

    private function user(): User
    {
        $user = new User;
        $user->forceFill(['id' => 1]);

        return $user;
    }
}
