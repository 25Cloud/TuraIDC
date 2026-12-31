<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\UserService;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

final class ConfirmDirectUpgradeSuccessRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'confirm' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'min:2', 'max:500'],
            'target_product_id' => ['required', 'integer', 'min:1'],
            'confirmed_amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'upstream_result' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirm.required' => '请明确确认上游已经升级成功',
            'confirm.accepted' => '请明确确认上游已经升级成功',
            'reason.required' => '请填写人工核实说明',
            'reason.min' => '核实说明至少 2 个字符',
            'target_product_id.required' => '请确认升级目标商品',
            'confirmed_amount.required' => '请确认升级金额',
        ];
    }
}
