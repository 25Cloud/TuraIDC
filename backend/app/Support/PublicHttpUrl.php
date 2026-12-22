<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\BusinessException;

/**
 * 出站 HTTP(S) 目标的 SSRF 防线。
 *
 * 用途：本系统会按调用方（魔方财务上游协议里的「下游」）自行登记的地址发起
 * POST（典型是 downstream_url + /api/host/sync）。该地址来自任意注册用户，
 * 因此必须确认它指向的是公网主机，而不是 127.0.0.1、内网段、云元数据地址
 * （169.254.169.254）或保留段。
 *
 * 为什么「解析后再校验」而不只看字符串：
 *   - 只看字符串会被 DNS 绕过：`downstream.evil.test` 的 A 记录指向 10.0.0.5，
 *     字符串层面完全合法，请求出去照样打到内网；多记录 / DNS 轮换还可以一条公网
 *     一条内网。因此必须先把域名解出 IP 列表，逐个放行，只有一个不合格就整体拒绝。
 *   - 也不能只信 `filter_var(..., FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)`：
 *     PHP 8.3 实测把 203.0.113.1（文档段）、100.64.0.1（运营商级 NAT）、
 *     192.0.2.5 都判为「可路由」，IPv4-mapped IPv6（::ffff:10.0.0.1）也识别不出来，
 *     所以要自己再挂一层段表与映射拆分。
 *
 * 为什么必须留逃生口（downstream_allowed_hosts）：
 *   正当部署里「下游与本站同处一个内网/同一台机器」是常见形态（同机房分体部署、
 *   测试环境全在内网）。这类地址按默认规则一定被拒，若无白名单就只能关掉整道
 *   防线。白名单只影响命中的具体 host，默认空 = 一票不放行。
 */
final class PublicHttpUrl
{
    /**
     * 业务异常码：沿用本仓库 BusinessException 的 `httpStatus × 100` 约定（如 40900 ↔ 409）。
     */
    private const ERROR_CODE = 42200;

    private const ERROR_MESSAGE = '下游回推地址不可用：不允许指向内网、回环或保留地址';

    private const ALLOWED_SCHEMES = ['http', 'https'];

    /**
     * 绝对不能作为出站目标的 IPv4 段（CIDR）。
     *
     * 除私网外还包含：文档段（192.0.2/24、198.51.100/24、203.0.113/24）、
     * 运营商级 NAT（100.64/10）、IETF 协议保留（192.0.0/24）、基准测试段
     * （198.18/15）、组播与保留段（>=224）。这些段不出现在公网路由表上，
     * 能连上只可能是内网设备或本机服务。
     *
     * @var list<string>
     */
    private const BLOCKED_IPV4_RANGES = [
        '0.0.0.0/8',        // 本网络 / 未指定
        '10.0.0.0/8',       // 私网
        '100.64.0.0/10',    // 运营商级 NAT
        '127.0.0.0/8',      // 回环
        '169.254.0.0/16',   // 链路本地（含云元数据 169.254.169.254）
        '172.16.0.0/12',    // 私网
        '192.0.0.0/24',     // IETF 协议分配
        '192.0.2.0/24',     // 文档
        '192.168.0.0/16',   // 私网
        '198.18.0.0/15',    // 基准测试
        '198.51.100.0/24',  // 文档
        '203.0.113.0/24',   // 文档
        '224.0.0.0/4',      // 组播
        '240.0.0.0/4',      // 保留（含 255.255.255.255）
    ];

    /**
     * 绝对不能作为出站目标的 IPv6 段（CIDR）。
     *
     * `::/96` 覆盖未指定地址、回环 `::1` 以及已废弃的 IPv4 兼容形式；
     * IPv4-mapped（`::ffff:0:0/96`）不走本表，而是先拆出内嵌 IPv4 再按 IPv4 规则判。
     *
     * @var list<string>
     */
    private const BLOCKED_IPV6_RANGES = [
        '::/96',            // 未指定 / 回环 / 废弃的 IPv4 兼容形式
        '100::/64',         // 仅丢弃
        '2001:db8::/32',    // 文档
        '2002::/16',        // 6to4（内嵌 IPv4）
        '64:ff9b::/96',     // NAT64（内嵌 IPv4）
        'fc00::/7',         // 唯一本地地址
        'fe80::/10',        // 链路本地
        'ff00::/8',         // 组播
    ];

    /**
     * 校验出站目标地址；不合法时抛 BusinessException。
     *
     * @param  callable(string): mixed  $resolver
     *                                             域名解析器，测试注入用；默认走 dns_get_record + gethostbyname。
     *                                             返回值在运行时逐项校验（注入实现可能给出任何结构），不当成可信输入。
     * @return string 规范化后的 host（小写、去掉根域尾点与 IPv6 方括号），供调用方写日志
     *
     * @throws BusinessException
     */
    public static function assertPublicTarget(string $url, ?callable $resolver = null): string
    {
        $host = self::normalizeHost($url);

        // 逃生口：命中的 host 跳过 IP 校验（同内网部署等正当场景，见类注释）
        if (self::isExplicitlyAllowed($host)) {
            return $host;
        }

        $address = trim($host, '[]');

        // 字面 IP 直接判，不做 DNS
        if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
            self::assertIpAllowed($address);

            return $address;
        }

        $resolved = self::resolveHost($host, $resolver);

        // 解析为空 → 无法确认归属，按不可用处理（而不是放行）
        if ($resolved === []) {
            self::reject();
        }

        foreach ($resolved as $ip) {
            self::assertIpAllowed($ip);
        }

        return $host;
    }

    /**
     * @throws BusinessException
     */
    private static function normalizeHost(string $url): string
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts)) {
            self::reject();
        }

        $scheme = strtolower(trim((string) ($parts['scheme'] ?? '')));
        if (! in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            self::reject();
        }

        // 根域尾点（example.com.）是同一个 host，归一后再判白名单与解析
        $host = rtrim(strtolower(trim((string) ($parts['host'] ?? ''))), '.');

        if ($host === '') {
            self::reject();
        }

        return $host;
    }

    /**
     * 配置里的白名单是否命中该 host。
     *
     * 逗号分隔，大小写不敏感；`*.example.com` 只匹配子域（不匹配 example.com 本身），
     * 其余条目按 host 精确匹配。
     */
    private static function isExplicitlyAllowed(string $host): bool
    {
        foreach (self::allowedHosts() as $pattern) {
            if ($pattern === $host) {
                return true;
            }

            if (str_starts_with($pattern, '*.')) {
                $suffix = substr($pattern, 1); // 含前导点，避免 example.com 误匹配 notexample.com

                if ($host !== substr($suffix, 1) && str_ends_with($host, $suffix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function allowedHosts(): array
    {
        $raw = config('services.zjmf_upstream.downstream_allowed_hosts', '');

        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (! is_array($raw)) {
            return [];
        }

        $hosts = [];
        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $entry = strtolower(trim($entry));
            if ($entry === '') {
                continue;
            }

            $hosts[] = $entry;
        }

        return array_values(array_unique($hosts));
    }

    /**
     * 解析域名到 IP 列表；注入实现返回非法结构时按「解析为空」处理。
     *
     * @param  callable(string): mixed|null  $resolver
     * @return list<string>
     */
    private static function resolveHost(string $host, ?callable $resolver): array
    {
        $raw = $resolver !== null ? $resolver($host) : self::defaultResolve($host);

        if (is_string($raw)) {
            $raw = [$raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $ips = [];
        foreach ($raw as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $candidate = trim($candidate);
            if ($candidate !== '') {
                $ips[] = $candidate;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * 默认解析：dns_get_record 取 A + AAAA；失败（含只有 hosts 记录、无 DNS 服务）回退 gethostbyname。
     *
     * @return list<string>
     */
    private static function defaultResolve(string $host): array
    {
        $ips = [];

        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);

            if (! is_array($records)) {
                continue;
            }

            foreach ($records as $record) {
                $value = $type === DNS_A
                    ? ($record['ip'] ?? null)
                    : ($record['ipv6'] ?? null);

                if (is_string($value) && trim($value) !== '') {
                    $ips[] = trim($value);
                }
            }
        }

        if ($ips === []) {
            // gethostbyname 解析失败时原样返回入参，必须显式判断
            $resolved = gethostbyname($host);

            if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $resolved;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @throws BusinessException
     */
    private static function assertIpAllowed(string $ip): void
    {
        $ip = trim($ip, '[]');

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            // 解析器给出非 IP 值时同样不可信
            self::reject();
        }

        // IPv4-mapped IPv6（::ffff:10.0.0.1）：拆出内嵌 IPv4 再按 IPv4 规则判，
        // 否则内网地址换个 IPv6 外形就能绕过（filter_var 不认这种映射）。
        $mapped = self::mappedIpv4($ip);
        if ($mapped !== null) {
            self::assertIpAllowed($mapped);

            return;
        }

        // 第一层：PHP 自带私网/保留判定
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            self::reject();
        }

        // 第二层：自维护段表，补 PHP 版本间的覆盖缺口（见类注释）
        $ranges = str_contains($ip, ':') ? self::BLOCKED_IPV6_RANGES : self::BLOCKED_IPV4_RANGES;

        foreach ($ranges as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                self::reject();
            }
        }
    }

    /**
     * 取出 ::ffff:0:0/96 里内嵌的 IPv4；非映射形式返回 null。
     */
    private static function mappedIpv4(string $ip): ?string
    {
        if (! str_contains($ip, ':')) {
            return null;
        }

        $binary = @inet_pton($ip);

        if (! is_string($binary) || strlen($binary) !== 16) {
            return null;
        }

        // 前 10 字节全 0 且第 11-12 字节为 0xFF 时，后 4 字节就是内嵌 IPv4
        if (substr($binary, 0, 10) !== str_repeat("\0", 10) || substr($binary, 10, 2) !== "\xff\xff") {
            return null;
        }

        $v4 = substr($binary, 12, 4);

        return sprintf('%d.%d.%d.%d', ord($v4[0]), ord($v4[1]), ord($v4[2]), ord($v4[3]));
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr, 2);

        $ipBinary = @inet_pton($ip);
        $networkBinary = @inet_pton($network);

        // 地址族不同（v4 对 v6 段）直接不匹配
        if (! is_string($ipBinary) || ! is_string($networkBinary) || strlen($ipBinary) !== strlen($networkBinary)) {
            return false;
        }

        $prefix = (int) $bits;
        $wholeBytes = intdiv($prefix, 8);
        $restBits = $prefix % 8;

        if ($wholeBytes > 0 && substr($ipBinary, 0, $wholeBytes) !== substr($networkBinary, 0, $wholeBytes)) {
            return false;
        }

        if ($restBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $restBits)) & 0xFF;

        return (ord($ipBinary[$wholeBytes]) & $mask) === (ord($networkBinary[$wholeBytes]) & $mask);
    }

    /**
     * @throws BusinessException
     */
    private static function reject(): never
    {
        throw new BusinessException(self::ERROR_MESSAGE, self::ERROR_CODE);
    }
}
