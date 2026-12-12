<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins;

use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfProductTypeMapper;

/**
 * 上游商品类型 → 是否支持自动拉取配置项。
 *
 * 线上背景：ZX 供应商的虚拟主机（hostingaccount）基础月价为 0，
 * 价格全在配置项里；此前这类商品被判定为「不支持拉取配置项」，
 * 既导入不进来，前台也只能显示 ¥0.00。
 */
class ZjmfProductTypeMapperTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 插件类不在 composer autoload 里，必须先由插件装载器注册
        app(PluginFileLoader::class)->ensureLoaded(
            app(PluginScanner::class)->requireManifest('upstream', 'zjmf_finance')
        );
    }

    private function mapper(): ZjmfProductTypeMapper
    {
        return new ZjmfProductTypeMapper;
    }

    #[Test]
    public function hosting_account_products_support_config_pull(): void
    {
        $this->assertTrue($this->mapper()->supportsCloudTemplate(['type' => 'hostingaccount']));
        // 大小写与空白由上游数据决定，不能被它们影响
        $this->assertTrue($this->mapper()->supportsCloudTemplate(['type' => ' HostingAccount ']));
    }

    #[Test]
    public function cloud_products_keep_support(): void
    {
        foreach (['dcimcloud', 'cloud', 'vps'] as $type) {
            $this->assertTrue($this->mapper()->supportsCloudTemplate(['type' => $type]), $type);
        }
    }

    #[Test]
    public function unrelated_types_stay_unsupported(): void
    {
        foreach (['server', 'other', ''] as $type) {
            $this->assertFalse($this->mapper()->supportsCloudTemplate(['type' => $type]), $type);
        }
    }

    #[Test]
    public function hosting_account_label_is_readable(): void
    {
        $this->assertSame('虚拟主机', $this->mapper()->label('hostingaccount'));
        $this->assertSame('云服务器', $this->mapper()->label('dcimcloud'));
        // 未知类型原样返回，不要吞成空字符串
        $this->assertSame('unknown_type', $this->mapper()->label('unknown_type'));
    }
}
