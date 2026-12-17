<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\Team;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;
use App\Models\TeamMember;
use Illuminate\Validation\Rule;

class InviteMemberRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:150'],
            'role' => ['sometimes', 'string', Rule::in(array_keys(TeamMember::ROLE_LABELS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'email' => '成员邮箱',
            'role' => '成员角色',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => '请填写成员邮箱',
            'email.email' => '邮箱格式不正确',
            'role.in' => '角色不正确',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => strtolower(trim((string) $this->input('email', ''))),
        ]);
    }
}
