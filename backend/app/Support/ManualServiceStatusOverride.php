<?php

declare(strict_types=1);

namespace App\Support;

use App\Constants\ServiceStatus;
use App\Models\Service;

/**
 * 管理端手工订正实例状态的持久化覆盖标记。
 *
 * 标记只落在 services.provision_data 中，不进入上游绑定快照；同步入口在合并
 * serviceProvisionProjection 后必须以数据库里的原始 provision_data 为准回填该标记，
 * 避免旧投影把已清除或已更新的标记回灌。上游状态同步、到期时间、连接/OS/IP 等
 * 其它快照字段仍照常更新，仅 status 与 suspended_reason 由本标记覆盖。
 */
final class ManualServiceStatusOverride
{
    public const KEY = 'manual_status_override';

    public const MANUAL_SUSPENDED_REASON = '管理员手动暂停';

    /**
     * @param  array<string, mixed>  $provisionData
     * @return array<string, mixed>
     */
    public static function set(array $provisionData, int $status, ?string $suspendedReason, array $context = []): array
    {
        $provisionData[self::KEY] = [
            'status' => $status,
            'suspended_reason' => $suspendedReason,
            'set_at' => now()->format('Y-m-d H:i:s'),
            'actor_type' => 'admin',
            'actor_user_id' => (int) (($context['operator_id'] ?? $context['actor_user_id'] ?? 0) ?: 0),
            'actor_name' => trim((string) ($context['operator_name'] ?? $context['actor_name'] ?? '')),
            'trace_id' => trim((string) ($context['trace_id'] ?? '')),
        ];

        return $provisionData;
    }

    /**
     * @param  array<string, mixed>  $provisionData
     * @return array<string, mixed>
     */
    public static function clear(array $provisionData): array
    {
        unset($provisionData[self::KEY]);

        return $provisionData;
    }

    /**
     * 以已有标记的审计元数据为底，只更新状态与暂停原因（如管理员回收成功后的已取消）。
     *
     * @param  array<string, mixed>  $provisionData
     * @return array<string, mixed>
     */
    public static function updateStatus(array $provisionData, int $status, ?string $suspendedReason): array
    {
        $override = self::fromArray($provisionData);
        if ($override === null) {
            return $provisionData;
        }

        $raw = $override['raw'];
        $raw['status'] = $status;
        $raw['suspended_reason'] = $suspendedReason;
        $raw['set_at'] = now()->format('Y-m-d H:i:s');
        $provisionData[self::KEY] = $raw;

        return $provisionData;
    }

    /**
     * @param  array<string, mixed>  $provisionData
     * @return array{status: int, suspended_reason: ?string, raw: array<string, mixed>}|null
     */
    public static function fromArray(array $provisionData): ?array
    {
        $raw = $provisionData[self::KEY] ?? null;
        if (! is_array($raw)) {
            return null;
        }

        $status = $raw['status'] ?? null;
        if (is_string($status) && ctype_digit($status)) {
            $status = (int) $status;
        }
        if (! is_int($status) || ! array_key_exists($status, ServiceStatus::$labels)) {
            return null;
        }

        $reason = $raw['suspended_reason'] ?? null;
        $reason = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;

        return [
            'status' => $status,
            'suspended_reason' => $reason,
            'raw' => $raw,
        ];
    }

    /**
     * @return array{status: int, suspended_reason: ?string, raw: array<string, mixed>}|null
     */
    public static function forService(Service $service): ?array
    {
        return self::fromArray(is_array($service->provision_data ?? null) ? $service->provision_data : []);
    }

    /**
     * 用数据库原始 provision_data 的标记覆盖 projection 合并结果：标记存在则保留原值，
     * 原始数据已无有效标记则清除投影里可能残留的旧标记。
     *
     * @param  array<string, mixed>  $provisionData
     * @return array<string, mixed>
     */
    public static function keepLegacyMarker(array $provisionData, Service $service): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $override = self::fromArray($legacy);

        if ($override === null) {
            unset($provisionData[self::KEY]);

            return $provisionData;
        }

        $provisionData[self::KEY] = $legacy[self::KEY];

        return $provisionData;
    }

    /**
     * @param  array{status: int, suspended_reason: ?string}|null  $override
     */
    public static function resolveStatus(?array $override, int $resolvedStatus): int
    {
        return $override !== null ? (int) $override['status'] : $resolvedStatus;
    }

    /**
     * @param  array{status: int, suspended_reason: ?string}|null  $override
     */
    public static function resolveSuspendedReason(?array $override, ?string $resolvedReason): ?string
    {
        return $override !== null ? ($override['suspended_reason'] ?? null) : $resolvedReason;
    }
}
