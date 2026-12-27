<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

class CouponProductIds implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || $value === []) {
            return;
        }

        // 分类勾选会展开为数千个商品。先校验编号再批量查库，避免逐项查询。
        $ids = [];
        foreach ($value as $id) {
            if ((! is_int($id) && ! is_string($id))
                || filter_var($id, FILTER_VALIDATE_INT) === false
                || (int) $id <= 0) {
                $fail('适用商品编号必须是正整数。');

                return;
            }
            $ids[(int) $id] = true;
        }

        // 与原有 exists:products,id 一致，保留历史关联，不因软删除让整张券无法编辑。
        if (DB::table('products')->whereIntegerInRaw('id', array_keys($ids))->count() !== count($ids)) {
            $fail('部分商品不存在，请刷新后重新选择。');
        }
    }
}
