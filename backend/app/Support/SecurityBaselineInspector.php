<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support;

/**
 * 运行态安全配置基线体检（供 `php artisan app:doctor --security` 复用）。
 *
 * 只检部署态可观测的高危配置缺口（如生产开启 APP_DEBUG、缺失 APP_KEY、
 * 生产 Cookie 未开 Secure、CORS 凭据通配等），不替代源码测试与鉴权校验。
 */
final class SecurityBaselineInspector
{
    /**
     * @param  array<string, mixed>|null  $snapshot  供测试注入的配置快照；为空时读取当前运行时 config()
     * @return list<array{name: string, required: bool, passed: bool, message: string}>
     */
    public static function inspect(?array $snapshot = null): array
    {
        $cfg = $snapshot ?? self::runtimeSnapshot();

        $env = strtolower(trim((string) ($cfg['app_env'] ?? 'production')));
        $isProduction = in_array($env, ['production', 'prod'], true);

        $appKey = trim((string) ($cfg['app_key'] ?? ''));
        $appCipher = strtoupper(trim((string) ($cfg['app_cipher'] ?? 'AES-256-CBC')));
        $appDebug = (bool) ($cfg['app_debug'] ?? false);
        $appUrl = trim((string) ($cfg['app_url'] ?? ''));
        $sessionHttpOnly = (bool) ($cfg['session_http_only'] ?? true);
        $sessionSecure = (bool) ($cfg['session_secure'] ?? false);
        $wafEnabled = (bool) ($cfg['waf_enabled'] ?? true);
        $wafObserveOnly = (bool) ($cfg['waf_observe_only'] ?? false);
        $corsSupportsCredentials = (bool) ($cfg['cors_supports_credentials'] ?? false);
        $corsAllowedOrigins = is_array($cfg['cors_allowed_origins'] ?? null)
            ? array_values(array_map(static fn (mixed $origin): string => trim((string) $origin), $cfg['cors_allowed_origins']))
            : [];
        $corsAllowedOriginPatterns = is_array($cfg['cors_allowed_origins_patterns'] ?? null)
            ? array_values(array_map(static fn (mixed $pattern): string => trim((string) $pattern), $cfg['cors_allowed_origins_patterns']))
            : [];

        $hasValidAppKey = self::hasValidAppKey($appKey, $appCipher);
        $usesHttpsAppUrl = self::isValidHttpsUrl($appUrl);
        $hasWildcardCorsWithCredentials = $corsSupportsCredentials
            && (in_array('*', $corsAllowedOrigins, true) || self::hasWildcardOriginPattern($corsAllowedOriginPatterns));

        return [
            [
                'name' => '应用密钥 APP_KEY',
                'required' => true,
                'passed' => $hasValidAppKey,
                'message' => $hasValidAppKey ? '已配置有效应用密钥' : '未配置或长度不足，请运行 php artisan key:generate',
            ],
            [
                'name' => '调试模式 APP_DEBUG 关闭',
                'required' => $isProduction,
                'passed' => ! $appDebug,
                'message' => $appDebug
                    ? ($isProduction ? '生产环境禁止开启 APP_DEBUG=true（会泄露堆栈与环境变量）' : '当前为非生产环境且开启了调试模式')
                    : '已关闭调试模式',
            ],
            [
                'name' => '站点入口 APP_URL 使用 HTTPS',
                'required' => $isProduction,
                'passed' => $usesHttpsAppUrl,
                'message' => $usesHttpsAppUrl
                    ? '已启用 HTTPS'
                    : ($isProduction ? '生产环境 APP_URL 必须使用 https://' : '当前非 HTTPS（生产部署前须切至 https://）'),
            ],
            [
                'name' => '会话 Cookie HttpOnly 标记',
                'required' => true,
                'passed' => $sessionHttpOnly,
                'message' => $sessionHttpOnly ? '已启用 HttpOnly' : '未启用 HttpOnly，存在脚本读取会话 Cookie 风险',
            ],
            [
                'name' => '会话 Cookie Secure 标记',
                'required' => $isProduction,
                'passed' => $sessionSecure,
                'message' => $sessionSecure
                    ? '已启用 Secure'
                    : ($isProduction ? '生产环境必须开启 SESSION_SECURE_COOKIE=true' : '当前未开启 Secure（本地 HTTP 调试允许，生产必须开启）'),
            ],
            [
                'name' => 'CORS 凭据来源隔离',
                'required' => true,
                'passed' => ! $hasWildcardCorsWithCredentials,
                'message' => $hasWildcardCorsWithCredentials
                    ? 'supports_credentials=true 时禁止在 allowed_origins 或 allowed_origins_patterns 使用全通配'
                    : ($corsSupportsCredentials ? '未发现凭据模式下的通配符来源' : '未开启跨源凭据携带'),
            ],
            [
                'name' => '入站 WAF 防护状态（建议）',
                'required' => false,
                'passed' => $wafEnabled && ! $wafObserveOnly,
                'message' => ! $wafEnabled
                    ? 'WAF 已关闭（仅建议临时止血时关闭）'
                    : ($wafObserveOnly ? 'WAF 处于观察模式（仅记录不拦截）' : 'WAF 已开启拦截模式'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function runtimeSnapshot(): array
    {
        return [
            'app_env' => config('app.env', 'production'),
            'app_key' => config('app.key', ''),
            'app_cipher' => config('app.cipher', 'AES-256-CBC'),
            'app_debug' => (bool) config('app.debug', false),
            'app_url' => (string) config('app.url', ''),
            'session_http_only' => (bool) config('session.http_only', true),
            'session_secure' => (bool) config('session.secure', false),
            'waf_enabled' => (bool) config('waf.enabled', true),
            'waf_observe_only' => (bool) config('waf.observe_only', false),
            'cors_supports_credentials' => (bool) config('cors.supports_credentials', false),
            'cors_allowed_origins' => config('cors.allowed_origins', []),
            'cors_allowed_origins_patterns' => config('cors.allowed_origins_patterns', []),
        ];
    }

    private static function hasValidAppKey(string $appKey, string $cipher): bool
    {
        if ($appKey === '') {
            return false;
        }

        $minBytes = str_contains($cipher, '128') ? 16 : 32;

        if (str_starts_with($appKey, 'base64:')) {
            $decoded = base64_decode(substr($appKey, 7), true);

            return is_string($decoded) && strlen($decoded) >= $minBytes;
        }

        return strlen($appKey) >= $minBytes;
    }

    private static function isValidHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        return strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && trim((string) ($parts['host'] ?? '')) !== '';
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function hasWildcardOriginPattern(array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $normalized = trim($pattern, " \t\n\r\0\x0B/#~");
            if (in_array($normalized, ['*', '.*', '^.*$', '.+', '^.+$'], true)) {
                return true;
            }
        }

        return false;
    }
}
