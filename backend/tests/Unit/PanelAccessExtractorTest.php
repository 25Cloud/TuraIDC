<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\PanelAccessExtractor;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 面板登录信息解析。
 *
 * 智简魔方协议里面板地址/账号/密码的标准位置是 `/host/header` 的
 * `module_client_main_area`（[{name, value}] 二元组），而本系统此前只认
 * config_option 的 name/sub_name 结构，把这块数据整段漏掉了——虚拟主机与 CDN
 * 的「面板登录」卡片因此长期拿不到数据。这组用例守住新加的二元组通道。
 */
class PanelAccessExtractorTest extends TestCase
{
    #[Test]
    public function from_label_value_rows_extracts_panel_credentials(): void
    {
        $panel = PanelAccessExtractor::fromLabelValueRows([
            ['name' => '面板地址', 'value' => 'https://panel.example.com:8888/user/'],
            // 「用户名」不是严格标签：CDN 的 username 往往是控制台 uid，不能当面板账号
            ['name' => '用户名', 'value' => 'should-be-ignored'],
            ['name' => '面板用户名', 'value' => 'paneluser'],
            ['name' => '面板密码', 'value' => 'secret123'],
            ['name' => '端口', 'value' => '8888'],
        ]);

        $this->assertSame('https://panel.example.com:8888/user/', $panel['panel_url']);
        $this->assertSame('paneluser', $panel['panel_username']);
        $this->assertSame('secret123', $panel['panel_password']);
        $this->assertSame('main_area', $panel['panel_source']);
    }

    #[Test]
    public function from_label_value_rows_returns_empty_without_strict_labels(): void
    {
        $panel = PanelAccessExtractor::fromLabelValueRows([
            ['name' => '用户名', 'value' => 'user123'],
            ['name' => '端口', 'value' => '8888'],
        ]);

        $this->assertSame('', $panel['panel_url']);
        $this->assertSame('', $panel['panel_username']);
        $this->assertSame('', $panel['panel_password']);
        $this->assertSame('', $panel['panel_source']);
    }

    #[Test]
    public function from_label_value_rows_ignores_non_url_address_rows(): void
    {
        $panel = PanelAccessExtractor::fromLabelValueRows([
            // 面板地址写的不是 URL（例如上游只给了主机名）时不能当链接下发
            ['name' => '面板地址', 'value' => 'hkcn2.example'],
        ]);

        $this->assertSame('', $panel['panel_url']);
    }

    #[Test]
    public function extract_prefers_host_field_over_main_area(): void
    {
        $panel = PanelAccessExtractor::extract(
            [],
            ['panel_url' => 'https://host-field.example.com'],
            [],
            [['name' => '面板地址', 'value' => 'https://main-area.example.com']]
        );

        $this->assertSame('https://host-field.example.com', $panel['panel_url']);
        $this->assertSame('host_field', $panel['panel_source']);
    }

    #[Test]
    public function extract_falls_back_to_main_area_when_host_data_is_empty(): void
    {
        $panel = PanelAccessExtractor::extract(
            [],
            [],
            [],
            [
                ['name' => '面板地址', 'value' => 'https://main-area.example.com'],
                ['name' => '面板用户名', 'value' => 'u1'],
                ['name' => '面板密码', 'value' => 'p1'],
            ]
        );

        $this->assertSame('https://main-area.example.com', $panel['panel_url']);
        $this->assertSame('u1', $panel['panel_username']);
        $this->assertSame('p1', $panel['panel_password']);
        $this->assertSame('main_area', $panel['panel_source']);
    }

    #[Test]
    public function lecdn_panel_domains_are_recognized_as_cdn_type(): void
    {
        // LeCDN（NM 供应商）面板域名常见 lecdn.cn / heicdn.cn。以前只靠
        // 'cdn' 子串兜底，自建面板域名不含 cdn 时会漏判。
        $method = new \ReflectionMethod(PanelAccessExtractor::class, 'resolvePanelType');
        $method->setAccessible(true);

        $panelOf = fn (string $url): array => ['panel_url' => $url, 'panel_username' => ''];

        $this->assertSame('cdn', $method->invoke(null, $panelOf('https://www.lecdn.cn/#/auth-redirect?action=jwt_login')));
        $this->assertSame('cdn', $method->invoke(null, $panelOf('https://www.heicdn.cn/#/auth-redirect?action=jwt_login')));
        $this->assertSame('cdn', $method->invoke(null, $panelOf('https://panel.cdnfly.example.com/')));
    }
}
