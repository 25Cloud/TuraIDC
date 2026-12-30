<?php

declare(strict_types=1);

namespace App\Http\Requests\ZjmfUpstream;

use App\Services\ZjmfUpstream\LocalProxyLifecycleService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class LocalProxyLifecycleRequest extends FormRequest
{
    public function rules(): array
    {
        if ($this->route('action') === 'cancel') {
            return [
                'id' => ['required', 'integer', 'regex:/^[1-9][0-9]*$/D'],
                'type' => ['required', 'string', Rule::in(LocalProxyLifecycleService::CANCEL_TYPES)],
                'reason' => ['required', 'string', 'max:255'],
            ];
        }

        // 暂停和恢复只认路由实例号，不把原版转发的附加字段当作授权或动作参数。
        return ['reason' => ['nullable', 'string', 'max:200']];
    }
}
