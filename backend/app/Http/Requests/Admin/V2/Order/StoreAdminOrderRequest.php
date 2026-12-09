<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Order;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

class StoreAdminOrderRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'min:1'],
            'product_id' => ['required', 'integer', 'min:1'],
            'billing_cycle' => ['required', 'string', 'max:30'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1'],
            'config' => ['nullable', 'array', 'max:60'],
            'quote_token' => ['required', 'string', 'min:20', 'max:120'],
            'user_coupon_id' => ['nullable', 'integer', 'min:1'],
            /**
             * 下单后的动作：
             * - `invoice`（默认）只生成待支付账单，等客户自己付；
             * - `paid` 直接标记账单已支付并触发开通，用于线下已收款的场景。
             */
            'settle' => ['nullable', Rule::in(['invoice', 'paid'])],
            'remark' => ['nullable', 'string', 'max:255'],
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
