<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ServiceHostname;
use PHPUnit\Framework\TestCase;

/**
 * 连接信息合并 + 连接地址取值口径。
 *
 * 生产事故（实例 4138 / 重装后凭据变 `-`）：
 *   - 上游状态同步返回的 host 是定长结构，缺字段补成 '' / 0 / []；
 *     之前直接覆盖本地快照，密码/端口/连接地址会被清空，下一次完整详情同步才恢复。
 *   - 「连接地址」曾取 host.domain（实例主机名 ser955666174），不是客户能连的 IP。
 */
class ServiceHostnameConnectionTest extends TestCase
{
    public function test_connection_address_prefers_dedicated_ip_over_instance_hostname(): void
    {
        $hostname = ServiceHostname::resolveConnectionHostname(
            null,
            ['dedicated_ip' => '206.187.197.14', 'requested_host' => 'ser955666174'],
            ['hostname' => 'ser955666174'],
            ['domain' => 'ser955666174', 'dedicatedip' => '206.187.197.14']
        );

        $this->assertSame('206.187.197.14', $hostname);
    }

    public function test_custom_hostname_wins_over_ip(): void
    {
        $hostname = ServiceHostname::resolveConnectionHostname(
            null,
            ['custom_hostname' => 'ssh.example.com', 'dedicated_ip' => '206.187.197.14'],
            ['hostname' => 'ser955666174'],
            ['domain' => 'ser955666174', 'dedicatedip' => '206.187.197.14']
        );

        $this->assertSame('ssh.example.com', $hostname);
    }

    public function test_connection_address_falls_back_to_cached_hostname_without_ip(): void
    {
        $hostname = ServiceHostname::resolveConnectionHostname(
            null,
            [],
            ['hostname' => 'panel.example.com'],
            ['domain' => 'ser955666174']
        );

        $this->assertSame('panel.example.com', $hostname);
    }

    public function test_empty_upstream_values_never_wipe_cached_credentials(): void
    {
        $cached = [
            'hostname' => '206.187.197.14',
            'username' => 'root',
            'password' => 'Real#Secret',
            'port' => 61221,
            'internal_ip' => '10.0.0.5',
        ];
        // 状态同步 normalizeHost 的典型输出：字段齐全但全是空默认值
        $partialHost = [
            'domain' => '',
            'dedicatedip' => '',
            'username' => '',
            'password' => '',
            'port' => 0,
            'internalip' => '',
            'assignedips' => [],
        ];

        $merged = ServiceHostname::mergeConnection($partialHost, $cached, null, ['dedicated_ip' => '206.187.197.14']);

        $this->assertSame('206.187.197.14', $merged['hostname']);
        $this->assertSame('root', $merged['username']);
        $this->assertSame('Real#Secret', $merged['password']);
        $this->assertSame(61221, $merged['port']);
        $this->assertSame('10.0.0.5', $merged['internal_ip']);
    }

    public function test_masked_password_keeps_cached_password_but_new_username_is_accepted(): void
    {
        $cached = ['username' => 'root', 'password' => 'Old#Pass', 'port' => 22];

        $merged = ServiceHostname::mergeConnection(
            ['username' => 'admin', 'password' => '******', 'port' => 2222],
            $cached
        );

        $this->assertSame('admin', $merged['username']);
        $this->assertSame('Old#Pass', $merged['password']);
        $this->assertSame(2222, $merged['port']);
    }

    public function test_reset_after_reinstall_can_update_to_new_upstream_values(): void
    {
        $cached = ['username' => 'root', 'password' => 'Old#Pass', 'port' => 22, 'hostname' => '203.0.113.9'];

        $merged = ServiceHostname::mergeConnection(
            ['username' => 'root', 'password' => 'New#Pass', 'port' => 61221, 'dedicatedip' => '203.0.113.9'],
            $cached
        );

        $this->assertSame('New#Pass', $merged['password']);
        $this->assertSame(61221, $merged['port']);
    }
}
