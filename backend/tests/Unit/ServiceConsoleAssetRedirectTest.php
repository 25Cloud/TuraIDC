<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ClientServiceConsole\ServiceConsoleAssetService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * 服务控制台反代静态资源：重定向只能留在同一供应商主机。
 *
 * 审计观察：原来交给 PHP 自动跟跳转（follow_location=1），上游只要对某个资源
 * 回一次 302 到内网地址，请求就被带过去了。现在手动跟跳，每跳先过本方法校验。
 */
class ServiceConsoleAssetRedirectTest extends TestCase
{
    private function resolve(string $location, string $rootUrl = 'https://ww.example.cn/'): ?string
    {
        $method = new ReflectionMethod(ServiceConsoleAssetService::class, 'resolveSameHostRedirect');
        $method->setAccessible(true);

        return $method->invoke(new ServiceConsoleAssetService, $location, $rootUrl);
    }

    public function test_same_host_absolute_redirect_is_allowed(): void
    {
        $this->assertSame(
            'https://ww.example.cn/vendor/app.css?v=2',
            $this->resolve('https://ww.example.cn/vendor/app.css?v=2')
        );
    }

    public function test_root_relative_redirect_is_allowed(): void
    {
        $this->assertSame(
            'https://ww.example.cn/vendor/app.css',
            $this->resolve('/vendor/app.css')
        );
    }

    public function test_cross_host_redirect_is_rejected(): void
    {
        $this->assertNull($this->resolve('https://evil.example/steal'));
        $this->assertNull($this->resolve('http://ww.example.cn.evil.example/x'));
    }

    public function test_loopback_and_metadata_targets_are_rejected(): void
    {
        $this->assertNull($this->resolve('http://127.0.0.1/admin'));
        $this->assertNull($this->resolve('http://169.254.169.254/latest/meta-data/'));
    }

    public function test_non_http_scheme_and_protocol_relative_redirects_are_rejected(): void
    {
        $this->assertNull($this->resolve('file:///etc/passwd'));
        $this->assertNull($this->resolve('//evil.example/x'));
        $this->assertNull($this->resolve(''));
    }
}
