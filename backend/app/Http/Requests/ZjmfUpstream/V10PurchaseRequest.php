<?php

declare(strict_types=1);

namespace App\Http\Requests\ZjmfUpstream;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class V10PurchaseRequest extends FormRequest
{
    public function rules(): array
    {
        if ($this->is('*/console/v1/pay')) {
            return ['id' => 'required|integer|min:1', 'gateway' => 'required|string|in:credit'];
        }
        // 选配页的空参清理既不查单也不授权支付。非空请求必须提供完整的开通绑定。
        if ($this->isMethod('DELETE') && $this->all() === []) {
            return [];
        }

        $rules = [
            'downstream_system_type' => 'required|string|in:finance',
            'downstream_url' => 'required|string|max:255|url:http,https',
            'downstream_token' => 'required|string|max:64',
            'downstream_host_id' => 'required|integer|min:1',
            'downstream_client_id' => 'required|integer|min:1',
        ];
        if ($this->isMethod('POST')) {
            $rules['positions'] = 'required|array|list|size:1';
            $rules['positions.0'] = 'required|integer|in:0';
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $keys = array_keys($this->rules());
            if (array_diff(array_keys($this->all()), $keys) || $this->query->count() > 0) {
                $validator->errors()->add('request', '交易参数不符合接口要求');
            }
            foreach (['id', 'downstream_host_id', 'downstream_client_id'] as $key) {
                if ($this->has($key) && ! is_string($this->input($key)) && ! is_int($this->input($key))) {
                    $validator->errors()->add($key, '编号无效');
                }
            }
            if ($this->has('positions') && ! in_array($this->input('positions.0'), [0, '0'], true)) {
                $validator->errors()->add('positions', '购物车位置无效');
            }
        }];
    }
}
