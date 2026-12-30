<?php

declare(strict_types=1);

namespace App\Http\Requests\Open\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * 开放接口商品目录只读请求的公共约束：只接受文档列明的查询键。
 *
 * 目录/报价类 GET 端点不接受请求体，忽略未知查询参数会让调用方误以为
 * 某个配置或筛选条件已经生效；这里与既有扩展接口一致，直接 422 拒绝。
 */
abstract class OpenCatalogReadRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    abstract public function rules(): array;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return list<string>
     */
    protected function allowedQueryKeys(): array
    {
        return array_keys($this->rules());
    }

    public function validationData(): array
    {
        $input = $this->query->all();
        $unknown = array_diff_key($input, array_flip($this->allowedQueryKeys()));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'query' => '包含不支持的查询参数：'.implode('、', array_map('strval', array_keys($unknown))),
            ]);
        }

        return $input;
    }
}
