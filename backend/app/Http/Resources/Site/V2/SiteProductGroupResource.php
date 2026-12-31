<?php

declare(strict_types=1);

namespace App\Http\Resources\Site\V2;

use App\Constants\ProductType;
use App\Models\FirstProductGroup;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Support\ProductGroupHierarchyFields;
use App\Support\ProductGroupIcon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class SiteProductGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $level = $this->level();
        $firstGroup = $this->firstGroup();
        $secondGroup = $this->secondGroup();
        $thirdGroup = $this->thirdGroup();
        $firstGroupCode = (string) ($firstGroup?->code ?? '');
        $productType = ProductType::businessValueForFirstGroup($firstGroup, $firstGroupCode);
        $directProductCount = (int) ($this->resource->direct_products_count ?? 0);
        $childProductCount = (int) ($this->resource->child_products_count ?? 0);
        $productCount = (int) ($this->resource->product_count ?? $this->resource->products_count ?? ($directProductCount + $childProductCount));
        $groupPath = ProductGroupHierarchyFields::path($firstGroup, $secondGroup, $thirdGroup);

        return [
            'id' => (int) $this->resource->id,
            'parent_id' => $this->parentId(),
            'product_type' => $productType,
            'product_type_id' => $firstGroup?->id ? (int) $firstGroup->id : ProductType::routeIdOf($firstGroupCode),
            'product_type_label' => ProductType::businessLabelOf($productType),
            'first_product_group_id' => $firstGroup?->id ? (int) $firstGroup->id : null,
            'first_product_group_code' => $firstGroupCode,
            // 前台地址用的类型段：/products/{slug}/...
            'first_product_group_slug' => trim((string) ($firstGroup?->slug ?? '')) !== ''
                ? (string) $firstGroup->slug
                : (Str::slug($firstGroupCode) ?: $firstGroupCode),
            'first_product_group_name' => $firstGroup?->name,
            // 一级分组图标：image 模式为可访问绝对地址，icon_resolved 已按优先级解析
            ...ProductGroupIcon::payload($firstGroup, true),
            'second_product_group_id' => $secondGroup?->id ? (int) $secondGroup->id : null,
            'second_product_group_name' => $secondGroup?->name,
            'second_product_group_parent_id' => $secondGroup?->first_product_group_id ? (int) $secondGroup->first_product_group_id : null,
            'second_product_group_parent_name' => $firstGroup?->name,
            'third_product_group_id' => $thirdGroup?->id ? (int) $thirdGroup->id : null,
            'third_product_group_name' => $thirdGroup?->name,
            'effective_product_group_id' => (int) $this->resource->id,
            'effective_product_group_level' => $level,
            'group_level_label' => ProductGroupHierarchyFields::levelLabel($level),
            'group_path' => $groupPath,
            'group_path_text' => ProductGroupHierarchyFields::pathText($groupPath),
            'service_type_code' => $productType,
            'name' => (string) ($this->resource->name ?? ''),
            'slogan' => (string) ($this->resource->description ?? ''),
            'slug' => (string) ($this->resource->slug ?? ''),
            'children_count' => (int) ($this->resource->children_count ?? 0),
            'direct_product_count' => $directProductCount,
            'product_count' => $productCount,
            ...($this->resource->purchase_lines ? ['purchase_lines' => $this->resource->purchase_lines] : []),
        ];
    }

    private function level(): int
    {
        return match (true) {
            $this->resource instanceof FirstProductGroup => 1,
            $this->resource instanceof SecondProductGroup => 2,
            $this->resource instanceof ThirdProductGroup => 3,
            default => 0,
        };
    }

    private function parentId(): ?int
    {
        return match (true) {
            $this->resource instanceof SecondProductGroup => (int) $this->resource->first_product_group_id,
            $this->resource instanceof ThirdProductGroup => (int) $this->resource->second_product_group_id,
            default => null,
        };
    }

    private function firstGroup(): ?FirstProductGroup
    {
        if ($this->resource instanceof FirstProductGroup) {
            return $this->resource;
        }

        if ($this->resource instanceof SecondProductGroup) {
            return $this->resource->relationLoaded('firstProductGroup') ? $this->resource->firstProductGroup : null;
        }

        $secondGroup = $this->secondGroup();

        return $secondGroup?->relationLoaded('firstProductGroup') ? $secondGroup->firstProductGroup : null;
    }

    private function secondGroup(): ?SecondProductGroup
    {
        if ($this->resource instanceof SecondProductGroup) {
            return $this->resource;
        }

        if ($this->resource instanceof ThirdProductGroup) {
            return $this->resource->relationLoaded('secondProductGroup') ? $this->resource->secondProductGroup : null;
        }

        return null;
    }

    private function thirdGroup(): ?ThirdProductGroup
    {
        return $this->resource instanceof ThirdProductGroup ? $this->resource : null;
    }
}
