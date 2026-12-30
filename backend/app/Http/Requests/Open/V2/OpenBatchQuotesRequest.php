<?php

declare(strict_types=1);

namespace App\Http\Requests\Open\V2;

use Illuminate\Validation\Validator;

class OpenBatchQuotesRequest extends OpenCatalogReadRequest
{
    /**
     * @return list<string>
     */
    protected function allowedQueryKeys(): array
    {
        return ['billing_cycle', 'product_ids', 'quantity', 'config_by_product'];
    }

    public function rules(): array
    {
        return [
            'billing_cycle' => ['required', 'string', 'max:30'],
            'product_ids' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,9}\z/'],
            'quantity' => ['sometimes', 'integer', 'in:1'],
            'config_by_product' => ['sometimes', 'array', 'max:10'],
            'config_by_product.*' => ['array', 'max:100'],
            'config_by_product.*.*' => ['required', 'string', 'max:100'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('product_ids') || $validator->errors()->has('config_by_product')) {
                return;
            }

            $config = $this->query('config_by_product');
            if (! is_array($config)) {
                return;
            }

            $ids = explode(',', (string) $this->query('product_ids', ''));
            foreach (array_keys($config) as $id) {
                if (! in_array((string) $id, $ids, true)) {
                    $validator->errors()->add('config_by_product', '配置中的商品编号须包含在 product_ids 内');

                    return;
                }
            }
        });
    }
}
