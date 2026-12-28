<?php

declare(strict_types=1);
// Portions Copyright © 2026 Hitmux LLC.

namespace Tests\Feature;

use App\Services\System\ProductionReadinessService;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    public function test_liveness_endpoint_does_not_depend_on_downstream_services(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'alive');
    }

    public function test_readiness_endpoint_returns_healthy_component_projection(): void
    {
        $this->app->instance(ProductionReadinessService::class, $this->fakeReadiness(true));

        $this->getJson('/api/ready')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.checks.scheduler', true);
    }

    public function test_readiness_endpoint_returns_503_without_exposing_internal_errors(): void
    {
        $this->app->instance(ProductionReadinessService::class, $this->fakeReadiness(false));

        $this->getJson('/api/ready')
            ->assertStatus(503)
            ->assertJsonPath('code', 50300)
            ->assertJsonPath('data.status', 'not_ready')
            ->assertJsonMissingPath('data.error');
    }

    public function test_redis_queue_readiness_rejects_excessive_backlog_and_accepts_healthy_queues(): void
    {
        config([
            'queue.default' => 'redis',
            'queue.connections.redis.driver' => 'redis',
            'queue.connections.redis.connection' => 'default',
            'queue.connections.redis.queue' => 'default',
            'health.queue_max_pending_jobs' => 10,
        ]);

        $healthyRedis = \Mockery::mock();
        $healthyRedis->shouldReceive('ping')->once()->andReturn('PONG');
        $healthyRedis->shouldReceive('llen')->andReturn(1);
        Redis::shouldReceive('connection')->with('default')->once()->andReturn($healthyRedis);

        $healthy = app(ProductionReadinessService::class)->check();
        $this->assertTrue($healthy['checks']['queue']);

        $backloggedRedis = \Mockery::mock();
        $backloggedRedis->shouldReceive('ping')->once()->andReturn('PONG');
        $backloggedRedis->shouldReceive('llen')->andReturn(20);
        Redis::shouldReceive('connection')->with('default')->once()->andReturn($backloggedRedis);

        $unhealthy = app(ProductionReadinessService::class)->check();
        $this->assertFalse($unhealthy['checks']['queue']);
        $this->assertFalse($unhealthy['ready']);
    }

    private function fakeReadiness(bool $ready): ProductionReadinessService
    {
        return new class($ready) extends ProductionReadinessService
        {
            public function __construct(private readonly bool $ready) {}

            public function check(): array
            {
                return [
                    'ready' => $this->ready,
                    'checks' => [
                        'database' => $this->ready,
                        'cache' => $this->ready,
                        'storage' => $this->ready,
                        'scheduler' => $this->ready,
                    ],
                ];
            }
        };
    }
}
