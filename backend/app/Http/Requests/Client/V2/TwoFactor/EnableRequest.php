<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TwoFactor;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * 用 6 位验证码确认绑定（setup_token 由 setup 接口下发，一次性）。
 */
class EnableRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'setup_token' => trim((string) $this->input('setup_token', '')),
            'code' => trim((string) $this->input('code', '')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'setup_token' => ['required', 'string', 'max:128'],
            'code' => ['required', 'string', 'max:16'],
        ];
    }
}
