<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TaxInvoice;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;
use App\Models\InvoiceTitle;

class UpdateInvoiceTitleRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            // 全部 sometimes：前端可能只改一个字段（例如只切换默认抬头），
            // 强制全量提交会让「设为默认」这类操作被迫重传所有信息。
            'title_type' => ['sometimes', 'string', 'in:personal,company'],
            'company_name' => ['sometimes', 'string', 'max:150'],
            'tax_no' => [
                'sometimes',
                'nullable',
                'string',
                'max:50',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $trimmed = trim((string) $value);

                    if ($trimmed !== '' && ! preg_match('/^[0-9A-HJ-NPQRTUWXY]{15,20}$/i', $trimmed)) {
                        $fail('纳税人识别号格式不正确，应为 15-20 位数字或大写字母');
                    }
                },
            ],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'bank_account' => ['sometimes', 'nullable', 'string', 'max:50'],
            'registered_address' => ['sometimes', 'nullable', 'string', 'max:200'],
            'registered_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'receiver_email' => ['sometimes', 'nullable', 'email', 'max:150'],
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
     * 修改时也要校验「企业抬头必须有税号」。
     *
     * 单靠字段规则做不到：用户可能把类型从个人改成企业但不传税号，
     * 此时 tax_no 规则是 sometimes，不会触发必填校验。
     */
    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator): void {
            $type = (string) $this->input('title_type', '');
            if ($type !== InvoiceTitle::TYPE_COMPANY) {
                return;
            }

            $taxNo = trim((string) $this->input('tax_no', ''));

            // 只在本次真的提交了 tax_no 时才校验（未提交表示沿用旧值）
            if ($this->has('tax_no') && $taxNo === '') {
                $validator->errors()->add('tax_no', '企业抬头必须填写纳税人识别号');
            }
        });
    }
}
