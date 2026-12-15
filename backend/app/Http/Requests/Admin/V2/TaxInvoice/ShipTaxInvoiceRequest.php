<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\TaxInvoice;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class ShipTaxInvoiceRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'express_company' => ['required', 'string', 'max:50'],
            'express_no' => ['required', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'express_company' => '快递公司',
            'express_no' => '快递单号',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'express_company.required' => '请填写快递公司',
            'express_no.required' => '请填写快递单号',
        ];
    }
}
