<?php

declare(strict_types=1);

namespace App\Http\Requests\Open\V2;

/**
 * 单件选购选项是纯路径参数端点，不接受任何查询键。
 */
class OpenProductOptionsRequest extends OpenCatalogReadRequest
{
    public function rules(): array
    {
        return [];
    }
}
