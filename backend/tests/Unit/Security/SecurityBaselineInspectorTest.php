<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Unit\Security;

use App\Support\SecurityBaselineInspector;
use Tests\TestCase;

final class SecurityBaselineInspectorTest extends TestCase
{
    public function test_hardened_production_snapshot_passes_all_baseline_checks(): void
    {
        $items = SecurityBaselineInspector::inspect([
            'app_env' => 'production',
            'app_key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'app_debug' => false,
            'app_url' => 'https://api.example.test',
            'session_http_only' => true,
            'session_secure' => true,
            'waf_enabled' => true,
            'waf_observe_only' => false,
            'cors_supports_credentials' => true,
            'cors_allowed_origins' => ['https://console.example.test'],
        ]);

        foreach ($items as $item) {
            $this->assertTrue($item['passed'], "合规生产配置不应失败：{$item['name']} ({$item['message']})");
        }
    }

    public function test_production_flags_critical_misconfigurations_as_required_failures(): void
    {
        $items = SecurityBaselineInspector::inspect([
            'app_env' => 'production',
            'app_key' => '',
            'app_debug' => true,
            'app_url' => 'http://api.example.test',
            'session_http_only' => false,
            'session_secure' => false,
            'waf_enabled' => true,
            'waf_observe_only' => true,
            'cors_supports_credentials' => true,
            'cors_allowed_origins' => ['*'],
        ]);

        $byName = [];
        foreach ($items as $item) {
            $byName[$item['name']] = $item;
        }

        foreach ([
            '应用密钥 APP_KEY',
            '调试模式 APP_DEBUG 关闭',
            '站点入口 APP_URL 使用 HTTPS',
            '会话 Cookie HttpOnly 标记',
            '会话 Cookie Secure 标记',
            'CORS 凭据来源隔离',
        ] as $critical) {
            $this->assertTrue($byName[$critical]['required'], "{$critical} 在生产环境应为必需项");
            $this->assertFalse($byName[$critical]['passed'], "{$critical} 违规时必须判定未通过");
        }

        $this->assertFalse($byName['入站 WAF 防护状态（建议）']['required']);
        $this->assertFalse($byName['入站 WAF 防护状态（建议）']['passed']);
    }

    public function test_local_development_does_not_mark_debug_or_http_url_as_blocking_failures(): void
    {
        $items = SecurityBaselineInspector::inspect([
            'app_env' => 'local',
            'app_key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'app_debug' => true,
            'app_url' => 'http://127.0.0.1:8000',
            'session_http_only' => true,
            'session_secure' => false,
            'waf_enabled' => true,
            'waf_observe_only' => false,
            'cors_supports_credentials' => true,
            'cors_allowed_origins' => ['http://localhost:5173'],
        ]);

        $blockingFailures = array_values(array_filter(
            $items,
            static fn (array $item): bool => $item['required'] && ! $item['passed']
        ));

        $this->assertSame([], $blockingFailures);
    }

    public function test_production_rejects_short_key_for_aes256_empty_https_host_and_wildcard_origin_pattern(): void
    {
        $items = SecurityBaselineInspector::inspect([
            'app_env' => 'production',
            'app_key' => 'base64:'.base64_encode(str_repeat('k', 16)),
            'app_cipher' => 'AES-256-CBC',
            'app_debug' => false,
            'app_url' => 'https://',
            'session_http_only' => true,
            'session_secure' => true,
            'waf_enabled' => true,
            'waf_observe_only' => false,
            'cors_supports_credentials' => true,
            'cors_allowed_origins' => ['https://console.example.test'],
            'cors_allowed_origins_patterns' => ['#^.*$#'],
        ]);

        $byName = [];
        foreach ($items as $item) {
            $byName[$item['name']] = $item;
        }

        $this->assertFalse($byName['应用密钥 APP_KEY']['passed'], 'AES-256-CBC 下 16 字节密钥应判定长度不足');
        $this->assertFalse($byName['站点入口 APP_URL 使用 HTTPS']['passed'], '缺少主机名的 https:// 不得判定通过');
        $this->assertFalse($byName['CORS 凭据来源隔离']['passed'], 'allowed_origins_patterns 全通配正则必须判定未通过');
    }

    public function test_app_doctor_security_option_fails_when_cors_wildcard_with_credentials_is_configured(): void
    {
        config()->set('cors.supports_credentials', true);
        config()->set('cors.allowed_origins', ['*']);

        $this->artisan('app:doctor', ['--security' => true])
            ->expectsOutputToContain('运行态安全配置基线')
            ->expectsOutputToContain('CORS 凭据来源隔离')
            ->assertFailed();
    }
}
