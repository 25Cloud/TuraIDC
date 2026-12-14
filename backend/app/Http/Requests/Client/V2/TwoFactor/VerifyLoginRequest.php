<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TwoFactor;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * 两步验证登录第二步。
 *
 * 请求体里故意**没有** user_id / account：身份只能由 challenge_token
 * 在服务端缓存里解出，否则拿到一个挑战号就能指定任意账号换 token。
 */
class VerifyLoginRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'challenge_token' => trim((string) $this->input('challenge_token', '')),
            'code' => trim((string) $this->input('code', '')),
            'recovery_code' => trim((string) $this->input('recovery_code', '')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'challenge_token' => ['required', 'string', 'max:128'],
            // 验证码允许用户带空格（「123 456」），归一化交给 TotpService
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function code(): ?string
    {
        $value = (string) ($this->validated()['code'] ?? '');

        return $value !== '' ? $value : null;
    }

    public function recoveryCode(): ?string
    {
        $value = (string) ($this->validated()['recovery_code'] ?? '');

        return $value !== '' ? $value : null;
    }
}
