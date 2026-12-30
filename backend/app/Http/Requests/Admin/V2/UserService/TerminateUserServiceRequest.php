<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\UserService;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class TerminateUserServiceRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return ['upstream_host_id' => ['required', 'integer', 'min:1']];
    }
}
