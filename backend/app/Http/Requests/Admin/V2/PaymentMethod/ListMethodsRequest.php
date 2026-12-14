<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\PaymentMethod;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

/**
 * 支付方式展示目录是短列表（通常 2～5 条），不分页。
 */
class ListMethodsRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'page' => ['prohibited'],
            'page_size' => ['prohibited'],
            'pageSize' => ['prohibited'],
            'per_page' => ['prohibited'],
        ];
    }
}
