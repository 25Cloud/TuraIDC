<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Models\ApiKeyUsageLog;

/**
 * 两条对客 API 链路的共用调用审计。
 *
 * 开放接口（/api/v2/open）与魔方财务对接（/api/v2/zjmf）协议不同，但「谁在什么时间
 * 从哪个 IP 调了哪个路径、结果如何」是同一种事实，因此共用一张表，用 channel 区分归属。
 */
class ApiKeyUsageLogService
{
    public function record(
        int $apiKeyId,
        int $userId,
        string $method,
        string $path,
        int $statusCode,
        string $ip,
        int $durationMs,
        string $channel = ApiKeyUsageLog::CHANNEL_OPEN_API,
        ?string $requestId = null,
        ?int $businessCode = null,
    ): void {
        $requestId = $requestId === null ? null : trim($requestId);
        $requestId = $requestId === null || $requestId === '' ? null : mb_substr($requestId, 0, 64);

        // 用 forceCreate 而不是 create：模型 $fillable 不在本次可观测性改动范围内，
        // 强制写入新增的可空列，同时保持旧调用方不需要感知新参数。
        ApiKeyUsageLog::query()->forceCreate([
            'api_key_id' => $apiKeyId,
            'user_id' => $userId,
            'channel' => $channel,
            'method' => $method,
            'path' => mb_substr($path, 0, 250),
            'status_code' => $statusCode,
            'ip' => $ip,
            'duration_ms' => max($durationMs, 0),
            'request_id' => $requestId,
            'business_code' => $businessCode,
            'created_at' => now(),
        ]);
    }
}
