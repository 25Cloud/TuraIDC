<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * 临时诊断：CI 冒烟测试报告 OAuth 两条路由 500，本地无库无法复现。
 * 这个用例用 dump 把状态码与完整响应体打进测试输出，定位后立即删除。
 */
class OAuthProvidersDebugTest extends TestCase
{
    public function test_debug_oauth_providers_response(): void
    {
        $response = $this->getJson('/api/v2/client/auth/social/oauth/providers');

        dump('STATUS: '.$response->getStatusCode());
        dump('BODY-HEAD: '.substr($response->getContent(), 0, 4000));
        dump('BODY-EXCEPTION-SEARCH: '.(str_contains($response->getContent(), 'exception')
            ? substr($response->getContent(), max(0, strpos($response->getContent(), 'exception') - 200), 800)
            : '(响应体不含 exception 字样)'));

        $this->assertTrue(true);
    }
}
