<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth\V2\Passkey;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * Passkey 无密码登录第二步：assertion 校验并签发会话。
 *
 * user_id 来自第一步的响应（服务端签发的挑战里也带着它），此处再校验一次
 * 凭证归属——两者必须一致，凭证查不到就拒绝，不依赖客户端传入的身份。
 */
class PasskeyLoginRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'challenge_token' => trim((string) $this->input('challenge_token', '')),
            'credential_id' => trim((string) $this->input('credential_id', '')),
            'client_data_json' => trim((string) $this->input('client_data_json', '')),
            'authenticator_data' => trim((string) $this->input('authenticator_data', '')),
            'signature' => trim((string) $this->input('signature', '')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'challenge_token' => ['required', 'string', 'max:128'],
            'user_id' => ['required', 'integer', 'min:1'],
            'credential_id' => ['required', 'string', 'max:512'],
            'client_data_json' => ['required', 'string', 'max:8192'],
            'authenticator_data' => ['required', 'string', 'max:8192'],
            'signature' => ['required', 'string', 'max:8192'],
        ];
    }
}
