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
    ): ApiKeyUsageLog {
        $requestId = $requestId === null ? null : trim($requestId);
        $requestId = $requestId === null || $requestId === '' ? null : mb_substr($requestId, 0, 64);

        // 继续用 forceCreate 写入审计元数据，保持旧调用方无需感知新增的可空列；
        // 返回日志模型供认证链路在同一行上补充告警事件（alert_event）。
        return ApiKeyUsageLog::query()->forceCreate([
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

    /**
     * 在同一行审计记录上补充报价结果统计（不保存请求/响应原文、配置值或上游消息）。
     *
     * 独立方法而非扩展 record() 参数，保持既有调用方及测试替身签名兼容。
     *
     * @param  array{quote_items?: int|null, quote_failed?: int|null, quote_reason?: string|null}  $outcome
     */
    public function attachQuoteOutcome(ApiKeyUsageLog $entry, array $outcome): void
    {
        if ($outcome === []) {
            return;
        }

        $values = $outcome;
        // 部分 MySQL 5.7 环境首个时间戳列隐式带 ON UPDATE，显式保留原请求时间。
        $createdAt = $entry->getRawOriginal('created_at');
        if ($createdAt !== null) {
            $values['created_at'] = $createdAt;
        }

        ApiKeyUsageLog::query()->whereKey($entry->getKey())->update($values);

        foreach ($outcome as $column => $value) {
            $entry->setAttribute($column, $value);
        }
    }
}
