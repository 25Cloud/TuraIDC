<?php

namespace App\Constants;

use App\Services\Upstream\ProviderKey;

class ServiceStatus
{
    const PENDING = 0; // 开通中

    const ACTIVE = 1; // 已开通

    const SUSPENDED = 2; // 已暂停

    const EXPIRED = 3; // 已到期

    const CANCELLED = 4; // 已取消

    /**
     * 实例状态展示标签。
     *
     * 只做展示层覆盖：状态码 4（已取消）且魔方财务 / 魔方云明确回报上游 Deleted 时显示「已删除」，
     * 其它情况一律沿用标准标签。该结果不参与退款等业务放行判断，默认拒绝。
     *
     * @param  array<string, mixed>  $upstream  provision_data（含 provider_key / upstream_status）
     */
    public static function label(int $status, array $upstream = []): string
    {
        $displayDeleted = in_array(
            $upstream['provider_key'] ?? null,
            [ProviderKey::MOFANG_CLOUD_API, ProviderKey::ZJMF_FINANCE_API],
            true
        ) && self::hasDeletedUpstreamStatus($status, $upstream);

        return $displayDeleted ? '已删除' : (self::$labels[$status] ?? (string) $status);
    }

    /**
     * 仅当状态码为 4（已取消）且上游状态明确为 deleted 时视为已删除。
     *
     * @param  array<string, mixed>  $upstream
     */
    private static function hasDeletedUpstreamStatus(int $status, array $upstream): bool
    {
        return $status === self::CANCELLED
            && strtolower(trim((string) ($upstream['upstream_status'] ?? ''))) === 'deleted';
    }

    public static array $labels = [
        self::PENDING => '开通中',
        self::ACTIVE => '已开通',
        self::SUSPENDED => '已暂停',
        self::EXPIRED => '已到期',
        self::CANCELLED => '已取消',
    ];
}
