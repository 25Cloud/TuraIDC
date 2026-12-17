<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\EnterpriseVerification;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

class SubmitEnterpriseVerificationRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'max:150'],
            // 统一社会信用代码固定 18 位，字符集排除 I/O/S/V/Z（避免与 1/0/5/U/2 混淆）。
            // 用正则而不是纯长度校验：错一位的代码在税务系统里查不到，
            // 让用户在提交时就被拦住，比审核时才发现要好。
            'credit_code' => ['required', 'string', 'regex:/^[0-9A-HJ-NPQRTUWXY]{18}$/'],
            'legal_person' => ['required', 'string', 'max:50'],
            // 身份证号：15 位老证或 18 位新证，末位可为 X
            'legal_person_id' => ['required', 'string', 'regex:/^(\d{15}|\d{17}[\dXx])$/'],
            'contact_name' => ['nullable', 'string', 'max:50'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            // 执照图片：先走既有上传接口拿到路径再提交，这里只校验路径格式
            'license_path' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'company_name' => '企业名称',
            'credit_code' => '统一社会信用代码',
            'legal_person' => '法定代表人姓名',
            'legal_person_id' => '法定代表人身份证号',
            'contact_name' => '联系人',
            'contact_phone' => '联系电话',
            'license_path' => '营业执照',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_name.required' => '请填写企业名称',
            'credit_code.required' => '请填写统一社会信用代码',
            'credit_code.regex' => '统一社会信用代码应为 18 位数字或大写字母（不含 I、O、S、V、Z）',
            'legal_person.required' => '请填写法定代表人姓名',
            'legal_person_id.required' => '请填写法定代表人身份证号',
            'legal_person_id.regex' => '身份证号格式不正确',
        ];
    }

    /**
     * 统一转大写：用户粘贴的信用代码常带小写，转大写后再落库与比对，
     * 否则同一代码大小写不同会被当成两个企业。
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'credit_code' => strtoupper(trim((string) $this->input('credit_code', ''))),
            'legal_person_id' => strtoupper(trim((string) $this->input('legal_person_id', ''))),
        ]);
    }
}
