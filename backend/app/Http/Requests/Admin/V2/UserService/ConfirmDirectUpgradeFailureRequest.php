<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\UserService;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

final class ConfirmDirectUpgradeFailureRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'confirm' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'min:2', 'max:500'],
            'upstream_result' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirm.required' => '请明确确认上游未执行升级或可安全判失败',
            'confirm.accepted' => '请明确确认上游未执行升级或可安全判失败',
            'reason.required' => '请填写人工核实说明',
            'reason.min' => '核实说明至少 2 个字符',
        ];
    }
}
