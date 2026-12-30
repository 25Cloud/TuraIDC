<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ClientServiceConsole\ServiceResolverService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Upstream\ProviderKey;
use Tests\TestCase;

class ServiceTransformServiceMofangOsTest extends TestCase
{
    public function test_current_mofang_os_overrides_old_requested_config_and_host_option(): void
    {
        $specs = $this->buildSpecs(
            ['os' => 'Ubuntu-24.04.qcow2'],
            [
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'requested_config' => ['os' => '旧系统'],
                'host_config_option' => [
                    ['key' => 'os', 'name' => '操作系统', 'type' => 5, 'value' => 'Windows-2012'],
                ],
            ]
        );

        $this->assertSame('Ubuntu-24.04', $specs['os'] ?? null);
    }

    public function test_mofang_os_strips_group_prefix_and_image_suffix(): void
    {
        $specs = $this->buildSpecs(
            ['os' => 'CentOS^CentOS-7.9.2009-x64.qcow2'],
            [
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'requested_config' => ['os' => '旧系统'],
            ]
        );

        $this->assertSame('CentOS-7.9.2009-x64', $specs['os'] ?? null);
    }

    public function test_numeric_mofang_image_id_does_not_override_old_requested_config(): void
    {
        $specs = $this->buildSpecs(
            ['os' => '112679'],
            [
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'requested_config' => ['os' => 'Windows-2008R2'],
            ]
        );

        $this->assertSame('Windows-2008R2', $specs['os'] ?? null);
    }

    public function test_numeric_mofang_image_id_keeps_explicit_host_config_option(): void
    {
        $specs = $this->buildSpecs(
            ['os' => '112679'],
            [
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'requested_config' => ['os' => '112679'],
                'host_config_option' => [
                    ['key' => 'os', 'name' => '操作系统', 'type' => 5, 'value' => 'Windows-2019'],
                ],
            ]
        );

        $this->assertSame('Windows-2019', $specs['os'] ?? null);
    }

    public function test_empty_mofang_os_keeps_old_snapshot_fallbacks(): void
    {
        $fromHostOption = $this->buildSpecs(
            ['os' => ''],
            [
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'requested_config' => ['os' => '旧系统'],
                'host_config_option' => [
                    ['key' => 'os', 'name' => '操作系统', 'type' => 5, 'value' => 'Windows-2012'],
                ],
            ]
        );
        $this->assertSame('Windows-2012', $fromHostOption['os'] ?? null);

        $fromRequested = $this->buildSpecs(
            ['os' => ''],
            [
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'requested_config' => ['os' => 'Debian-11'],
            ]
        );
        $this->assertSame('Debian-11', $fromRequested['os'] ?? null);
    }

    public function test_mofang_saved_os_snapshot_is_used_when_host_omits_os(): void
    {
        $specs = $this->buildSpecs(
            [],
            [
                'provider_key' => ProviderKey::MOFANG_CLOUD_API,
                'os' => 'Debian^Debian-12.qcow2',
                'requested_config' => ['os' => '旧系统'],
            ]
        );

        $this->assertSame('Debian-12', $specs['os'] ?? null);
    }

    public function test_other_providers_are_not_changed(): void
    {
        foreach ([ProviderKey::HOSTING_PANEL_API, 'demo_servers', ''] as $providerKey) {
            $specs = $this->buildSpecs(
                ['os' => 'Ubuntu-24.04.qcow2'],
                array_filter([
                    'provider_key' => $providerKey,
                    'requested_config' => ['os' => 'Old-OS'],
                    'host_config_option' => [
                        ['key' => 'os', 'name' => '操作系统', 'type' => 5, 'value' => 'Group^Old-OS.qcow2'],
                    ],
                ], static fn (mixed $value): bool => $value !== '')
            );

            $this->assertSame('Group^Old-OS.qcow2', $specs['os'] ?? null, 'provider:'.$providerKey);
        }
    }

    /**
     * @param  array<string, mixed>  $host
     * @param  array<string, mixed>  $provisionData
     * @return array<string, string>
     */
    private function buildSpecs(array $host, array $provisionData): array
    {
        return array_column(
            (new ServiceTransformService(new ServiceResolverService))->buildSpecs($host, $provisionData, []),
            'value',
            'key'
        );
    }
}
