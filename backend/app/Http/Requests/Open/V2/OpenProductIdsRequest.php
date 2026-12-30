<?php

declare(strict_types=1);

namespace App\Http\Requests\Open\V2;

/**
 * 批量商品编号查询的公共规则：逗号分隔正整数，上限由子类声明。
 */
abstract class OpenProductIdsRequest extends OpenCatalogReadRequest
{
    abstract protected function maxIds(): int;

    public function rules(): array
    {
        $extra = max($this->maxIds() - 1, 0);
        $pattern = '/\A[1-9][0-9]{0,17}'
            .($extra > 0 ? '(?:,[1-9][0-9]{0,17}){0,'.$extra.'}' : '')
            .'\z/';

        return [
            'product_ids' => ['required', 'string', 'regex:'.$pattern],
        ];
    }
}
