<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\TaxInvoice;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class RejectTaxInvoiceApplicationRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // 必填：驳回必须说明原因，否则用户看到「已驳回」却不知道该怎么改，
            // 只能反复提交同一份被拒材料。
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'reason' => '驳回原因',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => '请填写驳回原因',
        ];
    }
}
