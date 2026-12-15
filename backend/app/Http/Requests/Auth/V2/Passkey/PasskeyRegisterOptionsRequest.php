<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth\V2\Passkey;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * 添加 Passkey 第一步：下发注册挑战。
 *
 * 没有任何业务字段——身份取自当前登录态，前端只负责把 options 交给
 * navigator.credentials.create()。保留这个 Request 是为了与其他两步一致地
 * 走表单校验层（未来要加 label 等字段时不动控制器）。
 */
class PasskeyRegisterOptionsRequest extends ClientFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
