<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TwoFactor;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;
use Illuminate\Validation\Validator;

/**
 * 两步验证的 step-up 请求基类：关闭 / 重新生成恢复码都要「密码 + (验证码 或 恢复码)」。
 *
 * 要求密码第二次输入是关键：仅凭一个已登录的会话就能关掉 2FA，
 * 等于「拿到 token 就能拆掉最后一道门」，被盗会话可以顺手解除全部保护。
 */
abstract class StepUpRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'password' => (string) $this->input('password', ''),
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
            'password' => ['required', 'string', 'max:128'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $code = (string) ($this->input('code') ?? '');
                $recoveryCode = (string) ($this->input('recovery_code') ?? '');

                if ($code === '' && $recoveryCode === '') {
                    $validator->errors()->add('code', '请输入验证器 App 的 6 位验证码或一个恢复码');
                }
            },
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
