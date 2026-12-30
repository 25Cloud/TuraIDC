<?php

declare(strict_types=1);

namespace App\Http\Requests\ZjmfUpstream;

use Illuminate\Foundation\Http\FormRequest;

class V10AuthRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // 沿用风尚云签发的 API 用户名或邮箱，已有账号可能超过原版的 20 个字符。
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return ['username.*' => '鉴权失败', 'password.*' => '鉴权失败'];
    }
}
