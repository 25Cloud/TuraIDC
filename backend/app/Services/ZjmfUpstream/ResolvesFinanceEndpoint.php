<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;

/** 只读财务页面抓取：HTTPS、全部 DNS 公网校验、固定解析 IP、禁代理/重定向。 */
trait ResolvesFinanceEndpoint
{
    /** @return array<int, mixed>|null 空解析表示无法确认，调用方不得发出请求。 */
    private function financeCurlOptions(string $url, string $purpose): ?array
    {
        if (! function_exists('curl_init') || ! defined('CURLOPT_RESOLVE')) {
            throw new BusinessException($purpose.'需要支持固定解析的 cURL');
        }
        $parts = parse_url($url);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new BusinessException($purpose.'仅允许 HTTPS 目标');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new BusinessException($purpose.'地址不得包含凭据、查询串或片段');
        }
        $rawHost = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($rawHost === '' || strlen($rawHost) > 253) {
            throw new BusinessException($purpose.'域名无效');
        }
        $port = $parts['port'] ?? 443;
        if ($port < 1) {
            throw new BusinessException($purpose.'端口无效');
        }
        $options = [CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false];
        $literal = trim($rawHost, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $this->assertPublicFinanceIp($literal, $purpose);

            return $options;
        }

        $labelTail = '(?:[a-z0-9-]{0,61}[a-z0-9])?';
        if (! str_ends_with($rawHost, '.')
            && preg_match('/\A(?:[a-z0-9]'.$labelTail.'\.)+[a-z]'.$labelTail.'\z/', $rawHost) === 1
            && ! str_ends_with($rawHost, '.localhost')) {
            // 继续校验 DNS。
        } else {
            throw new BusinessException($purpose.'域名无效');
        }

        $addresses = $this->resolveCallbackAddresses($rawHost);
        if ($addresses === []) {
            return null;
        }
        $validated = [];
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new BusinessException($purpose.'目标解析到内网或保留地址');
            }
            $this->assertPublicFinanceIp($address, $purpose);
            $validated[] = $address;
        }
        $pin = $validated[0];
        $pinHost = str_contains($pin, ':') ? '['.$pin.']' : $pin;
        $options[CURLOPT_RESOLVE] = [$rawHost.':'.$port.':'.$pinHost];

        return $options;
    }

    /** @return list<string> */
    protected function resolveCallbackAddresses(string $host): array
    {
        $addresses = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);
            if (! is_array($records)) {
                continue;
            }
            foreach ($records as $record) {
                $address = $type === DNS_A ? ($record['ip'] ?? null) : ($record['ipv6'] ?? null);
                if (is_string($address) && trim($address) !== '') {
                    $addresses[] = trim($address);
                }
            }
        }
        if ($addresses === []) {
            foreach (@gethostbynamel($host) ?: [] as $address) {
                if (trim($address) !== '') {
                    $addresses[] = trim($address);
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    private function assertPublicFinanceIp(string $ip, string $purpose): void
    {
        $ip = trim($ip, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $this->assertPublicIpv4($ip, $purpose);

            return;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);
            if ($packed === false || strlen($packed) !== 16) {
                throw new BusinessException($purpose.'目标禁止使用内网、回环、保留或映射地址');
            }
            // IPv4-mapped（::ffff:10.0.0.1）拆出内嵌 IPv4 后按 IPv4 严格校验。
            if (substr($packed, 0, 10) === str_repeat("\0", 10) && substr($packed, 10, 2) === "\xff\xff") {
                $mapped = inet_ntop(substr($packed, 12, 4));
                if (! is_string($mapped)) {
                    throw new BusinessException($purpose.'目标禁止使用内网、回环、保留或映射地址');
                }
                $this->assertPublicIpv4($mapped, $purpose);

                return;
            }
            // 仅允许全球单播 2000::/3；6to4、Teredo、NAT64、文档、ULA、链路本地、组播全部拒绝。
            if ((ord($packed[0]) & 0xE0) !== 0x20) {
                throw new BusinessException($purpose.'目标禁止使用内网、回环、保留或映射地址');
            }
            foreach ([
                '2001::/32', '2001:db8::/32', '2002::/16', '64:ff9b::/96', '64:ff9b:1::/48',
                '100::/64', 'fc00::/7', 'fe80::/10', 'ff00::/8', '::/96',
            ] as $cidr) {
                if ($this->ipv6InCidr($packed, $cidr)) {
                    throw new BusinessException($purpose.'目标禁止使用内网、回环、保留或映射地址');
                }
            }

            return;
        }

        throw new BusinessException($purpose.'目标禁止使用内网、回环、保留或映射地址');
    }

    private function assertPublicIpv4(string $ip, string $purpose): void
    {
        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 4) {
            throw new BusinessException($purpose.'目标禁止使用内网、回环、保留或映射地址');
        }
        foreach ([
            '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
            '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15',
            '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        ] as $cidr) {
            if ($this->ipv4PackedInCidr($packed, $cidr)) {
                throw new BusinessException($purpose.'目标禁止使用内网、回环、保留或映射地址');
            }
        }
    }

    private function ipv4PackedInCidr(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $net = inet_pton($network);
        if ($net === false || strlen($net) !== 4) {
            return true;
        }

        return $this->packedPrefixMatches($packed, $net, (int) $bits);
    }

    private function ipv6InCidr(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $net = inet_pton($network);
        if ($net === false || strlen($net) !== 16) {
            return true;
        }

        return $this->packedPrefixMatches($packed, $net, (int) $bits);
    }

    private function packedPrefixMatches(string $packed, string $network, int $bits): bool
    {
        $full = intdiv($bits, 8);
        if ($full > strlen($packed) || substr($packed, 0, $full) !== substr($network, 0, $full)) {
            return false;
        }
        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($packed[$full]) & $mask) === (ord($network[$full]) & $mask);
    }
}
