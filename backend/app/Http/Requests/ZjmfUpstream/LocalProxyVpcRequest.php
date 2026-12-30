<?php

declare(strict_types=1);

namespace App\Http\Requests\ZjmfUpstream;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class LocalProxyVpcRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'data_center_id' => 'required|integer|min:1',
            'name' => ['required', 'string', 'max:64', 'regex:/\A[\pL\pN_. -]+\z/u'],
            'ips' => 'prohibited',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($this->all(), $this->rules())
                || array_filter($this->all(), static fn ($value) => $value !== null && ! is_int($value) && ! is_string($value))) {
                $validator->errors()->add('request', '仅支持自动规划的新 VPC');
            }
        }];
    }
}
