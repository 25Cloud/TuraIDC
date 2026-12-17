<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\TaxInvoice;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class IssueTaxInvoiceRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tax_invoice_no' => ['required', 'string', 'max:50'],
            // 发票代码纸质票才有，电子票可空
            'invoice_code' => ['nullable', 'string', 'max:50'],
            // 电子发票文件路径（先走既有上传接口拿到路径，再提交这里）
            'file_path' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tax_invoice_no' => '发票号码',
            'invoice_code' => '发票代码',
            'file_path' => '发票文件',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tax_invoice_no.required' => '请填写发票号码',
        ];
    }
}
