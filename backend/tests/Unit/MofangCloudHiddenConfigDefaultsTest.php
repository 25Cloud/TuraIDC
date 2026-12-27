<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\MofangCloudAdapter;

/**
 * 旧魔方财务用「隐藏配置项」把节点等上游参数写死在商品上，下单页不展示、不提交，
 * 开通时必须由适配器补进去，否则上游报「节点/区域/节点分组/IP分组/指定IP必须选择其中一个」。
 */
final class MofangCloudHiddenConfigDefaultsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 插件命名空间不在 composer autoload 里；适配器依赖同目录下的其它类，按依赖顺序加载
        $dir = dirname(__DIR__, 2).'/plugins/servers/mofang_cloud/lib';
        foreach ([
            'CloudApiMode.php', 'CloudApiException.php', 'CloudCredentials.php', 'CloudApiClient.php',
            'CloudOperations.php', 'LegacyCloudClient.php', 'LegacyCloudOperations.php',
            'DcimsCloudClient.php', 'DcimsCloudOperations.php', 'CloudCredentialsResolver.php',
            'CloudClientFactory.php', 'MofangCloudAdapter.php',
        ] as $file) {
            require_once $dir.'/'.$file;
        }
    }

    public function test_hidden_single_value_group_becomes_default(): void
    {
        $defaults = MofangCloudAdapter::hiddenFixedConfigDefaults([
            [
                'field' => 'node', 'submit_field' => 'node', 'hidden' => true,
                'sub_items' => [['value' => '7', 'hidden' => 0, 'option_name' => 'CN^西安挂机宝^一区']],
            ],
            [
                'field' => 'cpu', 'submit_field' => 'cpu', 'hidden' => false,
                'sub_items' => [['value' => '2', 'hidden' => 0]],
            ],
        ]);

        $this->assertSame(['node' => '7'], $defaults);
    }

    public function test_ambiguous_or_empty_hidden_groups_are_skipped(): void
    {
        $defaults = MofangCloudAdapter::hiddenFixedConfigDefaults([
            // 多个候选值：不能替用户选
            ['field' => 'area', 'hidden' => 1, 'sub_items' => [['value' => '1', 'hidden' => 0], ['value' => '2', 'hidden' => 0]]],
            // 唯一候选已被隐藏：等于没有候选
            ['field' => 'node_group', 'hidden' => 1, 'sub_items' => [['value' => '3', 'hidden' => 1]]],
            // 没有字段名 / 值为空
            ['hidden' => 1, 'sub_items' => [['value' => '9', 'hidden' => 0]]],
            ['field' => 'ip_group', 'hidden' => 1, 'sub_items' => [['value' => '', 'hidden' => 0]]],
        ]);

        $this->assertSame([], $defaults);
    }

    public function test_hidden_sub_items_are_ignored_when_picking_the_single_candidate(): void
    {
        $defaults = MofangCloudAdapter::hiddenFixedConfigDefaults([
            ['field' => 'node', 'hidden' => 1, 'sub_items' => [['value' => '5', 'hidden' => 1], ['value' => '7', 'hidden' => 0]]],
        ]);

        $this->assertSame(['node' => '7'], $defaults);
    }

    public function test_non_array_input_yields_no_defaults(): void
    {
        $this->assertSame([], MofangCloudAdapter::hiddenFixedConfigDefaults(null));
        $this->assertSame([], MofangCloudAdapter::hiddenFixedConfigDefaults('x'));
    }

    public function test_os_image_name_is_taken_from_the_selected_option_label(): void
    {
        $options = [
            ['field' => 'cpu', 'submit_field' => 'cpu', 'sub_items' => [['id' => 1, 'value' => '2', 'version' => 'X^wrong']]],
            ['field' => 'os', 'submit_field' => 'os', 'sub_items' => [
                ['id' => 6234872, 'value' => '6234872', 'version' => 'CentOS^CentOS-7.6.1810-x64', 'option_name' => 'CentOS^CentOS-7.6.1810-x64'],
                ['id' => 6234873, 'value' => '6234873', 'option_name' => 'CentOS^CentOS-8.1.1911-x64'],
                ['id' => 623, 'value' => '623', 'version' => '其他^fnos 转发5666端口'],
                ['id' => 6234999, 'value' => '6234999', 'version' => 'NoGroupImage'],
            ]],
        ];

        $this->assertSame('CentOS-7.6.1810-x64', MofangCloudAdapter::osImageName($options, '6234872'));
        // 没有 version 时退回 option_name
        $this->assertSame('CentOS-8.1.1911-x64', MofangCloudAdapter::osImageName($options, '6234873'));
        $this->assertSame('fnos 转发5666端口', MofangCloudAdapter::osImageName($options, '623'));
        // 没有分组前缀：整段就是镜像名
        $this->assertSame('NoGroupImage', MofangCloudAdapter::osImageName($options, '6234999'));
    }

    public function test_os_image_name_is_empty_when_selection_cannot_be_matched(): void
    {
        $options = [['field' => 'os', 'sub' => [['id' => 1, 'value' => '1', 'version' => 'A^B']]]];

        // 选中的值不在配置项里（比如 API 直接给了上游镜像 ID）：返回空，由调用方原样透传
        $this->assertSame('', MofangCloudAdapter::osImageName($options, '62'));
        $this->assertSame('', MofangCloudAdapter::osImageName($options, ''));
        $this->assertSame('', MofangCloudAdapter::osImageName(null, '1'));
        // cpu 等非系统分组即使值相同也不能误配
        $this->assertSame('', MofangCloudAdapter::osImageName([['field' => 'cpu', 'sub_items' => [['value' => '1', 'version' => 'A^B']]]], '1'));
    }
}
