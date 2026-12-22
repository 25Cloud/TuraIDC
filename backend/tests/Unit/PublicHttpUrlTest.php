<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\BusinessException;
use App\Support\PublicHttpUrl;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 下游回推地址 SSRF 防线。
 *
 * 全部用注入的 $resolver 覆盖域名解析，用例里不查真实 DNS——否则测试结果会随
 * 网络与 DNS 状态漂移。
 */
class PublicHttpUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 逃生口默认关闭，避免宿主 .env 里配过白名单时用例被静默放行
        Config::set('services.zjmf_upstream.downstream_allowed_hosts', '');
    }

    /**
     * 生产库里出现过的探测地址，加上其它必拒的段。
     *
     * @return array<string, array{0: string}>
     */
    public static function blockedLiteralProvider(): array
    {
        return [
            'loopback with port' => ['http://127.0.0.1:1'],
            'private 10/8 with port' => ['http://10.255.255.1:81'],
            'private 192.168/16' => ['http://192.168.1.10'],
            'link-local metadata' => ['http://169.254.169.254'],
            'ipv6 loopback' => ['http://[::1]'],
            'ipv4-mapped ipv6 private' => ['http://[::ffff:10.0.0.1]'],
            'documentation range with fragment' => ['http://203.0.113.1:81#'],
            'cgnat range' => ['http://100.64.0.1'],
        ];
    }

    #[Test]
    #[DataProvider('blockedLiteralProvider')]
    public function rejects_loopback_private_and_reserved_ip_literals(string $url): void
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('不允许指向内网、回环或保留地址');

        PublicHttpUrl::assertPublicTarget($url, $this->neverCalledResolver());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blockedSchemeProvider(): array
    {
        return [
            'ftp' => ['ftp://downstream.example.test'],
            'file' => ['file:///etc/passwd'],
            'missing scheme' => ['downstream.example.test/api/host/sync'],
            'scheme only' => ['http://'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('blockedSchemeProvider')]
    public function rejects_non_http_scheme_and_missing_host(string $url): void
    {
        $this->expectException(BusinessException::class);

        PublicHttpUrl::assertPublicTarget($url, $this->neverCalledResolver());
    }

    #[Test]
    public function rejects_hostname_resolving_to_private_address(): void
    {
        // 字符串层面完全合法，只有解析后才知道指向内网——这正是必须解析的原因
        $this->expectException(BusinessException::class);

        PublicHttpUrl::assertPublicTarget(
            'https://downstream.example.test/api/host/sync',
            static fn (string $host): array => ['10.0.0.5'],
        );
    }

    #[Test]
    public function rejects_hostname_when_resolution_is_empty(): void
    {
        // 解析不出 IP 等于无法确认归属，按不可用处理
        $this->expectException(BusinessException::class);

        PublicHttpUrl::assertPublicTarget(
            'https://downstream.example.test',
            static fn (string $host): array => [],
        );
    }

    #[Test]
    public function rejects_hostname_when_any_resolved_address_is_reserved(): void
    {
        // 多记录场景：一条公网一条文档段，整体拒绝（DNS 轮换可被用来绕过）
        $this->expectException(BusinessException::class);

        PublicHttpUrl::assertPublicTarget(
            'https://downstream.example.test',
            static fn (string $host): array => ['93.184.216.34', '203.0.113.1'],
        );
    }

    #[Test]
    public function rejects_resolver_returning_non_ip_value(): void
    {
        $this->expectException(BusinessException::class);

        PublicHttpUrl::assertPublicTarget(
            'https://downstream.example.test',
            static fn (string $host): array => ['not-an-ip'],
        );
    }

    #[Test]
    public function accepts_hostname_resolving_to_public_address(): void
    {
        $host = PublicHttpUrl::assertPublicTarget(
            'https://downstream.example.test/api/host/sync',
            static fn (string $host): array => ['93.184.216.34'],
        );

        $this->assertSame('downstream.example.test', $host);
    }

    #[Test]
    public function accepts_public_ip_literal_without_resolving(): void
    {
        $host = PublicHttpUrl::assertPublicTarget('http://93.184.216.34:8080/x', $this->neverCalledResolver());

        $this->assertSame('93.184.216.34', $host);
    }

    #[Test]
    public function normalizes_host_for_callers(): void
    {
        // 大小写与根域尾点归一，便于调用方按 host 写日志
        $this->assertSame(
            'downstream.example.test',
            PublicHttpUrl::assertPublicTarget(
                'https://Downstream.Example.Test./api/host/sync',
                static fn (string $host): array => ['93.184.216.34'],
            )
        );
    }

    #[Test]
    public function reports_business_exception_code_and_message(): void
    {
        try {
            PublicHttpUrl::assertPublicTarget('http://127.0.0.1:1', $this->neverCalledResolver());
            $this->fail('内网地址必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
            $this->assertSame('下游回推地址不可用：不允许指向内网、回环或保留地址', $exception->getMessage());
        }
    }

    #[Test]
    public function allowed_hosts_config_lets_exact_and_wildcard_matches_through(): void
    {
        Config::set(
            'services.zjmf_upstream.downstream_allowed_hosts',
            'intra.example.test, *.corp.test'
        );

        $private = static fn (string $host): array => ['10.0.0.5'];

        // 精确命中（大小写不敏感）
        $this->assertSame('intra.example.test', PublicHttpUrl::assertPublicTarget(
            'http://INTRA.example.test:8080',
            $private,
        ));

        // 通配符只匹配子域
        $this->assertSame('push.corp.test', PublicHttpUrl::assertPublicTarget(
            'http://push.corp.test/api/host/sync',
            $private,
        ));
    }

    #[Test]
    public function wildcard_allowed_host_does_not_cover_apex_or_lookalike_domains(): void
    {
        Config::set('services.zjmf_upstream.downstream_allowed_hosts', '*.corp.test');

        $private = static fn (string $host): array => ['10.0.0.5'];

        foreach (['http://corp.test', 'http://notcorp.test'] as $url) {
            try {
                PublicHttpUrl::assertPublicTarget($url, $private);
                $this->fail('未命中白名单的私网地址必须被拒绝：'.$url);
            } catch (BusinessException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * 拒绝路径上解析器根本不该被调用（字面 IP / 协议不合格时不必查 DNS）。
     */
    private function neverCalledResolver(): callable
    {
        return static function (string $host): array {
            throw new \RuntimeException('此用例不应触发域名解析：'.$host);
        };
    }
}
