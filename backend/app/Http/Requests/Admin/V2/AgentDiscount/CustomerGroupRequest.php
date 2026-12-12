<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\AgentDiscount;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class CustomerGroupRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'code' => ['required', 'string', 'max:30'],
            'status' => ['nullable', 'integer', 'in:0,1'],
            'default_discount_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // 默认客户组兜底「未指派用户 + 未登录访客」；是否默认是单选，由服务层保证唯一
            'is_default' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function payload(): array
    {
        return $this->safe()->only([
            'name', 'code', 'status', 'default_discount_rate', 'is_default', 'sort_order', 'remark',
        ]);
    }
}
