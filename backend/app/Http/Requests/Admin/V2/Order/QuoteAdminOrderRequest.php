<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Order;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class QuoteAdminOrderRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'min:1'],
            'billing_cycle' => ['required', 'string', 'max:30'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1'],
            'config' => ['nullable', 'array', 'max:60'],
            'config.*' => ['required', function ($attribute, $value, $fail) {
                if (is_array($value)) {
                    $fail('配置项不支持嵌套结构');

                    return;
                }
                if (is_string($value) && mb_strlen($value) > 128) {
                    $fail('配置项值长度不能超过128个字符');
                }
            }],
            'user_id' => ['required', 'integer', 'min:1'],
            'user_coupon_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['prohibited'],
            'page_size' => ['prohibited'],
            'pageSize' => ['prohibited'],
            'per_page' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return $this->validated();
    }
}
