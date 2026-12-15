<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TaxInvoice;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;
use App\Models\InvoiceTitle;

class StoreInvoiceTitleRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            'title_type' => ['required', 'string', 'in:personal,company'],
            'company_name' => ['required', 'string', 'max:150'],
            // 税号格式：18 位统一社会信用代码（数字 + 大写字母，不含 I/O/S/V/Z）
            // 用 nullable + 条件必填而不是直接 required：个人抬头不需要税号，
            // 强制必填会让个人用户无法保存。
            'tax_no' => [
                'nullable',
                'string',
                'max:50',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $type = (string) $this->input('title_type', '');
                    $trimmed = trim((string) $value);

                    if ($type === InvoiceTitle::TYPE_COMPANY && $trimmed === '') {
                        $fail('企业抬头必须填写纳税人识别号');

                        return;
                    }

                    if ($trimmed !== '' && ! preg_match('/^[0-9A-HJ-NPQRTUWXY]{15,20}$/i', $trimmed)) {
                        $fail('纳税人识别号格式不正确，应为 15-20 位数字或大写字母');
                    }
                },
            ],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account' => ['nullable', 'string', 'max:50'],
            'registered_address' => ['nullable', 'string', 'max:200'],
            'registered_phone' => ['nullable', 'string', 'max:30'],
            'receiver_email' => ['nullable', 'email', 'max:150'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title_type' => '抬头类型',
            'company_name' => '单位名称',
            'tax_no' => '纳税人识别号',
            'bank_name' => '开户银行',
            'bank_account' => '银行账号',
            'registered_address' => '注册地址',
            'registered_phone' => '注册电话',
            'receiver_email' => '接收邮箱',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title_type.required' => '请选择抬头类型',
            'title_type.in' => '抬头类型不正确',
            'company_name.required' => '请填写单位名称',
            'receiver_email.email' => '接收邮箱格式不正确',
        ];
    }
}
