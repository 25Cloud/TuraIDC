<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use App\Models\CustomerGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminCustomerGroupListItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // 显式取 $resource 并声明类型：JsonResource 的 $this->foo 走 __get，
        // 静态分析解析不到模型属性（会报 undefined property）；取资源本体则按模型类型解析。
        /** @var CustomerGroup $group */
        $group = $this->resource;

        return [
            'id' => (int) $group->id,
            'name' => (string) $group->name,
            'code' => (string) $group->code,
            'status' => (int) $group->status,
            'is_default' => (bool) $group->is_default,
            'default_discount_rate' => $group->default_discount_rate === null
                ? null
                : number_format((float) $group->default_discount_rate, 2, '.', ''),
            'sort_order' => (int) $group->sort_order,
            'remark' => $group->remark,
            'created_at' => $group->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $group->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
