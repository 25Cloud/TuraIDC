<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Constants\ServiceStatus;
use App\Services\Upstream\ProviderKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 实例状态展示标签：只覆盖「明确已删除」的文案，不改变任何业务状态码。
 *
 * 背景：魔方财务 / 魔方云上游把已删除实例回报为 Deleted，本地状态落成 4（已取消）。
 * 客户看到「已取消」会误以为只是取消，实际资源已不存在；而其余来源的 4 仍必须显示「已取消」。
 * 该标签纯展示，不参与退款等业务放行判断（退款仍走 InvoiceRefundResourceGuard 的严格证据链）。
 */
final class ServiceStatusLabelTest extends TestCase
{
    #[DataProvider('deletedLabelCases')]
    public function test_label_only_marks_confirmed_upstream_deletion_as_deleted(
        int $status,
        array $upstream,
        string $expected,
    ): void {
        $this->assertSame($expected, ServiceStatus::label($status, $upstream));
    }

    /**
     * @return array<string, array{0: int, 1: array<string, mixed>, 2: string}>
     */
    public static function deletedLabelCases(): array
    {
        $bothProviders = [
            '魔方云 mofang_cloud_api 已删除' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::MOFANG_CLOUD_API, 'upstream_status' => 'deleted'],
                '已删除',
            ],
            '魔方财务 zjmf_finance_api 已删除' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::ZJMF_FINANCE_API, 'upstream_status' => 'deleted'],
                '已删除',
            ],
        ];

        return $bothProviders + [
            '上游 Deleted 大小写与空白归一' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::ZJMF_FINANCE_API, 'upstream_status' => '  dElEtEd  '],
                '已删除',
            ],
            '状态码 4 普通取消（cancelled）' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::ZJMF_FINANCE_API, 'upstream_status' => 'cancelled'],
                '已取消',
            ],
            '状态码 4 但上游仍 Active' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::MOFANG_CLOUD_API, 'upstream_status' => 'Active'],
                '已取消',
            ],
            '状态码 4 且上游 deleted 但供应商为其它' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::HOSTING_PANEL_API, 'upstream_status' => 'deleted'],
                '已取消',
            ],
            '状态码 4 且上游 deleted 但缺少 provider_key' => [
                ServiceStatus::CANCELLED,
                ['upstream_status' => 'deleted'],
                '已取消',
            ],
            '状态码 4 且缺少 upstream_status' => [
                ServiceStatus::CANCELLED,
                ['provider_key' => ProviderKey::MOFANG_CLOUD_API],
                '已取消',
            ],
            '状态码 4 无任何上游信息' => [ServiceStatus::CANCELLED, [], '已取消'],
            '状态码 1 已开通（即便带上游 deleted 也不覆盖）' => [
                ServiceStatus::ACTIVE,
                ['provider_key' => ProviderKey::ZJMF_FINANCE_API, 'upstream_status' => 'deleted'],
                '已开通',
            ],
            '状态码 0 开通中' => [ServiceStatus::PENDING, [], '开通中'],
            '状态码 2 已暂停' => [ServiceStatus::SUSPENDED, [], '已暂停'],
            '状态码 3 已到期' => [ServiceStatus::EXPIRED, [], '已到期'],
            '未知状态码原样回退字符串' => [99, [], '99'],
        ];
    }

    public function test_empty_upstream_defaults_to_standard_labels(): void
    {
        $this->assertSame('已开通', ServiceStatus::label(ServiceStatus::ACTIVE));
        $this->assertSame('已取消', ServiceStatus::label(ServiceStatus::CANCELLED));
    }
}
