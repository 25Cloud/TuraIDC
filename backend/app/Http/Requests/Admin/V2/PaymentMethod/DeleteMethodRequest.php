<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\PaymentMethod;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class DeleteMethodRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'paymentMethod' => ['required', 'string', 'max:32'],
            'page' => ['prohibited'],
            'page_size' => ['prohibited'],
            'pageSize' => ['prohibited'],
            'per_page' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return array_merge(parent::validationData(), [
            'paymentMethod' => $this->route('paymentMethod'),
        ]);
    }
}
