<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Supplier;
use App\Models\SupplierPluginBinding;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 供应商上游地址解析：以插件绑定为准，api_url 仅作老库兜底。
 *
 * 线上事故：新版把连接信息迁到 supplier_plugin_bindings，suppliers 表连 api_url
 * 这一列都没有了；只读 $supplier->api_url 会永远拿到空串，导致配置项、执行对接、
 * 下单等所有拼上游 URL 的路径都报「供应商接口地址未配置」。
 */
class SupplierUpstreamBaseUrlTest extends TestCase
{
    #[Test]
    public function prefers_plugin_binding_base_url(): void
    {
        $supplier = new Supplier;
        $supplier->setAttribute('api_url', 'https://legacy.example.test');

        $binding = new SupplierPluginBinding;
        $binding->setAttribute('base_url', 'https://new.example.test/');

        $supplier->setRelation('pluginBindings', new Collection([$binding]));

        $this->assertSame('https://new.example.test/', $supplier->upstreamBaseUrl());
    }

    #[Test]
    public function falls_back_to_api_url_when_binding_has_no_base_url(): void
    {
        $supplier = new Supplier;
        $supplier->setAttribute('api_url', 'https://legacy.example.test');

        $supplier->setRelation('pluginBindings', new Collection);

        $this->assertSame('https://legacy.example.test', $supplier->upstreamBaseUrl());
    }

    #[Test]
    public function returns_empty_string_when_nothing_configured(): void
    {
        $supplier = new Supplier;
        $supplier->setRelation('pluginBindings', new Collection);

        $this->assertSame('', $supplier->upstreamBaseUrl());
    }
}
