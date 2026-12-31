<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\Service;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

final class ChangeSnapshotPolicyRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            'action' => ['required', 'in:create,update,attach,detach,delete'],
            'policy_id' => ['required_unless:action,create', 'string', 'max:128'],
            'disk_key' => ['required_if:action,attach,detach', 'string', 'max:128'],
            'name' => ['required_if:action,create,update', 'string', 'max:64'],
            'weekdays' => ['required_if:action,create,update', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'distinct', 'between:1,7'],
            'hours' => ['required_if:action,create,update', 'array', 'min:1', 'max:24'],
            'hours.*' => ['integer', 'distinct', 'between:0,23'],
            'keep_days' => ['required_if:action,create,update', 'integer', 'between:1,365'],
            'overwrite' => ['required_if:action,create,update', 'boolean'],
        ];
    }
}
