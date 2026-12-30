<?php

declare(strict_types=1);

namespace App\Http\Requests\ZjmfUpstream;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class LocalProxyNatRequest extends FormRequest
{
    private const TRANSPORT_FIELDS = [
        'id', 'host_uid', 'product_uid', 'config_version', '_trace_id', '_idempotency_key',
        'action', 'uid', 'contactid', 'uname', 'is_api',
    ];

    public function rules(): array
    {
        return match ($this->method()) {
            'POST' => [
                'name' => 'required|string|max:255',
                'int_port' => 'required|integer|between:1,65535',
                'ext_port' => 'nullable|integer|between:0,65535',
                'protocol' => ['required', 'integer', 'regex:/^[1-3]$/D'],
            ],
            'DELETE' => ['nat_acl_id' => ['required', 'integer', 'regex:/^[1-9][0-9]*$/D']],
            default => [],
        };
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $allowed = $this->rules() + array_fill_keys(self::TRANSPORT_FIELDS, true);
            if (array_diff_key($this->all(), $allowed)
                || array_filter($this->all(), static fn ($value) => $value !== null && ! is_string($value) && ! is_int($value))) {
                $validator->errors()->add('request', '端口转发请求包含无效参数');
            }
        }];
    }
}
