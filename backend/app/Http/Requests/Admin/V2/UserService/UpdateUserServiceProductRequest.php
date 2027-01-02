<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\UserService;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class UpdateUserServiceProductRequest extends AdminFormRequest
{
    private const ALLOWED_FIELDS = ['product_id', 'sync_renew_pricing', 'expected_product_id', 'reason'];

    public function rules(): array
    {
        return [
            'product_id' => ['bail', 'required', 'integer', 'min:1'],
            'sync_renew_pricing' => ['sometimes', 'boolean'],
            'expected_product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'product_id.required' => '请选择要改绑的目标商品',
            'product_id.integer' => '目标商品 ID 格式不正确',
            'product_id.min' => '请选择有效的目标商品',
            'sync_renew_pricing.boolean' => '是否同步续费价参数格式不正确',
            'expected_product_id.integer' => '原商品 ID 格式不正确',
            'expected_product_id.min' => '原商品 ID 格式不正确',
            'reason.string' => '改绑原因格式不正确',
            'reason.max' => '改绑原因不能超过 200 个字符',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            // 改绑商品只接受独立请求，避免把 meta 接口的金额、状态、续费价等字段混在一起提交。
            foreach (array_keys($this->except(self::ALLOWED_FIELDS)) as $field) {
                $validator->errors()->add(
                    (string) $field,
                    '修改实例商品请单独提交，不能同时提交字段「'.$field.'」'
                );
            }
        });
    }

    /**
     * @return array{product_id:int,sync_renew_pricing:bool,expected_product_id:int|null,reason:string|null}
     */
    public function payload(): array
    {
        $validated = $this->validated();
        $reason = trim((string) ($validated['reason'] ?? ''));

        return [
            'product_id' => (int) $validated['product_id'],
            'sync_renew_pricing' => array_key_exists('sync_renew_pricing', $validated)
                ? (bool) $validated['sync_renew_pricing']
                : true,
            'expected_product_id' => isset($validated['expected_product_id'])
                ? (int) $validated['expected_product_id']
                : null,
            'reason' => $reason !== '' ? $reason : null,
        ];
    }
}
