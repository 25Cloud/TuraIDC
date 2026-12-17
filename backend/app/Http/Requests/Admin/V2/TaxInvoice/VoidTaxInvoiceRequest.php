<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\TaxInvoice;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class VoidTaxInvoiceRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'reason' => '作废原因',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => '请填写作废原因',
        ];
    }
}
