<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth\V2\Passkey;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * Passkey 无密码登录第一步：用账号名换 allowCredentials 挑战。
 *
 * 这里是全站唯一允许请求体带账号标识的未鉴权入口（Passkey 无密码登录的
 * 固有约束：不知道是谁就没法给 allowCredentials）。账号不存在与「没绑过
 * Passkey」返回同一个错误，不给账号探测留信号。
 */
class PasskeyLoginOptionsRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'username' => trim((string) $this->input('username', '')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:64'],
        ];
    }
}
