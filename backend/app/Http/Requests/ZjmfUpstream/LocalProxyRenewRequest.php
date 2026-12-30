<?php

declare(strict_types=1);

namespace App\Http\Requests\ZjmfUpstream;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class LocalProxyRenewRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'hostid' => 'required|integer|min:1',
            'billingcycles' => 'required|string|max:32',
            'duration' => 'required|integer|min:1',
            'price_basis' => 'required|string|in:agent',
            'idempotency_key' => 'sometimes|required|string|max:255',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $input = $this->all();
            if ($this->query->count() || array_diff_key($input, $this->rules())
                || array_filter($input, static fn ($value) => ! is_int($value) && ! is_string($value))) {
                $validator->errors()->add('request', '续费参数不符合接口要求');
            }
        }];
    }
}
