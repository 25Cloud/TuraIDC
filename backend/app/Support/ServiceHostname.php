<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use App\Models\Service;
use App\Services\ProductCatalog\ProductDisplayNameResolver;

class ServiceHostname
{
    public static function resolveInstanceNameFromProduct(
        ?Product $product,
        array $configSnapshot = [],
        string $fallback = '',
        string $preferredSpecText = ''
    ): string {
        if (! $product instanceof Product) {
            return trim($fallback);
        }

        $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($product, $configSnapshot);
        $instanceSpecText = trim((string) ($displayPayload['instance_spec_text'] ?? ''));
        $productSpecDisplay = trim((string) ($displayPayload['product_spec_display'] ?? ''));
        $combinedDisplayName = trim((string) ($displayPayload['combined_display_name'] ?? ''));

        $specText = trim($preferredSpecText);
        if ($specText === '') {
            $specText = $instanceSpecText;
        }
        if ($specText === '' && $productSpecDisplay !== '') {
            $specText = $productSpecDisplay;
        }
        if ($specText !== '') {
            return $specText;
        }

        return $combinedDisplayName !== '' ? $combinedDisplayName : trim($fallback);
    }

    public static function resolveInstanceName(?Service $service, array $provisionData = [], array $host = []): string
    {
        $customServiceName = trim((string) ($provisionData['custom_service_name'] ?? ''));
        if ($customServiceName !== '') {
            return $customServiceName;
        }

        $defaultServiceName = trim((string) ($provisionData['default_service_name'] ?? ''));
        if ($defaultServiceName !== '') {
            return $defaultServiceName;
        }

        return trim((string) ($service?->name ?? ''));
    }

    public static function custom(array $provisionData = []): string
    {
        return trim((string) ($provisionData['custom_hostname'] ?? ''));
    }

    public static function hasCustom(array $provisionData = []): bool
    {
        return self::custom($provisionData) !== '';
    }

    public static function resolveDisplayDomain(?Service $service, array $provisionData = [], array $host = []): string
    {
        $customHostname = self::custom($provisionData);
        if ($customHostname !== '') {
            return $customHostname;
        }

        $remoteHostname = trim((string) ($host['domain'] ?? ''));
        if ($remoteHostname !== '') {
            return $remoteHostname;
        }

        $serviceDomain = trim((string) ($service?->domain ?? ''));
        if ($serviceDomain !== '') {
            return $serviceDomain;
        }

        return trim((string) ($provisionData['requested_host'] ?? ''));
    }

    public static function resolveConnectionHostname(
        ?Service $service,
        array $provisionData = [],
        array $cachedConnection = [],
        array $host = []
    ): string {
        // 「连接地址」是客户真正能连上去的地址，不是实例主机名。
        // 上游 host.domain 给的是实例标识（如 ser955666174），拿它当连接地址
        // 会让客户把实例号当 IP 去 SSH（生产实例 4138 就是这样）。
        // 优先级：管理员显式设置的自定义主机名 > 独立 IP > 上游/本地缓存的主机名 > 展示域名。
        $custom = self::custom($provisionData);
        if ($custom !== '') {
            return $custom;
        }

        $dedicatedIp = trim((string) ($host['dedicatedip'] ?? ''));
        if ($dedicatedIp === '') {
            $dedicatedIp = trim((string) ($provisionData['dedicated_ip'] ?? ''));
        }
        if ($dedicatedIp !== '') {
            return $dedicatedIp;
        }

        $cachedHostname = trim((string) ($cachedConnection['hostname'] ?? ''));
        if ($cachedHostname !== '') {
            return $cachedHostname;
        }

        return self::resolveDisplayDomain($service, $provisionData, $host);
    }

    /**
     * 上游字段为空时保留本地已有值。
     *
     * 重装系统、迁移、上游面板抖动期间，上游详情会返回空串或缺字段；
     * 直接覆盖会把 IP、用户名、密码、端口一起清空，客户面上就是
     * 「密码、端口、连接地址全变成 -」，且要等下一次拿到完整数据才恢复。
     * 空值一律视为「本次没读到」，不是「上游说没有」。
     */
    public static function preferNonEmpty(mixed $primary, mixed $fallback): string
    {
        $value = trim((string) ($primary ?? ''));

        return $value !== '' ? $value : trim((string) ($fallback ?? ''));
    }

    /**
     * 合并一次上游同步拿到的连接信息与本地缓存。
     *
     * 为什么要合并而不是直接取上游：
     *   上游状态同步返回的 host 是「规范化后的定长结构」——没给的键也会被补成
     *   `''` / `0` / `[]`（见 ZjmfStatusService::normalizeHost）。重装系统、迁移、
     *   面板抖动期间上游详情只返回一部分字段，这些空默认值一旦覆盖本地快照，
     *   客户就会看到密码、端口、连接地址一起变成 `-`，等下一次完整详情同步才恢复。
     *   空值只能理解为「这次没读到」，不是「上游说没有」。
     *
     * @param  array<string, mixed>  $host  上游本次返回的 host（可能含空默认值）
     * @param  array<string, mixed>  $cachedConnection  本地 connection_secret 解密后的缓存
     * @param  array<string, mixed>  $provisionData  本地 provision_data
     * @return array{hostname:string,username:string,password:string,port:int,internal_ip:string}
     */
    public static function mergeConnection(
        array $host,
        array $cachedConnection,
        ?Service $service = null,
        array $provisionData = []
    ): array {
        $remotePassword = trim((string) ($host['password'] ?? ''));
        $isMasked = $remotePassword !== '' && (
            preg_match('/^[*]+$/', $remotePassword) === 1
            || in_array(mb_strtolower($remotePassword), ['hidden', 'masked', 'secret'], true)
        );

        return [
            'hostname' => self::resolveConnectionHostname($service, $provisionData, $cachedConnection, $host),
            'username' => self::preferNonEmpty($host['username'] ?? null, $cachedConnection['username'] ?? ''),
            'password' => ($remotePassword === '' || $isMasked)
                ? trim((string) ($cachedConnection['password'] ?? ''))
                : $remotePassword,
            'port' => (int) ((($host['port'] ?? 0) ?: ($cachedConnection['port'] ?? 0)) ?: 0),
            'internal_ip' => self::preferNonEmpty(
                $host['internalip'] ?? ($host['privateip'] ?? null),
                $cachedConnection['internal_ip'] ?? ''
            ),
        ];
    }

    public static function writeCustomHostname(array $provisionData, string $hostname, array $context = []): array
    {
        $normalized = trim($hostname);

        if ($normalized === '') {
            unset(
                $provisionData['custom_hostname'],
                $provisionData['custom_hostname_updated_at'],
                $provisionData['custom_hostname_updated_by_admin_id'],
                $provisionData['custom_hostname_updated_by_admin_name']
            );

            return $provisionData;
        }

        $provisionData['custom_hostname'] = $normalized;
        $provisionData['custom_hostname_updated_at'] = now()->format('Y-m-d H:i:s');

        $adminId = (int) (($context['operator_id'] ?? 0) ?: 0);
        $adminName = trim((string) ($context['operator_name'] ?? ''));

        if ($adminId > 0) {
            $provisionData['custom_hostname_updated_by_admin_id'] = $adminId;
        }

        if ($adminName !== '') {
            $provisionData['custom_hostname_updated_by_admin_name'] = $adminName;
        }

        return $provisionData;
    }

    public static function writeCustomServiceName(array $provisionData, string $serviceName, array $context = []): array
    {
        $normalized = trim($serviceName);

        if ($normalized === '') {
            unset(
                $provisionData['custom_service_name'],
                $provisionData['custom_service_name_updated_at'],
                $provisionData['custom_service_name_updated_by_admin_id'],
                $provisionData['custom_service_name_updated_by_admin_name']
            );

            return $provisionData;
        }

        $provisionData['custom_service_name'] = $normalized;
        $provisionData['custom_service_name_updated_at'] = now()->format('Y-m-d H:i:s');

        $adminId = (int) (($context['operator_id'] ?? 0) ?: 0);
        $adminName = trim((string) ($context['operator_name'] ?? ''));

        if ($adminId > 0) {
            $provisionData['custom_service_name_updated_by_admin_id'] = $adminId;
        }

        if ($adminName !== '') {
            $provisionData['custom_service_name_updated_by_admin_name'] = $adminName;
        }

        return $provisionData;
    }

    public static function rememberDefaultServiceName(array $provisionData, string $serviceName): array
    {
        $normalized = trim($serviceName);

        if ($normalized === '') {
            return $provisionData;
        }

        if (trim((string) ($provisionData['default_service_name'] ?? '')) === '') {
            $provisionData['default_service_name'] = $normalized;
        }

        return $provisionData;
    }
}
