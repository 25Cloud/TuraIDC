<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\Team;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

class AcceptInviteRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:128'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'token' => '邀请码',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'token.required' => '请填写邀请码',
        ];
    }
}
