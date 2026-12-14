<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ProductConfigOptionPresenter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 配置项展示单位的兜底口径。
 *
 * 魔方财务把单位存为配置项 unit（后台「高级设置 → 选项尾缀文本」），该输入
 * 只在高级设置里出现，绝大多数商品没填 —— 上游购物车模板与后台预览都在
 * unit 为空时按 option_type 硬编码兜底（4/15→个、7/16→核、9/17→GB、
 * 11/18→Mbps、14/19→GB）。呈现层必须同一口径，否则官网弹性配置的滑块、
 * 摘要与订单快照里「每月流量 100」这类数量值全部没有单位。
 */
class ProductConfigOptionUnitTest extends TestCase
{
    #[Test]
    public function missing_unit_falls_back_to_default_by_quantity_type(): void
    {
        $items = ProductConfigOptionPresenter::present([
            // 魔方弹性虚拟主机「每月流量」同款：option_type=9（MemQuantity）
            ['id' => 1, 'field' => 'quotaflow', 'option_type' => 9, 'option_mode' => 'range', 'name' => '每月流量', 'qty_minimum' => 10, 'qty_maximum' => 500, 'sub' => []],
            ['id' => 2, 'field' => 'ip_num', 'option_type' => 15, 'option_mode' => 'range', 'name' => 'IP数量', 'qty_minimum' => 1, 'qty_maximum' => 8, 'sub' => []],
            ['id' => 3, 'field' => 'bw', 'option_type' => 11, 'option_mode' => 'range', 'name' => '带宽', 'qty_minimum' => 5, 'qty_maximum' => 100, 'sub' => []],
            ['id' => 4, 'field' => 'system_disk_size', 'option_type' => 19, 'option_mode' => 'range', 'name' => '数据盘', 'qty_minimum' => 20, 'qty_maximum' => 500, 'sub' => []],
            ['id' => 5, 'field' => 'cpu', 'option_type' => 7, 'option_mode' => 'range', 'name' => 'CPU', 'qty_minimum' => 2, 'qty_maximum' => 32, 'sub' => []],
        ]);

        $byId = collect($items)->keyBy('id')->all();

        $this->assertSame('GB', $byId[1]['unit'], '数量型缺单位必须按 option_type 兜底为 GB');
        $this->assertSame('个', $byId[2]['unit']);
        $this->assertSame('Mbps', $byId[3]['unit']);
        $this->assertSame('GB', $byId[4]['unit']);
        $this->assertSame('核', $byId[5]['unit']);
    }

    #[Test]
    public function explicit_unit_wins_over_type_default(): void
    {
        $items = ProductConfigOptionPresenter::present([
            // 上游确实填过单位的（流量用 TB、磁盘用 G）必须原样保留
            ['id' => 1, 'field' => 'flow', 'option_type' => 15, 'option_mode' => 'range', 'name' => '月流量', 'qty_minimum' => 1, 'qty_maximum' => 10, 'unit' => 'TB', 'sub' => []],
            ['id' => 2, 'field' => 'disk', 'option_type' => 19, 'option_mode' => 'range', 'name' => '数据盘', 'qty_minimum' => 20, 'qty_maximum' => 500, 'suffix_text' => 'G', 'sub' => []],
        ]);

        $byId = collect($items)->keyBy('id')->all();

        $this->assertSame('TB', $byId[1]['unit']);
        $this->assertSame('G', $byId[2]['unit'], 'suffix_text 与 unit 等价，显式值优先于类型默认');
    }

    #[Test]
    public function non_quantity_types_get_no_unit_fallback(): void
    {
        $items = ProductConfigOptionPresenter::present([
            // 单选/下拉型的单位已经写在子项文案里（「2核」「8G」「100Mbps」），
            // 再按类型拼一次会重复；区域/系统更没有单位概念。
            ['id' => 1, 'field' => 'cpu', 'option_type' => 6, 'name' => 'CPU', 'sub' => []],
            ['id' => 2, 'field' => 'area', 'option_type' => 12, 'name' => '区域', 'sub' => []],
            ['id' => 3, 'field' => 'os', 'option_type' => 5, 'name' => '操作系统', 'sub' => []],
        ]);

        foreach ($items as $item) {
            $this->assertSame('', $item['unit'], "非数量型 option_type={$item['option_type']} 不得兜底单位");
        }
    }
}
