<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TaxInvoice;

use App\Constants\InvoiceKind;
use App\Http\Requests\Client\V2\Common\ClientFormRequest;
use Illuminate\Validation\Rule;

class ApplyTaxInvoiceRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            'invoice_title_id' => ['required', 'integer', 'min:1'],
            'invoice_kind' => ['required', 'string', Rule::in(array_keys(InvoiceKind::LABELS))],
            // 只校验「是数组且元素是正整数」，具体账单归属与状态在服务层校验。
            // 不在这里查库：FormRequest 里查库会绕开事务与行锁，挡不住并发。
            'invoice_ids' => ['required', 'array', 'min:1', 'max:100'],
            'invoice_ids.*' => ['integer', 'min:1'],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'invoice_title_id' => '发票抬头',
            'invoice_kind' => '发票类型',
            'invoice_ids' => '开票账单',
            'remark' => '备注',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'invoice_title_id.required' => '请选择发票抬头',
            'invoice_kind.required' => '请选择发票类型',
            'invoice_kind.in' => '发票类型不正确',
            'invoice_ids.required' => '请选择需要开票的账单',
            'invoice_ids.min' => '请至少选择一张账单',
            'invoice_ids.max' => '单次最多选择 100 张账单',
        ];
    }
}
