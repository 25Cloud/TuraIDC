<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth\V2\Passkey;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * 添加 Passkey 第二步：attestation 校验。
 *
 * 三个字段都是浏览器认证器产出的 base64url 字符串：
 * clientDataJSON / attestationObject 交给 lbuchs/WebAuthn 校验，
 * challenge_token 换成服务端缓存里的 challenge（不接受客户端传入原始 challenge）。
 */
class PasskeyRegisterRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'challenge_token' => trim((string) $this->input('challenge_token', '')),
            'client_data_json' => trim((string) $this->input('client_data_json', '')),
            'attestation_object' => trim((string) $this->input('attestation_object', '')),
            'label' => trim((string) $this->input('label', '')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'challenge_token' => ['required', 'string', 'max:128'],
            'client_data_json' => ['required', 'string', 'max:8192'],
            'attestation_object' => ['required', 'string', 'max:16384'],
            'label' => ['nullable', 'string', 'max:100'],
            'transports' => ['nullable', 'array', 'max:8'],
            'transports.*' => ['string', 'in:usb,nfc,ble,hybrid,internal'],
        ];
    }
}
