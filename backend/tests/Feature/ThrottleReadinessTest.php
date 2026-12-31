<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature;

use App\Http\Middleware\ThrottleReadiness;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class ThrottleReadinessTest extends TestCase
{
    private string $limiterDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->limiterDir = sys_get_temp_dir().'/turaidc-ready-test-'.bin2hex(random_bytes(8));
        mkdir($this->limiterDir, 0700, true);
        config(['health.readiness_limiter_path' => $this->limiterDir]);
    }

    protected function tearDown(): void
    {
        $this->cleanupDir($this->limiterDir);
        parent::tearDown();
    }

    public function test_readiness_middleware_enforces_per_minute_limit_and_sets_headers(): void
    {
        $middleware = new ThrottleReadiness;
        $next = static fn (): Response => response()->json(['ok' => true]);

        for ($i = 1; $i <= 30; $i++) {
            $request = Request::create('/api/ready', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.10']);
            $response = $middleware->handle($request, $next);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('30', $response->headers->get('X-RateLimit-Limit'));
            $this->assertSame((string) (30 - $i), $response->headers->get('X-RateLimit-Remaining'));
        }

        $this->expectException(ThrottleRequestsException::class);
        $middleware->handle(
            Request::create('/api/ready', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.10']),
            $next
        );
    }

    public function test_readiness_middleware_fails_closed_when_limiter_directory_is_symlink(): void
    {
        $link = $this->limiterDir.'-link';
        symlink($this->limiterDir, $link);
        config(['health.readiness_limiter_path' => $link]);

        try {
            $middleware = new ThrottleReadiness;
            $response = $middleware->handle(
                Request::create('/api/ready', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.20']),
                static fn (): Response => response()->json(['ok' => true])
            );

            $this->assertSame(503, $response->getStatusCode());
        } finally {
            @unlink($link);
        }
    }

    private function cleanupDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($dir.DIRECTORY_SEPARATOR.$entry);
        }
        @rmdir($dir);
    }
}
