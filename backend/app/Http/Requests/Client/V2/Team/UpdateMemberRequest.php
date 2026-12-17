<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\Team;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;
use App\Models\TeamMember;
use Illuminate\Validation\Rule;

class UpdateMemberRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            'role' => ['required', 'string', Rule::in(array_keys(TeamMember::ROLE_LABELS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'role' => '成员角色',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'role.required' => '请选择成员角色',
            'role.in' => '角色不正确',
        ];
    }
}
