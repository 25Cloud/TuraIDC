<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Product;
use App\Services\Provisioning\ProvisionService;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class ProvisionUpstreamConfigOptionMapTest extends TestCase
{
    public function test_generic_upstream_mapping_uses_unique_raw_field_fallback_and_skips_text_notice(): void
    {
        $product = $this->productWithDuplicateCpuField();

        $map = $this->map($product, [
            'cpu' => '1',
            'memory' => '1',
            'os' => '2',
            'ipv4num' => '2',
        ]);

        $this->assertSame([
            276032 => 472304,
            276033 => 472305,
            276075 => 472365,
            276077 => 472370,
        ], $map);
    }

    public function test_generic_upstream_mapping_does_not_copy_raw_field_default_to_two_real_options(): void
    {
        $product = (new Product)->forceFill([
            'config_options' => [
                [
                    'id' => 1001,
                    'field' => 'cpu',
                    'name' => 'vCPU',
                    'option_type' => 6,
                    'sub' => [
                        ['id' => 2001, 'option_name_first' => '1核', 'option_name' => '1核'],
                    ],
                ],
                [
                    'id' => 1002,
                    'field' => 'cpu',
                    'name' => '扩展核心',
                    'option_type' => 6,
                    'sub' => [
                        ['id' => 2002, 'option_name_first' => '1核', 'option_name' => '1核'],
                    ],
                ],
            ],
        ]);

        $this->assertSame([], $this->map($product, ['cpu' => '1']));
    }

    /**
     * @param  array<string, mixed>  $configSnapshot
     * @return array<int|string, mixed>
     */
    private function map(Product $product, array $configSnapshot): array
    {
        $service = (new ReflectionClass(ProvisionService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ProvisionService::class, 'buildUpstreamConfigOptionMap');
        $method->setAccessible(true);

        return $method->invoke($service, $product, $configSnapshot);
    }

    private function productWithDuplicateCpuField(): Product
    {
        return (new Product)->forceFill([
            'config_options' => [
                [
                    'id' => 276032,
                    'field' => 'cpu',
                    'name' => 'vCPU',
                    'option_type' => 6,
                    'sub' => [
                        ['id' => 472304, 'version' => '1核 vCPU', 'option_name_first' => '1核 vCPU', 'option_name' => '1核 vCPU'],
                    ],
                ],
                [
                    'id' => 276033,
                    'field' => 'memory',
                    'name' => '内存',
                    'option_type' => 8,
                    'sub' => [
                        ['id' => 472305, 'version' => '1G', 'option_name_first' => '1024', 'option_name' => '1G'],
                    ],
                ],
                [
                    'id' => 276075,
                    'field' => 'os',
                    'name' => '操作系统',
                    'option_type' => 5,
                    'sub' => [
                        ['id' => 472365, 'version' => 'Debian^Debian-12-x64', 'option_name_first' => '2', 'option_name' => 'Debian^Debian-12-x64'],
                    ],
                ],
                [
                    'id' => 276076,
                    'field' => 'cpu',
                    'name' => '流量说明',
                    'option_type' => 6,
                    'sub' => [
                        ['id' => 472368, 'version' => '购买后每30天清空已使用流量', 'option_name_first' => '购买后每30天清空已使用流量', 'option_name' => '购买后每30天清空已使用流量'],
                    ],
                ],
                [
                    'id' => 276077,
                    'field' => 'ipv4num',
                    'name' => '独立IP',
                    'option_type' => 6,
                    'sub' => [
                        ['id' => 472369, 'version' => '1 IPv4', 'option_name_first' => '1', 'option_name' => '1 IPv4'],
                        ['id' => 472370, 'version' => '2 IPv4', 'option_name_first' => '2', 'option_name' => '2 IPv4'],
                    ],
                ],
            ],
        ]);
    }
}
